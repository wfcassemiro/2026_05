<?php
session_start();
require_once __DIR__ . '/../database.php';

header('Content-Type: application/json');
$input = json_decode(file_get_contents('php://input'), true);

// Segurança: Sempre priorizar o ID da sessão
$user_id = $_SESSION['user_id'] ?? null;
$lecture_id = $input['lecture_id'] ?? null;
$lecture_title = $input['lecture_title'] ?? null;
$seconds = (int)($input['watched_seconds'] ?? 0);

if (!$user_id || !$lecture_id) {
    echo json_encode(['success' => false, 'error' => 'Sessão ou dados inválidos']);
    exit;
}

try {
    // Busca registro existente por ID da palestra ou pelo Título (compatibilidade)
    $stmt = $pdo->prepare("SELECT id, last_watched_seconds FROM access_logs WHERE user_id = ? AND (lecture_id = ? OR resource = ?) AND action = 'view_lecture' LIMIT 1");
    $stmt->execute([$user_id, $lecture_id, $lecture_title]);
    $log = $stmt->fetch();

    if ($log) {
        // Atualiza apenas se o progresso for maior que o anterior
        if ($seconds > $log['last_watched_seconds']) {
            $stmt = $pdo->prepare("UPDATE access_logs SET last_watched_seconds = ?, updated_at = NOW(), lecture_id = ?, resource = ? WHERE id = ?");
            $stmt->execute([$seconds, $lecture_id, $lecture_title, $log['id']]);
        }
        $mode = 'update';
    } else {
        // Cria novo registro caso não exista
        $stmt = $pdo->prepare("INSERT INTO access_logs (user_id, action, resource, lecture_id, last_watched_seconds, created_at, updated_at, ip_address) VALUES (?, 'view_lecture', ?, ?, ?, NOW(), NOW(), ?)");
        $stmt->execute([$user_id, $lecture_title, $lecture_id, $seconds, $_SERVER['REMOTE_ADDR'] ?? 'N/A']);
        $mode = 'insert';
    }
    
    echo json_encode(['success' => true, 'mode' => $mode, 'saved_seconds' => $seconds]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}