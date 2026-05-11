<?php
/**
 * invoices_list.php - Versão Corrigida
 */
session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/dash_database.php';
require_once __DIR__ . '/../config/dash_functions.php';

if (!isLoggedIn()) { header('Location: /login.php'); exit; }

$user_id = $_SESSION['user_id'];
$message = '';
$error = '';

// --- AÇÕES POST ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'delete_invoice') {
        $inv_id = $_POST['invoice_id'] ?? 0;
        try {
            $pdo->prepare("DELETE FROM dash_invoice_items WHERE invoice_id = ?")->execute([$inv_id]);
            $pdo->prepare("DELETE FROM dash_invoice_projects WHERE invoice_id = ?")->execute([$inv_id]);
            $pdo->prepare("DELETE FROM dash_invoices WHERE id = ? AND user_id = ?")->execute([$inv_id, $user_id]);
            $_SESSION['temp_message'] = "Fatura excluída com sucesso!";
            header("Location: invoices_list.php"); exit;
        } catch (Exception $e) { $error = "Erro ao excluir: " . $e->getMessage(); }
    }
}

// --- CARREGAR FATURAS ---
$stmt = $pdo->prepare("
    SELECT i.*, c.company, 
    (SELECT project_id FROM dash_invoice_projects WHERE invoice_id = i.id LIMIT 1) as original_project_id
    FROM dash_invoices i
    JOIN dash_clients c ON i.client_id = c.id
    WHERE i.user_id = ?
    ORDER BY i.created_at DESC
");
$stmt->execute([$user_id]);
$invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);

include __DIR__ . '/../vision/includes/head.php';
include __DIR__ . '/../vision/includes/header.php';
include __DIR__ . '/../vision/includes/sidebar.php';
?>

<div class="main-content">
    <div class="video-card profile-header-card" style="background: linear-gradient(135deg, #1e3a8a, #3b82f6); padding: 20px; color: #fff; border-radius: 15px; margin-bottom: 20px;">
        <h2>Minhas Faturas</h2>
        <p>Gerencie as faturas enviadas aos seus clientes.</p>
    </div>

    <?php if (isset($_SESSION['temp_message'])): ?>
        <div class="alert-success" style="background:#10b981; color:#fff; padding:15px; border-radius:10px; margin-bottom:20px;">
            <?php echo $_SESSION['temp_message']; unset($_SESSION['temp_message']); ?>
        </div>
    <?php endif; ?>

    <div class="video-card" style="padding: 20px;">
        <table class="items-table" style="width: 100%; border-collapse: collapse;">
            <thead>
                <tr style="text-align: left; border-bottom: 2px solid #eee;">
                    <th style="padding: 10px;">Nº Fatura</th>
                    <th>Cliente</th>
                    <th>Data</th>
                    <th>Valor</th>
                    <th>Status</th>
                    <th style="text-align: right;">Ações</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($invoices as $inv): 
                    // Ajuste solicitado: Forçar o tipo 'invoice' e usar o ID da fatura
                    $target_id = $inv['id']; // ID da fatura na dash_invoices
                    $type = 'invoice';       // O tipo para faturas salvas deve ser 'invoice'
                ?>
                <tr style="border-bottom: 1px solid #eee;">
                    <td style="padding: 10px;"><?php echo htmlspecialchars($inv['invoice_number']); ?></td>
                    <td><?php echo htmlspecialchars($inv['company']); ?></td>
                    <td><?php echo date('d/m/Y', strtotime($inv['created_at'])); ?></td>
                    <td><?php echo $inv['currency'] . ' ' . number_format($inv['total_amount'], 2, ',', '.'); ?></td>
                    <td><span class="badge"><?php echo $inv['status']; ?></span></td>
                    <td style="text-align: right;">
                        <a href="view_invoice.php?id=<?php echo $target_id; ?>&type=<?php echo $type; ?>" class="btn-action" style="color: #3b82f6; margin-right: 10px;" title="Visualizar">
                            <i class="fas fa-eye"></i>
                        </a>
                        <form method="POST" style="display:inline;" onsubmit="return confirm('Excluir esta fatura?');">
                            <input type="hidden" name="action" value="delete_invoice">
                            <input type="hidden" name="invoice_id" value="<?php echo $inv['id']; ?>">
                            <button type="submit" style="background:none; border:none; color:#ef4444; cursor:pointer;">
                                <i class="fas fa-trash"></i>
                            </button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include __DIR__ . '/../vision/includes/footer.php'; ?>