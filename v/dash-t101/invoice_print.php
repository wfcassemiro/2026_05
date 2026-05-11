<?php
session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/dash_database.php';
require_once __DIR__ . '/../config/dash_functions.php';

// Função para buscar dados da fatura
if (!function_exists('fetchInvoiceData')) {
    function fetchInvoiceData($pdo, $invoice_id, $user_id) {
        $stmt = $pdo->prepare(
            "SELECT i.*, c.company AS client_name, c.address_line1, c.address_line2, c.address_line3, c.vat_number
             FROM dash_invoices i
             JOIN dash_clients c ON i.client_id = c.id
             WHERE i.id = ? AND i.user_id = ?"
        );
        $stmt->execute([$invoice_id, $user_id]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$invoice) { return false; }

        $stmt_items = $pdo->prepare("SELECT * FROM dash_invoice_items WHERE invoice_id = ?");
        $stmt_items->execute([$invoice_id]);
        $items = $stmt_items->fetchAll(PDO::FETCH_ASSOC);

        // Busca os Projetos Vinculados para extrair dados reais (unidades, markups, taxas)
        $stmt_proj = $pdo->prepare("
            SELECT p.* FROM dash_projects p
            JOIN dash_invoice_projects ip ON p.id = ip.project_id
            WHERE ip.invoice_id = ?
        ");
        $stmt_proj->execute([$invoice_id]);
        $projects = $stmt_proj->fetchAll(PDO::FETCH_ASSOC);

        // Busca dados da sua empresa (do arquivo config.php)
        $company_info = [
            'name' => 'Translators101', 
            'address' => 'Seu Endereço, 123',
            'city_state_zip' => 'Sua Cidade, SP, 13500-000',
            'phone' => '+55 (19) 99999-9999',
            'email' => 'financeiro@translators101.com'
        ];

        return [
            'invoice' => $invoice,
            'items' => $items,
            'projects' => $projects,
            'client' => $invoice,
            'company' => $company_info
        ];
    }
}

// Função Helper para moeda
if (!function_exists('localFormatCurrency')) {
    function localFormatCurrency($amount, $curr) {
        if (function_exists('formatCurrency')) return formatCurrency($amount, $curr);
        return $curr . ' ' . number_format($amount, 2, ',', '.');
    }
}

// Função para gerar o HTML da fatura
if (!function_exists('generateInvoiceHTML')) {
    function generateInvoiceHTML($data, $lang_code = 'pt') {
        if (!$data) {
            return "<p>Fatura não encontrada.</p>";
        }

        $invoice = $data['invoice'];
        $items = $data['items'];
        $projects = $data['projects'];
        $client = $data['client'];
        $company = $data['company'];
        $currency = $invoice['currency'] ?? 'R$';

        // Definições de idioma
        $t = [
            'pt' => [
                'invoice_title' => 'FATURA', 'invoice_num' => 'Fatura #', 'issue_date' => 'Emissão', 'due_date' => 'Vencimento',
                'from' => 'De:', 'to' => 'Para:', 'service' => 'Descrição do Serviço', 'unit' => 'Unidade', 'qty' => 'Qtd',
                'value' => 'Valor Total', 'subtotal' => 'Subtotal', 'markup' => 'Markup', 'management' => 'Taxa de Gerenciamento',
                'tax' => 'Imposto', 'discount' => 'Desconto', 'total' => 'Total Geral', 'notes' => 'Observações'
            ],
            'en' => [
                'invoice_title' => 'INVOICE', 'invoice_num' => 'Invoice #', 'issue_date' => 'Issue Date', 'due_date' => 'Due Date',
                'from' => 'From:', 'to' => 'To:', 'service' => 'Description', 'unit' => 'Unit', 'qty' => 'Qty',
                'value' => 'Total Value', 'subtotal' => 'Subtotal', 'markup' => 'Markup', 'management' => 'Management Fee',
                'tax' => 'Tax', 'discount' => 'Discount', 'total' => 'Grand Total', 'notes' => 'Notes'
            ],
            'es' => [
                'invoice_title' => 'FACTURA', 'invoice_num' => 'Factura #', 'issue_date' => 'Fecha de Emisión', 'due_date' => 'Fecha de Vencimiento',
                'from' => 'De:', 'to' => 'Para:', 'service' => 'Descripción', 'unit' => 'Unidad', 'qty' => 'Cant.',
                'value' => 'Valor Total', 'subtotal' => 'Subtotal', 'markup' => 'Markup', 'management' => 'Tarifa de Gestión',
                'tax' => 'Impuesto', 'discount' => 'Descuento', 'total' => 'Total General', 'notes' => 'Notas'
            ]
        ];

        $lang = $t[$lang_code] ?? $t['pt'];

        // Lógica de Totais Espelhada do Banco de Dados
        $subtotal = 0;
        $total_tax = 0;
        $total_markup = 0;
        $total_management = 0;
        $grand_total = 0;

        $processed_items = [];

        foreach ($items as $item) {
            $qty = floatval($item['quantity']);
            $price = floatval($item['unit_price']);
            
            // Fallback: tenta buscar a unidade e os valores diretamente do item da fatura primeiro
            $unit = $item['unit'] ?? $item['unit_type'] ?? '-';
            
            $item_subtotal = $qty * $price;
            $item_tax = floatval($item['tax_amount'] ?? 0);
            $item_markup = floatval($item['markup_amount'] ?? 0);
            $item_management = floatval($item['management_amount'] ?? 0);
            $item_total = $item_subtotal + $item_tax + $item_markup + $item_management;
            
            // Se houver um projeto vinculado, a lógica original do projeto substitui o fallback
            foreach ($projects as $proj) {
                $projTitle = trim($proj['title'] ?? $proj['name'] ?? '');
                if ($projTitle !== '' && $projTitle === trim($item['description'])) {
                    
                    $qty = floatval($proj['quantity'] ?? $proj['qty'] ?? $proj['word_count'] ?? $qty);
                    $unit = $proj['unit'] ?? $proj['unit_type'] ?? $proj['billing_unit'] ?? $unit;
                    
                    // Faturamento Bruto
                    $proj_subtotal = floatval($proj['original_revenue'] ?? $proj['original_amount'] ?? ($qty * floatval($proj['rate'] ?? $price)));
                    $item_subtotal = $proj_subtotal;
                    
                    // Porcentagens
                    $tax_perc = floatval($proj['tax_percentage'] ?? $proj['tax_percent'] ?? 0);
                    $markup_perc = floatval($proj['markup_percentage'] ?? $proj['markup_percent'] ?? 0);
                    $mgmt_perc = floatval($proj['management_fee_percentage'] ?? $proj['management_percent'] ?? 0);
                    
                    // Valores baseados no Faturamento Bruto
                    $item_tax = $proj_subtotal * ($tax_perc / 100);
                    $item_markup = $proj_subtotal * ($markup_perc / 100);
                    $item_management = $proj_subtotal * ($mgmt_perc / 100);
                    
                    // Total do Item
                    $item_total = floatval($proj['total_amount'] ?? ($proj_subtotal + $item_tax + $item_markup + $item_management));
                    break;
                }
            }
            
            $subtotal += $item_subtotal;
            $total_tax += $item_tax;
            $total_markup += $item_markup;
            $total_management += $item_management;
            $grand_total += $item_total;
            
            $processed_items[] = [
                'desc' => $item['description'],
                'qty' => $qty,
                'unit' => $unit,
                'subtotal' => $item_subtotal
            ];
        }

        // Aplica desconto genérico da fatura
        $discount = floatval($invoice['discount_amount'] ?? $invoice['discount'] ?? 0);
        if ($discount > 0) {
            $grand_total -= $discount;
        }
        
        // Se a própria fatura tiver totais definidos, podemos garantir a precedência (opcional, mas seguro)
        if (isset($invoice['total_tax_amount']) && $invoice['total_tax_amount'] > 0) $total_tax = $invoice['total_tax_amount'];
        if (isset($invoice['total_markup_amount']) && $invoice['total_markup_amount'] > 0) $total_markup = $invoice['total_markup_amount'];
        if (isset($invoice['total_amount']) && $invoice['total_amount'] > 0) $grand_total = $invoice['total_amount'];

        $html = '<div class="invoice-box">';
        
        // Cabeçalho
        $html .= '<table cellpadding="0" cellspacing="0" class="invoice-header">
                    <tr class="top">
                        <td colspan="2">
                            <table>
                                <tr>
                                    <td class="title">' . $lang['invoice_title'] . '</td>
                                    <td class="header-right">
                                        ' . $lang['invoice_num'] . ': <strong>' . htmlspecialchars($invoice['invoice_number'] ?? $invoice['id']) . '</strong><br>
                                        ' . $lang['issue_date'] . ': ' . date('d/m/Y', strtotime($invoice['issue_date'] ?? $invoice['date'] ?? date('Y-m-d'))) . '<br>
                                        ' . $lang['due_date'] . ': ' . (!empty($invoice['due_date']) ? date('d/m/Y', strtotime($invoice['due_date'])) : '-') . '
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>';
        
        // Informações da Empresa e Cliente
        $html .= '<tr class="information">
                    <td colspan="2">
                        <table>
                            <tr>
                                <td>
                                    <strong>' . $lang['from'] . '</strong><br>
                                    ' . htmlspecialchars($company['name']) . '<br>
                                    ' . htmlspecialchars($company['address']) . '<br>
                                    ' . htmlspecialchars($company['city_state_zip']) . '<br>
                                    ' . htmlspecialchars($company['email']) . '
                                </td>
                                <td class="client-info">
                                    <strong>' . $lang['to'] . '</strong><br>
                                    ' . htmlspecialchars($client['client_name']) . '<br>
                                    ' . htmlspecialchars($client['address_line1'] ?? '') . '<br>
                                    ' . (!empty($client['address_line2']) ? htmlspecialchars($client['address_line2']) . '<br>' : '') . '
                                    ' . (!empty($client['vat_number']) ? 'VAT/CNPJ: ' . htmlspecialchars($client['vat_number']) : '') . '
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>';

        // Tabela de Itens (Agora com Unidade e Qtd formatadas)
        $html .= '<tr class="heading">
                    <td>' . $lang['service'] . '</td>
                    <td class="text-right">' . $lang['value'] . '</td>
                </tr>';
        
        foreach ($processed_items as $item) {
            $qty_display = number_format($item['qty'], 0, '', '');
            $unit_display = ucfirst($item['unit']);
            
            $html .= '<tr class="item">
                        <td>' . htmlspecialchars($item['desc']) . ' <br><small style="color:#777;">(' . $lang['qty'] . ': ' . $qty_display . ' ' . $unit_display . ')</small></td>
                        <td class="text-right">' . localFormatCurrency($item['subtotal'], $currency) . '</td>
                      </tr>';
        }

        // Bloco de Totais
        $html .= '<tr class="total">
                    <td class="text-right">' . $lang['subtotal'] . ':</td>
                    <td class="text-right">' . localFormatCurrency($subtotal, $currency) . '</td>
                </tr>';
                
        if ($total_markup > 0) {
            $html .= '<tr class="total">
                        <td class="text-right">' . $lang['markup'] . ':</td>
                        <td class="text-right">' . localFormatCurrency($total_markup, $currency) . '</td>
                    </tr>';
        }
        
        if ($total_management > 0) {
            $html .= '<tr class="total">
                        <td class="text-right">' . $lang['management'] . ':</td>
                        <td class="text-right">' . localFormatCurrency($total_management, $currency) . '</td>
                    </tr>';
        }

        if ($total_tax > 0) {
             $html .= '<tr class="total">
                        <td class="text-right">' . $lang['tax'] . ':</td>
                        <td class="text-right">' . localFormatCurrency($total_tax, $currency) . '</td>
                    </tr>';
        }
        
        if ($discount > 0) {
             $html .= '<tr class="total">
                        <td class="text-right">' . $lang['discount'] . ':</td>
                        <td class="text-right">- ' . localFormatCurrency($discount, $currency) . '</td>
                    </tr>';
        }
        
        $html .= '<tr class="total grand-total">
                    <td class="text-right"><strong>' . $lang['total'] . ':</strong></td>
                    <td class="text-right"><strong>' . localFormatCurrency($grand_total, $currency) . '</strong></td>
                </tr>';

        // Notas
        if (!empty($invoice['notes'])) {
            $html .= '<tr class="heading"><td colspan="2" style="margin-top: 30px;">' . $lang['notes'] . '</td></tr>
                      <tr class="item"><td colspan="2" class="notes">' . nl2br(htmlspecialchars($invoice['notes'])) . '</td></tr>';
        }
        
        $html .= '</table></div>';
        return $html;
    }
}

// =========================================================================
// || LÓGICA DESTA PÁGINA (IMPRESSÃO)                                     ||
// =========================================================================

if (!defined('VIEW_INVOICE_PAGE')) {
    
    $user_id_print = $_SESSION['user_id'] ?? null;
    $invoice_id_print = $_GET['id'] ?? null;
    $lang_code_print = $_GET['lang'] ?? 'pt';

    if (!$user_id_print || !$invoice_id_print) {
        die("Acesso negado.");
    }

    $invoice_data = fetchInvoiceData($pdo, $invoice_id_print, $user_id_print);
    $invoice_html = generateInvoiceHTML($invoice_data, $lang_code_print);

?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars($lang_code_print); ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Imprimir Fatura <?php echo htmlspecialchars($invoice_data['invoice']['invoice_number'] ?? $invoice_id_print); ?></title>
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
            margin: 0;
            padding: 0;
            background-color: #f9f9f9;
            color: #333;
        }
        .invoice-box {
            max-width: 800px;
            margin: 20px auto;
            padding: 30px;
            border: 1px solid #eee;
            background: #fff;
            box-shadow: 0 0 10px rgba(0, 0, 0, 0.15);
            font-size: 16px;
            line-height: 24px;
        }
        .invoice-box table { width: 100%; line-height: inherit; text-align: left; border-collapse: collapse; }
        .invoice-box table td { padding: 8px; vertical-align: top; }
        .invoice-header table td { padding: 0 8px; }
        .invoice-box .top table td { padding-bottom: 20px; }
        .invoice-box .title { font-size: 35px; line-height: 45px; color: #333; font-weight: bold; letter-spacing: 1px;}
        .invoice-box .header-right { text-align: right; }
        .invoice-box .information table td { padding-bottom: 30px; }
        .invoice-box .client-info { text-align: right; }
        .invoice-box .heading td {
            background: #eee;
            border-bottom: 1px solid #ddd;
            font-weight: bold;
            padding: 10px 8px;
        }
        .invoice-box .item td { border-bottom: 1px solid #eee; }
        .invoice-box .item.last td { border-bottom: none; }
        .invoice-box .total td { border-top: 1px solid #ddd; font-weight: 500; }
        .invoice-box .grand-total td { border-top: 2px solid #555; font-weight: bold; font-size: 1.1em; color: #111; }
        .invoice-box .notes { font-size: 0.9em; color: #555; background: #fdfdfd; padding: 15px; border-left: 3px solid #ddd; }
        .invoice-box .text-right { text-align: right; }
        
        @media print {
            body {
                background-color: #fff;
                margin: 0;
            }
            .invoice-box {
                max-width: 100%;
                margin: 0;
                padding: 10px;
                border: none;
                box-shadow: none;
            }
        }
    </style>
</head>
<body onload="window.print()">
    <?php echo $invoice_html; ?>
</body>
</html>
<?php
    exit;
}
?>