<?php
date_default_timezone_set('America/Sao_Paulo');
session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/dash_database.php';
require_once __DIR__ . '/../config/dash_functions.php';

if (!isLoggedIn()) { header('Location: /login.php'); exit; }

$user_id = $_SESSION['user_id'];
$message = '';
$error = '';

// --- AÇÕES ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    
    // Gerar Fatura
    if ($action === 'generate_invoice') {
        $pid = $_POST['project_id'];
        try {
            $check = $pdo->prepare("SELECT id FROM dash_invoices WHERE project_id = ?");
            $check->execute([$pid]);
            if ($check->fetch()) {
                throw new Exception("Este projeto já tem uma fatura gerada.");
            }

            $new_invoice_id = generateInvoiceFromProject($pdo, $pid, $user_id);
            if ($new_invoice_id) {
                $_SESSION['temp_message'] = "Fatura criada!";
                header("Location: view_invoice.php?id=" . $pid . "&type=project"); 
                exit;
            } else {
                $error = "Erro ao gerar fatura.";
            }
        } catch (Exception $e) {
            $error = "Erro: " . $e->getMessage();
        }
    }
    
    // Excluir Projeto
    if ($action === 'delete') {
        $pid = $_POST['project_id'];
        try {
            $pdo->prepare("DELETE FROM dash_interpretation_expenses WHERE project_id = ? AND user_id = ?")->execute([$pid, $user_id]);
            $pdo->prepare("DELETE FROM dash_projects WHERE id = ? AND user_id = ?")->execute([$pid, $user_id]);
            $_SESSION['temp_message'] = "Projeto excluído!";
            header("Location: projects_list.php"); exit;
        } catch (Exception $e) {
            $error = "Erro ao excluir: " . $e->getMessage();
        }
    }

    // Atualizar Status Rápido pelo Gantt
    if ($action === 'update_status') {
        $pid = $_POST['project_id'];
        $new_status = $_POST['status'];
        try {
            // Tenta salvar marcando também a data de atualização (para encurtar o gráfico se finalizado cedo)
            $pdo->prepare("UPDATE dash_projects SET status = ?, updated_at = NOW() WHERE id = ? AND user_id = ?")->execute([$new_status, $pid, $user_id]);
        } catch (Exception $e) {
            // Fallback caso a coluna updated_at não exista no BD
            $pdo->prepare("UPDATE dash_projects SET status = ? WHERE id = ? AND user_id = ?")->execute([$new_status, $pid, $user_id]);
        }
        $_SESSION['temp_message'] = "Status alterado para " . ucfirst(str_replace('_', ' ', $new_status)) . "!";
        
        // Mantém os filtros aplicados ao recarregar
        $query_str = !empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '';
        header("Location: projects_list.php" . $query_str); 
        exit;
    }
}

if (isset($_SESSION['temp_message'])) { $message = $_SESSION['temp_message']; unset($_SESSION['temp_message']); }

// --- BUSCA E FILTROS ---
$search = trim($_GET['search'] ?? '');
$status_filter = $_GET['status'] ?? '';

$sql = "SELECT p.*, c.company as client_name, i.id as invoice_id, i.number as invoice_number 
        FROM dash_projects p 
        LEFT JOIN dash_clients c ON p.client_id = c.id 
        LEFT JOIN dash_invoices i ON i.project_id = p.id
        WHERE p.user_id = ?";
$params = [$user_id];

if ($search) {
    $sql .= " AND (p.title LIKE ? OR p.po_number LIKE ? OR c.company LIKE ?)";
    $term = "%$search%";
    array_push($params, $term, $term, $term);
}

if ($status_filter) {
    $sql .= " AND p.status = ?";
    array_push($params, $status_filter);
}

$sql .= " ORDER BY p.created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$projects = $stmt->fetchAll(PDO::FETCH_ASSOC);

// --- LÓGICA DO GRÁFICO DE GANTT ---
$gantt_period = $_GET['gantt_period'] ?? '1_month';
$hoje = new DateTime();
$hoje->setTime(0, 0, 0); // Normalizar para meia-noite

$start_date = clone $hoje;
$end_date = clone $hoje;

switch ($gantt_period) {
    case '1_week':
        $start_date->modify('-3 days');
        $end_date->modify('+3 days');
        break;
    case '15_days':
        $start_date->modify('-7 days');
        $end_date->modify('+7 days');
        break;
    case '1_month':
        $start_date->modify('-15 days');
        $end_date->modify('+15 days');
        break;
    case '3_months':
        $start_date->modify('-45 days');
        $end_date->modify('+45 days');
        break;
}

