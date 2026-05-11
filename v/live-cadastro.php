<?php
// live-cadastro.php
date_default_timezone_set('America/Sao_Paulo');
session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/email_config.php';
require_once __DIR__ . '/config/email.php';

$message = '';
$error = '';
$is_blocked = false;
$data_liberacao = '';
$lead_email = '';
$lead_name = '';

// Verifica se a coluna 'indicacao' existe na tabela leads, se não, cria.
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM leads LIKE 'indicacao'");
    if ($stmt->rowCount() === 0) {
        $pdo->exec("ALTER TABLE leads ADD COLUMN indicacao VARCHAR(255) DEFAULT NULL");
    }
} catch (PDOException $e) {}

// 1. BUSCAR A PRÓXIMA PALESTRA NO BANCO
$next_lecture = null;
try {
    $stmt = $pdo->query("SELECT title, speaker, description, image_path, speaker_bio, announcement_date, lecture_time 
                         FROM upcoming_announcements 
                         WHERE announcement_date >= CURDATE() AND is_active = 1 
                         ORDER BY announcement_date ASC, lecture_time ASC LIMIT 1");
    $next_lecture = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    // Silencioso em caso de erro no BD
}

// 2. PROCESSAMENTO DO FORMULÁRIO
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'register') {
    $nome = trim($_POST['nome'] ?? '');
    $email = strtolower(trim($_POST['email'] ?? ''));
    $whatsapp = trim($_POST['whatsapp'] ?? '');

    if (empty($nome) || empty($email) || empty($whatsapp) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "Por favor, preencha nome, e-mail e WhatsApp válidos.";
    } else {
        try {
            $stmt = $pdo->prepare("SELECT id, name, role FROM users WHERE email = ? LIMIT 1");
            $stmt->execute([$email]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            $user_id = null;
            $role = 'lead';

            if ($user) {
                $user_id = $user['id'];
                $nome = $user['name'];
                $role = $user['role'];

                if ($role === 'lead') {
                    $stmtLastLive = $pdo->prepare("SELECT MAX(live_date) as last_date FROM live_presence WHERE user_id = ?");
                    $stmtLastLive->execute([$user_id]);
                    $last_date = $stmtLastLive->fetchColumn();

                    if ($last_date) {
                        $days_since = (time() - strtotime($last_date)) / (60 * 60 * 24);
                        if ($days_since < 60) {
                            $is_blocked = true;
                            $data_liberacao = date('d/m/Y', strtotime($last_date . ' + 60 days'));
                            $lead_email = $email;
                            $lead_name = $nome;
                        }
                    }
                }
            } else {
                $user_id = bin2hex(random_bytes(18));
                $senha_falsa = password_hash(bin2hex(random_bytes(10)), PASSWORD_DEFAULT);
                
                $stmtInsert = $pdo->prepare("INSERT INTO users (id, name, email, password_hash, role, is_active, created_at) VALUES (?, ?, ?, ?, 'lead', 1, NOW())");
                $stmtInsert->execute([$user_id, $nome, $email, $senha_falsa]);
            }
            
            // Adiciona/Atualiza a tabela leads com indicação (Nome do Palestrante)
            try {
                $indicacao = $next_lecture ? $next_lecture['speaker'] : '';
                
                $stmtCheckLead = $pdo->prepare("SELECT id FROM leads WHERE email = ?");
                $stmtCheckLead->execute([$email]);
                $lead_exists = $stmtCheckLead->fetch();
                
                if (!$lead_exists) {
                    $new_lead_id = uniqid('lead_', true);
                    $stmtInsertLead = $pdo->prepare("INSERT INTO leads (id, nome, email, whatsapp, fonte, indicacao, created_at) VALUES (?, ?, ?, ?, 'live_cadastro', ?, NOW())");
                    $stmtInsertLead->execute([$new_lead_id, $nome, $email, $whatsapp, $indicacao]);
                } else {
                    $stmtUpdateLead = $pdo->prepare("UPDATE leads SET whatsapp = ?, indicacao = ? WHERE email = ? AND fonte = 'live_cadastro'");
                    $stmtUpdateLead->execute([$whatsapp, $indicacao, $email]);
                }
            } catch (Exception $e) {}

            if (!$is_blocked) {
                $token = bin2hex(random_bytes(32));

                if ($next_lecture) {
                    $momento_live = $next_lecture['announcement_date'] . ' ' . $next_lecture['lecture_time'];
                    $expires_at = date('Y-m-d H:i:s', strtotime($momento_live . ' + 24 hours'));
                } else {
                    $expires_at = date('Y-m-d H:i:s', strtotime('+48 hours'));
                }

                $stmtToken = $pdo->prepare("INSERT INTO live_magic_links (user_id, token, expires_at) VALUES (?, ?, ?)");
                $stmtToken->execute([$user_id, $token, $expires_at]);

                $link_acesso = "https://" . $_SERVER['HTTP_HOST'] . "/acesso-live.php?token=" . $token;
                
                $assunto = "Seu link de acesso exclusivo à palestra da T101";
                $corpo_email = "
                    <h2>Olá, $nome!</h2>
                    <p>Sua inscrição para a palestra foi confirmada.</p>
                    <p>Para entrar na sala de transmissão, use o link abaixo.</p>
                    <p><b>Dica:</b> Você pode acessar este link a qualquer momento para entrar na sala, inclusive após o início.</p>
                    <br>
                    <a href='$link_acesso' style='background:#c084fc; color:white; padding:12px 20px; text-decoration:none; border-radius:5px; font-weight:bold;'>Acessar Palestra Agora</a>
                    <br><br>
                    <p><i>Este link é pessoal e ficará ativo até 24h após a transmissão.</i></p>
                    <p>Até logo,<br>Equipe Translators101</p>
                ";

                $html_content = EmailTemplates::getCustomEmailTemplate($assunto, $corpo_email);
                $emailSender = new EmailSender();
                
                if ($emailSender->sendEmail($email, $nome, $assunto, $html_content)) {
                    // Prepara a mensagem de WhatsApp
                    if ($next_lecture) {
                        $palestrante = $next_lecture['speaker'];
                        $dia = date('d/m/Y', strtotime($next_lecture['announcement_date']));
                        $hora = substr($next_lecture['lecture_time'], 0, 5);
                    } else {
                        $palestrante = 'nossos convidados';
                        $dia = 'em breve';
                        $hora = '';
                    }
                    
                    $msg_wpp = "Aqui está seu link para assistir à palestra de $palestrante. Basta clicar e acessar. Nos vemos na palestra, no dia $dia, às $hora. Um abraço da Equipe T101. $link_acesso";
                    $whatsapp_limpo = preg_replace('/[^0-9]/', '', $whatsapp);
                    $link_wpp_api = "https://wa.me/{$whatsapp_limpo}?text=" . urlencode($msg_wpp);

                    $message = "Inscrição confirmada! O link de acesso foi enviado para seu e-mail.";
                } else {
                    $error = "Inscrição realizada, mas houve uma falha ao enviar o e-mail.";
                }
            }

        } catch (Exception $e) {
            $error = "Erro no sistema: " . $e->getMessage();
        }
    }
}

// 3. PROCESSAMENTO DO PEDIDO DE EXCEÇÃO
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'request_exception') {
    $req_nome = trim($_POST['req_nome'] ?? '');
    $req_email = strtolower(trim($_POST['req_email'] ?? ''));

    $stmtId = $pdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
    $stmtId->execute([$req_email]);
    $u_id = $stmtId->fetchColumn();

    $link_aprovacao = "https://" . $_SERVER['HTTP_HOST'] . "/admin/aprovar-excecao.php?uid=" . $u_id;

    $assunto_admin = "🚨 Pedido de exceção: $req_nome";
    $corpo_admin = "
        <p>O lead <b>$req_nome</b> ($req_email) atingiu o limite de 60 dias, mas solicitou acesso.</p>
        <a href='$link_aprovacao' style='background:#2ecc71; color:white; padding:10px 20px; text-decoration:none; border-radius:5px; font-weight:bold;'>Aprovar com 1 Clique</a>
    ";
    
    $html_content = EmailTemplates::getCustomEmailTemplate($assunto_admin, $corpo_admin);
    $emailSender = new EmailSender();
    $emailSender->sendEmail(SMTP_FROM_EMAIL, 'Admin T101', $assunto_admin, $html_content);
    
    $message = "Seu pedido foi enviado ao William! Você receberá uma resposta em breve.";
    $is_blocked = false; 
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>Inscrição na Palestra - Translators101</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    
    <!-- CSS para o campo de telefone internacional -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/intl-tel-input/17.0.8/css/intlTelInput.css"/>

    <style>
        :root {
            --brand-purple: #8e44ad;
            --brand-light: #c084fc;
            --glass-bg: rgba(25, 25, 25, 0.65);
            --glass-border: rgba(255, 255, 255, 0.15);
        }
        body { 
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; 
            background: linear-gradient(rgba(17, 17, 17, 0.6), rgba(17, 17, 17, 0.6)), url('/images/pedra-roseta-bg.png') no-repeat center center fixed;
            background-size: cover;
            color: #fff; 
            margin: 0; 
            min-height: 100vh;
            display: flex; 
            justify-content: center; 
            align-items: center; 
            padding: 20px;
            box-sizing: border-box;
        }
        .main-container {
            display: flex;
            flex-wrap: wrap;
            max-width: 1000px;
            width: 100%;
            border-radius: 20px;
            overflow: hidden;
            background: var(--glass-bg);
            backdrop-filter: blur(15px);
            -webkit-backdrop-filter: blur(15px);
            border: 1px solid var(--glass-border);
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.5);
        }
        .lecture-info-side {
            flex: 1 1 50%;
            padding: 40px;
            background: linear-gradient(135deg, rgba(142, 68, 173, 0.2) 0%, rgba(0,0,0,0) 100%);
            border-right: 1px solid var(--glass-border);
            box-sizing: border-box;
        }
        .form-side {
            flex: 1 1 50%;
            padding: 40px;
            display: flex;
            flex-direction: column;
            justify-content: center;
            box-sizing: border-box;
        }
        .lecture-image {
            width: 100%;
            height: 200px;
            object-fit: cover;
            border-radius: 12px;
            margin-bottom: 20px;
            border: 1px solid var(--glass-border);
        }
        .badge {
            background: var(--brand-purple);
            color: white;
            padding: 5px 12px;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: bold;
            display: inline-block;
            margin-bottom: 15px;
            text-transform: uppercase;
            letter-spacing: 1px;
        }
        h1 { margin: 0 0 15px 0; font-size: 1.8rem; line-height: 1.3; }
        .lecture-date { color: var(--brand-light); font-weight: bold; margin-bottom: 15px; display: flex; align-items: center; gap: 8px; }
        .lecture-desc { color: #ccc; font-size: 0.95rem; line-height: 1.6; margin-bottom: 20px; }
        .speaker-box { display: flex; align-items: flex-start; gap: 15px; padding-top: 20px; border-top: 1px solid var(--glass-border); }
        .speaker-icon { font-size: 2rem; color: var(--brand-light); }
        .speaker-details h4 { margin: 0 0 5px 0; color: #fff; }
        .speaker-details p { margin: 0; color: #aaa; font-size: 0.85rem; line-height: 1.5; }

        .form-title { font-size: 1.5rem; margin-top: 0; margin-bottom: 10px; }
        .form-subtitle { color: #aaa; font-size: 0.9rem; margin-bottom: 25px; line-height: 1.5; }
        
        .iti { width: 100%; margin-bottom: 15px; } /* Ajuste para o plugin de telefone */
        
        input { 
            width: 100%; padding: 14px; margin-bottom: 15px; 
            border-radius: 8px; border: 1px solid rgba(255,255,255,0.2); 
            background: rgba(0, 0, 0, 0.4); color: #fff; box-sizing: border-box; 
            font-size: 1rem; transition: 0.3s;
        }
        .iti__selected-flag { background-color: rgba(0,0,0,0.3) !important; border-top-left-radius: 8px; border-bottom-left-radius: 8px;}
        .iti__country-list { background-color: #333; color: white; border: 1px solid #555; }
        .iti__country:hover { background-color: var(--brand-purple); }
        
        input:focus { outline: none; border-color: var(--brand-light); box-shadow: 0 0 10px rgba(192, 132, 252, 0.3); }
        
        button { 
            width: 100%; padding: 15px; background: var(--brand-purple); 
            color: #fff; border: none; border-radius: 8px; font-weight: bold; 
            font-size: 1.1rem; cursor: pointer; transition: 0.3s;
        }
        button:hover { background: #9b59b6; transform: translateY(-2px); }
        
        .success { background: rgba(16, 185, 129, 0.15); color: #10b981; padding: 15px; border-radius: 8px; border: 1px solid #10b981; margin-bottom: 20px; }
        .error { background: rgba(239, 68, 68, 0.15); color: #ef4444; padding: 15px; border-radius: 8px; border: 1px solid #ef4444; margin-bottom: 20px; }
        
        .blocked-card { text-align: center; }
        .blocked-icon { font-size: 3rem; color: #f59e0b; margin-bottom: 15px; }
        .blocked-card h3 { color: #f59e0b; margin-bottom: 15px; }
        .blocked-card p { color: #ccc; line-height: 1.6; margin-bottom: 20px; }
        .btn-assinatura { background: linear-gradient(135deg, #f39c12 0%, #d35400 100%); margin-bottom: 15px; }
        .btn-assinatura:hover { background: linear-gradient(135deg, #e67e22 0%, #e67e22 100%); }
        .btn-link { background: transparent; color: #aaa; padding: 5px; font-size: 0.9rem; text-decoration: underline; font-weight: normal; }
        .btn-wpp { background: #25D366; color: white; display:flex; justify-content:center; align-items:center; gap:10px; margin-top:10px;}
        .btn-wpp:hover { background: #128C7E; }

        @media (max-width: 768px) {
            .lecture-info-side, .form-side { flex: 1 1 100%; padding: 25px; }
            .lecture-info-side { border-right: none; border-bottom: 1px solid var(--glass-border); }
        }
    </style>
</head>
<body>
    <div class="main-container">
        <div class="lecture-info-side">
            <?php if ($next_lecture): ?>
                <span class="badge">Próxima Palestra</span>
                <?php if (!empty($next_lecture['image_path'])): ?>
                    <img src="<?php echo htmlspecialchars($next_lecture['image_path']); ?>" alt="Capa" class="lecture-image">
                <?php endif; ?>
                <h1><?php echo htmlspecialchars($next_lecture['title']); ?></h1>
                <div class="lecture-date">
                    <i class="far fa-calendar-alt"></i> 
                    <?php echo date('d/m/Y', strtotime($next_lecture['announcement_date'])); ?> às 
                    <?php echo substr($next_lecture['lecture_time'], 0, 5); ?>h
                </div>
                <div class="lecture-desc"><?php echo nl2br(htmlspecialchars($next_lecture['description'] ?? '')); ?></div>
                <div class="speaker-box">
                    <div class="speaker-icon"><i class="fas fa-user-circle"></i></div>
                    <div class="speaker-details">
                        <h4><?php echo htmlspecialchars($next_lecture['speaker']); ?></h4>
                        <p><?php echo nl2br(htmlspecialchars($next_lecture['speaker_bio'] ?? '')); ?></p>
                    </div>
                </div>
            <?php else: ?>
                <div style="text-align:center; padding-top: 50px;">
                    <h2>Fique ligado!</h2>
                    <p>A próxima palestra será anunciada em breve.</p>
                </div>
            <?php endif; ?>
        </div>

        <div class="form-side">
            <?php if ($message): ?>
                <div class="success"><i class="fas fa-check-circle"></i> <?php echo $message; ?></div>
                <button onclick="window.location.href='/'">Voltar ao início</button>
                <?php if(isset($link_wpp_api)): ?>
                    <button type="button" class="btn-wpp" onclick="window.open('<?php echo $link_wpp_api; ?>', '_blank')">
                        <i class="fab fa-whatsapp"></i> Receber link no WhatsApp
                    </button>
                <?php endif; ?>
            <?php elseif ($is_blocked): ?>
                <div class="blocked-card">
                    <div class="blocked-icon"><i class="fas fa-lock"></i></div>
                    <h3>Que bom ver você de novo!</h3>
                    <p>Sua cota gratuita é renovada em <?php echo $data_liberacao; ?>.</p>
                    <button class="btn-assinatura" onclick="window.location.href='/planos.php'">Conheça nossos planos</button>
                    <form method="POST">
                        <input type="hidden" name="action" value="request_exception">
                        <input type="hidden" name="req_nome" value="<?php echo htmlspecialchars($lead_name); ?>">
                        <input type="hidden" name="req_email" value="<?php echo htmlspecialchars($lead_email); ?>">
                        <button type="submit" class="btn-link">Pedir liberação excepcional.</button>
                    </form>
                </div>
            <?php else: ?>
                <h2 class="form-title">Participe como convidada(o)</h2>
                <p style="color: #aaa; font-size: 0.9rem; margin-bottom: 20px;">
                    Preencha os dados abaixo. <b>O número do WhatsApp é obrigatório</b>, e seu link exclusivo de acesso pode ser enviado por ele para facilitar sua entrada na palestra.
                </p>
                <?php if ($error): ?><div class="error"><?php echo $error; ?></div><?php endif; ?>
                
                <form method="POST" id="registerForm">
                    <input type="hidden" name="action" value="register">
                    <input type="text" name="nome" placeholder="Nome para o certificado" required>
                    <input type="email" name="email" placeholder="Seu e-mail" required>
                    
                    <!-- Campo de Telefone -->
                    <input type="tel" id="whatsapp" name="whatsapp" required>
                    
                    <button type="submit" style="margin-top: 15px;"><i class="fas fa-paper-plane"></i> Receber link de acesso</button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <!-- Scripts para o campo de telefone -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/intl-tel-input/17.0.8/js/intlTelInput.min.js"></script>
    <script>
        document.addEventListener("DOMContentLoaded", function() {
            var phoneInputField = document.querySelector("#whatsapp");
            if (phoneInputField) {
                var iti = window.intlTelInput(phoneInputField, {
                    initialCountry: "br",
                    preferredCountries: ["br", "pt", "us", "ar"],
                    utilsScript: "https://cdnjs.cloudflare.com/ajax/libs/intl-tel-input/17.0.8/js/utils.js",
                    customPlaceholder: function(selectedCountryPlaceholder, selectedCountryData) {
                        return "Seu WhatsApp (ex: " + selectedCountryPlaceholder + ")";
                    },
                });

                // Antes de enviar o formulário, formata o número com o DDI
                var form = document.querySelector("#registerForm");
                form.addEventListener("submit", function() {
                    phoneInputField.value = iti.getNumber();
                });
            }
        });
    </script>
</body>
</html>