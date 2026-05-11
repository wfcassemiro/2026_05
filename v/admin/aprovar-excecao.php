<?php
// /admin/aprovar-excecao.php
session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/email_config.php';
require_once __DIR__ . '/../config/email.php';

// 1. SEGURANÇA: Só processa se o William estiver logado como Admin
if (!isset($_SESSION['user_id']) || !isset($_SESSION['is_admin']) || !$_SESSION['is_admin']) {
    die("Acesso negado. Por favor, faça login como administrador primeiro.");
}

$user_id = $_GET['uid'] ?? '';
$token_seguranca = $_GET['auth'] ?? ''; // Opcional: token para evitar cliques acidentais

if (empty($user_id)) {
    die("ID do usuário não fornecido.");
}

try {
    // 2. BUSCAR DADOS DO LEAD
    $stmt = $pdo->prepare("SELECT name, email FROM users WHERE id = ? AND role = 'lead' LIMIT 1");
    $stmt->execute([$user_id]);
    $lead = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$lead) {
        die("Lead não encontrado ou já não tem o perfil de visitante.");
    }

    // 3. GERAR LINK MÁGICO (Igual ao processo de registo normal)
    $token = bin2hex(random_bytes(32));
    $expires_at = date('Y-m-d H:i:s', strtotime('+4 hours'));

    $stmtToken = $pdo->prepare("INSERT INTO live_magic_links (user_id, token, expires_at) VALUES (?, ?, ?)");
    $stmtToken->execute([$user_id, $token, $expires_at]);

    $link_acesso = "https://" . $_SERVER['HTTP_HOST'] . "/acesso-live.php?token=" . $token;

    // 4. ENVIAR E-MAIL DE LIBERAÇÃO PARA O LEAD
    $assunto = "Acesso Liberado: Assista à palestra da T101!";
    $corpo_email = "
        <h2>Olá, {$lead['name']}!</h2>
        <p>Temos boas notícias. A sua solicitação de acesso excecional foi aprovada por nossa equipe.</p>
        <p>Você pode entrar na sala de transmissão com o link abaixo:</p>
        <br>
        <a href='$link_acesso' style='background:#c084fc; color:white; padding:12px 20px; text-decoration:none; border-radius:5px; font-weight:bold;'>Entrar na Palestra</a>
        <br><br>
        <p>Aproveite o conteúdo!</p>
        <p>Até já,<br>William Cassemiro</p>
    ";

    $html_content = EmailTemplates::getCustomEmailTemplate($assunto, $corpo_email);
    $emailSender = new EmailSender();
    
    if ($emailSender->sendEmail($lead['email'], $lead['name'], $assunto, $html_content)) {
        echo "
        <div style='font-family:sans-serif; text-align:center; padding:50px;'>
            <h1 style='color:#10b981;'>✅ Lead Liberado </h1>
            <p>O link de acesso foi enviado para <b>{$lead['email']}</b>.</p>
            <br>
            <a href='/admin/emails.php' style='color:#8e44ad;'>Voltar ao Painel</a>
        </div>";
    } else {
        echo "Erro ao enviar o e-mail de confirmação.";
    }

} catch (Exception $e) {
    echo "Erro no sistema: " . $e->getMessage();
}