$start_str = $start_date->format('Y-m-d');
$end_str = $end_date->format('Y-m-d');
$total_days = $start_date->diff($end_date)->days + 1;

// Cálculo da largura dinâmica para garantir que os dias caibam sem quebrar a proporção
$min_timeline_width = max(800, 220 + ($total_days * 20));

// Filtrar projetos para o Gantt (ignorar cancelados e sem datas)
$gantt_projects = [];
foreach ($projects as $proj) {
    if ($proj['status'] === 'cancelled') continue;
    if (empty($proj['deadline']) || empty($proj['created_at'])) continue;
    
    $p_start = new DateTime($proj['created_at']);
    $p_start->setTime(0, 0, 0);
    $p_end = new DateTime($proj['deadline']);
    $p_end->setTime(0, 0, 0);
    
    // Verifica se o projeto se sobrepõe ao período visível no Gantt
    if ($p_start <= $end_date && $p_end >= $start_date) {
        $gantt_projects[] = $proj;
    }
}

// Ordenar do mais antigo para o mais recente para o Gantt
usort($gantt_projects, function($a, $b) {
    return strtotime($a['created_at']) <=> strtotime($b['created_at']);
});

$page_title = 'Meus Projetos - Dash-T101';
include __DIR__ . '/../vision/includes/head.php';
include __DIR__ . '/../vision/includes/header.php';
include __DIR__ . '/../vision/includes/sidebar.php';
?>

<script src="https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js"></script>

