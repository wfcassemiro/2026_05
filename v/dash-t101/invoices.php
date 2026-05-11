<?php
session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/dash_database.php';
require_once __DIR__ . '/../config/dash_functions.php';

if (!isLoggedIn()) {
    header('Location: /login.php?redirect=' . urlencode($_SERVER['REQUEST_URI']));
    exit;
}

$user_id = $_SESSION['user_id'];

// =========================================================================
// || Função generateInvoiceNumber()                                       ||
// =========================================================================
if (!function_exists('generateInvoiceNumber')) {
    function generateInvoiceNumber($user_id) {
        global $pdo;
        try {
            $stmt = $pdo->prepare("SELECT invoice_number FROM dash_invoices WHERE user_id = ? ORDER BY id DESC LIMIT 1");
            $stmt->execute([$user_id]);
            $last_invoice = $stmt->fetchColumn();
            $new_number = 1;
            if ($last_invoice) {
                $last_num = (int)preg_replace('/[^0-9]/', '', $last_invoice);
                $new_number = $last_num + 1;
            }
            return 'FAT-' . str_pad($new_number, 4, '0', STR_PAD_LEFT);
        } catch (Exception $e) {
            return 'FAT-' . time();
        }
    }
}

// =========================================================================
// || API ENDPOINT: Buscar projetos não faturados de um cliente            ||
// || CORRIGIDO: Retorna todos os campos financeiros do projeto            ||
// =========================================================================
if (isset($_GET['api']) && $_GET['api'] === 'get_unbilled_projects') {
    header('Content-Type: application/json');
    $client_id = $_POST['client_id'] ?? 0;
    if (empty($client_id)) {
        echo json_encode(['error' => 'Client ID é obrigatório']);
        exit;
    }
    try {
        // CORRIGIDO: Busca todos os campos financeiros necessários para montar a fatura completa
        $stmt = $pdo->prepare(
            "SELECT p.id, p.title, p.currency,
                    p.total_amount,
                    p.original_revenue,
                    p.revenue_currency,
                    p.exchange_rate,
                    p.tax_amount,
                    p.tax_percentage,
                    p.pm_fee,
                    p.pm_fee_type,
                    p.pm_fee_percentage,
                    p.pm_fee_in_cost,
                    p.markup_amount,
                    p.markup_percentage
             FROM dash_projects p
             LEFT JOIN dash_invoice_projects ip ON p.id = ip.project_id
             WHERE p.user_id = ?
               AND p.client_id = ?
               AND p.status = 'completed'
               AND ip.invoice_id IS NULL"
        );
        $stmt->execute([$user_id, $client_id]);
        $projects = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Calcula o grand total de cada projeto para exibir no checkbox
        foreach ($projects as &$p) {
            $p['grand_total'] = (float)$p['total_amount']
                              + (float)$p['tax_amount']
                              + (float)$p['markup_amount']
                              + (float)$p['pm_fee'];
            // Garante que os valores numéricos sejam floats para o JSON
            $p['total_amount']      = (float)$p['total_amount'];
            $p['tax_amount']        = (float)$p['tax_amount'];
            $p['tax_percentage']    = (float)$p['tax_percentage'];
            $p['pm_fee']            = (float)$p['pm_fee'];
            $p['pm_fee_percentage'] = (float)$p['pm_fee_percentage'];
            $p['markup_amount']     = (float)$p['markup_amount'];
            $p['markup_percentage'] = (float)$p['markup_percentage'];
            $p['exchange_rate']     = (float)$p['exchange_rate'];
            $p['original_revenue']  = (float)$p['original_revenue'];
        }
        unset($p);

        echo json_encode(['projects' => $projects]);
    } catch (Throwable $e) {
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}

$page_title = 'Faturas - Dash-T101';
$message = '';
$error = '';

// =========================================================================
// || PROCESSAMENTO POST                                                   ||
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action'])) {
        switch ($_POST['action']) {

            // ================================================================
            // AÇÃO PRINCIPAL: Criar fatura baseada em projetos
            // CORRIGIDO: Usa os campos financeiros do projeto (tax, pm_fee,
            //            markup) ao invés de recalcular via formulário.
            // ================================================================
            case 'add_invoice_from_projects':
                try {
                    $pdo->beginTransaction();

                    $project_ids = $_POST['project_ids'] ?? [];
                    if (empty($project_ids)) {
                        throw new Exception("Nenhum projeto foi selecionado.");
                    }

                    $client_id = $_POST['client_id'];
                    $invoice_number = generateInvoiceNumber($user_id);
                    $issue_date = $_POST['issue_date'];
                    $due_date   = $_POST['due_date'];
                    $currency   = $_POST['currency'] ?? 'BRL';
                    $status     = $_POST['status'] ?? 'draft';
                    $notes      = $_POST['notes'] ?? '';

                    // 1. Busca dados financeiros completos de cada projeto selecionado
                    $projects_to_invoice = [];
                    foreach ($project_ids as $project_id) {
                        $stmt_proj = $pdo->prepare(
                            "SELECT id, title, total_amount, currency,
                                    original_revenue, revenue_currency, exchange_rate,
                                    tax_amount, tax_percentage,
                                    pm_fee, pm_fee_type, pm_fee_percentage, pm_fee_in_cost,
                                    markup_amount, markup_percentage
                             FROM dash_projects
                             WHERE id = ? AND user_id = ? AND client_id = ?"
                        );
                        $stmt_proj->execute([$project_id, $user_id, $client_id]);
                        $project = $stmt_proj->fetch(PDO::FETCH_ASSOC);
                        if ($project) {
                            $projects_to_invoice[] = $project;
                        }
                    }

                    if (empty($projects_to_invoice)) {
                        throw new Exception("Projetos selecionados não são válidos.");
                    }

                    // 2. Calcula totais consolidados de todos os projetos selecionados
                    $inv_subtotal     = 0; // Soma das receitas base (total_amount)
                    $inv_tax_total    = 0; // Soma dos impostos dos projetos
                    $inv_markup_total = 0; // Soma dos markups dos projetos
                    $inv_pmfee_total  = 0; // Soma das taxas de gerenciamento

                    foreach ($projects_to_invoice as $p) {
                        $inv_subtotal     += (float)$p['total_amount'];
                        $inv_tax_total    += (float)$p['tax_amount'];
                        $inv_markup_total += (float)$p['markup_amount'];
                        $inv_pmfee_total  += (float)$p['pm_fee'];
                    }

                    $inv_grand_total = $inv_subtotal + $inv_tax_total + $inv_markup_total + $inv_pmfee_total;

                    // 3. Insere a fatura principal com totais corretos
                    $stmt = $pdo->prepare(
                        "INSERT INTO dash_invoices
                            (user_id, client_id, invoice_number, number,
                             issue_date, date, due_date,
                             subtotal, tax_amount, tax_rate,
                             total_amount, total,
                             currency, status, notes)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                    );
                    $stmt->execute([
                        $user_id,
                        $client_id,
                        $invoice_number,
                        $invoice_number,    // coluna 'number' (duplicata legada)
                        $issue_date,
                        $issue_date,        // coluna 'date' (duplicata legada)
                        $due_date,
                        $inv_subtotal,
                        $inv_tax_total,
                        0,                  // tax_rate = 0 (já computado no projeto)
                        $inv_grand_total,   // total_amount
                        $inv_grand_total,   // total (duplicata legada)
                        $currency,
                        $status,
                        $notes
                    ]);
                    $invoice_id = $pdo->lastInsertId();

                    // 4. Insere os itens da fatura - UM item por projeto com valor total
                    //    CORRIGIDO: Cria apenas UM item incluindo todos os componentes financeiros
                    //    Descrição: Título + Serviços + PO Number
                    $stmt_item = $pdo->prepare(
                        "INSERT INTO dash_invoice_items
                            (invoice_id, project_id, description, quantity, unit_price, total_price, total)
                         VALUES (?, ?, ?, ?, ?, ?, ?)"
                    );

                    // Buscar serviços (jobs) dos projetos para incluir na descrição
                    $stmt_jobs = $pdo->prepare(
                        "SELECT service, lang_from, lang_to 
                         FROM dash_jobs 
                         WHERE project_id = ? AND user_id = ?
                         ORDER BY id ASC"
                    );

                    foreach ($projects_to_invoice as $p) {
                        $proj_id = (int)$p['id'];
                        
                        // Calcula o valor total do item (incluindo TUDO)
                        $item_total = (float)$p['total_amount']
                                    + (float)$p['tax_amount']
                                    + (float)$p['markup_amount']
                                    + (float)$p['pm_fee'];
                        
                        // Busca os serviços do projeto
                        $stmt_jobs->execute([$proj_id, $user_id]);
                        $jobs = $stmt_jobs->fetchAll(PDO::FETCH_ASSOC);
                        
                        // Monta a descrição do item
                        $description_parts = [];
                        
                        // Adiciona título do projeto
                        $description_parts[] = htmlspecialchars_decode($p['title']);
                        
                        // Adiciona serviços se houver
                        if (!empty($jobs)) {
                            $services_list = [];
                            foreach ($jobs as $job) {
                                $service_desc = $job['service'];
                                if (!empty($job['lang_from']) && !empty($job['lang_to'])) {
                                    $service_desc .= ' (' . $job['lang_from'] . ' > ' . $job['lang_to'] . ')';
                                } elseif (!empty($job['lang_to'])) {
                                    $service_desc .= ' (' . $job['lang_to'] . ')';
                                }
                                $services_list[] = $service_desc;
                            }
                            if (!empty($services_list)) {
                                $description_parts[] = implode(', ', $services_list);
                            }
                        }
                        
                        // Adiciona PO Number se houver (busca do projeto completo)
                        $stmt_po = $pdo->prepare("SELECT po_number FROM dash_projects WHERE id = ? AND user_id = ?");
                        $stmt_po->execute([$proj_id, $user_id]);
                        $po_data = $stmt_po->fetch(PDO::FETCH_ASSOC);
                        if (!empty($po_data['po_number'])) {
                            $description_parts[] = 'PO: ' . $po_data['po_number'];
                        }
                        
                        $final_description = implode(' - ', $description_parts);
                        
                        // Insere apenas UM item com o valor total
                        $stmt_item->execute([
                            $invoice_id,
                            $proj_id,
                            $final_description,
                            1,              // quantidade sempre 1
                            $item_total,    // preço unitário = valor total
                            $item_total,    // total_price
                            $item_total     // total
                        ]);
                    }

                    // 5. Vincula projetos à fatura na tabela PIVOT
                    $stmt_pivot = $pdo->prepare(
                        "INSERT INTO dash_invoice_projects (invoice_id, project_id) VALUES (?, ?)"
                    );
                    foreach ($project_ids as $pid) {
                        $stmt_pivot->execute([$invoice_id, $pid]);
                    }

                    $pdo->commit();
                    $_SESSION['temp_message'] = "Fatura gerada com sucesso!";
        
                    // Redireciona para o visualizador usando o ID do primeiro projeto selecionado e o type=project
                    header("Location: view_invoice.php?id=" . $selected_projects[0] . "&type=project");
                    exit;

                } catch (Exception $e) {
                    $pdo->rollBack();
                    $error = 'Erro ao gerar fatura: ' . $e->getMessage();
                }
                break;

            case 'update_status':
                try {
                    $invoice_id   = $_POST['invoice_id'];
                    $status       = $_POST['status'];
                    $payment_date = ($status == 'paid') ? ($_POST['payment_date'] ?: null) : null;
                    $stmt = $pdo->prepare(
                        "UPDATE dash_invoices SET status = ?, payment_date = ? WHERE id = ? AND user_id = ?"
                    );
                    $stmt->execute([$status, $payment_date, $invoice_id, $user_id]);
                    $message = "Status da fatura atualizado.";
                } catch (Exception $e) {
                    $error = 'Erro ao atualizar status: ' . $e->getMessage();
                }
                break;

            case 'delete_invoice':
                try {
                    $invoice_id = $_POST['invoice_id'];
                    $pdo->prepare("DELETE FROM dash_invoice_projects WHERE invoice_id = ?")->execute([$invoice_id]);
                    $pdo->prepare("DELETE FROM dash_invoices WHERE id = ? AND user_id = ?")->execute([$invoice_id, $user_id]);
                    $message = "Fatura excluída com sucesso.";
                } catch (Exception $e) {
                    $error = 'Erro ao excluir fatura: ' . $e->getMessage();
                }
                break;
        }
    }
}

