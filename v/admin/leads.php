<?php
/**
 * Painel de Leads - Área Administrativa
 * Acesso restrito a administradores
 */

session_start();

// Verifica autenticação e permissão de admin
if (!isset($_SESSION['user_id']) || !isset($_SESSION['is_admin']) || !$_SESSION['is_admin']) {
    header('Location: /login.php');
    exit;
}

require_once __DIR__ . '/../config/database.php';

$page_title = 'Gerenciar Leads - Admin';
$success_message = '';
$error_message = '';

// Verificar se as colunas existem, se não, cria
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM leads LIKE 'pode_receber_email'");
    if ($stmt->rowCount() === 0) {
        $pdo->exec("ALTER TABLE leads ADD COLUMN pode_receber_email TINYINT(1) DEFAULT 1");
    }
    
    $stmtInd = $pdo->query("SHOW COLUMNS FROM leads LIKE 'indicacao'");
    if ($stmtInd->rowCount() === 0) {
        $pdo->exec("ALTER TABLE leads ADD COLUMN indicacao VARCHAR(255) DEFAULT NULL");
    }
} catch (PDOException $e) {
    error_log("Erro estrutural leads: " . $e->getMessage());
}

// ---------------------------------------------------------
// REGRAS DE FILTRO E SQL BASE
// ---------------------------------------------------------
$filter_fonte = $_GET['fonte'] ?? '';
$filter_data_inicio = $_GET['data_inicio'] ?? '';
$filter_data_fim = $_GET['data_fim'] ?? '';
$filter_email_status = $_GET['email_status'] ?? '';
$filter_indicacao = trim($_GET['indicacao'] ?? '');
$search = $_GET['search'] ?? '';

$sql_base = " FROM leads WHERE 1=1";
$params_filtro = [];

if (!empty($filter_fonte)) {
    $sql_base .= " AND fonte = ?";
    $params_filtro[] = $filter_fonte;
}
if (!empty($filter_data_inicio)) {
    $sql_base .= " AND DATE(created_at) >= ?";
    $params_filtro[] = $filter_data_inicio;
}
if (!empty($filter_data_fim)) {
    $sql_base .= " AND DATE(created_at) <= ?";
    $params_filtro[] = $filter_data_fim;
}
if ($filter_email_status === 'enabled') {
    $sql_base .= " AND COALESCE(pode_receber_email, 1) = 1";
} elseif ($filter_email_status === 'disabled') {
    $sql_base .= " AND COALESCE(pode_receber_email, 1) = 0";
}
if (!empty($filter_indicacao)) {
    $sql_base .= " AND indicacao LIKE ?";
    $params_filtro[] = "%$filter_indicacao%";
}
if (!empty($search)) {
    $sql_base .= " AND (nome LIKE ? OR email LIKE ? OR whatsapp LIKE ?)";
    $searchTerm = "%$search%";
    $params_filtro[] = $searchTerm;
    $params_filtro[] = $searchTerm;
    $params_filtro[] = $searchTerm;
}

