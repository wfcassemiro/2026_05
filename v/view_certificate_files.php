<?php
session_start();
require_once 'config/database.php';

$certificate_id = $_GET['id'] ?? '';

if (empty($certificate_id)) {
    header('Location: /videoteca.php');
    exit;
}

// 1. Tenta buscar no banco, mas não trava se não achar
try {
    $stmt = $pdo->prepare("SELECT * FROM certificates WHERE id = ? LIMIT 1");
    $stmt->execute([$certificate_id]);
    $certificate = $stmt->fetch();
} catch (PDOException $e) {
    $certificate = null;
}

// 2. Define os padrões de nomes possíveis (com e sem o prefixo que você descobriu)
$possible_names = [
    "certificate_{$certificate_id}.png",
    "{$certificate_id}.png"
];

// 3. Define as pastas possíveis
$possible_folders = [
    __DIR__ . "/v/certificates/",
    __DIR__ . "/certificates/"
];

$final_url = "";

foreach ($possible_folders as $folder) {
    foreach ($possible_names as $name) {
        if (file_exists($folder . $name)) {
            // Converte o caminho do servidor para uma URL relativa
            $relative_path = str_replace(__DIR__ . '/', '', $folder . $name);
            $final_url = $relative_path;
            break 2; // Sai dos dois loops se achar
        }
    }
}

if (empty($final_url)) {
    die("Erro: O arquivo físico não foi encontrado em /v/certificates/ como '{$certificate_id}.png' nem como 'certificate_{$certificate_id}.png'. Verifique o nome exato na pasta.");
}

include __DIR__ . '/vision/includes/head.php';
?>

<main class="main-content" style="text-align: center; padding: 50px 20px;">
    <h2 style="color: #c084fc; margin-bottom: 30px;">Visualização do Certificado</h2>
    
    <div class="cert-image-preview">
        <img src="<?php echo $final_url; ?>?v=<?php echo time(); ?>" alt="Certificado" style="max-width: 100%; height: auto; border: 1px solid #ddd; box-shadow: 0 4px 15px rgba(0,0,0,0.1);">
    </div>

    <div class="cert-actions" style="margin-top: 30px; display: flex; justify-content: center; gap: 15px;">
        <a href="download_certificate_files.php?id=<?php echo $certificate_id; ?>&format=png" class="cta-btn" style="background: #27ae60; color: #fff; padding: 10px 20px; text-decoration: none; border-radius: 5px;">Baixar PNG</a>
        <a href="download_certificate_files.php?id=<?php echo $certificate_id; ?>&format=pdf" class="cta-btn" style="background: #27ae60; color: #fff; padding: 10px 20px; text-decoration: none; border-radius: 5px;">Baixar PDF</a>
    </div>
</main>