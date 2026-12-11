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

$campaignId = $_GET['id'] ?? '';
$status = $_GET['status'] ?? '';

if (!$campaignId || !$status) {
    echo json_encode(['status' => 'error', 'message' => 'ParÃ¢metros ausentes']);
    exit;
}

if ($status !== 'ACTIVE' && $status !== 'PAUSED') {
    echo json_encode(['status' => 'error', 'message' => 'Status invÃ¡lido']);
    exit;
}

$fbToken = getenv("META_ACCESS_TOKEN") ?: "";

// Chamada para a API de GrÃ¡ficos do Meta Ads
$url = "https://graph.facebook.com/v19.0/{$campaignId}";
$data = [
    'status' => $status,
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

if ($httpCode === 200) {
    // Atualiza o arquivo local JSON para refletir o status imediatamente sem precisar sincronizar tudo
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
        
        $type = $_GET['type'] ?? 'campaign';
        
        // Atualiza a hierarquia consolidada
        if (isset($json['consolidated']['ads_hierarchy'])) {
            foreach ($json['consolidated']['ads_hierarchy'] as &$camp) {
                if ($type === 'campaign' && $camp['id'] === $campaignId) {
                    $camp['status'] = $status;
                }
                if (isset($camp['adsets'])) {
                    foreach ($camp['adsets'] as &$adset) {
                        if ($type === 'adset' && $adset['id'] === $campaignId) {
                            $adset['status'] = $status;
                        }
                        if (isset($adset['ads'])) {
                            foreach ($adset['ads'] as &$ad) {
                                if ($type === 'ad' && $ad['id'] === $campaignId) {
                                    $ad['status'] = $status;
                                }
                            }
                        }
                    }
                }
            }
        }
        
        // Atualiza a hierarquia dos dias individuais
        if (isset($json['days'])) {
            foreach ($json['days'] as &$day) {
                if (isset($day['ads_hierarchy'])) {
                    foreach ($day['ads_hierarchy'] as &$camp) {
                        if ($type === 'campaign' && $camp['id'] === $campaignId) {
                            $camp['status'] = $status;
                        }
                        if (isset($camp['adsets'])) {
                            foreach ($camp['adsets'] as &$adset) {
                                if ($type === 'adset' && $adset['id'] === $campaignId) {
                                    $adset['status'] = $status;
                                }
                                if (isset($adset['ads'])) {
                                    foreach ($adset['ads'] as &$ad) {
                                        if ($type === 'ad' && $ad['id'] === $campaignId) {
                                            $ad['status'] = $status;
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
        
        // Truncate and write
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($json, JSON_PRETTY_PRINT));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
    }
    
    echo json_encode(['status' => 'success', 'message' => "Entidade atualizada para {$status} com sucesso!"]);
} else {
    $err = json_decode($response, true);
    $errMsg = $err['error']['message'] ?? 'Erro desconhecido na API do Facebook.';
    echo json_encode(['status' => 'error', 'message' => $errMsg]);
}

