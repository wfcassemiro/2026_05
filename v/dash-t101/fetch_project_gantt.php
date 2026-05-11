<?php
/**
 * fetch_project_gantt.php
 * Endpoint AJAX para carregar o gráfico de Gantt das tarefas de um projeto específico.
 */
date_default_timezone_set('America/Sao_Paulo');
session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/dash_database.php';
require_once __DIR__ . '/../config/dash_functions.php';

if (!isLoggedIn()) {
    echo "Sessão expirada. Por favor, faça login novamente.";
    exit;
}

$user_id = $_SESSION['user_id'];
$project_id = $_GET['id'] ?? null;

if (!$project_id) {
    echo "<div style='color:#ff4d4d;'>Erro: ID do projeto não fornecido.</div>";
    exit;
}

try {
    // 1. Buscar dados do Projeto
    $stmt = $pdo->prepare("SELECT id, title, start_date, deadline FROM dash_projects WHERE id = ? AND user_id = ?");
    $stmt->execute([$project_id, $user_id]);
    $project = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$project) {
        echo "<div style='color:#ff4d4d;'>Erro: Projeto não encontrado ou sem permissão.</div>";
        exit;
    }

    // 2. Buscar Tarefas do Projeto
    $stmt_jobs = $pdo->prepare("SELECT * FROM dash_jobs WHERE project_id = ? ORDER BY id ASC");
    $stmt_jobs->execute([$project_id]);
    $jobs = $stmt_jobs->fetchAll(PDO::FETCH_ASSOC);

    if (empty($jobs)) {
        echo "<div style='text-align:center; padding: 30px; color:#aaa;'>Este projeto não tem tarefas cadastradas para exibir no Gantt.</div>";
        exit;
    }

    // 3. Buscar nomes dos Fornecedores para exibir nas barras
    $stmt_prov = $pdo->prepare("SELECT id, name FROM dash_freelancers WHERE user_id = ?");
    $stmt_prov->execute([$user_id]);
    $providers = $stmt_prov->fetchAll(PDO::FETCH_KEY_PAIR);

    // --- CÁLCULO DAS DATAS DO GANTT ---
    $gantt_start = new DateTime($project['start_date']);
    $gantt_end = new DateTime($project['deadline']);
    
    foreach ($jobs as $j) {
        if (!empty($j['start_date'])) {
            $js = new DateTime($j['start_date']);
            if ($js < $gantt_start) $gantt_start = $js;
        }
        if (!empty($j['deadline'])) {
            $je = new DateTime($j['deadline']);
            if ($je > $gantt_end) $gantt_end = $je;
        }
    }
    
    $gantt_start->modify('-1 day');
    $gantt_end->modify('+2 days');
    
    $total_days = max(1, $gantt_start->diff($gantt_end)->days + 1);
    $min_timeline_width = max(700, 220 + ($total_days * 30)); // Um pouco mais largo para melhor leitura
    $hoje = new DateTime();
    $hoje->setTime(0, 0, 0);

