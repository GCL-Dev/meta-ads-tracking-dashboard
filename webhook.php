<?php
header('Content-Type: application/json');

// 1. Captura o payload cru enviado via POST pela Wiapy
$rawPayload = file_get_contents('php://input');

// 2. Grava log cru para histórico
$logFile = 'webhook_log.txt';
$timestamp = date('Y-m-d H:i:s');
$logData = "=== [{$timestamp}] Webhook Received ===\nPayload: {$rawPayload}\n\n";
file_put_contents($logFile, $logData, FILE_APPEND);

// 3. Processa o JSON
$data = json_decode($rawPayload, true);
if (!$data || !isset($data['payment'])) {
    http_response_code(400);
    echo json_encode(["status" => "error", "message" => "Invalid payload."]);
    exit;
}

$payment = $data['payment'];
$rawStatus = strtolower($payment['status']);
$txId = $payment['id'];

// Normaliza status do webhook da Wiapy para o padrão "Pago" ou "Pendente"
$isPaidEvent = ($rawStatus === 'paid' || $rawStatus === 'approved' || $rawStatus === 'completed' || $rawStatus === 'pago');
$status = $isPaidEvent ? "Pago" : "Pendente";

$subdomain = isset($_GET['subdomain']) ? trim($_GET['subdomain']) : '';
$subdomain = preg_replace('/[^a-zA-Z0-9-]/', '', strtolower($subdomain));

