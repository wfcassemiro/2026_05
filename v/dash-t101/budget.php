<?php
// budget.php - Versão com suporte a Revisão, Interpretação e múltiplas unidades
header('Content-Type: text/html; charset=UTF-8');
mb_internal_encoding('UTF-8');
mb_http_output('UTF-8');

// Configuração de Fuso Horário
date_default_timezone_set('America/Sao_Paulo');

session_start();

// Carregamento de dependências
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/dash_database.php';
require_once __DIR__ . '/../config/dash_functions.php';

// Verifica Login
if (!isset($_SESSION['user_id']) && function_exists('isLoggedIn') && !isLoggedIn()) {
    header('Location: /login.php');
    exit;
}
$currentUserId = $_SESSION['user_id'];

// Listas Padrão (Baseadas no freelancers.php)
$default_services = ['Tradução', 'Revisão', 'Interpretação', 'Localização', 'Transcrição', 'Legendagem', 'MTPE', 'DTP'];
$default_languages = ['Português', 'Inglês', 'Espanhol', 'Francês', 'Alemão', 'Italiano', 'Chinês', 'Japonês'];
$default_units = ['Palavra', 'Hora', 'Diária', 'Minuto', 'Lauda', 'Projeto', 'Página'];
$default_currencies = ['BRL', 'USD', 'EUR', 'GBP'];

