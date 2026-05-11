<?php
session_start();
require_once 'config/database.php';

if (!hasVideotecaAccess()) {
    header('Location: /login.php');
    exit;
}

$page_title = 'Palestra - Translators101';
$lecture_id = $_GET['id'] ?? null;
$user_id = $_SESSION['user_id'];

if (!$lecture_id) {
    header('Location: /videoteca.php');
    exit;
}

try {
    $stmt = $pdo->prepare("SELECT * FROM lectures WHERE id = ?");
    $stmt->execute([$lecture_id]);
    $lecture = $stmt->fetch();

    if (!$lecture) {
        header('Location: /videoteca.php');
        exit;
    }
} catch (Exception $e) {
    header('Location: /videoteca.php');
    exit;
}

// Buscar progresso inicial unificado
$user_progress_seconds = 0;
try {
    $stmt = $pdo->prepare("SELECT last_watched_seconds FROM access_logs WHERE user_id = ? AND (lecture_id = ? OR resource = ?) AND action IN ('view_lecture', 'watch') ORDER BY last_watched_seconds DESC LIMIT 1");
    $stmt->execute([$user_id, $lecture_id, $lecture['title']]);
    $existing_log = $stmt->fetch();
    if ($existing_log) {
        $user_progress_seconds = (float)$existing_log['last_watched_seconds'];
    }
} catch (Exception $e) { }

// Verificar se já existe certificado
$existing_certificate_id = null;
try {
    $stmt = $pdo->prepare("SELECT id FROM certificates WHERE user_id = ? AND lecture_id = ? ORDER BY created_at DESC LIMIT 1");
    $stmt->execute([$user_id, $lecture_id]);
    $existing_cert = $stmt->fetch();
    if ($existing_cert) $existing_certificate_id = $existing_cert['id'];
} catch (Exception $e) { }

include __DIR__ . '/vision/includes/head.php';
include __DIR__ . '/vision/includes/header.php';
include __DIR__ . '/vision/includes/sidebar.php';
?>

<main class="main-content">
    <div class="video-card">
        <h1 style="margin-bottom: 20px;"><?php echo htmlspecialchars($lecture['title']); ?></h1>
        <div class="video-container" id="videoWrapper">
            <?php 
                // Garantir que o iframe tenha um ID rastreável se o embed_code não trouxer
                $embed = $lecture['embed_code'];
                if (strpos($embed, 'id=') === false) {
                    $embed = str_replace('<iframe', '<iframe id="panda-player"', $embed);
                }
                echo $embed; 
            ?>
        </div>
    </div>

    <div class="video-card">
        <h2><i class="fas fa-certificate"></i> Certificado de Conclusão</h2>
        <div id="certificateStatus" class="certificate-status">
            <?php if ($existing_certificate_id): ?>
                <div class="alert-success">
                    <i class="fas fa-check-circle"></i> Você já tem certificado para esta palestra!
                    <div style="margin-top: 15px;">
                        <a href="/view_certificate_files.php?id=<?php echo $existing_certificate_id; ?>" class="cta-btn"><i class="fas fa-eye"></i> Ver</a>
                        <a href="/download_certificate_files.php?id=<?php echo $existing_certificate_id; ?>" class="cta-btn" style="margin-left: 10px;"><i class="fas fa-download"></i> Baixar</a>
                    </div>
                </div>
            <?php else: ?>
                <div id="certificateMessage" class="alert-warning">
                    <i class="fas fa-hourglass-half"></i> Assista 85% da palestra para liberar o certificado.
                </div>
                <button id="generateCertificateBtn" class="cta-btn" disabled style="margin-top: 15px;">
                    <i class="fas fa-lock"></i> Gerar certificado
                </button>
            <?php endif; ?>
        </div>
    </div>

    <div class="video-card">
        <h2><i class="fas fa-chart-line"></i> Progresso de Visualização</h2>
        <div id="progressText" class="progress-text">Aguardando player...</div>
        <div class="progress-container"><div id="progressBar" class="progress-bar"></div></div>
        <div class="progress-status">
            <div class="status-item"><span>Tempo assistido:</span> <span id="simpleTimerDisplay">0:00</span></div>
            <div class="status-item"><span>Status:</span> <span id="naturalProgress">Pausado</span></div>
        </div>
    </div>
