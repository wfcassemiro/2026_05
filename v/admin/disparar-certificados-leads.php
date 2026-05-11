<?php
// /admin/disparar-certificados-leads.php
session_start();
date_default_timezone_set('America/Sao_Paulo');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/email_config.php';
require_once __DIR__ . '/../config/email.php';

// Verificar se o usuário está logado e é admin
if (!isset($_SESSION['user_id']) || !isset($_SESSION['is_admin']) || !$_SESSION['is_admin']) {
    header('Location: /login.php');
    exit;
}

$page_title = 'Disparo de Certificados para Leads - Admin';
$message = '';
$error = '';
$resultados = [];

// Buscar datas de lives disponíveis no banco para o select
$datesSql = "SELECT DISTINCT live_date FROM live_presence ORDER BY live_date DESC LIMIT 15";
$datesStmt = $pdo->query($datesSql);
$availableDates = $datesStmt->fetchAll(PDO::FETCH_COLUMN);

// Processar o envio
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'disparar') {
    $live_date = $_POST['live_date'] ?? date('Y-m-d');
    $min_minutes = (int)($_POST['min_minutes'] ?? 30);
    $assunto = trim($_POST['assunto'] ?? 'Seu Certificado da Palestra Translators101');
    $mensagem_base = trim($_POST['mensagem'] ?? '');

    if (empty($mensagem_base)) {
        $error = "A mensagem do e-mail é obrigatória.";
    } else {
        try {
            // Buscar apenas os LEADS que atingiram o tempo mínimo na data selecionada
            $sql = "SELECT p.user_id, p.user_name, p.user_email, p.total_minutes 
                    FROM live_presence p 
                    INNER JOIN users u ON p.user_id = u.id 
                    WHERE p.live_date = ? 
                    AND u.role = 'lead' 
                    AND p.total_minutes >= ?";
            
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$live_date, $min_minutes]);
            $leads = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($leads)) {
                $error = "Nenhum lead encontrado com mais de {$min_minutes} minutos na data " . date('d/m/Y', strtotime($live_date)) . ".";
            } else {
                $emailSender = new EmailSender();
                $host_url = "https://" . $_SERVER['HTTP_HOST'];
                
                // Configuração para fazer a requisição local (simulando a ação do admin)
                $api_url = $host_url . "/admin/gerar-certificado-live.php";
                $session_cookie = session_name() . '=' . session_id();

                foreach ($leads as $lead) {
                    $nome = $lead['user_name'];
                    $email = $lead['user_email'];
                    
                    // 1. Chamar a API interna para gerar o PDF
                    $ch = curl_init($api_url);
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_POST, true);
                    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['user_id' => $lead['user_id'], 'live_date' => $live_date]));
                    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
                    curl_setopt($ch, CURLOPT_COOKIE, $session_cookie); // Passa a sessão do admin para ter permissão
                    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                    
                    $api_response = curl_exec($ch);
                    curl_close($ch);

                    $res_data = json_decode($api_response, true);

                    if ($res_data && isset($res_data['success']) && $res_data['success']) {
                        // PDF gerado
                        $cert_id = $res_data['certificate_id'];
                        $link_certificado = $host_url . "/certificates/" . $cert_id . ".pdf";

                        // 2. Personalizar o E-mail
                        $msg_personalizada = str_replace('[NOME]', $nome, $mensagem_base);
                        $msg_personalizada = str_replace('[LINK_CERTIFICADO]', "<a href='{$link_certificado}' style='background:#c084fc; color:white; padding:10px 15px; text-decoration:none; border-radius:5px; display:inline-block; margin:10px 0;'>Baixar Meu Certificado</a>", $msg_personalizada);

                        $html_content = EmailTemplates::getCustomEmailTemplate($assunto, nl2br($msg_personalizada));

                        // 3. Disparar E-mail
                        if ($emailSender->sendEmail($email, $nome, $assunto, $html_content)) {
                            $resultados[] = ['nome' => $nome, 'email' => $email, 'status' => 'success', 'msg' => 'Enviado'];
                        } else {
                            $resultados[] = ['nome' => $nome, 'email' => $email, 'status' => 'error', 'msg' => 'Falha no envio do e-mail'];
                        }
                    } else {
                        // Falha ao gerar PDF
                        $erro_api = $res_data['message'] ?? 'Erro desconhecido na geração do PDF';
                        $resultados[] = ['nome' => $nome, 'email' => $email, 'status' => 'error', 'msg' => "Erro no PDF: " . $erro_api];
                    }

                    // Pausa leve para não sobrecarregar SMTP
                    usleep(200000); 
                }
                $message = "Processo finalizado! Veja o resumo abaixo.";
            }
        } catch (Exception $e) {
            $error = "Erro no sistema: " . $e->getMessage();
        }
    }
}

include __DIR__ . '/../vision/includes/head.php';
include __DIR__ . '/../vision/includes/header.php';
include __DIR__ . '/../vision/includes/sidebar.php';
?>

