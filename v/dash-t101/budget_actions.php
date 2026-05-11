<?php
// budget_actions.php
// Endpoint AJAX para salvar / remover / listar combinações de idioma/serviço e fornecedores
header('Content-Type: application/json; charset=UTF-8');
date_default_timezone_set('America/Sao_Paulo');
session_start();

// Carregamento de dependências de banco de dados
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/database.php';

// Função utilitária para resposta JSON
function json_ok($data = []) {
    echo json_encode(array_merge(['success' => true], $data));
    exit;
}
function json_err($msg = 'Erro') {
    echo json_encode(['success' => false, 'message' => $msg]);
    exit;
}

// Validação CSRF condicional:
$provided = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
if (isset($_SESSION['csrf_token'])) {
    if (!$provided || $provided !== $_SESSION['csrf_token']) {
        http_response_code(403);
        json_err('CSRF inválido');
    }
}

// Garantir estrutura de storage na sessão
if (!isset($_SESSION['budget_client'])) $_SESSION['budget_client'] = [];
if (!isset($_SESSION['budget_client']['multi_services'])) $_SESSION['budget_client']['multi_services'] = [];

// Determinar ação (aceitamos 'act' ou 'ajax_action')
$act = $_POST['act'] ?? $_POST['ajax_action'] ?? ($_GET['act'] ?? null);
if (!$act) json_err('Ação não fornecida');

try {
    if ($act === 'save_multi_service') {
        $langFrom = trim($_POST['lang_from'] ?? '');
        $langTo = trim($_POST['lang_to'] ?? '');
        $service = trim($_POST['service'] ?? ($_SESSION['budget_client']['service'] ?? ''));

        if ($langFrom === '' && $langTo === '') {
            throw new Exception('Informe pelo menos um idioma (origem ou destino).');
        }

        // Normalize
        $pair = ['lang_from' => $langFrom, 'lang_to' => $langTo, 'service' => $service];

        // Se index informado, atualiza; senão adiciona
        if (isset($_POST['index']) && $_POST['index'] !== '') {
            $idx = intval($_POST['index']);
            if (!isset($_SESSION['budget_client']['multi_services'][$idx])) {
                throw new Exception('Índice inválido para atualização.');
            }
            $_SESSION['budget_client']['multi_services'][$idx] = $pair;
        } else {
            $_SESSION['budget_client']['multi_services'][] = $pair;
        }

        // Retornar lista atualizada (reindexada)
        $multi = array_values($_SESSION['budget_client']['multi_services']);
        $_SESSION['budget_client']['multi_services'] = $multi;
        json_ok(['multi_services' => $multi]);
    }

    elseif ($act === 'remove_multi_service') {
        if (!isset($_POST['index']) || $_POST['index'] === '') throw new Exception('Índice requerido');
        $idx = intval($_POST['index']);
        if (!isset($_SESSION['budget_client']['multi_services'][$idx])) throw new Exception('Índice inválido');
        array_splice($_SESSION['budget_client']['multi_services'], $idx, 1);
        $multi = array_values($_SESSION['budget_client']['multi_services']);
        $_SESSION['budget_client']['multi_services'] = $multi;
        json_ok(['multi_services' => $multi]);
    }

    elseif ($act === 'list_multi_services') {
        json_ok(['multi_services' => array_values($_SESSION['budget_client']['multi_services'])]);
    }

    elseif ($act === 'add_provider') {
        global $pdo;
        $name = trim($_POST['provider_name'] ?? '');
        if (!$name) throw new Exception('Nome do fornecedor inválido');
        
        $currentUserId = $_SESSION['user_id'] ?? '';
        if (!$currentUserId) throw new Exception('Usuário não autenticado.');

        $stmt = $pdo->prepare("INSERT INTO dash_freelancers (user_id, name, created_at) VALUES (?, ?, NOW())");
        $stmt->execute([$currentUserId, $name]);
        json_ok(['id' => $pdo->lastInsertId(), 'name' => $name]);
    }

    // --- NOVA AÇÃO ADICIONADA: Processar os arrays dos Fornecedores ---
    elseif ($act === 'save_providers_data') {
        // Recebe os dados dos inputs criados no budget.php
        $provider_ids = $_POST['provider_id'] ?? [];
        $provider_tasks = $_POST['provider_task'] ?? [];
        $provider_unit_prices = $_POST['provider_unit_price'] ?? [];
        $provider_price_types = $_POST['provider_price_type'] ?? [];

        $providers_data = [];
        
        // Faz o loop pelos fornecedores recebidos
        foreach ($provider_ids as $key => $id) {
            if (!empty($id)) { // Só monta o array se um fornecedor de fato foi selecionado
                $providers_data[] = [
                    'provider_id' => $id,
                    'task'        => $provider_tasks[$key] ?? '',
                    'unit_price'  => $provider_unit_prices[$key] ?? '0.00',
                    'price_type'  => $provider_price_types[$key] ?? 'currency'
                ];
            }
        }
        
        // Armazena na sessão para uso posterior
        $_SESSION['budget_client']['providers_data'] = $providers_data;
        
        // Retorna o sucesso e o array caso o frontend queira atualizar algo visualmente
        json_ok(['providers_data' => $providers_data]);
    }

    else {
        json_err('Ação desconhecida: ' . $act);
    }
} catch (Exception $e) {
    json_err($e->getMessage());
}