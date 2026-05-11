<?php
// live-stream-api.php

if (session_status() === PHP_SESSION_NONE) { session_start(); }

ini_set('display_errors', 1); 
error_reporting(E_ALL);

header('Content-Type: application/json; charset=utf-8');
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");

date_default_timezone_set('America/Sao_Paulo');

// --- HELPER DE ADMIN ---
function isUserAdmin() {
    if (isset($_SESSION['role']) && $_SESSION['role'] === 'admin') return true;
    if (isset($_SESSION['user_role']) && $_SESSION['user_role'] === 'admin') return true;
    return false;
}

// --- FUNÇÃO CENTRALIZADA DE DISPARO PARA WHATSAPP ---
function sendWhatsAppToSpeakers($pdo, $textMessage) {
    try {
        $stmtSettings = $pdo->query("SELECT setting_value FROM site_settings WHERE setting_key = 'speaker_phones'");
        $phonesJson = $stmtSettings->fetchColumn();
        $phones = $phonesJson ? json_decode($phonesJson, true) : [];

        if (empty($phones)) return;

        // Configurações da Evolution API
        $evo_url = "https://ia-evolution-api.448usc.easypanel.host/message/sendText/wpp-t101";
        $evo_api_key = "943EB2338298-4479-9812-53DB0812CBE0"; 

        $mh = curl_multi_init();
        $curl_handles = [];

        foreach ($phones as $i => $phone) {
            if (empty($phone)) continue;

            $formatted_phone = preg_replace('/[^0-9]/', '', $phone);
            if (strlen($formatted_phone) == 10 || strlen($formatted_phone) == 11) {
                $formatted_phone = "55" . $formatted_phone;
            }

            $payload = json_encode([
                "number" => $formatted_phone,
                "text" => $textMessage,
                "delay" => 0
            ]);

            $ch = curl_init($evo_url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Content-Type: application/json',
                'apikey: ' . $evo_api_key
            ]);
            curl_setopt($ch, CURLOPT_TIMEOUT, 2); 
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

            $curl_handles[$i] = $ch;
            curl_multi_add_handle($mh, $ch);
        }

        $running = null;
        do { curl_multi_exec($mh, $running); } while ($running);

        foreach ($curl_handles as $ch) {
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
    } catch (Exception $t) {
        // Ignora erros para não travar a API principal
    }
}

// --- CONEXÃO ---
try {
    $paths = [__DIR__ . '/../config/database.php', __DIR__ . '/../../config/database.php', $_SERVER['DOCUMENT_ROOT'] . '/config/database.php'];
    foreach ($paths as $path) { if (file_exists($path)) { require_once $path; break; } }
    if (!isset($pdo)) throw new Exception("Banco não conectado");
    $pdo->exec("SET NAMES utf8mb4");
    $pdo->exec("SET time_zone = '-03:00'");
} catch (Exception $e) { http_response_code(500); echo json_encode(['error' => $e->getMessage()]); exit; }

$action = $_REQUEST['action'] ?? '';

