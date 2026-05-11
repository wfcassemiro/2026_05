<?php
session_start();
date_default_timezone_set('America/Sao_Paulo');

$paths = [
    __DIR__ . '/../config/database.php',
    __DIR__ . '/../../config/database.php',
    $_SERVER['DOCUMENT_ROOT'] . '/config/database.php'
];

$pdo = null;
foreach ($paths as $path) {
    if (file_exists($path)) { require_once $path; break; }
}

if (!$pdo) die("Erro crítico: Banco de dados não encontrado.");

if (!isset($_SESSION['user_id']) || !isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    header('Location: /login.php');
    exit;
}

$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_settings'])) {
    $live_embed = $_POST['live_embed_code'] ?? '';
    $live_status = isset($_POST['live_status']) ? '1' : '0';
    
    // NOVA CONFIGURAÇÃO: Enviar todas as mensagens para o WhatsApp
    $whatsapp_all = isset($_POST['whatsapp_all_messages']) ? '1' : '0';

    $phones_raw = $_POST['speaker_phones'] ?? [];
    $phones_clean = [];
    foreach ($phones_raw as $phone) {
        $clean = preg_replace('/[^0-9]/', '', $phone);
        if (!empty($clean)) {
            $phones_clean[] = $clean;
        }
    }
    $speaker_phones_json = json_encode($phones_clean);

    try {
        $sql = "INSERT INTO site_settings (setting_key, setting_value, updated_at) 
                VALUES (:key, :v1, NOW()) 
                ON DUPLICATE KEY UPDATE setting_value = :v2, updated_at = NOW()";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':key' => 'live_embed_code', ':v1' => $live_embed, ':v2' => $live_embed]);
        $stmt->execute([':key' => 'live_status', ':v1' => $live_status, ':v2' => $live_status]);
        $stmt->execute([':key' => 'speaker_phones', ':v1' => $speaker_phones_json, ':v2' => $speaker_phones_json]);
        $stmt->execute([':key' => 'whatsapp_all_messages', ':v1' => $whatsapp_all, ':v2' => $whatsapp_all]); // Salva a nova opção
        
        $message = "<div class='alert success'><i class='fas fa-check-circle'></i> Configurações salvas!</div>";
    } catch (PDOException $e) {
        $message = "<div class='alert error'><i class='fas fa-exclamation-triangle'></i> Erro ao salvar: " . $e->getMessage() . "</div>";
    }
}

$settings = [];
try {
    $stmt = $pdo->query("SELECT setting_key, setting_value FROM site_settings");
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $settings[$row['setting_key']] = $row['setting_value'];
    }
} catch (PDOException $e) {}

$live_embed = $settings['live_embed_code'] ?? '';
$live_status = $settings['live_status'] ?? '0';
$whatsapp_all = $settings['whatsapp_all_messages'] ?? '0';

$speaker_phones = json_decode($settings['speaker_phones'] ?? '[]', true) ?: [];
$speaker_phones = array_pad($speaker_phones, 6, '');

include __DIR__ . '/../vision/includes/head.php';
include __DIR__ . '/../vision/includes/header.php';
include __DIR__ . '/../vision/includes/sidebar.php';
?>