// Obter clientes
$stmt_clients = $pdo->prepare(
    "SELECT id, company AS company_name, default_currency FROM dash_clients WHERE user_id = ? ORDER BY company_name ASC"
);
$stmt_clients->execute([$user_id]);
$clients = $stmt_clients->fetchAll(PDO::FETCH_ASSOC);

// Obter faturas com busca
$search = $_GET['search'] ?? '';
$where_clause = "WHERE i.user_id = ?";
$params = [$user_id];
if ($search) {
    $where_clause .= " AND (i.invoice_number LIKE ? OR c.company LIKE ? OR i.status LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
}
$stmt_invoices = $pdo->prepare(
    "SELECT i.*, c.company AS client_name
     FROM dash_invoices i
     JOIN dash_clients c ON i.client_id = c.id
     $where_clause
     ORDER BY i.issue_date DESC"
);
$stmt_invoices->execute($params);
$invoices = $stmt_invoices->fetchAll(PDO::FETCH_ASSOC);

$status_map = [
    'draft'   => ['label' => 'Rascunho',  'class' => 'status-pending',     'icon' => 'fa-pencil-alt'],
    'sent'    => ['label' => 'Enviada',   'class' => 'status-in_progress',  'icon' => 'fa-paper-plane'],
    'paid'    => ['label' => 'Paga',      'class' => 'status-completed',    'icon' => 'fa-check-circle'],
    'overdue' => ['label' => 'Vencida',   'class' => 'status-cancelled',    'icon' => 'fa-exclamation-triangle']
];