try {
    // --- REGISTRO DE PRESENÇA ---
    if ($action === 'update_presence') {
        if (!isset($_SESSION['user_id'])) {
            echo json_encode(['success' => false, 'message' => 'Não logado']); exit;
        }

        $user_id = $_SESSION['user_id'];
        $user_name = $_SESSION['user_name'] ?? $_SESSION['nome'] ?? 'Usuário';
        $user_email = $_SESSION['user_email'] ?? $_SESSION['email'] ?? '';
        $today = date('Y-m-d');

        $sql = "INSERT INTO live_presence (user_id, user_name, user_email, live_date, first_access, last_activity, total_minutes) 
                VALUES (?, ?, ?, ?, NOW(), NOW(), 1) 
                ON DUPLICATE KEY UPDATE 
                last_activity = NOW(), 
                total_minutes = total_minutes + 1";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$user_id, $user_name, $user_email, $today]);

        echo json_encode(['success' => true]);
        exit;
    }

   // 1. ENVIAR MENSAGEM (E Q&A)
    if ($action === 'send_message') {
        if (!isset($_SESSION['user_id'])) {
            echo json_encode(['success' => false, 'message' => 'Não logado']); exit;
        }

        $user_id = $_SESSION['user_id'];
        $user_name = $_SESSION['user_name'] ?? $_SESSION['nome'] ?? 'Usuário';
        $message = trim($_POST['message'] ?? '');
        $is_question = (isset($_POST['is_question']) && $_POST['is_question'] == '1') ? 1 : 0;

        if (!empty($message)) {
            
            $inserido_com_sucesso = false;

            // 1ª Tentativa: Com a coluna de perguntas
            try {
                $stmt = $pdo->prepare("INSERT INTO chat_messages (username, message, is_question, created_at) VALUES (?, ?, ?, NOW())");
                $stmt->execute([$user_name, $message, $is_question]);
                $inserido_com_sucesso = true;
            } catch (Exception $e) {}

            // Fallbacks de segurança...
            if (!$inserido_com_sucesso) {
                try {
                    $stmt = $pdo->prepare("INSERT INTO chat_messages (username, message, created_at) VALUES (?, ?, NOW())");
                    $stmt->execute([$user_name, $message]);
                    $inserido_com_sucesso = true;
                } catch (Exception $e) {}
            }
            if (!$inserido_com_sucesso) {
                try {
                    $stmt = $pdo->prepare("INSERT INTO chat_messages (user_id, username, message, created_at) VALUES (?, ?, ?, NOW())");
                    $stmt->execute([$user_id, $user_name, $message]);
                } catch (Exception $e) {}
            }

            // --- LÓGICA DO WHATSAPP ATUALIZADA ---
            $wpp_all_messages = false;
            try {
                $stmtWpp = $pdo->query("SELECT setting_value FROM site_settings WHERE setting_key = 'whatsapp_all_messages'");
                $wpp_all_messages = ($stmtWpp->fetchColumn() === '1');
            } catch (Exception $e) {}

            // Dispara se for pergunta OU se a opção "Enviar todas" estiver ativada
            if ($is_question || $wpp_all_messages || !$inserido_com_sucesso) {
                $prefix = $is_question ? "❓ *DÚVIDA T101*" : "💬 *CHAT T101*";
                $acao = $is_question ? "perguntou" : "disse";
                $whatsapp_msg = "{$prefix}\n👤 *{$user_name}* {$acao}:\n\n\"{$message}\"";
                
                sendWhatsAppToSpeakers($pdo, $whatsapp_msg);
            }

            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Vazia']);
        }
        exit;
    }

    // 2. REAGIR
    if ($action === 'react') {
        if (!isset($_SESSION['user_id'])) { http_response_code(401); exit; }
        $msgId = intval($_POST['message_id'] ?? 0);
        $emoji = $_POST['emoji'] ?? '';
        $userId = $_SESSION['user_id'];
        
        if ($msgId > 0 && !empty($emoji)) {
            $check = $pdo->prepare("SELECT id FROM chat_reactions WHERE message_id = ? AND user_id = ? AND emoji = ?");
            $check->execute([$msgId, $userId, $emoji]);
            if ($check->rowCount() > 0) {
                $pdo->prepare("DELETE FROM chat_reactions WHERE message_id = ? AND user_id = ? AND emoji = ?")->execute([$msgId, $userId, $emoji]);
            } else {
                $pdo->prepare("INSERT INTO chat_reactions (message_id, user_id, emoji) VALUES (?, ?, ?)")->execute([$msgId, $userId, $emoji]);
            }
        }
        echo json_encode(['success' => true]);
        exit;
    }

    // --- MÓDULO DE ENQUETES ---
    if ($action === 'create_poll' && isUserAdmin()) {
        $question = trim($_POST['question'] ?? '');
        $options = json_decode($_POST['options'] ?? '[]', true);
        
        if (!empty($question) && is_array($options) && count($options) >= 2) {
            try {
                $pdo->exec("UPDATE live_polls SET is_active = 0"); // Encerra anterior
                $stmt = $pdo->prepare("INSERT INTO live_polls (question, options) VALUES (?, ?)");
                $stmt->execute([$question, json_encode($options, JSON_UNESCAPED_UNICODE)]);
            } catch(Exception $e) {
                echo json_encode(['error' => 'Falha ao inserir enquete no banco: ' . $e->getMessage()]); exit;
            }
        }
        echo json_encode(['success' => true]); exit;
    }

    if ($action === 'vote_poll') {
        if (!isset($_SESSION['user_id'])) { echo json_encode(['success' => false]); exit; }
        $poll_id = intval($_POST['poll_id'] ?? 0);
        $option_idx = intval($_POST['option_index'] ?? 0);
        $user_id = $_SESSION['user_id'];

        try {
            $stmt = $pdo->prepare("INSERT IGNORE INTO live_poll_votes (poll_id, user_id, option_index) VALUES (?, ?, ?)");
            $stmt->execute([$poll_id, $user_id, $option_idx]);
        } catch (Exception $e) {} 
        
        echo json_encode(['success' => true]); exit;
    }

    if ($action === 'close_poll' && isUserAdmin()) {
        $poll_id = intval($_POST['poll_id'] ?? 0);
        try {
            $pdo->prepare("UPDATE live_polls SET is_active = 0 WHERE id = ?")->execute([$poll_id]);

            // Calcula Resultados
            $stmt = $pdo->prepare("SELECT question, options FROM live_polls WHERE id = ?");
            $stmt->execute([$poll_id]);
            $poll = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($poll) {
                $opts = json_decode($poll['options'], true);
                $resStmt = $pdo->prepare("SELECT option_index, COUNT(*) as qtd FROM live_poll_votes WHERE poll_id = ? GROUP BY option_index");
                $resStmt->execute([$poll_id]);
                $votes_raw = $resStmt->fetchAll(PDO::FETCH_KEY_PAIR);

                $whatsapp_msg = "📊 *RESULTADO DA ENQUETE*\n*Pergunta:* {$poll['question']}\n\n";
                $total_votes = 0;

                foreach ($opts as $idx => $optText) {
                    $qtd = isset($votes_raw[$idx]) ? intval($votes_raw[$idx]) : 0;
                    $total_votes += $qtd;
                    $whatsapp_msg .= "🔹 {$optText}: *{$qtd} voto(s)*\n";
                }
                $whatsapp_msg .= "\n_Total de votos: {$total_votes}_";

                sendWhatsAppToSpeakers($pdo, $whatsapp_msg);
            }
        } catch(Exception $e) {}
        echo json_encode(['success' => true]); exit;
    }

    // 3. POLLING (CHAT + ENQUETES)
    if ($action === 'poll') {
        $lastId = intval($_GET['last_id'] ?? 0);
        
        // A. Novas Mensagens
        $messages = [];
        try {
            $stmt = $pdo->prepare("SELECT id, username, message, is_question, created_at FROM chat_messages WHERE id > ? ORDER BY id ASC");
            $stmt->execute([$lastId]);
            $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch(Exception $e) {
            $stmt = $pdo->prepare("SELECT id, username, message, created_at FROM chat_messages WHERE id > ? ORDER BY id ASC");
            $stmt->execute([$lastId]);
            $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        
        foreach ($messages as &$msg) {
            $sessionUser = $_SESSION['user_name'] ?? $_SESSION['nome'] ?? '';
            $msg['is_admin'] = (isUserAdmin() && $msg['username'] === $sessionUser) ? 1 : 0;
            $msg['user_name'] = $msg['username'];
            if (!isset($msg['is_question'])) $msg['is_question'] = 0;
            
            $rStmt = $pdo->prepare("SELECT emoji, COUNT(*) as c FROM chat_reactions WHERE message_id = ? GROUP BY emoji");
            $rStmt->execute([$msg['id']]);
            $msg['reactions'] = [];
            while($row = $rStmt->fetch(PDO::FETCH_ASSOC)) $msg['reactions'][$row['emoji']] = $row['c'];
        }

        // B. Reações
        $reactionsUpdate = [];
        $stmtR = $pdo->query("SELECT message_id, emoji, COUNT(*) as c FROM chat_reactions 
                              WHERE message_id IN (SELECT id FROM (SELECT id FROM chat_messages ORDER BY id DESC LIMIT 50) as tmp) 
                              GROUP BY message_id, emoji");
        while($row = $stmtR->fetch(PDO::FETCH_ASSOC)) {
            $mid = $row['message_id'];
            if(!isset($reactionsUpdate[$mid])) $reactionsUpdate[$mid] = [];
            $reactionsUpdate[$mid][$row['emoji']] = $row['c'];
        }

        // C. Enquetes
        $active_poll = null;
        try {
            $pollStmt = $pdo->query("SELECT id, question, options FROM live_polls WHERE is_active = 1 ORDER BY id DESC LIMIT 1");
            $pollData = $pollStmt->fetch(PDO::FETCH_ASSOC);
            
            if ($pollData) {
                $pollData['options'] = json_decode($pollData['options'], true);
                $uid = $_SESSION['user_id'] ?? '';
                $checkVote = $pdo->prepare("SELECT option_index FROM live_poll_votes WHERE poll_id = ? AND user_id = ?");
                $checkVote->execute([$pollData['id'], $uid]);
                $pollData['user_voted_index'] = $checkVote->fetchColumn(); 

                $resStmt = $pdo->prepare("SELECT option_index, COUNT(*) as qtd FROM live_poll_votes WHERE poll_id = ? GROUP BY option_index");
                $resStmt->execute([$pollData['id']]);
                $pollData['results'] = $resStmt->fetchAll(PDO::FETCH_KEY_PAIR);
                $active_poll = $pollData;
            }
        } catch(Exception $e) {} 

        // D. Configs e Status
        $settings = $pdo->query("SELECT setting_key, setting_value FROM site_settings WHERE setting_key IN ('active_overlay', 'live_status')")->fetchAll(PDO::FETCH_KEY_PAIR);
        
        $presence = [];
        if (isUserAdmin()) {
            $presence = $pdo->query("SELECT user_name, total_minutes FROM live_presence WHERE live_date = CURDATE() AND last_activity >= NOW() - INTERVAL 3 MINUTE ORDER BY user_name ASC")->fetchAll(PDO::FETCH_ASSOC);
        }

        echo json_encode([
            'messages' => $messages,
            'reactions_update' => $reactionsUpdate,
            'active_poll' => $active_poll,
            'overlay' => isset($settings['active_overlay']) ? json_decode($settings['active_overlay'], true) : null,
            'live_status' => $settings['live_status'] ?? '0',
            'presence' => $presence
        ]);
        exit;
    }

    // 4. OVERLAY / CLEAR 
    if ($action === 'set_overlay' && isUserAdmin()) {
        $data = $_POST['data'] ?? '';
        $pdo->prepare("INSERT INTO site_settings (setting_key, setting_value, updated_at) VALUES ('active_overlay', ?, NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$data]);
        echo json_encode(['success' => true]); exit;
    }
    if ($action === 'clear_all_messages' && isUserAdmin()) {
        $pdo->exec("DELETE FROM chat_messages"); $pdo->exec("DELETE FROM chat_reactions"); $pdo->exec("ALTER TABLE chat_messages AUTO_INCREMENT = 1");
        echo json_encode(['success' => true]); exit;
    }

} catch (Exception $e) { 
    http_response_code(500); 
    echo json_encode(['error' => $e->getMessage()]); 
}
?>