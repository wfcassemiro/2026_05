<?php
// acesso-live.php
session_start();
require_once __DIR__ . '/config/database.php';

$token = $_GET['token'] ?? '';

if (empty($token)) {
    die("Link inválido. Verifique se copiou o link completo do seu e-mail.");
}

try {
    // 1. Busca o token no banco verificando se não expirou
    $stmt = $pdo->prepare("SELECT user_id FROM live_magic_links WHERE token = ? AND expires_at > NOW() LIMIT 1");
    $stmt->execute([$token]);
    $link = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$link) {
        die("Este link expirou ou é inválido. Por favor, cadastre-se novamente para receber um novo link.");
    }

    $user_id = $link['user_id'];

    // 2. Pega os dados do usuário
    $stmtUser = $pdo->prepare("SELECT id, name, email, role FROM users WHERE id = ? LIMIT 1");
    $stmtUser->execute([$user_id]);
    $user = $stmtUser->fetch(PDO::FETCH_ASSOC);

    if ($user) {
        // 3. Força o Login na Sessão
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['user_name'] = $user['name'];
        $_SESSION['user_email'] = $user['email'];
        $_SESSION['role'] = $user['role']; 
        $_SESSION['is_logged_in'] = true;
        
        // 4. FLAG MÁGICA: Autoriza explicitamente o acesso à live 
        // independentemente se o usuário é 'free', 'lead' ou 'subscriber'
        $_SESSION['live_access_granted'] = true;

        // 5. Redireciona para a página de transmissão
        header("Location: /live-stream/index.php"); 
        exit;
    } else {
        die("Erro ao localizar usuário vinculado a este link.");
    }

} catch (Exception $e) {
    die("Erro no sistema: " . $e->getMessage());
}