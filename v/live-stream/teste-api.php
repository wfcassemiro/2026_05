<?php
// teste-api.php
ini_set('display_errors', 1);
error_reporting(E_ALL);

echo "<h2>A testar a arquitetura da API...</h2>";

// 1. Testa os caminhos da Base de Dados
$paths = [
    __DIR__ . '/../config/database.php',
    __DIR__ . '/../../config/database.php',
    $_SERVER['DOCUMENT_ROOT'] . '/config/database.php'
];

$found = false;
echo "<h3>1. A procurar o ficheiro database.php:</h3><ul>";

foreach ($paths as $path) {
    echo "<li>A tentar: <code>$path</code> ... ";
    if (file_exists($path)) {
        echo "<b style='color:green;'>ENCONTRADO!</b></li>";
        require_once $path;
        $found = true;
        break;
    } else {
        echo "<i style='color:#888;'>Não existe.</i></li>";
    }
}
echo "</ul>";

if (!$found) {
    die("<div style='padding:15px; background:#ffcccc; color:#cc0000; border:1px solid #cc0000;'><b>ERRO CRÍTICO:</b> O ficheiro de configuração da base de dados não foi encontrado em nenhum destes caminhos. O chat não vai funcionar até corrigirmos isto.</div>");
}

// 2. Testa a variável $pdo
echo "<h3>2. A testar a ligação PDO:</h3>";
if (isset($pdo)) {
    echo "<b style='color:green;'>Sucesso!</b> A variável \$pdo está ativa.<br>";
} else {
    echo "<b style='color:red;'>ERRO:</b> O ficheiro database.php foi encontrado, mas a variável \$pdo não existe lá dentro.<br>";
}

// 3. Testa as tabelas das Enquetes
echo "<h3>3. A verificar as tabelas na Base de Dados:</h3><ul>";
try {
    $pdo->query("SELECT 1 FROM live_polls LIMIT 1");
    echo "<li>Tabela <code>live_polls</code>: <b style='color:green;'>OK</b></li>";
    
    $pdo->query("SELECT 1 FROM live_poll_votes LIMIT 1");
    echo "<li>Tabela <code>live_poll_votes</code>: <b style='color:green;'>OK</b></li>";
    
    $pdo->query("SELECT is_question FROM chat_messages LIMIT 1");
    echo "<li>Coluna <code>is_question</code> no chat: <b style='color:green;'>OK</b></li>";
    
} catch (Exception $e) {
    echo "<li style='color:red;'><b>Erro na Base de Dados:</b> " . $e->getMessage() . "</li>";
}
echo "</ul>";

echo "<h2>Diagnóstico Concluído.</h2>";
?>