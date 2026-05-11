<?php
/**
 * recalcular_orcamentos.php - Abril 2026
 * Script para atualizar total_amount, base_amount, markup e tax em orçamentos antigos.
 */
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/dash_database.php';
require_once __DIR__ . '/config/dash_functions.php';

// Função auxiliar idêntica à do seu sistema
function ceilTo2($val) { return ceil($val * 100) / 100; }

$stmt = $pdo->query("SELECT id, items_data, language_pairs, service_details, providers_data FROM dash_quotations");
$quotations = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo "Iniciando atualização de " . count($quotations) . " orçamentos...<br>";

foreach ($quotations as $q) {
    $items = json_decode($q['items_data'], true) ?: [];
    $params = json_decode($q['service_details'], true) ?: [];
    $clientData = json_decode($q['language_pairs'], true) ?: [];

    $isRevisao = (mb_stripos($clientData['service'] ?? '', 'revis', 0, 'UTF-8') !== false);
    $isInterpretacao = (mb_stripos($clientData['service'] ?? '', 'interpret', 0, 'UTF-8') !== false);
    $skipWeights = $params['skip_weights'] ?? false;

    // Nota: Como não temos as 'analyses' de sessões passadas, o script assume skipWeights 
    // ou cálculo direto para itens legados.
    $ws = 0; $tw = 0;
    foreach ($items as $c) {
        if (isset($c['total_palavras'])) {
            $tw += (float)$c['total_palavras'];
            $ws += (float)$c['total_palavras'];
        }
    }

    $costTotal = 0;
    foreach ($items as $c) {
        $u = (float)($c['unit_cost'] ?? 0);
        if ($isRevisao || $isInterpretacao) {
            $qtd = (float)($c['quantidade'] ?? 1);
            $costTotal += $u * $qtd;
        } else {
            // Lógica simplificada para itens antigos sem weighted count dinâmico
            $qtd = (float)($c['total_palavras'] ?? 1);
            $costTotal += $u * $qtd;
        }
    }
    $costTotal = ceilTo2($costTotal);

    // PM (gerenciamento)
    $pmVal = 0;
    if (!empty($params['use_pm'])) {
        $pmType = $params['pm_type'] ?? 'percentual';
        $pmValue = (float)($params['pm_value'] ?? 0);
        $pmVal = ($pmType === 'percentual') ? $costTotal * ($pmValue / 100) : $pmValue;
    }
    $costTotalWithPm = $costTotal + $pmVal;

    // Markup e Impostos
    $mk = !empty($params['use_markup']) ? (float)($params['markup_pct'] ?? 0) : 0;
    $tx = !empty($params['use_tax']) ? (float)($params['tax_pct'] ?? 0) : 0;
    $sub = ceilTo2($costTotalWithPm * (1 + $mk/100));
    $final = ceilTo2($sub * (1 + $tx/100));

    // Atualização no Banco de Dados
    $update = $pdo->prepare("
        UPDATE dash_quotations 
        SET total_amount = ?, base_amount = ?, markup_percentage = ?, tax_percentage = ? 
        WHERE id = ?
    ");
    $update->execute([$final, $costTotal, $mk, $tx, $q['id']]);
    
    echo "ID #{$q['id']} atualizado: Total R$ " . number_format($final, 2, ',', '.') . "<br>";
}

echo "Finalizado!";
?>