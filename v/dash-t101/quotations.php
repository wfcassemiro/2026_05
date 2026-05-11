<?php
// quotations.php - Listagem e Gerenciamento de Orçamentos
header('Content-Type: text/html; charset=UTF-8');
mb_internal_encoding('UTF-8');
mb_http_output('UTF-8');
date_default_timezone_set('America/Sao_Paulo');

session_start();

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/dash_database.php';
require_once __DIR__ . '/../config/dash_functions.php';

if (!isset($_SESSION['user_id']) && function_exists('isLoggedIn') && !isLoggedIn()) {
    header('Location: /login.php');
    exit;
}
$currentUserId = $_SESSION['user_id'];

// ==================== PROCESSAMENTO AJAX ====================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action'])) {
    header('Content-Type: application/json');
    try {
        global $pdo;
        $act = $_POST['ajax_action'];

        if ($act === 'delete_quotation') {
            $stmt = $pdo->prepare("DELETE FROM dash_quotations WHERE id = ? AND user_id = ?");
            $stmt->execute([$_POST['quotation_id'], $currentUserId]);
            echo json_encode(['success' => true]);
            exit;
        }

        if ($act === 'update_status') {
            $stmt = $pdo->prepare("UPDATE dash_quotations SET status = ? WHERE id = ? AND user_id = ?");
            $stmt->execute([$_POST['status'], $_POST['quotation_id'], $currentUserId]);
            echo json_encode(['success' => true]);
            exit;
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        exit;
    }
}

