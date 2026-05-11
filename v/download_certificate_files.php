<?php
session_start();
require_once 'config/database.php';

$certificate_id = $_GET['id'] ?? '';
$format = $_GET['format'] ?? 'pdf';

if (empty($certificate_id)) die("ID inválido.");

// Padrões de nomes e pastas
$possible_names = ["certificate_{$certificate_id}.png", "{$certificate_id}.png"];
$possible_folders = [__DIR__ . "/v/certificates/", __DIR__ . "/certificates/"];

$full_png_path = "";
foreach ($possible_folders as $folder) {
    foreach ($possible_names as $name) {
        if (file_exists($folder . $name)) {
            $full_png_path = $folder . $name;
            break 2;
        }
    }
}

if (!$full_png_path) {
    die("Erro: Arquivo original não encontrado no servidor.");
}

$filename = "Certificado_Translators101_" . $certificate_id;

if ($format === 'png') {
    header('Content-Type: image/png');
    header('Content-Disposition: attachment; filename="' . $filename . '.png"');
    readfile($full_png_path);
    exit;
} else {
    require_once __DIR__ . '/fpdf/fpdf.php'; 
    $pdf = new FPDF('L', 'mm', 'A4');
    $pdf->AddPage();
    $pdf->SetMargins(0, 0, 0);
    $pdf->SetAutoPageBreak(false);
    $pdf->Image($full_png_path, 0, 0, 297, 210, 'PNG');
    
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '.pdf"');
    $pdf->Output('D', $filename . '.pdf');
    exit;
}