<div class="main-content">
    <div class="glass-hero">
        <div class="hero-content">
            <h1><i class="fas fa-satellite-dish"></i> Configurações da Transmissão</h1>
            <p>Gerencie o link de vídeo, o status da live, celulares dos palestrantes e Enquetes interativas.</p>
        </div>
    </div>

    <?php echo $message; ?>

    <div class="two-column-grid" style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px;">
        
        <div class="video-card glass-card">
            <h3 class="section-title"><i class="fas fa-cog"></i> Ajustes Gerais</h3>
            <div class="form-container">
                <form method="POST" action="">
                    <input type="hidden" name="save_settings" value="1">
                    <div class="form-group" style="margin-bottom: 25px;">
                        <label style="display:flex; justify-content:space-between; align-items:center;">
                            <span><i class="fas fa-broadcast-tower"></i> Status da Live na Página Principal</span>
                            <label class="switch">
                                <input type="checkbox" name="live_status" value="1" <?php echo ($live_status === '1') ? 'checked' : ''; ?>>
                                <span class="slider round"></span>
                            </label>
                        </label>
                        <p style="font-size: 0.85rem; color: #aaa; margin-top: 5px;">Ative para liberar a tela de vídeo e o chat para os usuários.</p>
                    </div>

                    <div class="form-group">
                        <label><i class="fab fa-youtube"></i> Embed de Vídeo (YouTube, Vimeo, etc.)</label>
                        <textarea name="live_embed_code" class="form-control" rows="5" placeholder='<iframe src="..."></iframe>'><?php echo htmlspecialchars($live_embed); ?></textarea>
                    </div>

                    <hr style="border: 0; border-top: 1px solid rgba(255,255,255,0.1); margin: 30px 0;">

                    <h3 class="section-title" style="margin-bottom: 20px;"><i class="fab fa-whatsapp"></i> Celulares dos Palestrantes</h3>
                    
                    <div class="form-group" style="margin-bottom: 25px; padding: 15px; background: rgba(142, 68, 173, 0.2); border: 1px solid rgba(142, 68, 173, 0.4); border-radius: 8px;">
                        <label style="display:flex; justify-content:space-between; align-items:center; margin: 0;">
                            <span style="color: #fff;"><i class="fas fa-comments"></i> Encaminhar TODAS as mensagens</span>
                            <label class="switch">
                                <input type="checkbox" name="whatsapp_all_messages" value="1" <?php echo ($whatsapp_all === '1') ? 'checked' : ''; ?>>
                                <span class="slider round"></span>
                            </label>
                        </label>
                        <p style="font-size: 0.85rem; color: #ccc; margin-top: 8px; margin-bottom: 0;">Se ativado, envia <b>todas</b> as mensagens do chat. Se desativado, envia apenas as marcadas como "Pergunta" ou resultados de enquetes.</p>
                    </div>

                    <div class="phones-grid">
                        <?php for ($i = 0; $i < 6; $i++): ?>
                            <div class="form-group">
                                <label>Palestrante <?php echo $i + 1; ?></label>
                                <input type="text" name="speaker_phones[]" class="form-control" placeholder="Ex: 11999999999" value="<?php echo htmlspecialchars($speaker_phones[$i]); ?>">
                            </div>
                        <?php endfor; ?>
                    </div>

                    <div class="form-actions" style="margin-top: 30px; border-top: 1px solid rgba(255,255,255,0.1); padding-top: 20px;">
                        <button type="submit" class="cta-btn" style="border:none; cursor:pointer; width: 100%;"><i class="fas fa-save"></i> Salvar Configurações</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="video-card glass-card">
            <h3 class="section-title"><i class="fas fa-poll-h"></i> Enquete Ativa</h3>
            <div id="adminPollStatus" style="padding:15px; background:rgba(0,0,0,0.2); border-radius:10px; margin-bottom:20px;">
                Carregando enquete...
            </div>

            <hr style="border: 0; border-top: 1px solid rgba(255,255,255,0.1); margin: 20px 0;">

            <h3 class="section-title"><i class="fas fa-plus-circle"></i> Lançar Nova Enquete</h3>
            <div class="form-group" style="margin-bottom:15px;">
                <label>Pergunta da Enquete</label>
                <input type="text" id="pollQuestion" class="form-control" placeholder="Ex: Qual sua CAT Tool favorita?">
            </div>
            <div class="form-group">
                <label>Opções (Escreva uma por linha)</label>
                <textarea id="pollOptions" class="form-control" rows="5" placeholder="Trados&#10;memoQ&#10;Wordfast"></textarea>
            </div>
            <button onclick="createPoll()" class="cta-btn" style="background:#2ecc71; width:100%; margin-top:15px; border:none; cursor:pointer;"><i class="fas fa-play"></i> Lançar Enquete para a Live</button>
        </div>
    </div>
</div>