// ---------------------------------------------------------
// PROCESSAR AÇÕES POST
// ---------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    
    if ($_POST['action'] === 'delete_lead' && isset($_POST['lead_id'])) {
        try {
            $stmt = $pdo->prepare("DELETE FROM leads WHERE id = ?");
            $stmt->execute([$_POST['lead_id']]);
            $success_message = "Lead excluído com sucesso!";
        } catch (PDOException $e) {
            $error_message = "Erro ao excluir lead: " . $e->getMessage();
        }
    }
    
    if ($_POST['action'] === 'toggle_email' && isset($_POST['lead_id'])) {
        try {
            $new_status = isset($_POST['pode_receber_email']) ? 1 : 0;
            $stmt = $pdo->prepare("UPDATE leads SET pode_receber_email = ? WHERE id = ?");
            $stmt->execute([$new_status, $_POST['lead_id']]);
            $success_message = $new_status ? "Adicionado à lista de e-mails!" : "Removido da lista de e-mails!";
        } catch (PDOException $e) {
            $error_message = "Erro ao atualizar permissão: " . $e->getMessage();
        }
    }
    
    if ($_POST['action'] === 'bulk_toggle_email' && isset($_POST['lead_ids'])) {
        try {
            $new_status = ($_POST['bulk_status'] === 'enable') ? 1 : 0;
            $lead_ids = $_POST['lead_ids'];
            $placeholders = implode(',', array_fill(0, count($lead_ids), '?'));
            $stmt = $pdo->prepare("UPDATE leads SET pode_receber_email = ? WHERE id IN ($placeholders)");
            $params = array_merge([$new_status], $lead_ids);
            $stmt->execute($params);
            $count = count($lead_ids);
            $success_message = "$count lead(s) atualizado(s)!";
        } catch (PDOException $e) {
            $error_message = "Erro ao atualizar em lote: " . $e->getMessage();
        }
    }
    
    if ($_POST['action'] === 'export_csv') {
        try {
            $sql_csv = "SELECT nome, email, whatsapp, fonte, indicacao, COALESCE(pode_receber_email, 1) as pode_receber_email, created_at " . $sql_base . " ORDER BY created_at DESC";
            $stmt = $pdo->prepare($sql_csv);
            $stmt->execute($params_filtro);
            $leads_csv = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="leads_filtrados_' . date('Y-m-d_H-i-s') . '.csv"');
            
            $output = fopen('php://output', 'w');
            fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF)); // BOM UTF-8
            
            fputcsv($output, ['Nome', 'E-mail', 'WhatsApp', 'Fonte', 'Indicação/Palestrante', 'Recebe E-mails', 'Data/Hora Cadastro'], ';');
            
            foreach ($leads_csv as $lead) {
                fputcsv($output, [
                    $lead['nome'],
                    $lead['email'],
                    $lead['whatsapp'],
                    $lead['fonte'],
                    $lead['indicacao'],
                    $lead['pode_receber_email'] ? 'Sim' : 'Não',
                    date('d/m/Y H:i:s', strtotime($lead['created_at']))
                ], ';');
            }
            fclose($output);
            exit;
        } catch (PDOException $e) {
            $error_message = "Erro ao exportar: " . $e->getMessage();
        }
    }
    
    // Ajax para buscar o token e preparar a mensagem do WhatsApp
    if ($_POST['action'] === 'get_magic_link' && isset($_POST['lead_email'])) {
        header('Content-Type: application/json');
        try {
            // Busca o usuário pelo e-mail
            $stmtUser = $pdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
            $stmtUser->execute([$_POST['lead_email']]);
            $user_id = $stmtUser->fetchColumn();
            
            if ($user_id) {
                // Pega o token
                $stmtToken = $pdo->prepare("SELECT token FROM live_magic_links WHERE user_id = ? AND expires_at > NOW() ORDER BY expires_at DESC LIMIT 1");
                $stmtToken->execute([$user_id]);
                $token = $stmtToken->fetchColumn();
                
                if ($token) {
                    $link = "https://" . $_SERVER['HTTP_HOST'] . "/acesso-live.php?token=" . $token;
                    
                    // Busca informações da palestra atual para montar a mensagem
                    $stmtLec = $pdo->query("SELECT speaker, announcement_date, lecture_time FROM upcoming_announcements WHERE announcement_date >= CURDATE() AND is_active = 1 ORDER BY announcement_date ASC, lecture_time ASC LIMIT 1");
                    $lecture = $stmtLec->fetch(PDO::FETCH_ASSOC);
                    
                    if ($lecture) {
                        $palestrante = $lecture['speaker'];
                        $dia = date('d/m/Y', strtotime($lecture['announcement_date']));
                        $hora = substr($lecture['lecture_time'], 0, 5);
                    } else {
                        $palestrante = 'nossos convidados';
                        $dia = 'em breve';
                        $hora = '';
                    }
                    
                    $msg_wpp = "Aqui está seu link para assistir à palestra de $palestrante. Basta clicar e acessar. Nos vemos na palestra, no dia $dia, às $hora. Um abraço da Equipe T101. $link";
                    
                    echo JSON_encode(['success' => true, 'link' => $link, 'msg_wpp' => $msg_wpp]);
                    exit;
                }
            }
            echo JSON_encode(['success' => false, 'message' => 'Token não encontrado ou expirado para este e-mail.']);
            exit;
        } catch (Exception $e) {
            echo JSON_encode(['success' => false, 'message' => 'Erro no banco: ' . $e->getMessage()]);
            exit;
        }
    }
}

