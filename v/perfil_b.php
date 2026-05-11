<?php
session_start();

// Define o fuso horário
date_default_timezone_set('America/Sao_Paulo');

// Carregar configurações de banco
$db_paths = [
    __DIR__ . '/config/database.php',
    __DIR__ . '/../config/database.php',
    $_SERVER['DOCUMENT_ROOT'] . '/config/database.php'
];

$pdo = null;
foreach ($db_paths as $path) {
    if (file_exists($path)) {
        require_once $path;
        break;
    }
}

if (!$pdo) die("Erro crítico: Banco de dados não encontrado.");

// Helpers de Auth
if (!function_exists('isLoggedIn')) { function isLoggedIn() { return isset($_SESSION['user_id']); } }

if (!isLoggedIn()) { header('Location: login.php'); exit; }
if (!isset($_SESSION['user_role']) || !in_array($_SESSION['user_role'], ['subscriber', 'admin'])) { header('Location: login.php'); exit; }

$user_id = $_SESSION['user_id'];
$message = '';
$error = '';

// --- LÓGICA DE UPDATE ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['update_personal_info'])) {
        try {
            $name = $_POST['name'] ?? '';
            $email = $_POST['email'] ?? '';
            $native_language = $_POST['native_language'] ?? null;
            $working_languages = $_POST['working_languages'] ?? null;
            $does_version = isset($_POST['does_version']) ? 1 : 0;

            $stmt = $pdo->prepare('UPDATE users SET name = ?, email = ?, native_language = ?, working_languages = ?, does_version = ? WHERE id = ?');
            $stmt->execute([$name, $email, $native_language, $working_languages, $does_version, $user_id]);
            $message = 'Informações atualizadas!';
            $_SESSION['user_name'] = $name;
        } catch (Exception $e) { $error = 'Erro ao atualizar informações.'; }
    }
    
    if (isset($_POST['new_password']) && !empty($_POST['new_password'])) {
        if ($_POST['new_password'] === $_POST['confirm_password']) {
            try {
                $hash = password_hash($_POST['new_password'], PASSWORD_DEFAULT);
                $stmt = $pdo->prepare('UPDATE users SET password = ? WHERE id = ?');
                $stmt->execute([$hash, $user_id]);
                $message = 'Senha alterada com sucesso!';
            } catch (Exception $e) { $error = 'Erro ao alterar senha.'; }
        } else { $error = 'As senhas não coincidem.'; }
    }
}

// --- LOAD DATA ---
$stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
$stmt->execute([$user_id]);
$user = $stmt->fetch();

// Stats
$stats = ['total_certificates' => 0, 'total_hours' => 0];
try {
    $stmt = $pdo->prepare("SELECT COUNT(*) as total_certificates, SUM(duration_hours) as total_hours FROM certificates WHERE user_id = ?");
    $stmt->execute([$user_id]);
    $stats = $stmt->fetch();
} catch (Exception $e) {}

// Watchlist
$watchlist = [];
try {
    $stmt = $pdo->prepare("SELECT w.id, l.id as lecture_id, l.title, l.speaker, l.duration_minutes FROM user_watchlist w JOIN lectures l ON w.lecture_id = l.id WHERE w.user_id = ? ORDER BY w.added_at DESC");
    $stmt->execute([$user_id]);
    $watchlist = $stmt->fetchAll();
} catch (Exception $e) {}

// Certificates
$certificates = [];
try {
    $stmt = $pdo->prepare("SELECT c.*, l.title as lecture_title, l.speaker as speaker_name, l.duration_minutes FROM certificates c LEFT JOIN lectures l ON c.lecture_id = l.id WHERE c.user_id = ? ORDER BY c.issued_at DESC");
    $stmt->execute([$user_id]);
    $certificates = $stmt->fetchAll();
} catch (Exception $e) {}