<script>
    // Agora usando o caminho absoluto e exato descoberto no diagnóstico!
    const API_URL = '/live-stream/live-stream-api.php';

    function refreshPollStatus() {
        fetch(API_URL + '?action=poll')
            .then(async response => {
                if (!response.ok) throw new Error(`HTTP Status ${response.status}`);
                return response.json();
            })
            .then(data => {
                const container = document.getElementById('adminPollStatus');
                if (!data.active_poll) {
                    container.innerHTML = '<p style="color:#777; margin:0;">Nenhuma enquete ativa no momento.</p>';
                } else {
                    const total = Object.values(data.active_poll.results).reduce((a, b) => a + parseInt(b), 0);
                    let html = `<strong style="font-size: 1.1rem; color:#c084fc;"><i class="fas fa-chart-bar"></i> ${data.active_poll.question}</strong><br><small style="color:#aaa;">${total} votos totais até agora</small><hr style="border-color:rgba(255,255,255,0.1); margin: 10px 0;">`;
                    data.active_poll.options.forEach((opt, idx) => {
                        const qtd = data.active_poll.results[idx] || 0;
                        html += `<div style="font-size:0.9rem; margin-top:8px; color:#fff;">${opt}: <b style="color:#2ecc71;">${qtd} votos</b></div>`;
                    });
                    html += `<button onclick="closePoll(${data.active_poll.id})" class="cta-btn" style="background:#e74c3c; width: 100%; font-size:0.9rem; margin-top:20px; border:none; cursor:pointer;"><i class="fas fa-stop"></i> Encerrar Enquete & Enviar p/ WhatsApp</button>`;
                    container.innerHTML = html;
                }
            }).catch(e => {
                document.getElementById('adminPollStatus').innerHTML = `<p style="color:#e74c3c; margin:0;"><i class="fas fa-exclamation-triangle"></i> Falha: ${e.message}</p>`;
            });
    }

    function createPoll() {
        const q = document.getElementById('pollQuestion').value;
        const o = document.getElementById('pollOptions').value.split('\n').filter(x => x.trim() !== '');
        if (!q || o.length < 2) return alert('Por favor, insira uma pergunta e ao menos 2 opções.');

        const fd = new FormData();
        fd.append('question', q);
        fd.append('options', JSON.stringify(o));
        
        fetch(API_URL + '?action=create_poll', { method: 'POST', body: fd }).then(() => {
            document.getElementById('pollQuestion').value = '';
            document.getElementById('pollOptions').value = '';
            refreshPollStatus();
        });
    }

    function closePoll(id) {
        if (!confirm('Deseja encerrar a enquete agora? O resultado será enviado aos palestrantes.')) return;
        const fd = new FormData();
        fd.append('poll_id', id);
        
        fetch(API_URL + '?action=close_poll', { method: 'POST', body: fd }).then(() => refreshPollStatus());
    }

    setInterval(refreshPollStatus, 5000);
    refreshPollStatus();
</script>

<style>
    .alert { padding: 15px; margin-bottom: 20px; border-radius: 8px; font-weight: 500; }
    .success { background: rgba(46, 204, 113, 0.2); border: 1px solid #2ecc71; color: #2ecc71; }
    .error { background: rgba(231, 76, 60, 0.2); border: 1px solid #e74c3c; color: #e74c3c; }
    .cta-btn { display: inline-flex; justify-content: center; align-items: center; gap: 8px; padding: 12px 24px; font-size: 1rem; font-weight: bold; border-radius: 8px; background: #8e44ad; color: #fff; text-decoration: none; transition: transform 0.2s; }
    .cta-btn:hover { background: #5e3370; transform: translateY(-2px); }
    
    .switch { position: relative; display: inline-block; width: 60px; height: 34px; }
    .switch input { opacity: 0; width: 0; height: 0; }
    .slider { position: absolute; cursor: pointer; top: 0; left: 0; right: 0; bottom: 0; background-color: rgba(255,255,255,0.2); transition: .4s; border-radius: 34px; }
    .slider:before { position: absolute; content: ""; height: 26px; width: 26px; left: 4px; bottom: 4px; background-color: white; transition: .4s; border-radius: 50%; }
    input:checked + .slider { background-color: #2ecc71; }
    input:checked + .slider:before { transform: translateX(26px); }

    .form-group label { display: block; margin-bottom: 8px; font-weight: 600; color: #fff; }
    .form-control { width: 100%; padding: 12px; border-radius: 8px; border: 1px solid rgba(255, 255, 255, 0.2); background: rgba(0, 0, 0, 0.3); color: white; box-sizing: border-box; }
    .form-control:focus { outline: none; border-color: #8e44ad; }

    .phones-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 15px; }
    .glass-card { background: rgba(25, 25, 25, 0.6); backdrop-filter: blur(10px); border: 1px solid rgba(255,255,255,0.1); border-radius: 15px; padding: 20px; }
    .section-title { color: #c084fc; margin-top:0; font-size:1.1rem; margin-bottom:15px; }

    @media (max-width: 768px) {
        .phones-grid, .two-column-grid { grid-template-columns: 1fr; }
    }
</style>

<?php include __DIR__ . '/../vision/includes/footer.php'; ?>