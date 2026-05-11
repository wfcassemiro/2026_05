<?php
/**
 * projects.php - Versão Abril 2026
 * Funcionalidades: Múltiplas Tarefas, Monolíngue, Cadastro Rápido de Cliente, Auto-Moeda.
 * NOVO: Modal de Despesas de Interpretação, Painel de Resumo Duplo, Câmbio Direto e Gestão de Fornecedores.
 * ATUALIZAÇÃO: Fornecedor "Equipe Interna" com isenção de custos.
 */
date_default_timezone_set('America/Sao_Paulo');
session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/dash_database.php';
require_once __DIR__ . '/../config/dash_functions.php';

if (!isLoggedIn()) {
    header('Location: /login.php');
    exit;
}

$user_id = $_SESSION['user_id'];
$message = '';
$error = '';
$edit_project = null;
$existing_jobs = [];
$existing_expenses = [];

// Adicionar colunas dinamicamente se não existirem
try { $pdo->exec("ALTER TABLE dash_projects ADD COLUMN quotation_id INT(11) DEFAULT NULL AFTER client_id"); } catch (Exception $e) { }
try { $pdo->exec("ALTER TABLE dash_projects ADD COLUMN original_revenue DECIMAL(10,2) DEFAULT 0.00 AFTER total_amount"); } catch (Exception $e) { }
try { $pdo->exec("ALTER TABLE dash_projects ADD COLUMN project_cost DECIMAL(10,2) DEFAULT 0.00 AFTER original_revenue"); } catch (Exception $e) { }
try { $pdo->exec("ALTER TABLE dash_projects ADD COLUMN tax_amount DECIMAL(10,2) DEFAULT 0.00 AFTER project_cost"); } catch (Exception $e) { }
try { $pdo->exec("ALTER TABLE dash_projects ADD COLUMN tax_percentage DECIMAL(5,2) DEFAULT 0.00 AFTER tax_amount"); } catch (Exception $e) { }
try { $pdo->exec("ALTER TABLE dash_projects ADD COLUMN pm_fee DECIMAL(10,2) DEFAULT 0.00 AFTER tax_percentage"); } catch (Exception $e) { }
try { $pdo->exec("ALTER TABLE dash_projects ADD COLUMN pm_fee_type VARCHAR(10) DEFAULT 'fixed' AFTER pm_fee"); } catch (Exception $e) { }
try { $pdo->exec("ALTER TABLE dash_projects ADD COLUMN pm_fee_percentage DECIMAL(10,2) DEFAULT 0.00 AFTER pm_fee_type"); } catch (Exception $e) { }
try { $pdo->exec("ALTER TABLE dash_projects ADD COLUMN pm_fee_in_cost TINYINT(1) DEFAULT 0 AFTER pm_fee_percentage"); } catch (Exception $e) { }
try { $pdo->exec("ALTER TABLE dash_projects ADD COLUMN revenue_currency VARCHAR(3) DEFAULT 'BRL' AFTER pm_fee_in_cost"); } catch (Exception $e) { }
try { $pdo->exec("ALTER TABLE dash_projects ADD COLUMN exchange_rate DECIMAL(10,4) DEFAULT 1.0000 AFTER revenue_currency"); } catch (Exception $e) { }
try { $pdo->exec("ALTER TABLE dash_jobs ADD COLUMN provider_id INT(11) DEFAULT NULL AFTER project_id"); } catch (Exception $e) { }
try { $pdo->exec("ALTER TABLE dash_jobs ADD COLUMN is_internal TINYINT(1) DEFAULT 0 AFTER provider_id"); } catch (Exception $e) { }
try { $pdo->exec("ALTER TABLE dash_projects ADD COLUMN markup_percentage DECIMAL(5,2) DEFAULT 0.00 AFTER pm_fee_in_cost"); } catch (Exception $e) { }
try { $pdo->exec("ALTER TABLE dash_projects ADD COLUMN markup_amount DECIMAL(10,2) DEFAULT 0.00 AFTER markup_percentage"); } catch (Exception $e) { }
// Patch 1: Atualização Estrutural do Banco (Backend)
try { $pdo->exec("ALTER TABLE dash_jobs ADD COLUMN start_date DATE DEFAULT NULL AFTER total_cost"); } catch (Exception $e) { }

// Listas Padrão
$default_services = ['Tradução', 'Revisão', 'Interpretação', 'Localização', 'MTPE', 'Legendagem', 'DTP'];
$default_languages = ['Português', 'Inglês', 'Espanhol', 'Francês', 'Alemão', 'Italiano', 'Chinês'];
$default_units = ['Palavra', 'Hora', 'Lauda', 'Minuto', 'Diária', 'Projeto', 'Página'];
$default_currencies = ['BRL', 'USD', 'EUR', 'GBP'];

$expense_types = [
    'travel' => 'Viagem',
    'accommodation' => 'Hospedagem',
    'food' => 'Alimentação',
    'equipment' => 'Equipamento'
];

