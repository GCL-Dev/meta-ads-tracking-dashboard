<?php
header('Content-Type: application/json');
session_start();

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    echo json_encode(['status' => 'error', 'message' => 'Não autorizado']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
if (!$input) {
    echo json_encode(['status' => 'error', 'message' => 'Payload inválido']);
    exit;
}

$csrfToken = $input['csrf_token'] ?? '';
if ($csrfToken !== ($_SESSION['csrf_token'] ?? '')) {
    echo json_encode(['status' => 'error', 'message' => 'CSRF Token inválido']);
    exit;
}

$name = trim($input['name'] ?? '');
$subdomain = trim($input['subdomain'] ?? '');
$pixel_id = trim($input['pixel_id'] ?? '');
$token = trim($input['token'] ?? '');
$account_id = trim($input['account_id'] ?? '');

if (!$name || !$subdomain) {
    echo json_encode(['status' => 'error', 'message' => 'Nome e Subdomínio são obrigatórios']);
    exit;
}

// Higieniza subdomínio
$subdomain = preg_replace('/[^a-zA-Z0-9-]/', '', strtolower($subdomain));

$configFile = __DIR__ . '/dashboards_config.json';
$configs = [];
if (file_exists($configFile)) {
    $configs = json_decode(file_get_contents($configFile), true) ?: [];
}

$configs[$subdomain] = [
    'name' => $name,
    'subdomain' => $subdomain,
    'pixel_id' => $pixel_id,
    'token' => $token,
    'account_id' => $account_id,
    'created_at' => date('Y-m-d H:i:s')
];

file_put_contents($configFile, json_encode($configs, JSON_PRETTY_PRINT));

// Inicializa dados vazios para o novo dashboard
$newDashboardFile = __DIR__ . "/dashboard_data_{$subdomain}.json";
if (!file_exists($newDashboardFile)) {
    $templateFile = __DIR__ . '/dashboard_data.json';
    if (file_exists($templateFile)) {
        $templateData = json_decode(file_get_contents($templateFile), true);
        
        // Zera consolidações e dias
        $templateData['consolidated']['bruto'] = 0;
        $templateData['consolidated']['taxa_gateway'] = 0;
        $templateData['consolidated']['liquido'] = 0;
        $templateData['consolidated']['gasto_ads'] = 0;
        $templateData['consolidated']['gasto_real_ads'] = 0;
        $templateData['consolidated']['cliques'] = 0;
        $templateData['consolidated']['lucro_liquido'] = 0;
        $templateData['consolidated']['roi'] = 0;
        $templateData['consolidated']['aov'] = 0;
        $templateData['consolidated']['bump_take_rate'] = 0;
        $templateData['consolidated']['funnel'] = ['cliques' => 0, 'visitas_lp' => 0, 'checkouts' => 0, 'pendentes' => 0, 'vendas' => 0];
        $templateData['consolidated']['orderbumps'] = ['whatsapp' => 0, 'cadernos' => 0, 'moldes' => 0];
        $templateData['consolidated']['ads_hierarchy'] = [];
        $templateData['transactions'] = [];
        
        foreach ($templateData['days'] as &$day) {
            $day['bruto'] = 0;
            $day['taxa_gateway'] = 0;
            $day['liquido'] = 0;
            $day['gasto_ads'] = 0;
            $day['gasto_real_ads'] = 0;
            $day['cliques'] = 0;
            $day['lucro_liquido'] = 0;
            $day['roi'] = 0;
            $day['aov'] = 0;
            $day['bump_take_rate'] = 0;
            $day['funnel'] = ['cliques' => 0, 'visitas_lp' => 0, 'checkouts' => 0, 'pendentes' => 0, 'vendas' => 0];
            $day['orderbumps'] = ['whatsapp' => 0, 'cadernos' => 0, 'moldes' => 0];
            $day['ads_hierarchy'] = [];
        }
        
        file_put_contents($newDashboardFile, json_encode($templateData, JSON_PRETTY_PRINT));
    }
}

echo json_encode(['status' => 'success', 'message' => "Dashboard '{$name}' criado com sucesso!"]);