</main>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const LECTURE_ID = <?php echo json_encode($lecture_id); ?>;
    const LECTURE_TITLE = <?php echo json_encode($lecture['title']); ?>;
    const USER_ID = <?php echo json_encode($user_id); ?>;
    const DURATION = <?php echo (int)(($lecture['duration_minutes'] ?? 0) * 60); ?>;
    const REQUIRED = Math.floor(DURATION * 0.85);
    
    let totalWatched = <?php echo $user_progress_seconds; ?>;
    let isPlaying = false;
    let lastPlayerTime = null;

    function formatTime(s) {
        const m = Math.floor(s/60);
        const sec = Math.floor(s%60);
        return m + ":" + String(sec).padStart(2, '0');
    }

    function updateUI() {
        const pct = Math.min((totalWatched / DURATION) * 100, 100);
        document.getElementById('progressText').textContent = `${pct.toFixed(1)}% assistido (${formatTime(totalWatched)} / ${formatTime(DURATION)})`;
        document.getElementById('progressBar').style.width = Math.min((totalWatched / REQUIRED) * 100, 100) + "%";
        document.getElementById('simpleTimerDisplay').textContent = formatTime(totalWatched);

        const btn = document.getElementById('generateCertificateBtn');
        if (totalWatched >= REQUIRED && btn && btn.disabled) {
            btn.disabled = false;
            btn.classList.add('btn-ready');
            btn.innerHTML = '<i class="fas fa-certificate"></i> Gerar Certificado';
            document.getElementById('certificateMessage').innerHTML = '✅ Requisito atingido! Você já pode gerar seu certificado.';
            document.getElementById('certificateMessage').className = 'alert-success';
        }
    }

    async function saveProgress() {
        try {
            await fetch('/config/api/save_simple_progress.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ 
                    lecture_id: LECTURE_ID, 
                    lecture_title: LECTURE_TITLE,
                    user_id: USER_ID, 
                    watched_seconds: Math.floor(totalWatched) 
                })
            });
        } catch (e) { console.error("Erro ao salvar:", e); }
    }

    const btn = document.getElementById('generateCertificateBtn');
    if (btn) {
        btn.onclick = async () => {
            btn.disabled = true;
            btn.innerHTML = 'Gerando...';
            try {
                const res = await fetch('/generate_certificate.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ lecture_id: LECTURE_ID, user_id: USER_ID })
                });
                const data = await res.json();
                if (data.success) {
                    window.open(`/view_certificate_files.php?id=${data.certificate_id}`, '_blank');
                    location.reload();
                } else {
                    alert(data.error || "Erro ao gerar");
                    btn.disabled = false;
                }
            } catch (e) { alert("Erro de conexão."); btn.disabled = false; }
        };
    }

    function connect() {
        // Busca qualquer iframe que pareça ser do Panda
        const iframe = document.querySelector('#videoWrapper iframe');
        if (!iframe) return setTimeout(connect, 500);

        // Se o iframe não tem ID, atribuímos um para a API conseguir rastrear
        if (!iframe.id) iframe.id = "panda-video-" + Math.floor(Math.random() * 1000);
        
        const targetId = iframe.id;

        window.pandascripttag = window.pandascripttag || [];
        window.pandascripttag.push(function () {
            // Inicializa o player usando o ID do elemento DOM diretamente
            const player = new PandaPlayer(targetId, {
                onReady: () => {
                    document.getElementById('naturalProgress').textContent = "Pronto";
                    player.onEvent(e => {
                        if (e.message === 'panda_play') {
                            isPlaying = true;
                            document.getElementById('naturalProgress').textContent = "Assistindo...";
                        }
                        if (e.message === 'panda_pause') {
                            isPlaying = false;
                            document.getElementById('naturalProgress').textContent = "Pausado";
                        }
                        if (e.message === 'panda_timeupdate') {
                            const current = Number(e.currentTime);
                            if (lastPlayerTime !== null && isPlaying) {
                                const diff = current - lastPlayerTime;
                                // Incrementa apenas se o tempo passou naturalmente (sem saltos)
                                if (diff > 0 && diff < 2.5) {
                                    totalWatched += diff;
                                    updateUI();
                                }
                            }
                            lastPlayerTime = current;
                        }
                    });
                }
            });
        });
    }

    // Backup: salva progresso a cada 10 segundos se estiver tocando
    setInterval(() => { if(isPlaying) saveProgress(); }, 10000);

    const s = document.createElement('script');
    s.src = 'https://player.pandavideo.com.br/api.v2.js';
    s.async = true;
    s.onload = connect;
    document.head.appendChild(s);
    updateUI();
});
</script>

<style>
.video-container { position: relative; width: 100%; background: #000; border-radius: 15px; overflow: hidden; margin: 20px 0; aspect-ratio: 16/9; }
.video-container iframe { position: absolute; top: 0; left: 0; width: 100%; height: 100%; border: none; }
.certificate-status { padding: 20px; border-radius: 10px; margin: 20px 0; }
.progress-bar { height: 100%; background: linear-gradient(90deg, #8e44ad, #bd72e8); width: 0%; transition: width 0.3s linear; }
.btn-ready { background: #27ae60 !important; animation: pulse 2s infinite; }
@keyframes pulse { 0% { transform: scale(1); } 50% { transform: scale(1.02); } 100% { transform: scale(1); } }
</style>

<?php include __DIR__ . '/vision/includes/footer.php'; ?>