include __DIR__ . '/../vision/includes/head.php';
include __DIR__ . '/../vision/includes/header.php';
include __DIR__ . '/../vision/includes/sidebar.php';
?>

<div class="main-content">

    <?php if ($message): ?><div id="success-alert" class="alert-success"><i class="fas fa-check-circle"></i><?php echo htmlspecialchars($message); ?></div><?php endif; ?>
    <?php if (isset($_SESSION['temp_message'])): ?>
        <div id="success-alert" class="alert-success"><i class="fas fa-check-circle"></i><?php echo htmlspecialchars($_SESSION['temp_message']); ?></div>
        <?php unset($_SESSION['temp_message']); ?>
    <?php endif; ?>
    <?php if ($error): ?><div class="alert-error"><i class="fas fa-exclamation-triangle"></i><?php echo htmlspecialchars($error); ?></div><?php endif; ?>

    <div class="video-card profile-header-card" style="background: linear-gradient(135deg, var(--brand-purple), #4a148c); border: none; margin-bottom: 25px;">
        <div class="header-icon-container">
            <i class="fas fa-file-invoice-dollar" style="font-size: 1.8rem; color: #fff;"></i>
        </div>
        <div class="header-text-container" style="margin-left: 20px;">
            <h2 style="margin: 0 0 5px 0; padding: 0; font-size: 1.5rem; color: #fff; font-weight: 600; border: none;">Gestão de Faturas</h2>
            <p style="margin: 0; color: rgba(255, 255, 255, 0.8); font-size: 1rem;">Crie e gerencie suas faturas e recebimentos.</p>
        </div>
    </div>

    <div class="report-nav-buttons">
        <a href="index.php" class="vision-btn vision-btn-secondary"><i class="fas fa-home"></i> Voltar ao Dash-T101</a>
    </div>

    <div class="video-card">
        <h2><i class="fas fa-plus-circle"></i> Criar Fatura (Baseado em Projetos)</h2>

        <form method="POST" class="vision-form-refined" action="invoices.php">
            <input type="hidden" name="action" value="add_invoice_from_projects">

            <div class="form-row" style="grid-template-columns: 2fr 1fr 1fr;">
                <div class="form-group">
                    <label for="client_id"><i class="fas fa-user-tie"></i> Cliente *</label>
                    <select id="client_id" name="client_id" class="vision-select" required>
                        <option value="">Selecione um cliente...</option>
                        <?php foreach ($clients as $client): ?>
                            <option value="<?php echo $client['id']; ?>" data-currency="<?php echo htmlspecialchars($client['default_currency']); ?>">
                                <?php echo htmlspecialchars($client['company_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label for="issue_date"><i class="fas fa-calendar"></i> Data de Emissão *</label>
                    <input type="date" id="issue_date" name="issue_date" class="vision-input" value="<?php echo date('Y-m-d'); ?>" required>
                </div>
                <div class="form-group">
                    <label for="due_date"><i class="fas fa-calendar-alt"></i> Data de Vencimento *</label>
                    <input type="date" id="due_date" name="due_date" class="vision-input" value="<?php echo date('Y-m-d', strtotime('+30 days')); ?>" required>
                </div>
            </div>

            <div id="projects-container" class="form-group" style="grid-column: 1 / -1; display: none;">
                <label><i class="fas fa-folder-open"></i> Projetos Concluídos (Não Faturados)</label>
                <p style="font-size: 0.85rem; color: var(--text-muted); margin: -5px 0 10px 0;">
                    Selecione um ou mais projetos. Os valores incluem impostos, markup e taxa de gerenciamento conforme cadastrados em cada projeto.
                </p>
                <div id="projects-checkbox-list" class="project-checkbox-list">
                    <span class="text-muted" style="padding: 10px;">Selecione um cliente para ver os projetos.</span>
                </div>
            </div>

            <hr class="form-divider">

            <div class="form-row" style="grid-template-columns: 1fr 1fr 1fr;">
                <div class="form-group">
                    <label for="currency"><i class="fas fa-money-bill-wave"></i> Moeda</label>
                    <select id="currency" name="currency" class="vision-select">
                        <option value="BRL">BRL</option>
                        <option value="USD">USD</option>
                        <option value="EUR">EUR</option>
                    </select>
                </div>
                <div class="form-group">
                    <label for="status"><i class="fas fa-tasks"></i> Status Inicial</label>
                    <select id="status" name="status" class="vision-select">
                        <option value="draft">Rascunho</option>
                        <option value="sent">Enviada</option>
                    </select>
                </div>
            </div>

            <div class="form-row" style="grid-template-columns: 1fr;">
                <div class="form-group">
                    <label for="notes"><i class="fas fa-clipboard"></i> Observações</label>
                    <textarea id="notes" name="notes" rows="3" class="vision-textarea" placeholder="Informações bancárias, termos de pagamento, etc."></textarea>
                </div>
            </div>

            <div class="invoice-totals-summary">
                <div class="total-item">
                    <span>Serviços:</span>
                    <span id="subtotal_display">—</span>
                </div>
                <div class="total-item" id="markup_row" style="display:none;">
                    <span>Markup:</span>
                    <span id="markup_display">—</span>
                </div>
                <div class="total-item" id="pmfee_row" style="display:none;">
                    <span>Taxa de Gerenciamento:</span>
                    <span id="pmfee_display">—</span>
                </div>
                <div class="total-item" id="tax_row" style="display:none;">
                    <span>Impostos:</span>
                    <span id="tax_display">—</span>
                </div>
                <div class="total-item grand-total">
                    <span>Valor Total:</span>
                    <span id="total_amount_display">—</span>
                </div>
            </div>

            <div class="form-actions">
                <button type="submit" class="vision-btn vision-btn-primary">
                    <i class="fas fa-save"></i> Salvar Fatura
                </button>
            </div>
        </form>
    </div>

    <div class="video-card">
        <div class="card-header-refined">
            <h2><i class="fas fa-file-invoice-dollar"></i> Faturas Emitidas</h2>
            <div class="search-filters-refined">
                <form method="GET" class="search-form-refined" action="invoices.php">
                    <div class="search-group-refined">
                        <input type="text" name="search" placeholder="Nº da fatura, cliente, status..." value="<?php echo htmlspecialchars($search); ?>" class="vision-search">
                        <button type="submit" class="vision-btn vision-btn-primary"><i class="fas fa-search"></i></button>
                        <?php if ($search): ?><a href="invoices.php" class="vision-btn vision-btn-secondary"><i class="fas fa-times"></i></a><?php endif; ?>
                    </div>
                </form>
            </div>
        </div>

        <?php if (empty($invoices)): ?>
            <div class="alert-warning" style="margin: 20px 30px;"><i class="fas fa-info-circle"></i>
                <?php echo $search ? 'Nenhuma fatura encontrada.' : 'Nenhuma fatura emitida ainda.'; ?>
            </div>
        <?php else: ?>
            <div class="vision-table-container">
                <table class="vision-table">
                    <thead>
                        <tr>
                            <th><i class="fas fa-hashtag"></i> Fatura</th>
                            <th><i class="fas fa-user-tie"></i> Cliente</th>
                            <th><i class="fas fa-calendar"></i> Emissão</th>
                            <th><i class="fas fa-calendar-alt"></i> Vencimento</th>
                            <th><i class="fas fa-money-bill-wave"></i> Valor Total</th>
                            <th><i class="fas fa-tasks"></i> Status</th>
                            <th><i class="fas fa-cogs"></i> Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($invoices as $invoice):
                            $status_info = $status_map[$invoice['status']] ?? ['label' => ucfirst($invoice['status']), 'class' => 'status-pending', 'icon' => 'fa-question-circle'];
                            // Usa 'total_amount' ou 'total' — compatibilidade com ambas as colunas
                            $display_total = !empty($invoice['total_amount']) ? $invoice['total_amount'] : $invoice['total'];
                        ?>
                            <tr>
                                <td><span class="project-name-refined"><?php echo htmlspecialchars($invoice['invoice_number']); ?></span></td>
                                <td><?php echo htmlspecialchars($invoice['client_name']); ?></td>
                                <td>
                                    <?php
                                    if (!empty($invoice['issue_date']) && $invoice['issue_date'] != '0000-00-00') {
                                        echo date('d/m/Y', strtotime($invoice['issue_date']));
                                    } else {
                                        echo '-';
                                    }
                                    ?>
                                </td>
                                <td><?php echo date('d/m/Y', strtotime($invoice['due_date'])); ?></td>
                                <td class="value-cell-refined" style="color: var(--accent-green);"><?php echo formatCurrency($display_total, $invoice['currency']); ?></td>
                                <td>
                                    <span class="status-badge-refined <?php echo $status_info['class']; ?>">
                                        <i class="fas <?php echo $status_info['icon']; ?>"></i> <?php echo htmlspecialchars($status_info['label']); ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="action-buttons-refined">
                                        <button type="button" class="action-btn-refined action-btn-edit" title="Alterar Status" onclick="openStatusModal(<?php echo $invoice['id']; ?>, '<?php echo $invoice['status']; ?>')">
                                            <i class="fas fa-exchange-alt"></i>
                                        </button>
                                        <a href="view_invoice.php?id=<?php echo $invoice['id']; ?>" class="action-btn-refined" title="Visualizar/Imprimir" target="_blank" style="background: rgba(59, 130, 246, 0.2); color: #3b82f6;">
                                            <i class="fas fa-eye"></i>
                                        </a>
                                        <form method="POST" style="display: inline;" onsubmit="return confirm('Tem certeza que deseja excluir esta fatura?');">
                                            <input type="hidden" name="action" value="delete_invoice">
                                            <input type="hidden" name="invoice_id" value="<?php echo $invoice['id']; ?>">
                                            <button type="submit" class="action-btn-refined action-btn-delete" title="Excluir">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div class="report-nav-buttons">
        <a href="index.php" class="vision-btn vision-btn-secondary"><i class="fas fa-home"></i> Voltar ao Dash-T101</a>
    </div>
</div>

<div id="statusModal" class="vision-modal">
    <div class="vision-modal-content" style="max-width: 500px;">
        <div class="vision-modal-header">
            <h3><i class="fas fa-exchange-alt"></i> Alterar Status da Fatura</h3>
            <button type="button" class="vision-modal-close" onclick="closeStatusModal()">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <form method="POST" class="vision-modal-form" action="invoices.php">
            <input type="hidden" name="action" value="update_status">
            <input type="hidden" name="invoice_id" id="modal_invoice_id">
            <div class="form-group">
                <label for="modal_status">Novo Status</label>
                <select id="modal_status" name="status" class="vision-select" onchange="togglePaymentFields()">
                    <option value="draft">Rascunho</option>
                    <option value="sent">Enviada</option>
                    <option value="paid">Paga</option>
                    <option value="overdue">Vencida</option>
                </select>
            </div>
            <div id="payment_fields" style="display: none;">
                <div class="form-group">
                    <label for="payment_date">Data de Pagamento</label>
                    <input type="date" id="payment_date" name="payment_date" class="vision-input">
                </div>
            </div>
            <div class="vision-modal-actions">
                <button type="submit" class="vision-btn vision-btn-primary"><i class="fas fa-save"></i> Salvar Status</button>
                <button type="button" class="vision-btn vision-btn-secondary" onclick="closeStatusModal()"><i class="fas fa-times"></i> Cancelar</button>
            </div>
        </form>
    </div>
</div>

<style>
/* Alertas */
.alert-success { opacity: 1; transition: opacity 1s ease-out; background: #22c55e; color: #fff; padding: 15px 30px; border-radius: 12px; margin-bottom: 20px; display: flex; align-items: center; gap: 10px; }
.alert-error { background: #ef4444; color: #fff; padding: 15px 30px; border-radius: 12px; margin-bottom: 20px; }
.alert-warning { background: #f9b42d; color: #1a1a1e; padding: 15px 30px; border-radius: 12px; font-weight: 500;}

.profile-header-card { display: flex; align-items: center; justify-content: center; }
.header-icon-container { background: rgba(255, 255, 255, 0.1); border-radius: 50%; width: 60px; height: 60px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
.header-text-container { margin-left: 20px; }
.header-text-container h2 { margin: 0 0 5px 0; padding: 0; font-size: 1.5rem; color: #fff; font-weight: 600; border: none; }
.report-nav-buttons { margin-bottom: 20px; display: flex; gap: 10px; flex-wrap: wrap; }

/* Formulário */
.video-card { background: linear-gradient(145deg, rgba(255, 255, 255, 0.02), rgba(255, 255, 255, 0.05)); border: 1px solid rgba(255, 255, 255, 0.08); border-radius: 20px; margin-bottom: 20px; }
.video-card > h2 { margin: 0; padding: 25px 30px 20px; font-size: 1.3rem; font-weight: 600; color: var(--text-primary); border-bottom: 1px solid rgba(255, 255, 255, 0.06); display: flex; gap: 10px; align-items: center; }
.vision-form-refined { padding: 25px 30px; }
.form-row { display: grid; gap: 15px; margin-bottom: 20px; }
.form-group { display: flex; flex-direction: column; gap: 8px; }
.form-group label { font-weight: 600; color: var(--text-secondary); font-size: 0.9rem; display: flex; align-items: center; gap: 6px; }
.vision-input, .vision-select { background: rgba(0,0,0,0.2); border: 1px solid rgba(255,255,255,0.1); border-radius: 12px; padding: 12px 16px; color: var(--text-primary); font-size: 0.95rem; width: 100%; box-sizing: border-box; }
.vision-input:focus, .vision-select:focus, .vision-textarea:focus { border-color: var(--brand-purple); box-shadow: 0 0 0 3px rgba(142, 68, 173, 0.2); background: rgba(255, 255, 255, 0.08); }
.vision-textarea { resize: vertical; min-height: 80px; font-family: inherit; background: rgba(0,0,0,0.2); border: 1px solid rgba(255,255,255,0.1); border-radius: 12px; padding: 12px 16px; color: var(--text-primary); font-size: 0.95rem; width: 100%; box-sizing: border-box; }
.form-actions { display: flex; gap: 15px; justify-content: flex-start; margin-top: 10px; }
.form-divider { border: none; height: 1px; background: rgba(255, 255, 255, 0.1); margin: 20px 0; }

/* Resumo de Totais */
.invoice-totals-summary { margin-top: 20px; padding-top: 20px; border-top: 1px solid rgba(255, 255, 255, 0.1); max-width: 350px; margin-left: auto; }
.total-item { display: flex; justify-content: space-between; font-size: 1rem; color: var(--text-secondary); margin-bottom: 10px; }
.total-item span:last-child { font-weight: 600; color: var(--text-primary); }
.total-item.grand-total { border-top: 1px solid rgba(255,255,255,0.15); padding-top: 10px; margin-top: 5px; }
.total-item.grand-total span { font-size: 1.2rem; font-weight: 700; color: var(--accent-green); }

/* Lista de Checkboxes de Projetos */
.project-checkbox-list { display: flex; flex-direction: column; gap: 8px; max-height: 250px; overflow-y: auto; background: rgba(255, 255, 255, 0.05); border: 1px solid rgba(255, 255, 255, 0.1); border-radius: 16px; padding: 10px; }
.project-checkbox-item { display: flex; align-items: center; padding: 10px 15px; background: rgba(0, 0, 0, 0.1); border-radius: 12px; transition: background 0.2s ease; cursor: pointer; }
.project-checkbox-item:hover { background: rgba(0, 0, 0, 0.2); }
.project-checkbox-item input[type="checkbox"] { margin-right: 12px; width: 18px; height: 18px; accent-color: var(--brand-purple); flex-shrink: 0; }
.project-checkbox-item .checkbox-title { flex-grow: 1; color: var(--text-primary); font-weight: 500; }
.project-checkbox-item .checkbox-amount { color: var(--accent-green); font-weight: 600; font-size: 0.9rem; padding-left: 10px; }
.project-checkbox-item .checkbox-breakdown { font-size: 0.78rem; color: var(--text-muted); margin-top: 2px; }

/* Botões */
.vision-btn { background: var(--brand-purple); color: white; border: 1px solid var(--brand-purple); border-radius: 30px; padding: 12px 24px; font-weight: 600; text-decoration: none; display: inline-flex; align-items: center; gap: 8px; cursor: pointer; transition: all 0.3s ease; font-size: 0.95rem; box-shadow: 0 4px 12px rgba(142, 68, 173, 0.3); }
.vision-btn:hover { background: var(--brand-purple-dark); transform: translateY(-1px); box-shadow: 0 6px 16px rgba(142, 68, 173, 0.4); }
.vision-btn-primary { background: var(--brand-purple); border-color: var(--brand-purple); padding: 10px 20px; font-size: 0.9rem; }
.vision-btn-secondary { background: rgba(255, 255, 255, 0.1); color: var(--text-primary); border-color: rgba(255, 255, 255, 0.2); box-shadow: 0 4px 12px rgba(0, 0, 0, 0.2); }
.vision-btn-secondary:hover { background: rgba(255, 255, 255, 0.15); border-color: rgba(255, 255, 255, 0.3); }

/* Tabela */
.card-header-refined { display: flex; justify-content: space-between; align-items: center; padding: 25px 30px 20px; border-bottom: 1px solid rgba(255, 255, 255, 0.06); }
.card-header-refined h2 { margin: 0 !important; padding: 0 !important; font-size: 1.3rem; border: none; }
.search-filters-refined, .search-form-refined, .search-group-refined { display: flex; align-items: center; gap: 12px; }
.vision-search { background: rgba(255, 255, 255, 0.05); border: 1px solid rgba(255, 255, 255, 0.1); border-radius: 30px; padding: 10px 16px; color: var(--text-primary); width: 250px; }
.vision-table-container { margin: 0; overflow-x: auto; padding-bottom: 10px; }
.vision-table { width: 100%; border-collapse: collapse; background: transparent; }
.vision-table th { background: rgba(255, 255, 255, 0.05); border-bottom: 1px solid rgba(255, 255, 255, 0.1); padding: 18px 20px; font-weight: 600; font-size: 0.9rem; color: var(--text-secondary); text-align: left; }
.vision-table td { padding: 20px; border-bottom: 1px solid rgba(255, 255, 255, 0.04); font-size: 0.95rem; vertical-align: middle; }
.vision-table tr:hover { background: rgba(255, 255, 255, 0.03); }
.vision-table tr:last-child td { border-bottom: none; }
.project-name-refined { font-weight: 600; color: var(--text-primary); font-size: 1rem; }
.value-cell-refined { font-weight: 600; }
.status-badge-refined { padding: 6px 12px; border-radius: 30px; font-size: 0.8rem; font-weight: 600; display: inline-flex; align-items: center; gap: 6px; }
.status-badge-refined.status-pending { background: rgba(255, 193, 7, .2); color: #ffd666; }
.status-badge-refined.status-in_progress { background: rgba(59, 130, 246, 0.2); color: #60a5fa; }
.status-badge-refined.status-completed { background: rgba(34, 197, 94, 0.2); color: #22c55e; }
.status-badge-refined.status-cancelled { background: rgba(239, 68, 68, 0.2); color: #f87171; }
.action-buttons-refined { display: flex; gap: 8px; align-items: center; }
.action-btn-refined { width: 36px; height: 36px; border-radius: 30px; border: 1px solid rgba(255, 255, 255, 0.1); color: var(--text-secondary); display: flex; align-items: center; justify-content: center; text-decoration: none; cursor: pointer; transition: all 0.3s ease; font-size: 0.9rem; background: rgba(255, 255, 255, 0.05); }
.action-btn-refined:hover { transform: translateY(-1px); box-shadow: 0 4px 12px rgba(0, 0, 0, 0.3); }
.action-btn-edit:hover { background: var(--brand-purple); color: white; border-color: var(--brand-purple); }
.action-btn-delete:hover { background: #ef4444; color: white; border-color: #ef4444; }

/* Modal */
.vision-modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0, 0, 0, 0.7); backdrop-filter: blur(10px); z-index: 1000; align-items: center; justify-content: center; }
.vision-modal.active { display: flex; }
.vision-modal-content { background: rgba(30, 30, 30, 0.95); backdrop-filter: blur(30px); border: 1px solid rgba(255, 255, 255, 0.1); border-radius: 24px; width: 90%; max-width: 500px; box-shadow: 0 20px 40px rgba(0, 0, 0, 0.5); }
.vision-modal-header { display: flex; justify-content: space-between; align-items: center; padding: 25px 30px 20px; border-bottom: 1px solid rgba(255, 255, 255, 0.1); }
.vision-modal-header h3 { margin: 0; color: var(--text-primary); font-size: 1.2rem; display: flex; align-items: center; gap: 8px; }
.vision-modal-close { background: none; border: none; color: var(--text-secondary); font-size: 1.2rem; cursor: pointer; width: 32px; height: 32px; display: flex; align-items: center; justify-content: center; border-radius: 16px; transition: all 0.3s ease; }
.vision-modal-close:hover { background: rgba(255, 255, 255, 0.1); color: var(--text-primary); }
.vision-modal-form { padding: 30px; }
.vision-modal-actions { display: flex; gap: 12px; justify-content: flex-end; margin-top: 20px; }

body { cursor: default !important; }
a, button, label, select, input[type="submit"], input[type="button"], input[type="reset"], input[type="checkbox"], input[type="radio"], [role="button"], [onclick] { cursor: pointer !important; }
</style>

<script>
/**
 * Mapa de dados dos projetos disponíveis para seleção.
 * Agora armazena TODOS os campos financeiros vindos da API.
 */
let projectData = {};

/**
 * Formata valor numérico como moeda.
 */
function formatCurrencyJS(value, currency) {
    if (isNaN(value)) value = 0;
    try {
        return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: currency }).format(value);
    } catch (e) {
        return currency + ' ' + parseFloat(value).toFixed(2);
    }
}

/**
 * CORRIGIDO: Calcula o resumo financeiro com base nos projetos selecionados,
 * usando os campos reais do BD (tax_amount, markup_amount, pm_fee).
 * Não há mais recálculo de imposto pelo formulário — usa o valor do projeto.
 */
function calculateProjectTotal() {
    const currency = document.getElementById('currency').value;

    let totalServicos = 0;
    let totalMarkup   = 0;
    let totalPmFee    = 0;
    let totalTax      = 0;

    const checked = document.querySelectorAll('#projects-checkbox-list input[type="checkbox"]:checked');
    checked.forEach(cb => {
        const pid = cb.value;
        if (projectData[pid]) {
            totalServicos += projectData[pid].total_amount;
            totalMarkup   += projectData[pid].markup_amount;
            totalPmFee    += projectData[pid].pm_fee;
            totalTax      += projectData[pid].tax_amount;
        }
    });

    const grandTotal = totalServicos + totalMarkup + totalPmFee + totalTax;

    // Atualiza serviços
    document.getElementById('subtotal_display').textContent = formatCurrencyJS(totalServicos, currency);

    // Mostra/esconde linhas de markup
    const mkpRow = document.getElementById('markup_row');
    if (totalMarkup > 0) {
        mkpRow.style.display = 'flex';
        document.getElementById('markup_display').textContent = formatCurrencyJS(totalMarkup, currency);
    } else {
        mkpRow.style.display = 'none';
    }

    // Mostra/esconde taxa de gerenciamento
    const pmRow = document.getElementById('pmfee_row');
    if (totalPmFee > 0) {
        pmRow.style.display = 'flex';
        document.getElementById('pmfee_display').textContent = formatCurrencyJS(totalPmFee, currency);
    } else {
        pmRow.style.display = 'none';
    }

    // Mostra/esconde impostos
    const taxRow = document.getElementById('tax_row');
    if (totalTax > 0) {
        taxRow.style.display = 'flex';
        document.getElementById('tax_display').textContent = formatCurrencyJS(totalTax, currency);
    } else {
        taxRow.style.display = 'none';
    }

    // Total geral
    document.getElementById('total_amount_display').textContent = formatCurrencyJS(grandTotal, currency);
}

/**
 * Busca projetos não faturados do cliente selecionado.
 * CORRIGIDO: Armazena todos os campos financeiros no mapa projectData.
 */
async function fetchUnbilledProjects(clientId) {
    const projectsContainer = document.getElementById('projects-container');
    const projectCheckboxList = document.getElementById('projects-checkbox-list');

    projectCheckboxList.innerHTML = '<span class="text-muted" style="padding: 10px;">Buscando projetos...</span>';
    projectsContainer.style.display = 'block';
    projectData = {};
    calculateProjectTotal();

    if (!clientId) {
        projectCheckboxList.innerHTML = '<span class="text-muted" style="padding: 10px;">Selecione um cliente para ver os projetos.</span>';
        return;
    }

    try {
        const formData = new FormData();
        formData.append('client_id', clientId);

        const response = await fetch('invoices.php?api=get_unbilled_projects', {
            method: 'POST',
            body: formData
        });

        if (!response.ok) throw new Error('Falha na resposta da rede.');

        const data = await response.json();
        if (data.error) throw new Error(data.error);

        projectCheckboxList.innerHTML = '';

        if (data.projects && data.projects.length > 0) {
            data.projects.forEach(project => {
                // Armazena TODOS os campos financeiros para uso no cálculo
                projectData[project.id] = {
                    total_amount:    project.total_amount,
                    tax_amount:      project.tax_amount,
                    tax_percentage:  project.tax_percentage,
                    pm_fee:          project.pm_fee,
                    pm_fee_type:     project.pm_fee_type,
                    pm_fee_percentage: project.pm_fee_percentage,
                    markup_amount:   project.markup_amount,
                    markup_percentage: project.markup_percentage,
                    currency:        project.currency,
                    grand_total:     project.grand_total
                };

                const grandTotal = project.grand_total;
                const currency   = project.currency || 'BRL';

                // Monta detalhes do breakdown para exibição no checkbox
                let breakdownParts = [];
                if (project.markup_amount > 0) {
                    breakdownParts.push(`Markup: ${formatCurrencyJS(project.markup_amount, currency)}`);
                }
                if (project.pm_fee > 0) {
                    breakdownParts.push(`Ger.: ${formatCurrencyJS(project.pm_fee, currency)}`);
                }
                if (project.tax_amount > 0) {
                    breakdownParts.push(`Imp.: ${formatCurrencyJS(project.tax_amount, currency)}`);
                }
                const breakdownHTML = breakdownParts.length > 0
                    ? `<div class="checkbox-breakdown">${breakdownParts.join(' · ')}</div>`
                    : '';

                const itemHTML = `
                    <label class="project-checkbox-item" style="flex-direction: column; align-items: flex-start;">
                        <div style="display:flex; align-items:center; width:100%;">
                            <input type="checkbox" name="project_ids[]" value="${project.id}">
                            <span class="checkbox-title" style="margin-left:12px;">${escapeHTML(project.title)} <small><a href="view_invoice.php?id=${project.id}&type=project" target="_blank" style="color:#7b1fa2;">Ver Detalhes</a></small></span>
                            <span class="checkbox-amount">${formatCurrencyJS(grandTotal, currency)}</span>
                        </div>
                        ${breakdownHTML}
                    </label>
                `;
                projectCheckboxList.innerHTML += itemHTML;
            });

            projectCheckboxList.querySelectorAll('input[type="checkbox"]').forEach(cb => {
                cb.addEventListener('change', calculateProjectTotal);
            });

        } else {
            projectCheckboxList.innerHTML = '<span class="text-muted" style="padding: 10px;">Nenhum projeto concluído para faturar.</span>';
        }

        projectsContainer.style.display = 'block';

    } catch (error) {
        console.error(error);
        projectCheckboxList.innerHTML = `<span class="text-muted" style="padding: 10px; color: #ef4444;">Erro ao carregar projetos: ${escapeHTML(error.message)}</span>`;
        projectsContainer.style.display = 'block';
    }
}

function escapeHTML(str) {
    if (typeof str !== 'string') return '';
    return str.replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'})[m]);
}

// --- Funções do Modal de Status ---
function openStatusModal(invoiceId, currentStatus) {
    document.getElementById('modal_invoice_id').value = invoiceId;
    document.getElementById('modal_status').value = currentStatus;
    document.getElementById('statusModal').classList.add('active');
    togglePaymentFields();
}
function closeStatusModal() {
    document.getElementById('statusModal').classList.remove('active');
}
function togglePaymentFields() {
    const status = document.getElementById('modal_status').value;
    const paymentFields = document.getElementById('payment_fields');
    if (status === 'paid') {
        paymentFields.style.display = 'block';
        const paymentDateInput = document.getElementById('payment_date');
        if (!paymentDateInput.value) {
            paymentDateInput.value = new Date().toISOString().split('T')[0];
        }
    } else {
        paymentFields.style.display = 'none';
    }
}

// --- Event Listeners ---
document.addEventListener('DOMContentLoaded', function() {
    const clientSelect  = document.getElementById('client_id');
    const currencySelect = document.getElementById('currency');

    clientSelect.addEventListener('change', function() {
        fetchUnbilledProjects(this.value);
        const selectedCurrency = this.options[this.selectedIndex].dataset.currency;
        if (selectedCurrency) currencySelect.value = selectedCurrency;
        calculateProjectTotal();
    });

    currencySelect.addEventListener('change', calculateProjectTotal);

    document.getElementById('statusModal').addEventListener('click', function(e) {
        if (e.target === this) closeStatusModal();
    });
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' && document.getElementById('statusModal').classList.contains('active')) {
            closeStatusModal();
        }
    });

    const successAlert = document.getElementById('success-alert');
    if (successAlert) {
        setTimeout(() => {
            successAlert.style.opacity = '0';
            setTimeout(() => { successAlert.remove(); }, 1000);
        }, 5000);
    }
});
</script>

<?php include __DIR__ . '/../vision/includes/footer.php'; ?>