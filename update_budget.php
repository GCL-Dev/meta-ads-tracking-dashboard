<?php
header('Content-Type: application/json');
session_start();

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    echo json_encode(['status' => 'error', 'message' => 'NÃ£o autorizado']);
    exit;
}

$csrfToken = $_GET['csrf_token'] ?? '';
if ($csrfToken !== ($_SESSION['csrf_token'] ?? '')) {
    echo json_encode(['status' => 'error', 'message' => 'CSRF Token invÃ¡lido']);
    exit;
}

$id = $_GET['id'] ?? '';
$type = $_GET['type'] ?? 'campaign'; // campaign ou adset
$budget = floatval($_GET['budget'] ?? 0);

if (!$id || $budget <= 0) {
    echo json_encode(['status' => 'error', 'message' => 'ParÃ¢metros invÃ¡lidos']);
    exit;
}

// Meta Ads API espera o orÃ§amento em centavos (inteiro)
$budgetCentavos = intval($budget * 100);

$fbToken = getenv("META_ACCESS_TOKEN") ?: "";

// Chamada para a API do Meta Ads para atualizar daily_budget
$url = "https://graph.facebook.com/v19.0/{$id}";
$data = [
    'daily_budget' => $budgetCentavos,
    'access_token' => $fbToken
];

$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $url);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

$resDecoded = json_decode($response, true);

if ($httpCode === 200 && isset($resDecoded['success']) && $resDecoded['success'] === true) {
    // Atualiza o arquivo local JSON para refletir o orÃ§amento imediatamente
    $dataPath = __DIR__ . '/dashboard_data.json';
    if (file_exists($dataPath)) {
        $fp = fopen($dataPath, 'c+');
        if (!$fp) {
            echo json_encode(['status' => 'error', 'message' => 'Failed to open database file']);
            exit;
        }
        flock($fp, LOCK_EX);
        rewind($fp);
        $fileSize = filesize($dataPath);
        $content = $fileSize > 0 ? fread($fp, $fileSize) : '{}';
        $json = json_decode($content, true) ?: array();
        
        // FunÃ§Ã£o para atualizar na hierarquia de campanhas/adsets
        if ($type === 'campaign') {
            if (isset($json['consolidated']['ads_hierarchy'])) {
                foreach ($json['consolidated']['ads_hierarchy'] as &$camp) {
                    if ($camp['id'] === $id) {
                        $camp['budget'] = $budget;
                    }
                }
            }
            if (isset($json['days'])) {
                foreach ($json['days'] as &$day) {
                    if (isset($day['ads_hierarchy'])) {
                        foreach ($day['ads_hierarchy'] as &$camp) {
                            if ($camp['id'] === $id) {
                                $camp['budget'] = $budget;
                            }
                        }
                    }
                }
            }
        } else if ($type === 'adset') {
            if (isset($json['consolidated']['ads_hierarchy'])) {
                foreach ($json['consolidated']['ads_hierarchy'] as &$camp) {
                    if (isset($camp['adsets'])) {
                        foreach ($camp['adsets'] as &$adset) {
                            if ($adset['id'] === $id) {
                                $adset['budget'] = $budget;
                            }
                        }
                    }
                }
            }
            if (isset($json['days'])) {
                foreach ($json['days'] as &$day) {
                    if (isset($day['ads_hierarchy'])) {
                        foreach ($day['ads_hierarchy'] as &$camp) {
                            if (isset($camp['adsets'])) {
                                foreach ($camp['adsets'] as &$adset) {
                                    if ($adset['id'] === $id) {
                                        $adset['budget'] = $budget;
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
        
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($json, JSON_PRETTY_PRINT));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
    }
    
    echo json_encode(['status' => 'success', 'message' => 'OrÃ§amento atualizado com sucesso no Meta Ads e em cache local']);
} else {
    $msg = isset($resDecoded['error']['message']) ? $resDecoded['error']['message'] : 'Erro na API do Facebook Ads';
    echo json_encode(['status' => 'error', 'message' => $msg]);
}

