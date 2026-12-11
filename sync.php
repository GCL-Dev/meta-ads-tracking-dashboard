<?php
header('Content-Type: application/json');

// Habilita exibiÃ§Ã£o de erros para debug se necessÃ¡rio
error_reporting(0);
ini_set('display_errors', 0);

$subdomain = isset($_GET['subdomain']) ? trim($_GET['subdomain']) : '';
$subdomain = preg_replace('/[^a-zA-Z0-9-]/', '', strtolower($subdomain));

$fbToken = getenv("META_ACCESS_TOKEN") ?: "";
$adAccountId = getenv("META_AD_ACCOUNT_ID") ?: "act_YOUR_ACCOUNT_ID";
$targetPixelId = "";

$configsFile = __DIR__ . '/dashboards_config.json';
if (!empty($subdomain) && file_exists($configsFile)) {
    $configs = json_decode(file_get_contents($configsFile), true) ?: array();
    if (isset($configs[$subdomain])) {
        if (!empty($configs[$subdomain]['token'])) {
            $fbToken = $configs[$subdomain]['token'];
        }
        if (!empty($configs[$subdomain]['account_id'])) {
            $adAccountId = $configs[$subdomain]['account_id'];
        }
        if (!empty($configs[$subdomain]['pixel_id'])) {
            $targetPixelId = $configs[$subdomain]['pixel_id'];
        }
    }
}

// 1. Fetch Facebook Account Data
$urlAccount = "https://graph.facebook.com/v19.0/{$adAccountId}?fields=balance,funding_source_details,spend_cap,amount_spent&access_token={$fbToken}";
$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $urlAccount);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
$resAccount = curl_exec($ch);
curl_close($ch);

$accData = json_decode($resAccount, true);

function curl_get_paginated($url) {
    $allData = array();
    $currentUrl = $url;
    
    while ($currentUrl) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $currentUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        $response = curl_exec($ch);
        curl_close($ch);
        
        $parsed = json_decode($response, true);
        if ($parsed && isset($parsed['data']) && is_array($parsed['data'])) {
            $allData = array_merge($allData, $parsed['data']);
        }
        
        if ($parsed && isset($parsed['paging']['next'])) {
            $currentUrl = $parsed['paging']['next'];
        } else {
            $currentUrl = null;
        }
    }
    
    return $allData;
}

// 2. Fetch Facebook Insights (Daily)
$timeRange = json_encode(array("since" => "2026-07-01", "until" => "2026-07-31"));
$urlInsights = "https://graph.facebook.com/v19.0/{$adAccountId}/insights?fields=spend,inline_link_clicks,impressions,actions&time_range=" . urlencode($timeRange) . "&time_increment=1&limit=1000&access_token={$fbToken}";
$insightsData = array('data' => curl_get_paginated($urlInsights));

// 3. Fetch Facebook Hierarchy Insights (level=ad, day-by-day in batch)
date_default_timezone_set('America/Sao_Paulo');
$todayDay = intval(date('d'));
$activeDays = [];
for ($d = 2; $d <= $todayDay; $d++) {
    $activeDays[] = $d;
}

$dateStrToday = sprintf("2026-07-%02d", $todayDay);
$timeRangeFull = json_encode(array("since" => "2026-07-02", "until" => $dateStrToday));
$urlHierarchyCombined = "https://graph.facebook.com/v19.0/{$adAccountId}/insights?fields=campaign_name,campaign_id,adset_name,adset_id,ad_name,ad_id,spend,inline_link_clicks,impressions,actions&time_range=" . urlencode($timeRangeFull) . "&level=ad&time_increment=1&limit=1000&access_token={$fbToken}";
$hierarchyData = array('data' => curl_get_paginated($urlHierarchyCombined));

// 4. Fetch Facebook Ads real-time active status structure (limit expanded to 1000 and requesting budgets, fully paginated)
$urlStructure = "https://graph.facebook.com/v19.0/{$adAccountId}/ads?fields=id,name,status,adset{id,name,status,daily_budget,lifetime_budget,promoted_object},campaign{id,name,status,daily_budget,lifetime_budget}&limit=1000&access_token={$fbToken}";
$structureData = array('data' => curl_get_paginated($urlStructure));

// Process metadata
$balanceDisplay = "R$ 0,00";
$spendCap = 0;
$amountSpent = 0;
$limitRemaining = 0;