// Processamento de requisição AJAX para novo fornecedor via Modal
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action']) && $_POST['ajax_action'] === 'add_freelancer') {
    header('Content-Type: application/json');
    try {
        global $pdo;
        
        // 1. Insere o fornecedor na tabela principal
        $stmt = $pdo->prepare("INSERT INTO dash_freelancers (user_id, name) VALUES (?, ?)");
        $stmt->execute([$currentUserId, $_POST['name']]);
        $freelancerId = $pdo->lastInsertId();
        
        // 2. Insere os detalhes do serviço na tabela de taxas com os nomes de coluna corretos
        $stmtRate = $pdo->prepare("
            INSERT INTO dash_freelancer_rates (user_id, freelancer_id, service, lang_from, lang_to, unit, rate, currency) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmtRate->execute([
            $currentUserId,
            $freelancerId,
            $_POST['service'],
            $_POST['source_lang'],
            $_POST['target_lang'],
            $_POST['unit'],
            $_POST['rate'],
            $_POST['currency']
        ]);
        
        // Retornamos os dados estruturados para alimentar o JSON providers_data no frontend
        echo json_encode([
            'success' => true, 
            'id' => $freelancerId,
            'provider' => [
                'name' => $_POST['name'],
                'tarefa' => $_POST['service'],
                'valor_unitario' => $_POST['rate']
            ]
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit; // Encerra a execução pois é uma requisição AJAX
}

// ==================== INICIALIZAÇÃO E CONSULTAS BD ====================

$customServices = [];
$currentUserName = '';
$projectsList = [];
try {
    global $pdo;
    
    // Criar tabela de orçamentos se não existir
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `dash_quotations` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `user_id` varchar(36) NOT NULL,
            `client_id` int(11) DEFAULT NULL,
            `title` varchar(255) NOT NULL,
            `description` text,
            `notes` text,
            `status` enum('draft','sent','accepted','rejected','expired') DEFAULT 'draft',
            `total_amount` decimal(10,2) DEFAULT 0.00,
            `currency` varchar(3) DEFAULT 'BRL',
            `markup_percentage` decimal(5,2) DEFAULT 30.00,
            `tax_percentage` decimal(5,2) DEFAULT 11.50,
            `discount_value` decimal(10,2) DEFAULT 0.00,
            `discount_type` enum('fixed','percentual') DEFAULT 'fixed',
            `base_amount` decimal(10,2) DEFAULT 0.00,
            `service_details` json,
            `language_pairs` json,
            `items_data` json,
            `providers_data` json,
            `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
            `updated_at` timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            `sent_date` timestamp NULL,
            `expiry_date` date DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `user_id` (`user_id`),
            KEY `client_id` (`client_id`),
            KEY `status` (`status`),
            FOREIGN KEY (`client_id`) REFERENCES `dash_clients` (`id`) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (PDOException $e) {
        // Tabela já existe, ignorar erro
    }
    
    // Buscar nome do usuário logado
    $stmt = $pdo->prepare("SELECT name FROM users WHERE id = :uid");
    $stmt->execute([':uid' => $currentUserId]);
    $currentUserName = $stmt->fetchColumn() ?: '';
    
    // 1. Clientes
    $stmt = $pdo->prepare("SELECT id, name, company, default_currency, contact_name, email, phone, address_line1, address_line2, address_line3 FROM dash_clients WHERE user_id = ? ORDER BY COALESCE(NULLIF(company,''), name) ASC");
    $stmt->execute([$currentUserId]);
    $clientsList = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Carregar projetos criados para puxar dados
    $stmt = $pdo->prepare("SELECT id, title, client_id, source_language, target_language, service_type, rate_per_word, currency FROM dash_projects WHERE user_id = ? AND status IN ('pending', 'in_progress', 'completed') ORDER BY created_at DESC LIMIT 50");
    $stmt->execute([$currentUserId]);
    $projectsList = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 2. Fornecedores (Mapeando múltiplos serviços por fornecedor)
    $providersDataMap = [];
    try {
        $stmt = $pdo->prepare("
            SELECT f.id, f.name, r.service, r.rate 
            FROM dash_freelancers f
            LEFT JOIN dash_freelancer_rates r ON f.id = r.freelancer_id
            WHERE f.user_id = ?
            ORDER BY f.name ASC, r.service ASC
        ");
        $stmt->execute([$currentUserId]);
        $rawProviders = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $providersList = [];
        foreach ($rawProviders as $row) {
            $fId = $row['id'];
            if (!isset($providersDataMap[$fId])) {
                $providersDataMap[$fId] = [
                    'id' => $fId,
                    'name' => $row['name'],
                    'services' => []
                ];
                $providersList[] = ['id' => $fId, 'name' => $row['name']];
            }
            if (!empty($row['service'])) {
                $providersDataMap[$fId]['services'][] = [
                    'service' => $row['service'],
                    'rate' => $row['rate']
                ];
            }
        }
    } catch (PDOException $e) {
        $providersList = [];
    }

    // 3. Moedas
    $stmt = $pdo->prepare("SELECT setting_key FROM dash_settings WHERE user_id = ? AND setting_key LIKE 'rate_%'");
    $stmt->execute([$currentUserId]);
    $rates = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $currenciesList = ['BRL', 'USD', 'EUR'];
    foreach ($rates as $r) {
        $c = strtoupper(str_replace('rate_', '', $r));
        if (!in_array($c, $currenciesList)) $currenciesList[] = $c;
    }

    // 4. Serviços
    $stmt = $pdo->prepare("SELECT setting_value FROM dash_settings WHERE user_id = ? AND setting_key = 'custom_services_list'");
    $stmt->execute([$currentUserId]);
    $res = $stmt->fetchColumn();
    $servicesList = $res ? json_decode($res, true) : ['Tradução', 'Revisão', 'Interpretação', 'Pós-edição', 'Legendagem', 'Transcrição'];
    
    // Garantir que Interpretação está sempre disponível
    if (!in_array('Interpretação', $servicesList)) $servicesList[] = 'Interpretação';
    sort($servicesList);

} catch (Exception $e) {
    error_log("Erro BD: " . $e->getMessage());
    $clientsList = []; $providersList = []; 
    $servicesList = ['Tradução', 'Revisão', 'Interpretação'];
}

// Inicializa Sessão (somente se não existir)
if (!isset($_SESSION['analyses'])) $_SESSION['analyses'] = [];
if (!isset($_SESSION['wc_weights'])) {
    $_SESSION['wc_weights'] = [
        'Repetition' => 0.0, '101%' => 0.05, '100%' => 0.1, '95-99%' => 0.2,
        '85-94%' => 0.4, '75-84%' => 0.6, '50-74%' => 0.8, 'No Match' => 1.0
    ];
}
if (!isset($_SESSION['budget_client'])) {
    $_SESSION['budget_client'] = [
        'client_id' => '', 'client_name' => '', 'company_name' => '', 'currency' => 'BRL',
        'service' => '', 'lang_from' => '', 'lang_to' => '',
        'contact_name' => '', 'client_email' => '', 'client_phone' => '', 'client_address' => ''
    ];
}
if (!isset($_SESSION['budget_params'])) {
    $_SESSION['budget_params'] = [
        'markup_pct' => 30.0, 'tax_pct' => 11.5, 'use_markup' => true, 'use_tax' => true, 'skip_weights' => false,
        'pm_value' => 10.0, 'pm_type' => 'percentual', 'use_pm' => true
    ];
}
if (!isset($_SESSION['budget_costs'])) $_SESSION['budget_costs'] = ['items' => []];
if (!isset($_SESSION['budget_interpretation_expenses'])) $_SESSION['budget_interpretation_expenses'] = [];
if (!isset($_SESSION['budget_flow_step'])) $_SESSION['budget_flow_step'] = 1;


// ==================== FUNÇÕES UTILITÁRIAS ====================

function parseBRLFloat($value) {
    if (empty($value)) return 0.0;
    $value = preg_replace('/[^\d.,]/', '', $value);
    $hasDot = strpos($value, '.') !== false;
    $hasComma = strpos($value, ',') !== false;

    if ($hasDot && $hasComma) {
        if (strrpos($value, ',') > strrpos($value, '.') !== false) {
            $value = str_replace('.', '', $value);
            $value = str_replace(',', '.', $value);
        } else {
            $value = str_replace(',', '', $value);
        }
    } elseif ($hasComma) {
        $value = str_replace(',', '.', $value);
    }
    return (float)$value;
}

function ceilTo2($value) {
    // Usar round com 2 casas decimais para evitar bugs de flutuação
    return round($value, 2);
}

function formatDateBR($date) {
    if (empty($date)) return '';
    $d = DateTime::createFromFormat('Y-m-d', $date);
    return $d ? $d->format('d-m-Y') : $date;
}

function processAnalysisCSV($csvPath, $fileName) {
    $content = file_get_contents($csvPath);
    $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
    
    if (mb_detect_encoding($content, 'UTF-16LE, UTF-16BE', true)) {
        $content = mb_convert_encoding($content, 'UTF-8', 'UTF-16');
    } elseif (mb_detect_encoding($content, 'ISO-8859-1', true)) {
        $content = mb_convert_encoding($content, 'UTF-8', 'ISO-8859-1');
    }

    $delimiters = ["\t" => substr_count($content, "\t"), ';' => substr_count($content, ';'), ',' => substr_count($content, ',')];
    arsort($delimiters);
    $delimiter = array_key_first($delimiters);
    
    $lines = explode("\n", $content);
    $analysis = ['fileName' => $fileName, 'fuzzyMatches' => [], 'totalWords' => 0, 'totalSegments' => 0, 'weightedWordCount' => 0];
    
    $inData = false;
    $idxType = $idxSeg = $idxWrd = -1;
    
    foreach ($lines as $line) {
        $line = trim($line);
        if (empty($line)) continue;
        
        $row = ($delimiter == "\t") ? explode("\t", $line) : str_getcsv($line, $delimiter);
        
        if (!$inData) {
            foreach ($row as $k => $v) {
                if (stripos($v, 'Type') !== false) $idxType = $k;
                if (stripos($v, 'Segments') !== false) $idxSeg = $k;
                if (stripos($v, 'Words') !== false) $idxWrd = $k;
            }
            if ($idxType > -1 && ($idxSeg > -1 || $idxWrd > -1)) { $inData = true; continue; }
        }
        
        if ($inData) {
            if (preg_match('/^-{3,}/', $line)) break;
            if ($idxType == -1) $idxType = 0;
            if ($idxSeg == -1) $idxSeg = 1;
            if ($idxWrd == -1) $idxWrd = 2;
            
            if (!isset($row[$idxType])) continue;
            $type = $row[$idxType];
            if (stripos($type, 'Total') !== false || stripos($type, 'All') !== false) continue;
            
            $segs = isset($row[$idxSeg]) ? (int)preg_replace('/\D/', '', $row[$idxSeg]) : 0;
            $wrds = isset($row[$idxWrd]) ? (int)preg_replace('/\D/', '', $row[$idxWrd]) : 0;
            
            $cat = 'No Match';
            $t = strtolower($type);
            if (strpos($t, 'rep') !== false) $cat = 'Repetition';
            elseif (strpos($t, '101') !== false || strpos($t, 'context') !== false || strpos($t, 'ice') !== false || strpos($t, 'x-trans') !== false) $cat = '101%';
            elseif (strpos($t, '100') !== false || strpos($t, 'perfect') !== false || strpos($t, 'exact') !== false) $cat = '100%';
            elseif (preg_match('/9[5-9]/', $t)) $cat = '95-99%';
            elseif (preg_match('/8[5-9]|9[0-4]/', $t)) $cat = '85-94%';
            elseif (preg_match('/7[5-9]|8[0-4]/', $t)) $cat = '75-84%';
            elseif (preg_match('/5[0-9]|6[0-9]|7[0-4]/', $t)) $cat = '50-74%';
            
            if ($wrds >= 0 && $wrds > 0) {
                $analysis['fuzzyMatches'][] = ['category' => $cat, 'segments' => $segs, 'words' => $wrds];
                $analysis['totalWords'] += $wrds;
                $analysis['totalSegments'] += $segs;
            }
        }
    }
    if ($analysis['totalWords'] == 0) throw new Exception("Nenhum dado válido encontrado.");
    return $analysis;
}


// ==================== AJAX HANDLERS ====================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action'])) {
    header('Content-Type: application/json');
    $res = ['success' => false, 'message' => ''];
    
    try {
        global $pdo;
        $act = $_POST['ajax_action'];

        if ($act === 'add_client_db') {
            $companyName = trim($_POST['new_client_name']);
            $curr = trim($_POST['new_client_currency']);
            if (!$companyName) throw new Exception("Nome inválido");
            
            $stmt = $pdo->prepare("INSERT INTO dash_clients (user_id, company, default_currency, created_at) VALUES (?, ?, ?, NOW())");
            $stmt->execute([$currentUserId, $companyName, $curr]);
            $res = ['success' => true, 'id' => $pdo->lastInsertId(), 'name' => $companyName, 'currency' => $curr];
        }

        elseif ($act === 'add_service_db') {
            $svc = trim($_POST['new_service_name']);
            if (!$svc) throw new Exception("Nome inválido");
            
            $stmt = $pdo->prepare("SELECT setting_value FROM dash_settings WHERE user_id = ? AND setting_key = 'custom_services_list'");
            $stmt->execute([$currentUserId]);
            $currList = $stmt->fetchColumn();
            $list = $currList ? json_decode($currList, true) : ['Tradução', 'Revisão', 'Interpretação', 'Pós-edição', 'Legendagem'];
            
            if (!in_array($svc, $list)) {
                $list[] = $svc;
                sort($list);
                $stmt = $pdo->prepare("INSERT INTO dash_settings (user_id, setting_key, setting_value, created_at) VALUES (?, 'custom_services_list', ?, NOW()) ON DUPLICATE KEY UPDATE setting_value = ?");
                $json = json_encode($list);
                $stmt->execute([$currentUserId, $json, $json]);
            }
            $res = ['success' => true, 'name' => $svc];
        }

        elseif ($act === 'add_currency_db') {
            $curr = strtoupper(trim($_POST['new_currency_code']));
            if (strlen($curr) != 3) throw new Exception("Código deve ter 3 letras (ex: USD)");
            
            $key = "rate_" . $curr;
            $stmt = $pdo->prepare("INSERT IGNORE INTO dash_settings (user_id, setting_key, setting_value, created_at) VALUES (?, ?, '1.00', NOW())");
            $stmt->execute([$currentUserId, $key]);
            $res = ['success' => true, 'code' => $curr];
        }

        elseif ($act === 'get_client_data') {
            $clientId = $_POST['client_id'];
            if ($clientId) {
                $stmt = $pdo->prepare("SELECT id, name, company, contact_name, email, phone, default_currency, address_line1, address_line2, address_line3 FROM dash_clients WHERE id = ? AND user_id = ?");
                $stmt->execute([$clientId, $currentUserId]);
                $client = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($client) {
                    $companyName = !empty($client['company']) ? $client['company'] : $client['name'];
                    $contactName = !empty($client['contact_name']) ? $client['contact_name'] : (!empty($client['company']) ? $client['name'] : '');
                    
                    $client['display_company'] = $companyName;
                    $client['display_contact'] = $contactName;
                    $res = ['success' => true, 'client' => $client];
                } else {
                    $res = ['success' => false, 'message' => 'Cliente não encontrado'];
                }
            }
        }

        elseif ($act === 'update_client_session') {
            $service = $_POST['service'];
            $isRevisao = (mb_stripos($service, 'revis', 0, 'UTF-8') !== false);
            $isInterpretacao = (mb_stripos($service, 'interpret', 0, 'UTF-8') !== false);

            // Mantém os multi_services atualizados via budget_actions.php
            $multiServices = $_SESSION['budget_client']['multi_services'] ?? [];

            $_SESSION['budget_client'] = [
                'client_id' => $_POST['client_id'],
                'client_name' => '',
                'company_name' => '',
                'service' => $service,
                'lang_from' => $_POST['lang_from'],
                'lang_to' => $isRevisao ? '' : $_POST['lang_to'],
                'currency' => $_POST['currency'],
                'contact_name' => '',
                'client_email' => '',
                'client_phone' => '',
                'client_address' => '',
                'multi_services' => $multiServices
            ];
            
            if ($_POST['client_id']) {
                $stmt = $pdo->prepare("SELECT id, name, company, contact_name, email, phone, address_line1, address_line2, address_line3 FROM dash_clients WHERE id = ?");
                $stmt->execute([$currentUserId]);
                $clientData = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($clientData) {
                    $companyName = !empty($clientData['company']) ? $clientData['company'] : $clientData['name'];
                    $contactName = !empty($clientData['contact_name']) ? $clientData['contact_name'] : (!empty($clientData['company']) ? $clientData['name'] : '');
                    
                    $_SESSION['budget_client']['company_name'] = $companyName;
                    $_SESSION['budget_client']['client_name'] = $companyName;
                    $_SESSION['budget_client']['contact_name'] = $contactName;
                    $_SESSION['budget_client']['client_email'] = $clientData['email'] ?? '';
                    $_SESSION['budget_client']['client_phone'] = $clientData['phone'] ?? '';
                    
                    $addressParts = array_filter([
                        $clientData['address_line1'] ?? '',
                        $clientData['address_line2'] ?? '',
                        $clientData['address_line3'] ?? ''
                    ]);
                    $_SESSION['budget_client']['client_address'] = implode(', ', $addressParts);
                }
            }
            
            if ($isRevisao || $isInterpretacao) {
                $_SESSION['budget_flow_step'] = 4;
            } else {
                $_SESSION['budget_flow_step'] = max($_SESSION['budget_flow_step'], 2);
            }
            
            $res = ['success' => true, 'isRevisao' => $isRevisao, 'isInterpretacao' => $isInterpretacao];
        }

        elseif ($act === 'update_weights') {
            $skipWeights = ($_POST['skip_weights'] ?? '0') === '1';
            $_SESSION['budget_params']['skip_weights'] = $skipWeights;
            
            if (!$skipWeights) {
                foreach ($_POST as $k => $v) {
                    if (strpos($k, 'w_') === 0) {
                        $key = str_replace('w_', '', $k);
                        $map = ['101_' => '101%', '95_99_' => '95-99%', '85_94_' => '85-94%', '75_84_' => '75-84%', '50_74_' => '50-74%', 'No_Match' => 'No Match'];
                        if (isset($map[$key])) $key = $map[$key];
                        $_SESSION['wc_weights'][$key] = parseBRLFloat($v);
                    }
                }
                $_SESSION['budget_flow_step'] = max($_SESSION['budget_flow_step'], 3);
            } else {
                $_SESSION['budget_flow_step'] = max($_SESSION['budget_flow_step'], 4);
            }
            $res = ['success' => true, 'skipWeights' => $skipWeights];
        }

        elseif ($act === 'add_cost') {
            $pid = $_POST['provider_id'];
            $pname = ($pid === 'interno') ? 'Interno' : (($pid === 'outro') ? 'Outro' : 'Freelancer');
            if (is_numeric($pid)) {
                $stmt = $pdo->prepare("SELECT name FROM dash_freelancers WHERE id = ?");
                $stmt->execute([$pid]);
                $pname = $stmt->fetchColumn() ?: 'Freelancer';
            }
            
            $service = $_SESSION['budget_client']['service'] ?? '';
            $isRevisao = (mb_stripos($service, 'revis', 0, 'UTF-8') !== false);
            $isInterpretacao = (mb_stripos($service, 'interpret', 0, 'UTF-8') !== false);
            $skipWeights = $_SESSION['budget_params']['skip_weights'] ?? false;
            
            $item = [
                'provider_id' => $pid, 
                'provider_name' => $pname,
                'service' => $_POST['provider_service'] ?? $_POST['cost_service'] ?? $service, 
                'unit_cost' => ceilTo2(parseBRLFloat($_POST['cost_value']))
            ];
            
            if ($isRevisao || $isInterpretacao) {
                $item['unidade'] = $_POST['unidade'] ?? ($isInterpretacao ? 'Diária' : 'Palavra');
                $item['quantidade'] = parseBRLFloat($_POST['quantidade'] ?? '1');
                
                if ($item['unidade'] === 'Lauda') {
                    $item['lauda_base'] = $_POST['lauda_base'] ?? 'caracteres';
                    $item['por_lauda'] = parseBRLFloat($_POST['por_lauda'] ?? '1800');
                    $item['total_doc'] = parseBRLFloat($_POST['total_doc'] ?? '0');
                    $item['inclui_espacos'] = ($_POST['inclui_espacos'] ?? '0') === '1';
                    
                    if ($item['por_lauda'] > 0) {
                        $item['quantidade'] = ceil($item['total_doc'] / $item['por_lauda']);
                    }
                }
            } elseif ($skipWeights) {
                $item['total_palavras'] = (float)($_POST['custom_service_qty'] ?? $_POST['total_palavras'] ?? 0);
                $item['service'] = !empty($_POST['custom_service_desc']) ? $_POST['custom_service_desc'] : (!empty($_POST['provider_service']) ? $_POST['provider_service'] : 'Total palavras: ' . number_format($item['total_palavras'], 0, ',', '.'));
            }
            
            $_SESSION['budget_costs']['items'][] = $item;
            $res = ['success' => true];
        }

        elseif ($act === 'update_cost') {
            $idx = (int)$_POST['index'];
            if (isset($_SESSION['budget_costs']['items'][$idx])) {
                $pid = $_POST['provider_id'];
                $pname = ($pid === 'interno') ? 'Interno' : (($pid === 'outro') ? 'Outro' : 'Freelancer');
                if (is_numeric($pid)) {
                    $stmt = $pdo->prepare("SELECT name FROM dash_freelancers WHERE id = ?");
                    $stmt->execute([$pid]);
                    $pname = $stmt->fetchColumn() ?: 'Freelancer';
                }
                
                $service = $_SESSION['budget_client']['service'] ?? '';
                $isRevisao = (mb_stripos($service, 'revis', 0, 'UTF-8') !== false);
                $isInterpretacao = (mb_stripos($service, 'interpret', 0, 'UTF-8') !== false);
                
                $item = [
                    'provider_id' => $pid, 
                    'provider_name' => $pname,
                    'service' => $_POST['provider_service'] ?? $_POST['cost_service'] ?? $service, 
                    'unit_cost' => ceilTo2(parseBRLFloat($_POST['cost_value']))
                ];
                
                if ($isRevisao || $isInterpretacao) {
                    $item['unidade'] = $_POST['unidade'] ?? ($isInterpretacao ? 'Diária' : 'Palavra');
                    $item['quantidade'] = parseBRLFloat($_POST['quantidade'] ?? '1');
                    
                    if ($item['unidade'] === 'Lauda') {
                        $item['lauda_base'] = $_POST['lauda_base'] ?? 'caracteres';
                        $item['por_lauda'] = parseBRLFloat($_POST['por_lauda'] ?? '1800');
                        $item['total_doc'] = parseBRLFloat($_POST['total_doc'] ?? '0');
                        $item['inclui_espacos'] = ($_POST['inclui_espacos'] ?? '0') === '1';
                        
                        if ($item['por_lauda'] > 0) {
                            $item['quantidade'] = ceil($item['total_doc'] / $item['por_lauda']);
                        }
                    }
                } elseif ($_SESSION['budget_params']['skip_weights'] ?? false) {
                    $item['total_palavras'] = (float)($_POST['custom_service_qty'] ?? $_POST['total_palavras'] ?? 0);
                    $item['service'] = !empty($_POST['custom_service_desc']) ? $_POST['custom_service_desc'] : (!empty($_POST['provider_service']) ? $_POST['provider_service'] : 'Total palavras: ' . number_format($item['total_palavras'], 0, ',', '.'));
                }
                
                $_SESSION['budget_costs']['items'][$idx] = $item;
                $res = ['success' => true];
            } else {
                $res = ['success' => false, 'message' => 'Item não encontrado'];
            }
        }

        elseif ($act === 'remove_item') {
            $type = $_POST['type'];
            $idx = (int)$_POST['index'];
            if ($type === 'cost') array_splice($_SESSION['budget_costs']['items'], $idx, 1);
            else array_splice($_SESSION['analyses'], $idx, 1);
            $res = ['success' => true];
        }

        // ---------- MANIPULAÇÃO DE DESPESAS DE INTERPRETAÇÃO ----------
        elseif ($act === 'add_interpretation_expense') {
            $exp = [
                'type' => $_POST['exp_type'] ?? 'travel',
                'description' => trim($_POST['exp_description'] ?? ''),
                'amount' => parseBRLFloat($_POST['exp_amount'] ?? '0'),
                'paid_by' => $_POST['exp_paid_by'] ?? 'client'
            ];
            $_SESSION['budget_interpretation_expenses'][] = $exp;
            $res = ['success' => true, 'expenses' => $_SESSION['budget_interpretation_expenses']];
        }

        elseif ($act === 'update_interpretation_expense') {
            $idx = (int)$_POST['exp_index'];
            if (isset($_SESSION['budget_interpretation_expenses'][$idx])) {
                $_SESSION['budget_interpretation_expenses'][$idx] = [
                    'type' => $_POST['exp_type'] ?? 'travel',
                    'description' => trim($_POST['exp_description'] ?? ''),
                    'amount' => parseBRLFloat($_POST['exp_amount'] ?? '0'),
                    'paid_by' => $_POST['exp_paid_by'] ?? 'client'
                ];
            }
            $res = ['success' => true, 'expenses' => $_SESSION['budget_interpretation_expenses']];
        }

        elseif ($act === 'remove_interpretation_expense') {
            $idx = (int)$_POST['exp_index'];
            array_splice($_SESSION['budget_interpretation_expenses'], $idx, 1);
            $res = ['success' => true, 'expenses' => $_SESSION['budget_interpretation_expenses']];
        }

        elseif ($act === 'get_interpretation_expenses') {
            $res = ['success' => true, 'expenses' => $_SESSION['budget_interpretation_expenses'] ?? []];
        }

        elseif ($act === 'add_custom_expense_type') {
            $newType = trim($_POST['new_expense_type'] ?? '');
            if (!$newType) throw new Exception("Nome do tipo obrigatório.");
            if (!isset($_SESSION['budget_custom_expense_types'])) $_SESSION['budget_custom_expense_types'] = [];
            if (!in_array($newType, $_SESSION['budget_custom_expense_types'])) {
                $_SESSION['budget_custom_expense_types'][] = $newType;
            }
            $res = ['success' => true, 'type_key' => 'custom_' . count($_SESSION['budget_custom_expense_types']), 'type_label' => $newType];
        }

        // ---------- SALVAR / CARREGAR ORÇAMENTO ----------
        elseif ($act === 'save_quotation') {
            try {
                $title = trim($_POST['title'] ?? 'Orc-' . date('Y-m-d_H-i'));
                $clientId = $_POST['client_id'] ?? null;
                $quotationId = $_POST['quotation_id'] ?? null;
                $description = trim($_POST['description'] ?? '');
                $notes = trim($_POST['notes'] ?? ''); // Nova linha para resgatar as observações
                
                $itemsData = json_encode($_SESSION['budget_costs']['items'] ?? []);
                $langPairs = json_encode($_SESSION['budget_client'] ?? []);
                $serviceDetails = json_encode($_SESSION['budget_params'] ?? []);
                $status = (isset($_POST['is_approved']) && $_POST['is_approved'] == '1') ? 'accepted' : 'draft';
                $providersData = isset($_POST['providers_data']) ? $_POST['providers_data'] : '[]';
                $currency = $_SESSION['budget_client']['currency'] ?? 'BRL';
                
                // --- CÁLCULO PRECISO DO TOTAL DO ORÇAMENTO PARA SALVAR NA TABELA DASH_QUOTATIONS ---
                $service = $_SESSION['budget_client']['service'] ?? '';
                $isRevisaoCalc = (mb_stripos($service, 'revis', 0, 'UTF-8') !== false);
                $isInterpretacaoCalc = (mb_stripos($service, 'interpret', 0, 'UTF-8') !== false);
                $skipWeightsCalc = $_SESSION['budget_params']['skip_weights'] ?? false;
                
                $wsCalc = 0; $twCalc = 0;
                if ($skipWeightsCalc) {
                    foreach ($_SESSION['budget_costs']['items'] ?? [] as $c) {
                        if (isset($c['total_palavras'])) {
                            $twCalc += $c['total_palavras'];
                            $wsCalc += $c['total_palavras'];
                        }
                    }
                } else {
                    foreach ($_SESSION['analyses'] ?? [] as $a) {
                        $wsCalc += $a['weightedWordCount'];
                        $twCalc += $a['totalWords']; 
                    }
                }
                
                $costTotalCalc = 0;
                foreach ($_SESSION['budget_costs']['items'] ?? [] as $c) {
                    $uCalc = $c['unit_cost'];
                    if ($isRevisaoCalc || $isInterpretacaoCalc) {
                        $qtdCalc = $c['quantidade'] ?? 1;
                        $costTotalCalc += $uCalc * $qtdCalc;
                    } elseif ($skipWeightsCalc && isset($c['total_palavras'])) {
                        $costTotalCalc += $uCalc * $c['total_palavras'];
                    } else {
                        $svcCalc = $c['service']; 
                        if (mb_stripos($svcCalc, 'tradu', 0, 'UTF-8') !== false) {
                            $costTotalCalc += $uCalc * $wsCalc;
                        }
                        elseif (mb_stripos($svcCalc, 'revis', 0, 'UTF-8') !== false || mb_stripos($svcCalc, 'pós', 0, 'UTF-8') !== false || mb_stripos($svcCalc, 'proof', 0, 'UTF-8') !== false) {
                            $costTotalCalc += $uCalc * $twCalc;
                        }
                        else {
                            $costTotalCalc += $uCalc;
                        }
                    }
                }
                
                $paramsCalc = $_SESSION['budget_params'] ?? [];
                $pmValCalc = 0;
                if (!empty($paramsCalc['use_pm'])) {
                    if (($paramsCalc['pm_type'] ?? 'percentual') === 'percentual') {
                        $pmValCalc = $costTotalCalc * (($paramsCalc['pm_value'] ?? 10) / 100);
                    } else {
                        $pmValCalc = $paramsCalc['pm_value'] ?? 10;
                    }
                }
                
                $costTotalWithPmCalc = $costTotalCalc + $pmValCalc;
                
                $mk = !empty($paramsCalc['use_markup']) ? (float)($paramsCalc['markup_pct'] ?? 0) : 0;
                $tx = !empty($paramsCalc['use_tax']) ? (float)($paramsCalc['tax_pct'] ?? 0) : 0;
                
                $subCalc = $costTotalWithPmCalc * (1 + $mk/100);
                $finalCalc = $subCalc * (1 + $tx/100);
                
                $expClientTotalCalc = 0;
                foreach ($_SESSION['budget_interpretation_expenses'] ?? [] as $exp) {
                    if (($exp['paid_by'] ?? '') === 'client') {
                        $expClientTotalCalc += (float)$exp['amount'];
                    }
                }
                $finalCalc += $expClientTotalCalc;
                
                $calculated_total = round($finalCalc, 2);
                // --- FIM DO CÁLCULO ---
                
                if ($quotationId) {
                    $stmt = $pdo->prepare("UPDATE dash_quotations SET title = ?, description = ?, notes = ?, items_data = ?, providers_data = ?, language_pairs = ?, service_details = ?, status = ?, currency = ?, total_amount = ?, updated_at = NOW() WHERE id = ? AND user_id = ?");
                    $stmt->execute([$title, $description, $notes, $itemsData, $providersData, $langPairs, $serviceDetails, $status, $currency, $calculated_total, $quotationId, $currentUserId]);
                } else {
                    $stmt = $pdo->prepare("INSERT INTO dash_quotations (user_id, client_id, title, description, notes, items_data, providers_data, language_pairs, service_details, status, currency, total_amount) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([$currentUserId, $clientId, $title, $description, $notes, $itemsData, $providersData, $langPairs, $serviceDetails, $status, $currency, $calculated_total]);
                    $quotationId = $pdo->lastInsertId();
                }

                // --- INÍCIO DA SINCRONIZAÇÃO AUTOMÁTICA COM PROJETOS VINCULADOS ---
                $stmtProj = $pdo->prepare("SELECT id FROM dash_projects WHERE quotation_id = ? AND user_id = ?");
                $stmtProj->execute([$quotationId, $currentUserId]);
                $linkedProjects = $stmtProj->fetchAll(PDO::FETCH_ASSOC);

                if (!empty($linkedProjects)) {
                    $items = $_SESSION['budget_costs']['items'] ?? [];
                    $clientData = $_SESSION['budget_client'] ?? [];
                    
                    foreach ($linkedProjects as $lp) {
                        $pid = $lp['id'];
                        
                        // 2. Atualizar dados gerais do projeto com o total recém calculado com precisão
                        $pdo->prepare("UPDATE dash_projects SET title=?, client_id=?, currency=?, description=?, total_amount=? WHERE id=?")->execute([
                            $title, $clientId, $clientData['currency'] ?? 'BRL', $description, $calculated_total, $pid
                        ]);

                        // 3. Limpar as antigas tarefas do projeto vinculado
                        $pdo->prepare("DELETE FROM dash_jobs WHERE project_id = ? AND user_id = ?")->execute([$pid, $currentUserId]);
                        
                        // 4. Recriar tarefas com os novos dados atualizados do orçamento
                        $stmtJob = $pdo->prepare("INSERT INTO dash_jobs (user_id, project_id, service, lang_from, lang_to, quantity, unit, price_per_unit, total_cost) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                        
                        foreach ($items as $c) {
                            $service = $c['service'] ?? $clientData['service'] ?? 'Geral';
                            if (strpos($service, ' (') !== false) {
                                $service = explode(' (', $service)[0]; // Remove detalhes extras do nome, se houver
                            }
                            $l_from = !empty($clientData['lang_from']) ? $clientData['lang_from'] : null;
                            $l_to = !empty($clientData['lang_to']) ? $clientData['lang_to'] : null;
                            $qty = (float)($c['quantidade'] ?? ($c['total_palavras'] ?? 1));
                            $unit = $c['unidade'] ?? (isset($c['total_palavras']) ? 'Palavra' : 'Unidade');
                            
                            // Calcular o preço unitário final (já com markup e taxa) para refletir corretamente na tela do projeto
                            $base_price = (float)($c['unit_cost'] ?? 0);
                            $price_with_markup = $base_price * (1 + $mk/100);
                            $final_unit_price = $price_with_markup * (1 + $tx/100);
                            
                            $rowTotal = $qty * $final_unit_price;
                            
                            // Ignorar tarefas zeradas para evitar sujeira no projeto
                            if ($qty > 0 && !empty($service)) {
                                $stmtJob->execute([$currentUserId, $pid, $service, $l_from, $l_to, $qty, $unit, round($final_unit_price, 4), round($rowTotal, 2)]);
                            }
                        }
                    }
                }
                // --- FIM DA SINCRONIZAÇÃO AUTOMÁTICA ---
                
                $res = ['success' => true, 'message' => 'Orçamento salvo', 'quotation_id' => $quotationId];
            } catch (Exception $e) {
                $res = ['success' => false, 'message' => 'Erro ao salvar: ' . $e->getMessage()];
            }
        }
        
        elseif ($act === 'load_quotations') {
            try {
                $stmt = $pdo->prepare("SELECT id, title, client_id, status, total_amount, currency, created_at, updated_at FROM dash_quotations WHERE user_id = ? ORDER BY updated_at DESC LIMIT 20");
                $stmt->execute([$currentUserId]);
                $quotations = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $res = ['success' => true, 'quotations' => $quotations];
            } catch (Exception $e) {
                $res = ['success' => false, 'message' => 'Erro ao carregar: ' . $e->getMessage()];
            }
        }
        
        elseif ($act === 'load_quotation') {
            try {
                $qId = (int)$_POST['quotation_id'];
                $stmt = $pdo->prepare("SELECT * FROM dash_quotations WHERE id = ? AND user_id = ?");
                $stmt->execute([$qId, $currentUserId]);
                $quota = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($quota) {
                    $_SESSION['budget_costs']['items'] = json_decode($quota['items_data'] ?? '[]', true) ?? [];
                    $_SESSION['budget_client'] = json_decode($quota['language_pairs'] ?? '{}', true) ?? [];
                    $_SESSION['budget_params'] = json_decode($quota['service_details'] ?? '{}', true) ?? [];
                    $res = ['success' => true, 'message' => 'Orçamento carregado', 'quota_id' => $qId, 'quota' => $quota];
                } else {
                    $res = ['success' => false, 'message' => 'Orçamento não encontrado'];
                }
            } catch (Exception $e) {
                $res = ['success' => false, 'message' => 'Erro ao carregar: ' . $e->getMessage()];
            }
        }
        
        elseif ($act === 'load_project_data') {
            try {
                $projectId = (int)$_POST['project_id'];
                $stmt = $pdo->prepare("SELECT id, title, client_id, source_language, target_language, service_type, rate_per_word, currency, description FROM dash_projects WHERE id = ? AND user_id = ?");
                $stmt->execute([$projectId, $currentUserId]);
                $project = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($project) {
                    $res = ['success' => true, 'project' => $project];
                } else {
                    $res = ['success' => false, 'message' => 'Projeto não encontrado'];
                }
            } catch (Exception $e) {
                $res = ['success' => false, 'message' => 'Erro: ' . $e->getMessage()];
            }
        }

        // ---------- CALCULAR ORÇAMENTO ----------
        elseif ($act === 'calculate') {
            $_SESSION['budget_params']['markup_pct'] = parseBRLFloat($_POST['markup']);
            $_SESSION['budget_params']['tax_pct'] = parseBRLFloat($_POST['tax']);
            $_SESSION['budget_params']['use_markup'] = ($_POST['use_markup'] ?? '1') === '1';
            $_SESSION['budget_params']['use_tax'] = ($_POST['use_tax'] ?? '1') === '1';
            
            // Novos parâmetros de Gerenciamento de Projeto (PM)
            $_SESSION['budget_params']['pm_value'] = parseBRLFloat($_POST['pm_value'] ?? '10');
            $_SESSION['budget_params']['pm_type'] = $_POST['pm_type'] ?? 'percentual';
            $_SESSION['budget_params']['use_pm'] = ($_POST['use_pm'] ?? '1') === '1';
            
            if (empty($_SESSION['budget_costs']['items'])) throw new Exception("Adicione custos primeiro.");
            
            $service = $_SESSION['budget_client']['service'] ?? '';
            $isRevisao = (mb_stripos($service, 'revis', 0, 'UTF-8') !== false);
            $isInterpretacao = (mb_stripos($service, 'interpret', 0, 'UTF-8') !== false);
            $skipWeights = $_SESSION['budget_params']['skip_weights'] ?? false;
            
            // VERIFICAÇÃO DE PARES DE IDIOMAS MULTIPLOS OBRIGATÓRIOS
            if (!$skipWeights && !$isInterpretacao) {
                $requiredPairs = [];
                $primaryFrom = $_SESSION['budget_client']['lang_from'] ?? '';
                $primaryTo = $_SESSION['budget_client']['lang_to'] ?? '';
                
                if ($primaryFrom || $primaryTo) {
                    $requiredPairs[] = $service . ($primaryFrom ? " (" . $primaryFrom . ($primaryTo ? " -> " . $primaryTo : "") . ")" : "");
                } else {
                    $requiredPairs[] = $service ?: 'Geral';
                }

                foreach ($_SESSION['budget_client']['multi_services'] ?? [] as $ms) {
                    $lf = $ms['lang_from'] ?? $ms['langFrom'] ?? '';
                    $lt = $ms['lang_to'] ?? $ms['langTo'] ?? '';
                    if ($lf || $lt) {
                        $requiredPairs[] = $service . " (" . $lf . ($lt ? " -> " . $lt : "") . ")";
                    }
                }

                $providedCosts = array_column($_SESSION['budget_costs']['items'], 'service');
                $missing = [];
                foreach ($requiredPairs as $rp) {
                    if (!in_array($rp, $providedCosts)) {
                        $missing[] = $rp;
                    }
                }

                if (!empty($missing)) {
                    throw new Exception("Forneça os custos para os seguintes pares de idiomas antes de calcular:\n• " . implode("\n• ", $missing));
                }
            }

            $ws = 0; $tw = 0; $ts = 0;
            
            if ($isInterpretacao) {
                // Interpretação: sem contagem de palavras
            } elseif ($skipWeights) {
                foreach ($_SESSION['budget_costs']['items'] as $c) {
                    if (isset($c['total_palavras'])) {
                        $tw += $c['total_palavras'];
                        $ws += $c['total_palavras'];
                    }
                }
            } else {
                foreach ($_SESSION['analyses'] as $a) {
                    $ws += $a['weightedWordCount'];
                    $tw += $a['totalWords']; 
                    $ts += $a['totalSegments'];
                }
            }
            
            $costTotal = 0;
            foreach ($_SESSION['budget_costs']['items'] as $c) {
                $u = $c['unit_cost'];
                
                if ($isRevisao || $isInterpretacao) {
                    $qtd = $c['quantidade'] ?? 1;
                    $costTotal += $u * $qtd;
                } elseif ($skipWeights && isset($c['total_palavras'])) {
                    $costTotal += $u * $c['total_palavras'];
                } else {
                    $svc = $c['service']; 
                    if (mb_stripos($svc, 'tradu', 0, 'UTF-8') !== false) {
                        $costTotal += $u * $ws;
                    }
                    elseif (mb_stripos($svc, 'revis', 0, 'UTF-8') !== false || mb_stripos($svc, 'pós', 0, 'UTF-8') !== false || mb_stripos($svc, 'proof', 0, 'UTF-8') !== false) {
                        $costTotal += $u * $tw;
                    }
                    else {
                        $costTotal += $u;
                    }
                }
            }
            
            $costTotal = ceilTo2($costTotal);

            // Calcula o PM antes do markup/impostos
            $pmVal = 0;
            if ($_SESSION['budget_params']['use_pm']) {
                if ($_SESSION['budget_params']['pm_type'] === 'percentual') {
                    $pmVal = $costTotal * ($_SESSION['budget_params']['pm_value'] / 100);
                } else {
                    $pmVal = $_SESSION['budget_params']['pm_value'];
                }
            }
            $costTotalWithPm = $costTotal + $pmVal;
            
            $mk = $_SESSION['budget_params']['use_markup'] ? $_SESSION['budget_params']['markup_pct'] : 0;
            $tx = $_SESSION['budget_params']['use_tax'] ? $_SESSION['budget_params']['tax_pct'] : 0;
            
            $sub = $costTotalWithPm * (1 + $mk/100);
            $final = $sub * (1 + $tx/100);
            
            $expClientTotal = 0;
            $expInterpreterTotal = 0;
            foreach ($_SESSION['budget_interpretation_expenses'] ?? [] as $exp) {
                if ($exp['paid_by'] === 'client') {
                    $expClientTotal += (float)$exp['amount'];
                } else {
                    $expInterpreterTotal += (float)$exp['amount'];
                }
            }
            $final += $expClientTotal;
            
            $sub = ceilTo2($sub);
            $final = ceilTo2($final);
            
            if (isset($_POST['currency'])) {
                $_SESSION['budget_client']['currency'] = $_POST['currency'];
            }
            $calcCurrency = $_SESSION['budget_client']['currency'] ?? 'BRL';
            
            $_SESSION['budget_flow_step'] = 5;
            $res = ['success' => true, 'results' => [
                'totalWords' => $tw, 'weightedSum' => ceilTo2($ws),
                'custoTotal' => $costTotal, 'pmVal' => ceilTo2($pmVal), 'subtotal' => $sub, 'impostos' => ceilTo2($final - $sub), 'precoFinal' => $final,
                'currency' => $calcCurrency,
                'expClientTotal' => ceilTo2($expClientTotal),
                'expInterpreterTotal' => ceilTo2($expInterpreterTotal)
            ]];
        }

    } catch (Exception $e) { $res['message'] = $e->getMessage(); }
    echo json_encode($res);
    exit;
}

// ==================== GERAÇÃO DE PDF ====================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'generate_pdf') {
    if (!class_exists('TCPDF')) {
        $pt = __DIR__ . '/../vendor/tecnickcom/tcpdf/tcpdf.php';
        if (file_exists($pt)) require_once $pt;
        else die('Erro: TCPDF não encontrado.');
    }

    $d = [
        'provider' => trim($_POST['provider_name']),
        'company' => trim($_POST['company_name']),
        'contact' => trim($_POST['contact_name']),
        'validity' => formatDateBR($_POST['validity_date']),
        'delivery' => formatDateBR($_POST['delivery_date']),
        'desc' => trim($_POST['service_description']),
        'payment' => $_POST['payment_methods'] ?? [],
        'payment_other' => trim($_POST['payment_other'] ?? ''),
        'pay_date' => formatDateBR($_POST['payment_date']),
        'final_price' => parseBRLFloat($_POST['final_price']),
        'original_price' => parseBRLFloat($_POST['original_price'] ?? $_POST['final_price']),
        'discount_type' => $_POST['discount_type'] ?? 'valor',
        'discount_value' => parseBRLFloat($_POST['discount_value'] ?? '0'),
        'observations' => trim($_POST['observations'] ?? '')
    ];
    
    if ($d['payment_other']) {
        $d['payment'][] = $d['payment_other'];
    }
    
    $cliName = trim($_POST['company_name'] ?? '');
    if (!$cliName) $cliName = $_SESSION['budget_client']['client_name'] ?? 'Cliente';
    
    $curr = trim($_POST['pdf_currency'] ?? '');
    if (!$curr) $curr = $_SESSION['budget_client']['currency'] ?? 'BRL';
    
    $service = $_SESSION['budget_client']['service'] ?? '';
    $langFrom = $_SESSION['budget_client']['lang_from'] ?? '';
    $langTo = $_SESSION['budget_client']['lang_to'] ?? '';
    $isRevisao = (mb_stripos($service, 'revis', 0, 'UTF-8') !== false);
    $isInterpretacao = (mb_stripos($service, 'interpret', 0, 'UTF-8') !== false);

    $descontoReais = 0;
    $descontoPct = 0;
    if ($d['discount_value'] > 0) {
        if ($d['discount_type'] === 'percentual') {
            $descontoPct = $d['discount_value'];
            $descontoReais = $d['original_price'] * ($descontoPct / 100);
        } else {
            $descontoReais = $d['discount_value'];
            $descontoPct = ($d['original_price'] > 0) ? ($descontoReais / $d['original_price']) * 100 : 0;
        }
    }
    
    $valorFinal = $d['final_price'];

    class PDF extends TCPDF {
        public function Footer() {
            $this->SetY(-15);
            $this->SetFont('dejavusans', 'I', 8);
            $this->SetTextColor(128);
            $this->Cell(0, 10, 'Gerado via Dash-T101 | ' . date('d/m/Y H:i'), 0, 0, 'C');
        }
    }

    $pdf = new PDF();
    $pdf->SetCreator('Dash-T101');
    $pdf->SetMargins(20, 20, 20);
    $pdf->SetAutoPageBreak(true, 25);
    $pdf->AddPage();

    // Cabeçalho
    $pdf->SetFont('dejavusans', 'B', 24);
    $pdf->SetTextColor(74, 20, 140);
    $pdf->Cell(0, 12, 'Proposta de orçamento', 0, 1, 'C');
    
    $pdf->SetDrawColor(74, 20, 140);
    $pdf->SetLineWidth(0.8);
    $pdf->Line(20, 35, 190, 35);
    
    $pdf->Ln(10);

    $pdf->SetFont('dejavusans', 'B', 11);
    $pdf->SetTextColor(74, 20, 140);
    $pdf->Cell(0, 8, 'Prestador de serviços', 0, 1, 'L');
    
    $pdf->SetFont('dejavusans', '', 11);
    $pdf->SetTextColor(60, 60, 60);
    $pdf->Cell(0, 7, $d['provider'], 0, 1, 'L');
    
    $pdf->Ln(8);

    $pdf->SetFillColor(248, 248, 255);
    $pdf->SetDrawColor(200, 200, 220);
    $pdf->RoundedRect(20, $pdf->GetY(), 170, 35, 3, '1111', 'DF');
    
    $pdf->SetXY(25, $pdf->GetY() + 5);
    $pdf->SetFont('dejavusans', 'B', 11);
    $pdf->SetTextColor(74, 20, 140);
    $pdf->Cell(0, 6, 'Cliente', 0, 1, 'L');
    
    $pdf->SetX(25);
    $pdf->SetFont('dejavusans', 'B', 12);
    $pdf->SetTextColor(40, 40, 40);
    $pdf->Cell(0, 7, $d['company'], 0, 1, 'L');
    
    if ($d['contact']) {
        $pdf->SetX(25);
        $pdf->SetFont('dejavusans', '', 10);
        $pdf->SetTextColor(100, 100, 100);
        $pdf->Cell(0, 6, 'A/C: ' . $d['contact'], 0, 1, 'L');
    }
    
    $pdf->Ln(15);

    $pdf->SetFont('dejavusans', 'B', 11);
    $pdf->SetTextColor(74, 20, 140);
    $pdf->Cell(0, 8, 'Descrição do serviço', 0, 1, 'L');
    
    $pdf->SetFont('dejavusans', '', 11);
    $pdf->SetTextColor(60, 60, 60);
    
    $descText = $d['desc'] ?: '';
    $serviceList = [];
    
    // Processamento de serviços/idiomas individuais na lista
    if ($langFrom || $langTo) {
        $serviceList[] = trim($service . " " . $langFrom . ($langTo ? "-" . $langTo : ""));
    } else {
        $serviceList[] = $service;
    }
    
    foreach ($_SESSION['budget_client']['multi_services'] ?? [] as $ms) {
        $lf = $ms['lang_from'] ?? $ms['langFrom'] ?? '';
        $lt = $ms['lang_to'] ?? $ms['langTo'] ?? '';
        if ($lf || $lt) {
            $serviceList[] = trim($service . " " . $lf . ($lt ? "-" . $lt : ""));
        }
    }

    $serviceList = array_unique($serviceList);

    if ($descText) {
        $descText .= "\n\nServiços incluídos:\n• " . implode("\n• ", $serviceList);
    } else {
        $descText = "Serviços incluídos:\n• " . implode("\n• ", $serviceList);
    }
    
    $pdf->MultiCell(170, 7, $descText, 0, 'L');
    
    $costItems = $_SESSION['budget_costs']['items'] ?? [];
    if (!empty($costItems)) {
        $pdf->Ln(3);
        $pdf->SetFont('dejavusans', '', 10);
        $pdf->SetTextColor(80, 80, 80);
        
        foreach ($costItems as $item) {
            $unidade = $item['unidade'] ?? '';
            $quantidade = $item['quantidade'] ?? 0;
            
            if ($unidade === 'Lauda') {
                $laudaBase = $item['lauda_base'] ?? 'caracteres';
                $porLauda = $item['por_lauda'] ?? 0;
                $totalDoc = $item['total_doc'] ?? 0;
                $incluiEspacos = $item['inclui_espacos'] ?? false;
                
                $espacosText = '';
                if ($laudaBase === 'caracteres') {
                    $espacosText = $incluiEspacos ? ' (com espaços)' : ' (sem espaços)';
                }
                
                $pdf->Cell(0, 6, "• {$quantidade} laudas ({$porLauda} {$laudaBase}{$espacosText}/lauda = {$totalDoc} {$laudaBase} total)", 0, 1, 'L');
            } elseif ($unidade === 'Palavra') {
                $pdf->Cell(0, 6, "• {$quantidade} words", 0, 1, 'L');
            } elseif ($unidade === 'Hora') {
                $pdf->Cell(0, 6, "• {$quantidade} horas", 0, 1, 'L');
            } elseif ($unidade === 'Diária') {
                $pdf->Cell(0, 6, "• {$quantidade} diárias", 0, 1, 'L');
            }
        }
    }
    
    $pdf->Ln(8);

    $pdf->SetFont('dejavusans', 'B', 10);
    $pdf->SetFillColor(74, 20, 140);
    $pdf->SetTextColor(255, 255, 255);
    
    $pdf->Cell(85, 8, 'Validade da proposta', 1, 0, 'C', true);
    $pdf->Cell(85, 8, 'Data de entrega', 1, 1, 'C', true);
    
    $pdf->SetFont('dejavusans', '', 11);
    $pdf->SetTextColor(60, 60, 60);
    $pdf->SetFillColor(255, 255, 255);
    
    $pdf->Cell(85, 10, $d['validity'], 1, 0, 'C');
    $pdf->Cell(85, 10, $d['delivery'], 1, 1, 'C');
    
    $pdf->Ln(8);

    $pdf->SetFont('dejavusans', 'B', 11);
    $pdf->SetTextColor(74, 20, 140);
    $pdf->Cell(0, 8, 'Formas de pagamento', 0, 1, 'L');
    
    $pdf->SetFont('dejavusans', '', 11);
    $pdf->SetTextColor(60, 60, 60);
    $paymentText = !empty($d['payment']) ? implode(' • ', $d['payment']) : 'A combinar';
    $pdf->Cell(0, 7, $paymentText, 0, 1, 'L');
    
    if ($d['pay_date']) {
        $pdf->SetFont('dejavusans', '', 10);
        $pdf->SetTextColor(100, 100, 100);
        $pdf->Cell(0, 6, 'Data de pagamento: ' . $d['pay_date'], 0, 1, 'L');
    }
    
    if ($d['observations']) {
        $pdf->Ln(8);
        $pdf->SetFont('dejavusans', 'B', 11);
        $pdf->SetTextColor(74, 20, 140);
        $pdf->Cell(0, 8, 'Observações', 0, 1, 'L');
        
        $pdf->SetFont('dejavusans', '', 10);
        $pdf->SetTextColor(60, 60, 60);
        $pdf->MultiCell(170, 6, $d['observations'], 0, 'L');
    }
    
    $pdf->Ln(10);

    if ($descontoReais > 0) {
        $pdf->SetFillColor(255, 243, 224);
        $pdf->SetDrawColor(255, 152, 0);
        $pdf->RoundedRect(20, $pdf->GetY(), 170, 25, 3, '1111', 'DF');
        
        $pdf->SetXY(25, $pdf->GetY() + 5);
        $pdf->SetFont('dejavusans', 'B', 11);
        $pdf->SetTextColor(230, 81, 0);
        $pdf->Cell(80, 6, 'Desconto especial', 0, 0, 'L');
        $pdf->SetFont('dejavusans', 'B', 14);
        $pdf->Cell(80, 6, '- ' . $curr . ' ' . number_format($descontoReais, 2, ',', '.'), 0, 1, 'R');
        
        $pdf->SetXY(25, $pdf->GetY() + 2);
        $pdf->SetFont('dejavusans', '', 10);
        $pdf->SetTextColor(180, 100, 0);
        $pdf->Cell(160, 6, '(' . number_format($descontoPct, 1, ',', '.') . '% de desconto)', 0, 1, 'R');
        
        $pdf->Ln(8);
    }

    $pdf->SetFillColor(74, 20, 140);
    $pdf->RoundedRect(20, $pdf->GetY(), 170, 30, 3, '1111', 'F');
    
    $pdf->SetXY(25, $pdf->GetY() + 5);
    $pdf->SetFont('dejavusans', '', 10);
    $pdf->SetTextColor(255, 255, 255);
    $pdf->Cell(160, 6, 'Valor total', 0, 1, 'C');
    
    $pdf->SetX(25);
    $pdf->SetFont('dejavusans', 'B', 20);
    $pdf->SetTextColor(255, 255, 255);
    $pdf->Cell(160, 12, $curr . ' ' . number_format($valorFinal, 2, ',', '.'), 0, 1, 'C');

    $pdf->Output('Orcamento_' . date('Ymd_His') . '.pdf', 'D');
    exit;
}

// ==================== UPLOAD DE CSV ====================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_FILES['csv_files']['name'][0])) {
    header('Content-Type: application/json');
    $results = [];
    $ws = $_SESSION['wc_weights'];

    try {
        foreach ($_FILES['csv_files']['tmp_name'] as $idx => $tmp) {
            if ($_FILES['csv_files']['error'][$idx] !== UPLOAD_ERR_OK) continue;
            $fname = $_FILES['csv_files']['name'][$idx];
            $analysis = processAnalysisCSV($tmp, $fname);

            $wc = 0;
            foreach ($analysis['fuzzyMatches'] as $fm) {
                $w = $ws[$fm['category']] ?? 1.0;
                $wc += $fm['words'] * $w;
            }
            $analysis['weightedWordCount'] = round($wc, 2);
            $_SESSION['analyses'][] = $analysis;
        }
        
        $_SESSION['budget_flow_step'] = max($_SESSION['budget_flow_step'], 4);
        echo json_encode(['success' => true, 'count' => count($_SESSION['analyses'])]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

if (isset($_GET['clear'])) {
    unset($_SESSION['analyses'], $_SESSION['budget_client'], $_SESSION['budget_costs'], $_SESSION['budget_flow_step'], $_SESSION['budget_params'], $_SESSION['wc_weights'], $_SESSION['budget_interpretation_expenses'], $_SESSION['budget_custom_expense_types']);
    header('Location: budget.php');
    exit;
}

$step = $_SESSION['budget_flow_step'] ?? 1;
$bClient = $_SESSION['budget_client'] ?? [
    'client_id' => '', 'client_name' => '', 'company_name' => '', 'currency' => 'BRL',
    'service' => '', 'lang_from' => '', 'lang_to' => '',
    'contact_name' => '', 'client_email' => '', 'client_phone' => '', 'client_address' => ''
];
$bParams = $_SESSION['budget_params'] ?? [
    'markup_pct' => 30.0, 'tax_pct' => 11.5, 'use_markup' => true, 'use_tax' => true, 'skip_weights' => false,
    'pm_value' => 10.0, 'pm_type' => 'percentual', 'use_pm' => true
];

$isRevisao = (mb_stripos($bClient['service'] ?? '', 'revis', 0, 'UTF-8') !== false);
$isInterpretacao = (mb_stripos($bClient['service'] ?? '', 'interpret', 0, 'UTF-8') !== false);
$isRevisaoLayout = $isRevisao || $isInterpretacao;

$clientsJson = json_encode($clientsList);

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
.header-text-container h2 { margin: 0; font-size: 1.8rem; font-weight: 700; }
.header-text-container p { margin: 5px 0 0; opacity: 0.9; }

.video-card {
    background: rgba(30, 41, 59, 0.7); backdrop-filter: blur(12px);
    border: 1px solid rgba(255, 255, 255, 0.1); border-radius: 16px;
    margin-bottom: 25px; transition: transform 0.2s, opacity 0.3s;
    overflow: hidden;
}
.video-card.disabled { opacity: 0.5; pointer-events: none; filter: grayscale(0.8); }
.video-card.completed { border-color: rgba(16, 185, 129, 0.5); }
.video-card.skipped { opacity: 0.4; pointer-events: none; }
.video-card.skipped h2::after { content: 'Ignorado (Revisão/Interpretação)'; font-size: 0.7rem; font-weight: normal; background: #64748b; color: white; padding: 4px 10px; border-radius: 12px; }
.video-card h2 {
    background: rgba(255, 255, 255, 0.03); padding: 20px 25px; margin: 0;
    font-size: 1.25rem; border-bottom: 1px solid rgba(255, 255, 255, 0.05);
    display: flex; justify-content: space-between; align-items: center;
}
.video-card.completed h2::after { content: '\f00c'; font-family: 'Font Awesome 5 Free'; font-weight: 900; color: #10b981; }
.video-card.completed h2 {
    background: linear-gradient(90deg, rgba(16, 185, 129, 0.4), rgba(16, 185, 129, 0.1)) !important;
    border-bottom-color: rgba(16, 185, 129, 0.5) !important;
    color: #fff; text-shadow: 0 1px 2px rgba(0,0,0,0.3);
}

.vision-form-refined { padding: 25px; }
.form-group { margin-bottom: 20px; }
.form-group label { display: block; margin-bottom: 8px; font-weight: 500; color: #cbd5e1; font-size: 0.9rem; }

.input-group { display: flex; gap: 10px; }
.vision-input, .vision-select, textarea {
    width: 100%; padding: 12px 15px;
    background: rgba(15, 23, 42, 0.6);
    border: 1px solid rgba(148, 163, 184, 0.2);
    border-radius: 8px; color: #fff; font-size: 1rem;
    transition: border-color 0.2s;
}
.vision-input:focus, .vision-select:focus { outline: none; border-color: #8b5cf6; background: rgba(15, 23, 42, 0.8); }
.vision-input:disabled, .vision-select:disabled { opacity: 0.5; cursor: not-allowed; background: rgba(15, 23, 42, 0.3); }

.vision-select option, .vision-select optgroup { background: #1e293b; color: #fff; }
.vision-select optgroup { font-weight: bold; color: #94a3b8; background: #0f172a; }

input[type="date"] { color-scheme: dark; }
input[type="date"]::-webkit-calendar-picker-indicator {
    filter: invert(1) brightness(2) !important; cursor: pointer; opacity: 1 !important; width: 20px; height: 20px;
}
input[type="date"]::-webkit-calendar-picker-indicator:hover { filter: invert(1) brightness(2.5) !important; }
input[type="date"] {
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' fill='white' viewBox='0 0 16 16'%3E%3Cpath d='M3.5 0a.5.5 0 0 1 .5.5V1h8V.5a.5.5 0 0 1 1 0V1h1a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H2a2 2 0 0 1-2-2V3a2 2 0 0 1 2-2h1V.5a.5.5 0 0 1 .5-.5zM1 4v10a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V4H1z'/%3E%3C/svg%3E");
    background-repeat: no-repeat; background-position: right 10px center;
}

.btn-delete-contrast { background: #ef4444 !important; color: #fff !important; }
.btn-delete-contrast i { color: #fff !important; }

.markup-tax-container { max-width: 650px; margin-left: auto; margin-right: auto; }
.markup-tax-row { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 20px; }
.markup-tax-item { display: flex; flex-direction: column; gap: 10px; }
.markup-tax-input { display: flex; align-items: center; gap: 8px; }
.markup-tax-input .vision-input { width: 100px; }
.input-suffix { color: #94a3b8; font-size: 0.9rem; }

.discount-type-radio { display: flex; gap: 20px; margin-bottom: 10px; }
.discount-type-radio label {
    display: flex; align-items: center; gap: 8px; cursor: pointer; padding: 8px 15px; border-radius: 8px;
    border: 1px solid rgba(255,255,255,0.1); transition: all 0.2s;
}
.discount-type-radio label:hover { border-color: rgba(139, 92, 246, 0.5); }
.discount-type-radio input[type="radio"] { width: 18px; height: 18px; cursor: pointer; }
.discount-type-radio input[type="radio"]:checked + span { color: #c4b5fd; }
.discount-type-radio label:has(input:checked) { background: rgba(139, 92, 246, 0.2); border-color: rgba(139, 92, 246, 0.5); }

.skip-weights-option { background: rgba(245, 158, 11, 0.1); border: 1px solid rgba(245, 158, 11, 0.3); border-radius: 8px; padding: 15px; margin-bottom: 20px; }
.skip-weights-option label { color: #fbbf24; }

.vision-btn {
    padding: 12px 24px; border-radius: 30px; border: none; cursor: pointer;
    font-weight: 600; font-size: 1rem; display: inline-flex; align-items: center; gap: 8px; transition: all 0.2s;
}
.vision-btn-primary { background: linear-gradient(135deg, #8b5cf6 0%, #7c3aed 100%); color: white; }
.vision-btn-primary:hover { box-shadow: 0 0 15px rgba(139, 92, 246, 0.4); transform: translateY(-1px); }
.vision-btn-secondary { background: rgba(255, 255, 255, 0.1); color: white; }
.vision-btn-secondary:hover { background: rgba(255, 255, 255, 0.2); }
.vision-btn-success { background: linear-gradient(135deg, #10b981 0%, #059669 100%); color: white; }
.vision-btn-warning { background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%); color: white; }
.btn-mini { padding: 0 15px; font-size: 1.2rem; border-radius: 30px; }
.btn-icon { padding: 8px 12px; font-size: 0.9rem; border-radius: 30px; }

.cards-grid-2col { display: grid; grid-template-columns: 1fr 1fr; gap: 25px; }
.form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
.form-row-3 { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 20px; }
.grid-4 { display: grid; grid-template-columns: repeat(4, 1fr); gap: 15px; }
.grid-5 { display: grid; grid-template-columns: repeat(5, 1fr); gap: 15px; }

.analysis-item, .cost-item {
    background: rgba(255, 255, 255, 0.03); padding: 15px; border-radius: 8px; margin-bottom: 10px; display: flex; justify-content: space-between; align-items: center; border: 1px solid rgba(255, 255, 255, 0.05);
}
.vision-table { width: 100%; border-collapse: collapse; }
.vision-table th { text-align: left; padding: 12px; color: #94a3b8; border-bottom: 1px solid rgba(255,255,255,0.1); font-size: 0.9rem; }
.vision-table td { padding: 12px; border-bottom: 1px solid rgba(255,255,255,0.05); }

.vision-modal { display: none; position: fixed; inset: 0; background: rgba(0, 0, 0, 0.8); backdrop-filter: blur(8px); z-index: 9999; align-items: center; justify-content: center; }
.vision-modal.active { display: flex; animation: fadeIn 0.2s; }
.vision-modal-content { background: #1e293b; border: 1px solid rgba(255,255,255,0.1); border-radius: 16px; width: 90%; max-width: 600px; padding: 30px; box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.5); max-height: 90vh; overflow-y: auto; }
.modal-header { display: flex; justify-content: space-between; margin-bottom: 25px; }
.modal-header h3 { margin: 0; font-size: 1.4rem; color: #fff; }
.btn-close { background: none; border: none; color: #64748b; font-size: 1.5rem; cursor: pointer; }

.text-right { text-align: right; }
.text-center { text-align: center; }
.mt-20 { margin-top: 20px; }
.cost-summary { text-align: center; padding: 20px; background: rgba(16, 185, 129, 0.1); border-radius: 12px; margin-top: 20px; }
.final-price { font-size: 2.5rem; font-weight: 800; color: #34d399; display: block; margin: 10px 0; }

.lauda-info-display { background: rgba(139, 92, 246, 0.1); border: 1px solid rgba(139, 92, 246, 0.3); border-radius: 8px; padding: 10px 15px; margin-top: 10px; font-size: 0.9rem; color: #c4b5fd; }
.checkbox-inline { display: flex; align-items: center; gap: 8px; cursor: pointer; }
.checkbox-inline input[type="checkbox"] { width: 18px; height: 18px; cursor: pointer; }
.payment-other-field { display: none; margin-top: 10px; }
.payment-other-field.active { display: block; }
.discount-highlight { background: rgba(245, 158, 11, 0.1); border: 1px solid rgba(245, 158, 11, 0.3); border-radius: 8px; padding: 10px; }

#modalPdf .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; align-items: start; }
#modalPdf .form-group { margin-bottom: 15px; }
#modalPdf .form-group label { display: block; margin-bottom: 8px; font-weight: 500; color: #cbd5e1; font-size: 0.85rem; }
.action-btns { display: flex; gap: 5px; }

/* ========= MODAL DESPESAS DE INTERPRETAÇÃO ========= */
.interp-expenses-card { border-color: rgba(255, 152, 0, 0.3) !important; }
.interp-expenses-card h2 { background: linear-gradient(90deg, rgba(255, 152, 0, 0.2), transparent) !important; }

.expenses-table { width: 100%; border-collapse: collapse; }
.expenses-table th { text-align: left; padding: 10px 8px; font-size: 0.78rem; color: #94a3b8; font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px; border-bottom: 1px solid rgba(255,255,255,0.1); }
.expenses-table td { padding: 8px; vertical-align: middle; }
.expenses-table .vision-input, .expenses-table .vision-select { height: 38px; padding: 0 10px; font-size: 0.85rem; min-width: 90px; }

.expense-row { animation: fadeIn 0.3s; }
.expense-row:hover { background: rgba(255,255,255,0.02); }

.btn-remove-expense { width: 32px; height: 32px; background: rgba(239, 68, 68, 0.1); border: 1px solid rgba(239, 68, 68, 0.3); color: #ef4444; border-radius: 8px; cursor: pointer; display: flex; align-items: center; justify-content: center; transition: 0.2s; }
.btn-remove-expense:hover { background: #ef4444; color: #fff; }

.paid-by-toggle { display: flex; border-radius: 8px; overflow: hidden; border: 1px solid rgba(255,255,255,0.15); }
.paid-by-toggle label { padding: 6px 12px; font-size: 0.78rem; cursor: pointer; color: #94a3b8; background: rgba(0,0,0,0.2); transition: 0.2s; display: flex; align-items: center; white-space: nowrap; margin: 0; }
.paid-by-toggle input { display: none; }
.paid-by-toggle input[value="client"]:checked + label { background: rgba(16, 185, 129, 0.25); color: #6ee7b7; font-weight: 600; }
.paid-by-toggle input[value="interpreter"]:checked + label { background: rgba(245, 158, 11, 0.25); color: #fbbf24; font-weight: 600; }

.expenses-summary-box { background: rgba(0,0,0,0.2); border-radius: 10px; padding: 12px 16px; margin-top: 12px; }
.expenses-summary-row { display: flex; justify-content: space-between; padding: 3px 0; color: #94a3b8; font-size: 0.88rem; }
.expenses-summary-row.total { border-top: 1px solid rgba(255,255,255,0.1); padding-top: 8px; margin-top: 4px; font-weight: 700; color: #fff; }

.btn-interp-expenses { display: none; margin-top: 15px; padding: 12px 20px; font-size: 0.9rem; background: rgba(255, 152, 0, 0.12); border: 1px dashed rgba(255, 152, 0, 0.35); color: #fbbf24; border-radius: 10px; cursor: pointer; transition: 0.2s; width: 100%; text-align: center; }
.btn-interp-expenses.visible { display: flex; align-items: center; justify-content: center; gap: 8px; }
.btn-interp-expenses:hover { background: rgba(255, 152, 0, 0.25); border-style: solid; }
.btn-interp-expenses .exp-badge { background: #f59e0b; color: #000; font-size: 0.7rem; font-weight: 700; padding: 1px 6px; border-radius: 10px; margin-left: 5px; }

.input-with-plus { display: flex; gap: 6px; width: 100%; }
.input-with-plus .vision-select { flex: 1; }
.btn-add-exp-type { width: 38px; height: 38px; flex-shrink: 0; background: rgba(255,255,255,0.08); border: 1px solid rgba(255,255,255,0.15); color: #fff; border-radius: 8px; cursor: pointer; display: flex; align-items: center; justify-content: center; font-size: 1rem; transition: 0.2s; }
.btn-add-exp-type:hover { background: #8b5cf6; border-color: #8b5cf6; }

@keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }

@media (max-width: 768px) {
    .cards-grid-2col { grid-template-columns: 1fr; }
    .form-row { grid-template-columns: 1fr; }
    .form-row-3 { grid-template-columns: 1fr; }
    .grid-4 { grid-template-columns: repeat(2, 1fr); }
    .grid-5 { grid-template-columns: repeat(2, 1fr); }
    .markup-tax-row { grid-template-columns: 1fr; gap: 20px; }
    .discount-type-radio { flex-direction: column; gap: 10px; }
}

.report-nav-buttons {
    display: flex; 
    gap: 15px; 
    align-items: center; 
    margin-bottom: 25px; 
    flex-wrap: wrap;
    width: 100%; /* Garante que o container use toda a largura */
    justify-content: space-between;
}

.report-nav-buttons > a, 
.report-nav-buttons > button,
.report-nav-buttons > div {
    flex: 1; /* Faz com que cada botão cresça igualmente */
    justify-content: center; /* Centraliza o texto/ícone dentro do botão */
    min-width: 200px; /* Evita que fiquem muito pequenos em telas menores antes de quebrar linha */
    white-space: nowrap; /* Impede que o texto quebre dentro do botão */
}

/* Centraliza o botão Adicionar Custo e a área de cálculo */
#fAddCost .text-center, 
#calcArea {
    display: flex !important;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 20px;
    width: 100%;
}

/* Centraliza os inputs de Markup e Impostos */
.markup-tax-container {
    max-width: 650px;
    margin: 20px auto; /* Centraliza o container na horizontal */
    display: flex;
    justify-content: center;
}

/* Estilo para a toggle switch caso não tenha o bootstrap nativo habilitado em tudo */
.form-switch .form-check-input {
    appearance: none;
    width: 40px;
    height: 20px;
    background-color: rgba(255, 255, 255, 0.2);
    border-radius: 20px;
    position: relative;
    outline: none;
    cursor: pointer;
    transition: 0.3s;
}
.form-switch .form-check-input::after {
    content: '';
    position: absolute;
    top: 2px;
    left: 2px;
    width: 16px;
    height: 16px;
    background-color: white;
    border-radius: 50%;
    transition: 0.3s;
}
.form-switch .form-check-input:checked {
    background-color: #4caf50;
}
.form-switch .form-check-input:checked::after {
    left: 22px;
}
</style>

<div class="main-content">
    
    <div class="profile-header-card">
        <div class="header-icon-container"><i class="fas fa-calculator"></i></div>
        <div class="header-text-container">
            <h2>Gerador guiado de orçamentos</h2>
            <p>Importe análises de CAT Tools, calcule custos e gere PDFs profissionais</p>
        </div>
    </div>
    <div class="report-nav-buttons" style="display: flex; gap: 10px; align-items: center; margin-bottom: 25px; flex-wrap: wrap;">
        <a href="index.php" class="vision-btn vision-btn-primary">
            <i class="fas fa-arrow-left"></i>
            <span>Voltar ao Dash-T101</span>
        </a>
        <a href="?clear=1" class="vision-btn vision-btn-primary" onclick="return confirm('Limpar este orçamento e começar um novo?')">
            <i class="fas fa-plus-circle"></i>
            <span>Novo orçamento</span>
        </a>
        <button type="button" class="vision-btn vision-btn-success" onclick="showLoadQuotationModal()">
            <i class="fas fa-folder-open"></i>
            <span>Carregar orçamento</span>
        </button>
        <button type="button" class="vision-btn vision-btn-warning" id="btnSaveQuotation" onclick="saveCurrentQuotation()">
            <i class="fas fa-save"></i>
            <span>Salvar orçamento</span>
        </button>
    </div>    

    <div class="video-card <?= $step >= 2 ? 'completed' : '' ?>" id="cardProject">
        <h2><span><i class="fas fa-user-circle"></i> Dados do orçamento</span></h2>
        <form id="fProject" class="vision-form-refined">
            <div class="form-row" style="align-items: start;">
                
                <div>
                    <div class="form-group">
                        <label>Cliente</label>
                        <div class="input-group">
                            <select name="client_id" id="selClient" class="vision-select">
                                <option value="">Selecione...</option>
                                <?php foreach ($clientsList as $c): 
                                    $displayName = !empty($c['company']) ? $c['company'] : $c['name'];
                                    $contactDisplay = !empty($c['contact_name']) ? $c['contact_name'] : (!empty($c['company']) ? $c['name'] : '');
                                ?>
                                <option value="<?= $c['id'] ?>" 
                                        data-curr="<?= $c['default_currency'] ?>" 
                                        data-company="<?= htmlspecialchars($displayName) ?>"
                                        data-contact="<?= htmlspecialchars($contactDisplay) ?>"
                                        data-email="<?= htmlspecialchars($c['email'] ?? '') ?>"
                                        data-phone="<?= htmlspecialchars($c['phone'] ?? '') ?>"
                                        data-address="<?= htmlspecialchars(implode(', ', array_filter([$c['address_line1'] ?? '', $c['address_line2'] ?? '', $c['address_line3'] ?? '']))) ?>"
                                        <?= ($bClient['client_id'] == $c['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($displayName) ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                            <button type="button" class="vision-btn vision-btn-secondary btn-mini" onclick="openModal('modalClient')">+</button>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label>Serviço</label>
                            <div class="input-group">
                                <select name="service" id="selService" class="vision-select">
                                    <?php foreach ($servicesList as $svc): ?>
                                    <option <?= ($bClient['service'] == $svc) ? 'selected' : '' ?>><?= $svc ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="button" class="vision-btn vision-btn-secondary btn-mini" onclick="openModal('modalService')">+</button>
                            </div>
                        </div>
                        <div class="form-group">
                            <label>Moeda</label>
                            <div class="input-group">
                                <select name="currency" id="selCurrency" class="vision-select">
                                    <?php foreach ($currenciesList as $cur): ?>
                                    <option <?= ($bClient['currency'] == $cur) ? 'selected' : '' ?>><?= $cur ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="button" class="vision-btn vision-btn-secondary btn-mini" onclick="openModal('modalCurrency')">+</button>
                            </div>
                        </div>
                    </div>
                </div>

                <div>
                    <div class="form-row">
                        <div class="form-group">
                            <label>Idioma origem</label>
                            <input type="text" name="lang_from" class="vision-input" value="<?= $bClient['lang_from'] ?>" placeholder="Ex: EN" id="inpLangFrom">
                        </div>
                        <div class="form-group" id="langToGroup">
                            <label>Idioma destino</label>
                            <input type="text" name="lang_to" id="langToInput" class="vision-input" value="<?= $bClient['lang_to'] ?>" placeholder="Ex: EN-US" <?= $isRevisao ? 'disabled' : '' ?>>
                        </div>
                    </div>
                    
                    <div style="background:rgba(139,92,246,0.1); border:1px solid rgba(139,92,246,0.3); border-radius:8px; padding:15px; margin-top:0;">
                        <label style="font-weight:600; margin-bottom:10px; display:block;">Combinações adicionais de idioma/serviço (opcional)</label>
                        <div id="multiServiceContainer">
                            <?php 
                            $msList = $_SESSION['budget_client']['multi_services'] ?? [];
                            foreach($msList as $idx => $ms): 
                                $lf = $ms['lang_from'] ?? $ms['langFrom'] ?? '';
                                $lt = $ms['lang_to'] ?? $ms['langTo'] ?? '';
                            ?>
                            <div class="ms-item" style="background:rgba(255,255,255,0.05); padding:8px 12px; border-radius:6px; margin-bottom:8px; display:flex; justify-content:space-between; align-items:center; border:1px solid rgba(255,255,255,0.1);">
                                <span><?= htmlspecialchars($lf) ?> &rarr; <?= htmlspecialchars($lt) ?></span>
                                <button type="button" class="vision-btn btn-icon btn-delete-contrast" onclick="removeMultiService(<?= $idx ?>)"><i class="fas fa-trash"></i></button>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        
                        <div style="display:grid; grid-template-columns:1fr 1fr auto; gap:10px; align-items:end; margin-top:10px;">
                            <div>
                                <label style="display:block; font-size:0.85rem; margin-bottom:4px; color:#cbd5e1;">Idioma origem</label>
                                <input type="text" id="newMsLangFrom" class="vision-input" placeholder="Ex: EN">
                            </div>
                            <div>
                                <label style="display:block; font-size:0.85rem; margin-bottom:4px; color:#cbd5e1;">Idioma destino</label>
                                <input type="text" id="newMsLangTo" class="vision-input" placeholder="Ex: ES">
                            </div>
                            <button type="button" class="vision-btn vision-btn-secondary" onclick="saveMultiService()" style="padding:8px 15px; height: 42px;">
                                <i class="fas fa-plus"></i> Adicionar
                            </button>
                        </div>
                    </div>
                </div>
                
            </div>

            <div class="text-center mt-20">
                <button type="submit" class="vision-btn vision-btn-primary">Salvar e avançar <i class="fas fa-arrow-right"></i></button>
            </div>
        </form>
    </div>

        <div class="video-card <?= $isRevisaoLayout ? 'skipped' : ($step >= 3 ? 'completed' : ($step < 2 ? 'disabled' : '')) ?>" id="cardWeightsAnalysis">
            <h2><span><i class="fas fa-sliders-h"></i> Configuração de pesos / Análise de CAT Tool</span></h2>
            <div class="vision-form-refined">
                <style>
                    .split-card-container { display: grid; grid-template-columns: 1fr 1fr; gap: 40px; align-items: start; }
                    .weights-section { border-right: 1px solid rgba(255,255,255,0.1); padding-right: 20px; }
                    .cat-tool-section { padding-left: 0; }
                    .section-subtitle { color: #94a3b8; margin-bottom: 15px; font-weight: 600; text-transform: uppercase; letter-spacing: 1px; font-size: 0.85rem; }
                    @media (max-width: 992px) {
                        .split-card-container { grid-template-columns: 1fr; gap: 20px; }
                        .weights-section { border-right: none; padding-right: 0; border-bottom: 1px solid rgba(255,255,255,0.1); padding-bottom: 25px; }
                    }
                </style>

                <div class="split-card-container">
                    <div class="weights-section">
                        <h6 class="section-subtitle"><i class="fas fa-weight-hanging"></i> 1. Configuração de Pesos</h6>
                        <form id="fWeights">
                            <div class="skip-weights-option" style="padding: 12px;">
                                <label class="checkbox-inline">
                                    <input type="checkbox" id="chkSkipWeights" name="skip_weights" <?= ($bParams['skip_weights'] ?? false) ? 'checked' : '' ?>>
                                    <span>Não usar pesos (cobrar 100% nas palavras)</span>
                                </label>
                                <p style="color:#94a3b8; font-size:0.75rem; margin-top:5px; margin-bottom:0;">
                                    Marque para calcular sobre o total de palavras sem análise.
                                </p>
                            </div>
                            
                            <div id="weightsFieldset">
                                <div class="grid-4" style="grid-template-columns: repeat(2, 1fr);">
                                    <?php 
                                    $validWeights = ['Repetition', '101%', '100%', '95-99%', '85-94%', '75-84%', '50-74%', 'No Match'];
                                    foreach ($validWeights as $k): 
                                        if (!isset($_SESSION['wc_weights'][$k])) continue;
                                        $v = $_SESSION['wc_weights'][$k];
                                        $id = 'w_' . str_replace(['%',' ','-'], '_', $k); ?>
                                    <div class="form-group" style="margin-bottom: 10px;">
                                        <label style="font-size: 0.8rem;"><?= $k ?></label>
                                        <input type="text" name="<?= $id ?>" class="vision-input text-center weights-input" value="<?= $v ?>" style="padding: 8px;">
                                    </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <div class="text-center mt-20">
                                <button type="submit" class="vision-btn vision-btn-primary" style="width: 100%; justify-content: center;">
                                    <span id="weightsSubmitText">Atualizar pesos</span> <i class="fas fa-check"></i>
                                </button>
                            </div>
                        </form>
                    </div>

                    <div class="cat-tool-section" id="catToolSection" style="transition: opacity 0.3s;">
                        <h6 class="section-subtitle"><i class="fas fa-file-csv"></i> 2. Arquivos da CAT Tool</h6>
                        <form id="fUpload">
                            <div id="dropZone" style="background:rgba(255,255,255,0.05); border:2px dashed rgba(255,255,255,0.1); border-radius:10px; padding:25px 15px; text-align:center; transition: all 0.3s ease;">
                                <i class="fas fa-cloud-upload-alt" style="font-size:2rem; color:#94a3b8; margin-bottom:10px;"></i>
                                <p style="font-size: 0.9rem; margin-bottom: 15px;">Arraste arquivos CSV ou clique para selecionar</p>
                                <input type="file" name="csv_files[]" multiple accept=".csv,.txt" id="fileInput" style="display:none;" onchange="document.getElementById('fUpload').dispatchEvent(new Event('submit'))">
                                <button type="button" class="vision-btn vision-btn-secondary btn-mini" onclick="document.getElementById('fileInput').click()" style="padding: 8px 15px; font-size: 0.85rem;">Selecionar arquivos</button>
                            </div>
                        </form>

                        <?php if (!empty($_SESSION['analyses'])): ?>
                        <div class="mt-20">
                            <?php foreach ($_SESSION['analyses'] as $idx => $a): ?>
                            <div class="analysis-item" style="padding: 10px;">
                                <div>
                                    <strong style="color:#c4b5fd; font-size: 0.9rem;"><?= $a['fileName'] ?></strong>
                                    <div style="font-size:0.8rem; color:#94a3b8;">
                                        <?= number_format($a['totalWords']) ?> palavras | 
                                        <span style="color:#fff;"><?= number_format($a['weightedWordCount']) ?> pond.</span>
                                    </div>
                                </div>
                                <button class="vision-btn btn-close" onclick="removeItem('analysis', <?= $idx ?>)" style="font-size: 1.2rem;"><i class="fas fa-times"></i></button>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

    <div class="video-card <?= ($isRevisaoLayout && $step >= 2) || $step >= 4 ? '' : ($step < 4 && !$isRevisaoLayout ? 'disabled' : '') ?>" id="cardCosts">
        <h2><span><i class="fas fa-coins"></i> Composição dos custos</span></h2>
        <div class="vision-form-refined">
            <table class="vision-table">
                <thead>
                    <tr>
                        <?php if ($isRevisaoLayout): ?>
                        <th>Unidade</th>
                        <th><?= $isInterpretacao ? 'Quantidade de diárias ou horas' : 'Quantidade' ?></th>
                        <?php else: ?>
                        <?php $skipW = ($bParams['skip_weights'] ?? false); ?>
                        <th><?= $skipW ? 'Descrição do Serviço' : 'Serviço / Par de Trabalho' ?></th>
                        <?php endif; ?>
                        
                        <th><?= $isInterpretacao ? 'Fornecedor / Responsável' : 'Fornecedor' ?></th>
                        <th>Valor unitário</th>
                        
                        <?php if ($isRevisaoLayout): ?>
                        <th>Valor total</th>
                        <?php endif; ?>
                        
                        <th>Ações</th>
                    </tr>
                </thead>
                <tbody>
                    <?php 
                    $hasCosts = !empty($_SESSION['budget_costs']['items']);
                    $validExpenses = array_filter($_SESSION['budget_interpretation_expenses'] ?? [], function($e) { return $e['amount'] > 0; });
                    $hasExpenses = $isInterpretacao && !empty($validExpenses);
                    
                    if (!$hasCosts && !$hasExpenses): 
                    ?>
                    <tr><td colspan="<?= $isRevisaoLayout ? 6 : 4 ?>" class="text-center" style="padding:20px; color:#64748b;">Nenhum custo adicionado.</td></tr>
                    <?php else: ?>
                        <?php foreach ($_SESSION['budget_costs']['items'] as $idx => $c): ?>
                        <tr>
                            <?php if ($isRevisaoLayout): ?>
                            <td>
                                <strong><?= $c['unidade'] ?? ($isInterpretacao ? 'Diária' : 'Palavra') ?></strong>
                                <?php if (($c['unidade'] ?? '') === 'Lauda'): ?>
                                <small style="display:block; color:#94a3b8; font-size:0.75rem;">
                                    (<?= $c['por_lauda'] ?? 0 ?> <?= ($c['lauda_base'] ?? 'caracteres') === 'caracteres' ? 'caract.' : 'palavras' ?>/lauda<?php if (($c['lauda_base'] ?? '') === 'caracteres'): ?><?= ($c['inclui_espacos'] ?? false) ? ', c/ espaços' : ', s/ espaços' ?><?php endif; ?>)
                                </small>
                                <?php endif; ?>
                                <div style="font-size: 0.8rem; color: #cbd5e1; margin-top: 4px;"><i class="fas fa-language"></i> <?= htmlspecialchars($c['service'] ?? 'Geral') ?></div>
                            </td>
                            <td><?= number_format($c['quantidade'] ?? 1, 0, ',', '.') ?></td>
                            <?php else: ?>
                            <td><?= $c['service'] ?></td>
                            <?php endif; ?>
                            
                            <td><?= $c['provider_name'] ?></td>
                            <td><?= number_format($c['unit_cost'], 2, ',', '.') ?></td>
                            
                            <?php if ($isRevisaoLayout): ?>
                            <?php $linhaTotal = ($c['quantidade'] ?? 1) * $c['unit_cost']; ?>
                            <td><strong><?= number_format($linhaTotal, 2, ',', '.') ?></strong></td>
                            <?php endif; ?>
                            
                            <td class="action-btns">
                                <button onclick="editCost(<?= $idx ?>, <?= htmlspecialchars(json_encode($c)) ?>)" class="vision-btn btn-icon vision-btn-warning" title="Editar">
                                    <i class="fas fa-edit"></i>
                                </button>
                                <button onclick="removeItem('cost', <?= $idx ?>)" class="vision-btn btn-icon btn-delete-contrast" title="Remover">
                                    <i class="fas fa-trash"></i>
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        
                        <?php 
                        if ($hasExpenses): 
                            $expTypesMap = ['travel' => 'Viagem', 'accommodation' => 'Hospedagem', 'food' => 'Alimentação', 'equipment' => 'Equipamento'];
                            $customTypesMap = $_SESSION['budget_custom_expense_types'] ?? [];
                            
                            foreach ($_SESSION['budget_interpretation_expenses'] as $expIdx => $exp):
                                if ($exp['amount'] <= 0) continue;
                                
                                $tKey = $exp['type'];
                                $tLabel = $expTypesMap[$tKey] ?? $tKey;
                                if (strpos($tKey, 'custom_') === 0) {
                                    $cIdx = (int)str_replace('custom_', '', $tKey) - 1;
                                    if (isset($customTypesMap[$cIdx])) $tLabel = $customTypesMap[$cIdx];
                                }
                                
                                $desc = !empty($exp['description']) ? $exp['description'] : '';
                                $isClient = ($exp['paid_by'] === 'client');
                                $respText = $isClient ? 'Cliente (Faturado)' : 'Intérprete (Controle)';
                                $respColor = $isClient ? '#6ee7b7' : '#fbbf24';
                        ?>
                        <tr style="background: rgba(255, 255, 255, 0.02); border-left: 3px solid <?= $respColor ?>;">
                            <td>
                                <strong style="color: <?= $respColor ?>;"><i class="fas fa-receipt"></i> <?= htmlspecialchars($tLabel) ?></strong>
                                <?php if ($desc): ?>
                                <small style="display:block; color:#94a3b8; font-size:0.75rem;"><?= htmlspecialchars($desc) ?></small>
                                <?php endif; ?>
                            </td>
                            <td>1</td>
                            <td><span style="color: <?= $respColor ?>; font-weight: 500; font-size: 0.85rem; padding: 2px 8px; background: rgba(0,0,0,0.2); border-radius: 10px;"><?= $respText ?></span></td>
                            <td><?= number_format($exp['amount'], 2, ',', '.') ?></td>
                            <td><strong><?= number_format($exp['amount'], 2, ',', '.') ?></strong></td>
                            <td class="action-btns">
                                <button onclick="openModal('modalInterpExpenses')" class="vision-btn btn-icon vision-btn-secondary" title="Gerenciar Despesas" style="color: #fbbf24; border-color: rgba(251, 191, 36, 0.3);">
                                    <i class="fas fa-external-link-alt"></i>
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; endif; ?>
                        
                    <?php endif; ?>
                </tbody>
            </table>

            <?php 
            $interpExpenses = $_SESSION['budget_interpretation_expenses'] ?? [];
            $interpExpCount = count(array_filter($interpExpenses, function($e) { return $e['amount'] > 0; }));
            ?>
            <button type="button" id="btnInterpExpenses" class="btn-interp-expenses <?= $isInterpretacao ? 'visible' : '' ?>" onclick="openModal('modalInterpExpenses')">
                <i class="fas fa-receipt"></i> Incluir despesas da interpretação
                <?php if ($interpExpCount > 0): ?><span class="exp-badge"><?= $interpExpCount ?></span><?php endif; ?>
            </button>

            <form id="fAddCost" class="mt-20" style="background:rgba(0,0,0,0.2); padding:20px; border-radius:10px;">
                <input type="hidden" name="edit_index" id="editIndex" value="-1">
                <input type="hidden" name="providers_data" id="providers_data_input">
                
                <?php if ($isRevisaoLayout): ?>
                <div class="grid-5" style="align-items:end;">
                    <div class="form-group">
                    <label>Serviço / Par de Trabalho</label>
                    <select name="cost_service" class="vision-select">
                    <option value="<?= htmlspecialchars($_SESSION['budget_client']['service'] ?? 'Serviço') ?>"><?= htmlspecialchars($_SESSION['budget_client']['service'] ?? 'Geral') ?></option>
                    <?php
                    $mServices = $_SESSION['budget_client']['multi_services'] ?? [];
                    $baseService = $_SESSION['budget_client']['service'] ?? '';
                    
                    // Incluir também o par primário (se existir e não for "Geral")
                    $lf = $_SESSION['budget_client']['lang_from'] ?? '';
                    $lt = $_SESSION['budget_client']['lang_to'] ?? '';
                    if ($lf || $lt) {
                        $combo = $baseService . ' (' . $lf . ($lt ? ' -> ' . $lt : '') . ')';
                        echo "<option value=\"" . htmlspecialchars($combo) . "\">" . htmlspecialchars($combo) . "</option>";
                    }
                    
                    // Incluir pares múltiplos
                    foreach ($mServices as $ms) {
                        $lf = $ms['lang_from'] ?? $ms['langFrom'] ?? '';
                        $lt = $ms['lang_to'] ?? $ms['langTo'] ?? '';
                        if (!empty($lf) || !empty($lt)) {
                            $combo = $baseService . ' (' . $lf . ($lt ? ' -> ' . $lt : '') . ')';
                            echo "<option value=\"" . htmlspecialchars($combo) . "\">" . htmlspecialchars($combo) . "</option>";
                        }
                    }
                    ?>
                    </select>
                    </div>
                    <div class="form-group">
                        <label>Unidade</label>
                        <select name="unidade" id="selUnidade" class="vision-select">
                            <?php if ($isInterpretacao): ?>
                            <option value="Diária" selected>Diária</option>
                            <option value="Hora">Hora</option>
                            <option value="Projeto">Projeto</option>
                            <?php else: ?>
                            <option value="Lauda">Lauda</option>
                            <option value="Palavra">Palavra</option>
                            <option value="Hora">Hora</option>
                            <?php endif; ?>
                        </select>
                    </div>
                    <div class="form-group" id="qtdGroup">
                        <label><?= $isInterpretacao ? 'Quantidade de diárias ou horas' : 'Quantidade' ?></label>
                        <input type="text" name="quantidade" id="inpQuantidade" class="vision-input" placeholder="0">
                    </div>
                    <div class="form-group">
                        <label>Fornecedor</label>
                        <div class="input-group">
                            <select name="provider_id" id="selProviderRev" class="vision-select provider-select">
                                <option value="interno" data-service="">Interno</option>
                                <option value="outro" data-service="">Outro</option>
                                <optgroup label="Freelancers">
                                    <?php foreach ($providersList as $p): ?>
                                    <option value="<?= $p['id'] ?>" data-service="<?= htmlspecialchars($p['service'] ?? '') ?>" data-rate="<?= htmlspecialchars($p['rate'] ?? '0.00') ?>"><?= $p['name'] ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            </select>
                            <button type="button" class="vision-btn vision-btn-secondary btn-mini" onclick="openModal('modalProvider')">+</button>
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Tarefa</label>
                        <input type="text" name="provider_service" class="vision-input form-control provider-task-input" placeholder="Ex: Tradução, Revisão...">
                        <select class="vision-select form-control provider-task-select" style="display:none;" disabled>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Valor unitário</label>
                        <div class="input-group">
                            <input type="text" name="cost_value" id="inpCostValue" class="vision-input provider-rate-input" placeholder="0,00">
                            <select name="provider_price_type" class="vision-select" style="max-width: 80px;">
                                <option value="currency">R$</option>
                                <option value="percent">%</option>
                            </select>
                        </div>
                    </div>
                </div>
                
                <input type="hidden" name="lauda_base" id="hiddenLaudaBase" value="caracteres">
                <input type="hidden" name="por_lauda" id="hiddenPorLauda" value="1800">
                <input type="hidden" name="total_doc" id="hiddenTotalDoc" value="0">
                <input type="hidden" name="inclui_espacos" id="hiddenIncluiEspacos" value="0">
                
                <div id="laudaInfoDisplay" class="lauda-info-display" style="display:none;">
                    <i class="fas fa-info-circle"></i>
                    <span id="laudaInfoText">Configure a lauda clicando no campo de quantidade</span>
                </div>

                <div class="text-center mt-20">
                    <button type="button" id="btnCancelEdit" class="vision-btn vision-btn-secondary" style="display:none; margin-right:10px;" onclick="cancelEdit()">
                        Cancelar
                    </button>
                    <button type="submit" id="btnSubmitCost" class="vision-btn vision-btn-success">
                        <i class="fas fa-plus"></i> <span id="btnSubmitText">Adicionar custo</span>
                    </button>
                </div>

                <?php else: ?>
                <?php $skipW = ($bParams['skip_weights'] ?? false); ?>
                <div class="form-row-3" style="align-items:end; margin-bottom:15px;">
                    <div class="form-group">
                        <label>Fornecedor</label>
                        <div class="input-group">
                            <select name="provider_id" id="selProviderNorm" class="vision-select provider-select">
                                <option value="interno" data-service="">Interno</option>
                                <option value="outro" data-service="">Outro</option>
                                <optgroup label="Freelancers">
                                    <?php foreach ($providersList as $p): ?>
                                    <option value="<?= $p['id'] ?>" data-service="<?= htmlspecialchars($p['service'] ?? '') ?>" data-rate="<?= htmlspecialchars($p['rate'] ?? '0.00') ?>"><?= $p['name'] ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            </select>
                            <button type="button" class="vision-btn vision-btn-secondary btn-mini" onclick="openModal('modalProvider')">+</button>
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Tarefa</label>
                        <input type="text" name="provider_service" class="vision-input form-control provider-task-input" placeholder="Ex: Tradução, Revisão...">
                        <select class="vision-select form-control provider-task-select" style="display:none;" disabled>
                        </select>
                    </div>
                    <?php if ($skipW): ?>
                    <div class="form-group">
                        <label class="form-label">Detalhamento do serviço</label>
                        <input type="text" name="custom_service_desc" class="vision-input form-control" placeholder="Ex: livro, manual, roteiro…">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Quantidade</label>
                        <input type="number" step="0.01" name="custom_service_qty" id="inpTotalPalavras" class="vision-input form-control" placeholder="0">
                    </div>
                    <?php else: ?>
                    <div class="form-group">
                        <label>Serviço / Par de Trabalho</label>
                        <select name="cost_service" id="selCostService" class="vision-select">
                            <?php foreach ($servicesList as $s): ?><option><?= $s ?></option><?php endforeach; ?>
                            <?php
                            $mServices = $_SESSION['budget_client']['multi_services'] ?? [];
                            $baseService = $_SESSION['budget_client']['service'] ?? '';
                            
                            $lf = $_SESSION['budget_client']['lang_from'] ?? '';
                            $lt = $_SESSION['budget_client']['lang_to'] ?? '';
                            if ($lf || $lt) {
                                $combo = $baseService . ' (' . $lf . ($lt ? ' -> ' . $lt : '') . ')';
                                echo "<option value=\"" . htmlspecialchars($combo) . "\">" . htmlspecialchars($combo) . "</option>";
                            }

                            foreach ($mServices as $ms) {
                                $lf = $ms['lang_from'] ?? $ms['langFrom'] ?? '';
                                $lt = $ms['lang_to'] ?? $ms['langTo'] ?? '';
                                if (!empty($lf) || !empty($lt)) {
                                    $combo = $baseService . ' (' . $lf . ($lt ? ' -> ' . $lt : '') . ')';
                                    echo "<option value=\"" . htmlspecialchars($combo) . "\">" . htmlspecialchars($combo) . "</option>";
                                }
                            }
                            ?>
                        </select>
                    </div>
                    <?php endif; ?>
                    <div class="form-group">
                        <label>Valor unitário</label>
                        <div class="input-group">
                            <input type="text" name="cost_value" id="inpCostValue" class="vision-input provider-rate-input" placeholder="0,00">
                            <select name="provider_price_type" class="vision-select" style="max-width: 80px;">
                                <option value="currency">R$</option>
                                <option value="percent">%</option>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="text-center">
                    <button type="button" id="btnCancelEdit" class="vision-btn vision-btn-secondary" style="display:none; margin-right:10px;" onclick="cancelEdit()">
                        Cancelar
                    </button>
                    <button type="submit" id="btnSubmitCost" class="vision-btn vision-btn-success">
                        <i class="fas fa-plus"></i> <span id="btnSubmitText">Adicionar custo</span>
                    </button>
                </div>
                <?php endif; ?>
            </form>

            <div class="video-card" style="margin-top:20px;">
                <h2><span><i class="fas fa-sticky-note"></i> Observações</span></h2>
                <div class="vision-form-refined">
                    <p style="font-size: 0.85em; color: #cbd5e1; margin-bottom: 15px;">Este texto será exibido na fatura final, caso gerada a partir deste orçamento.</p>
                    <div class="form-group">
                        <textarea name="notes" id="notes" rows="3" class="vision-input" placeholder="Ex: Condições de pagamento, prazos de entrega específicos, ou dados bancários..."><?php echo htmlspecialchars($quota['notes'] ?? ''); ?></textarea>
                    </div>
                </div>
            </div>
            
            <div class="markup-tax-container mt-20">
                <div class="markup-tax-row">
                    <div class="markup-tax-item">
                        <label class="checkbox-inline">
                            <input type="checkbox" id="chkUsePm" <?= ($bParams['use_pm'] ?? true) ? 'checked' : '' ?>>
                            <span>Gerenciamento</span>
                        </label>
                        <div class="markup-tax-input">
                            <select id="selPmType" class="vision-select" style="width:65px; padding:12px 5px;" <?= ($bParams['use_pm'] ?? true) ? '' : 'disabled' ?>>
                                <option value="percentual" <?= (($bParams['pm_type'] ?? 'percentual') === 'percentual') ? 'selected' : '' ?>>%</option>
                                <option value="valor" <?= (($bParams['pm_type'] ?? 'percentual') === 'valor') ? 'selected' : '' ?>>$</option>
                            </select>
                            <input type="text" id="inPmValue" value="<?= number_format($bParams['pm_value'] ?? 10.0, 2, ',', '') ?>" class="vision-input text-center" <?= ($bParams['use_pm'] ?? true) ? '' : 'disabled' ?> style="width: 80px;">
                        </div>
                    </div>

                    <div class="markup-tax-item">
                        <label class="checkbox-inline">
                            <input type="checkbox" id="chkUseMarkup" <?= ($bParams['use_markup'] ?? true) ? 'checked' : '' ?>>
                            <span>Incluir markup</span>
                        </label>
                        <div class="markup-tax-input">
                            <input type="text" id="inMarkup" value="<?= $bParams['markup_pct'] ?>" class="vision-input text-center" <?= ($bParams['use_markup'] ?? true) ? '' : 'disabled' ?>>
                            <span class="input-suffix">%</span>
                        </div>
                    </div>

                    <div class="markup-tax-item">
                        <label class="checkbox-inline">
                            <input type="checkbox" id="chkUseTax" <?= ($bParams['use_tax'] ?? true) ? 'checked' : '' ?>>
                            <span>Incluir impostos</span>
                        </label>
                        <div class="markup-tax-input">
                            <input type="text" id="inTax" value="<?= $bParams['tax_pct'] ?>" class="vision-input text-center" <?= ($bParams['use_tax'] ?? true) ? '' : 'disabled' ?>>
                            <span class="input-suffix">%</span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="text-center mt-20" id="calcArea" style="display:<?= empty($_SESSION['budget_costs']['items']) ? 'none' : 'block' ?>;">
                <button id="btnCalc" class="vision-btn vision-btn-primary" style="font-size:1.1rem; padding:15px 30px; margin-bottom: 10px;">
                    <i class="fas fa-calculator"></i> Calcular orçamento
                </button>
                
                <div style="display: flex; gap: 15px; justify-content: center; align-items: center; flex-wrap: wrap; width: 100%;">
                    
                    <input type="checkbox" id="chkApproved" name="is_approved" style="display: none;">
                    
                    <div class="mt-4 text-center">
                        <button type="button" id="btnApprove" class="btn btn-success rounded-pill px-4 py-2 shadow-sm fw-bold vision-btn" style="background: #4caf50; border: none; color: white; font-size: 1.1rem;">
                            <i class="fas fa-check-circle me-2"></i> Aprovar Orçamento
                        </button>
                        
                        <button type="button" id="btnGenerateProject" class="btn btn-success rounded-pill px-4 py-2 shadow-sm fw-bold vision-btn" style="background: #059669; display: none; font-size: 1.1rem; border: none; color: white; margin-left: 10px;">
                            <i class="fas fa-rocket me-2"></i> Gerar Projeto
                        </button>
                    </div>
            
                    <button type="button" class="vision-btn vision-btn-warning mt-4" id="btnSaveQuotation2" onclick="saveCurrentQuotation()">
                        <i class="fas fa-save"></i>
                        <span>Salvar orçamento</span>
                    </button>
                </div>
            </div>
            

            <div id="resSummary" style="display:none;" class="cost-summary fade-in">
                <span style="font-size:0.9rem; color:#cbd5e1; text-transform:uppercase; letter-spacing:1px;">Preço final sugerido</span>
                <span id="txtFinalPrice" class="final-price">R$ 0,00</span>
                <div style="display:flex; justify-content:center; gap:20px; color:#94a3b8; font-size:0.9rem; margin-bottom:20px;">
                    <span>Base: <b id="txtSub"></b></span>
                    <span>Impostos: <b id="txtTax"></b></span>
                </div>
                <button id="btnOpenPdf" class="vision-btn vision-btn-success" style="font-size:1.1rem;">
                    <i class="fas fa-file-pdf"></i> Gerar PDF
                </button>
            </div>
        </div>
    </div>
</div>

<div id="modalClient" class="vision-modal">
    <div class="vision-modal-content">
        <div class="modal-header"><h3>Novo cliente</h3><button class="btn-close" onclick="closeModal('modalClient')">&times;</button></div>
        <form id="fAddClient">
            <div class="form-group"><label>Nome da empresa</label><input type="text" name="new_client_name" class="vision-input" required></div>
            <div class="form-group"><label>Moeda padrão</label>
                <select name="new_client_currency" class="vision-select">
                    <option>BRL</option><option>USD</option><option>EUR</option>
                </select>
            </div>
            <div class="text-right"><button class="vision-btn vision-btn-primary">Cadastrar</button></div>
        </form>
    </div>
</div>

<div id="modalService" class="vision-modal">
    <div class="vision-modal-content">
        <div class="modal-header"><h3>Novo serviço</h3><button class="btn-close" onclick="closeModal('modalService')">&times;</button></div>
        <form id="fAddService">
            <div class="form-group"><label>Nome do serviço</label><input type="text" name="new_service_name" class="vision-input" placeholder="Ex: Interpretação" required></div>
            <div class="text-right"><button class="vision-btn vision-btn-primary">Salvar</button></div>
        </form>
    </div>
</div>

<div id="modalProvider" class="vision-modal">
    <div class="vision-modal-content" style="max-width:400px;">
        <div class="modal-header"><h3>Adicionar Novo Fornecedor</h3><button class="btn-close" onclick="closeModal('modalProvider')">&times;</button></div>
        <form id="newProviderForm">
            <div class="form-group">
                <input type="text" id="prov_name" name="name" class="vision-input" placeholder="Nome do Fornecedor" required>
            </div>
            
            <div class="form-group">
                <select id="prov_service" name="service" class="vision-select" required>
                    <option value="">Selecione a Tarefa</option>
                    <?php foreach($default_services as $svc): ?>
                        <option value="<?= $svc ?>"><?= $svc ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <select id="prov_source_lang" name="source_lang" class="vision-select">
                    <option value="">Idioma de Origem</option>
                    <?php foreach($default_languages as $lang): ?>
                        <option value="<?= $lang ?>"><?= $lang ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <select id="prov_target_lang" name="target_lang" class="vision-select">
                    <option value="">Idioma de Destino</option>
                    <?php foreach($default_languages as $lang): ?>
                        <option value="<?= $lang ?>"><?= $lang ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <select id="prov_unit" name="unit" class="vision-select" required>
                    <option value="">Unidade de Cobrança</option>
                    <?php foreach($default_units as $unit): ?>
                        <option value="<?= $unit ?>"><?= $unit ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <select id="prov_currency" name="currency" class="vision-select">
                    <?php foreach($default_currencies as $cur): ?>
                        <option value="<?= $cur ?>"><?= $cur ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <input type="number" step="0.01" id="prov_rate" name="rate" class="vision-input" placeholder="Valor Unitário" required>
            </div>

            <div class="text-right mt-20">
                <button type="button" class="vision-btn vision-btn-secondary" onclick="closeModal('modalProvider')">Cancelar</button>
                <button type="button" id="btnSaveProvider" class="vision-btn vision-btn-primary">Salvar Fornecedor</button>
            </div>
        </form>
    </div>
</div>

<div id="modalCurrency" class="vision-modal">
    <div class="vision-modal-content">
        <div class="modal-header"><h3>Nova moeda</h3><button class="btn-close" onclick="closeModal('modalCurrency')">&times;</button></div>
        <form id="fAddCurrency">
            <div class="form-group"><label>Código (3 letras)</label><input type="text" name="new_currency_code" class="vision-input" placeholder="Ex: GBP" maxlength="3" required style="text-transform:uppercase;"></div>
            <div class="text-right"><button class="vision-btn vision-btn-primary">Adicionar</button></div>
        </form>
    </div>
</div>

<div id="modalLoadQuotation" class="vision-modal">
    <div class="vision-modal-content">
        <div class="modal-header"><h3>Carregar orçamento salvo</h3><button class="btn-close" onclick="closeModal('modalLoadQuotation')">&times;</button></div>
        <div id="quotationsList" style="max-height:400px; overflow-y:auto;">
            <p style="text-align:center; color:#94a3b8; padding:20px;">Carregando...</p>
        </div>
    </div>
</div>

<div id="modalLauda" class="vision-modal">
    <div class="vision-modal-content">
        <div class="modal-header">
            <h3><i class="fas fa-file-alt"></i> Configurar lauda</h3>
            <button class="btn-close" onclick="closeModal('modalLauda')">&times;</button>
        </div>
        <form id="fLauda">
            <div class="form-group">
                <label>Critério da lauda</label>
                <select name="lauda_base" id="modalLaudaBase" class="vision-select">
                    <option value="caracteres">Caracteres por lauda</option>
                    <option value="palavras">Palavras por lauda</option>
                </select>
            </div>
            
            <div id="espacosGroup" class="form-group">
                <label class="checkbox-inline">
                    <input type="checkbox" name="inclui_espacos" id="modalIncluiEspacos">
                    <span>Contagem inclui espaços</span>
                </label>
            </div>
            
            <div class="form-row">
                <div class="form-group">
                    <label id="lblModalPorLauda">Caracteres por lauda</label>
                    <input type="text" name="por_lauda" id="modalPorLauda" class="vision-input" value="1800" placeholder="1800">
                </div>
                <div class="form-group">
                    <label id="lblModalTotalDoc">Total de caracteres do documento</label>
                    <input type="text" name="total_doc" id="modalTotalDoc" class="vision-input" placeholder="0">
                </div>
            </div>
            <div class="form-group" style="background:rgba(139,92,246,0.1); padding:15px; border-radius:8px; text-align:center;">
                <label style="margin-bottom:5px;">Laudas calculadas</label>
                <div id="modalLaudasCalc" style="font-size:2rem; font-weight:bold; color:#c4b5fd;">0</div>
            </div>
            <div class="text-right mt-20">
                <button type="button" class="vision-btn vision-btn-secondary" onclick="closeModal('modalLauda')">Cancelar</button>
                <button type="submit" class="vision-btn vision-btn-primary">Confirmar</button>
            </div>
        </form>
    </div>
</div>

<div id="modalPdf" class="vision-modal">
    <div class="vision-modal-content">
        <div class="modal-header"><h3><i class="fas fa-file-pdf"></i> Gerar PDF</h3><button class="btn-close" onclick="closeModal('modalPdf')">&times;</button></div>
        <form action="" method="POST" target="_blank">
            <input type="hidden" name="action" value="generate_pdf">
            <input type="hidden" name="pdf_currency" id="inpPdfCurrency" value="">
            
            <div class="form-group">
                <label>Prestador/Empresa emissora</label>
                <input type="text" name="provider_name" id="inpProviderName" class="vision-input" value="<?= htmlspecialchars($currentUserName) ?>">
            </div>
            
            <div class="form-row">
                <div class="form-group">
                    <label>Cliente (empresa solicitante)</label>
                    <input type="text" name="company_name" id="inpCompanyName" class="vision-input" value="">
                </div>
                <div class="form-group">
                    <label>Aos cuidados de</label>
                    <input type="text" name="contact_name" id="inpContactName" class="vision-input">
                </div>
            </div>
            
            <div class="form-group">
                <label>Descrição dos serviços</label>
                <textarea name="service_description" id="inpServiceDesc" class="vision-input" rows="2" placeholder="Ex: Revisão de documento técnico..."></textarea>
            </div>
            
            <div class="form-row">
                <div class="form-group">
                    <label>Validade da proposta</label>
                    <input type="date" name="validity_date" id="inpValidityDate" class="vision-input">
                </div>
                <div class="form-group">
                    <label>Data de entrega</label>
                    <input type="date" name="delivery_date" id="inpDeliveryDate" class="vision-input">
                </div>
            </div>

            <div class="form-group">
                <label>Formas de pagamento</label>
                <div style="display:grid; grid-template-columns:1fr 1fr 1fr; gap:10px;">
                    <label class="checkbox-inline"><input type="checkbox" name="payment_methods[]" value="PIX"> PIX</label>
                    <label class="checkbox-inline"><input type="checkbox" name="payment_methods[]" value="Boleto"> Boleto</label>
                    <label class="checkbox-inline"><input type="checkbox" name="payment_methods[]" value="Transf. Bancária"> Transferência</label>
                    <label class="checkbox-inline"><input type="checkbox" name="payment_methods[]" value="PayPal"> PayPal</label>
                    <label class="checkbox-inline"><input type="checkbox" name="payment_methods[]" value="Cartão de crédito"> Cartão</label>
                    <label class="checkbox-inline"><input type="checkbox" id="chkPaymentOther" onchange="togglePaymentOther()"> Outros</label>
                </div>
                <div id="paymentOtherField" class="payment-other-field">
                    <input type="text" name="payment_other" id="inpPaymentOther" class="vision-input" placeholder="Descreva outra forma de pagamento...">
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label>Data de pagamento</label>
                    <input type="date" name="payment_date" id="inpPaymentDate" class="vision-input">
                </div>
                <div class="form-group">
                    <label class="form-label">Acréscimo / Desconto</label>
                    <div class="input-group">
                        <input type="number" step="0.01" name="discount_value" id="inpDiscountValue" class="vision-input form-control" placeholder="0.00" oninput="updateDiscountPreview()">
                        <select name="discount_type" id="selDiscountType" class="vision-select form-select" style="max-width: 80px;" onchange="updateDiscountPreview()">
                            <option value="valor">$</option>
                            <option value="percentual">%</option>
                        </select>
                    </div>
                </div>
            </div>
            
            <div id="discountPreview" class="discount-highlight" style="display:none; margin-bottom:15px;">
                <div style="display:flex; justify-content:space-between; align-items:center;">
                    <span style="color:#f59e0b;"><i class="fas fa-tag"></i> Desconto aplicado</span>
                    <span id="discountPreviewText" style="font-weight:bold; color:#f59e0b;"></span>
                </div>
            </div>
            
            <div class="form-group">
                <label>Valor final</label>
                <input type="text" name="final_price" id="inpPdfPrice" class="vision-input" readonly style="background:rgba(16,185,129,0.2); font-weight:bold; color:#34d399; font-size:1.2rem;">
                <input type="hidden" name="original_price" id="inpPdfPriceOriginal" value="">
            </div>
            
            <div class="form-group">
                <label>Observações (opcional)</label>
                <textarea name="observations" id="inpObservations" class="vision-input" rows="2" placeholder="Informações adicionais para o cliente..."></textarea>
            </div>

            <div class="text-right mt-20">
                <button class="vision-btn vision-btn-success" onclick="setTimeout(()=>closeModal('modalPdf'), 500)">
                    <i class="fas fa-download"></i> Baixar PDF
                </button>
            </div>
        </form>
    </div>
</div>

<div id="modalInterpExpenses" class="vision-modal">
    <div class="vision-modal-content" style="max-width:750px;">
        <div class="modal-header">
            <h3><i class="fas fa-receipt" style="color:#fbbf24;"></i> Despesas de Interpretação</h3>
            <button class="btn-close" onclick="closeModal('modalInterpExpenses')">&times;</button>
        </div>
        <p style="color:#94a3b8; font-size:0.85rem; margin-top:-10px; margin-bottom:15px;">
            Despesas do <strong style="color:#6ee7b7;">Cliente</strong> somam ao faturamento.
            Despesas do <strong style="color:#fbbf24;">Intérprete</strong> são controle interno.
        </p>

        <div style="overflow-x:auto;">
            <table class="expenses-table">
                <thead>
                    <tr>
                        <th>Tipo</th>
                        <th>Descrição</th>
                        <th>Valor</th>
                        <th>Responsável</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody id="interpExpensesBody"></tbody>
            </table>
        </div>

        <button type="button" class="vision-btn vision-btn-secondary" id="btnAddInterpExpense" style="margin-top:10px;">
            <i class="fas fa-plus-circle"></i> Adicionar Despesa
        </button>

        <div class="expenses-summary-box" id="interpExpSummary">
            <div class="expenses-summary-row"><span style="color:#6ee7b7;">Cliente (faturamento):</span><span id="interpSumClient">0,00</span></div>
            <div class="expenses-summary-row"><span style="color:#fbbf24;">Intérprete (controle):</span><span id="interpSumInterp">0,00</span></div>
            <div class="expenses-summary-row total"><span>Total Despesas:</span><span id="interpSumTotal">0,00</span></div>
        </div>

        <div style="display:flex; justify-content:flex-end; gap:10px; margin-top:20px;">
            <button type="button" class="vision-btn vision-btn-secondary" onclick="closeModal('modalInterpExpenses')">Fechar</button>
            <button type="button" class="vision-btn vision-btn-success" id="btnConfirmInterpExpenses"><i class="fas fa-check"></i> Confirmar</button>
        </div>
    </div>
</div>

<div id="modalNewExpenseType" class="vision-modal">
    <div class="vision-modal-content" style="max-width:400px;">
        <div class="modal-header">
            <h3>Novo tipo de despesa</h3>
            <button class="btn-close" onclick="closeModal('modalNewExpenseType')">&times;</button>
        </div>
        <div class="form-group">
            <label>Nome do tipo</label>
            <input type="text" id="newExpenseTypeName" class="vision-input" placeholder="Ex: Transporte Local">
        </div>
        <div style="display:flex; justify-content:flex-end; gap:10px; margin-top:15px;">
            <button type="button" class="vision-btn vision-btn-secondary" onclick="closeModal('modalNewExpenseType')">Cancelar</button>
            <button type="button" class="vision-btn vision-btn-primary" id="btnSaveNewExpenseType">Adicionar</button>
        </div>
    </div>
</div>

<script>
const isRevisao = <?= $isRevisao ? 'true' : 'false' ?>;
const isInterpretacao = <?= $isInterpretacao ? 'true' : 'false' ?>;
const isRevisaoLayout = <?= $isRevisaoLayout ? 'true' : 'false' ?>;
const skipWeightsInit = <?= ($bParams['skip_weights'] ?? false) ? 'true' : 'false' ?>;
const clientName = "<?= addslashes($bClient['company_name'] ?? $bClient['client_name'] ?? '') ?>";
const clientContact = "<?= addslashes($bClient['contact_name'] ?? '') ?>";
const clientEmail = "<?= addslashes($bClient['client_email'] ?? '') ?>";
const clientPhone = "<?= addslashes($bClient['client_phone'] ?? '') ?>";
const clientAddress = "<?= addslashes($bClient['client_address'] ?? '') ?>";
const serviceName = "<?= addslashes($bClient['service'] ?? '') ?>";
const langFrom = "<?= addslashes($bClient['lang_from'] ?? '') ?>";
const langTo = "<?= addslashes($bClient['lang_to'] ?? '') ?>";

const openModal = (id) => document.getElementById(id).classList.add('active');
const closeModal = (id) => document.getElementById(id).classList.remove('active');
const ajax = (data) => {
    const fd = new FormData();
    for(const k in data) fd.append(k, data[k]);
    return fetch('', {method:'POST', body:fd}).then(r=>r.json());
}

function togglePaymentOther() {
    const field = document.getElementById('paymentOtherField');
    const chk = document.getElementById('chkPaymentOther');
    field.classList.toggle('active', chk.checked);
}

function updateDiscountPreview() {
    const discountType = document.getElementById('selDiscountType').value;
    const discountValue = parseFloat(document.getElementById('inpDiscountValue').value) || 0;
    const originalPriceStr = document.getElementById('inpPdfPriceOriginal').value;
    const originalPrice = parseFloat(originalPriceStr.replace(/\./g, '').replace(',', '.')) || 0;
    const preview = document.getElementById('discountPreview');
    const previewText = document.getElementById('discountPreviewText');
    const finalPriceInput = document.getElementById('inpPdfPrice');
    
    if (discountValue > 0 && originalPrice > 0) {
        let discountReais = 0;
        let discountPct = 0;
        
        if (discountType === 'percentual') {
            discountPct = discountValue;
            discountReais = originalPrice * (discountPct / 100);
        } else {
            discountReais = discountValue;
            discountPct = (discountReais / originalPrice) * 100;
        }
        
        discountReais = Math.ceil(discountReais * 100) / 100;
        const finalPrice = Math.ceil((originalPrice - discountReais) * 100) / 100;
        
        previewText.textContent = `- R$ ${discountReais.toLocaleString('pt-BR', {minimumFractionDigits: 2, maximumFractionDigits: 2})} (${discountPct.toFixed(1).replace('.', ',')}%)`;
        preview.style.display = 'block';
        
        finalPriceInput.value = finalPrice.toLocaleString('pt-BR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
        finalPriceInput.style.background = 'linear-gradient(90deg, rgba(16,185,129,0.2), rgba(245,158,11,0.2))';
    } else {
        preview.style.display = 'none';
        if (originalPrice > 0) {
            finalPriceInput.value = originalPrice.toLocaleString('pt-BR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
        }
        finalPriceInput.style.background = 'rgba(16,185,129,0.2)';
    }
}

function checkServiceType() {
    const service = document.getElementById('selService').value;
    const isRev = service.toLowerCase().includes('revis');
    const isInterp = service.toLowerCase().includes('interpret');
    const langToInput = document.getElementById('langToInput');
    
    if (isRev) {
        langToInput.disabled = true;
        langToInput.value = '';
        langToInput.placeholder = 'Não aplicável para revisão';
    } else {
        langToInput.disabled = false;
        langToInput.placeholder = 'Ex: EN-US';
    }
    
    const btnExp = document.getElementById('btnInterpExpenses');
    if(btnExp) {
        if(isInterp) btnExp.classList.add('visible'); 
        else btnExp.classList.remove('visible');
    }
}

function updateModalLaudaLabels() {
    const base = document.getElementById('modalLaudaBase');
    const lblPorLauda = document.getElementById('lblModalPorLauda');
    const lblTotalDoc = document.getElementById('lblModalTotalDoc');
    const inpPorLauda = document.getElementById('modalPorLauda');
    const espacosGroup = document.getElementById('espacosGroup');
    
    if (base.value === 'caracteres') {
        lblPorLauda.textContent = 'Caracteres por lauda';
        lblTotalDoc.textContent = 'Total de caracteres do documento';
        inpPorLauda.value = '1800';
        espacosGroup.style.display = 'block';
    } else {
        lblPorLauda.textContent = 'Palavras por lauda';
        lblTotalDoc.textContent = 'Total de palavras do documento';
        inpPorLauda.value = '250';
        espacosGroup.style.display = 'none';
    }
    calcularLaudasModal();
}

function calcularLaudasModal() {
    const porLauda = parseFloat(document.getElementById('modalPorLauda')?.value.replace(',', '.')) || 0;
    const totalDoc = parseFloat(document.getElementById('modalTotalDoc')?.value.replace(',', '.')) || 0;
    
    if (porLauda > 0 && totalDoc > 0) {
        const laudas = Math.ceil(totalDoc / porLauda);
        document.getElementById('modalLaudasCalc').textContent = laudas;
    } else {
        document.getElementById('modalLaudasCalc').textContent = '0';
    }
}

function updateLaudaInfo() {
    const base = document.getElementById('hiddenLaudaBase').value;
    const porLauda = document.getElementById('hiddenPorLauda').value;
    const totalDoc = document.getElementById('hiddenTotalDoc').value;
    const qtd = document.getElementById('inpQuantidade').value;
    const incluiEspacos = document.getElementById('hiddenIncluiEspacos').value === '1';
    
    const infoDisplay = document.getElementById('laudaInfoDisplay');
    const infoText = document.getElementById('laudaInfoText');
    
    if (parseFloat(totalDoc) > 0) {
        const label = base === 'caracteres' ? 'caracteres' : 'palavras';
        let espacosText = base === 'caracteres' ? (incluiEspacos ? ', c/ espaços' : ', s/ espaços') : '';
        infoText.innerHTML = `<strong>${qtd} laudas</strong> (${porLauda} ${label}/lauda${espacosText} × ${totalDoc} ${label} total)`;
        if(infoDisplay) infoDisplay.style.display = 'block';
    }
}

function editCost(idx, data) {
    document.getElementById('editIndex').value = idx;
    document.getElementById('btnSubmitText').textContent = 'Salvar alterações';
    document.getElementById('btnCancelEdit').style.display = 'inline-flex';
    
    if (isRevisaoLayout) {
        document.getElementById('selUnidade').value = data.unidade || (isInterpretacao ? 'Diária' : 'Palavra');
        document.getElementById('inpQuantidade').value = data.quantidade || '';
        document.querySelector('[name="cost_service"]').value = data.service || '';
        document.querySelector('input[name="provider_service"]').value = data.service || '';
        
        if (data.unidade === 'Lauda') {
            document.getElementById('hiddenLaudaBase').value = data.lauda_base || 'caracteres';
            document.getElementById('hiddenPorLauda').value = data.por_lauda || '1800';
            document.getElementById('hiddenTotalDoc').value = data.total_doc || '0';
            document.getElementById('hiddenIncluiEspacos').value = data.inclui_espacos ? '1' : '0';
            updateLaudaInfo();
        }
    } else {
        const selCostService = document.getElementById('selCostService');
        if (selCostService) selCostService.value = data.service || '';
        
        const provServ = document.querySelector('input[name="provider_service"]');
        if (provServ) provServ.value = data.service || '';
        
        if (skipWeightsInit) {
            const inpDesc = document.querySelector('input[name="custom_service_desc"]');
            const inpQty = document.querySelector('input[name="custom_service_qty"]');
            if (inpDesc) inpDesc.value = data.service || '';
            if (inpQty) inpQty.value = data.total_palavras || '';
        }
    }
    
    const pSel1 = document.getElementById('selProviderRev');
    const pSel2 = document.getElementById('selProviderNorm');
    if (pSel1) pSel1.value = data.provider_id || 'interno';
    if (pSel2) pSel2.value = data.provider_id || 'interno';
    
    // Disparar o change para o JS montar o select de tarefas correspondente
    if (pSel1 && pSel1.value !== 'interno' && pSel1.value !== 'outro') pSel1.dispatchEvent(new Event('change', { bubbles: true }));
    if (pSel2 && pSel2.value !== 'interno' && pSel2.value !== 'outro') pSel2.dispatchEvent(new Event('change', { bubbles: true }));
    
    // Pequeno delay para garantir que o dropdown foi populado antes de setar o valor
    setTimeout(() => {
        const taskSelects = document.querySelectorAll('.provider-task-select');
        const taskInputs = document.querySelectorAll('.provider-task-input');
        taskSelects.forEach(s => { if(s.style.display !== 'none') s.value = data.service || ''; });
        taskInputs.forEach(i => { if(i.style.display !== 'none') i.value = data.service || ''; });
        
        // Define o valor cobrado originalmente no JSON
        document.getElementById('inpCostValue').value = data.unit_cost ? data.unit_cost.toString().replace('.', ',') : '';
    }, 50);
    
    document.getElementById('fAddCost').scrollIntoView({behavior: 'smooth'});
}

function cancelEdit() {
    document.getElementById('editIndex').value = '-1';
    document.getElementById('btnSubmitText').textContent = 'Adicionar custo';
    document.getElementById('btnCancelEdit').style.display = 'none';
    
    if (isRevisaoLayout && document.getElementById('laudaInfoDisplay')) {
        document.getElementById('laudaInfoDisplay').style.display = 'none';
    }
}

// INTEGRAÇÃO MULTI-SERVICES (BUDGET ACTIONS)
const csrfToken = "<?= $_SESSION['csrf_token'] ?? '' ?>";

function renderMultiServices(list) {
    const container = document.getElementById('multiServiceContainer');
    let html = '';
    list.forEach((item, idx) => {
        const lf = item.lang_from || item.langFrom || '';
        const lt = item.lang_to || item.langTo || '';
        html += `
        <div class="ms-item" style="background:rgba(255,255,255,0.05); padding:8px 12px; border-radius:6px; margin-bottom:8px; display:flex; justify-content:space-between; align-items:center; border:1px solid rgba(255,255,255,0.1);">
            <span>${escHtml(lf)} &rarr; ${escHtml(lt)}</span>
            <button type="button" class="vision-btn btn-icon btn-delete-contrast" onclick="removeMultiService(${idx})"><i class="fas fa-trash"></i></button>
        </div>`;
    });
    container.innerHTML = html;
}

function saveMultiService() {
    const from = document.getElementById('newMsLangFrom').value.trim();
    const to = document.getElementById('newMsLangTo').value.trim();
    if(!from && !to) {
        alert('Informe pelo menos um idioma (origem ou destino).');
        return;
    }

    const fd = new FormData();
    fd.append('act', 'save_multi_service');
    fd.append('lang_from', from);
    fd.append('lang_to', to);
    fd.append('service', document.getElementById('selService').value);
    if (csrfToken) fd.append('csrf_token', csrfToken);

    fetch('budget_actions.php', {method:'POST', body:fd})
    .then(r=>r.json())
    .then(r=>{
        if(r.success) {
            document.getElementById('newMsLangFrom').value = '';
            document.getElementById('newMsLangTo').value = '';
            renderMultiServices(r.multi_services);
        } else {
            alert(r.message || 'Erro ao adicionar a combination.');
        }
    })
    .catch(e => console.error(e));
}

function removeMultiService(idx) {
    if(!confirm('Deseja realmente remover esta combinação?')) return;
    
    const fd = new FormData();
    fd.append('act', 'remove_multi_service');
    fd.append('index', idx);
    if (csrfToken) fd.append('csrf_token', csrfToken);

    fetch('budget_actions.php', {method:'POST', body:fd})
    .then(r=>r.json())
    .then(r=>{
        if(r.success) {
            renderMultiServices(r.multi_services);
        } else {
            alert(r.message || 'Erro ao remover a combinação.');
        }
    })
    .catch(e => console.error(e));
}

document.addEventListener('DOMContentLoaded', function() {
    checkServiceType();
    
    const selService = document.getElementById('selService');
    if (selService) selService.addEventListener('change', checkServiceType);
    
    const modalLaudaBase = document.getElementById('modalLaudaBase');
    const modalPorLauda = document.getElementById('modalPorLauda');
    const modalTotalDoc = document.getElementById('modalTotalDoc');
    
    if (modalLaudaBase) modalLaudaBase.addEventListener('change', updateModalLaudaLabels);
    if (modalPorLauda) modalPorLauda.addEventListener('input', calcularLaudasModal);
    if (modalTotalDoc) modalTotalDoc.addEventListener('input', calcularLaudasModal);
    
    const selUnidade = document.getElementById('selUnidade');
    const inpQuantidade = document.getElementById('inpQuantidade');
    const laudaInfoDisplay = document.getElementById('laudaInfoDisplay');
    
    if (selUnidade) {
        selUnidade.addEventListener('change', function() {
            if (this.value === 'Lauda') {
                if (laudaInfoDisplay) {
                    laudaInfoDisplay.style.display = 'block';
                    document.getElementById('laudaInfoText').innerHTML = '<i class="fas fa-hand-pointer"></i> Clique no campo quantidade para configurar a lauda';
                }
            } else {
                if (laudaInfoDisplay) laudaInfoDisplay.style.display = 'none';
                document.getElementById('hiddenTotalDoc').value = '0';
            }
        });
        
        if (selUnidade.value === 'Lauda' && laudaInfoDisplay) {
            laudaInfoDisplay.style.display = 'block';
        }
    }
    
    if (inpQuantidade) {
        inpQuantidade.addEventListener('focus', function() {
            if (selUnidade && selUnidade.value === 'Lauda') {
                openModal('modalLauda');
                this.blur();
            }
        });
    }
    
    const chkUseMarkup = document.getElementById('chkUseMarkup');
    const inMarkup = document.getElementById('inMarkup');
    if (chkUseMarkup && inMarkup) {
        chkUseMarkup.addEventListener('change', function() { inMarkup.disabled = !this.checked; });
    }
    
    const chkUseTax = document.getElementById('chkUseTax');
    const inTax = document.getElementById('inTax');
    if (chkUseTax && inTax) {
        chkUseTax.addEventListener('change', function() { inTax.disabled = !this.checked; });
    }
    
    const chkUsePm = document.getElementById('chkUsePm');
    const selPmType = document.getElementById('selPmType');
    const inPmValue = document.getElementById('inPmValue');
    if (chkUsePm && inPmValue && selPmType) {
        chkUsePm.addEventListener('change', function() { 
            inPmValue.disabled = !this.checked; 
            selPmType.disabled = !this.checked;
        });
    }
    
    const chkSkipWeights = document.getElementById('chkSkipWeights');
    const weightsFieldset = document.getElementById('weightsFieldset');
    const weightsSubmitText = document.getElementById('weightsSubmitText');
    
    function updateWeightsUI() {
        if (chkSkipWeights && weightsFieldset) {
            const skip = chkSkipWeights.checked;
            
            // Apaga/desabilita os inputs de pesos
            weightsFieldset.style.opacity = skip ? '0.4' : '1';
            weightsFieldset.style.pointerEvents = skip ? 'none' : 'auto';
            if (weightsSubmitText) weightsSubmitText.textContent = skip ? 'Pular e avançar' : 'Atualizar pesos';
            
            // Apaga/desabilita a área da CAT Tool
            const catToolSec = document.getElementById('catToolSection');
            if (catToolSec) {
                catToolSec.style.opacity = skip ? '0.3' : '1';
                catToolSec.style.pointerEvents = skip ? 'none' : 'auto';
            }
        }
    }
    
    if (chkSkipWeights) {
        chkSkipWeights.addEventListener('change', updateWeightsUI);
        updateWeightsUI();
    }
    
    const btnOpenPdf = document.getElementById('btnOpenPdf');
    if (btnOpenPdf) {
        btnOpenPdf.addEventListener('click', function() {
            // Captura os valores em tempo real diretamente da interface
            const selClientOpt = document.getElementById('selClient').selectedOptions[0];
            const currentClientName = selClientOpt && selClientOpt.value ? (selClientOpt.dataset.company || selClientOpt.text) : '';
            const currentContact = selClientOpt && selClientOpt.value ? (selClientOpt.dataset.contact || '') : '';
            const currentService = document.getElementById('selService').value || '';
            const currentCurrency = document.getElementById('selCurrency').value || 'BRL';

            document.getElementById('inpCompanyName').value = currentClientName;
            document.getElementById('inpContactName').value = currentContact;
            document.getElementById('inpPdfCurrency').value = currentCurrency;
            
            let desc = currentService.split(' | Idioma:')[0].trim();
            document.getElementById('inpServiceDesc').value = desc;
            
            const today = new Date();
            const validity = new Date(today); validity.setDate(today.getDate() + 5);
            const delivery = new Date(today); delivery.setDate(today.getDate() + 15);
            const payment = new Date(delivery); payment.setDate(delivery.getDate() + 30);
            
            document.getElementById('inpValidityDate').value = validity.toISOString().split('T')[0];
            document.getElementById('inpDeliveryDate').value = delivery.toISOString().split('T')[0];
            document.getElementById('inpPaymentDate').value = payment.toISOString().split('T')[0];
            
            const originalPrice = document.getElementById('inpPdfPrice').value;
            document.getElementById('inpPdfPriceOriginal').value = originalPrice;
            
            document.getElementById('inpDiscountValue').value = '';
            document.getElementById('selDiscountType').value = 'valor';
            document.getElementById('discountPreview').style.display = 'none';
            
            openModal('modalPdf');
        });
    }

    // ==========================================
    // INTEGRAÇÃO DE JSON DOS FORNECEDORES (NOVO)
    // ==========================================
    const btnSaveProvider = document.getElementById('btnSaveProvider');
    if (btnSaveProvider) {
        btnSaveProvider.addEventListener('click', function() {
            // Verifica se os campos obrigatórios estão preenchidos visualmente
            const formObj = document.getElementById('newProviderForm');
            if (!formObj.checkValidity()) {
                formObj.reportValidity();
                return;
            }

            const formData = new FormData(formObj);
            formData.append('ajax_action', 'add_freelancer');

            fetch('', { 
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert('Fornecedor adicionado!');
                    closeModal('modalProvider');
                    
                    // Adiciona as opções aos selects de fornecedor para ficarem disponíveis na hora
                    const pSel1 = document.getElementById('selProviderRev');
                    const pSel2 = document.getElementById('selProviderNorm');
                    
                    [pSel1, pSel2].forEach(sel => {
                        if(sel) {
                            const opt = document.createElement('option');
                            opt.value = data.id;
                            opt.text = data.provider.name;
                            opt.setAttribute('data-service', data.provider.tarefa);
                            opt.setAttribute('data-rate', data.provider.valor_unitario);
                            opt.selected = true;
                            
                            const optgroup = sel.querySelector('optgroup[label="Freelancers"]');
                            if (optgroup) optgroup.appendChild(opt);
                            else sel.appendChild(opt);
                            
                            // Dispara o change para preencher a tarefa e valor na tela automaticamente
                            sel.dispatchEvent(new Event('change', { bubbles: true }));
                        }
                    });
                    
                    document.getElementById('newProviderForm').reset();
                } else {
                    alert('Erro ao salvar: ' + data.message);
                }
            })
            .catch(error => console.error('Erro na requisição:', error));
        });
    }

    function atualizarProvidersData() {
        let providersArray = [];
        // Pega as linhas renderizadas da tabela de custos
        const rows = document.querySelectorAll('#cardCosts .vision-table tbody tr');
        
        rows.forEach(row => {
            const cells = row.querySelectorAll('td');
            // Só processa se for uma linha válida de custo com os botões de ação
            if (cells.length >= 4 && !row.querySelector('.text-center')) { 
                providersArray.push({
                    name: cells[isRevisaoLayout ? 2 : 1].innerText.trim(),
                    tarefa: cells[0].innerText.split('\n')[0].trim(),
                    valor_unitario: parseFloat(cells[isRevisaoLayout ? 3 : 2].innerText.replace('R$', '').replace(/\./g, '').replace(',', '.')) || 0
                });
            }
        });

        // Grava no input hidden que será enviado no POST do formulário principal
        const hiddenInput = document.getElementById('providers_data_input');
        if (hiddenInput) {
            hiddenInput.value = JSON.stringify(providersArray);
        }
    }

    // Como as linhas são baseadas em sessão e renderizadas em PHP, atualizamos o DOM logo após o load
    atualizarProvidersData();
});

document.getElementById('fProject').onsubmit = (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    fd.append('ajax_action', 'update_client_session');
    fetch('', {method:'POST', body:fd}).then(r=>r.json()).then(r => {
        if(r.success) {
            if (r.isRevisao || r.isInterpretacao) {
                window.location.href = window.location.pathname + '#cardCosts';
                location.reload();
            } else {
                location.reload();
            }
        }
    });
};

document.getElementById('fAddClient').onsubmit = (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    fd.append('ajax_action', 'add_client_db');
    fetch('', {method:'POST', body:fd}).then(r=>r.json()).then(r => {
        if(r.success) {
            const sel = document.getElementById('selClient');
            const opt = new Option(r.name, r.id);
            opt.selected = true;
            sel.add(opt);
            document.getElementById('selCurrency').value = r.currency;
            closeModal('modalClient');
        } else alert(r.message);
    });
};

document.getElementById('fAddService').onsubmit = (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    fd.append('ajax_action', 'add_service_db');
    fetch('', {method:'POST', body:fd}).then(r=>r.json()).then(r => {
        if(r.success) {
            const s1 = document.getElementById('selService');
            const s2 = document.querySelector('[name="cost_service"]');
            [s1, s2].forEach(s => {
                if(s) {
                    const opt = new Option(r.name, r.name);
                    if(s === s1) opt.selected = true;
                    s.add(opt);
                }
            });
            closeModal('modalService');
        } else alert(r.message);
    });
};

document.getElementById('fAddCurrency').onsubmit = (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    fd.append('ajax_action', 'add_currency_db');
    fetch('', {method:'POST', body:fd}).then(r=>r.json()).then(r => {
        if(r.success) {
            const sel = document.getElementById('selCurrency');
            const opt = new Option(r.code, r.code);
            opt.selected = true;
            sel.add(opt);
            closeModal('modalCurrency');
        } else alert(r.message);
    });
};

const fWeights = document.getElementById('fWeights');
if (fWeights) {
    fWeights.onsubmit = (e) => {
        e.preventDefault();
        const fd = new FormData(e.target);
        fd.append('ajax_action', 'update_weights');
        
        const skipWeights = document.getElementById('chkSkipWeights')?.checked;
        fd.append('skip_weights', skipWeights ? '1' : '0');
        
        fetch('', {method:'POST', body:fd}).then(r=>r.json()).then(r => { 
            if(r.success) {
                if (r.skipWeights) window.location.href = window.location.pathname + '#cardCosts';
                location.reload(); 
            }
        });
    };
}

const fLauda = document.getElementById('fLauda');
if (fLauda) {
    fLauda.onsubmit = (e) => {
        e.preventDefault();
        
        const base = document.getElementById('modalLaudaBase').value;
        const porLauda = document.getElementById('modalPorLauda').value;
        const totalDoc = document.getElementById('modalTotalDoc').value;
        const laudas = document.getElementById('modalLaudasCalc').textContent;
        const incluiEspacos = document.getElementById('modalIncluiEspacos').checked;
        
        document.getElementById('hiddenLaudaBase').value = base;
        document.getElementById('hiddenPorLauda').value = porLauda;
        document.getElementById('hiddenTotalDoc').value = totalDoc;
        document.getElementById('hiddenIncluiEspacos').value = incluiEspacos ? '1' : '0';
        document.getElementById('inpQuantidade').value = laudas;
        
        updateLaudaInfo();
        closeModal('modalLauda');
    };
}

document.getElementById('fAddCost').onsubmit = (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    const editIdx = document.getElementById('editIndex').value;
    
    if (editIdx !== '-1') {
        fd.append('ajax_action', 'update_cost');
        fd.append('index', editIdx);
    } else {
        fd.append('ajax_action', 'add_cost');
    }
    
    // Tratativa para os multiplos providers que foram divididos
    if (isRevisaoLayout) {
        fd.set('provider_id', document.getElementById('selProviderRev').value);
    } else {
        fd.set('provider_id', document.getElementById('selProviderNorm').value);
    }
    
    fetch('', {method:'POST', body:fd}).then(r=>r.json()).then(r => {
        if(r.success) location.reload(); else alert(r.message);
    });
};

window.removeItem = (type, idx) => {
    if(confirm('Tem certeza?')) {
        ajax({ajax_action: 'remove_item', type: type, index: idx}).then(r => location.reload());
    }
}

const fUpload = document.getElementById('fUpload');
if (fUpload) {
    fUpload.onsubmit = (e) => {
        e.preventDefault();
        const fd = new FormData(e.target);
        fetch('', {method:'POST', body:fd}).then(r=>r.json()).then(r => {
            if(r.success) location.reload(); else alert(r.message || 'Erro no upload');
        });
    }
}

const dropZone = document.getElementById('dropZone');
const fileInput = document.getElementById('fileInput');
const uploadForm = document.getElementById('fUpload');

if (dropZone && fileInput && uploadForm) {
    ['dragenter', 'dragover', 'dragleave', 'drop'].forEach(eventName => {
        dropZone.addEventListener(eventName, preventDefaults, false);
        document.body.addEventListener(eventName, preventDefaults, false);
    });

    function preventDefaults(e) { e.preventDefault(); e.stopPropagation(); }

    ['dragenter', 'dragover'].forEach(eventName => {
        dropZone.addEventListener(eventName, () => {
            dropZone.style.borderColor = '#8b5cf6';
            dropZone.style.backgroundColor = 'rgba(139, 92, 246, 0.1)';
            dropZone.style.transform = 'scale(1.02)';
        }, false);
    });

    ['dragleave', 'drop'].forEach(eventName => {
        dropZone.addEventListener(eventName, () => {
            dropZone.style.borderColor = 'rgba(255,255,255,0.1)';
            dropZone.style.backgroundColor = 'rgba(255,255,255,0.05)';
            dropZone.style.transform = 'scale(1)';
        }, false);
    });

    dropZone.addEventListener('drop', handleDrop, false);

    function handleDrop(e) {
        const dt = e.dataTransfer;
        const files = dt.files;
        let allValid = true;

        if (files.length > 0) {
            for (let i = 0; i < files.length; i++) {
                const fileName = files[i].name.toLowerCase();
                if (!fileName.endsWith('.csv') && !fileName.endsWith('.txt')) {
                    allValid = false; break;
                }
            }

            if (!allValid) {
                alert('Formato inválido! Somente arquivos CSV ou TXT de análises geradas por CAT Tools são aceitos.');
                dropZone.style.borderColor = 'rgba(255,255,255,0.1)';
                dropZone.style.backgroundColor = 'rgba(255,255,255,0.05)';
                dropZone.style.transform = 'scale(1)';
                return;
            }

            fileInput.files = files;
            uploadForm.dispatchEvent(new Event('submit'));
        }
    }
}

document.getElementById('btnCalc').onclick = () => {
    const markup = document.getElementById('inMarkup').value;
    const tax = document.getElementById('inTax').value;
    const useMarkup = document.getElementById('chkUseMarkup').checked ? '1' : '0';
    const useTax = document.getElementById('chkUseTax').checked ? '1' : '0';
    
    const pmValue = document.getElementById('inPmValue').value;
    const pmType = document.getElementById('selPmType').value;
    const usePm = document.getElementById('chkUsePm').checked ? '1' : '0';
    const currentCurrency = document.getElementById('selCurrency').value || 'BRL';
    
    ajax({
        ajax_action: 'calculate', 
        markup: markup, 
        tax: tax, 
        use_markup: useMarkup, 
        use_tax: useTax,
        pm_value: pmValue,
        pm_type: pmType,
        use_pm: usePm,
        currency: currentCurrency
    }).then(r => {
        if(r.success) {
            const d = r.results;
            const fmt = (v) => parseFloat(v).toLocaleString('pt-BR', {style:'currency', currency:d.currency, minimumFractionDigits: 2, maximumFractionDigits: 2});
            
            document.getElementById('txtFinalPrice').innerText = fmt(d.precoFinal);
            document.getElementById('inpPdfPrice').value = d.precoFinal.toLocaleString('pt-BR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
            document.getElementById('txtSub').innerText = fmt(d.subtotal);
            document.getElementById('txtTax').innerText = fmt(d.impostos);
            
            document.getElementById('resSummary').style.display = 'block';
            document.getElementById('resSummary').scrollIntoView({behavior:'smooth'});
        } else {
            alert(r.message);
        }
    });
}

document.getElementById('selClient').onchange = (e) => {
    const opt = e.target.options[e.target.selectedIndex];
    const curr = opt.dataset.curr;
    if(curr) document.getElementById('selCurrency').value = curr;
    
    window.selectedClientCompany = opt.dataset.company || '';
    window.selectedClientContact = opt.dataset.contact || '';
    window.selectedClientEmail = opt.dataset.email || '';
    window.selectedClientPhone = opt.dataset.phone || '';
    window.selectedClientAddress = opt.dataset.address || '';
}

if (window.location.hash === '#cardCosts') {
    setTimeout(() => { document.getElementById('cardCosts')?.scrollIntoView({behavior: 'smooth'}); }, 300);
}

// ======================= FUNCIONALIDADES DE SALVAMENTO =======================

function saveCurrentQuotation() {
    const now = new Date();
    const yy = now.getFullYear();
    const mm = String(now.getMonth() + 1).padStart(2, '0');
    const dd = String(now.getDate()).padStart(2, '0');
    const hh = String(now.getHours()).padStart(2, '0');
    const min = String(now.getMinutes()).padStart(2, '0');
    const defTitle = `Orc-${yy}-${mm}-${dd}_${hh}-${min}`;
    
    const title = prompt('Nome do orçamento:', defTitle);
    if (!title) return;
    
    const clientId = document.getElementById('selClient').value;
    const isApproved = document.getElementById('chkApproved')?.checked ? '1' : '0';
    const providersDataInput = document.getElementById('providers_data_input');
    const notesInput = document.getElementById('notes');
    
    ajax({
        ajax_action: 'save_quotation',
        quotation_id: window.currentQuotationId || '',
        client_id: clientId,
        title: title,
        description: '',
        notes: notesInput ? notesInput.value : '', // Salva as observações
        is_approved: isApproved,
        providers_data: providersDataInput ? providersDataInput.value : '[]'
    }).then(r => {
        if (r.success) {
            alert('✓ Orçamento salvo (ID: ' + r.quotation_id + ')');
            window.currentQuotationId = r.quotation_id;
        } else {
            alert('✗ Erro ao salvar: ' + r.message);
        }
    });
}

function loadQuotationsList() {
    ajax({ajax_action: 'load_quotations'}).then(r => {
        if (r.success && r.quotations.length > 0) {
            let html = '<div style="padding:10px;">';
            r.quotations.forEach(q => {
                const date = new Date(q.updated_at).toLocaleDateString('pt-BR');
                html += `<div class="analysis-item" style="margin-bottom:10px; cursor:pointer;" onclick="loadQuotation(${q.id})">
                    <div>
                        <strong>${q.title}</strong><br>
                        <small style="color:#94a3b8;">${date}</small>
                    </div>
                    <span style="color:#34d399; font-weight:bold;">${q.status}</span>
                </div>`;
            });
            html += '</div>';
            document.getElementById('quotationsList').innerHTML = html;
        } else {
            document.getElementById('quotationsList').innerHTML = '<p style="text-align:center; color:#94a3b8; padding:20px;">Nenhum orçamento salvo ainda</p>';
        }
    });
}

function loadQuotation(quotationId) {
    ajax({
        ajax_action: 'load_quotation',
        quotation_id: quotationId
    }).then(r => {
        if (r.success) {
            alert('✓ Orçamento carregado');
            
            const chkApproved = document.getElementById('chkApproved');
            const btnGenerate = document.getElementById('btnGenerateProject');
            
            // Sincroniza visual do novo botão "Aprovar Orçamento"
            const btnApprove = document.getElementById('btnApprove');
            
            if (chkApproved && r.quota) {
                chkApproved.checked = (r.quota.status === 'accepted'); 
                if(btnGenerate) {
                    btnGenerate.style.display = chkApproved.checked ? 'inline-flex' : 'none';
                }
                if (btnApprove) {
                    if(chkApproved.checked) {
                        btnApprove.style.background = '#059669';
                        btnApprove.innerHTML = '<i class="fas fa-check-double me-2"></i> Orçamento Aprovado';
                    } else {
                        btnApprove.style.background = '#4caf50';
                        btnApprove.innerHTML = '<i class="fas fa-check-circle me-2"></i> Aprovar Orçamento';
                    }
                }
            }
            
            window.currentQuotationId = quotationId;
            closeModal('modalLoadQuotation');
            setTimeout(() => location.reload(), 500);
        } else {
            alert('✗ Erro: ' + r.message);
        }
    });
}

function loadProjectData() {
    const selProject = document.getElementById('selProject');
    const projectId = selProject.value;
    
    if (!projectId) return;
    
    ajax({ajax_action: 'load_project_data', project_id: projectId}).then(r => {
        if (r.success) {
            const p = r.project;
            if (p.client_id) {
                document.getElementById('selClient').value = p.client_id;
                document.getElementById('selClient').dispatchEvent(new Event('change'));
            }
            
            if (p.service_type) {
                const services = document.querySelectorAll('#selService option');
                for (let opt of services) {
                    if (opt.textContent.toLowerCase().includes(p.service_type.toLowerCase())) {
                        document.getElementById('selService').value = opt.value;
                        break;
                    }
                }
            }
            
            if (p.source_language) document.querySelector('[name="lang_from"]').value = p.source_language;
            if (p.target_language) document.querySelector('[name="lang_to"]').value = p.target_language;
            if (p.currency) document.getElementById('selCurrency').value = p.currency;
            
            if (p.rate_per_word && parseFloat(p.rate_per_word) > 0) {
                const rateFormatted = parseFloat(p.rate_per_word).toLocaleString('pt-BR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
                const costValInp = document.getElementById('inpCostValue');
                if (costValInp) costValInp.value = rateFormatted;
            }
        } else {
            alert(r.message || 'Erro ao carregar projeto.');
        }
    });
}

function showLoadQuotationModal() {
    openModal('modalLoadQuotation');
    loadQuotationsList();
}

// =============================================
// DESPESAS DE INTERPRETAÇÃO
// =============================================
let interpExpenses = <?= json_encode($_SESSION['budget_interpretation_expenses'] ?? []) ?>;
const defaultExpTypes = {
    'travel': 'Viagem', 'accommodation': 'Hospedagem', 'food': 'Alimentação', 'equipment': 'Equipamento'
};
let customExpTypes = <?= json_encode($_SESSION['budget_custom_expense_types'] ?? []) ?>;

function getExpTypeLabel(key) {
    if (defaultExpTypes[key]) return defaultExpTypes[key];
    if (key.startsWith('custom_')) {
        const idx = parseInt(key.replace('custom_', '')) - 1;
        return customExpTypes[idx] || key;
    }
    return key;
}

function buildExpTypeOptions(selected) {
    let html = '';
    for (const [key, label] of Object.entries(defaultExpTypes)) {
        html += '<option value="' + key + '"' + (selected === key ? ' selected' : '') + '>' + label + '</option>';
    }
    customExpTypes.forEach((label, idx) => {
        const key = 'custom_' + (idx + 1);
        html += '<option value="' + key + '"' + (selected === key ? ' selected' : '') + '>' + escHtml(label) + '</option>';
    });
    return html;
}

function renderInterpExpenses() {
    const tbody = document.getElementById('interpExpensesBody');
    if (!interpExpenses.length) {
        tbody.innerHTML = '<tr><td colspan="5" style="text-align:center; color:#64748b; padding:20px;">Nenhuma despesa. Clique em "Adicionar Despesa".</td></tr>';
        return;
    }
    tbody.innerHTML = '';
    interpExpenses.forEach((exp, idx) => {
        const clientChk = exp.paid_by === 'client' ? 'checked' : '';
        const interpChk = exp.paid_by === 'interpreter' ? 'checked' : '';
        const amtVal = exp.amount > 0 ? fmtNum(exp.amount) : '';
        
        const tr = document.createElement('tr');
        tr.className = 'expense-row';
        tr.innerHTML = 
            '<td><div class="input-with-plus"><select class="vision-select exp-type-sel" data-idx="' + idx + '">' + buildExpTypeOptions(exp.type) + '</select>' +
            '<button type="button" class="btn-add-exp-type" title="Novo tipo" onclick="openNewExpTypeModal(' + idx + ')">+</button></div></td>' +
            '<td><input type="text" class="vision-input exp-desc-inp" data-idx="' + idx + '" value="' + escHtml(exp.description) + '" placeholder="Descrição"></td>' +
            '<td><input type="text" class="vision-input exp-amt-inp" data-idx="' + idx + '" value="' + amtVal + '" placeholder="0,00"></td>' +
            '<td><div class="paid-by-toggle">' +
                '<input type="radio" name="exp_pb_' + idx + '" value="client" id="epc_' + idx + '" ' + clientChk + '><label for="epc_' + idx + '">Cliente</label>' +
                '<input type="radio" name="exp_pb_' + idx + '" value="interpreter" id="epi_' + idx + '" ' + interpChk + '><label for="epi_' + idx + '">Intérprete</label>' +
            '</div></td>' +
            '<td><button type="button" class="btn-remove-expense" onclick="removeInterpExpense(' + idx + ')"><i class="fas fa-times"></i></button></td>';
        tbody.appendChild(tr);
    });
}

function syncInterpExpFromUI() {
    document.querySelectorAll('.expense-row').forEach((row, idx) => {
        if (interpExpenses[idx]) {
            const typeSel = row.querySelector('.exp-type-sel');
            const descInp = row.querySelector('.exp-desc-inp');
            const amtInp = row.querySelector('.exp-amt-inp');
            const paidBy = row.querySelector('input[name="exp_pb_' + idx + '"]:checked');
            
            interpExpenses[idx].type = typeSel ? typeSel.value : 'travel';
            interpExpenses[idx].description = descInp ? descInp.value : '';
            interpExpenses[idx].amount = amtInp ? (parseFloat(amtInp.value.replace(/\./g, '').replace(',', '.')) || 0) : 0;
            interpExpenses[idx].paid_by = paidBy ? paidBy.value : 'client';
        }
    });
}

function updateInterpExpSummary() {
    syncInterpExpFromUI();
    let clientT = 0, interpT = 0;
    interpExpenses.forEach(e => {
        if (e.paid_by === 'client') clientT += e.amount;
        else interpT += e.amount;
    });
    document.getElementById('interpSumClient').textContent = fmtNum(clientT);
    document.getElementById('interpSumInterp').textContent = fmtNum(interpT);
    document.getElementById('interpSumTotal').textContent = fmtNum(clientT + interpT);
}

document.getElementById('interpExpensesBody').addEventListener('input', updateInterpExpSummary);
document.getElementById('interpExpensesBody').addEventListener('change', updateInterpExpSummary);

document.getElementById('btnAddInterpExpense').addEventListener('click', () => {
    interpExpenses.push({ type: 'travel', description: '', amount: 0, paid_by: 'client' });
    renderInterpExpenses();
    updateInterpExpSummary();
});

window.removeInterpExpense = function(idx) {
    interpExpenses.splice(idx, 1);
    renderInterpExpenses();
    updateInterpExpSummary();
};

document.getElementById('btnConfirmInterpExpenses').addEventListener('click', async () => {
    syncInterpExpFromUI();
    
    await ajax({ ajax_action: 'get_interpretation_expenses' }); 
    
    const current = await ajax({ ajax_action: 'get_interpretation_expenses' });
    if (current.expenses) {
        for (let i = current.expenses.length - 1; i >= 0; i--) {
            await ajax({ ajax_action: 'remove_interpretation_expense', exp_index: i });
        }
    }
    
    for (const exp of interpExpenses) {
        if (exp.amount > 0) {
            await ajax({
                ajax_action: 'add_interpretation_expense',
                exp_type: exp.type,
                exp_description: exp.description,
                exp_amount: exp.amount.toFixed(2).replace('.', ','),
                exp_paid_by: exp.paid_by
            });
        }
    }
    
    const btn = document.getElementById('btnInterpExpenses');
    const validCount = interpExpenses.filter(e => e.amount > 0).length;
    let badge = btn.querySelector('.exp-badge');
    
    if (validCount > 0) {
        if (!badge) {
            badge = document.createElement('span');
            badge.className = 'exp-badge';
            btn.appendChild(badge);
        }
        badge.textContent = validCount;
    } else if (badge) {
        badge.remove();
    }
    
    closeModal('modalInterpExpenses');
});

const _origOpenModalFn = window.openModal;
window.openModal = function(id) {
    _origOpenModalFn(id);
    if (id === 'modalInterpExpenses') {
        renderInterpExpenses();
        updateInterpExpSummary();
    }
};

let pendingExpTypeIdx = null;

window.openNewExpTypeModal = function(idx) {
    pendingExpTypeIdx = idx;
    document.getElementById('newExpenseTypeName').value = '';
    openModal('modalNewExpenseType');
    setTimeout(() => document.getElementById('newExpenseTypeName').focus(), 100);
};

document.getElementById('btnSaveNewExpenseType').addEventListener('click', async () => {
    const name = document.getElementById('newExpenseTypeName').value.trim();
    if (!name) return alert('Digite o nome do tipo.');
    
    const r = await ajax({ ajax_action: 'add_custom_expense_type', new_expense_type: name });
    if (r.success) {
        customExpTypes.push(name);
        if (pendingExpTypeIdx !== null && interpExpenses[pendingExpTypeIdx]) {
            interpExpenses[pendingExpTypeIdx].type = r.type_key;
        }
        renderInterpExpenses();
        closeModal('modalNewExpenseType');
    } else {
        alert(r.message || 'Erro');
    }
});

function fmtNum(v) {
    return v.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function escHtml(s) {
    if (!s) return '';
    return s.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

document.addEventListener('DOMContentLoaded', () => {
    const chkApproved = document.getElementById('chkApproved');
    const btnApprove = document.getElementById('btnApprove');
    const btnGenerateProject = document.getElementById('btnGenerateProject');

    // Lógica para o novo botão de aprovação
    if (btnApprove && chkApproved) {
        btnApprove.addEventListener('click', function() {
            chkApproved.checked = !chkApproved.checked;
            
            if (chkApproved.checked) {
                this.style.background = '#059669';
                this.innerHTML = '<i class="fas fa-check-double me-2"></i> Orçamento Aprovado';
            } else {
                this.style.background = '#4caf50';
                this.innerHTML = '<i class="fas fa-check-circle me-2"></i> Aprovar Orçamento';
            }
            
            chkApproved.dispatchEvent(new Event('change'));
        });
    }

    // Mostra/oculta o botão "Gerar Projeto" conforme o checkbox oculto
    if(chkApproved && btnGenerateProject) {
        chkApproved.addEventListener('change', function() {
            btnGenerateProject.style.display = this.checked ? 'inline-flex' : 'none';
        });

        btnGenerateProject.addEventListener('click', function() {
            // Verifica se o orçamento já foi salvo e tem um ID
            let qId = typeof currentQuotationId !== 'undefined' ? currentQuotationId : document.querySelector('input[name="quotation_id"]')?.value;
            
            if (!qId) {
                alert('Por favor, clique em "Salvar Orçamento" primeiro para registrar a aprovação antes de gerar o projeto.');
                return;
            }
            
            // Redireciona para projects.php passando o ID via GET
            window.location.href = 'projects.php?import_quotation=' + qId;
        });
    }

    // Sugerir o nome com timestamp se o campo título estiver vazio no carregamento
    const titleInput = document.querySelector('input[name="title"]');
    if (titleInput && !titleInput.value) {
        const now = new Date();
        const yy = now.getFullYear();
        const mm = String(now.getMonth() + 1).padStart(2, '0');
        const dd = String(now.getDate()).padStart(2, '0');
        const hh = String(now.getHours()).padStart(2, '0');
        const min = String(now.getMinutes()).padStart(2, '0');
        titleInput.value = `Orc-${yy}-${mm}-${dd}_${hh}-${min}`;
    }
});

// ==== INÍCIO CÓDIGO AUTOPREENCHIMENTO TAREFA E VALOR ====
const providersDataMap = <?= json_encode($providersDataMap) ?>;

document.addEventListener('change', function(e) {
    // 1. Ao mudar o fornecedor
    if (e.target && e.target.classList.contains('provider-select')) {
        const formContainer = e.target.closest('#fAddCost') || e.target.closest('form'); 
        if (!formContainer) return;

        const taskInput = formContainer.querySelector('.provider-task-input');
        const taskSelect = formContainer.querySelector('.provider-task-select');
        const rateInput = formContainer.querySelector('.provider-rate-input') || formContainer.querySelector('input[name="cost_value"]');
        
        const providerId = e.target.value;
        const providerData = providersDataMap[providerId];

        if (providerData && providerData.services && providerData.services.length > 0) {
            // Tem serviços cadastrados -> Mostra Dropdown, oculta Texto
            taskInput.style.display = 'none';
            taskInput.removeAttribute('name');
            
            taskSelect.style.display = 'block';
            taskSelect.setAttribute('name', 'provider_service');
            taskSelect.removeAttribute('disabled');
            taskSelect.innerHTML = ''; 
            
            if (providerData.services.length === 1) {
                // Apenas um serviço: Seleciona automático e puxa o valor
                const srv = providerData.services[0];
                taskSelect.innerHTML = `<option value="${srv.service}" data-rate="${srv.rate}" selected>${srv.service}</option>`;
                if (rateInput) rateInput.value = parseFloat(srv.rate || 0).toLocaleString('pt-BR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
            } else {
                // Múltiplos serviços: Exibe lista para o usuário escolher
                taskSelect.innerHTML = `<option value="">Selecione a tarefa...</option>`;
                providerData.services.forEach(srv => {
                    taskSelect.innerHTML += `<option value="${srv.service}" data-rate="${srv.rate}">${srv.service}</option>`;
                });
                if (rateInput) rateInput.value = '0,00'; // Aguarda a seleção
            }
        } else {
            // "Interno", "Outro" ou sem taxas -> Mostra texto aberto
            taskSelect.style.display = 'none';
            taskSelect.removeAttribute('name');
            taskSelect.setAttribute('disabled', 'true');
            
            taskInput.style.display = 'block';
            taskInput.setAttribute('name', 'provider_service');
            taskInput.value = '';
            if (rateInput) rateInput.value = '0,00';
        }
    }

    // 2. Ao mudar a tarefa no Dropdown (quando há múltiplas)
    if (e.target && e.target.classList.contains('provider-task-select')) {
        const formContainer = e.target.closest('#fAddCost') || e.target.closest('form'); 
        if (!formContainer) return;
        
        const rateInput = formContainer.querySelector('.provider-rate-input') || formContainer.querySelector('input[name="cost_value"]');
        const selectedOption = e.target.options[e.target.selectedIndex];
        
        if (selectedOption && selectedOption.value !== '') {
            const rateVal = selectedOption.getAttribute('data-rate') || '0.00';
            if (rateInput) {
                rateInput.value = parseFloat(rateVal).toLocaleString('pt-BR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
            }
        } else {
            if (rateInput) rateInput.value = '0,00';
        }
    }
});
// ==== FIM CÓDIGO AUTOPREENCHIMENTO TAREFA E VALOR ====
</script>

<?php include __DIR__ . '/../vision/includes/footer.php'; ?>