<div class="main-content">
    <div class="glass-hero">
        <div class="hero-content">
            <h1><i class="fas fa-graduation-cap"></i> Entrega de Certificados (Leads)</h1>
            <p>Gere e envie automaticamente certificados de participação para visitantes com proposta de assinatura.</p>
        </div>
    </div>

    <?php if ($message): ?><div class="success-alert"><i class="fas fa-check-circle"></i> <?php echo $message; ?></div><?php endif; ?>
    <?php if ($error): ?><div class="error-alert"><i class="fas fa-exclamation-circle"></i> <?php echo $error; ?></div><?php endif; ?>

    <div class="two-column-grid">
        <div class="video-card glass-card">
            <h3 class="section-title"><i class="fas fa-paper-plane"></i> Configurar Disparo</h3>
            <form method="POST" id="formDisparo">
                <input type="hidden" name="action" value="disparar">
                
                <div class="form-group">
                    <label>Data da Palestra</label>
                    <select name="live_date" class="form-control" required>
                        <?php foreach ($availableDates as $d): ?>
                            <option value="<?php echo $d; ?>"><?php echo date('d/m/Y', strtotime($d)); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label>Tempo Mínimo de Permanência (minutos)</label>
                    <input type="number" name="min_minutes" class="form-control" value="30" min="1" required>
                    <small style="color:#aaa; display:block; margin-top:5px; padding-left:15px;">Apenas leads que assistiram este tempo ou mais receberão.</small>
                </div>

                <div class="form-group" style="margin-top: 20px;">
                    <label>Assunto do E-mail</label>
                    <input type="text" name="assunto" class="form-control" value="Seu Certificado da Translators101 chegou! 🎓" required>
                </div>

                <div class="form-group">
                    <label>Mensagem (Pitch de Vendas)</label>
                    <textarea name="mensagem" class="form-control" rows="12" required>Olá [NOME],

Que bom ter você com a gente em nossa palestra! 

Conforme prometido, aqui está seu certificado de participação para você baixar, guardar e postar no LinkedIn (não esqueça de marcar a gente!):

[LINK_CERTIFICADO]

Você gostou do conteúdo? Na Translators101 nós temos mais de 400 palestras exclusivas, glossários, ferramentas para organizar seu dia a dia, descontos em cursos e mentorias para tradutores.

Se você quer dar o próximo passo na sua carreira, te convido a conhecer nossa plataforma completa.

Acesse: https://translators101.com.br/planos.php

Um abraço,

William Cassemiro</textarea>
                    <small style="color:#aaa; display:block; margin-top:5px; padding-left:15px;">Use as tags: <b>[NOME]</b> para o nome do lead e <b>[LINK_CERTIFICADO]</b> para inserir o botão de download.</small>
                </div>

                <button type="submit" class="cta-btn" onclick="return confirm('Tem certeza? Isso irá gerar os PDFs e disparar os e-mails agora mesmo.')" style="margin-top: 20px; width: 100%;">
                    <i class="fas fa-rocket"></i> Iniciar disparo
                </button>
            </form>
        </div>

        <div class="video-card glass-card">
            <h3 class="section-title"><i class="fas fa-clipboard-list"></i> Relatório de envio</h3>
            
            <?php if (empty($resultados)): ?>
                <div style="padding: 30px; text-align: center; color: #777;">
                    <i class="fas fa-envelope-open-text" style="font-size: 3rem; margin-bottom: 15px;"></i>
                    <p>O resultado do disparo aparecerá aqui.</p>
                </div>
            <?php else: ?>
                <div class="table-container" style="max-height: 500px; overflow-y: auto;">
                    <table class="certificates-table" style="width: 100%; text-align: left;">
                        <thead>
                            <tr>
                                <th>Nome</th>
                                <th>E-mail</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($resultados as $res): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($res['nome']); ?></td>
                                <td style="font-size: 0.8rem; opacity: 0.8;"><?php echo htmlspecialchars($res['email']); ?></td>
                                <td>
                                    <?php if ($res['status'] === 'success'): ?>
                                        <span style="color: #2ecc71;"><i class="fas fa-check-circle"></i> Enviado</span>
                                    <?php else: ?>
                                        <span style="color: #e74c3c;" title="<?php echo htmlspecialchars($res['msg']); ?>"><i class="fas fa-times-circle"></i> Erro</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div style="margin-top: 15px; text-align: right; font-size: 0.9rem; color: #aaa;">
                    Total processado: <b><?php echo count($resultados); ?></b> leads.
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<style>
.section-title { margin: 0 0 15px 0; padding-left: 20px; color: #c084fc; font-size: 1.1rem; display: flex; align-items: center; gap: 10px; }
.two-column-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 20px; }
.video-card.glass-card { padding: 20px; margin-bottom: 20px; background: rgba(0,0,0,0.2); border-radius: 12px; border: 1px solid rgba(255,255,255,0.15); }
.form-group label { display: block; margin-bottom: 6px; font-weight: 600; color: white; padding-left: 20px; }
.form-control { width: 100%; padding: 12px 14px; border: 1px solid rgba(255, 255, 255, 0.2); border-radius: 8px; background: rgba(0, 0, 0, 0.3); color: white; box-sizing: border-box; }
.form-control:focus { outline: none; border-color: #c084fc; }
.cta-btn { background: #8e44ad; color: white; border: none; padding: 12px 25px; border-radius: 8px; font-weight: bold; cursor: pointer; transition: 0.3s; }
.cta-btn:hover { background: #9b59b6; }
.success-alert { background: rgba(16, 185, 129, 0.15); color: #10b981; padding: 15px; border-radius: 8px; border: 1px solid #10b981; margin-bottom: 20px; }
.error-alert { background: rgba(239, 68, 68, 0.15); color: #ef4444; padding: 15px; border-radius: 8px; border: 1px solid #ef4444; margin-bottom: 20px; }
.certificates-table th, .certificates-table td { padding: 10px; border-bottom: 1px solid rgba(255,255,255,0.05); }
@media (max-width: 992px) { .two-column-grid { grid-template-columns: 1fr; } }
</style>

<?php include __DIR__ . '/../vision/includes/footer.php'; ?>