$dataFile = empty($subdomain) ? 'dashboard_data.json' : "dashboard_data_{$subdomain}.json";
if (file_exists($dataFile)) {
    $fp = fopen($dataFile, 'c+');
    if (!$fp) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Failed to open database file."]);
        exit;
    }
    
    // Acquire exclusive lock
    flock($fp, LOCK_EX);
    
    rewind($fp);
    $fileSize = filesize($dataFile);
    $content = $fileSize > 0 ? fread($fp, $fileSize) : '{}';
    $dashboardData = json_decode($content, true) ?: array();
    
    // Procura transação existente na lista por ID
    $existingKey = -1;
    for ($i = 0; $i < count($dashboardData['transactions']); $i++) {
        $tx = $dashboardData['transactions'][$i];
        if ($tx['id'] === $txId || (isset($tx['data_id']) && $tx['data_id'] === $txId)) {
            $existingKey = $i;
            break;
        }
    }
    
    $amount = $payment['amount'] / 100; // Centavos para Reais
    $fee = $payment['fee'] / 100;
    $liq = $amount - $fee;
    $forma = strtoupper($payment['payment_method']);
    
    $customerName = isset($data['customer']['name']) ? $data['customer']['name'] : 'Cliente Wiapy';
    $customerEmail = isset($data['customer']['email']) ? $data['customer']['email'] : '';
    
    // Converte data ISO UTC para Horário Local de Brasília (UTC-3)
    $dtStr = isset($payment['dt_update']) ? $payment['dt_update'] : $payment['dt_create'];
    $dtObj = new DateTime($dtStr);
    $dtObj->setTimezone(new DateTimeZone('America/Sao_Paulo'));
    $localDateStr = $dtObj->format('d/m/Y H:i');
    $day = (int)$dtObj->format('d');
    
    $productTitle = isset($data['checkout']['title']) ? $data['checkout']['title'] : 'Capa de Bíblia';
    
    // Ignora produtos que não contêm "Bíblia" ou "Biblia" somente se for o dashboard principal (main/empty)
    if (empty($subdomain)) {
        $isBible = (strpos(strtolower($productTitle), 'bíblia') !== false || strpos(strtolower($productTitle), 'biblia') !== false);
        if (!$isBible) {
            http_response_code(200);
            echo json_encode(["status" => "success", "message" => "Ignored non-bible product."]);
            exit;
        }
    }
    
    // Orderbumps
    $bumpsList = [];
    $bumpWhats = 0;
    $bumpCadernos = 0;
    $bumpMoldes = 0;
    
    if (isset($data['checkout']['orderbump']) && is_array($data['checkout']['orderbump'])) {
        foreach ($data['checkout']['orderbump'] as $bump) {
            $bTitle = strtolower($bump['title']);
            if (strpos($bTitle, 'whatsapp') !== false) {
                $bumpWhats = 1;
                $bumpsList[] = "Whats Bump (R$2,99)";
            } elseif (strpos($bTitle, 'cadernos') !== false) {
                $bumpCadernos = 1;
                $bumpsList[] = "Cadernos Bump (R$10,00)";
            } elseif (strpos($bTitle, 'moldes') !== false) {
                $bumpMoldes = 1;
                $bumpsList[] = "Moldes Bump (R$3,90)";
            }
        }
    }
    $bumpsStr = implode(', ', $bumpsList);

    // Variável de controle para sabermos se devemos somar nas métricas
    $shouldSumMetrics = false;
    
    // Captura UTMs de forma resiliente do webhook da Wiapy
    $utmSource = isset($data['tracking']['utm_source']) ? $data['tracking']['utm_source'] : (isset($data['checkout']['utm_source']) ? $data['checkout']['utm_source'] : (isset($data['utm_source']) ? $data['utm_source'] : ''));
    $utmCampaign = isset($data['tracking']['utm_campaign']) ? $data['tracking']['utm_campaign'] : (isset($data['checkout']['utm_campaign']) ? $data['checkout']['utm_campaign'] : (isset($data['utm_campaign']) ? $data['utm_campaign'] : ''));
    $utmAdset = isset($data['tracking']['utm_adset']) ? $data['tracking']['utm_adset'] : (isset($data['checkout']['utm_adset']) ? $data['checkout']['utm_adset'] : (isset($data['utm_adset']) ? $data['utm_adset'] : ''));
    $utmAd = isset($data['tracking']['utm_ad']) ? $data['tracking']['utm_ad'] : (isset($data['checkout']['utm_ad']) ? $data['checkout']['utm_ad'] : (isset($data['utm_ad']) ? $data['utm_ad'] : (isset($data['tracking']['utm_content']) ? $data['tracking']['utm_content'] : (isset($data['checkout']['utm_content']) ? $data['checkout']['utm_content'] : ''))));
    
    if ($existingKey !== -1) {
        // Transação já existe no extrato
        $oldTx = $dashboardData['transactions'][$existingKey];
        if ($oldTx['status'] === "Pendente" && $status === "Pago") {
            // Transação virou PAGA! Atualiza status no extrato e sinaliza soma das métricas
            $dashboardData['transactions'][$existingKey]['status'] = "Pago";
            $shouldSumMetrics = true;
            
            // Corrige valores líquidos e taxas que podem ter sido recalculados
            $dashboardData['transactions'][$existingKey]['bruto'] = $amount;
            $dashboardData['transactions'][$existingKey]['liquido'] = $liq;
            $dashboardData['transactions'][$existingKey]['bumps'] = $bumpsStr;
        }
    } else {
        // Nova transação no extrato!
        array_unshift($dashboardData['transactions'], [
            "id" => $txId,
            "data_id" => $txId,
            "data" => $localDateStr,
            "cliente" => $customerName,
            "produto" => $productTitle,
            "bumps" => $bumpsStr,
            "forma" => $forma,
            "bruto" => $amount,
            "liquido" => $liq,
            "status" => $status,
            "utm_source" => $utmSource,
            "utm_campaign" => $utmCampaign,
            "utm_adset" => $utmAdset,
            "utm_ad" => $utmAd
        ]);
        
        // Se ela já entrou como Pago, soma diretamente
        if ($status === "Pago") {
            $shouldSumMetrics = true;
        }
    }
    
    // Realiza as somas nas métricas se a transação acabou de ser PAGA
    if ($shouldSumMetrics) {
        // 1. Atualiza os dados diários do dia correspondente
        if (isset($dashboardData['days'][$day])) {
            $dayData = &$dashboardData['days'][$day];
            $dayData['bruto'] += $amount;
            $dayData['taxa_gateway'] += $fee;
            $dayData['liquido'] += $liq;
            $dayData['funnel']['vendas'] += 1;
            
            $dayData['orderbumps']['whatsapp'] += $bumpWhats;
            $dayData['orderbumps']['cadernos'] += $bumpCadernos;
            $dayData['orderbumps']['moldes'] += $bumpMoldes;
            
            // Recalcula métricas diárias
            $dayData['lucro_liquido'] = $dayData['bruto'] - $dayData['taxa_gateway'] - $dayData['gasto_real_ads'];
            $dayData['roi'] = $dayData['gasto_real_ads'] > 0 ? ($dayData['lucro_liquido'] / $dayData['gasto_real_ads']) : 0;
            $dayData['aov'] = $dayData['bruto'] / $dayData['funnel']['vendas'];
            
            $totalBumpsDay = $dayData['orderbumps']['whatsapp'] + $dayData['orderbumps']['cadernos'] + $dayData['orderbumps']['moldes'];
            $dayData['bump_take_rate'] = $totalBumpsDay / $dayData['funnel']['vendas'];
        }
        
        // 2. Atualiza o consolidado
        $cons = &$dashboardData['consolidated'];
        $cons['bruto'] += $amount;
        $cons['taxa_gateway'] += $fee;
        $cons['liquido'] += $liq;
        $cons['funnel']['vendas'] += 1;
        
        $cons['orderbumps']['whatsapp'] += $bumpWhats;
        $cons['orderbumps']['cadernos'] += $bumpCadernos;
        $cons['orderbumps']['moldes'] += $bumpMoldes;
        
        $cons['lucro_liquido'] = $cons['bruto'] - $cons['taxa_gateway'] - $cons['gasto_real_ads'];
        $cons['roi'] = $cons['gasto_real_ads'] > 0 ? ($cons['lucro_liquido'] / $cons['gasto_real_ads']) : 0;
        $cons['aov'] = $cons['bruto'] / $cons['funnel']['vendas'];
        
        $totalBumpsCons = $cons['orderbumps']['whatsapp'] + $cons['orderbumps']['cadernos'] + $cons['orderbumps']['moldes'];
        $cons['bump_take_rate'] = $totalBumpsCons / $cons['funnel']['vendas'];
    }
    
    // Truncate and write updated JSON
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($dashboardData, JSON_PRETTY_PRINT));
    fflush($fp);
    
    // Release lock and close
    flock($fp, LOCK_UN);
    fclose($fp);
}

http_response_code(200);
echo json_encode(["status" => "success", "message" => "Webhook processed successfully."]);