// ---------------------------------------------------------
// BUSCAR LEADS PARA LISTAGEM
// ---------------------------------------------------------
$sql_list = "SELECT *, COALESCE(pode_receber_email, 1) as pode_receber_email " . $sql_base . " ORDER BY created_at DESC";
try {
    $stmt = $pdo->prepare($sql_list);
    $stmt->execute($params_filtro);
    $leads = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $leads = [];
    $error_message = "Erro ao buscar leads: " . $e->getMessage();
}

// Estatísticas
try {
    $stats = [];
    $stats['total'] = $pdo->query("SELECT COUNT(*) FROM leads")->fetchColumn();
    $stats['recebem_email'] = $pdo->query("SELECT COUNT(*) FROM leads WHERE COALESCE(pode_receber_email, 1) = 1")->fetchColumn();
    $stats['hoje'] = $pdo->query("SELECT COUNT(*) FROM leads WHERE DATE(created_at) = CURDATE()")->fetchColumn();
    $stats['semana'] = $pdo->query("SELECT COUNT(*) FROM leads WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)")->fetchColumn();
    $stats['mes'] = $pdo->query("SELECT COUNT(*) FROM leads WHERE MONTH(created_at) = MONTH(NOW()) AND YEAR(created_at) = YEAR(NOW())")->fetchColumn();
    $stats['fontes'] = $pdo->query("SELECT fonte, COUNT(*) as total FROM leads GROUP BY fonte ORDER BY total DESC")->fetchAll(PDO::FETCH_ASSOC);
    $stats['indicacoes'] = $pdo->query("SELECT indicacao, COUNT(*) as total FROM leads WHERE indicacao IS NOT NULL AND indicacao != '' GROUP BY indicacao ORDER BY indicacao ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $stats = ['total'=>0,'recebem_email'=>0,'hoje'=>0,'semana'=>0,'mes'=>0,'fontes'=>[], 'indicacoes'=>[]];
}

include __DIR__ . '/../vision/includes/head.php';
include __DIR__ . '/../vision/includes/header.php';
include __DIR__ . '/../vision/includes/sidebar.php';
?>

<style>
.leads-container { padding: 20px; }
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 25px; flex-wrap: wrap; gap: 15px; }
.page-header h1 { color: #c084fc; margin: 0; display: flex; align-items: center; gap: 12px; }
.header-actions { display: flex; gap: 10px; flex-wrap: wrap; }
.stats-grid { display: grid; grid-template-columns: repeat(5, 1fr); gap: 20px; margin-bottom: 25px; }
.stat-card { background: rgba(30, 30, 30, 0.8); border: 1px solid rgba(255, 255, 255, 0.1); border-radius: 12px; padding: 20px; text-align: center; }
.stat-card .stat-number { font-size: 2.2rem; font-weight: bold; color: #c084fc; margin-bottom: 5px; }
.stat-card .stat-label { color: rgba(255, 255, 255, 0.7); font-size: 0.85rem; }
.stat-card.highlight { background: linear-gradient(135deg, rgba(192, 132, 252, 0.2), rgba(139, 92, 246, 0.1)); border-color: rgba(192, 132, 252, 0.3); }
.stat-card.stat-green { background: linear-gradient(135deg, rgba(16, 185, 129, 0.2), rgba(16, 185, 129, 0.1)); border-color: rgba(16, 185, 129, 0.3); }
.filters-card { background: rgba(30, 30, 30, 0.8); border: 1px solid rgba(255, 255, 255, 0.1); border-radius: 12px; padding: 20px; margin-bottom: 25px; }
.filters-card h3 { color: #c084fc; margin: 0 0 15px 0; font-size: 1rem; display: flex; align-items: center; gap: 8px; }
.filters-form { display: flex; flex-wrap: wrap; gap: 15px; align-items: flex-end; }
.filter-group { flex: 1; min-width: 140px; }
.filter-group label { display: block; margin-bottom: 5px; color: rgba(255, 255, 255, 0.8); font-size: 0.85rem; }
.filter-group input, .filter-group select { width: 100%; padding: 10px 12px; border: 1px solid rgba(255, 255, 255, 0.2); border-radius: 8px; background: rgba(0, 0, 0, 0.3); color: white; font-size: 0.9rem; }
.btn { padding: 10px 20px; border: none; border-radius: 8px; cursor: pointer; font-weight: 600; font-size: 0.9rem; display: inline-flex; align-items: center; gap: 8px; transition: all 0.2s; text-decoration: none; color: white;}
.btn-primary { background: linear-gradient(135deg, #c084fc, #8b5cf6); }
.btn-success { background: linear-gradient(135deg, #10b981, #059669); }
.btn-info { background: linear-gradient(135deg, #3b82f6, #2563eb); }
.btn-secondary { background: rgba(255, 255, 255, 0.1); border: 1px solid rgba(255, 255, 255, 0.2); }
.btn-danger { background: rgba(239, 68, 68, 0.2); color: #ef4444; border: 1px solid rgba(239, 68, 68, 0.3); padding: 6px 10px; }
.btn-link-action { background: rgba(59, 130, 246, 0.2); color: #3b82f6; border: 1px solid rgba(59, 130, 246, 0.3); padding: 6px 10px; border-radius: 8px; cursor: pointer;}
.btn-link-action:hover { background: rgba(59, 130, 246, 0.4); color: #fff;}
.btn-wpp-action { background: rgba(37, 211, 102, 0.2); color: #25D366; border: 1px solid rgba(37, 211, 102, 0.3); padding: 6px 10px; border-radius: 8px; cursor: pointer;}
.btn-wpp-action:hover { background: rgba(37, 211, 102, 0.4); color: #fff;}
.bulk-actions { display: none; background: rgba(192, 132, 252, 0.1); border: 1px solid rgba(192, 132, 252, 0.3); border-radius: 10px; padding: 15px 20px; margin-bottom: 20px; align-items: center; gap: 15px; flex-wrap: wrap; }
.bulk-actions.active { display: flex; }
.leads-card { background: rgba(30, 30, 30, 0.8); border: 1px solid rgba(255, 255, 255, 0.1); border-radius: 12px; overflow: hidden; }
.leads-card-header { padding: 20px; border-bottom: 1px solid rgba(255, 255, 255, 0.1); display: flex; justify-content: space-between; align-items: center; }
.leads-card-header h3 { color: #c084fc; margin: 0; }
.table-container { overflow-x: auto; }
.leads-table { width: 100%; border-collapse: collapse; }
.leads-table th, .leads-table td { padding: 15px; text-align: left; border-bottom: 1px solid rgba(255, 255, 255, 0.05); }
.leads-table th { background: rgba(0, 0, 0, 0.3); color: #c084fc; font-size: 0.85rem; text-transform: uppercase; }
.leads-table td { color: rgba(255, 255, 255, 0.9); font-size: 0.8rem; }
.lead-whatsapp { color: #25D366; display: flex; align-items: center; gap: 6px; }
.lead-whatsapp a { color: #25D366; text-decoration: none; }
.lead-email a { color: #ffffff; text-decoration: none; } /* CORREÇÃO APLICADA AQUI - FONTE BRANCA */
.lead-email a:hover { text-decoration: underline; }
.fonte-badge { display: inline-block; padding: 4px 10px; border-radius: 15px; font-size: 0.8rem; background: rgba(139, 92, 246, 0.2); color: #a78bfa; }
.indicacao-badge { display: inline-block; padding: 4px 10px; border-radius: 15px; font-size: 0.75rem; background: rgba(245, 158, 11, 0.2); color: #f59e0b; margin-top:4px;}
.toggle-switch { position: relative; width: 44px; height: 24px; display: inline-block;}
.toggle-switch input { opacity: 0; width: 0; height: 0; }
.toggle-slider { position: absolute; cursor: pointer; top: 0; left: 0; right: 0; bottom: 0; background-color: rgba(239, 68, 68, 0.3); transition: .3s; border-radius: 24px; }
.toggle-slider:before { position: absolute; content: ""; height: 18px; width: 18px; left: 3px; bottom: 3px; background-color: white; transition: .3s; border-radius: 50%; }
.toggle-switch input:checked + .toggle-slider { background-color: rgba(16, 185, 129, 0.5); }
.toggle-switch input:checked + .toggle-slider:before { transform: translateX(20px); }
.actions-cell { display: flex; gap: 8px; align-items: center; }
.alert { padding: 15px 20px; border-radius: 10px; margin-bottom: 20px; display: flex; align-items: center; gap: 10px; }
.alert-success { background: rgba(16, 185, 129, 0.15); border: 1px solid rgba(16, 185, 129, 0.3); color: #10b981; }
.alert-error { background: rgba(239, 68, 68, 0.15); border: 1px solid rgba(239, 68, 68, 0.3); color: #ef4444; }
.toast-msg { position: fixed; bottom: 20px; right: 20px; background: #10b981; color: white; padding: 15px 25px; border-radius: 8px; box-shadow: 0 5px 15px rgba(0,0,0,0.3); display: none; z-index: 9999; animation: slideIn 0.3s ease;}
@keyframes slideIn { from { transform: translateX(100%); } to { transform: translateX(0); } }
</style>

<div class="main-content">
    <div id="toast" class="toast-msg"><i class="fas fa-check"></i> Ação realizada com sucesso!</div>

    <div class="leads-container">
        <div class="page-header">
            <h1><i class="fas fa-users"></i> Gerenciar Leads</h1>
            <div class="header-actions">
                <form method="POST" style="display: inline;">
                    <input type="hidden" name="action" value="export_csv">
                    <button type="submit" class="btn btn-success" title="Exportará apenas os leads listados abaixo">
                        <i class="fas fa-file-csv"></i> Exportar CSV Filtrado
                    </button>
                </form>
                <a href="emails.php" class="btn btn-primary"><i class="fas fa-envelope"></i> Enviar E-mails</a>
            </div>
        </div>

        <?php if (!empty($success_message)): ?>
        <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($success_message); ?></div>
        <?php endif; ?>
        <?php if (!empty($error_message)): ?>
        <div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error_message); ?></div>
        <?php endif; ?>

        <div class="stats-grid">
            <div class="stat-card highlight">
                <div class="stat-number"><?php echo $stats['total']; ?></div>
                <div class="stat-label">Total de Leads</div>
            </div>
            <div class="stat-card stat-green">
                <div class="stat-number"><?php echo $stats['recebem_email']; ?></div>
                <div class="stat-label">Recebem E-mails</div>
            </div>
            <div class="stat-card">
                <div class="stat-number"><?php echo $stats['hoje']; ?></div>
                <div class="stat-label">Hoje</div>
            </div>
            <div class="stat-card">
                <div class="stat-number"><?php echo $stats['semana']; ?></div>
                <div class="stat-label">Esta Semana</div>
            </div>
            <div class="stat-card">
                <div class="stat-number"><?php echo $stats['mes']; ?></div>
                <div class="stat-label">Este Mês</div>
            </div>
        </div>

        <div class="filters-card">
            <h3><i class="fas fa-filter"></i> Filtros</h3>
            <form method="GET" class="filters-form">
                <div class="filter-group">
                    <label>Buscar</label>
                    <input type="text" name="search" placeholder="Nome, email ou Whats..." value="<?php echo htmlspecialchars($search); ?>">
                </div>
                <div class="filter-group">
                    <label>Fonte</label>
                    <select name="fonte">
                        <option value="">Todas</option>
                        <?php foreach ($stats['fontes'] as $fonte): ?>
                        <option value="<?php echo htmlspecialchars($fonte['fonte']); ?>" <?php echo $filter_fonte === $fonte['fonte'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($fonte['fonte']); ?> (<?php echo $fonte['total']; ?>)
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-group">
                    <label>Indicação/Palestrante</label>
                    <select name="indicacao">
                        <option value="">Todas</option>
                        <?php foreach ($stats['indicacoes'] as $ind): ?>
                        <option value="<?php echo htmlspecialchars($ind['indicacao']); ?>" <?php echo $filter_indicacao === $ind['indicacao'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($ind['indicacao']); ?> (<?php echo $ind['total']; ?>)
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-group">
                    <label>Status E-mail</label>
                    <select name="email_status">
                        <option value="">Todos</option>
                        <option value="enabled" <?php echo $filter_email_status === 'enabled' ? 'selected' : ''; ?>>Recebem</option>
                        <option value="disabled" <?php echo $filter_email_status === 'disabled' ? 'selected' : ''; ?>>Não recebem</option>
                    </select>
                </div>
                <div class="filter-group" style="min-width: 110px;">
                    <label>Data Início</label>
                    <input type="date" name="data_inicio" value="<?php echo htmlspecialchars($filter_data_inicio); ?>">
                </div>
                <div class="filter-group" style="min-width: 110px;">
                    <label>Data Fim</label>
                    <input type="date" name="data_fim" value="<?php echo htmlspecialchars($filter_data_fim); ?>">
                </div>
                <div class="filter-buttons">
                    <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i> Filtrar</button>
                    <a href="leads.php" class="btn btn-secondary"><i class="fas fa-times"></i> Limpar</a>
                </div>
            </form>
        </div>

        <div class="bulk-actions" id="bulkActions">
            <span><i class="fas fa-check-square"></i> <span id="selectedCount">0</span> selecionado(s)</span>
            <form method="POST" style="display: inline;" id="bulkForm">
                <input type="hidden" name="action" value="bulk_toggle_email">
                <input type="hidden" name="bulk_status" id="bulkStatus" value="">
                <div id="selectedLeadsContainer"></div>
                <button type="submit" class="btn btn-success" onclick="document.getElementById('bulkStatus').value='enable'"><i class="fas fa-envelope"></i> Add. à lista</button>
                <button type="submit" class="btn btn-warning" onclick="document.getElementById('bulkStatus').value='disable'"><i class="fas fa-envelope-slash"></i> Remov. da lista</button>
            </form>
            <button type="button" class="btn btn-secondary" onclick="deselectAll()"><i class="fas fa-times"></i> Cancelar</button>
        </div>

        <div class="leads-card">
            <div class="leads-card-header">
                <h3><i class="fas fa-list"></i> Lista de Leads</h3>
                <span class="leads-count"><?php echo count($leads); ?> registro(s) encontrados</span>
            </div>
            
            <?php if (empty($leads)): ?>
            <div class="empty-state">
                <i class="fas fa-inbox" style="font-size: 3rem; color:#555; margin-bottom:15px; display:block;"></i>
                <h3 style="color:#aaa;">Nenhum lead encontrado</h3>
            </div>
            <?php else: ?>
            <div class="table-container">
                <table class="leads-table">
                    <thead>
                        <tr>
                            <th><input type="checkbox" id="selectAll" onclick="toggleSelectAll()" style="accent-color:#c084fc;"></th>
                            <th>Lead</th>
                            <th>Contato</th>
                            <th>Origem</th>
                            <th>Envio</th>
                            <th>Data</th>
                            <th>Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($leads as $lead): ?>
                        <tr>
                            <td>
                                <input type="checkbox" class="lead-select" value="<?php echo htmlspecialchars($lead['id']); ?>" onchange="updateBulkActions()" style="accent-color:#c084fc;">
                            </td>
                            <td>
                                <div class="lead-name"><?php echo htmlspecialchars($lead['nome']); ?></div>
                                <div class="lead-email"><a href="mailto:<?php echo htmlspecialchars($lead['email']); ?>"><?php echo htmlspecialchars($lead['email']); ?></a></div>
                            </td>
                            <td>
                                <?php if(!empty($lead['whatsapp'])): 
                                    $whatsapp_number = preg_replace('/[^0-9]/', '', $lead['whatsapp']);
                                    if (strlen($whatsapp_number) === 11) $whatsapp_number = '55' . $whatsapp_number;
                                ?>
                                <div class="lead-whatsapp">
                                    <i class="fab fa-whatsapp"></i>
                                    <a href="https://wa.me/<?php echo $whatsapp_number; ?>" target="_blank"><?php echo htmlspecialchars($lead['whatsapp']); ?></a>
                                </div>
                                <?php else: ?>
                                <span style="color:#555; font-size:0.75rem;">Não informado</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div><span class="fonte-badge"><?php echo htmlspecialchars($lead['fonte']); ?></span></div>
                                <?php if(!empty($lead['indicacao'])): ?>
                                <div><span class="indicacao-badge"><i class="fas fa-user-tag"></i> <?php echo htmlspecialchars($lead['indicacao']); ?></span></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <form method="POST" style="display:flex; align-items:center; gap:8px; margin:0;">
                                    <input type="hidden" name="action" value="toggle_email">
                                    <input type="hidden" name="lead_id" value="<?php echo htmlspecialchars($lead['id']); ?>">
                                    <label class="toggle-switch">
                                        <input type="checkbox" name="pode_receber_email" <?php echo $lead['pode_receber_email'] ? 'checked' : ''; ?> onchange="this.form.submit()">
                                        <span class="toggle-slider"></span>
                                    </label>
                                </form>
                            </td>
                            <td>
                                <div style="color:white;"><?php echo date('d/m/Y', strtotime($lead['created_at'])); ?></div>
                                <div style="font-size:0.75rem; color:#aaa;"><?php echo date('H:i', strtotime($lead['created_at'])); ?></div>
                            </td>
                            <td class="actions-cell">
                                <?php if(!empty($lead['whatsapp'])): ?>
                                <button type="button" class="btn-wpp-action" title="Enviar Link no WhatsApp" onclick="sendMagicLinkWpp('<?php echo htmlspecialchars($lead['email']); ?>', '<?php echo $whatsapp_number; ?>')">
                                    <i class="fab fa-whatsapp"></i>
                                </button>
                                <?php endif; ?>
                                <button type="button" class="btn-link-action" title="Copiar Link da Live" onclick="copyMagicLink('<?php echo htmlspecialchars($lead['email']); ?>')">
                                    <i class="fas fa-link"></i>
                                </button>
                                <form method="POST" style="margin:0;" onsubmit="return confirm('Excluir este lead?');">
                                    <input type="hidden" name="action" value="delete_lead">
                                    <input type="hidden" name="lead_id" value="<?php echo htmlspecialchars($lead['id']); ?>">
                                    <button type="submit" class="btn-danger" title="Excluir" style="border-radius:8px; cursor:pointer;"><i class="fas fa-trash"></i></button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
function toggleSelectAll() {
    const selectAll = document.getElementById('selectAll');
    const checkboxes = document.querySelectorAll('.lead-select');
    checkboxes.forEach(cb => cb.checked = selectAll.checked);
    updateBulkActions();
}

function updateBulkActions() {
    const checkboxes = document.querySelectorAll('.lead-select:checked');
    const bulkActions = document.getElementById('bulkActions');
    document.getElementById('selectedCount').textContent = checkboxes.length;
    
    const container = document.getElementById('selectedLeadsContainer');
    container.innerHTML = '';
    
    if (checkboxes.length > 0) {
        bulkActions.classList.add('active');
        checkboxes.forEach(cb => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'lead_ids[]';
            input.value = cb.value;
            container.appendChild(input);
        });
    } else {
        bulkActions.classList.remove('active');
    }
}

function deselectAll() {
    document.querySelectorAll('.lead-select').forEach(cb => cb.checked = false);
    document.getElementById('selectAll').checked = false;
    updateBulkActions();
}

function copyMagicLink(email) {
    const formData = new FormData();
    formData.append('action', 'get_magic_link');
    formData.append('lead_email', email);

    fetch('leads.php', { method: 'POST', body: formData })
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                navigator.clipboard.writeText(data.link).then(() => {
                    const toast = document.getElementById('toast');
                    toast.innerHTML = '<i class="fas fa-check"></i> Link copiado para a área de transferência!';
                    toast.style.display = 'block';
                    setTimeout(() => { toast.style.display = 'none'; }, 3000);
                });
            } else {
                alert(data.message);
            }
        })
        .catch(err => {
            alert('Erro de conexão ao buscar o link.');
        });
}

function sendMagicLinkWpp(email, whatsapp) {
    const formData = new FormData();
    formData.append('action', 'get_magic_link');
    formData.append('lead_email', email);

    fetch('leads.php', { method: 'POST', body: formData })
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                const wppUrl = `https://wa.me/${whatsapp}?text=${encodeURIComponent(data.msg_wpp)}`;
                window.open(wppUrl, '_blank');
            } else {
                alert(data.message);
            }
        })
        .catch(err => {
            alert('Erro de conexão ao buscar a mensagem.');
        });
}

document.querySelectorAll('.alert').forEach(function(alert) {
    setTimeout(() => {
        alert.style.transition = 'opacity 0.5s';
        alert.style.opacity = '0';
        setTimeout(() => alert.remove(), 500);
    }, 5000);
});
</script>

<?php include __DIR__ . '/../vision/includes/footer.php'; ?>