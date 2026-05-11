<?php
session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/certificate_generator_helper.php';

header('Content-Type: application/json');
$input = json_decode(file_get_contents('php://input'), true);
$lecture_id = $input['lecture_id'] ?? null;
$user_id = $_SESSION['user_id'] ?? null;

if (!$lecture_id || !$user_id) {
    echo json_encode(['success' => false, 'error' => 'Sessão expirada. Faça login novamente.']);
    exit;
}

try {
    $stmt = $pdo->prepare("SELECT * FROM lectures WHERE id = ?");
    $stmt->execute([$lecture_id]);
    $lecture = $stmt->fetch();

    if (!$lecture) {
        echo json_encode(['success' => false, 'error' => 'Palestra não encontrada.']);
        exit;
    }

    // Busca progresso unificado
    $stmt = $pdo->prepare("SELECT last_watched_seconds FROM access_logs WHERE user_id = ? AND (lecture_id = ? OR resource = ?) ORDER BY last_watched_seconds DESC LIMIT 1");
    $stmt->execute([$user_id, $lecture_id, $lecture['title']]);
    $progress = $stmt->fetch();

    $watched = (float)($progress['last_watched_seconds'] ?? 0);
    $required = ($lecture['duration_minutes'] * 60) * 0.85;

    if ($watched < $required) {
        echo json_encode([
            'success' => false, 
            'error' => "Sistema registrou apenas " . floor($watched/60) . " min. Continue assistindo até atingir " . ceil($required/60) . " min."
        ]);
        exit;
    }

    // Gerar UUID e Inserir
    $cert_uuid = bin2hex(random_bytes(16));
    $user_name = $_SESSION['user_name'] ?? 'Participante';
    $issued_at = date('Y-m-d H:i:s');
    
    // Cálculo de horas (arredondamento para 0.5h)
    $duration_minutes = $lecture['duration_minutes'];
    if ($duration_minutes <= 30) {
        $hours = 0.5;
    } elseif ($duration_minutes <= 60) {
        $hours = 1.0;
    } else {
        $hours = ceil(($duration_minutes / 60) * 2) / 2;
    }

    // 1. Inserir no Banco de Dados
    $stmt = $pdo->prepare("INSERT INTO certificates (id, user_id, lecture_id, user_name, lecture_title, speaker_name, duration_hours, created_at, issued_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?)");
    $stmt->execute([
        $cert_uuid, 
        $user_id, 
        $lecture_id, 
        $user_name, 
        $lecture['title'],
        $lecture['speaker'] ?? '',
        $hours,
        $issued_at
    ]);

    // 2. Gerar o Arquivo Físico PNG imediatamente
    $certificate_data = [
        'user_name' => $user_name,
        'lecture_title' => $lecture['title'],
        'speaker_name' => $lecture['speaker'] ?? '',
        'duration_minutes' => $duration_minutes
    ];

    // Função de log anônima para o helper
    $logger = function($msg) { error_log($msg); };

    $png_path = generateAndSaveCertificatePng($cert_uuid, $certificate_data, 'AUTO_GEN', $logger);

    if ($png_path) {
        echo json_encode(['success' => true, 'certificate_id' => $cert_uuid]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Certificado registrado, mas houve um erro ao gerar o arquivo de imagem.']);
    }

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => "Erro interno: " . $e->getMessage()]);
}