<style>
    .main-content { padding-bottom: 100px; }
    
    /* Header Estilo Card */
    .projects-header-card { 
        background: #6a1b9a; 
        border-radius: 12px; 
        padding: 20px 30px; 
        display: flex; 
        justify-content: space-between; 
        align-items: center; 
        margin-bottom: 25px; 
        box-shadow: 0 4px 15px rgba(0,0,0,0.2);
    }
    .header-title-container { display: flex; align-items: center; gap: 15px; }
    .header-icon { 
        background: rgba(255,255,255,0.15); 
        border-radius: 50%; 
        width: 45px; height: 45px; 
        display: flex; align-items: center; justify-content: center; 
        font-size: 1.2rem; color: #fff; 
    }
    .header-text h2 { margin: 0; color: #fff; font-size: 1.6rem; font-weight: 700; }
    .header-text p { margin: 2px 0 0 0; color: rgba(255,255,255,0.8); font-size: 0.9rem; }
    
    .btn-outline-light {
        color: #fff; text-decoration: none; border: 1px solid rgba(255,255,255,0.8); 
        padding: 8px 16px; border-radius: 20px; font-size: 0.9rem; font-weight: 500;
        transition: all 0.2s; background: transparent; display: inline-flex; align-items: center; gap: 5px;
    }
    .btn-outline-light:hover { background: rgba(255,255,255,0.1); }

    /* Barra de Filtros e Busca */
    .filter-bar { display: flex; align-items: center; gap: 10px; margin-bottom: 25px; flex-wrap: wrap; }
    .vision-input-dark {
        background: rgba(255,255,255,0.05); border: 1px solid rgba(255,255,255,0.2); 
        padding: 10px 15px; border-radius: 20px; color: #fff; outline: none; font-size: 0.9rem;
    }
    .vision-input-dark:focus { border-color: var(--brand-purple); background: rgba(255,255,255,0.1); }
    .search-input { flex: 1; max-width: 350px; }
    
    .btn-filter {
        background: rgba(255,255,255,0.08); color: #fff; border: 1px solid rgba(255,255,255,0.2);
        padding: 10px 18px; border-radius: 20px; cursor: pointer; display: inline-flex; 
        align-items: center; gap: 8px; font-weight: 500; transition: 0.2s; font-size: 0.9rem;
    }
    .btn-filter:hover { background: rgba(255,255,255,0.15); }

    /* Toggles de Visualização */
    .view-toggles { margin-left: auto; display: flex; gap: 8px; }
    .btn-toggle-view {
        background: transparent; color: #aaa; border: 1px solid rgba(255,255,255,0.2);
        width: 40px; height: 40px; border-radius: 10px; cursor: pointer; transition: 0.2s;
        display: flex; align-items: center; justify-content: center; font-size: 1rem;
    }
    .btn-toggle-view.active { background: rgba(255,255,255,0.15); color: #fff; border-color: rgba(255,255,255,0.4); }

    /* Cards Grid View */
    .grid-container {
        display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 20px;
    }
    .project-card {
        background: linear-gradient(145deg, rgba(30, 30, 35, 0.9), rgba(20, 20, 25, 0.9));
        border: 1px solid rgba(255,255,255,0.08); border-radius: 16px; padding: 20px; position: relative;
        box-shadow: 0 4px 12px rgba(0,0,0,0.3); transition: transform 0.2s;
    }
    .project-card:hover { transform: translateY(-3px); border-color: rgba(255,255,255,0.15); }

    .card-status { position: absolute; top: 15px; left: 20px; font-size: 0.65rem; font-weight: 800; text-transform: uppercase; padding: 4px 8px; border-radius: 8px; }
    .card-status.pending { background: rgba(255, 193, 7, 0.15); color: #ffca28; }
    .card-status.in_progress { background: rgba(64, 196, 255, 0.15); color: #40c4ff; }
    .card-status.completed { background: rgba(102, 187, 106, 0.15); color: #66bb6a; }
    .card-status.cancelled { background: rgba(239, 83, 80, 0.15); color: #ef5350; }

    .card-title { text-align: center; color: #fff; margin: 25px 0 10px 0; font-size: 1.1rem; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .card-client { text-align: center; color: #fff; font-size: 0.9rem; margin-bottom: 5px; font-weight: 500; }
    .card-client i { color: #b388ff; margin-right: 5px; }
    .card-deadline { text-align: center; color: #fff; font-size: 0.85rem; margin-bottom: 20px; font-weight: 500; }
    .card-deadline i { color: #b388ff; margin-right: 5px; }

    .card-financials {
        background: rgba(0,0,0,0.3); border-radius: 12px; padding: 15px; display: flex; justify-content: space-between; margin-bottom: 15px; border: 1px solid rgba(255,255,255,0.03);
    }
    .fin-block { text-align: center; flex: 1; }
    .fin-label { font-size: 0.65rem; color: #888; text-transform: uppercase; margin-bottom: 5px; letter-spacing: 0.5px; font-weight: 600; }
    .fin-value-receita { color: #fff; font-weight: 700; font-size: 0.95rem; }
    .fin-value-lucro { color: #66bb6a; font-weight: 700; font-size: 0.95rem; }

    .card-actions { display: flex; gap: 10px; }
    .btn-card-action {
        flex: 1; display: flex; align-items: center; justify-content: center; gap: 5px;
        padding: 10px; border-radius: 10px; font-size: 0.85rem; font-weight: 600; cursor: pointer; text-decoration: none; border: 1px solid transparent; transition: 0.2s;
    }
    .btn-edit { background: rgba(179,136,255,0.08); color: #b388ff; border-color: rgba(179,136,255,0.2); }
    .btn-edit:hover { background: rgba(179,136,255,0.15); }
    .btn-del-card { background: rgba(239,83,80,0.08); color: #ef5350; border-color: rgba(239,83,80,0.2); width: 100%; }
    .btn-del-card:hover { background: rgba(239,83,80,0.15); }

    /* Estilos Tabela (List View) */
    .video-card { background: linear-gradient(145deg, rgba(255, 255, 255, 0.02), rgba(255, 255, 255, 0.05)); border: 1px solid rgba(255, 255, 255, 0.08); border-radius: 20px; margin-bottom: 20px; }
    .vision-table { width: 100%; border-collapse: collapse; }
    .vision-table th { padding: 15px 20px; text-align: left; color: #aaa; border-bottom: 1px solid rgba(255,255,255,0.1); font-size: 0.9rem; }
    .vision-table td { padding: 15px 20px; border-bottom: 1px solid rgba(255,255,255,0.05); color: #fff; }
    .vision-table tr:hover { background: rgba(255,255,255,0.02); }
    .action-btn { width: 34px; height: 34px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; background: rgba(255,255,255,0.05); color: #ccc; border: 0; cursor: pointer; transition: 0.2s; margin-right: 5px; text-decoration: none; }
    .action-btn:hover { background: rgba(255,255,255,0.15); color: #fff; }

    /* Gráfico de Gantt */
    .gantt-wrapper {
        background: rgba(30, 30, 30, 0.8); padding: 20px; border-radius: 12px; 
        margin-bottom: 25px; border: 1px solid rgba(255,255,255,0.1); position: relative;
    }
    .gantt-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px; }
    
    /* Scroll Interativo do Gantt */
    .gantt-scroll-area {
        overflow-x: auto;
        scroll-behavior: smooth;
        padding-bottom: 10px;
    }
    .gantt-scroll-area::-webkit-scrollbar { height: 8px; }
    .gantt-scroll-area::-webkit-scrollbar-track { background: rgba(255,255,255,0.05); border-radius: 10px; }
    .gantt-scroll-area::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.2); border-radius: 10px; }
    .gantt-scroll-area::-webkit-scrollbar-thumb:hover { background: rgba(255,255,255,0.3); }

    /* Setas de Navegação */
    .gantt-nav {
        position: absolute; top: 60%; transform: translateY(-50%);
        background: rgba(0, 0, 0, 0.75); color: #fff; border: 1px solid rgba(192, 132, 252, 0.5);
        border-radius: 50%; width: 40px; height: 40px;
        display: flex; align-items: center; justify-content: center;
        cursor: pointer; z-index: 20; transition: all 0.2s;
        box-shadow: 0 4px 10px rgba(0,0,0,0.5);
    }
    .gantt-nav:hover { background: #c084fc; color: #fff; box-shadow: 0 4px 15px rgba(192, 132, 252, 0.6); }
    .gantt-nav.left { left: 10px; }
    .gantt-nav.right { right: 10px; }

    .gantt-timeline { position: relative; }
    .gantt-ruler { display: flex; border-bottom: 1px solid rgba(255,255,255,0.1); padding-bottom: 8px; margin-left: 220px; }
    .gantt-project-row { display: flex; align-items: center; margin-bottom: 12px; position: relative; z-index: 2; }
    .gantt-project-title { box-sizing: border-box; width: 220px; font-size: 0.8rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; padding-right: 15px; }
    .gantt-project-title a { color: rgba(255,255,255,0.9); text-decoration: none; transition: 0.2s; }
    .gantt-project-title a:hover { color: #c084fc; text-decoration: underline; }
    
    .gantt-bar-bg { flex: 1; position: relative; height: 22px; background: rgba(255,255,255,0.03); border-radius: 6px; }

    /* Estilos do Dropdown do Gantt corrigidos */
    .gantt-status-wrapper {
        position: absolute;
        left: 0;
        width: 100%;
        height: 100%;
        margin: 0;
        display: flex;
        align-items: center;
        padding-left: 8px;
        overflow: hidden;
    }
    .gantt-status-icon {
        color: #000000 !important; /* Força o preto sólido */
        font-size: 0.8rem;
        margin-right: 4px;
        pointer-events: none;
        z-index: 2;
    }
    
    .gantt-status-select {
        background: transparent !important;
        border: none !important;
        color: #000000 !important; /* Força o preto sólido no texto */
        text-shadow: none !important; /* Remove qualquer sombra branca global */
        font-size: 0.75rem;
        font-weight: 800 !important; /* Deixa a fonte mais grossa */
        cursor: pointer;
        outline: none !important;
        box-shadow: none !important;
        padding: 0;
        appearance: none;
        -webkit-appearance: none;
        z-index: 2;
        flex: 1;
    }
    /* Anula totalmente qualquer borda de seleção nativa */
    .gantt-status-select:focus {
        outline: none !important;
        box-shadow: none !important;
        border: none !important;
    }
</style>

<div class="main-content">
    
    <div class="projects-header-card">
        <div class="header-title-container">
            <div class="header-icon">
                <i class="fas fa-list-ul"></i>
            </div>
            <div class="header-text">
                <h2>Lista de Projetos</h2>
                <p>Gerenciamento de faturamento e status de produção.</p>
            </div>
        </div>
        <div>
            <a href="projects.php" class="btn-outline-light"><i class="fas fa-plus"></i> Novo Projeto</a>
        </div>
    </div>

    <?php if ($message): ?><div style="background:#22c55e; color:#fff; padding:15px; border-radius:10px; margin-bottom:20px;"><i class="fas fa-check-circle"></i> <?php echo $message; ?></div><?php endif; ?>
    <?php if ($error): ?><div style="background:#ef4444; color:#fff; padding:15px; border-radius:10px; margin-bottom:20px;"><i class="fas fa-exclamation-triangle"></i> <?php echo $error; ?></div><?php endif; ?>

    <form method="GET" class="filter-bar">
        <input type="hidden" name="gantt_period" value="<?php echo htmlspecialchars($gantt_period); ?>">
        
        <input type="text" name="search" class="vision-input-dark search-input" placeholder="Pesquisar por título, cliente ou PO..." value="<?php echo htmlspecialchars($search); ?>">
        
        <select name="status" class="vision-input-dark" style="min-width: 150px;">
            <option value="">Todos os Status</option>
            <option value="pending" <?php echo ($status_filter === 'pending') ? 'selected' : ''; ?>>Pendente</option>
            <option value="in_progress" <?php echo ($status_filter === 'in_progress') ? 'selected' : ''; ?>>Em andamento</option>
            <option value="completed" <?php echo ($status_filter === 'completed') ? 'selected' : ''; ?>>Concluído</option>
            <option value="cancelled" <?php echo ($status_filter === 'cancelled') ? 'selected' : ''; ?>>Cancelado</option>
        </select>
        
        <button type="submit" class="btn-filter"><i class="fas fa-filter"></i> Filtrar</button>
        
        <div class="view-toggles">
            <button type="button" id="btn-grid-view" class="btn-toggle-view active" title="Visualização em Cards"><i class="fas fa-th-large"></i></button>
            <button type="button" id="btn-list-view" class="btn-toggle-view" title="Visualização em Lista"><i class="fas fa-list"></i></button>
        </div>
    </form>

    <div class="gantt-wrapper">
        <div class="gantt-header">
            <h3 style="color: #c084fc; margin: 0; font-size: 1rem;"><i class="fas fa-stream"></i> Cronograma de Produção</h3>
            <form method="GET" style="margin: 0;">
                <?php foreach($_GET as $key => $val): if($key != 'gantt_period'): ?>
                    <input type="hidden" name="<?= htmlspecialchars($key) ?>" value="<?= htmlspecialchars($val) ?>">
                <?php endif; endforeach; ?>
                <select name="gantt_period" onchange="this.form.submit()" class="vision-input-dark" style="padding: 6px 12px; font-size: 0.85rem;">
                    <option value="1_week" <?= $gantt_period == '1_week' ? 'selected' : '' ?>>1 Semana</option>
                    <option value="15_days" <?= $gantt_period == '15_days' ? 'selected' : '' ?>>15 Dias</option>
                    <option value="1_month" <?= $gantt_period == '1_month' ? 'selected' : '' ?>>1 Mês</option>
                    <option value="3_months" <?= $gantt_period == '3_months' ? 'selected' : '' ?>>3 Meses</option>
                </select>
            </form>
        </div>

        <button class="gantt-nav left" id="btnScrollLeft" style="display: none;"><i class="fas fa-chevron-left"></i></button>
        <button class="gantt-nav right" id="btnScrollRight" style="display: none;"><i class="fas fa-chevron-right"></i></button>

        <div class="gantt-scroll-area" id="ganttScrollArea">
            <div class="gantt-timeline" style="min-width: <?= $min_timeline_width ?>px;">
                <div class="gantt-ruler">
                    <?php 
                    $temp_date = clone $start_date;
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
                $days_to_today = max(0, $start_date->diff($hoje)->days);
                $cell_width = 100 / $total_days;
                $today_left_percent = (($days_to_today / $total_days) * 100) + ($cell_width / 2);
                ?>
                
                <div style="position: absolute; left: 220px; right: 0; top: 0; bottom: 0; pointer-events: none; z-index: 1;">
                    <div style="position: absolute; left: <?= $today_left_percent ?>%; top: 55px; bottom: 0; width: 2px; background-color: rgba(192, 132, 252, 0.5); transform: translateX(-50%);"></div>
                </div>

                <div style="margin-top: 15px;">
                    <?php if (empty($gantt_projects)): ?>
                        <p style="text-align: center; color: rgba(255,255,255,0.5); font-size: 0.85rem;">Nenhum trabalho previsto para o período selecionado.</p>
                    <?php endif; ?>

                    <?php foreach ($gantt_projects as $proj): 
                        $p_start = new DateTime($proj['created_at']);
                        $p_start->setTime(0, 0, 0);
                        
                        $original_deadline = new DateTime($proj['deadline']);
                        $original_deadline->setTime(0, 0, 0);
                        
                        $p_end = clone $original_deadline;

                        // Se concluído, redimensiona a barra para a data real de conclusão (se for menor que o prazo final)
                        if ($proj['status'] === 'completed') {
                            $comp_date_str = !empty($proj['updated_at']) ? $proj['updated_at'] : $hoje->format('Y-m-d');
                            $comp_date = new DateTime($comp_date_str);
                            $comp_date->setTime(0, 0, 0);
                            
                            if ($comp_date < $p_end) {
                                $p_end = $comp_date;
                            }
                        }
                        
                        // Cortar as barras visualmente para não vazarem do escopo do gantt
                        $draw_start = max($p_start, $start_date);
                        $draw_end = min($p_end, $end_date);
                        
                        $offset_days = $start_date->diff($draw_start)->days;
                        $duration_days = $draw_start->diff($draw_end)->days + 1; // +1 inclui o dia atual
                        
                        $left_percent = ($offset_days / $total_days) * 100;
                        $width_percent = ($duration_days / $total_days) * 100;

                        // Lógica Dinâmica de Cor baseada no deadline original planejado
                        if ($proj['status'] === 'completed') {
                            $bg_color = '#10b981'; // Verde
                        } else {
                            $total_proj_days = $p_start->diff($original_deadline)->days;
                            if ($total_proj_days <= 0) $total_proj_days = 1;
                            
                            $elapsed = 0;
                            if ($hoje > $p_start) {
                                $elapsed = $p_start->diff($hoje)->days;
                            }
                            
                            $progress_ratio = $elapsed / $total_proj_days;
                            if ($progress_ratio > 1) $progress_ratio = 1; 
                            if ($progress_ratio < 0) $progress_ratio = 0;
                            
                            $g_val = round(255 * (1 - $progress_ratio));
                            $bg_color = "rgb(255, $g_val, 0)";
                        }
                        
                        $shadow_color = str_replace('rgb', 'rgba', str_replace(')', ', 0.6)', $bg_color));
                    ?>
                    <div class="gantt-project-row">
                        <div class="gantt-project-title" title="<?= htmlspecialchars($proj['title']) ?>">
                            <a href="projects.php?edit=<?= $proj['id'] ?>"><i class="fas fa-link" style="font-size:0.7rem; color:#888; margin-right:3px;"></i><?= htmlspecialchars($proj['title']) ?></a>
                        </div>
                        <div class="gantt-bar-bg">
                            <div style="position: absolute; left: <?= $left_percent ?>%; width: <?= $width_percent ?>%; height: 100%; background: <?= $bg_color ?>; border-radius: 6px; box-shadow: 0 0 8px <?= $shadow_color ?>; transition: 0.3s ease; display: flex; align-items: center;" title="Início: <?= $p_start->format('d/m/Y') ?> | Original: <?= $original_deadline->format('d/m/Y') ?>">
                                
                                <form method="POST" class="gantt-status-wrapper">
                                    <input type="hidden" name="action" value="update_status">
                                    <input type="hidden" name="project_id" value="<?= $proj['id'] ?>">
                                    <i class="fas fa-caret-down gantt-status-icon"></i>
                                    <select name="status" class="gantt-status-select" onchange="this.form.submit()">
                                        <option value="pending" <?= $proj['status']=='pending'?'selected':'' ?> style="color:#000;">Pendente</option>
                                        <option value="in_progress" <?= $proj['status']=='in_progress'?'selected':'' ?> style="color:#000;">Em andamento</option>
                                        <option value="completed" <?= $proj['status']=='completed'?'selected':'' ?> style="color:#000;">Concluído</option>
                                        <option value="cancelled" <?= $proj['status']=='cancelled'?'selected':'' ?> style="color:#000;">Cancelado</option>
                                    </select>
                                </form>

                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
    <div id="grid-view-container" class="grid-container">
        <?php if(empty($projects)): ?>
            <div style="grid-column: 1 / -1; text-align:center; padding:40px; color:#aaa; background: rgba(255,255,255,0.02); border-radius: 15px;">Nenhum projeto encontrado.</div>
        <?php else: ?>
            <?php foreach ($projects as $p): 
                $receita = (float)($p['total_amount'] ?? 0) / 100;
                $imposto = (float)($p['tax_amount'] ?? 0) / 100;
                $custo   = (float)($p['project_cost'] ?? 0);

                $lucro_estimado = $receita - $custo - $imposto;
                $moeda = $p['currency'] ?? 'BRL';
            ?>
            <div class="project-card">
                <div class="card-status <?php echo $p['status']; ?>">
                    <?php echo ucfirst(str_replace('_', ' ', $p['status'])); ?>
                </div>
                
                <h3 class="card-title" title="<?php echo htmlspecialchars($p['title']); ?>">
                    <?php echo htmlspecialchars($p['title']); ?>
                </h3>
                
                <div class="card-client">
                    <i class="fas fa-user-tie"></i> <?php echo htmlspecialchars($p['client_name'] ?? '-'); ?>
                </div>
                
                <div class="card-deadline">
                    <i class="far fa-calendar-alt"></i> Prazo: <?php echo date('d/m/Y', strtotime($p['deadline'])); ?>
                </div>
                
                <div class="card-financials">
                    <div class="fin-block">
                        <div class="fin-label">Receita</div>
                        <div class="fin-value-receita"><?php echo $moeda . ' ' . number_format($receita, 2, ',', '.'); ?></div>
                    </div>
                    <div class="fin-block">
                        <div class="fin-label">Lucro Est.</div>
                        <div class="fin-value-lucro" style="color: <?php echo $lucro_estimado >= 0 ? '#66bb6a' : '#ef5350'; ?>;">
                            R$ <?php echo number_format($lucro_estimado, 2, ',', '.'); ?>
                        </div>
                    </div>
                </div>
                
                <div class="card-actions">
                    <a href="projects.php?edit=<?php echo $p['id']; ?>" class="btn-card-action btn-edit">
                        <i class="fas fa-edit"></i> Editar
                    </a>
                    
                    <form method="POST" style="flex: 1; margin: 0; padding: 0;">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="project_id" value="<?php echo $p['id']; ?>">
                        <button type="submit" class="btn-card-action btn-del-card" onclick="return confirm('Excluir projeto permanentemente?');">
                            <i class="fas fa-trash"></i>
                        </button>
                    </form>
                </div>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <div id="list-view-container" class="video-card" style="display: none;">
        <div style="overflow-x:auto;">
            <table class="vision-table">
                <thead>
                    <tr>
                        <th>Projeto</th>
                        <th>Cliente</th>
                        <th>Status</th>
                        <th>Prazo</th>
                        <th>Receita</th>
                        <th>Lucro Est.</th>
                        <th style="text-align:right;">Ações</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if(empty($projects)): ?>
                        <tr><td colspan="7" style="text-align:center; padding:30px; color:#aaa;">Nenhum projeto encontrado.</td></tr>
                    <?php else: ?>
                        <?php foreach ($projects as $p): 
                            $receita = (float)($p['total_amount'] ?? 0) / 100;
                            $imposto = (float)($p['tax_amount'] ?? 0) / 100;
                            $custo   = (float)($p['project_cost'] ?? 0);
                            
                            $lucro_estimado = $receita - $custo - $imposto;
                            $moeda = $p['currency'] ?? 'BRL';
                        ?>
                        <tr>
                            <td>
                                <strong style="display:block; margin-bottom:3px;"><?php echo htmlspecialchars($p['title']); ?></strong>
                                <?php if($p['po_number']): ?><small style="color:#888;">PO: <?php echo htmlspecialchars($p['po_number']); ?></small><?php endif; ?>
                            </td>
                            <td><?php echo htmlspecialchars($p['client_name'] ?? '-'); ?></td>
                            <td><span class="status-badge status-<?php echo $p['status']; ?>"><?php echo ucfirst(str_replace('_', ' ', $p['status'])); ?></span></td>
                            <td><?php echo date('d/m/Y', strtotime($p['deadline'])); ?></td>
                            <td style="font-family:monospace; font-weight:bold; color: #fff;">
                                <?php echo number_format($receita, 2, ',', '.') . ' ' . $moeda; ?>
                            </td>
                            <td style="font-family:monospace; font-weight:bold; color: <?php echo $lucro_estimado >= 0 ? '#66bb6a' : '#ef5350'; ?>;">
                                R$ <?php echo number_format($lucro_estimado, 2, ',', '.'); ?>
                            </td>
                            <td style="text-align:right;">
                                <button type="button" class="action-btn btn-gantt-modal" data-id="<?php echo $p['id']; ?>" title="Ver Cronograma">
                                    <i class="fas fa-stream"></i>
                                </button>

                                <?php if ($p['invoice_id']): ?>
                                    <a href="view_invoice.php?id=<?php echo $p['id']; ?>&type=project" class="action-btn" style="color: #ffca28;" title="Ver Fatura"><i class="fas fa-eye"></i></a>
                                <?php else: ?>
                                    <form method="POST" style="display:inline;">
                                        <input type="hidden" name="action" value="generate_invoice">
                                        <input type="hidden" name="project_id" value="<?php echo $p['id']; ?>">
                                        <button type="submit" class="action-btn" style="color: #40c4ff;" title="Gerar Fatura" onclick="return confirm('Gerar fatura para este projeto?');"><i class="fas fa-file-invoice-dollar"></i></button>
                                    </form>
                                <?php endif; ?>
                                
                                <a href="projects.php?edit=<?php echo $p['id']; ?>" class="action-btn" title="Editar"><i class="fas fa-edit"></i></a>
                                
                                <form method="POST" style="display:inline;">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="project_id" value="<?php echo $p['id']; ?>">
                                    <button type="submit" class="action-btn" style="color: #ef5350;" title="Excluir" onclick="return confirm('Excluir projeto?');"><i class="fas fa-trash"></i></button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div id="ganttProjectModal" class="modal">
    <div class="modal-box modal-box-large" style="max-width: 90%; width: 1000px;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
            <h3 id="ganttModalTitle">Cronograma do Projeto</h3>
            <div style="display: flex; gap: 10px;">
                <button type="button" id="btnDownloadGantt" class="vision-btn" style="background: #10b981;">
                    <i class="fas fa-download"></i> Salvar Imagem
                </button>
                <button type="button" class="vision-btn vision-btn-secondary" onclick="closeGanttModal()">Fechar</button>
            </div>
        </div>
        <div id="ganttCaptureArea" style="background: #1e1e2d; padding: 20px; border-radius: 8px;">
            <div id="ganttModalContent"></div>
        </div>
    </div>
</div>

<script>
// Função para fechar o modal
function closeGanttModal() {
    document.getElementById('ganttProjectModal').classList.remove('active');
}

document.addEventListener('DOMContentLoaded', () => {
    // Lógica para alternar entre Grid e Lista
    const btnGrid = document.getElementById('btn-grid-view');
    const btnList = document.getElementById('btn-list-view');
    const gridContainer = document.getElementById('grid-view-container');
    const listContainer = document.getElementById('list-view-container');

    const savedView = localStorage.getItem('projectsViewPreference') || 'grid';

    function setView(viewType) {
        if (viewType === 'grid') {
            gridContainer.style.display = 'grid';
            listContainer.style.display = 'none';
            btnGrid.classList.add('active');
            btnList.classList.remove('active');
        } else {
            gridContainer.style.display = 'none';
            listContainer.style.display = 'block';
            btnList.classList.add('active');
            btnGrid.classList.remove('active');
        }
        localStorage.setItem('projectsViewPreference', viewType);
    }

    setView(savedView);

    btnGrid.addEventListener('click', () => setView('grid'));
    btnList.addEventListener('click', () => setView('list'));

    // Lógica de Scroll e Nav Setas do Gantt Principal
    const ganttScrollArea = document.getElementById('ganttScrollArea');
    const btnLeft = document.getElementById('btnScrollLeft');
    const btnRight = document.getElementById('btnScrollRight');

    function checkGanttScroll() {
        if (!ganttScrollArea) return;
        if (ganttScrollArea.scrollLeft > 5) {
            btnLeft.style.display = 'flex';
        } else {
            btnLeft.style.display = 'none';
        }
        const maxScroll = ganttScrollArea.scrollWidth - ganttScrollArea.clientWidth;
        if (ganttScrollArea.scrollLeft < maxScroll - 5) {
            btnRight.style.display = 'flex';
        } else {
            btnRight.style.display = 'none';
        }
    }

    if (ganttScrollArea && btnLeft && btnRight) {
        btnLeft.addEventListener('click', () => { ganttScrollArea.scrollBy({ left: -300, behavior: 'smooth' }); });
        btnRight.addEventListener('click', () => { ganttScrollArea.scrollBy({ left: 300, behavior: 'smooth' }); });
        ganttScrollArea.addEventListener('scroll', checkGanttScroll);
        window.addEventListener('resize', checkGanttScroll);
        setTimeout(checkGanttScroll, 100);
    }

    // Ativação do Modal do Gantt
    document.querySelectorAll('.btn-gantt-modal').forEach(btn => {
        btn.addEventListener('click', function() {
            const projectId = this.getAttribute('data-id');
            const modal = document.getElementById('ganttProjectModal');
            
            // Carregamento via AJAX (endpoint esperado: fetch_project_gantt.php)
            fetch(`fetch_project_gantt.php?id=${projectId}`)
                .then(response => response.text())
                .then(html => {
                    document.getElementById('ganttModalContent').innerHTML = html;
                    modal.classList.add('active');
                })
                .catch(err => {
                    console.error("Erro ao carregar cronograma:", err);
                    alert("Erro ao carregar os dados do cronograma.");
                });
        });
    });

    // Lógica de Download da Imagem do Gantt
    document.getElementById('btnDownloadGantt').addEventListener('click', function() {
        const captureArea = document.getElementById('ganttCaptureArea');
        const btn = this;
        
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Processando...';
        
        html2canvas(captureArea, {
            backgroundColor: '#1e1e2d',
            scale: 2 
        }).then(canvas => {
            const link = document.createElement('a');
            link.download = `gantt-projeto-${Date.now()}.png`;
            link.href = canvas.toDataURL('image/png');
            link.click();
            btn.innerHTML = '<i class="fas fa-download"></i> Salvar Imagem';
        });
    });
});
</script>

<?php include __DIR__ . '/../vision/includes/footer.php'; ?>