?>
    <div style="margin-bottom: 15px;">
        <h4 style="margin: 0; color: #fff; font-size: 1.1rem;"><?= htmlspecialchars($project['title']) ?></h4>
        <small style="color: #aaa;">
            Período: <?= (new DateTime($project['start_date']))->format('d/m/Y') ?> até <?= (new DateTime($project['deadline']))->format('d/m/Y') ?>
        </small>
    </div>

    <div class="gantt-scroll-area" style="overflow-x: auto; padding-bottom: 10px; border: 1px solid rgba(255,255,255,0.05); border-radius: 8px;">
        <div class="gantt-timeline" style="min-width: <?= $min_timeline_width ?>px; position: relative;">
            
            <div class="gantt-ruler" style="display: flex; border-bottom: 1px solid rgba(255,255,255,0.1); padding-bottom: 8px; margin-left: 220px;">
                <?php 
                $temp_date = clone $gantt_start;
                $hoje_str = $hoje->format('Y-m-d'); 
                for ($i = 0; $i < $total_days; $i++) {
                    $is_today = ($temp_date->format('Y-m-d') === $hoje_str);
                    $day_color = $is_today ? '#c084fc' : 'rgba(255,255,255,0.4)';
                    $font_weight = $is_today ? 'bold' : 'normal';
                    
                    echo '<div style="flex: 1; display: flex; align-items: flex-end; justify-content: center; height: 45px;">';
                    echo '<span style="writing-mode: vertical-rl; transform: rotate(180deg); font-size: 0.65rem; color: '.$day_color.'; font-weight: '.$font_weight.'; line-height: 1; margin: 0; padding: 0;">' . $temp_date->format('d/m') . '</span>';
                    echo '</div>';
                    $temp_date->modify('+1 day');
                }
                ?>
            </div>
            
            <?php 
            $days_to_today = max(0, $gantt_start->diff($hoje)->days);
            $cell_width = 100 / $total_days;
            $today_left_percent = (($days_to_today / $total_days) * 100) + ($cell_width / 2);
            ?>
            <div style="position: absolute; left: 220px; right: 0; top: 0; bottom: 0; pointer-events: none; z-index: 1;">
                <div style="position: absolute; left: <?= $today_left_percent ?>%; top: 55px; bottom: 0; width: 2px; background-color: rgba(192, 132, 252, 0.5); transform: translateX(-50%);"></div>
            </div>

            <div style="margin-top: 15px; padding-bottom: 10px;">
                <?php foreach ($jobs as $job): 
                    $p_start = !empty($job['start_date']) ? new DateTime($job['start_date']) : new DateTime($project['start_date']);
                    $p_end = !empty($job['deadline']) ? new DateTime($job['deadline']) : new DateTime($project['deadline']);
                    $p_start->setTime(0, 0, 0); 
                    $p_end->setTime(0, 0, 0);
                    
                    $draw_start = max($p_start, $gantt_start);
                    $draw_end = min($p_end, $gantt_end);
                    
                    $offset_days = $gantt_start->diff($draw_start)->days;
                    $duration_days = max(1, $draw_start->diff($draw_end)->days + 1);
                    
                    $left_percent = ($offset_days / $total_days) * 100;
                    $width_percent = ($duration_days / $total_days) * 100;
                    
                    // Definição visual (Interna vs Externa)
                    $bg_color = !empty($job['is_internal']) ? '#b388ff' : '#40c4ff'; 
                    $shadow_color = str_replace('rgb', 'rgba', str_replace(')', ', 0.6)', $bg_color));
                    
                    $prov_name = "Equipe Interna";
                    if (!empty($job['provider_id']) && isset($providers[$job['provider_id']])) {
                        $prov_name = $providers[$job['provider_id']];
                    }
                ?>
                <div style="display: flex; align-items: center; margin-bottom: 15px; position: relative; z-index: 2;">
                    <div style="box-sizing: border-box; width: 220px; font-size: 0.8rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; padding-right: 15px;" title="<?= htmlspecialchars($job['service']) ?>">
                        <span style="color: #fff; font-weight: bold;"><?= htmlspecialchars($job['service']) ?></span><br>
                        <small style="color: #aaa; font-size: 0.7rem;"><i class="fas fa-user" style="font-size:0.6rem;"></i> <?= htmlspecialchars($prov_name) ?></small>
                    </div>
                    
                    <div style="flex: 1; position: relative; height: 26px; background: rgba(255,255,255,0.03); border-radius: 6px;">
                        <div style="position: absolute; left: <?= $left_percent ?>%; width: <?= $width_percent ?>%; height: 100%; background: <?= $bg_color ?>; border-radius: 6px; box-shadow: 0 0 8px <?= $shadow_color ?>; display: flex; align-items: center; justify-content: center; font-size: 0.7rem; color: #000; font-weight: bold; overflow: hidden; white-space: nowrap; padding: 0 5px;" title="Início: <?= $p_start->format('d/m/Y') ?> | Prazo: <?= $p_end->format('d/m/Y') ?>">
                            <?= htmlspecialchars($job['quantity']) ?> <?= htmlspecialchars($job['unit']) ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

<?php 
} catch (Exception $e) {
    echo "<div style='color:#ff4d4d;'>Erro ao carregar o gráfico: " . $e->getMessage() . "</div>";
}
?>