if ($accData) {
    $funding = isset($accData['funding_source_details']) ? $accData['funding_source_details'] : array();
    $display = isset($funding['display_string']) ? $funding['display_string'] : '';
    
    if (strpos($display, 'R$') !== false) {
        preg_match('/R\$\s*([\d,.]+)/', $display, $matches);
        if (isset($matches[1])) {
            $balanceDisplay = "R$ " . $matches[1];
        } else {
            $balanceDisplay = $display;
        }
    } else {
        $bal = floatval(isset($accData['balance']) ? $accData['balance'] : 0) / 100;
        $balanceDisplay = "R$ " . number_format($bal, 2, ',', '.');
    }
    
    $spendCap = floatval(isset($accData['spend_cap']) ? $accData['spend_cap'] : 0) / 100;
    $amountSpent = floatval(isset($accData['amount_spent']) ? $accData['amount_spent'] : 0) / 100;
    $limitRemaining = $spendCap - $amountSpent;
    if ($limitRemaining < 0) $limitRemaining = 0;
}

$fbInsights = array();
if ($insightsData && isset($insightsData['data'])) {
    foreach ($insightsData['data'] as $item) {
        $dateParts = explode('-', $item['date_start']);
        $day = intval($dateParts[2]);
        
        $lpViews = 0;
        $checkouts = 0;
        if (isset($item['actions']) && is_array($item['actions'])) {
            foreach ($item['actions'] as $act) {
                if ($act['action_type'] === 'landing_page_view') {
                    $lpViews = intval($act['value']);
                }
                if ($act['action_type'] === 'initiate_checkout') {
                    $checkouts = intval($act['value']);
                }
            }
        }
        
        $fbInsights[$day] = array(
            'spend' => floatval(isset($item['spend']) ? $item['spend'] : 0),
            'clicks' => intval(isset($item['inline_link_clicks']) ? $item['inline_link_clicks'] : 0),
            'impressions' => intval(isset($item['impressions']) ? $item['impressions'] : 0),
            'visitas_lp' => $lpViews,
            'checkouts' => $checkouts
        );
    }
}