// ==================== BUSCA DE DADOS ====================
try {
    global $pdo;
    $stmt = $pdo->prepare("
        SELECT q.*, c.company as client_company, c.name as client_name 
        FROM dash_quotations q 
        LEFT JOIN dash_clients c ON q.client_id = c.id 
        WHERE q.user_id = ? 
        ORDER BY q.updated_at DESC
    ");
    $stmt->execute([$currentUserId]);
    $quotationsList = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    error_log("Erro ao buscar orçamentos: " . $e->getMessage());
    $quotationsList = [];
}

// Função para calcular o total lendo o JSON de cada orçamento
function calcularTotalOrcamento($itemsJson, $paramsJson) {
    $items = json_decode($itemsJson, true) ?: [];
    $params = json_decode($paramsJson, true) ?: [];
    
    $costTotal = 0;
    foreach ($items as $c) {
        $u = (float)($c['unit_cost'] ?? 0);
        $qtd = (float)($c['quantidade'] ?? ($c['total_palavras'] ?? 1));
        $costTotal += $u * $qtd;
    }
    
    $pmVal = 0;
    if ($params['use_pm'] ?? true) {
        if (($params['pm_type'] ?? 'percentual') === 'percentual') {
            $pmVal = $costTotal * (($params['pm_value'] ?? 10) / 100);
        } else {
            $pmVal = $params['pm_value'] ?? 0;
        }
    }
    $costTotalWithPm = $costTotal + $pmVal;
    
    $mk = ($params['use_markup'] ?? true) ? (float)($params['markup_pct'] ?? 0) : 0;
    $tx = ($params['use_tax'] ?? true) ? (float)($params['tax_pct'] ?? 0) : 0;
    
    $sub = $costTotalWithPm * (1 + $mk/100);
    $final = $sub * (1 + $tx/100);
    
    return round($final, 2);
}

$statusMap = [
    'draft' => ['label' => 'Rascunho', 'color' => '#94a3b8'],
    'sent' => ['label' => 'Enviado', 'color' => '#3b82f6'],
    'accepted' => ['label' => 'Aprovado', 'color' => '#10b981'],
    'rejected' => ['label' => 'Recusado', 'color' => '#ef4444'],
    'expired' => ['label' => 'Expirado', 'color' => '#f59e0b']
];

include __DIR__ . '/../vision/includes/head.php';
include __DIR__ . '/../vision/includes/header.php';
include __DIR__ . '/../vision/includes/sidebar.php';
?>

<style>
.profile-header-card {
    background: linear-gradient(135deg, #7c3aed 0%, #6d28d9 100%);
    border-radius: 16px; padding: 25px; margin-bottom: 30px;
    display: flex; align-items: center; box-shadow: 0 10px 25px -5px rgba(124, 58, 237, 0.5);
}
.header-icon-container {
    width: 60px; height: 60px; background: rgba(255,255,255,0.2); border-radius: 50%;
    display: flex; align-items: center; justify-content: center; font-size: 28px; margin-right: 20px;
}
.header-text-container h2 { margin: 0; font-size: 1.8rem; font-weight: 700; color: #fff; }
.header-text-container p { margin: 5px 0 0; opacity: 0.9; color: #fff; }

.video-card {
    background: rgba(30, 41, 59, 0.7); backdrop-filter: blur(12px);
    border: 1px solid rgba(255, 255, 255, 0.1); border-radius: 16px;
    margin-bottom: 25px; overflow: hidden; padding: 20px;
}

.vision-table { width: 100%; border-collapse: collapse; color: #fff; }
.vision-table th { text-align: left; padding: 15px; color: #94a3b8; border-bottom: 1px solid rgba(255,255,255,0.1); font-size: 0.9rem; text-transform: uppercase; letter-spacing: 0.5px; }
.vision-table td { padding: 15px; border-bottom: 1px solid rgba(255,255,255,0.05); vertical-align: middle; }
.vision-table tr:hover td { background: rgba(255,255,255,0.02); }

.vision-btn {
    padding: 10px 20px; border-radius: 30px; border: none; cursor: pointer;
    font-weight: 600; font-size: 0.9rem; display: inline-flex; align-items: center; gap: 8px; transition: all 0.2s; text-decoration: none;
}
.vision-btn-primary { background: linear-gradient(135deg, #8b5cf6 0%, #7c3aed 100%); color: white; }
.vision-btn-primary:hover { box-shadow: 0 0 15px rgba(139, 92, 246, 0.4); transform: translateY(-1px); color: white; }
.vision-btn-secondary { background: rgba(255, 255, 255, 0.1); color: white; }
.vision-btn-secondary:hover { background: rgba(255, 255, 255, 0.2); color: white; }
.vision-btn-success { background: linear-gradient(135deg, #10b981 0%, #059669 100%); color: white; }

.btn-icon { padding: 8px 12px; font-size: 0.9rem; border-radius: 8px; }
.btn-delete-contrast { background: rgba(239, 68, 68, 0.1) !important; border: 1px solid rgba(239, 68, 68, 0.3); color: #ef4444 !important; }
.btn-delete-contrast:hover { background: #ef4444 !important; color: #fff !important; }

.status-select {
    background: rgba(0,0,0,0.3); color: #fff; border: 1px solid rgba(255,255,255,0.2);
    border-radius: 20px; padding: 6px 12px; font-size: 0.85rem; font-weight: 600;
    cursor: pointer; outline: none;
}
.status-select option { background: #1e293b; color: #fff; }

.action-btns { display: flex; gap: 8px; }

/* Modal Styles */
.vision-modal { display: none; position: fixed; inset: 0; background: rgba(0, 0, 0, 0.8); backdrop-filter: blur(8px); z-index: 9999; align-items: center; justify-content: center; }
.vision-modal.active { display: flex; animation: fadeIn 0.2s; }
.vision-modal-content { background: #1e293b; border: 1px solid rgba(255,255,255,0.1); border-radius: 16px; width: 90%; max-width: 700px; padding: 30px; box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.5); max-height: 90vh; overflow-y: auto; }
.modal-header { display: flex; justify-content: space-between; margin-bottom: 25px; border-bottom: 1px solid rgba(255,255,255,0.1); padding-bottom: 15px; }
.modal-header h3 { margin: 0; font-size: 1.4rem; color: #fff; }
.btn-close { background: none; border: none; color: #64748b; font-size: 1.5rem; cursor: pointer; }

.preview-table { width: 100%; border-collapse: collapse; margin-top: 15px; }
.preview-table th { text-align: left; padding: 10px; color: #94a3b8; border-bottom: 1px solid rgba(255,255,255,0.1); }
.preview-table td { padding: 10px; color: #fff; border-bottom: 1px solid rgba(255,255,255,0.05); }

.preview-total { margin-top: 20px; text-align: right; font-size: 1.3rem; color: #34d399; font-weight: bold; background: rgba(16, 185, 129, 0.1); padding: 15px; border-radius: 8px; }

@keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
</style>

<div class="main-content">
    <div class="profile-header-card">
        <div class="header-icon-container"><i class="fas fa-file-invoice-dollar"></i></div>
        <div class="header-text-container">
            <h2>Meus Orçamentos</h2>
            <p>Gerencie, visualize e acompanhe o status de suas propostas comerciais</p>
        </div>
    </div>

    <div style="margin-bottom: 25px;">
        <a href="budget.php" class="vision-btn vision-btn-primary">
            <i class="fas fa-plus-circle"></i> Novo orçamento
        </a>
    </div>

    <div class="video-card">
        <div style="overflow-x: auto;">
            <table class="vision-table">
                <thead>
                    <tr>
                        <th>Título / Data</th>
                        <th>Cliente</th>
                        <th>Status</th>
                        <th>Valor Total</th>
                        <th>Ações</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($quotationsList)): ?>
                    <tr>
                        <td colspan="5" style="text-align: center; color: #64748b; padding: 30px;">Nenhum orçamento salvo encontrado.</td>
                    </tr>
                    <?php else: ?>
                        <?php foreach ($quotationsList as $q): 
                            $clientName = !empty($q['client_company']) ? $q['client_company'] : ($q['client_name'] ?? 'Cliente não informado');
                            $dateStr = date('d/m/Y H:i', strtotime($q['updated_at']));
                            
                            $langPairs = json_decode($q['language_pairs'], true) ?? [];
                            $currency = $langPairs['currency'] ?? 'BRL';
                            
                            $totalVal = calcularTotalOrcamento($q['items_data'], $q['service_details']);
                            $totalFormatted = number_format($totalVal, 2, ',', '.');
                        ?>
                        <tr id="row-<?= $q['id'] ?>">
                            <td>
                                <strong style="color: #c4b5fd; font-size: 1.05rem;"><?= htmlspecialchars($q['title']) ?></strong>
                                <div style="font-size: 0.8rem; color: #94a3b8; margin-top: 4px;"><i class="far fa-clock"></i> <?= $dateStr ?></div>
                            </td>
                            <td>
                                <?= htmlspecialchars($clientName) ?>
                            </td>
                            <td>
                                <select class="status-select" onchange="updateStatus(<?= $q['id'] ?>, this.value)" style="color: <?= $statusMap[$q['status']]['color'] ?? '#fff' ?>; border-color: <?= $statusMap[$q['status']]['color'] ?? '#fff' ?>;">
                                    <?php foreach ($statusMap as $key => $data): ?>
                                        <option value="<?= $key ?>" <?= $q['status'] === $key ? 'selected' : '' ?> style="color: #fff;"><?= $data['label'] ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td>
                                <strong><?= $currency ?> <?= $totalFormatted ?></strong>
                            </td>
                            <td class="action-btns">
                                <button onclick="previewQuotation(<?= $q['id'] ?>)" class="vision-btn btn-icon vision-btn-secondary" title="Exibir Resumo">
                                    <i class="fas fa-eye"></i>
                                </button>
                                <a href="budget.php" class="vision-btn btn-icon vision-btn-primary" title="Abrir no Gerador" onclick="alert('No gerador, clique em \'Carregar orçamento\' e selecione esta proposta.')">
                                    <i class="fas fa-edit"></i>
                                </a>
                                <button onclick="deleteQuotation(<?= $q['id'] ?>)" class="vision-btn btn-icon btn-delete-contrast" title="Excluir">
                                    <i class="fas fa-trash"></i>
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div id="modalPreview" class="vision-modal">
    <div class="vision-modal-content">
        <div class="modal-header">
            <h3><i class="fas fa-search"></i> Resumo do Orçamento</h3>
            <button class="btn-close" onclick="document.getElementById('modalPreview').classList.remove('active')">&times;</button>
        </div>
        
        <div style="margin-bottom: 15px; color: #cbd5e1;">
            <strong style="color: #fff;">Título:</strong> <span id="prevTitle"></span><br>
            <strong style="color: #fff;">Cliente:</strong> <span id="prevClient"></span>
        </div>

        <h4 style="color: #8b5cf6; margin-top: 20px; margin-bottom: 10px; font-size: 1.1rem;">Itens de Custo (Base)</h4>
        <div style="background: rgba(0,0,0,0.2); border-radius: 8px; padding: 15px;">
            <table class="preview-table">
                <thead>
                    <tr>
                        <th>Serviço</th>
                        <th>Fornecedor</th>
                        <th>Qtd</th>
                        <th>V. Unitário</th>
                    </tr>
                </thead>
                <tbody id="prevItemsBody">
                </tbody>
            </table>
        </div>

        <div class="preview-total">
            Total Final (c/ Impostos/Markup): <span id="prevCurrency"></span> <span id="prevTotal"></span>
        </div>
        
        <div style="text-align: right; margin-top: 25px;">
            <button class="vision-btn vision-btn-secondary" onclick="document.getElementById('modalPreview').classList.remove('active')">Fechar</button>
        </div>
    </div>
</div>

<script>
// Armazena os dados processados no PHP para renderizar o Modal sem precisar de novos AJAX
const quotationsData = <?= json_encode(array_map(function($q) {
    return [
        'id' => $q['id'],
        'title' => $q['title'],
        'client' => !empty($q['client_company']) ? $q['client_company'] : ($q['client_name'] ?? 'Não informado'),
        'items' => json_decode($q['items_data'], true) ?: [],
        'currency' => (json_decode($q['language_pairs'], true)['currency'] ?? 'BRL'),
        'total' => number_format(calcularTotalOrcamento($q['items_data'], $q['service_details']), 2, ',', '.')
    ];
}, $quotationsList)) ?>;

function previewQuotation(id) {
    const data = quotationsData.find(q => q.id == id);
    if (!data) return;

    document.getElementById('prevTitle').textContent = data.title;
    document.getElementById('prevClient').textContent = data.client;
    document.getElementById('prevCurrency').textContent = data.currency;
    document.getElementById('prevTotal').textContent = data.total;

    const tbody = document.getElementById('prevItemsBody');
    tbody.innerHTML = '';

    if (data.items.length === 0) {
        tbody.innerHTML = '<tr><td colspan="4" style="text-align:center; color:#94a3b8;">Nenhum item registrado.</td></tr>';
    } else {
        data.items.forEach(item => {
            const tr = document.createElement('tr');
            
            // Tratativa para os layouts variados do budget.php (Normal vs Revisão/Lauda)
            const serv = item.service || 'Geral';
            const prov = item.provider_name || 'Interno';
            const qty = item.quantidade || item.total_palavras || 1;
            const unitCost = item.unit_cost ? parseFloat(item.unit_cost).toLocaleString('pt-BR', {minimumFractionDigits: 2}) : '0,00';
            
            tr.innerHTML = `
                <td>${serv} ${item.unidade ? `<br><small style="color:#64748b;">(${item.unidade})</small>` : ''}</td>
                <td>${prov}</td>
                <td>${qty}</td>
                <td>${unitCost}</td>
            `;
            tbody.appendChild(tr);
        });
    }

    document.getElementById('modalPreview').classList.add('active');
}

function updateStatus(id, newStatus) {
    const fd = new FormData();
    fd.append('ajax_action', 'update_status');
    fd.append('quotation_id', id);
    fd.append('status', newStatus);

    fetch('', { method: 'POST', body: fd })
    .then(r => r.json())
    .then(res => {
        if (!res.success) {
            alert('Erro ao atualizar status: ' + res.message);
        } else {
            // Atualiza a cor do select com base no mapa (hardcoded para JS rápido)
            const colors = {
                'draft': '#94a3b8', 'sent': '#3b82f6', 
                'accepted': '#10b981', 'rejected': '#ef4444', 'expired': '#f59e0b'
            };
            const select = document.querySelector(`#row-${id} .status-select`);
            if (select) {
                select.style.color = colors[newStatus];
                select.style.borderColor = colors[newStatus];
            }
        }
    });
}

function deleteQuotation(id) {
    if (!confirm('Tem certeza que deseja excluir permanentemente este orçamento?')) return;

    const fd = new FormData();
    fd.append('ajax_action', 'delete_quotation');
    fd.append('quotation_id', id);

    fetch('', { method: 'POST', body: fd })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            const row = document.getElementById('row-' + id);
            if (row) row.remove();
        } else {
            alert('Erro ao excluir: ' + res.message);
        }
    });
}
</script>

<?php include __DIR__ . '/../vision/includes/footer.php'; ?>