// --- PROCESSAMENTO POST ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // --- AJAX: OBTER DADOS DO ORÇAMENTO ---
    if ($action === 'get_quotation') {
        header('Content-Type: application/json');
        try {
            $qid = $_POST['quotation_id'];
            $stmt = $pdo->prepare("SELECT * FROM dash_quotations WHERE id = ? AND user_id = ?");
            $stmt->execute([$qid, $user_id]);
            $q = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($q) {
                echo json_encode([
                    'success' => true,
                    'title' => $q['title'],
                    'client_id' => $q['client_id'],
                    'currency' => $q['currency'],
                    'total_amount' => isset($q['total_amount']) ? (float)$q['total_amount'] : 0,
                    'description' => $q['description'],
                    'items' => json_decode($q['items_data'], true),
                    'providers' => json_decode($q['providers_data'] ?? '[]', true),
                    'client' => json_decode($q['language_pairs'], true),
                    'params' => json_decode($q['service_details'], true)
                ]);
            } else {
                echo json_encode(['success' => false, 'error' => 'Orçamento não encontrado.']);
            }
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }
    
    // --- AJAX: CRIAÇÃO RÁPIDA DE CLIENTE ---
    if ($action === 'client_create_quick') {
        header('Content-Type: application/json');
        try {
            $name = trim($_POST['name'] ?? '');
            if (empty($name)) throw new Exception("Nome da empresa é obrigatório.");
            
            $curr = $_POST['currency'] ?? 'BRL';

            $stmt = $pdo->prepare("INSERT INTO dash_clients (user_id, company, currency) VALUES (?, ?, ?)");
            $stmt->execute([$user_id, $name, $curr]);
            $new_id = $pdo->lastInsertId();
            
            echo json_encode(['success' => true, 'id' => $new_id, 'name' => $name, 'currency' => $curr]);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    // --- AJAX: NOVO FORNECEDOR VIA MODAL ---
    if ($action === 'add_freelancer') {
        header('Content-Type: application/json');
        try {
            $stmt = $pdo->prepare("INSERT INTO dash_freelancers (user_id, name) VALUES (?, ?)");
            $stmt->execute([$user_id, trim($_POST['name'])]);
            $freelancerId = $pdo->lastInsertId();
            
            $stmtRate = $pdo->prepare("INSERT INTO dash_freelancer_rates (user_id, freelancer_id, service, lang_from, lang_to, unit, rate, currency) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $stmtRate->execute([
                $user_id,
                $freelancerId,
                $_POST['service'],
                $_POST['source_lang'] ?? '',
                $_POST['target_lang'] ?? '',
                $_POST['unit'] ?? 'Palavra',
                (float)str_replace(',', '.', $_POST['rate'] ?? '0'),
                $_POST['currency'] ?? 'BRL'
            ]);
            
            echo json_encode([
                'success' => true, 
                'id' => $freelancerId,
                'provider' => [
                    'name' => trim($_POST['name']),
                    'tarefa' => $_POST['service'],
                    'valor_unitario' => $_POST['rate']
                ]
            ]);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    // --- SALVAR PROJETO ---
    if ($action === 'add' || $action === 'edit') {
        $pdo->beginTransaction();
        try {
            $title = $_POST['title'];
            $client_id = !empty($_POST['client_id']) ? $_POST['client_id'] : null;
            $quotation_id = !empty($_POST['quotation_id']) ? $_POST['quotation_id'] : null;
            $po_number = $_POST['po_number'] ?? null;
            $start_date = $_POST['start_date'];
            $deadline = $_POST['deadline'];
            $status = $_POST['status'];
            $currency = $_POST['currency'] ?? 'BRL';
            $description = $_POST['description'] ?? '';
            
            // Faturamento (Receita), Câmbio e Impostos
            $original_revenue = (float)str_replace(['.', ','], ['', '.'], $_POST['original_revenue'] ?? '0');
            $revenue_currency = $_POST['revenue_currency'] ?? 'BRL';
            $exchange_rate = (float)str_replace(',', '.', $_POST['exchange_rate'] ?? '1');
            $project_revenue = (float)str_replace(['.', ','], ['', '.'], $_POST['project_revenue'] ?? '0');
            
            $tax_percentage = (float)str_replace(',', '.', $_POST['tax_percentage'] ?? '0');
            $tax_amount = (float)str_replace(['.', ','], ['', '.'], $_POST['tax_amount'] ?? '0');
            
            $pm_fee_type = $_POST['pm_fee_type'] ?? 'fixed';
            $pm_fee_percentage = (float)str_replace(['.', ','], ['', '.'], $_POST['pm_fee_input'] ?? '0');
            $pm_fee = (float)str_replace(['.', ','], ['', '.'], $_POST['pm_fee'] ?? '0');
            $pm_fee_in_cost = isset($_POST['pm_fee_in_cost']) ? 1 : 0;
            
            // NOVO: Markup
            $markup_percentage = (float)str_replace(',', '.', $_POST['markup_percentage'] ?? '0');
            $markup_amount = (float)str_replace(['.', ','], ['', '.'], $_POST['markup_amount'] ?? '0');

            $calculated_cost = 0;
            if ($pm_fee_in_cost) {
                $calculated_cost += $pm_fee;
            }
            
            if (!isset($_POST['job_service']) || count($_POST['job_service']) == 0) {
                throw new Exception("O projeto deve ter pelo menos um gasto/tarefa associado.");
            }

            for ($i = 0; $i < count($_POST['job_service']); $i++) {
                $prov_val = $_POST['job_provider_id'][$i] ?? '';
                // Custos de Fornecedor Interno são zerados na composição do projeto
                if ($prov_val !== 'internal') {
                    $q = (float)str_replace(',', '.', $_POST['job_quantity'][$i]);
                    $p = (float)str_replace(',', '.', $_POST['job_price'][$i]);
                    $calculated_cost += ($q * $p);
                }
            }

            if (!empty($_POST['expense_amount'])) {
                for ($i = 0; $i < count($_POST['expense_amount']); $i++) {
                    $exp_amount = (float)str_replace(',', '.', $_POST['expense_amount'][$i]);
                    $calculated_cost += $exp_amount;
                }
            }

            $project_id = null;

            if ($action === 'add') {
                $stmt = $pdo->prepare("INSERT INTO dash_projects (user_id, title, client_id, quotation_id, po_number, start_date, deadline, status, currency, total_amount, original_revenue, project_cost, description, tax_amount, tax_percentage, pm_fee, pm_fee_type, pm_fee_percentage, pm_fee_in_cost, markup_percentage, markup_amount, revenue_currency, exchange_rate) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$user_id, $title, $client_id, $quotation_id, $po_number, $start_date, $deadline, $status, $currency, $project_revenue, $original_revenue, $calculated_cost, $description, $tax_amount, $tax_percentage, $pm_fee, $pm_fee_type, $pm_fee_percentage, $pm_fee_in_cost, $markup_percentage, $markup_amount, $revenue_currency, $exchange_rate]);
                $project_id = $pdo->lastInsertId();
                $msg_success = "Projeto criado!";
            } elseif ($action === 'edit') {
                $project_id = $_POST['project_id'];
                $stmt = $pdo->prepare("UPDATE dash_projects SET title=?, client_id=?, quotation_id=?, po_number=?, start_date=?, deadline=?, status=?, currency=?, total_amount=?, original_revenue=?, project_cost=?, description=?, tax_amount=?, tax_percentage=?, pm_fee=?, pm_fee_type=?, pm_fee_percentage=?, pm_fee_in_cost=?, markup_percentage=?, markup_amount=?, revenue_currency=?, exchange_rate=? WHERE id=? AND user_id=?");
                $stmt->execute([$title, $client_id, $quotation_id, $po_number, $start_date, $deadline, $status, $currency, $project_revenue, $original_revenue, $calculated_cost, $description, $tax_amount, $tax_percentage, $pm_fee, $pm_fee_type, $pm_fee_percentage, $pm_fee_in_cost, $markup_percentage, $markup_amount, $revenue_currency, $exchange_rate, $project_id, $user_id]);
                
                $stmt_del = $pdo->prepare("DELETE FROM dash_jobs WHERE project_id = ? AND user_id = ?");
                $stmt_del->execute([$project_id, $user_id]);
                
                $stmt_del_exp = $pdo->prepare("DELETE FROM dash_interpretation_expenses WHERE project_id = ? AND user_id = ?");
                $stmt_del_exp->execute([$project_id, $user_id]);
                
                $msg_success = "Projeto atualizado!";
            }

            // Patch 1 Aplicado: Lógica de Salvamento das Tarefas Corrigida
            // 3. Salvar Tarefas/Custos
            $stmt_job = $pdo->prepare("INSERT INTO dash_jobs (user_id, project_id, provider_id, is_internal, service, lang_from, lang_to, quantity, unit, price_per_unit, total_cost, start_date, deadline) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

            for ($i = 0; $i < count($_POST['job_service']); $i++) {
                $provider_val = $_POST['job_provider_id'][$i] ?? '';
                $is_internal = ($provider_val === 'internal') ? 1 : 0;
                $provider_id = (is_numeric($provider_val) && $provider_val > 0) ? $provider_val : null;
                
                $service = $_POST['job_service'][$i];
                
                $is_mono = isset($_POST['job_is_monolingual'][$i]) && $_POST['job_is_monolingual'][$i] == '1';
                $l_from = $is_mono ? null : ($_POST['job_lang_from'][$i] ?? null);
                $l_to   = $_POST['job_lang_to'][$i] ?? null;
                $qty    = (float)str_replace(',', '.', $_POST['job_quantity'][$i]);
                $unit   = $_POST['job_unit'][$i];
                $price  = (float)str_replace(',', '.', $_POST['job_price'][$i]);
                
                // Captura as duas datas (início e fim). Se vazias, herdam as datas do projeto.
                $job_start_date = !empty($_POST['job_start_date'][$i]) ? $_POST['job_start_date'][$i] : $start_date;
                $job_deadline = !empty($_POST['job_deadline'][$i]) ? $_POST['job_deadline'][$i] : $deadline;
                
                // Se for equipe interna, mantemos o total_cost gravado na linha como 0 para ser consistente com o project_cost calculado
                $row_total = $is_internal ? 0 : ($qty * $price);

                if (!empty($service) && $qty > 0) {
                    $stmt_job->execute([$user_id, $project_id, $provider_id, $is_internal, $service, $l_from, $l_to, $qty, $unit, $price, $row_total, $job_start_date, $job_deadline]);
                }
            }

            // 4. Salvar Despesas Adicionais
            if (!empty($_POST['expense_type'])) {
                $stmt_exp = $pdo->prepare("INSERT INTO dash_interpretation_expenses (user_id, project_id, expense_type, description, amount, paid_by) VALUES (?, ?, ?, ?, ?, ?)");
                
                for ($i = 0; $i < count($_POST['expense_type']); $i++) {
                    $exp_type = $_POST['expense_type'][$i];
                    $exp_desc = trim($_POST['expense_description'][$i] ?? '');
                    $exp_amount = (float)str_replace(',', '.', $_POST['expense_amount'][$i]);
                    $exp_paid_by = $_POST['expense_paid_by'][$i] ?? 'client';
                    
                    if ($exp_amount > 0) {
                        $stmt_exp->execute([$user_id, $project_id, $exp_type, $exp_desc, $exp_amount, $exp_paid_by]);
                    }
                }
            }

            $pdo->commit();
            $_SESSION['temp_message'] = $msg_success;
            header("Location: projects_list.php");
            exit;

        } catch (Exception $e) {
            $pdo->rollBack();
            $error = "Erro ao salvar: " . $e->getMessage();
        }
    }
}

// --- Carregar Dados ---
if (isset($_GET['edit'])) {
    $pid = $_GET['edit'];
    $stmt = $pdo->prepare("SELECT * FROM dash_projects WHERE id = ? AND user_id = ?");
    $stmt->execute([$pid, $user_id]);
    $edit_project = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($edit_project) {
        $stmt_jobs = $pdo->prepare("SELECT * FROM dash_jobs WHERE project_id = ? ORDER BY id ASC");
        $stmt_jobs->execute([$pid]);
        $existing_jobs = $stmt_jobs->fetchAll(PDO::FETCH_ASSOC);
        
        $stmt_exp = $pdo->prepare("SELECT * FROM dash_interpretation_expenses WHERE project_id = ? AND user_id = ? ORDER BY id ASC");
        $stmt_exp->execute([$pid, $user_id]);
        $existing_expenses = $stmt_exp->fetchAll(PDO::FETCH_ASSOC);
    } else { header("Location: projects.php"); exit; }
}

$stmt_cli = $pdo->prepare("SELECT id, company, currency FROM dash_clients WHERE user_id = ? ORDER BY company ASC");
$stmt_cli->execute([$user_id]);
$clients = $stmt_cli->fetchAll(PDO::FETCH_ASSOC);

$stmt_quot = $pdo->prepare("SELECT id, title, total_amount, currency, status FROM dash_quotations WHERE user_id = ? ORDER BY updated_at DESC LIMIT 50");
$stmt_quot->execute([$user_id]);
$quotations = $stmt_quot->fetchAll(PDO::FETCH_ASSOC);

// Carregar Fornecedores e Taxas (Mapeamento para JS)
$providersDataMap = [];
$providersList = [];
try {
    $stmt = $pdo->prepare("
        SELECT f.id, f.name, r.service, r.rate 
        FROM dash_freelancers f
        LEFT JOIN dash_freelancer_rates r ON f.id = r.freelancer_id
        WHERE f.user_id = ?
        ORDER BY f.name ASC, r.service ASC
    ");
    $stmt->execute([$user_id]);
    $rawProviders = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    foreach ($rawProviders as $row) {
        $fId = $row['id'];
        if (!isset($providersDataMap[$fId])) {
            $providersDataMap[$fId] = [
                'id' => $fId,
                'name' => $row['name'],
                'services' => []
            ];
            $providersList[] = ['id' => $fId, 'name' => $row['name']];
        }
        if (!empty($row['service'])) {
            $providersDataMap[$fId]['services'][] = [
                'service' => $row['service'],
                'rate' => $row['rate']
            ];
        }
    }
} catch (PDOException $e) { }

$page_title = $edit_project ? 'Editar Projeto' : 'Novo Projeto';
include __DIR__ . '/../vision/includes/head.php';
include __DIR__ . '/../vision/includes/header.php';
include __DIR__ . '/../vision/includes/sidebar.php';
?>

<style>
    .main-content { padding-bottom: 100px; }
    .video-card { background: linear-gradient(145deg, rgba(255, 255, 255, 0.02), rgba(255, 255, 255, 0.05)); border: 1px solid rgba(255, 255, 255, 0.08); border-radius: 20px; margin-bottom: 20px; }
    .video-card > h2 { margin: 0; padding: 25px 30px 20px; font-size: 1.3rem; font-weight: 600; color: var(--text-primary); border-bottom: 1px solid rgba(255, 255, 255, 0.06); display: flex; gap: 10px; align-items: center; }
    .profile-header-card { display: flex; align-items: center; justify-content: center; background: linear-gradient(135deg, var(--brand-purple), #4a148c); padding: 20px; }
    .header-icon-container { background: rgba(255,255,255,0.1); border-radius: 50%; width: 60px; height: 60px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .header-text-container { margin-left: 20px; }
    .header-text-container h2 { margin: 0; font-size: 1.5rem; color: #fff; }
    
    .vision-form { padding: 30px; }
    .form-row-flex { display: flex; flex-wrap: wrap; gap: 20px; margin-bottom: 20px; }
    .form-group { display: flex; flex-direction: column; gap: 8px; flex: 1; min-width: 200px; }
    .form-group label { font-weight: 600; color: var(--text-secondary); font-size: 0.9rem; }
    .vision-input, .vision-select { background: rgba(0,0,0,0.2); border: 1px solid rgba(255,255,255,0.1); border-radius: 12px; padding: 12px 16px; color: var(--text-primary); font-size: 0.95rem; width: 100%; box-sizing: border-box; }
    
    .input-with-btn { display: flex; gap: 5px; width: 100%; }
    .btn-add-mini { width: 42px; height: 42px; flex-shrink: 0; background: rgba(255,255,255,0.1); border: 1px solid rgba(255,255,255,0.1); color: #fff; border-radius: 10px; cursor: pointer; display: flex; align-items: center; justify-content: center; font-size: 1.1rem; transition: 0.2s; }
    .btn-add-mini:hover { background: var(--brand-purple); border-color: var(--brand-purple); }

    .tasks-section { margin-top: 30px; }
    .task-row { display: flex; flex-wrap: wrap; gap: 15px; align-items: flex-end; padding: 20px; background: rgba(255,255,255,0.03); border-radius: 12px; border: 1px solid rgba(255,255,255,0.05); margin-bottom: 15px; animation: fadeIn 0.3s; }
    .task-row .vision-input, .task-row .vision-select { height: 42px; padding: 0 12px; font-size: 0.9rem; display: flex; align-items: center; }

    .task-group { flex: 1; min-width: 140px; display: flex; flex-direction: column; gap: 5px; }
    .task-group-large { flex: 2; min-width: 200px; }
    .task-group-small { flex: 0.8; min-width: 100px; }
    .task-label { font-size: 0.8rem; color: #aaa; font-weight: 500; }

    .mono-check-wrapper { flex-basis: 100%; margin-top: 0; margin-bottom: 4px; display: flex; align-items: center; gap: 8px; font-size: 0.85rem; color: #aaa; cursor: pointer; }
    .mono-check-wrapper input { accent-color: var(--brand-purple); width: 16px; height: 16px; cursor: pointer; }

    .vision-btn { background: var(--brand-purple); color: #fff; border: 0; border-radius: 20px; padding: 12px 24px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; gap: 8px; }
    .vision-btn:hover { transform: translateY(-2px); box-shadow: 0 4px 12px rgba(0,0,0,0.3); }
    .vision-btn-secondary { background: rgba(255,255,255,0.1); color: #fff; }
    .vision-btn-secondary:hover { background: rgba(255,255,255,0.2); }
    
    .btn-remove-task { width: 42px; height: 42px; background: rgba(255, 59, 48, 0.1); border: 1px solid rgba(255, 59, 48, 0.3); color: #ff3b30; border-radius: 10px; cursor: pointer; display: flex; align-items: center; justify-content: center; transition: 0.2s; flex-shrink: 0; }
    .btn-remove-task:hover { background: #ff3b30; color: #fff; }

    @keyframes fadeIn { from { opacity: 0; transform: translateY(-5px); } to { opacity: 1; transform: translateY(0); } }

    .modal { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.7); z-index: 9999; display: none; align-items: center; justify-content: center; backdrop-filter: blur(5px); }
    .modal.active { display: flex; }
    .modal-box { background: #1e1e2d; padding: 25px; border-radius: 16px; width: 100%; max-width: 400px; border: 1px solid rgba(255,255,255,0.1); box-shadow: 0 20px 50px rgba(0,0,0,0.5); }
    .modal-box h3 { margin-top: 0; color: #fff; margin-bottom: 20px; }
    .modal-actions { display: flex; justify-content: flex-end; gap: 10px; margin-top: 20px; }
    .modal-box-large { max-width: 750px; max-height: 85vh; overflow-y: auto; }
    .expenses-table { width: 100%; border-collapse: collapse; }
    .expenses-table th { text-align: left; padding: 10px 8px; font-size: 0.8rem; color: #aaa; font-weight: 600; text-transform: uppercase; border-bottom: 1px solid rgba(255,255,255,0.1); }
    .expenses-table td { padding: 8px; vertical-align: middle; }

    .btn-interpretation-expenses { display: none; width: 100%; flex-basis: 100%; margin-top: 2px; padding: 10px 16px; font-size: 0.85rem; background: rgba(255, 152, 0, 0.12); border: 1px dashed rgba(255, 152, 0, 0.35); color: #ffb74d; border-radius: 10px; cursor: pointer; transition: 0.2s; align-items: center; justify-content: center; gap: 8px; white-space: nowrap; text-align: center; }
    .btn-interpretation-expenses.visible { display: flex; }
    .btn-interpretation-expenses:hover { background: rgba(255, 152, 0, 0.25); border-style: solid; }
    .btn-interpretation-expenses .expense-badge { background: #ff9800; color: #000; font-size: 0.7rem; font-weight: 700; padding: 1px 6px; border-radius: 10px; margin-left: 4px; }
    #expensesHiddenContainer { display: none; }
</style>

<div class="main-content">

    <div class="video-card profile-header-card">
        <div class="header-icon-container"><i class="fas fa-folder-open" style="font-size: 1.8rem; color: #fff;"></i></div>
        <div class="header-text-container">
            <h2><?php echo $edit_project ? 'Editar Projeto' : 'Novo Projeto'; ?></h2>
            <p>Gerencie as informações financeiras e tarefas de fornecedores do projeto.</p>
        </div>
    </div>

    <div class="report-nav-buttons" style="margin-bottom: 20px; display: flex; gap: 10px;">
        <a href="index.php" class="vision-btn vision-btn-secondary"><i class="fas fa-home"></i> Voltar</a>
        <a href="projects_list.php" class="vision-btn vision-btn-secondary"><i class="fas fa-list-ul"></i> Ver Projetos</a>
    </div>

    <?php if ($error): ?><div class="alert-error" style="background:#ef4444;color:#fff;padding:15px;border-radius:10px;margin-bottom:20px;"><i class="fas fa-exclamation-triangle"></i> <?php echo $error; ?></div><?php endif; ?>

    <form method="POST" action="projects.php" class="vision-form" id="projectForm" style="padding: 0;">
        <input type="hidden" name="action" value="<?php echo $edit_project ? 'edit' : 'add'; ?>">
        <?php if ($edit_project): ?>
            <input type="hidden" name="project_id" value="<?php echo $edit_project['id']; ?>">
        <?php endif; ?>

        <div class="video-card" style="background: linear-gradient(135deg, rgba(124, 77, 255, 0.1), rgba(74, 20, 140, 0.1)); border: 1px dashed rgba(124, 77, 255, 0.4);">
            <div style="padding: 25px 30px; display: flex; gap: 20px; align-items: center; flex-wrap: wrap;">
                <div style="flex: 2; min-width: 300px;">
                    <label style="color: #c4b5fd; font-weight: 600; font-size: 1.1rem; display: block; margin-bottom: 10px;"><i class="fas fa-file-import"></i> Iniciar a partir de um Orçamento Salvo</label>
                    <select name="quotation_id" id="quotationSelect" class="vision-select" style="border-color: rgba(124, 77, 255, 0.4); font-size: 1.05rem; height: 48px;">
                        <option value="">Selecione um orçamento...</option>
                        <?php foreach ($quotations as $q): ?>
                            <option value="<?php echo $q['id']; ?>" <?php echo ($edit_project && isset($edit_project['quotation_id']) && $edit_project['quotation_id'] == $q['id']) ? 'selected' : ''; ?>>
                                #<?php echo $q['id']; ?> - <?php echo htmlspecialchars($q['title']); ?> <?php echo $q['status'] === 'draft' ? '(Rascunho)' : ''; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <small style="color: #aaa; margin-top: 8px; display: block;">Vincular um orçamento sincroniza o faturamento (moeda e valor aprovado) e preenche os gastos com os fornecedores previstos.</small>
                </div>
                <div style="flex: 1; display: flex; justify-content: center; align-items: center; border-left: 1px solid rgba(255,255,255,0.1); padding-left: 20px;">
                    <div style="text-align: center;">
                        <span style="color: #aaa; font-size: 0.9rem; display: block; margin-bottom: 10px;">Ou crie do zero:</span>
                        <button type="button" class="vision-btn" onclick="focusValorAprovado()" style="background: var(--brand-purple); padding: 12px 25px; font-size: 1.05rem;">
                            <i class="fas fa-plus"></i> Novo Projeto
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div class="video-card" style="background: linear-gradient(135deg, rgba(124, 77, 255, 0.15), rgba(74, 20, 140, 0.15)); border: 1px solid rgba(124, 77, 255, 0.3);">
            <h2 style="border-bottom: none; padding-bottom: 10px;"><i class="fas fa-chart-line"></i> Resumo Financeiro do Projeto</h2>
            
            <div class="form-row-flex" style="padding: 0 30px 15px 30px;">
                <div id="valorAprovadoCard" style="flex: 1; background: rgba(0,0,0,0.2); padding: 15px; border-radius: 12px; border: 1px solid rgba(255,255,255,0.05); transition: box-shadow 0.4s ease, border-color 0.4s ease;">
                    <label style="font-size: 0.85rem; color: #aaa; font-weight: 600; display: block; margin-bottom: 5px;">Valor aprovado</label>
                    <div style="display: flex; gap: 10px;">
                        <select name="revenue_currency" id="revenueCurrency" class="vision-select" style="width: 90px; font-weight:bold;" onchange="calculateFinancials()">
                            <?php foreach ($default_currencies as $curr): ?>
                                <option value="<?php echo $curr; ?>" <?php echo ($edit_project && isset($edit_project['revenue_currency']) && $edit_project['revenue_currency'] == $curr) ? 'selected' : ''; ?>><?php echo $curr; ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input type="text" name="original_revenue" id="originalRevenue" class="vision-input" style="font-size: 1.2rem; font-weight: bold; height: 45px; width: 100%;" value="<?php echo $edit_project ? number_format($edit_project['original_revenue'] ?? $edit_project['total_amount'], 2, ',', '') : ''; ?>" placeholder="0,00" oninput="calculateFinancials()">
                    </div>
                </div>

                <div style="flex: 1; background: rgba(0,0,0,0.2); padding: 15px; border-radius: 12px; border: 1px solid rgba(255,255,255,0.05); display: <?php echo ($edit_project && isset($edit_project['revenue_currency']) && $edit_project['revenue_currency'] !== 'BRL') ? 'block' : 'none'; ?>;" id="exchangeRateContainer">
                    <label style="font-size: 0.85rem; color: #aaa; font-weight: 600; display: block; margin-bottom: 5px;">Taxa de câmbio (p/ BRL)</label>
                    <input type="text" name="exchange_rate" id="exchangeRate" class="vision-input" style="height: 45px; font-size: 1.2rem;" value="<?php echo $edit_project ? number_format($edit_project['exchange_rate'] ?? 1, 4, ',', '') : '1,0000'; ?>" oninput="calculateFinancials()" placeholder="Ex: 5,20">
                </div>

                <div style="flex: 1; background: rgba(0,0,0,0.2); padding: 15px; border-radius: 12px; border: 1px solid rgba(255,255,255,0.05);">
                    <label style="font-size: 0.85rem; color: #aaa; font-weight: 600; display: block; margin-bottom: 5px;">Impostos (Custo)</label>
                    <div style="display: flex; align-items: center; gap: 10px;">
                        <div style="display: flex; align-items: center; gap: 5px;">
                            <input type="text" name="tax_percentage" id="taxPercentage" class="vision-input" style="width: 80px; height:45px; text-align:center;" value="<?php echo $edit_project ? number_format($edit_project['tax_percentage'] ?? 0, 2, ',', '') : ''; ?>" placeholder="0,00" oninput="calculateFinancials()"> <span style="color:#aaa; font-weight:bold;">%</span>
                        </div>
                        <span id="displayTaxAmount" style="color: #ffb74d; font-weight: bold; font-size: 1.1rem; padding-left:10px;">R$ 0,00</span>
                        <input type="hidden" name="tax_amount" id="taxAmountInput" value="<?php echo $edit_project['tax_amount'] ?? 0; ?>">
                    </div>
                </div>

                <div style="flex: 1.5; background: rgba(0,0,0,0.2); padding: 15px; border-radius: 12px; border: 1px solid rgba(255,255,255,0.05);">
                    <label style="font-size: 0.85rem; color: #aaa; font-weight: 600; display: block; margin-bottom: 5px;">Taxa de gerenciamento de projeto</label>
                    <div style="display: flex; align-items: center; gap: 10px; margin-bottom: 8px;">
                        <select name="pm_fee_type" id="pmFeeType" class="vision-select" style="width: 120px; height:45px;" onchange="calculateFinancials()">
                            <option value="percent" <?php echo ($edit_project && isset($edit_project['pm_fee_type']) && $edit_project['pm_fee_type'] == 'percent') ? 'selected' : ''; ?>>Percentual (%)</option>
                            <option value="fixed" <?php echo (!$edit_project || !isset($edit_project['pm_fee_type']) || $edit_project['pm_fee_type'] == 'fixed') ? 'selected' : ''; ?>>Fixo (BRL)</option>
                        </select>
                        <input type="text" name="pm_fee_input" id="pmFeeInputValue" class="vision-input" style="width: 100px; height:45px;" value="<?php echo $edit_project ? number_format($edit_project['pm_fee_percentage'] ?? 0, 2, ',', '') : ''; ?>" placeholder="0,00" oninput="calculateFinancials()">
                        <span id="displayPmFeeAmount" style="color: #ffb74d; font-weight: bold; font-size: 1.1rem; padding-left:5px;">R$ 0,00</span>
                        <input type="hidden" name="pm_fee" id="pmFeeInput" value="<?php echo $edit_project['pm_fee'] ?? 0; ?>">
                    </div>
                    <label class="mono-check-wrapper" style="color: #aaa; font-size: 0.8rem; display: flex; align-items: center; gap: 5px;">
                        <input type="checkbox" name="pm_fee_in_cost" id="pmFeeInCost" value="1" <?php echo ($edit_project && !empty($edit_project['pm_fee_in_cost'])) ? 'checked' : ''; ?> onchange="calculateFinancials()" style="width: 14px; height: 14px; margin: 0; accent-color: var(--brand-purple);">
                        Incluir valor nos gastos com fornecedores
                    </label>
                </div>
                
                <div style="flex: 1; background: rgba(0,0,0,0.2); padding: 15px; border-radius: 12px; border: 1px solid rgba(255,255,255,0.05);" title="Lucro da empresa">
                    <label style="font-size: 0.85rem; color: #aaa; font-weight: 600; display: block; margin-bottom: 5px; cursor: help;">Markup <i class="fas fa-info-circle"></i></label>
                    <div style="display: flex; align-items: center; gap: 10px;">
                        <div style="display: flex; align-items: center; gap: 5px;">
                            <input type="text" name="markup_percentage" id="markupPercentage" class="vision-input" style="width: 80px; height:45px; text-align:center;" value="<?php echo $edit_project ? number_format($edit_project['markup_percentage'] ?? 0, 2, ',', '') : ''; ?>" placeholder="0,00" oninput="calculateFinancials()"> <span style="color:#aaa; font-weight:bold;">%</span>
                        </div>
                        <span id="displayMarkupAmount" style="color: #ffb74d; font-weight: bold; font-size: 1.1rem; padding-left:10px;">R$ 0,00</span>
                        <input type="hidden" name="markup_amount" id="markupAmountInput" value="<?php echo $edit_project['markup_amount'] ?? 0; ?>">
                    </div>
                </div>
            </div>

            <div style="display: flex; gap: 20px; padding: 0 30px 25px 30px; flex-wrap: wrap;">
                <div style="flex: 1; background: rgba(129, 199, 132, 0.1); padding: 15px; border-radius: 12px; border: 1px dashed rgba(129, 199, 132, 0.5);">
                    <label style="font-size: 0.85rem; color: #81c784; font-weight: 600; display: block; margin-bottom: 5px;">Faturamento calculado (BRL)</label>
                    <div style="display: flex; align-items: center; gap: 5px;">
                        <span style="color: #81c784; font-weight: bold;">R$</span>
                        <span class="display-faturamento" style="font-size: 1.5rem; font-weight: bold; color: #81c784; line-height: 45px; padding: 0 5px;">0,00</span>
                        <input type="hidden" name="project_revenue" id="projectRevenueInput" value="<?php echo $edit_project['total_amount'] ?? 0; ?>">
                    </div>
                    <small style="color: #777; font-size: 0.75rem; margin-top: 5px; display: block;">Base de cálculo final.</small>
                </div>

                <div style="flex: 1; background: rgba(0,0,0,0.2); padding: 15px; border-radius: 12px; border: 1px solid rgba(255,255,255,0.05);">
                    <label style="font-size: 0.85rem; color: #aaa; font-weight: 600; display: block; margin-bottom: 5px;">Gastos com fornecedores (Custos)</label>
                    <div style="display: flex; align-items: center; gap: 5px;">
                        <span style="color: #ffb74d; font-weight: bold;">R$</span>
                        <span class="display-total-gastos" style="font-size: 1.5rem; font-weight: bold; color: #ffb74d; line-height: 45px; padding: 0 5px;">0,00</span>
                    </div>
                    <small style="color: #777; font-size: 0.75rem; margin-top: 5px; display: block;">Soma das tarefas e despesas.</small>
                </div>

                <div style="flex: 1; background: rgba(124, 77, 255, 0.2); padding: 15px; border-radius: 12px; border: 1px solid rgba(124, 77, 255, 0.5);">
                    <label style="font-size: 0.85rem; color: #fff; font-weight: 600; display: block; margin-bottom: 5px;">Lucro estimado do projeto</label>
                    <div style="display: flex; align-items: center; gap: 5px;">
                        <span style="color: #c4b5fd; font-weight: bold;">R$</span>
                        <span class="display-lucro" style="font-size: 1.8rem; font-weight: 800; color: #fff; line-height: 45px; padding: 0 5px;">0,00</span>
                    </div>
                    <small class="display-margem" style="color: #c4b5fd; font-size: 0.85rem; font-weight: bold; margin-top: 5px; display: block;">Margem: 0%</small>
                </div>
            </div>
        </div>

        <div class="video-card" id="dadosDoProjeto">
            <h2><i class="fas fa-info-circle"></i> Dados do projeto</h2>
            <div style="padding: 30px;">
                <div class="form-row-flex">
                    <div class="form-group" style="flex: 2;">
                        <label>Nome do Projeto</label>
                        <input type="text" name="title" class="vision-input" required value="<?php echo htmlspecialchars($edit_project['title'] ?? ''); ?>" placeholder="Ex: Tradução de Manual Técnico">
                    </div>
                    <div class="form-group">
                        <label>Cliente</label>
                        <div class="input-with-btn">
                            <select name="client_id" id="clientSelect" class="vision-select">
                                <option value="" data-currency="BRL">Selecione...</option>
                                <?php foreach ($clients as $c): ?>
                                    <option value="<?php echo $c['id']; ?>" data-currency="<?php echo htmlspecialchars($c['currency']); ?>" <?php echo ($edit_project && $edit_project['client_id'] == $c['id']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($c['company']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <button type="button" class="btn-add-mini" id="btnAddClient" title="Novo cliente">+</button>
                        </div>
                    </div>
                    <div class="form-group">
                        <label>PO Number</label>
                        <input type="text" name="po_number" class="vision-input" value="<?php echo htmlspecialchars($edit_project['po_number'] ?? ''); ?>">
                    </div>
                </div>

                <div class="form-row-flex">
                    <div class="form-group">
                        <label>Início</label>
                        <input type="date" name="start_date" class="vision-input" required value="<?php echo $edit_project ? date('Y-m-d', strtotime($edit_project['start_date'])) : date('Y-m-d'); ?>">
                    </div>
                    <div class="form-group">
                        <label>Prazo</label>
                        <input type="date" name="deadline" class="vision-input" required value="<?php echo $edit_project ? date('Y-m-d', strtotime($edit_project['deadline'])) : ''; ?>">
                    </div>
                    <div class="form-group">
                        <label>Status</label>
                        <select name="status" class="vision-select">
                            <option value="pending" <?php echo ($edit_project && $edit_project['status'] == 'pending') ? 'selected' : ''; ?>>Pendente</option>
                            <option value="in_progress" <?php echo ($edit_project && $edit_project['status'] == 'in_progress') ? 'selected' : ''; ?> <?php echo !$edit_project ? 'selected' : ''; ?>>Em andamento</option>
                            <option value="completed" <?php echo ($edit_project && $edit_project['status'] == 'completed') ? 'selected' : ''; ?>>Concluído</option>
                            <option value="cancelled" <?php echo ($edit_project && $edit_project['status'] == 'cancelled') ? 'selected' : ''; ?>>Cancelado</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Moeda de base (uso interno)</label>
                        <select name="currency" id="projectCurrency" class="vision-select" onchange="updateTotalDisplay()">
                            <?php foreach ($default_currencies as $curr): ?>
                                <option value="<?php echo $curr; ?>" <?php echo ($edit_project && $edit_project['currency'] == $curr) ? 'selected' : ''; ?>><?php echo $curr; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="form-group" style="margin-top: 15px;">
                    <label><i class="fas fa-sticky-note"></i> Observações (Isso aparecerá na fatura) <span class="required">*</span></label>
                    <textarea name="description" class="form-control" rows="3" required placeholder="Ex: Tradução de manuais técnicos. Condições de pagamento, prazos, etc…"><?php echo htmlspecialchars($edit_project['description'] ?? ''); ?></textarea>
                </div>

                <div class="tasks-section">
                    <h3 style="margin: 30px 0 15px 0; color:#ffb74d; font-size: 1.1rem;"><i class="fas fa-tasks"></i> Gastos/Tarefas dos fornecedores</h3>
                    
                    <div id="jobs_container">
                        <?php if (!empty($existing_jobs)): ?>
                            <?php foreach ($existing_jobs as $job): 
                                $is_mono = empty($job['lang_from']);
                                $is_interpretation = ($job['service'] === 'Interpretação');
                            ?>
                            <div class="task-row">
                                <label class="mono-check-wrapper">
                                    <input type="checkbox" class="mono-check" name="job_is_monolingual_chk[]" <?php echo $is_mono ? 'checked' : ''; ?>>
                                    <input type="hidden" name="job_is_monolingual[]" class="mono-val" value="<?php echo $is_mono ? '1' : '0'; ?>">
                                    <span>Monolíngue</span>
                                </label>
                                
                                <div class="task-group task-group-large">
                                    <label class="task-label">Fornecedor</label>
                                    <div class="input-with-btn">
                                        <select name="job_provider_id[]" class="vision-select provider-select">
                                            <option value="">Nenhum</option>
                                            <option value="internal" <?php echo (!empty($job['is_internal'])) ? 'selected' : ''; ?>>Equipe Interna</option>
                                            <?php foreach ($providersList as $p): ?>
                                                <option value="<?php echo $p['id']; ?>" <?php echo (empty($job['is_internal']) && isset($job['provider_id']) && $job['provider_id'] == $p['id']) ? 'selected' : ''; ?>><?php echo htmlspecialchars($p['name']); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="button" class="btn-add-mini btn-add-provider" title="Novo fornecedor">+</button>
                                    </div>
                                </div>

                                <div class="task-group task-group-large">
                                    <label class="task-label">Serviço</label>
                                    <div class="input-with-btn">
                                        <select name="job_service[]" class="vision-select service-select" required>
                                            <?php 
                                                $serv_options = [];
                                                if (!empty($job['provider_id']) && empty($job['is_internal']) && isset($providersDataMap[$job['provider_id']])) {
                                                    foreach ($providersDataMap[$job['provider_id']]['services'] as $srv) {
                                                        $serv_options[] = $srv['service'];
                                                        $sel = ($job['service'] == $srv['service']) ? 'selected' : '';
                                                        echo "<option value=\"{$srv['service']}\" data-rate=\"{$srv['rate']}\" {$sel}>{$srv['service']}</option>";
                                                    }
                                                } else {
                                                    echo '<option value="">Serviço...</option>';
                                                    foreach ($default_services as $s) {
                                                        $serv_options[] = $s;
                                                        $sel = ($job['service'] == $s) ? 'selected' : '';
                                                        echo "<option value=\"{$s}\" {$sel}>{$s}</option>";
                                                    }
                                                }
                                                if (!in_array($job['service'], $serv_options)) {
                                                    echo "<option value=\"".htmlspecialchars($job['service'])."\" selected>".htmlspecialchars($job['service'])."</option>";
                                                }
                                            ?>
                                        </select>
                                        <button type="button" class="btn-add-mini btn-add-service">+</button>
                                    </div>
                                </div>

                                <div class="task-group group-from" style="<?php echo $is_mono ? 'display:none' : ''; ?>">
                                    <label class="task-label">De (Origem)</label>
                                    <select name="job_lang_from[]" class="vision-select">
                                        <option value="">-</option>
                                        <?php foreach ($default_languages as $l): ?>
                                            <option value="<?php echo $l; ?>" <?php echo ($job['lang_from'] == $l) ? 'selected' : ''; ?>><?php echo $l; ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="task-group group-to">
                                    <label class="task-label label-to"><?php echo $is_mono ? 'Idioma' : 'Para (Destino)'; ?></label>
                                    <select name="job_lang_to[]" class="vision-select">
                                        <option value="">-</option>
                                        <?php foreach ($default_languages as $l): ?>
                                            <option value="<?php echo $l; ?>" <?php echo ($job['lang_to'] == $l) ? 'selected' : ''; ?>><?php echo $l; ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="task-group task-group-small">
                                    <label class="task-label">Início</label>
                                    <input type="date" name="job_start_date[]" class="vision-input job-start" value="<?php echo htmlspecialchars($job['start_date'] ?? ''); ?>">
                                </div>
                                <div class="task-group task-group-small">
                                    <label class="task-label">Final</label>
                                    <input type="date" name="job_deadline[]" class="vision-input job-end" value="<?php echo htmlspecialchars($job['deadline'] ?? ''); ?>">
                                </div>

                                <div class="task-group task-group-small">
                                    <label class="task-label">Qtd</label>
                                    <input type="number" name="job_quantity[]" class="vision-input job-qty" placeholder="Qtd" step="0.01" value="<?php echo $job['quantity']; ?>" oninput="calculateRow(this)">
                                </div>

                                <div class="task-group">
                                    <label class="task-label">Unidade</label>
                                    <div class="input-with-btn">
                                        <select name="job_unit[]" class="vision-select unit-select">
                                            <?php foreach ($default_units as $u): ?>
                                                <option value="<?php echo $u; ?>" <?php echo ($job['unit'] == $u) ? 'selected' : ''; ?>><?php echo $u; ?></option>
                                            <?php endforeach; ?>
                                            <?php if (!in_array($job['unit'], $default_units)): ?>
                                                <option value="<?php echo htmlspecialchars($job['unit']); ?>" selected><?php echo htmlspecialchars($job['unit']); ?></option>
                                            <?php endif; ?>
                                        </select>
                                        <button type="button" class="btn-add-mini btn-add-unit">+</button>
                                    </div>
                                </div>

                                <div class="task-group task-group-small">
                                    <label class="task-label">Custo Unit.</label>
                                    <input type="text" name="job_price[]" class="vision-input job-price" placeholder="0.00" value="<?php echo number_format($job['price_per_unit'], 4, ',', ''); ?>" oninput="calculateRow(this)">
                                </div>
                                <button type="button" class="btn-remove-task" title="Remover"><i class="fas fa-trash"></i></button>
                                <button type="button" class="btn-interpretation-expenses <?php echo $is_interpretation ? 'visible' : ''; ?>" title="Gerenciar despesas de interpretação">
                                    <i class="fas fa-receipt"></i> Incluir despesas da interpretação
                                    <span class="expense-badge" style="display:none;">0</span>
                                </button>
                            </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>

                    <button type="button" class="vision-btn vision-btn-secondary" id="btnAddJob" style="margin-top: 10px;">
                        <i class="fas fa-plus-circle"></i> Adicionar gasto
                    </button>
                </div>

                <?php if ($edit_project && !empty($existing_jobs)): 
                    // Preparação de dados para o Gráfico de Gantt das tarefas
                    $gantt_start = new DateTime($edit_project['start_date']);
                    $gantt_end = new DateTime($edit_project['deadline']);
                    
                    // Varre as tarefas para encontrar a data mais antiga e a mais recente
                    foreach ($existing_jobs as $j) {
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
                    $min_timeline_width = max(800, 220 + ($total_days * 20));
                    $hoje = new DateTime();
                    $hoje->setTime(0, 0, 0);
                ?>
                <div class="gantt-wrapper" style="margin-top: 40px; background: rgba(30, 30, 30, 0.8); padding: 20px; border-radius: 12px; border: 1px solid rgba(255,255,255,0.1); position: relative;">
                    <div class="gantt-header" style="margin-bottom: 15px;">
                        <h3 style="color: #c084fc; margin: 0; font-size: 1.1rem;"><i class="fas fa-stream"></i> Cronograma de Tarefas</h3>
                    </div>
                    
                    <div class="gantt-scroll-area" id="ganttScrollAreaTasks" style="overflow-x: auto; padding-bottom: 10px;">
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

                            <div style="margin-top: 15px;">
                                <?php foreach ($existing_jobs as $idx => $job): 
                                    $p_start = !empty($job['start_date']) ? new DateTime($job['start_date']) : new DateTime($edit_project['start_date']);
                                    $p_end = !empty($job['deadline']) ? new DateTime($job['deadline']) : new DateTime($edit_project['deadline']);
                                    $p_start->setTime(0, 0, 0); $p_end->setTime(0, 0, 0);
                                    
                                    $draw_start = max($p_start, $gantt_start);
                                    $draw_end = min($p_end, $gantt_end);
                                    
                                    $offset_days = $gantt_start->diff($draw_start)->days;
                                    $duration_days = max(1, $draw_start->diff($draw_end)->days + 1);
                                    
                                    $left_percent = ($offset_days / $total_days) * 100;
                                    $width_percent = ($duration_days / $total_days) * 100;
                                    
                                    // Cor do gráfico baseada em ser equipa interna (roxo) ou fornecedor externo (azul)
                                    $bg_color = !empty($job['is_internal']) ? '#b388ff' : '#40c4ff'; 
                                    $shadow_color = str_replace('rgb', 'rgba', str_replace(')', ', 0.6)', $bg_color));
                                    
                                    $prov_name = "Equipe Interna";
                                    if (!empty($job['provider_id']) && isset($providersDataMap[$job['provider_id']])) {
                                        $prov_name = $providersDataMap[$job['provider_id']]['name'];
                                    }
                                ?>
                                <div class="gantt-project-row" style="display: flex; align-items: center; margin-bottom: 12px; position: relative; z-index: 2;">
                                    <div class="gantt-project-title" style="box-sizing: border-box; width: 220px; font-size: 0.8rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; padding-right: 15px;" title="<?= htmlspecialchars($job['service']) ?>">
                                        <span style="color: #fff; font-weight: bold;"><?= htmlspecialchars($job['service']) ?></span><br>
                                        <small style="color: #aaa; font-size: 0.7rem;"><i class="fas fa-user"></i> <?= htmlspecialchars($prov_name) ?></small>
                                    </div>
                                    <div class="gantt-bar-bg" style="flex: 1; position: relative; height: 22px; background: rgba(255,255,255,0.03); border-radius: 6px;">
                                        <div style="position: absolute; left: <?= $left_percent ?>%; width: <?= $width_percent ?>%; height: 100%; background: <?= $bg_color ?>; border-radius: 6px; box-shadow: 0 0 8px <?= $shadow_color ?>; transition: 0.3s ease; display: flex; align-items: center; justify-content: center; font-size: 0.65rem; color: #000; font-weight: bold; overflow: hidden; white-space: nowrap;" title="Início: <?= $p_start->format('d/m/Y') ?> | Prazo: <?= $p_end->format('d/m/Y') ?>">
                                            <?= htmlspecialchars($job['quantity']) ?> <?= htmlspecialchars($job['unit']) ?>
                                        </div>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <div id="expensesHiddenContainer"></div>
                
                <div class="video-card" style="margin-top: 40px; background: linear-gradient(135deg, rgba(124, 77, 255, 0.15), rgba(74, 20, 140, 0.15)); border: 1px solid rgba(124, 77, 255, 0.3);">
                    <h2 style="border-bottom: none; padding-bottom: 10px;"><i class="fas fa-chart-line"></i> Resumo Financeiro</h2>
                    <div style="display: flex; gap: 20px; padding: 0 30px 25px 30px; flex-wrap: wrap;">
                        <div style="flex: 1; background: rgba(129, 199, 132, 0.1); padding: 15px; border-radius: 12px; border: 1px dashed rgba(129, 199, 132, 0.5);">
                            <label style="font-size: 0.85rem; color: #81c784; font-weight: 600; display: block; margin-bottom: 5px;">Faturamento calculado (BRL)</label>
                            <div style="display: flex; align-items: center; gap: 5px;">
                                <span style="color: #81c784; font-weight: bold;">R$</span>
                                <span class="display-faturamento" style="font-size: 1.5rem; font-weight: bold; color: #81c784; line-height: 45px; padding: 0 5px;">0,00</span>
                            </div>
                        </div>
                        <div style="flex: 1; background: rgba(0,0,0,0.2); padding: 15px; border-radius: 12px; border: 1px solid rgba(255,255,255,0.05);">
                            <label style="font-size: 0.85rem; color: #aaa; font-weight: 600; display: block; margin-bottom: 5px;">Gastos com fornecedores (Custos)</label>
                            <div style="display: flex; align-items: center; gap: 5px;">
                                <span style="color: #ffb74d; font-weight: bold;">R$</span>
                                <span class="display-total-gastos" style="font-size: 1.5rem; font-weight: bold; color: #ffb74d; line-height: 45px; padding: 0 5px;">0,00</span>
                            </div>
                        </div>
                        <div style="flex: 1; background: rgba(124, 77, 255, 0.2); padding: 15px; border-radius: 12px; border: 1px solid rgba(124, 77, 255, 0.5);">
                            <label style="font-size: 0.85rem; color: #fff; font-weight: 600; display: block; margin-bottom: 5px;">Lucro estimado</label>
                            <div style="display: flex; align-items: center; gap: 5px;">
                                <span style="color: #c4b5fd; font-weight: bold;">R$</span>
                                <span class="display-lucro" style="font-size: 1.8rem; font-weight: 800; color: #fff; line-height: 45px; padding: 0 5px;">0,00</span>
                            </div>
                            <small class="display-margem" style="color: #c4b5fd; font-size: 0.85rem; font-weight: bold; margin-top: 5px; display: block;">Margem: 0%</small>
                        </div>
                    </div>
                </div>

                <div class="form-actions" style="margin-top: 30px; text-align: right;">
                    <button type="submit" class="vision-btn"><i class="fas fa-save"></i> Salvar projeto</button>
                </div>
            </div>
        </div>
    </form>
</div>

<template id="job_row_template">
    <div class="task-row">
        <label class="mono-check-wrapper">
            <input type="checkbox" class="mono-check">
            <input type="hidden" name="job_is_monolingual[]" class="mono-val" value="0">
            <span>Monolíngue</span>
        </label>
        <div class="task-group task-group-large">
            <label class="task-label">Fornecedor</label>
            <div class="input-with-btn">
                <select name="job_provider_id[]" class="vision-select provider-select">
                    <option value="">Nenhum</option>
                    <option value="internal">Equipe Interna</option>
                    <?php foreach ($providersList as $p): ?>
                        <option value="<?php echo $p['id']; ?>"><?php echo htmlspecialchars($p['name']); ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="button" class="btn-add-mini btn-add-provider" title="Novo fornecedor">+</button>
            </div>
        </div>
        <div class="task-group task-group-large">
            <label class="task-label">Serviço</label>
            <div class="input-with-btn">
                <select name="job_service[]" class="vision-select service-select" required>
                    <option value="">Serviço...</option>
                    <?php foreach ($default_services as $s): ?><option value="<?php echo $s; ?>"><?php echo $s; ?></option><?php endforeach; ?>
                </select>
                <button type="button" class="btn-add-mini btn-add-service">+</button>
            </div>
        </div>
        <div class="task-group group-from">
            <label class="task-label">De</label>
            <select name="job_lang_from[]" class="vision-select">
                <option value="">Origem</option>
                <?php foreach ($default_languages as $l): ?><option value="<?php echo $l; ?>"><?php echo $l; ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="task-group group-to">
            <label class="task-label label-to">Para</label>
            <select name="job_lang_to[]" class="vision-select">
                <option value="">Destino</option>
                <?php foreach ($default_languages as $l): ?><option value="<?php echo $l; ?>"><?php echo $l; ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="task-group task-group-small">
            <label class="task-label">Início</label>
            <input type="date" name="job_start_date[]" class="vision-input job-start">
        </div>
        <div class="task-group task-group-small">
            <label class="task-label">Prazo</label>
            <input type="date" name="job_deadline[]" class="vision-input job-end">
        </div>
        <div class="task-group task-group-small">
            <label class="task-label">Qtd</label>
            <input type="number" name="job_quantity[]" class="vision-input job-qty" placeholder="Qtd" step="0.01" oninput="calculateRow(this)">
        </div>
        <div class="task-group">
            <label class="task-label">Unidade</label>
            <div class="input-with-btn">
                <select name="job_unit[]" class="vision-select unit-select">
                    <?php foreach ($default_units as $u): ?><option value="<?php echo $u; ?>"><?php echo $u; ?></option><?php endforeach; ?>
                </select>
                <button type="button" class="btn-add-mini btn-add-unit">+</button>
            </div>
        </div>
        <div class="task-group task-group-small">
            <label class="task-label">Custo unit.</label>
            <input type="text" name="job_price[]" class="vision-input job-price" placeholder="0.00" oninput="calculateRow(this)">
        </div>
        <button type="button" class="btn-remove-task" title="Remover"><i class="fas fa-trash"></i></button>
        <button type="button" class="btn-interpretation-expenses" title="Gerenciar despesas de interpretação">
            <i class="fas fa-receipt"></i> Incluir despesas da interpretação
            <span class="expense-badge" style="display:none;">0</span>
        </button>
    </div>
</template>

<div id="addFreelancerModal" class="modal">
    <div class="modal-box">
        <h3><i class="fas fa-user-plus"></i> Novo fornecedor</h3>
        <div class="form-group">
            <label>Nome do fornecedor</label>
            <input type="text" id="newFreelancerName" class="vision-input" placeholder="Nome">
        </div>
        <div class="form-group">
            <label>Tarefa principal</label>
            <select id="newFreelancerService" class="vision-select">
                <?php foreach ($default_services as $s): ?>
                    <option value="<?php echo $s; ?>"><?php echo $s; ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-row-flex" style="gap:10px;">
            <div class="form-group">
                <label>De</label>
                <select id="newFreelancerSource" class="vision-select">
                    <option value="">-</option>
                    <?php foreach ($default_languages as $l): ?>
                        <option value="<?php echo $l; ?>"><?php echo $l; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label>Para</label>
                <select id="newFreelancerTarget" class="vision-select">
                    <option value="">-</option>
                    <?php foreach ($default_languages as $l): ?>
                        <option value="<?php echo $l; ?>"><?php echo $l; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="form-row-flex" style="gap:10px;">
            <div class="form-group">
                <label>Unidade</label>
                <select id="newFreelancerUnit" class="vision-select">
                    <?php foreach ($default_units as $u): ?>
                        <option value="<?php echo $u; ?>"><?php echo $u; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label>Moeda padrão</label>
                <select id="newFreelancerCurrency" class="vision-select">
                    <?php foreach ($default_currencies as $c): ?>
                        <option value="<?php echo $c; ?>"><?php echo $c; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="form-group">
            <label>Valor/Tarifa</label>
            <input type="text" id="newFreelancerRate" class="vision-input" placeholder="0,00">
        </div>
        <div class="modal-actions">
            <button type="button" class="vision-btn vision-btn-secondary" onclick="closeFreelancerModal()">Cancelar</button>
            <button type="button" class="vision-btn" id="btnSaveFreelancer">Salvar fornecedor</button>
        </div>
    </div>
</div>

<div id="customItemModal" class="modal">
    <div class="modal-box">
        <h3 id="modalTitle">Adicionar novo</h3>
        <div class="form-group">
            <label>Nome do item</label>
            <input type="text" id="newItemName" class="vision-input">
        </div>
        <div class="modal-actions">
            <button type="button" class="vision-btn vision-btn-secondary" onclick="closeCustomModal()">Cancelar</button>
            <button type="button" class="vision-btn" id="btnSaveCustomItem">Adicionar</button>
        </div>
    </div>
</div>

<div id="newClientModal" class="modal">
    <div class="modal-box">
        <h3>Novo Cliente</h3>
        <div class="form-group">
            <label>Nome da empresa</label>
            <input type="text" id="newClientName" class="vision-input">
        </div>
        <div class="form-group">
            <label>Moeda padrão</label>
            <select id="newClientCurrency" class="vision-select">
                <?php foreach ($default_currencies as $cur): ?>
                    <option value="<?php echo $cur; ?>"><?php echo $cur; ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="modal-actions">
            <button type="button" class="vision-btn vision-btn-secondary" onclick="closeClientModal()">Cancelar</button>
            <button type="button" class="vision-btn" id="btnSaveNewClient">Salvar cliente</button>
        </div>
    </div>
</div>

<div id="interpretationExpensesModal" class="modal">
    <div class="modal-box modal-box-large">
        <h3><i class="fas fa-receipt" style="color:#ffb74d;"></i> Despesas de interpretação</h3>
        <p style="color:#aaa; font-size:0.85rem; margin-top:-10px; margin-bottom:15px;">
            Despesas do <strong style="color:#81c784;">Cliente</strong> são somadas ao faturamento. 
            Despesas do <strong style="color:#ffb74d;">Intérprete</strong> são apenas para controle interno.
        </p>

        <div class="expenses-table-wrapper">
            <table class="expenses-table">
                <thead>
                    <tr>
                        <th>Tipo</th>
                        <th>Descrição</th>
                        <th>Valor custo</th>
                        <th>Responsável</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody id="expensesTableBody">
                    </tbody>
            </table>
        </div>

        <button type="button" class="vision-btn vision-btn-secondary" id="btnAddExpense" style="margin-top:5px;">
            <i class="fas fa-plus-circle"></i> Adicionar despesa
        </button>

        <div class="expenses-summary" id="expensesSummary">
            <div class="expenses-summary-row">
                <span class="label-client">Cliente (faturamento):</span>
                <span id="summaryClientTotal">0,00</span>
            </div>
            <div class="expenses-summary-row">
                <span class="label-interpreter">Intérprete (controle):</span>
                <span id="summaryInterpreterTotal">0,00</span>
            </div>
            <div class="expenses-summary-row total">
                <span>Total de despesas:</span>
                <span id="summaryExpensesTotal">0,00</span>
            </div>
        </div>

        <div class="modal-actions">
            <button type="button" class="vision-btn vision-btn-secondary" onclick="closeExpensesModal()">Cancelar</button>
            <button type="button" class="vision-btn" id="btnSaveExpenses"><i class="fas fa-check"></i> Confirmar despesas</button>
        </div>
    </div>
</div>

<div id="newExpenseTypeModal" class="modal">
    <div class="modal-box">
        <h3>Novo tipo de despesa</h3>
        <div class="form-group">
            <label>Nome do tipo</label>
            <input type="text" id="newExpenseTypeName" class="vision-input" placeholder="Ex: Transporte Local">
        </div>
        <div class="modal-actions">
            <button type="button" class="vision-btn vision-btn-secondary" onclick="closeNewExpTypeModal()">Cancelar</button>
            <button type="button" class="vision-btn" id="btnSaveNewExpType">Adicionar</button>
        </div>
    </div>
</div>

<script>
// Dados de fornecedores passados pelo PHP
const providersData = <?php echo json_encode($providersDataMap); ?>;

// DADOS DE DESPESAS EXISTENTES (para edição)
const existingExpenses = <?php echo json_encode($existing_expenses); ?>;
let interpretationExpenses = [];
let currentExpenseTaskIndex = null;

const expenseTypeLabels = { 'travel': 'Viagem', 'accommodation': 'Hospedagem', 'food': 'Alimentação', 'equipment': 'Equipamento' };
let customExpenseTypes = [];
let pendingExpTypeIdx = null;

function focusValorAprovado() {
    const card = document.getElementById('valorAprovadoCard');
    const inputFocus = document.getElementById('originalRevenue');
    
    // Rola a tela suavemente centralizando o card
    card.scrollIntoView({ behavior: 'smooth', block: 'center' });
    
    // Foca no input para facilitar a digitação imediata
    setTimeout(() => {
        if(inputFocus) inputFocus.focus();
    }, 400); // pequeno delay para acompanhar o scroll
    
    // Aplica o sombreamento (highlight) com a cor primária
    card.style.boxShadow = '0 0 20px 5px rgba(124, 77, 255, 0.5)';
    card.style.borderColor = 'rgba(124, 77, 255, 0.8)';
    
    // Remove o sombreamento após 2.5 segundos para voltar ao estilo padrão
    setTimeout(() => {
        card.style.boxShadow = 'none';
        card.style.borderColor = 'rgba(255, 255, 255, 0.05)';
    }, 2500);
}

document.addEventListener('DOMContentLoaded', () => {
    const container = document.getElementById('jobs_container');
    const template = document.getElementById('job_row_template');
    const btnAdd = document.getElementById('btnAddJob');

    const clientSelect = document.getElementById('clientSelect');
    const quotationSelect = document.getElementById('quotationSelect');

    // Inicializar cálculos financeiros
    calculateFinancials();

    if (existingExpenses && existingExpenses.length > 0) {
        interpretationExpenses = existingExpenses.map(e => ({
            type: e.expense_type,
            description: e.description || '',
            amount: parseFloat(e.amount) || 0,
            paid_by: e.paid_by || 'client'
        }));
    }

    if (container.children.length === 0) { addJobRow(); }
    updateAllInterpretationButtons();

    // Patch 2 Aplicado: Sugerir Data na Criação de Nova Tarefa
    function addJobRow() {
        const clone = template.content.cloneNode(true);
        
        // Lógica para herdar a data final da tarefa anterior como data inicial
        const existingRows = container.querySelectorAll('.task-row');
        if (existingRows.length > 0) {
            const lastRow = existingRows[existingRows.length - 1];
            const lastDeadline = lastRow.querySelector('.job-end').value;
            if (lastDeadline) {
                clone.querySelector('.job-start').value = lastDeadline;
            }
        }
        
        container.appendChild(clone);
    }

    btnAdd.addEventListener('click', () => addJobRow());

    container.addEventListener('click', (e) => {
        if (e.target.closest('.btn-remove-task')) {
            const row = e.target.closest('.task-row');
            if (container.querySelectorAll('.task-row').length > 1) {
                row.remove();
            } else {
                row.querySelectorAll('input').forEach(i => i.value = '');
                row.querySelectorAll('.mono-check').forEach(c => c.checked = false);
            }
            calculateFinancials();
        }
        if (e.target.closest('.btn-add-service')) {
            openCustomModal('Serviço', e.target.closest('.input-with-btn').querySelector('select'));
        }
        if (e.target.closest('.btn-add-unit')) {
            openCustomModal('Unidade', e.target.closest('.input-with-btn').querySelector('select'));
        }
        if (e.target.closest('.btn-interpretation-expenses')) {
            const row = e.target.closest('.task-row');
            currentExpenseTaskIndex = Array.from(container.querySelectorAll('.task-row')).indexOf(row);
            openExpensesModal();
        }
    });

    container.addEventListener('change', (e) => {
        // Lógica de mudança do Fornecedor -> Puxar Serviços do DB ou Recalcular
        if (e.target.classList.contains('provider-select')) {
            const row = e.target.closest('.task-row');
            const providerId = e.target.value;
            const serviceSelect = row.querySelector('.service-select');
            
            // Recalcula as finanças caso a mudança seja para Equipe Interna (ou vindo dela)
            calculateFinancials();
            
            serviceSelect.innerHTML = '<option value="">Selecione o Serviço...</option>';
            
            if (providerId && providerId !== 'internal' && providersData[providerId]) {
                const services = providersData[providerId].services;
                services.forEach(srv => {
                    const opt = new Option(srv.service, srv.service);
                    opt.setAttribute('data-rate', srv.rate);
                    serviceSelect.add(opt);
                });
            } else {
                <?php foreach($default_services as $ds): ?>
                    serviceSelect.add(new Option("<?php echo $ds; ?>", "<?php echo $ds; ?>"));
                <?php endforeach; ?>
            }
        }

        // Lógica de mudança do Serviço -> Puxar Valor
        if (e.target.classList.contains('service-select')) {
            const row = e.target.closest('.task-row');
            const selectedOpt = e.target.options[e.target.selectedIndex];
            const rate = selectedOpt.getAttribute('data-rate');
            
            if (rate !== null && rate !== undefined) {
                const priceInput = row.querySelector('.job-price');
                priceInput.value = parseFloat(rate).toLocaleString('pt-BR', {minimumFractionDigits: 4, maximumFractionDigits: 4});
                calculateFinancials();
            }

            const btn = row.querySelector('.btn-interpretation-expenses');
            const unitSelect = row.querySelector('.unit-select');
            if (e.target.value === 'Interpretação') {
                btn.classList.add('visible');
                if (unitSelect) {
                    const diariaOpt = Array.from(unitSelect.options).find(o => o.value === 'Diária');
                    if (diariaOpt) unitSelect.value = 'Diária';
                }
            } else {
                btn.classList.remove('visible');
            }
        }

        if (e.target.classList.contains('mono-check')) {
            const row = e.target.closest('.task-row');
            const valInput = row.querySelector('.mono-val');
            valInput.value = e.target.checked ? '1' : '0';
            
            const groupFrom = row.querySelector('.group-from');
            const labelTo = row.querySelector('.label-to');
            
            if (e.target.checked) {
                groupFrom.style.display = 'none';
                labelTo.textContent = 'Idioma';
            } else {
                groupFrom.style.display = 'flex';
                labelTo.textContent = 'Para';
            }
        }
    });

    // --- MODAL FORNECEDOR ---
    const addFreelancerModal = document.getElementById('addFreelancerModal');
    let currentProviderSelectTarget = null;

    container.addEventListener('click', (e) => {
        if (e.target.closest('.btn-add-provider')) {
            currentProviderSelectTarget = e.target.closest('.input-with-btn').querySelector('select');
            addFreelancerModal.classList.add('active');
        }
    });

    window.closeFreelancerModal = function() {
        addFreelancerModal.classList.remove('active');
        currentProviderSelectTarget = null;
    };

    document.getElementById('btnSaveFreelancer').addEventListener('click', function() {
        const name = document.getElementById('newFreelancerName').value.trim();
        const service = document.getElementById('newFreelancerService').value;
        const source_lang = document.getElementById('newFreelancerSource').value;
        const target_lang = document.getElementById('newFreelancerTarget').value;
        const unit = document.getElementById('newFreelancerUnit').value;
        const currency = document.getElementById('newFreelancerCurrency').value;
        const rate = document.getElementById('newFreelancerRate').value;

        if (!name) return alert('O nome é obrigatório.');
        
        const fd = new FormData();
        fd.append('action', 'add_freelancer');
        fd.append('name', name);
        fd.append('service', service);
        fd.append('source_lang', source_lang);
        fd.append('target_lang', target_lang);
        fd.append('unit', unit);
        fd.append('currency', currency);
        fd.append('rate', rate);

        fetch('projects.php', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    if (!providersData[data.id]) {
                        providersData[data.id] = { id: data.id, name: name, services: [] };
                    }
                    providersData[data.id].services.push({
                        service: service,
                        rate: data.provider.valor_unitario
                    });

                    document.querySelectorAll('.provider-select').forEach(sel => {
                        sel.add(new Option(name, data.id));
                    });

                    if (currentProviderSelectTarget) {
                        currentProviderSelectTarget.value = data.id;
                        currentProviderSelectTarget.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                    closeFreelancerModal();
                } else { alert('Erro: ' + data.error); }
            })
            .catch(e => alert('Erro de conexão ao salvar fornecedor.'));
    });

    // --- MODAL NOVO CLIENTE ---
    const clientModal = document.getElementById('newClientModal');
    const btnAddClient = document.getElementById('btnAddClient');
    if (btnAddClient) { btnAddClient.addEventListener('click', () => { clientModal.classList.add('active'); }); }
    window.closeClientModal = function() { clientModal.classList.remove('active'); document.getElementById('newClientName').value = ''; };

    document.getElementById('btnSaveNewClient').addEventListener('click', () => {
        const name = document.getElementById('newClientName').value.trim();
        const curr = document.getElementById('newClientCurrency').value;
        if (!name) return alert('Digite o nome da empresa');
        const fd = new FormData();
        fd.append('action', 'client_create_quick');
        fd.append('name', name);
        fd.append('currency', curr);
        fetch('projects.php', { method: 'POST', body: fd }).then(r => r.json()).then(data => {
            if (data.success) {
                const opt = new Option(data.name, data.id, true, true);
                opt.setAttribute('data-currency', data.currency);
                clientSelect.add(opt);
                closeClientModal();
            } else { alert('Erro: ' + data.error); }
        });
    });

    // --- MODAL CUSTOM (Serviço / Unidade) ---
    const customModal = document.getElementById('customItemModal');
    let currentSelectTarget = null;
    window.openCustomModal = function(type, selectElement) {
        document.getElementById('modalTitle').textContent = 'Adicionar ' + type;
        document.getElementById('newItemName').value = '';
        currentSelectTarget = selectElement;
        customModal.classList.add('active');
        document.getElementById('newItemName').focus();
    };
    window.closeCustomModal = function() { customModal.classList.remove('active'); currentSelectTarget = null; };

    document.getElementById('btnSaveCustomItem').addEventListener('click', function() {
        const val = document.getElementById('newItemName').value.trim();
        if (val && currentSelectTarget) {
            currentSelectTarget.add(new Option(val, val, true, true));
            closeCustomModal();
            if (val === 'Interpretação') {
                const row = currentSelectTarget.closest('.task-row');
                if (row) row.querySelector('.btn-interpretation-expenses').classList.add('visible');
            }
        }
    });
    
    window.onclick = function(event) {
        if (event.target == customModal) closeCustomModal();
        if (event.target == clientModal) closeClientModal();
        if (event.target == addFreelancerModal) closeFreelancerModal();
        if (event.target == document.getElementById('interpretationExpensesModal')) closeExpensesModal();
        if (event.target == document.getElementById('newExpenseTypeModal')) closeNewExpTypeModal();
    };

    // --- MODAL DESPESAS INTERPRETAÇÃO ---
    function buildExpTypeOptions(selectedType) {
        let html = '';
        for (const [key, label] of Object.entries(expenseTypeLabels)) {
            html += '<option value="' + key + '"' + (selectedType === key ? ' selected' : '') + '>' + label + '</option>';
        }
        customExpenseTypes.forEach((label, i) => {
            const key = 'custom_' + (i + 1);
            html += '<option value="' + key + '"' + (selectedType === key ? ' selected' : '') + '>' + escapeHtml(label) + '</option>';
        });
        return html;
    }

    const newExpTypeModal = document.getElementById('newExpenseTypeModal');
    window.openNewExpTypeModal = function(idx) {
        pendingExpTypeIdx = idx;
        document.getElementById('newExpenseTypeName').value = '';
        newExpTypeModal.classList.add('active');
    };
    window.closeNewExpTypeModal = function() { newExpTypeModal.classList.remove('active'); };
    document.getElementById('btnSaveNewExpType').addEventListener('click', function() {
        const name = document.getElementById('newExpenseTypeName').value.trim();
        if (!name) return alert('Digite o nome do tipo.');
        customExpenseTypes.push(name);
        const key = 'custom_' + customExpenseTypes.length;
        if (pendingExpTypeIdx !== null && interpretationExpenses[pendingExpTypeIdx]) {
            interpretationExpenses[pendingExpTypeIdx].type = key;
        }
        renderExpensesTable();
        updateExpensesSummary();
        closeNewExpTypeModal();
    });

    const expensesModal = document.getElementById('interpretationExpensesModal');
    const expensesBody = document.getElementById('expensesTableBody');

    window.openExpensesModal = function() {
        renderExpensesTable();
        updateExpensesSummary();
        expensesModal.classList.add('active');
    };
    window.closeExpensesModal = function() { expensesModal.classList.remove('active'); };

    document.getElementById('btnAddExpense').addEventListener('click', () => {
        interpretationExpenses.push({ type: 'travel', description: '', amount: 0, paid_by: 'client' });
        renderExpensesTable();
        updateExpensesSummary();
    });

    document.getElementById('btnSaveExpenses').addEventListener('click', () => {
        syncExpensesFromTable();
        syncExpensesToHiddenFields();
        updateAllInterpretationButtons();
        calculateFinancials();
        closeExpensesModal();
    });

    function renderExpensesTable() {
        expensesBody.innerHTML = '';
        if (interpretationExpenses.length === 0) {
            expensesBody.innerHTML = '<tr><td colspan="5" style="text-align:center; color:#666; padding:20px;">Nenhuma despesa adicionada. Clique em "Adicionar Despesa".</td></tr>';
            return;
        }
        interpretationExpenses.forEach((exp, idx) => {
            const row = document.createElement('tr');
            row.className = 'expense-row';
            const clientChecked = exp.paid_by === 'client' ? 'checked' : '';
            const interpreterChecked = exp.paid_by === 'interpreter' ? 'checked' : '';
            
            row.innerHTML = 
                `<td><div class="input-with-plus"><select class="vision-select exp-type" data-idx="${idx}">${buildExpTypeOptions(exp.type)}</select><button type="button" class="btn-add-exp-type" onclick="openNewExpTypeModal(${idx})">+</button></div></td>
                 <td><input type="text" class="vision-input exp-desc" data-idx="${idx}" value="${escapeHtml(exp.description)}"></td>
                 <td><input type="text" class="vision-input exp-amount" data-idx="${idx}" value="${exp.amount > 0 ? formatNumber(exp.amount) : ''}" oninput="onExpenseAmountChange()"></td>
                 <td><div class="paid-by-toggle"><input type="radio" name="exp_paid_${idx}" value="client" id="exp_client_${idx}" ${clientChecked} onchange="onExpensePaidByChange()"><label for="exp_client_${idx}">Cliente</label><input type="radio" name="exp_paid_${idx}" value="interpreter" id="exp_interp_${idx}" ${interpreterChecked} onchange="onExpensePaidByChange()"><label for="exp_interp_${idx}">Intérprete</label></div></td>
                 <td><button type="button" class="btn-remove-expense" onclick="removeExpense(${idx})"><i class="fas fa-times"></i></button></td>`;
            expensesBody.appendChild(row);
        });
    }

    window.removeExpense = function(idx) { interpretationExpenses.splice(idx, 1); renderExpensesTable(); updateExpensesSummary(); };
    window.onExpenseAmountChange = function() { syncExpensesFromTable(); updateExpensesSummary(); };
    window.onExpensePaidByChange = function() { syncExpensesFromTable(); updateExpensesSummary(); };

    function syncExpensesFromTable() {
        expensesBody.querySelectorAll('.expense-row').forEach((row, idx) => {
            if (interpretationExpenses[idx]) {
                interpretationExpenses[idx].type = row.querySelector('.exp-type')?.value || 'travel';
                interpretationExpenses[idx].description = row.querySelector('.exp-desc')?.value || '';
                interpretationExpenses[idx].amount = parseFloat(row.querySelector('.exp-amount')?.value.replace(',', '.')) || 0;
                interpretationExpenses[idx].paid_by = row.querySelector(`input[name="exp_paid_${idx}"]:checked`)?.value || 'client';
            }
        });
    }

    function updateExpensesSummary() {
        let cTotal = 0, iTotal = 0;
        interpretationExpenses.forEach(exp => { exp.paid_by === 'client' ? cTotal += exp.amount : iTotal += exp.amount; });
        document.getElementById('summaryClientTotal').textContent = formatCurrency(cTotal);
        document.getElementById('summaryInterpreterTotal').textContent = formatCurrency(iTotal);
        document.getElementById('summaryExpensesTotal').textContent = formatCurrency(cTotal + iTotal);
    }

    function syncExpensesToHiddenFields() {
        const hc = document.getElementById('expensesHiddenContainer');
        hc.innerHTML = '';
        interpretationExpenses.forEach(exp => {
            if (exp.amount > 0) {
                hc.innerHTML += `<input type="hidden" name="expense_type[]" value="${exp.type}"><input type="hidden" name="expense_description[]" value="${escapeHtml(exp.description)}"><input type="hidden" name="expense_amount[]" value="${exp.amount.toFixed(2)}"><input type="hidden" name="expense_paid_by[]" value="${exp.paid_by}">`;
            }
        });
    }

    function updateAllInterpretationButtons() {
        let expenseCount = interpretationExpenses.filter(e => e.amount > 0).length;
        container.querySelectorAll('.task-row').forEach(row => {
            const serviceSelect = row.querySelector('.service-select');
            const btn = row.querySelector('.btn-interpretation-expenses');
            const badge = btn ? btn.querySelector('.expense-badge') : null;
            if (serviceSelect && serviceSelect.value === 'Interpretação') {
                btn.classList.add('visible');
                if (badge && expenseCount > 0) { badge.style.display = 'inline'; badge.textContent = expenseCount; }
                else if (badge) { badge.style.display = 'none'; }
            } else if (btn) { btn.classList.remove('visible'); }
        });
        syncExpensesToHiddenFields();
    }

    document.getElementById('projectForm').addEventListener('submit', function() { syncExpensesToHiddenFields(); });

    // --- IMPORTAR ORÇAMENTO ---
    if (quotationSelect) {
        quotationSelect.addEventListener('change', function() {
            const qid = this.value;
            if (!qid) return;
            const fd = new FormData(); 
            fd.append('action', 'get_quotation'); 
            fd.append('quotation_id', qid);
            
            fetch('projects.php', { method: 'POST', body: fd }).then(r => r.json()).then(data => {
                if (data.success) {
                    document.querySelector('input[name="title"]').value = data.title || '';
                    if (data.client_id) { clientSelect.value = data.client_id; clientSelect.dispatchEvent(new Event('change')); }
                    const desc = document.querySelector('textarea[name="description"]');
                    if (desc) desc.value = data.description || '';

                    // 1. IMPORTAR FATURAMENTO E MOEDA (Obrigatório vir do DB)
                    if (data.total_amount !== undefined && data.total_amount !== null) {
                        const revInput = document.getElementById('originalRevenue');
                        if (revInput) {
                            revInput.value = parseFloat(data.total_amount).toLocaleString('pt-BR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
                        }
                    }

                    if (data.currency) {
                        const revCurrSel = document.getElementById('revenueCurrency');
                        if (revCurrSel) revCurrSel.value = data.currency;
                    }
                    
                    // 3. IMPORTAR PARÂMETROS FINANCEIROS (Tax, PM, Markup)
                    if (data.params) {
                        let txPct = parseFloat(data.params.tax_pct) || 0;
                        let pmPct = parseFloat(data.params.pm_fee_pct) || 0;
                        let mkpPct = parseFloat(data.params.markup) || parseFloat(data.params.markup_pct) || 0;
                        
                        const taxPctInput = document.getElementById('taxPercentage');
                        if (taxPctInput && data.params.use_tax) taxPctInput.value = txPct.toLocaleString('pt-BR', {minimumFractionDigits: 2, maximumFractionDigits: 2});

                        const pmFeeType = document.getElementById('pmFeeType');
                        const pmFeeInput = document.getElementById('pmFeeInputValue');
                        if (pmFeeType && pmFeeInput && data.params.use_pm_fee) {
                            pmFeeType.value = 'percent';
                            pmFeeInput.value = pmPct.toLocaleString('pt-BR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
                        }

                        const mkpInput = document.getElementById('markupPercentage');
                        if (mkpInput && mkpPct > 0) mkpInput.value = mkpPct.toLocaleString('pt-BR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
                    }
                    
                    // 4. IMPORTAR TAREFAS
                    container.innerHTML = '';
                    if (data.items && data.items.length > 0) {
                        data.items.forEach(item => {
                            const clone = template.content.cloneNode(true);
                            const rowService = clone.querySelector('.service-select');
                            const rowQty = clone.querySelector('.job-qty');
                            const rowPrice = clone.querySelector('.job-price');
                            const rowUnit = clone.querySelector('.unit-select');
                            
                            let srvName = item.service || data.client?.service || 'Tradução';
                            if (srvName.includes(' (')) srvName = srvName.split(' (')[0];
                            if (!Array.from(rowService.options).some(o => o.value === srvName)) rowService.add(new Option(srvName, srvName));
                            rowService.value = srvName;
                            
                            let unitName = item.unidade || (item.total_palavras ? 'Palavra' : 'Unidade');
                            if (!Array.from(rowUnit.options).some(o => o.value === unitName)) rowUnit.add(new Option(unitName, unitName));
                            rowUnit.value = unitName;
                            
                            rowQty.value = item.quantidade || item.total_palavras || 1;
                            let basePrice = parseFloat(item.unit_cost) || 0;
                            rowPrice.value = basePrice.toLocaleString('pt-BR', {minimumFractionDigits: 4, maximumFractionDigits: 4, useGrouping: false});
                            
                            let lFrom = data.client?.lang_from || '';
                            let lTo = data.client?.lang_to || '';
                            const monoCheck = clone.querySelector('.mono-check');
                            const groupFrom = clone.querySelector('.group-from');
                            const labelTo = clone.querySelector('.label-to');
                            
                            if (!lFrom) {
                                monoCheck.checked = true;
                                clone.querySelector('.mono-val').value = '1';
                                groupFrom.style.display = 'none';
                                labelTo.textContent = 'Idioma';
                            }
                            const selFrom = clone.querySelector('select[name="job_lang_from[]"]');
                            const selTo = clone.querySelector('select[name="job_lang_to[]"]');
                            if (lFrom) { if (!Array.from(selFrom.options).some(o => o.value === lFrom)) selFrom.add(new Option(lFrom, lFrom)); selFrom.value = lFrom; }
                            if (lTo) { if (!Array.from(selTo.options).some(o => o.value === lTo)) selTo.add(new Option(lTo, lTo)); selTo.value = lTo; }
                            
                            container.appendChild(clone);
                        });
                    } else { addJobRow(); }
                    
                    updateAllInterpretationButtons();
                    calculateFinancials();
                    alert('Os dados do orçamento foram importados!');
                } else { alert('Erro: ' + data.error); }
            }).catch(e => { console.error(e); alert('Erro ao buscar orçamento.'); });
        });
    }

    const urlParams = new URLSearchParams(window.location.search);
    const importId = urlParams.get('import_quotation');
    if (importId && quotationSelect) {
        if (!Array.from(quotationSelect.options).some(opt => opt.value === importId)) {
            quotationSelect.add(new Option('Orçamento Importado #' + importId, importId, true, true));
        }
        quotationSelect.value = importId;
        quotationSelect.dispatchEvent(new Event('change'));
        window.history.replaceState({}, document.title, window.location.pathname);
    }
});

// Funções Globais de Cálculo e UI
function calculateRow(input) {
    calculateFinancials();
}

function calculateFinancials() {
    let originalRevenueStr = document.getElementById('originalRevenue').value.replace(/\./g, '').replace(',', '.');
    let originalRevenue = parseFloat(originalRevenueStr) || 0;
    
    let currency = document.getElementById('revenueCurrency').value;
    let exRateContainer = document.getElementById('exchangeRateContainer');
    let exchangeRate = 1;
    
    if (currency !== 'BRL') {
        exRateContainer.style.display = 'block';
        let exRateStr = document.getElementById('exchangeRate').value.replace(/\./g, '').replace(',', '.');
        exchangeRate = parseFloat(exRateStr) || 1;
    } else {
        exRateContainer.style.display = 'none';
        exchangeRate = 1;
    }
    
    let revenueBRL = originalRevenue * exchangeRate;
    document.getElementById('projectRevenueInput').value = revenueBRL.toFixed(2);
    
    // Tax
    let taxPctStr = document.getElementById('taxPercentage').value.replace(/\./g, '').replace(',', '.');
    let taxPct = parseFloat(taxPctStr) || 0;
    let taxAmount = revenueBRL * (taxPct / 100);
    document.getElementById('displayTaxAmount').textContent = 'R$ ' + taxAmount.toLocaleString('pt-BR', {minimumFractionDigits:2, maximumFractionDigits:2});
    document.getElementById('taxAmountInput').value = taxAmount.toFixed(2);
    
    // PM Fee
    let pmFeeType = document.getElementById('pmFeeType').value;
    let pmFeeInputStr = document.getElementById('pmFeeInputValue').value.replace(/\./g, '').replace(',', '.');
    let pmFeeInputVal = parseFloat(pmFeeInputStr) || 0;
    let pmFeeAmount = 0;
    
    if (pmFeeType === 'percent') {
        pmFeeAmount = revenueBRL * (pmFeeInputVal / 100);
    } else {
        pmFeeAmount = pmFeeInputVal;
    }
    document.getElementById('displayPmFeeAmount').textContent = 'R$ ' + pmFeeAmount.toLocaleString('pt-BR', {minimumFractionDigits:2, maximumFractionDigits:2});
    document.getElementById('pmFeeInput').value = pmFeeAmount.toFixed(2);
    
    // Calcular totais finais
    calculateTotalGastosELucros(revenueBRL, taxAmount, pmFeeAmount);
}

function calculateTotalGastosELucros(revenueBRL, taxAmount, pmFeeAmount) {
    let totalGastos = 0;
    const rows = document.querySelectorAll('.task-row');
    rows.forEach(row => {
        const providerSelect = row.querySelector('.provider-select');
        const isInternal = providerSelect && providerSelect.value === 'internal';
        
        // Só soma nos custos gerais se NÃO for equipe interna
        if (!isInternal) {
            const qty = parseFloat(row.querySelector('.job-qty').value.replace(',', '.')) || 0;
            const price = parseFloat(row.querySelector('.job-price').value.replace(',', '.')) || 0;
            totalGastos += (qty * price);
        }
    });
    
    if (typeof interpretationExpenses !== 'undefined') {
        interpretationExpenses.forEach(exp => {
            totalGastos += exp.amount;
        });
    }

    const pmInCostCheck = document.getElementById('pmFeeInCost');
    if (pmInCostCheck && pmInCostCheck.checked) {
        totalGastos += pmFeeAmount;
    }

    // NOVO: Cálculo do Markup (Sobre Custos Totais)
    let mkpPctStr = document.getElementById('markupPercentage') ? document.getElementById('markupPercentage').value.replace(/\./g, '').replace(',', '.') : '0';
    let mkpPct = parseFloat(mkpPctStr) || 0;
    let markupAmount = totalGastos * (mkpPct / 100);
    
    if (document.getElementById('displayMarkupAmount')) {
        document.getElementById('displayMarkupAmount').textContent = 'R$ ' + markupAmount.toLocaleString('pt-BR', {minimumFractionDigits:2, maximumFractionDigits:2});
    }
    if (document.getElementById('markupAmountInput')) {
        document.getElementById('markupAmountInput').value = markupAmount.toFixed(2);
    }
    
    // Lucro Final e Margem
    const lucro = revenueBRL - totalGastos - taxAmount;
    let margem = 0;
    if (revenueBRL > 0) {
        margem = (lucro / revenueBRL) * 100;
    }
    
    // Atualizar UI (Top e Bottom)
    document.querySelectorAll('.display-faturamento').forEach(el => el.textContent = revenueBRL.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
    document.querySelectorAll('.display-total-gastos').forEach(el => el.textContent = totalGastos.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
    
    document.querySelectorAll('.display-lucro').forEach(el => {
        el.textContent = lucro.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        el.style.color = lucro >= 0 ? '#fff' : '#ff4d4d';
    });
    
    document.querySelectorAll('.display-margem').forEach(el => {
        if (revenueBRL > 0) {
            el.textContent = `Margem: ${margem.toFixed(1).replace('.', ',')}%`;
            el.style.color = margem >= 0 ? '#c4b5fd' : '#ff4d4d';
        } else {
            el.textContent = `Margem: 0%`;
            el.style.color = '#c4b5fd';
        }
    });
}

function formatCurrency(val) { return val.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
function formatNumber(val) { return val.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
function escapeHtml(str) { if (!str) return ''; return str.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;'); }
</script>

<?php include __DIR__ . '/../vision/includes/footer.php'; ?>