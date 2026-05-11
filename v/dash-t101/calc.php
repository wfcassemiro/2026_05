<?php
date_default_timezone_set('America/Sao_Paulo');
session_start();

// Ajuste os includes conforme sua estrutura
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/dash_database.php';
require_once __DIR__ . '/../config/dash_functions.php';

// Verifica login / sessao
if (!isset($_SESSION['user_id']) && function_exists('isLoggedIn') && !isLoggedIn()) {
    header('Location: /login.php');
    exit;
}
if (!isset($_SESSION['user_id'])) {
    header('Location: /login.php');
    exit;
}
$user_id = (int) $_SESSION['user_id'];

try {
    $pdo = new PDO("mysql:host=$host;dbname=$db;charset=utf8mb4", $user, $pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    
    // ATUALIZAÇÃO AUTOMÁTICA DO BANCO: Garante que a nova coluna exista
    try {
        $pdo->exec("ALTER TABLE productivity ADD COLUMN entrega_hora TIME DEFAULT '23:59:00' AFTER entrega");
    } catch (PDOException $e) {
        // Ignora o erro silenciosamente se a coluna já existir
    }
} catch (PDOException $e) {
    die("Erro de conexão: " . $e->getMessage());
}

// Função utilitária refatorada e INCLUSIVA
function calcularDiasEntreDatas($inicio, $fim, $tipo_dias) {
    $dt_inicio = new DateTime($inicio);
    $dt_inicio->setTime(0, 0, 0);
    $dt_fim = new DateTime($fim);
    $dt_fim->setTime(0, 0, 0);
    
    if ($dt_inicio > $dt_fim) return 0;

    if ($tipo_dias === 'Corridos') {
        return $dt_inicio->diff($dt_fim)->days + 1; 
    } else {
        $dias = 0;
        $dt_fim_inclusive = clone $dt_fim;
        $dt_fim_inclusive->modify('+1 day'); 
        $period = new DatePeriod($dt_inicio, new DateInterval('P1D'), $dt_fim_inclusive);
        foreach ($period as $d) {
            $wd = (int)$d->format('w'); 
            if ($wd !== 0 && $wd !== 6) $dias++;
        }
        return $dias;
    }
}

// Flash messages
$flash = ['success' => null, 'error' => null];

// POST handling
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (isset($_POST['acao']) && $_POST['acao'] === 'novo_projeto') {
            $nome = trim($_POST['nome'] ?? '');
            $inicio = $_POST['inicio'] ?? '';
            $entrega = $_POST['entrega'] ?? '';
            $entrega_hora = $_POST['entrega_hora'] ?? '23:59';
            $tipo_dias = $_POST['tipo_dias'] ?? 'Corridos';
            $contagem_inicial = (int)($_POST['contagem_inicial'] ?? 0);
            $palavras_pomodoro_meta = (int)($_POST['palavras_pomodoro_meta'] ?? 0);

            if ($nome === '' || !$inicio || !$entrega || $contagem_inicial <= 0) {
                $flash['error'] = "Preencha todos os campos obrigatórios corretamente.";
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO productivity 
                      (user_id, nome, inicio, entrega, entrega_hora, tipo_dias, contagem_inicial, palavras_pomodoro_meta, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Ativo')
                ");
                $stmt->execute([
                    $user_id, $nome, $inicio, $entrega, $entrega_hora, $tipo_dias, $contagem_inicial, $palavras_pomodoro_meta
                ]);
                $flash['success'] = "Projeto criado.";
            }
        }

        if (isset($_POST['acao']) && $_POST['acao'] === 'atualizar_projeto') {
            $proj_id = (int)($_POST['projeto_id'] ?? 0);
            $nome = trim($_POST['nome'] ?? '');
            $inicio = $_POST['inicio'] ?? '';
            $entrega = $_POST['entrega'] ?? '';
            $entrega_hora = $_POST['entrega_hora'] ?? '23:59';
            $tipo_dias = $_POST['tipo_dias'] ?? 'Corridos';
            $contagem_inicial = (int)($_POST['contagem_inicial'] ?? 0);
            $palavras_pomodoro_meta = (int)($_POST['palavras_pomodoro_meta'] ?? 0);

            if ($proj_id > 0) {
                $stmtUpd = $pdo->prepare("
                    UPDATE productivity SET nome = ?, inicio = ?, entrega = ?, entrega_hora = ?, tipo_dias = ?, contagem_inicial = ?, palavras_pomodoro_meta = ?
                    WHERE id = ? AND user_id = ?
                ");
                $stmtUpd->execute([
                    $nome, $inicio, $entrega, $entrega_hora, $tipo_dias, $contagem_inicial, $palavras_pomodoro_meta,
                    $proj_id, $user_id
                ]);
                $flash['success'] = "Projeto atualizado.";
            }
        }

        if (isset($_POST['acao']) && $_POST['acao'] === 'excluir_projeto') {
            $proj_id = (int)($_POST['projeto_id'] ?? 0);
            if ($proj_id > 0) {
                $stmtDel = $pdo->prepare("DELETE FROM productivity WHERE id = ? AND user_id = ?");
                $stmtDel->execute([$proj_id, $user_id]);
                $flash['success'] = "Projeto excluído.";
            }
        }

        if (isset($_POST['acao']) && $_POST['acao'] === 'concluir_projeto') {
            $proj_id = (int)($_POST['projeto_id'] ?? 0);
            if ($proj_id > 0) {
                $stmtConc = $pdo->prepare("UPDATE productivity SET status = 'Concluído' WHERE id = ? AND user_id = ?");
                $stmtConc->execute([$proj_id, $user_id]);
                $flash['success'] = "Projeto concluído.";
            }
        }

        if (isset($_POST['acao']) && $_POST['acao'] === 'novo_registro') {
            $projeto_id = (int)($_POST['projeto_id'] ?? 0);
            $tipo = $_POST['tipo'] ?? 'Pomodoro';
            $data_ref = $_POST['data_ref'] ?? date('Y-m-d');
            $hora_ref = $_POST['hora_ref'] ?? date('H:i');
            $palavras = (int)($_POST['palavras'] ?? 0);
            
            // Mescla a data com a hora para salvar o timestamp final exato informado pelo usuário
            $criado_em = $data_ref . ' ' . $hora_ref . ':00';

            if ($projeto_id > 0 && $palavras > 0) {
                $stmt_ins = $pdo->prepare("INSERT INTO productivity_records (productivity_id, tipo, data_ref, palavras, criado_em) VALUES (?, ?, ?, ?, ?)");
                $stmt_ins->execute([$projeto_id, $tipo, $data_ref, $palavras, $criado_em]);
                $flash['success'] = "Registro salvo.";
                
                // Mantém o projeto selecionado na sessão para facilitar o próximo lançamento
                $_SESSION['last_projeto_id'] = $projeto_id;
            } else {
                $flash['error'] = "Selecione o projeto e informe palavras > 0.";
            }
        }
    } catch (PDOException $e) {
        error_log("DB Error in calc.php: " . $e->getMessage());
        $flash['error'] = "Ocorreu um erro no servidor ao processar sua requisição: " . $e->getMessage();
    }

    $_SESSION['flash'] = $flash;
    header("Location: " . $_SERVER['PHP_SELF']);
    exit;
}

if (isset($_SESSION['flash'])) {
    $flash = array_merge($flash, $_SESSION['flash']);
    unset($_SESSION['flash']);
}

$editing_project = null;
if (isset($_GET['edit_id'])) {
    $edit_id = (int)$_GET['edit_id'];
    if ($edit_id > 0) {
        $stmt = $pdo->prepare("SELECT * FROM productivity WHERE id = ? AND user_id = ?");
        $stmt->execute([$edit_id, $user_id]);
        $editing_project = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}

$stmt_projetos = $pdo->prepare("
    SELECT p.*, COALESCE((SELECT SUM(pr.palavras) FROM productivity_records pr WHERE pr.productivity_id = p.id),0) AS total_feito
    FROM productivity p
    WHERE p.user_id = ?
    ORDER BY p.status ASC, p.entrega ASC
");
$stmt_projetos->execute([$user_id]);
$projetos = $stmt_projetos->fetchAll(PDO::FETCH_ASSOC);

$hoje = date('Y-m-d');
$amanha = date('Y-m-d', strtotime('+1 day'));

// CÁLCULO DE PRODUÇÃO DO DIA ATUAL
$stmt_hoje = $pdo->prepare("
    SELECT COALESCE(SUM(palavras), 0) FROM productivity_records 
    WHERE productivity_id IN (SELECT id FROM productivity WHERE user_id = ?) 
    AND data_ref = ?
");
$stmt_hoje->execute([$user_id, $hoje]);
$producao_hoje = (int)$stmt_hoje->fetchColumn();

// PREPARAR DADOS PARA O GRÁFICO E TABELA
$chart_labels = [];
$chart_meta_total = [];
$chart_esperado_hoje = [];
$chart_realizado = [];
$chart_colors_meta = [];
$chart_colors_ideal = [];
$chart_colors_realizado = [];

$total_projetos_ativos = 0;
$total_meta_diaria_global = 0;

foreach ($projetos as &$p) {
    $chart_labels[] = $p['nome'];
    $meta = (int)$p['contagem_inicial'];
    $feito = (int)$p['total_feito'];
    $is_concluido = ($p['status'] === 'Concluído');

    $dias_totais = calcularDiasEntreDatas($p['inicio'], $p['entrega'], $p['tipo_dias']);
    if ($dias_totais <= 0) $dias_totais = 1;
    
    $dias_passados = calcularDiasEntreDatas($p['inicio'], $hoje, $p['tipo_dias']);

    if (new DateTime($hoje) < new DateTime($p['inicio'])) {
        $dias_passados = 0;
    } elseif (new DateTime($hoje) > new DateTime($p['entrega'])) {
        $dias_passados = $dias_totais; 
    }

    $esperado_hoje = ceil(($meta / $dias_totais) * $dias_passados);

    $chart_meta_total[] = $meta;
    $chart_esperado_hoje[] = $esperado_hoje;
    $chart_realizado[] = $feito;

    // Cores dinâmicas para o gráfico: verde se concluído, caso contrário cores normais
    if ($is_concluido) {
        $chart_colors_meta[] = 'rgba(46, 204, 113, 0.3)';
        $chart_colors_ideal[] = 'rgba(46, 204, 113, 0.5)';
        $chart_colors_realizado[] = 'rgba(46, 204, 113, 0.9)';
    } else {
        $chart_colors_meta[] = 'rgba(255, 255, 255, 0.1)';
        $chart_colors_ideal[] = 'rgba(241, 196, 15, 0.6)';
        $chart_colors_realizado[] = 'rgba(46, 204, 113, 0.8)';
    }

    // Cálculos da Meta Diária olhando para o futuro (amanhã)
    $falta = $meta - $feito;
    $falta = $falta < 0 ? 0 : $falta;
    
    // Contar a partir do dia seguinte
    $dias_restantes_amanha = calcularDiasEntreDatas($amanha, $p['entrega'], $p['tipo_dias']);
    
    $palavras_dia_amanha = 0;
    if (!$is_concluido) {
        $palavras_dia_amanha = ($dias_restantes_amanha > 0) ? ceil($falta / $dias_restantes_amanha) : ($falta > 0 ? $falta : 0);
        $total_projetos_ativos++;
        $total_meta_diaria_global += $palavras_dia_amanha;
    }

    $p['falta_calculada'] = $falta;
    $p['dias_restantes_amanha'] = $dias_restantes_amanha;
    $p['palavras_dia_amanha'] = $palavras_dia_amanha;
}
unset($p);

$page_title = 'Calculadora de produtividade | Dash-T101';
$page_description = "Gerencie seus projetos, prazos e metas diárias.";

// Inclui a estrutura do Vision Glassmorphism
include __DIR__ . '/../vision/includes/head.php';
include __DIR__ . '/../vision/includes/header.php';
include __DIR__ . '/../vision/includes/sidebar.php';
?>

<style>
    .main-content { padding-bottom: 20px; }
    
    .profile-header-card { display: flex; align-items: center; justify-content: flex-start; padding: 25px; }
    .form-grid-2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px; margin-bottom: 15px; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; font-size: 0.9rem; font-weight: 500; color: var(--text-muted, #a0a0a0); margin-bottom: 8px; }
    
    .vision-input, .vision-select { 
        background: rgba(255, 255, 255, 0.05) !important; 
        backdrop-filter: blur(20px) !important; 
        border: 1px solid rgba(255, 255, 255, 0.1) !important; 
        border-radius: 12px !important; 
        padding: 12px 16px !important; 
        color: var(--text-primary, #fff) !important; 
        font-size: 0.95rem !important; 
        outline: none !important; 
        width: 100%; 
        box-sizing: border-box; 
        transition: all 0.3s ease;
    }
    .vision-input:focus, .vision-select:focus {
        border-color: rgba(142, 68, 173, 0.5) !important;
        box-shadow: 0 0 0 3px rgba(142, 68, 173, 0.15);
    }
    .vision-input.readonly { background: rgba(0, 0, 0, 0.1) !important; color: #888 !important; cursor: not-allowed; }
    
    .vision-btn { 
        padding: 12px 20px; 
        border-radius: 12px; 
        border: 0; 
        cursor: pointer; 
        font-weight: 600; 
        transition: 0.2s; 
        text-decoration: none;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
    }
    .vision-btn-primary {
        background: linear-gradient(135deg, var(--brand-purple, #8e44ad), #4a148c);
        color: #fff;
        box-shadow: 0 4px 15px rgba(142, 68, 173, 0.3);
    }
    .vision-btn-primary:hover { transform: translateY(-2px); box-shadow: 0 6px 20px rgba(142, 68, 173, 0.4); }
    
    .vision-btn-secondary { 
        background: rgba(255, 255, 255, 0.1); 
        color: #fff; 
        border: 1px solid rgba(255, 255, 255, 0.2); 
    }
    .vision-btn-secondary:hover { background: rgba(255, 255, 255, 0.2); }
    
    .vision-btn-success { background: rgba(46, 204, 113, 0.2); color: #2ecc71; border: 1px solid rgba(46, 204, 113, 0.3); }
    .vision-btn-success:hover { background: rgba(46, 204, 113, 0.3); }

    .vision-btn-danger { background: rgba(255, 59, 48, 0.15); color: #ff3b30; border: 1px solid rgba(255, 59, 48, 0.3); }
    .vision-btn-danger:hover { background: rgba(255, 59, 48, 0.25); color: #d70015; }

    .msg-alert { padding: 16px; border-radius: 12px; margin-bottom: 25px; display: flex; align-items: center; gap: 12px; font-weight: 500; backdrop-filter: blur(12px); }
    .msg-success { background: rgba(46, 204, 113, 0.15); border: 1px solid rgba(46, 204, 113, 0.3); color: #2ecc71; }
    .msg-error { background: rgba(255, 59, 48, 0.15); border: 1px solid rgba(255, 59, 48, 0.3); color: #ff3b30; }

    .small-help { font-size: 0.85em; color: var(--text-muted, #888); margin-top: 6px; display: block; }

    .report-table { width: 100%; border-collapse: collapse; margin-top: 15px; color: var(--text-primary, #fff); }
    .report-table th { text-align: left; padding: 15px 12px; border-bottom: 1px solid rgba(255,255,255,0.1); color: var(--text-muted, #a0a0a0); font-size: 0.85rem; font-weight: 600; }
    .report-table td { padding: 15px 12px; border-bottom: 1px solid rgba(255,255,255,0.05); font-size: 0.95rem; vertical-align: middle; }
    .report-table tr:hover { background: rgba(255, 255, 255, 0.02); }

    .chart-container { position: relative; height: 350px; width: 100%; padding: 0 20px 20px 20px; }
</style>

<div class="main-content">

    <div class="video-card profile-header-card" style="background: linear-gradient(135deg, var(--brand-purple, #8e44ad), #4a148c); border: none; margin-bottom: 25px;">
        <div class="header-icon-container" style="background: rgba(255, 255, 255, 0.1); border-radius: 50%; width: 60px; height: 60px; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
            <i class="fas fa-calculator" style="font-size: 1.8rem; color: #fff;"></i>
        </div>
        <div class="header-text-container" style="margin-left: 20px;">
            <h2 style="margin: 0 0 5px 0; padding: 0; font-size: 1.5rem; color: #fff; font-weight: 600; border: none;">Calculadora de produtividade</h2>
            <p style="margin: 0; color: rgba(255, 255, 255, 0.8); font-size: 1rem;">Gerencie seus projetos, prazos e controle sua meta diária.</p>
        </div>
    </div>

    <?php if ($flash['success']): ?>
        <div class="msg-alert msg-success"><i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($flash['success']); ?></div>
    <?php endif; ?>
    <?php if ($flash['error']): ?>
        <div class="msg-alert msg-error"><i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars($flash['error']); ?></div>
    <?php endif; ?>

    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(400px, 1fr)); gap: 25px; margin-bottom: 25px;">
        
        <div class="video-card" style="display: flex; flex-direction: column;">
            <h2 style="padding: 20px 20px 10px 20px; border-bottom: none; margin: 0;">
                <i class="fas <?php echo $editing_project ? 'fa-edit' : 'fa-folder-plus'; ?>"></i> 
                <?php echo $editing_project ? 'Editar projeto' : 'Novo projeto'; ?>
            </h2>
            
            <div style="padding: 0 20px 20px 20px; flex-grow: 1;">
                <form method="POST" id="form-novo-projeto" style="display: flex; flex-direction: column; height: 100%;">
                    <input type="hidden" name="acao" value="<?php echo $editing_project ? 'atualizar_projeto' : 'novo_projeto'; ?>">
                    <?php if ($editing_project): ?>
                        <input type="hidden" name="projeto_id" value="<?php echo (int)$editing_project['id']; ?>">
                    <?php endif; ?>

                    <div class="form-group">
                        <label>Nome do projeto</label>
                        <input type="text" name="nome" class="vision-input" required value="<?php echo $editing_project ? htmlspecialchars($editing_project['nome']) : ''; ?>" placeholder="Ex: Tradução manual técnico">
                    </div>

                    <div class="form-grid-2">
                        <div class="form-group" style="margin-bottom:0;">
                            <label>Início</label>
                            <input type="date" id="inicio" name="inicio" class="vision-input" required value="<?php echo $editing_project ? htmlspecialchars($editing_project['inicio']) : $hoje; ?>">
                        </div>
                        <div class="form-group" style="margin-bottom:0;">
                            <label>Data de Entrega</label>
                            <input type="date" id="entrega" name="entrega" class="vision-input" required value="<?php echo $editing_project ? htmlspecialchars($editing_project['entrega']) : ''; ?>">
                        </div>
                    </div>

                    <div class="form-grid-2">
                        <div class="form-group" style="margin-bottom:0;">
                            <label>Hora limite de Entrega</label>
                            <input type="time" id="entrega_hora" name="entrega_hora" class="vision-input" required value="<?php echo $editing_project ? htmlspecialchars($editing_project['entrega_hora']) : '23:59'; ?>">
                        </div>
                        <div class="form-group" style="margin-bottom:0;">
                            <label>Contagem de dias</label>
                            <select id="tipo_dias" name="tipo_dias" class="vision-select">
                                <?php $sel = $editing_project ? $editing_project['tipo_dias'] : 'Corridos'; ?>
                                <option value="Corridos" <?php echo $sel === 'Corridos' ? 'selected' : ''; ?>>Dias corridos (Seg a Dom)</option>
                                <option value="Úteis" <?php echo $sel === 'Úteis' ? 'selected' : ''; ?>>Dias úteis (Seg a Sex)</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-grid-2">
                        <div class="form-group" style="margin-bottom:0;">
                            <label>Contagem inicial (palavras)</label>
                            <input type="number" id="contagem_inicial" name="contagem_inicial" class="vision-input" required value="<?php echo $editing_project ? (int)$editing_project['contagem_inicial'] : ''; ?>" placeholder="Ex: 15000">
                        </div>
                        <div class="form-group" style="margin-bottom:0;">
                            <label>Meta palavras/pomodoro</label>
                            <input type="number" id="palavras_pomodoro_meta" name="palavras_pomodoro_meta" class="vision-input" required value="<?php echo $editing_project ? (int)$editing_project['palavras_pomodoro_meta'] : ''; ?>" placeholder="Ex: 300">
                        </div>
                    </div>

                    <div class="form-group mt-3">
                        <label>Sugestão de produção diária (estimado)</label>
                        <input type="text" id="sugestao_palavras_dia" class="vision-input readonly" readonly placeholder="—">
                        <span class="small-help"><i class="fas fa-info-circle"></i> Calculado automaticamente com base nas datas e tipo de dias.</span>
                    </div>

                    <div style="display:flex; gap:12px; margin-top: auto; padding-top: 20px;">
                        <button type="submit" class="vision-btn vision-btn-primary" style="flex:1;">
                            <i class="fas <?php echo $editing_project ? 'fa-save' : 'fa-plus'; ?>"></i> 
                            <?php echo $editing_project ? 'Atualizar projeto' : 'Criar projeto'; ?>
                        </button>
                        <?php if ($editing_project): ?>
                            <a href="<?php echo htmlspecialchars($_SERVER['PHP_SELF']); ?>" class="vision-btn vision-btn-secondary">Cancelar</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        </div>

        <div class="video-card" style="display: flex; flex-direction: column;">
            <h2 style="padding: 20px 20px 10px 20px; border-bottom: none; margin: 0;">
                <i class="fas fa-stopwatch"></i> Lançar produção
            </h2>
            
            <div style="padding: 0 20px 20px 20px; flex-grow: 1;">
                <form method="POST" id="form-novo-registro" style="display: flex; flex-direction: column; height: 100%;">
                    <input type="hidden" name="acao" value="novo_registro">

                    <div class="form-group">
                        <label>Selecione o projeto</label>
                        <select name="projeto_id" id="select_projeto" class="vision-select" required>
                            <option value="">Selecione...</option>
                            <?php 
                            $last_selected = $_SESSION['last_projeto_id'] ?? '';
                            foreach ($projetos as $p): 
                                if ($p['status'] === 'Concluído') continue; // Oculta projetos concluídos do select
                                $entrega = htmlspecialchars($p['entrega']);
                                $tipo = htmlspecialchars($p['tipo_dias']);
                                $contagem = (int)$p['contagem_inicial'];
                                $pom = (int)$p['palavras_pomodoro_meta'];
                                $total_feito = (int)$p['total_feito'];
                                $selected = ((int)$p['id'] == (int)$last_selected) ? 'selected' : '';
                            ?>
                                <option value="<?php echo (int)$p['id']; ?>" <?php echo $selected; ?>
                                    data-entrega="<?php echo $entrega; ?>"
                                    data-tipo="<?php echo $tipo; ?>"
                                    data-contagem="<?php echo $contagem; ?>"
                                    data-pomodoro="<?php echo $pom; ?>"
                                    data-totalfeito="<?php echo $total_feito; ?>"
                                >
                                    <?php echo htmlspecialchars($p['nome']); ?> (Entrega: <?php echo date('d/m', strtotime($p['entrega'])); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group" id="painel-info-projeto" style="min-height: 142px; background: rgba(255,255,255,0.03); padding: 16px; border-radius: 8px; border: 1px solid rgba(255,255,255,0.05); border-left: 4px solid var(--brand-purple, #8e44ad); display: flex; flex-direction: column; justify-content: center; transition: all 0.3s ease;">
                        
                        <div id="info-vazio" style="color: var(--text-muted); font-size: 0.95rem; text-align: center;">
                            Selecione um projeto ativo acima para ver a última contagem e o status da meta.
                        </div>

                        <div id="info-preenchido" style="display: none;">
                            <div style="margin-bottom: 15px; font-size: 0.95rem; display: flex; align-items: center; justify-content: space-between;">
                                <div>
                                    <i class="fas fa-info-circle" style="color: var(--brand-purple, #8e44ad); margin-right: 6px;"></i>
                                    Última contagem:
                                </div>
                                <div><strong id="lbl-ultima-contagem" style="color: #fff; font-size: 1.1rem;">0</strong> <span style="font-size: 0.85em; color: #aaa;">palavras</span></div>
                            </div>
                            
                            <div style="border-top: 1px dashed rgba(255,255,255,0.1); padding-top: 12px; font-size: 0.9rem;">
                                <div id="lbl-status-meta" style="color: #fff; font-weight: 500; margin-bottom: 4px;"></div>
                                <div id="sugestao_projeto_detalhe" style="color: var(--text-muted); line-height: 1.4;"></div>
                            </div>
                        </div>
                    </div>

                    <div class="form-grid-2">
                        <div class="form-group" style="margin-bottom:0;">
                            <label>Data de referência</label>
                            <input type="date" name="data_ref" id="data_ref" class="vision-input" value="<?php echo $hoje; ?>">
                        </div>
                        <div class="form-group" style="margin-bottom:0;">
                            <label>Hora do registro</label>
                            <input type="time" name="hora_ref" id="hora_ref" class="vision-input" value="<?php echo date('H:i'); ?>">
                        </div>
                    </div>

                    <div class="form-grid-2">
                        <div class="form-group" style="margin-bottom:0;">
                            <label>Contagem Atual <span style="font-size:0.8em; color:#aaa;">(CAT Tool)</span></label>
                            <input type="number" id="contagem_atual" class="vision-input" placeholder="Ex: 2500">
                        </div>

                        <div class="form-group" style="margin-bottom:0;">
                            <label>Palavras feitas</label>
                            <input type="number" name="palavras" id="palavras_feitas" class="vision-input" placeholder="Ex: 350" required>
                        </div>
                    </div>

                    <div class="form-group" style="margin-bottom:15px; display:none;">
                        <select name="tipo" class="vision-select">
                            <option value="Pomodoro" selected>Pomodoro individual</option>
                            <option value="Diario">Produção do dia inteiro</option>
                        </select>
                    </div>

                    <button type="submit" class="vision-btn vision-btn-success" style="width: 100%; margin-top: auto;">
                        <i class="fas fa-check"></i> Salvar registro
                    </button>
                </form>
            </div>
        </div>
    </div>

    <?php if (count($projetos) > 0): ?>
    <div class="video-card" style="margin-bottom: 25px;">
        <h2 style="padding: 20px 20px 10px 20px; border-bottom: none; margin: 0;">
            <i class="fas fa-chart-line"></i> Expectativa vs. realidade
        </h2>
        <div class="chart-container">
            <canvas id="productivityChart"></canvas>
        </div>
    </div>
    <?php endif; ?>

    <div class="video-card" style="margin-bottom: 25px;">
        <div style="padding: 20px; border-bottom: 1px solid rgba(255,255,255,0.05);">
            <h2 style="margin: 0 0 15px 0; border-bottom: none;"><i class="fas fa-list-ul"></i> Visão geral dos projetos</h2>
            
            <div style="display: flex; gap: 20px; flex-wrap: wrap;">
                <div style="background: rgba(255,255,255,0.05); padding: 12px 20px; border-radius: 8px; border-left: 4px solid var(--brand-purple, #8e44ad); flex: 1; min-width: 200px;">
                    <span style="color: var(--text-muted); font-size: 0.85rem; display: block; margin-bottom: 4px;">Projetos ativos</span>
                    <strong style="font-size: 1.2rem; color: #fff;"><?php echo $total_projetos_ativos; ?></strong>
                </div>
                <div style="background: rgba(46, 204, 113, 0.1); border: 1px solid rgba(46, 204, 113, 0.2); padding: 12px 20px; border-radius: 8px; border-left: 4px solid #2ecc71; flex: 1; min-width: 200px;">
                    <span style="color: #2ecc71; font-size: 0.85rem; display: block; margin-bottom: 4px;">Produção lançada hoje</span>
                    <strong style="font-size: 1.2rem; color: #fff;"><?php echo number_format($producao_hoje, 0, ',', '.'); ?> palavras</strong>
                </div>
                <div style="background: rgba(255,255,255,0.05); padding: 12px 20px; border-radius: 8px; border-left: 4px solid #f1c40f; flex: 1; min-width: 200px;">
                    <span style="color: var(--text-muted); font-size: 0.85rem; display: block; margin-bottom: 4px;">Meta diária global (A partir de amanhã)</span>
                    <strong style="font-size: 1.2rem; color: #fff;"><?php echo number_format($total_meta_diaria_global, 0, ',', '.'); ?> palavras/dia</strong>
                </div>
            </div>
        </div>

        <div style="overflow-x: auto; padding: 0 20px 20px 20px;">
            <table class="report-table">
                <thead>
                    <tr>
                        <th>Projeto</th>
                        <th>Entrega</th>
                        <th>Inicial</th>
                        <th>Feito</th>
                        <th>Falta</th>
                        <th>Dias Restantes</th>
                        <th>Meta diária (Amanhã)</th>
                        <th>Ações</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($projetos as $p):
                        $bg_row = ($p['status'] === 'Concluído') ? 'background: rgba(46, 204, 113, 0.15); border-left: 4px solid #2ecc71;' : '';
                    ?>
                    <tr style="<?php echo $bg_row; ?>">
                        <td><strong><?php echo htmlspecialchars($p['nome']); ?></strong></td>
                        <td><?php echo date('d/m/Y', strtotime($p['entrega'])); ?> às <?php echo substr($p['entrega_hora'] ?? '23:59', 0, 5); ?></td>
                        <td><?php echo number_format($p['contagem_inicial'],0,',','.'); ?></td>
                        <td style="color: #2ecc71; font-weight: bold;"><?php echo number_format($p['total_feito'],0,',','.'); ?></td>
                        <td style="color: #e74c3c; font-weight: bold;"><?php echo number_format($p['falta_calculada'],0,',','.'); ?></td>
                        <td><?php echo ($p['status'] === 'Concluído') ? '—' : $p['dias_restantes_amanha'] . ' dias'; ?></td>
                        <td>
                            <?php if ($p['status'] === 'Concluído'): ?>
                                <span style="color: #2ecc71;"><i class="fas fa-check-double"></i> Concluído</span>
                            <?php else: ?>
                                <span style="background: rgba(255,255,255,0.1); padding: 4px 8px; border-radius: 8px;"><?php echo number_format($p['palavras_dia_amanha'],0,',','.'); ?>/dia</span>
                            <?php endif; ?>
                        </td>
                        <td style="white-space: nowrap;">
                            <?php if ($p['status'] !== 'Concluído'): ?>
                            <form method="POST" style="display:inline" onsubmit="return confirm('Confirmar a conclusão deste projeto? Ele não entrará mais nas metas diárias.');">
                                <input type="hidden" name="acao" value="concluir_projeto">
                                <input type="hidden" name="projeto_id" value="<?php echo (int)$p['id']; ?>">
                                <button type="submit" class="vision-btn vision-btn-success" style="padding: 6px 12px; font-size: 0.85rem;" title="Marcar como Concluído">
                                    <i class="fas fa-check"></i>
                                </button>
                            </form>
                            <?php endif; ?>
                            <a class="vision-btn vision-btn-secondary" style="padding: 6px 12px; font-size: 0.85rem;" href="<?php echo htmlspecialchars($_SERVER['PHP_SELF'] . '?edit_id=' . (int)$p['id']); ?>" title="Editar">
                                <i class="fas fa-pen"></i>
                            </a>
                            <form method="POST" style="display:inline" onsubmit="return confirmarExclusao(this);">
                                <input type="hidden" name="acao" value="excluir_projeto">
                                <input type="hidden" name="projeto_id" value="<?php echo (int)$p['id']; ?>">
                                <button type="submit" class="vision-btn vision-btn-danger" style="padding: 6px 12px; font-size: 0.85rem;" title="Excluir">
                                    <i class="fas fa-trash"></i>
                                </button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (count($projetos) === 0): ?>
                        <tr><td colspan="8" style="text-align: center; padding: 30px; color: var(--text-muted);">Nenhum projeto encontrado. Crie um acima!</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="video-card">
        <h2 style="padding: 20px; border-bottom: 1px solid rgba(255,255,255,0.05); margin: 0;">
            <i class="fas fa-history"></i> Últimos pomodoros lançados
        </h2>
        <div style="overflow-x: auto; padding: 0 20px 20px 20px;">
            <table class="report-table">
                <thead>
                    <tr>
                        <th>Projeto</th>
                        <th>Data/Hora lançamento</th>
                        <th>Palavras feitas</th>
                        <th>Faltam pomodoros</th>
                        <th>Horas est.</th>
                        <th>Dias est.</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $stmt_pomodoros = $pdo->prepare("
                        SELECT r.*, p.nome, p.contagem_inicial
                        FROM productivity_records r
                        JOIN productivity p ON r.productivity_id = p.id
                        WHERE p.user_id = ?
                        ORDER BY r.criado_em DESC LIMIT 10
                    ");
                    $stmt_pomodoros->execute([$user_id]);
                    $pomodoros = $stmt_pomodoros->fetchAll(PDO::FETCH_ASSOC);
                    
                    foreach ($pomodoros as $pom):
                        $stmt_sum = $pdo->prepare("SELECT SUM(palavras) as total FROM productivity_records WHERE productivity_id = ?");
                        $stmt_sum->execute([$pom['productivity_id']]);
                        $row = $stmt_sum->fetch(PDO::FETCH_ASSOC);
                        $feito_atual = (int)($row['total'] ?? 0);
                        $falta_atual = (int)$pom['contagem_inicial'] - $feito_atual;
                        $faltam_pomodoros = $pom['palavras'] > 0 ? $falta_atual / (int)$pom['palavras'] : 0;
                        $faltam_horas = $faltam_pomodoros / 2;
                        $faltam_dias = $faltam_horas / 8;
                    ?>
                        <tr>
                            <td><strong><?php echo htmlspecialchars($pom['nome']); ?></strong></td>
                            <td><?php echo date('d/m/Y H:i', strtotime($pom['criado_em'])); ?></td>
                            <td><span style="color: #2ecc71; font-weight: bold;">+<?php echo number_format($pom['palavras'],0,',','.'); ?></span></td>
                            <td><?php echo number_format($faltam_pomodoros,1,',','.'); ?> <i class="fas fa-stopwatch" style="font-size:0.8em; opacity:0.6;"></i></td>
                            <td><?php echo number_format($faltam_horas,2,',','.'); ?>h</td>
                            <td><?php echo number_format($faltam_dias,2,',','.'); ?> d</td>
                        </tr>
                    <?php endforeach;
                    if (count($pomodoros) === 0): ?>
                        <tr><td colspan="6" style="text-align: center; padding: 30px; color: var(--text-muted);">Nenhum pomodoro recente lançado.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

<script>
// --- Lógica do Gráfico de Expectativa vs Realidade ---
document.addEventListener('DOMContentLoaded', function() {
    const ctx = document.getElementById('productivityChart');
    if (ctx) {
        const labels = <?php echo json_encode($chart_labels); ?>;
        const dataMeta = <?php echo json_encode($chart_meta_total); ?>;
        const dataEsperado = <?php echo json_encode($chart_esperado_hoje); ?>;
        const dataRealizado = <?php echo json_encode($chart_realizado); ?>;

        // Arrays de cores gerados dinamicamente no PHP
        const colorMeta = <?php echo json_encode($chart_colors_meta); ?>;
        const colorIdeal = <?php echo json_encode($chart_colors_ideal); ?>;
        const colorReal = <?php echo json_encode($chart_colors_realizado); ?>;

        new Chart(ctx, {
            type: 'bar',
            data: {
                labels: labels,
                datasets: [
                    {
                        label: 'Meta total',
                        data: dataMeta,
                        backgroundColor: colorMeta,
                        borderColor: 'rgba(255, 255, 255, 0.3)',
                        borderWidth: 1,
                        borderRadius: 6
                    },
                    {
                        label: 'Ideal (até hoje)',
                        data: dataEsperado,
                        backgroundColor: colorIdeal, 
                        borderColor: 'rgba(241, 196, 15, 1)',
                        borderWidth: 1,
                        borderRadius: 6
                    },
                    {
                        label: 'Realizado (até hoje)',
                        data: dataRealizado,
                        backgroundColor: colorReal, 
                        borderColor: 'rgba(46, 204, 113, 1)',
                        borderWidth: 1,
                        borderRadius: 6
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: {
                    y: { 
                        beginAtZero: true, 
                        ticks: { color: 'rgba(255, 255, 255, 0.7)' }, 
                        grid: { color: 'rgba(255, 255, 255, 0.05)' },
                        title: { display: true, text: 'Palavras', color: 'rgba(255, 255, 255, 0.5)' }
                    },
                    x: { 
                        ticks: { color: 'rgba(255, 255, 255, 0.7)' }, 
                        grid: { 
                            display: true, 
                            color: 'rgba(255, 255, 255, 0.1)', 
                            drawBorder: false
                        } 
                    }
                },
                plugins: { 
                    legend: { labels: { color: 'rgba(255, 255, 255, 0.8)' } },
                    tooltip: {
                        mode: 'index',
                        intersect: false,
                        backgroundColor: 'rgba(0,0,0,0.8)',
                        titleColor: '#fff',
                        bodyColor: '#ccc',
                        borderColor: 'rgba(255,255,255,0.1)',
                        borderWidth: 1
                    }
                }
            }
        });
    }
});

// --- Lógica Auxiliar Existente ---
function confirmarExclusao(form) {
    return confirm('Tem certeza que deseja excluir este projeto? Todos os registros associados serão removidos. Esta ação não pode ser desfeita.');
}

function parseDateYMD(s) {
    if (!s) return null;
    var parts = s.split('-');
    if (parts.length !== 3) return null;
    return new Date(parseInt(parts[0],10), parseInt(parts[1],10) - 1, parseInt(parts[2],10));
}

// Essa função no JS também deve espelhar a lógica "inclusiva" do PHP
function diasEntreDatas(startStr, endStr, tipo) {
    var start = parseDateYMD(startStr);
    var end = parseDateYMD(endStr);
    if (!start || !end) return 0;
    
    // Zera horas para comparação justa
    start.setHours(0,0,0,0);
    end.setHours(0,0,0,0);
    
    if (start > end) return 0;
    
    if (tipo === 'Corridos') {
        var ms = end - start;
        return Math.ceil(ms / (1000*60*60*24)) + 1; 
    } else {
        var dias = 0;
        for (var d = new Date(start); d <= end; d.setDate(d.getDate() + 1)) {
            var wd = d.getDay();
            if (wd !== 0 && wd !== 6) dias++;
        }
        return dias;
    }
}

// Sugestão em tempo real - Novo/Editar Projeto
var inicioEl = document.getElementById('inicio');
var entregaEl = document.getElementById('entrega');
var tipoDiasEl = document.getElementById('tipo_dias');
var contagemEl = document.getElementById('contagem_inicial');
var pomodoroMetaEl = document.getElementById('palavras_pomodoro_meta');
var sugestaoEl = document.getElementById('sugestao_palavras_dia');

function atualizarSugestaoNovoProjeto() {
    var inicio = (inicioEl && inicioEl.value) ? inicioEl.value : new Date().toISOString().slice(0,10);
    var entrega = entregaEl ? entregaEl.value : '';
    var tipo = tipoDiasEl ? tipoDiasEl.value || 'Corridos' : 'Corridos';
    var contagem = parseInt((contagemEl && contagemEl.value) ? contagemEl.value : '0', 10);
    if (!entrega || !(contagem > 0)) {
        if (sugestaoEl) sugestaoEl.value = '—';
        return;
    }
    var dias = diasEntreDatas(inicio, entrega, tipo);
    var sugestao = dias > 0 ? Math.ceil(contagem / dias) : contagem;
    if (sugestaoEl) sugestaoEl.value = sugestao + ' palavras/dia (Resta: ' + dias + ' dias)';
}
[inicioEl, entregaEl, tipoDiasEl, contagemEl, pomodoroMetaEl].forEach(function(el){ if (el) el.addEventListener('input', atualizarSugestaoNovoProjeto); });
if (inicioEl && !inicioEl.value) inicioEl.value = new Date().toISOString().slice(0,10);
atualizarSugestaoNovoProjeto();

// --- Lógica do Lançamento e Cálculo de Volume ---
var selectProjeto = document.getElementById('select_projeto');
var painelInfoProjeto = document.getElementById('painel-info-projeto');
var infoVazio = document.getElementById('info-vazio');
var infoPreenchido = document.getElementById('info-preenchido');
var lblStatusMeta = document.getElementById('lbl-status-meta');
var sugestaoProjetoDetalhe = document.getElementById('sugestao_projeto_detalhe');
var dataRefEl = document.getElementById('data_ref');

var contagemAtualEl = document.getElementById('contagem_atual');
var palavrasFeitasEl = document.getElementById('palavras_feitas');
var lblUltimaContagem = document.getElementById('lbl-ultima-contagem');

function parseNumberSafe(v) {
    var n = Number(v);
    return (isNaN(n) ? 0 : n);
}

function atualizarSugestaoECalculos() {
    var opt = selectProjeto && selectProjeto.selectedOptions && selectProjeto.selectedOptions[0];
    
    // Se não houver projeto selecionado, mostra estado vazio
    if (!opt || !opt.value) {
        if (infoVazio) infoVazio.style.display = 'block';
        if (infoPreenchido) infoPreenchido.style.display = 'none';
        if (painelInfoProjeto) painelInfoProjeto.style.borderColor = 'rgba(255,255,255,0.05)';
        return;
    }

    // Com projeto selecionado, preenche os dados
    if (infoVazio) infoVazio.style.display = 'none';
    if (infoPreenchido) infoPreenchido.style.display = 'block';
    if (painelInfoProjeto) painelInfoProjeto.style.borderColor = 'var(--brand-purple, #8e44ad)';

    var entrega = opt.dataset.entrega || '';
    var tipo = opt.dataset.tipo || 'Corridos';
    var contagem = parseNumberSafe(opt.dataset.contagem);
    var totalFeito = parseNumberSafe(opt.dataset.totalfeito);
    var palavrasPomodoro = parseNumberSafe(opt.dataset.pomodoro);

    // 1. Exibir a Última Contagem no painel novo
    if (lblUltimaContagem) {
        lblUltimaContagem.textContent = totalFeito.toLocaleString('pt-BR');
    }

    // 2. Calcular o Volume (Palavras feitas) caso a Contagem Atual esteja preenchida
    if (contagemAtualEl && contagemAtualEl.value) {
        var atual = parseFloat(contagemAtualEl.value);
        if (!isNaN(atual)) {
            var feito = atual - totalFeito;
            if (feito >= 0) {
                palavrasFeitasEl.value = Math.floor(feito); 
            } else {
                palavrasFeitasEl.value = '';
            }
        }
    }

    // 3. Atualizar Status do Projeto (Falta, dias, etc) no painel novo com base em AMANHÃ
    var falta = Math.max(0, contagem - totalFeito);
    
    // Pega o dia de amanhã para a meta
    var dateHoje = (dataRefEl && dataRefEl.value) ? parseDateYMD(dataRefEl.value) : new Date();
    if (!dateHoje) dateHoje = new Date();
    var amanhaDate = new Date(dateHoje);
    amanhaDate.setDate(amanhaDate.getDate() + 1);
    var amanhaIso = amanhaDate.toISOString().slice(0,10);
    
    var dias = 0;
    if (entrega) {
        dias = diasEntreDatas(amanhaIso, entrega, tipo);
    }
    
    var palavrasDia = (dias > 0) ? Math.ceil(falta / dias) : falta;
    if (isNaN(palavrasDia) || !isFinite(palavrasDia)) palavrasDia = 0;
    var pomodorosDia = (palavrasPomodoro > 0) ? ((palavrasDia / palavrasPomodoro).toFixed(1)) : '—';

    if (lblStatusMeta) lblStatusMeta.textContent = 'Meta para amanhã: ' + palavrasDia + ' palavras/dia';
    if (sugestaoProjetoDetalhe) sugestaoProjetoDetalhe.innerHTML = '<i class="fas fa-flag-checkered"></i> Faltam: <strong>' + falta + '</strong> palavras • Restam: <strong>' + dias + '</strong> dias a partir de amanhã • Aprox. <strong>' + pomodorosDia + '</strong> pomodoros/dia';
}

if (selectProjeto) selectProjeto.addEventListener('change', atualizarSugestaoECalculos);
if (contagemAtualEl) contagemAtualEl.addEventListener('input', atualizarSugestaoECalculos);
if (dataRefEl) {
    if (!dataRefEl.value) dataRefEl.value = new Date().toISOString().slice(0,10);
    dataRefEl.addEventListener('change', atualizarSugestaoECalculos);
}

atualizarSugestaoECalculos();
</script>

<?php 
// Inclui o footer do framework
include __DIR__ . '/../vision/includes/footer.php'; 
?>