// Reports
$reports = [];
try {
    $stmt = $pdo->prepare("SELECT * FROM dash_reports WHERE user_id = ? ORDER BY created_at DESC");
    $stmt->execute([$user_id]);
    $reports = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

function cleanTitle($t) {
    $p = explode('—', $t);
    if (count($p) > 2) { array_pop($p); return trim(implode('—', $p)); }
    return trim($t);
}

$page_title = 'Meu Perfil - Translators101';
include __DIR__ . '/vision/includes/head.php';
include __DIR__ . '/vision/includes/header.php';
include __DIR__ . '/vision/includes/sidebar.php';
?>

<div class="main-content">
    <div class="glass-hero">
        <div class="hero-content">
            <h1><i class="fas fa-user-circle"></i> Meu perfil</h1>
            <p>Gerencie suas informações pessoais e configurações</p>
        </div>
    </div>

    <?php if ($message): ?><div class="alert-success"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($message) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert-error"><i class="fas fa-exclamation-triangle"></i> <?= htmlspecialchars($error) ?></div><?php endif; ?>

    <div class="video-card profile-card">
        <div class="card-header"><h2><i class="fas fa-list-ul"></i> Minha lista</h2></div>
        <div class="card-body">
            <?php if (!empty($watchlist)): ?>
                <div class="list-header"><span>Palestra</span><span>Palestrante</span><span>Duração</span><span class="text-center">Ações</span></div>
                <?php foreach ($watchlist as $item): ?>
                    <div class="list-row">
                        <span><?= htmlspecialchars(cleanTitle($item['title'])) ?></span>
                        <span><?= htmlspecialchars($item['speaker']) ?></span>
                        <span><?= htmlspecialchars($item['duration_minutes']) ?> min</span>
                        <span class="col-actions">
                            <a href="/palestra.php?id=<?= $item['lecture_id'] ?>" class="icon-btn btn-purple" title="Assistir">
                                <i class="fas fa-play"></i>
                            </a>
                            <button class="icon-btn btn-red" onclick="removeFromWatchlist('<?= $item['lecture_id'] ?>', this)" title="Remover">
                                <i class="fas fa-trash"></i>
                            </button>
                        </span>
                    </div>
                <?php endforeach; ?>
            <?php else: ?><p class="text-light">Sua lista está vazia.</p><?php endif; ?>
        </div>
    </div>

    <div class="video-card profile-card">
        <div class="card-header"><h2><i class="fas fa-list-alt"></i> Palestras assistidas</h2></div>
        <div class="card-body">
            
            <div class="stats-report-summary">
                <div class="stats-text">
                    <span>Certificados: <?= $stats['total_certificates'] ?? 0 ?></span>
                    <span class="separator">|</span>
                    <span>Horas: <?= number_format($stats['total_hours'] ?? 0, 1, ',', '.') ?></span>
                </div>
                <button onclick="generateReport()" class="cta-btn btn-yellow" id="btnGenerateReport">
                    <i class="fas fa-file-download"></i> Baixar relatório
                </button>
            </div>

            <?php if (!empty($certificates)): ?>
                <div class="list-header certificates-header"><span>Palestra</span><span>Concluída em</span><span>Duração</span><span class="text-center">Ações</span></div>
                <?php foreach ($certificates as $cert): ?>
                    <div class="list-row certificates-row">
                        <span><?= htmlspecialchars(cleanTitle($cert['lecture_title'])) ?></span>
                        <span><?= date('d/m/Y', strtotime($cert['issued_at'])) ?></span>
                        <span><?= number_format($cert['duration_hours'] ?? 0, 1, ',', '.') ?> h</span>
                        <span class="col-actions">
                            <a href="view_certificate_files.php?id=<?= $cert['id'] ?>" target="_blank" class="icon-btn btn-green" title="Certificado">
                                <i class="fas fa-certificate"></i>
                            </a>
                            <a href="/palestra.php?id=<?= $cert['lecture_id'] ?>" class="icon-btn btn-purple" title="Assistir">
                                <i class="fas fa-play"></i>
                            </a>
                        </span>
                    </div>
                <?php endforeach; ?>
            <?php else: ?><p class="text-light">Nenhuma palestra concluída.</p><?php endif; ?>
        </div>
    </div>

    <div class="video-card profile-card">
        <div class="card-header"><h2><i class="fas fa-file-alt"></i> Meus relatórios</h2></div>
        <div class="card-body">
            <?php if (!empty($reports)): ?>
                <div class="list-header report-header"><span>Arquivo</span><span>Tipo</span><span>Data</span><span class="text-center">Ações</span></div>
                <?php foreach ($reports as $report): ?>
                    <div class="list-row report-row">
                        <span class="report-name"><i class="fas fa-file-alt"></i> <?= htmlspecialchars($report['report_name']) ?></span>
                        <span class="report-type"><span class="type-badge"><?= strtoupper($report['report_type']) ?></span></span>
                        <span><?= date('d/m/Y H:i', strtotime($report['created_at'])) ?></span>
                        <span class="col-actions">
                            <a href="dash-t101/<?= htmlspecialchars($report['file_path']) ?>" class="icon-btn btn-yellow" download title="Download">
                                <i class="fas fa-download"></i>
                            </a>
                            <button class="icon-btn btn-red" onclick="deleteReport(<?= $report['id'] ?>, this)" title="Remover">
                                <i class="fas fa-trash"></i>
                            </button>
                        </span>
                    </div>
                <?php endforeach; ?>
            <?php else: ?><p class="text-light">Nenhum relatório gerado.</p><?php endif; ?>
        </div>
    </div>
    
    <div class="profile-row">
        <div class="video-card profile-card flex-1">
            <div class="card-header"><h2><i class="fas fa-id-card"></i> Dados pessoais</h2></div>
            <div class="card-body">
                <form method="POST" class="profile-form">
                    <input type="hidden" name="update_personal_info" value="1">
                    
                    <div class="form-group">
                        <label>Nome completo</label>
                        <input type="text" name="name" value="<?= htmlspecialchars($user['name']) ?>" class="styled-input" required>
                    </div>
                    <div class="form-group">
                        <label>E-mail</label>
                        <input type="email" name="email" value="<?= htmlspecialchars($user['email']) ?>" class="styled-input" required>
                    </div>
                    <div class="form-group">
                        <label>Idioma nativo</label>
                        <div id="native-tag-container" class="tag-container styled-input"><input type="text" id="native_input" placeholder="+"></div>
                        <input type="hidden" name="native_language" id="native_hidden" value="<?= htmlspecialchars($user['native_language'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Idiomas de trabalho</label>
                        <div id="work-tag-container" class="tag-container styled-input"><input type="text" id="work_input" placeholder="+"></div>
                        <input type="hidden" name="working_languages" id="work_hidden" value="<?= htmlspecialchars($user['working_languages'] ?? '') ?>">
                    </div>
                    <div class="form-group checkbox-group">
                        <label class="switch-label">
                            <input type="checkbox" name="does_version" <?= ($user['does_version'] ?? 0) ? 'checked' : '' ?>>
                            <span>Faço versão (tradução inversa)</span>
                        </label>
                    </div>
                    <button type="submit" class="cta-btn btn-purple full-width">Salvar</button>
                </form>
            </div>
        </div>

        <div class="video-card profile-card flex-1">
            <div class="card-header"><h2><i class="fas fa-lock"></i> Alterar senha</h2></div>
            <div class="card-body">
                <form method="POST" class="profile-form">
                    <div class="form-group">
                        <label>Senha atual</label>
                        <input type="password" name="current_password" class="styled-input" autocomplete="current-password">
                    </div>
                    <div class="form-group">
                        <label>Nova senha</label>
                        <input type="password" name="new_password" class="styled-input" autocomplete="new-password">
                    </div>
                    <div class="form-group">
                        <label>Confirmar senha</label>
                        <input type="password" name="confirm_password" class="styled-input" autocomplete="new-password">
                    </div>
                    <button type="submit" class="cta-btn btn-purple full-width">Atualizar</button>
                </form>
            </div>
        </div>
    </div>

    <div class="profile-nav-section">
        <h3>Acesso rápido</h3>
        <div class="quick-actions-grid">
            <a href="videoteca.php" class="quick-action-card">
                <div class="icon-wrapper"><i class="fas fa-play"></i></div>
                <div class="text-wrapper"><h3>Videoteca</h3><p>Assista às palestras</p></div>
            </a>
            <a href="glossarios.php" class="quick-action-card">
                <div class="icon-wrapper"><i class="fas fa-book"></i></div>
                <div class="text-wrapper"><h3>Glossários</h3><p>Baixe os arquivos</p></div>
            </a>
            <a href="dash-t101/index.php" class="quick-action-card">
                <div class="icon-wrapper"><i class="fas fa-chart-line"></i></div>
                <div class="text-wrapper"><h3>Dash-T101</h3><p>Controle seus trabalhos</p></div>
            </a>
        </div>
    </div>
</div>

<div id="downloadNotification" class="download-notification"><i class="fas fa-check-circle"></i><span>Relatório baixado!</span></div>

<style>
/* VARIÁVEIS & CORES */
:root { 
    --brand-purple: #8e44ad; 
    --glass-bg: rgba(0, 0, 0, 0.1); 
    --glass-border: rgba(255, 255, 255, 0.1); 
    --color-green: #2ecc71;
    --color-red: #e74c3c;
    --color-yellow: #f39c12;
}

/* CARDS */
.video-card.profile-card { background: var(--glass-bg); border: 1px solid var(--glass-border); border-radius: 12px; margin-bottom: 30px; backdrop-filter: blur(10px); }
.card-header { background: rgba(142, 68, 173, 0.15); padding: 15px 20px; border-bottom: 1px solid var(--glass-border); }
.card-header h2 { margin: 0; font-size: 1.1rem; color: #fff; font-weight: 600; }
.card-body { padding: 25px; }

/* GRID LISTAS */
.list-header, .list-row { 
    display: grid; 
    gap: 15px; 
    padding: 12px 20px; 
    align-items: center; 
}
/* Grid Default (Watchlist) */
.list-header, .list-row { grid-template-columns: 3fr 2fr 1fr 100px; } 
/* Grid Certificates/Reports */
.certificates-header, .certificates-row, .report-header, .report-row { grid-template-columns: 3fr 1.5fr 1fr 100px; }

.list-header { background: rgba(255,255,255,0.05); border-radius: 8px; margin-bottom: 10px; font-weight: 600; color: #ccc; font-size: 0.9rem; }
.list-row { border-bottom: 1px solid var(--glass-border); color: #eee; font-size: 0.95rem; }
.list-row:last-child { border-bottom: none; }
.list-header span:last-child { text-align: center; } 
.text-center { text-align: center; }

/* BOTÕES SOMENTE ÍCONES (Circular) */
.icon-btn {
    width: 35px; height: 35px;
    border-radius: 50%;
    border: none;
    color: #fff;
    display: flex; align-items: center; justify-content: center;
    cursor: pointer;
    font-size: 0.9rem;
    transition: transform 0.2s, opacity 0.2s;
    text-decoration: none;
    box-shadow: 0 2px 5px rgba(0,0,0,0.3);
}
.icon-btn:hover { transform: scale(1.1); opacity: 0.9; }

/* CORES PADRONIZADAS */
.btn-purple { background: var(--brand-purple); }
.btn-green { background: var(--color-green); }
.btn-red { background: var(--color-red); }
.btn-yellow { background: var(--color-yellow); }

/* Coluna de Ações Centralizada */
.col-actions { 
    display: flex; 
    justify-content: center; 
    gap: 8px; 
}

/* ESTATÍSTICAS */
.stats-report-summary {
    display: flex; align-items: center; gap: 20px;
    margin-bottom: 20px; padding-bottom: 20px; border-bottom: 1px solid rgba(255,255,255,0.1);
}
.stats-text { font-size: 1rem; color: #eee; display: flex; gap: 15px; }
.stats-text span { font-weight: 400; font-size: 1rem; } 
.separator { color: #555; }

/* BOTÕES MAIORES (Com Texto) */
.cta-btn {
    border: none;
    border-radius: 50px;
    color: #fff !important;
    cursor: pointer;
    padding: 8px 20px;
    font-weight: 600;
    font-size: 0.9rem;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    justify-content: center; 
    gap: 8px;
    transition: all 0.3s ease;
    box-shadow: 0 2px 5px rgba(0,0,0,0.2);
}
.cta-btn:hover { transform: translateY(-2px); box-shadow: 0 4px 8px rgba(0,0,0,0.3); opacity: 0.9; }
.full-width { width: 100%; margin-top: 10px; padding: 12px; font-size: 1rem; }

/* FORMULÁRIOS & TAGS */
.profile-row { display: flex; gap: 25px; } .flex-1 { flex: 1; }
.form-group { margin-bottom: 20px; }
.form-group label { display: block; margin-bottom: 8px; color: #ccc; font-size: 0.9rem; }
.styled-input { width: 100%; background: rgba(0,0,0,0.3); border: 1px solid #444; border-radius: 8px; padding: 12px 15px; color: #fff; outline:none; transition: 0.3s; }
.styled-input:focus { border-color: var(--brand-purple); }
.tag-container { display: flex; flex-wrap: wrap; gap: 5px; min-height: 48px; align-items: center; }
.tag-container input { border: none; background: transparent; color: #fff; flex-grow: 1; outline: none; }
.tag { background: var(--brand-purple); padding: 4px 10px; border-radius: 15px; font-size: 0.85rem; display: flex; align-items: center; gap: 5px; }
.tag-close { cursor: pointer; font-weight: bold; }

/* QUICK ACTIONS */
.profile-nav-section { margin-top: 30px; }
.profile-nav-section h3 { margin-bottom: 15px; color: #fff; }
.quick-actions-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 20px; }
.quick-action-card {
    background: var(--glass-bg); border: 1px solid var(--glass-border); border-radius: 12px; padding: 20px;
    display: flex; align-items: center; gap: 15px; text-decoration: none; color: #fff; transition: 0.3s; backdrop-filter: blur(5px);
}
.quick-action-card:hover { background: rgba(142, 68, 173, 0.2); border-color: var(--brand-purple); transform: translateY(-5px); }
.icon-wrapper { width: 45px; height: 45px; background: rgba(142,68,173,0.2); border-radius: 50%; display: flex; align-items: center; justify-content: center; color: var(--brand-purple); font-size: 1.1rem; }
.text-wrapper h3 { margin: 0 0 3px 0; font-size: 1rem; } .text-wrapper p { margin: 0; font-size: 0.8rem; color: #aaa; }

/* NOTIFICAÇÃO (Fixa e Oculta) */
.download-notification {
    position: fixed; top: 20px; right: 20px; 
    background: #2ecc71; color: white; padding: 15px 25px; border-radius: 8px;
    display: flex; align-items: center; gap: 10px;
    opacity: 0; pointer-events: none; transition: 0.3s; z-index: 9999;
    box-shadow: 0 4px 10px rgba(0,0,0,0.3);
}
.download-notification.show { opacity: 1; pointer-events: auto; transform: translateY(0); }

/* ALERTS & OUTROS */
.text-light { color: #aaa; padding: 15px; text-align: center; }
.type-badge { display: inline-block; padding: 4px 10px; border-radius: 12px; font-size: 0.75rem; font-weight: 700; text-transform: uppercase; background: #444; color: #fff; }
.report-name i { color: var(--brand-purple); margin-right: 8px; }
.switch-label { display: flex; align-items: center; gap: 10px; cursor: pointer; color: #ccc; }
.switch-label input { width: 18px; height: 18px; accent-color: var(--brand-purple); }
.alert-success { background: rgba(46, 204, 113, 0.2); border: 1px solid #2ecc71; color: #2ecc71; padding: 15px; border-radius: 8px; margin-bottom: 20px; }
.alert-error { background: rgba(231, 76, 60, 0.2); border: 1px solid #e74c3c; color: #e74c3c; padding: 15px; border-radius: 8px; margin-bottom: 20px; }

@media (max-width: 900px) {
    .profile-row { flex-direction: column; }
    .list-header { display: none; }
    .list-row { grid-template-columns: 1fr; gap: 8px; padding: 15px; }
    .col-actions { justify-content: flex-start; margin-top: 10px; }
}
</style>

<script>
document.addEventListener('DOMContentLoaded', function() {
    function setupTagInput(contId, inpId, hidId) {
        const cont = document.getElementById(contId), inp = document.getElementById(inpId), hid = document.getElementById(hidId);
        let tags = hid.value ? hid.value.split(',').map(t=>t.trim()).filter(t=>t) : [];
        function render() {
            cont.querySelectorAll('.tag').forEach(t=>t.remove());
            tags.forEach(t => {
                const el = document.createElement('div'); el.className='tag'; el.innerHTML=`<span>${t}</span><span class="tag-close" data-val="${t}">×</span>`;
                cont.insertBefore(el, inp);
            });
            hid.value = tags.join(',');
        }
        cont.addEventListener('click', e => { if(e.target.classList.contains('tag-close')) { tags = tags.filter(t=>t!==e.target.dataset.val); render(); } else inp.focus(); });
        inp.addEventListener('keydown', e => { if(e.key==='Enter'||e.key===',') { e.preventDefault(); const v=inp.value.trim().replace(/,/g,''); if(v&&!tags.includes(v)){tags.push(v);render();} inp.value=''; } if(e.key==='Backspace'&&!inp.value&&tags.length) { tags.pop(); render(); } });
        render();
    }
    setupTagInput('native-tag-container', 'native_input', 'native_hidden');
    setupTagInput('work-tag-container', 'work_input', 'work_hidden');
});

function removeFromWatchlist(id) { if(confirm('Remover da lista?')) alert('Implementar AJAX para ID: '+id); }
function deleteReport(id) { if(confirm('Excluir relatório?')) alert('Implementar AJAX para ID: '+id); }

// Lógica de Geração de Relatório (Corrigida)
function generateReport() {
    const btn = document.getElementById('btnGenerateReport');
    const oldHtml = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Gerando...';

    // Chama o script generate_report.php (que DEVE estar na mesma pasta)
    fetch('generate_report.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ action: 'generate_report' })
    })
    .then(r => r.json())
    .then(data => {
        if (data.success && data.pdf_base64) {
            // Decodifica e baixa
            const link = document.createElement('a');
            link.href = 'data:application/pdf;base64,' + data.pdf_base64;
            link.download = data.filename || 'Relatorio.pdf';
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);

            // Mostra notificação
            const notif = document.getElementById('downloadNotification');
            notif.classList.add('show');
            setTimeout(() => notif.classList.remove('show'), 3000);
            
            // Recarrega para atualizar a lista
            setTimeout(() => location.reload(), 1500);
        } else {
            alert('Erro: ' + (data.message || 'Falha ao gerar.'));
        }
    })
    .catch(err => {
        console.error(err);
        alert('Erro de conexão ou arquivo generate_report.php não encontrado.');
    })
    .finally(() => {
        btn.disabled = false;
        btn.innerHTML = oldHtml;
    });
}
</script>

<?php include __DIR__ . '/vision/includes/footer.php'; ?>