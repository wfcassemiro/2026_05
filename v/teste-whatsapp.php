<?php
// teste-whatsapp.php
ini_set('display_errors', 1);
error_reporting(E_ALL);

// === CONFIGURAÇÕES ===
$evo_url = "https://ia-evolution-api.448usc.easypanel.host/message/sendText/wpp-t101";
$evo_api_key = "943EB2338298-4479-9812-53DB0812CBE0"; 

// COLOQUE AQUI O SEU NÚMERO DE TELEMÓVEL COM DDI (ex: 5511999999999)
$phone = "5519982600771"; 
// =====================

echo "<h2>A testar a Evolution API...</h2>";

if ($phone === "5511971200107") {
    die("<b style='color:red;'>ERRO: Tem de colocar o seu número de telemóvel no ficheiro PHP antes de testar.</b>");
}

$payload = json_encode([
    "number" => $phone,
    "options" => [
        "delay" => 0,
        "presence" => "composing"
    ],
    "textMessage" => [
        "text" => "🚀 *Teste do sistema Translators101*\nSe recebeu esta mensagem, a integração está a funcionar!"
    ]
]);

$ch = curl_init($evo_url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Content-Type: application/json',
    'apikey: ' . $evo_api_key
]);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
curl_setopt($ch, CURLOPT_TIMEOUT, 10); // 10 segundos para dar tempo à API de responder

$response = curl_exec($ch);
$httpcode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err = curl_error($ch);
curl_close($ch);

echo "<h3>Resultado:</h3>";
echo "<b>Código HTTP:</b> " . $httpcode . " <i>(Desejado: 200 ou 201)</i><br>";

if ($err) {
    echo "<b>Erro Interno (cURL):</b> " . $err . "<br>";
}

echo "<b>Resposta da Evolution API:</b><br>";
echo "<pre style='background:#222; color:#0f0; padding:15px; border-radius:5px;'>";
if ($response) {
    // Tenta formatar o JSON para facilitar a leitura
    $json = json_decode($response);
    echo $json ? json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) : htmlspecialchars($response);
} else {
    echo "Nenhuma resposta recebida do servidor.";
}
echo "</pre>";
?>