// Read and update the correct dashboard data file with flock lock
$jsonPath = empty($subdomain) ? (__DIR__ . '/dashboard_data.json') : (__DIR__ . "/dashboard_data_{$subdomain}.json");
if (file_exists($jsonPath)) {
    $fp = fopen($jsonPath, 'c+');
    if (!$fp) {
        echo json_encode(array('status' => 'error', 'message' => 'Failed to open database file'));
        exit;
    }
    
    // Acquire exclusive lock
    flock($fp, LOCK_EX);
    
    rewind($fp);
    $fileSize = filesize($jsonPath);
    $content = $fileSize > 0 ? fread($fp, $fileSize) : '{}';
    $currentJson = json_decode($content, true) ?: array();
    
    // Update facebook account metadata
    $currentJson['facebook_account'] = array(
        'balance_display' => $balanceDisplay,
        'spend_cap' => $spendCap,
        'amount_spent' => $amountSpent,
        'limit_remaining' => $limitRemaining
    );
    
    // Update daily Ads metrics
    foreach ($activeDays as $d) {
        if (!isset($currentJson['days'][$d])) {
            $currentJson['days'][$d] = array(
                'bruto' => 0,
                'taxa_gateway' => 0,
                'liquido' => 0,
                'gasto_ads' => 0,
                'gasto_real_ads' => 0,
                'cliques' => 0,
                'lucro_liquido' => 0,
                'roi' => 0,
                'aov' => 0,
                'bump_take_rate' => 0,
                'funnel' => array('cliques' => 0, 'visitas_lp' => 0, 'checkouts' => 0, 'pendentes' => 0, 'vendas' => 0),
                'orderbumps' => array('whatsapp' => 0, 'cadernos' => 0, 'moldes' => 0),
                'sales_by_hour' => array_fill(0, 24, 0),
                'sales_by_day_of_week' => array_fill(0, 7, 0),
                'ads_hierarchy' => array()
            );
        }
        
        $fbDay = isset($fbInsights[$d]) ? $fbInsights[$d] : array('spend' => 0, 'clicks' => 0, 'impressions' => 0, 'visitas_lp' => 0, 'checkouts' => 0);
        
        $currentJson['days'][$d]['cliques'] = $fbDay['clicks'];
        $currentJson['days'][$d]['gasto_ads'] = $fbDay['spend'];
        $currentJson['days'][$d]['gasto_real_ads'] = $fbDay['spend'] * 1.1215;
        
        $currentJson['days'][$d]['funnel']['cliques'] = $fbDay['clicks'];
        if ($fbDay['visitas_lp'] > 0) {
            $currentJson['days'][$d]['funnel']['visitas_lp'] = $fbDay['visitas_lp'];
        }
        if ($fbDay['checkouts'] > 0) {
            $currentJson['days'][$d]['funnel']['checkouts'] = $fbDay['checkouts'];
        }
        
        // Recalculate profit and ROI
        $currentJson['days'][$d]['lucro_liquido'] = $currentJson['days'][$d]['bruto'] - $currentJson['days'][$d]['taxa_gateway'] - $currentJson['days'][$d]['gasto_real_ads'];
        $currentJson['days'][$d]['roi'] = $currentJson['days'][$d]['gasto_real_ads'] > 0 ? ($currentJson['days'][$d]['lucro_liquido'] / $currentJson['days'][$d]['gasto_real_ads']) : 0;
        $currentJson['days'][$d]['aov'] = $currentJson['days'][$d]['funnel']['vendas'] > 0 ? ($currentJson['days'][$d]['bruto'] / $currentJson['days'][$d]['funnel']['vendas']) : 0;
    }
    
    // Recalculate Consolidated
    $consolidated = array(
        'bruto' => 0, 'taxa_gateway' => 0, 'liquido' => 0, 'gasto_ads' => 0, 'gasto_real_ads' => 0, 'cliques' => 0,
        'lucro_liquido' => 0, 'roi' => 0, 'aov' => 0, 'bump_take_rate' => 0,
        'funnel' => array('cliques' => 0, 'visitas_lp' => 0, 'checkouts' => 0, 'pendentes' => 0, 'vendas' => 0),
        'orderbumps' => array('whatsapp' => 0, 'cadernos' => 0, 'moldes' => 0),
        'sales_by_hour' => array_fill(0, 24, 0),
        'sales_by_day_of_week' => array_fill(0, 7, 0)
    );
    
    foreach ($activeDays as $d) {
        if (isset($currentJson['days'][$d])) {
            $dayData = $currentJson['days'][$d];
            $consolidated['bruto'] += $dayData['bruto'];
            $consolidated['taxa_gateway'] += $dayData['taxa_gateway'];
            $consolidated['liquido'] += $dayData['liquido'];
            $consolidated['gasto_ads'] += $dayData['gasto_ads'];
            $consolidated['gasto_real_ads'] += $dayData['gasto_real_ads'];
            $consolidated['cliques'] += $dayData['cliques'];
            
            $consolidated['funnel']['cliques'] += $dayData['funnel']['cliques'];
            $consolidated['funnel']['visitas_lp'] += $dayData['funnel']['visitas_lp'];
            $consolidated['funnel']['checkouts'] += $dayData['funnel']['checkouts'];
            $consolidated['funnel']['pendentes'] += $dayData['funnel']['pendentes'];
            $consolidated['funnel']['vendas'] += $dayData['funnel']['vendas'];
            
            $consolidated['orderbumps']['whatsapp'] += $dayData['orderbumps']['whatsapp'];
            $consolidated['orderbumps']['cadernos'] += $dayData['orderbumps']['cadernos'];
            $consolidated['orderbumps']['moldes'] += $dayData['orderbumps']['moldes'];
            
            for ($h = 0; $h < 24; $h++) {
                $consolidated['sales_by_hour'][$h] += $dayData['sales_by_hour'][$h];
            }
            for ($w = 0; $w < 7; $w++) {
                $consolidated['sales_by_day_of_week'][$w] += $dayData['sales_by_day_of_week'][$w];
            }
        }
    }
    
    $consolidated['lucro_liquido'] = $consolidated['bruto'] - $consolidated['taxa_gateway'] - $consolidated['gasto_real_ads'];
    $consolidated['roi'] = $consolidated['gasto_real_ads'] > 0 ? ($consolidated['lucro_liquido'] / $consolidated['gasto_real_ads']) : 0;
    $consolidated['aov'] = $consolidated['funnel']['vendas'] > 0 ? ($consolidated['bruto'] / $consolidated['funnel']['vendas']) : 0;
    
    $totalBumpsCons = $consolidated['orderbumps']['whatsapp'] + $consolidated['orderbumps']['cadernos'] + $consolidated['orderbumps']['moldes'];
    $consolidated['bump_take_rate'] = $consolidated['funnel']['vendas'] > 0 ? ($totalBumpsCons / $consolidated['funnel']['vendas']) : 0;
    
    // 3. ConstrÃ³i mapa rÃ¡pido de status e orÃ§amentos operacionais reais da Meta Ads
    $statusMap = array('campaigns' => array(), 'adsets' => array(), 'ads' => array());
    $fbStructureList = (isset($structureData['data']) && is_array($structureData['data'])) ? $structureData['data'] : array();
    foreach ($fbStructureList as $item) {
        if (isset($item['adset'])) {
            $adsetId = $item['adset']['id'];
            
            // FILTRO DE PIXEL: se o subdomÃ­nio exige pixel especÃ­fico, descarta conjuntos com pixels diferentes
            if (!empty($targetPixelId)) {
                $adsetPixel = isset($item['adset']['promoted_object']['pixel_id']) ? $item['adset']['promoted_object']['pixel_id'] : '';
                if (!empty($adsetPixel) && $adsetPixel !== $targetPixelId) {
                    continue; // Pula este anÃºncio pois otimiza outro pixel
                }
            }
            
            $statusMap['adsets'][$adsetId] = array(
                'status' => $item['adset']['status'],
                'budget' => isset($item['adset']['daily_budget']) ? floatval($item['adset']['daily_budget'])/100 : (isset($item['adset']['lifetime_budget']) ? floatval($item['adset']['lifetime_budget'])/100 : 0)
            );
        }
        
        $statusMap['ads'][$item['id']] = array(
            'status' => $item['status']
        );
        
        if (isset($item['campaign'])) {
            $campId = $item['campaign']['id'];
            $statusMap['campaigns'][$campId] = array(
                'status' => $item['campaign']['status'],
                'budget' => isset($item['campaign']['daily_budget']) ? floatval($item['campaign']['daily_budget'])/100 : (isset($item['campaign']['lifetime_budget']) ? floatval($item['campaign']['lifetime_budget'])/100 : 0)
            );
        }
    }

    // FunÃ§Ã£o auxiliar PHP para estruturar a Ã¡rvore de ROI por criativo de forma dinÃ¢mica
    function buildHierarchy($insightsList, $txList, $statusMap) {
        $campaignMap = array();
        
        // 1. Monta a hierarquia a partir do insights do Facebook
        foreach ($insightsList as $item) {
            $cId = $item['campaign_id'];
            $sId = $item['adset_id'];
            $aId = $item['ad_id'];
            
            // FILTRAGEM DE EXCLUÃDOS: se a campanha, conjunto ou anÃºncio nÃ£o constar no statusMap, foi excluÃ­da
            if (!isset($statusMap['campaigns'][$cId]) || !isset($statusMap['adsets'][$sId]) || !isset($statusMap['ads'][$aId])) {
                continue; // Pula entidades excluÃ­das!
            }
            
            if (!isset($campaignMap[$cId])) {
                $campaignMap[$cId] = array(
                    'id' => $cId,
                    'name' => $item['campaign_name'],
                    'status' => isset($statusMap['campaigns'][$cId]['status']) ? $statusMap['campaigns'][$cId]['status'] : "ACTIVE",
                    'budget' => isset($statusMap['campaigns'][$cId]['budget']) ? $statusMap['campaigns'][$cId]['budget'] : 0,
                    'spend' => 0,
                    'clicks' => 0,
                    'impressions' => 0,
                    'vendas' => 0,
                    'bruto' => 0,
                    'liquido' => 0,
                    'pixel_purchases' => 0,
                    'adsets' => array()
                );
            }
            
            if (!isset($campaignMap[$cId]['adsets'][$sId])) {
                $campaignMap[$cId]['adsets'][$sId] = array(
                    'id' => $sId,
                    'name' => $item['adset_name'],
                    'status' => isset($statusMap['adsets'][$sId]['status']) ? $statusMap['adsets'][$sId]['status'] : "ACTIVE",
                    'budget' => isset($statusMap['adsets'][$sId]['budget']) ? $statusMap['adsets'][$sId]['budget'] : 0,
                    'spend' => 0,
                    'clicks' => 0,
                    'impressions' => 0,
                    'vendas' => 0,
                    'bruto' => 0,
                    'liquido' => 0,
                    'pixel_purchases' => 0,
                    'ads' => array()
                );
            }
            
            if (!isset($campaignMap[$cId]['adsets'][$sId]['ads'][$aId])) {
                $campaignMap[$cId]['adsets'][$sId]['ads'][$aId] = array(
                    'id' => $aId,
                    'name' => $item['ad_name'],
                    'status' => isset($statusMap['ads'][$aId]['status']) ? $statusMap['ads'][$aId]['status'] : "ACTIVE",
                    'spend' => 0,
                    'clicks' => 0,
                    'impressions' => 0,
                    'vendas' => 0,
                    'bruto' => 0,
                    'liquido' => 0,
                    'pixel_purchases' => 0
                );
            }
            
            $spendVal = floatval(isset($item['spend']) ? $item['spend'] : 0); // Sem imposto na tabela de campanhas
            $clicksVal = intval(isset($item['inline_link_clicks']) ? $item['inline_link_clicks'] : 0);
            $impressionsVal = intval(isset($item['impressions']) ? $item['impressions'] : 0);
            
            $campaignMap[$cId]['adsets'][$sId]['ads'][$aId]['spend'] += $spendVal;
            $campaignMap[$cId]['adsets'][$sId]['ads'][$aId]['clicks'] += $clicksVal;
            $campaignMap[$cId]['adsets'][$sId]['ads'][$aId]['impressions'] += $impressionsVal;
            
            $campaignMap[$cId]['adsets'][$sId]['spend'] += $spendVal;
            $campaignMap[$cId]['adsets'][$sId]['clicks'] += $clicksVal;
            $campaignMap[$cId]['adsets'][$sId]['impressions'] += $impressionsVal;
            
            $campaignMap[$cId]['spend'] += $spendVal;
            $campaignMap[$cId]['clicks'] += $clicksVal;
            $campaignMap[$cId]['impressions'] += $impressionsVal;
        }

        // 2. Atribui transaÃ§Ãµes pagas da Wiapy diretamente com base nos parÃ¢metros UTM
        foreach ($txList as $t) {
            if ($t['status'] !== 'Pago') {
                continue;
            }
            
            $brutoVal = floatval($t['bruto']);
            $liquidoVal = floatval($t['liquido']);
            
            $utmCampStr = isset($t['utm_campaign']) ? $t['utm_campaign'] : '';
            $utmAdsetStr = isset($t['utm_adset']) ? $t['utm_adset'] : '';
            $utmAdStr = isset($t['utm_ad']) ? $t['utm_ad'] : '';
            
            $campIdUtm = '';
            $adsetIdUtm = '';
            $adIdUtm = '';
            
            if (strpos($utmCampStr, '|') !== false) {
                $parts = explode('|', $utmCampStr);
                $campIdUtm = trim(end($parts));
            }
            if (strpos($utmAdsetStr, '|') !== false) {
                $parts = explode('|', $utmAdsetStr);
                $adsetIdUtm = trim(end($parts));
            }
            if (strpos($utmAdStr, '|') !== false) {
                $parts = explode('|', $utmAdStr);
                $adIdUtm = trim(end($parts));
            }
            
            if (empty($campIdUtm) && !empty($utmCampStr)) $campIdUtm = trim($utmCampStr);
            if (empty($adsetIdUtm) && !empty($utmAdsetStr)) $adsetIdUtm = trim($utmAdsetStr);
            if (empty($adIdUtm) && !empty($utmAdStr)) $adIdUtm = trim($utmAdStr);
            
            $attributed = false;
            
            // MÃ©todo 1: Match por Ad ID
            if (!empty($adIdUtm)) {
                foreach ($campaignMap as $cId => &$camp) {
                    foreach ($camp['adsets'] as $sId => &$adset) {
                        if (isset($adset['ads'][$adIdUtm])) {
                            $adset['ads'][$adIdUtm]['vendas']++;
                            $adset['ads'][$adIdUtm]['bruto'] += $brutoVal;
                            $adset['ads'][$adIdUtm]['liquido'] += $liquidoVal;
                            
                            $adset['vendas']++;
                            $adset['bruto'] += $brutoVal;
                            $adset['liquido'] += $liquidoVal;
                            
                            $camp['vendas']++;
                            $camp['bruto'] += $brutoVal;
                            $camp['liquido'] += $liquidoVal;
                            $attributed = true;
                            break 2;
                        }
                    }
                }
            }
            
            // MÃ©todo 2: Match por Adset ID
            if (!$attributed && !empty($adsetIdUtm)) {
                foreach ($campaignMap as $cId => &$camp) {
                    if (isset($camp['adsets'][$adsetIdUtm])) {
                        $camp['adsets'][$adsetIdUtm]['vendas']++;
                        $camp['adsets'][$adsetIdUtm]['bruto'] += $brutoVal;
                        $camp['adsets'][$adsetIdUtm]['liquido'] += $liquidoVal;
                        
                        $camp['vendas']++;
                        $camp['bruto'] += $brutoVal;
                        $camp['liquido'] += $liquidoVal;
                        
                        $attributed = true;
                        break;
                    }
                }
            }
            
            // MÃ©todo 3: Match por Campaign ID ou Nome da Campanha
            if (!$attributed && !empty($campIdUtm)) {
                if (isset($campaignMap[$campIdUtm])) {
                    $campaignMap[$campIdUtm]['vendas']++;
                    $campaignMap[$campIdUtm]['bruto'] += $brutoVal;
                    $campaignMap[$campIdUtm]['liquido'] += $liquidoVal;
                    $attributed = true;
                } else {
                    foreach ($campaignMap as $cId => &$camp) {
                        if (strcasecmp(trim($camp['name']), trim($campIdUtm)) === 0) {
                            $camp['vendas']++;
                            $camp['bruto'] += $brutoVal;
                            $camp['liquido'] += $liquidoVal;
                            $attributed = true;
                            break;
                        }
                    }
                }
            }
        }
        
        $adsHierarchyArray = array();
        foreach ($campaignMap as $cId => $camp) {
            if (empty($camp['adsets'])) {
                continue; // Pula campanhas sem conjuntos de anÃºncios (devido Ã  filtragem de pixel)
            }
            $adsetsArray = array();
            foreach ($camp['adsets'] as $sId => $adset) {
                $adsArray = array_values($adset['ads']);
                $adset['ads'] = $adsArray;
                $adsetsArray[] = $adset;
            }
            $camp['adsets'] = $adsetsArray;
            $adsHierarchyArray[] = $camp;
        }
        
        return $adsHierarchyArray;
    }

    $fbHierarchyList = (isset($hierarchyData['data']) && is_array($hierarchyData['data'])) ? $hierarchyData['data'] : array();

    // 4. Cria a ads_hierarchy consolidada (TOTAL)
    $consolidatedHierarchy = buildHierarchy($fbHierarchyList, $currentJson['transactions'], $statusMap);
    $consolidated['ads_hierarchy'] = $consolidatedHierarchy;

    // 5. Cria a ads_hierarchy para cada dia civil individual
    foreach ($activeDays as $d) {
        if (isset($currentJson['days'][$d])) {
            $dailyInsights = array();
            foreach ($fbHierarchyList as $item) {
                $dateParts = explode('-', $item['date_start']);
                $dayVal = intval($dateParts[2]);
                if ($dayVal === $d) {
                    $dailyInsights[] = $item;
                }
            }
            
            $dailyTx = array();
            foreach ($currentJson['transactions'] as $t) {
                $dateParts = explode('/', explode(' ', $t['data'])[0]);
                $dayVal = intval($dateParts[0]);
                if ($dayVal === $d) {
                    $dailyTx[] = $t;
                }
            }
            
            $currentJson['days'][$d]['ads_hierarchy'] = buildHierarchy($dailyInsights, $dailyTx, $statusMap);
        }
    }
    $currentJson['consolidated'] = $consolidated;
    
    // Truncate and write data
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($currentJson, JSON_PRETTY_PRINT));
    fflush($fp);
    
    // Unlock and close
    flock($fp, LOCK_UN);
    fclose($fp);
    
    echo json_encode(array('status' => 'success', 'message' => 'Dashboard data synced with Facebook Ads API successfully'));
} else {
    echo json_encode(array('status' => 'error', 'message' => 'dashboard_data.json not found'));
}

