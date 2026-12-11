<?php
session_start();
date_default_timezone_set('America/Sao_Paulo');

// ConfiguraÃ§Ãµes do Failsafe/Login
$target_user = getenv("DASHBOARD_USER") ?: "admin";
$target_pass = getenv("DASHBOARD_PASS") ?: "change-me";

// Gera Token CSRF
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$ip = $_SERVER['REMOTE_ADDR'];
if (isset($_SERVER['HTTP_CF_CONNECTING_IP'])) {
    $ip = $_SERVER['HTTP_CF_CONNECTING_IP'];
} elseif (isset($_SERVER['HTTP_X_FORWARDED_FOR'])) {
    $ip = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0];
}

// 1. Rate Limiting de Login por IP (MÃ¡ximo 5 falhas nos Ãºltimos 15 min)
$logFile = __DIR__ . '/access_logs.json';
$failed_attempts = 0;
if (file_exists($logFile)) {
    $logs = json_decode(file_get_contents($logFile), true) ?: [];
    $fifteen_minutes_ago = time() - (15 * 60);
    foreach ($logs as $log) {
        if ($log['ip'] === $ip && $log['status'] === 'Falha') {
            $log_time = strtotime(str_replace('/', '-', $log['timestamp']));
            if ($log_time > $fifteen_minutes_ago) {
                $failed_attempts++;
            }
        }
    }
}

if ($failed_attempts >= 5) {
    $rate_limit_blocked = true;
} else {
    $rate_limit_blocked = false;
}

// FunÃ§Ã£o para registrar logs de acessos desbloqueados e falhas
function log_access($username, $status) {
    global $logFile, $ip;
    $logs = [];
    if (file_exists($logFile)) {
        $logs = json_decode(file_get_contents($logFile), true) ?: [];
    }
    
    $logs[] = [
        'timestamp' => date('d/m/Y H:i:s'),
        'ip' => $ip,
        'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'Desconhecido',
        'username' => $username,
        'status' => $status
    ];
    
    // Limita o histÃ³rico a 50 registros para economizar espaÃ§o
    if (count($logs) > 50) {
        array_shift($logs);
    }
    
    file_put_contents($logFile, json_encode($logs, JSON_PRETTY_PRINT));
}

// 2. ValidaÃ§Ã£o do cookie "Lembrar de mim"
$tokensFile = __DIR__ . '/remember_tokens.json';
if (!isset($_SESSION['logged_in']) && isset($_COOKIE['remember_token'])) {
    $cookie_val = $_COOKIE['remember_token'];
    if (file_exists($tokensFile)) {
        $tokens = json_decode(file_get_contents($tokensFile), true) ?: [];
        $cookie_hash = hash('sha256', $cookie_val);
        if (isset($tokens[$cookie_hash])) {
            $token_data = $tokens[$cookie_hash];
            if (strtotime($token_data['expires']) > time()) {
                $_SESSION['logged_in'] = true;
                $_SESSION['user'] = $token_data['username'];
                log_access($token_data['username'], 'Sucesso (Lembrar-me)');
            } else {
                unset($tokens[$cookie_hash]);
                file_put_contents($tokensFile, json_encode($tokens, JSON_PRETTY_PRINT));
                setcookie('remember_token', '', time() - 3600, '/', '', true, true);
            }
        }
    }
}

// Processa Logout
if (isset($_GET['logout'])) {
    if (isset($_COOKIE['remember_token'])) {
        $cookie_val = $_COOKIE['remember_token'];
        if (file_exists($tokensFile)) {
            $tokens = json_decode(file_get_contents($tokensFile), true) ?: [];
            $cookie_hash = hash('sha256', $cookie_val);
            unset($tokens[$cookie_hash]);
            file_put_contents($tokensFile, json_encode($tokens, JSON_PRETTY_PRINT));
        }
        setcookie('remember_token', '', time() - 3600, '/', '', true, true);
    }
    session_destroy();
    header("Location: index.php");
    exit;
}

// Processa Login POST
$login_error = "";
if (isset($_POST['action']) && $_POST['action'] === 'login') {
    if ($rate_limit_blocked) {
        $login_error = "Muitas tentativas falhas. Acesso bloqueado por 15 minutos.";
    } else {
        $user = $_POST['username'] ?? '';
        $pass = $_POST['password'] ?? '';
        if ($user === $target_user && $pass === $target_pass) {
            session_regenerate_id(true);
            $_SESSION['logged_in'] = true;
            $_SESSION['user'] = $user;
            log_access($user, 'Sucesso');
            
            // Se marcou "Lembrar de mim", gera cookie
            if (isset($_POST['remember'])) {
                $raw_token = bin2hex(random_bytes(32));
                $expires_time = time() + (30 * 24 * 60 * 60); // 30 dias
                $expires_str = date('Y-m-d H:i:s', $expires_time);
                
                $tokens = [];
                if (file_exists($tokensFile)) {
                    $tokens = json_decode(file_get_contents($tokensFile), true) ?: [];
                }
                $token_hash = hash('sha256', $raw_token);
                $tokens[$token_hash] = [
                    'username' => $user,
                    'expires' => $expires_str
                ];
                file_put_contents($tokensFile, json_encode($tokens, JSON_PRETTY_PRINT));
                
                setcookie('remember_token', $raw_token, $expires_time, '/', '', true, true);
            }
            
            header("Location: index.php");
            exit;
        } else {
            log_access($user, 'Falha');
            $login_error = "UsuÃ¡rio ou senha incorretos.";
            $failed_attempts++;
            if ($failed_attempts >= 5) {
                $rate_limit_blocked = true;
                $login_error = "Muitas tentativas falhas. Acesso bloqueado por 15 minutos.";
            }
        }
    }
}

// Se nÃ£o estiver logado, exibe tela de login premium
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    ?>
    <!DOCTYPE html>
    <html lang="pt-BR">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Acesso Restrito - NearHub Space</title>
        <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
        <style>
            :root {
                --bg-color: #0b0b0e;
                --card-bg: rgba(20, 20, 27, 0.6);
                --card-border: rgba(255, 255, 255, 0.08);
                --text-main: #f3f4f6;
                --text-muted: #9ca3af;
                --primary: #8b5cf6;
                --primary-glow: rgba(139, 92, 246, 0.2);
                --danger: #ef4444;
            }
            * {
                box-sizing: border-box;
                margin: 0;
                padding: 0;
                font-family: 'Inter', sans-serif;
            }
            body {
                background-color: var(--bg-color);
                color: var(--text-main);
                min-height: 100vh;
                display: flex;
                align-items: center;
                justify-content: center;
                padding: 20px;
                background-image: 
                    radial-gradient(circle at 10% 20%, rgba(139, 92, 246, 0.12) 0%, transparent 40%),
                    radial-gradient(circle at 90% 80%, rgba(16, 185, 129, 0.08) 0%, transparent 40%);
            }
            .login-container {
                width: 100%;
                max-width: 440px;
                background: var(--card-bg);
                border: 1px solid var(--card-border);
                border-radius: 24px;
                padding: 40px;
                backdrop-filter: blur(16px);
                box-shadow: 0 10px 40px rgba(0, 0, 0, 0.5), 0 0 30px var(--primary-glow);
                text-align: center;
                animation: fadeIn 0.6s ease-out;
            }
            @keyframes fadeIn {
                from { opacity: 0; transform: translateY(15px); }
                to { opacity: 1; transform: translateY(0); }
            }
            .brand-logo {
                font-size: 28px;
                font-weight: 800;
                letter-spacing: -1px;
                background: linear-gradient(to right, #ffffff, #a78bfa);
                -webkit-background-clip: text;
                -webkit-text-fill-color: transparent;
                margin-bottom: 8px;
            }
            .brand-subtitle {
                font-size: 13px;
                color: var(--text-muted);
                margin-bottom: 32px;
            }
            .form-group {
                text-align: left;
                margin-bottom: 20px;
            }
            .form-group label {
                display: block;
                font-size: 11px;
                font-weight: 700;
                color: var(--text-muted);
                text-transform: uppercase;
                margin-bottom: 8px;
                letter-spacing: 0.8px;
            }
            .form-group input {
                width: 100%;
                padding: 12px 16px;
                background: rgba(0, 0, 0, 0.4);
                border: 1px solid var(--card-border);
                color: #fff;
                border-radius: 12px;
                font-size: 14px;
                outline: none;
                transition: all 0.3s ease;
            }
            .form-group input:focus {
                border-color: var(--primary);
                box-shadow: 0 0 12px var(--primary-glow);
                background: rgba(0, 0, 0, 0.6);
            }
            .error-banner {
                background: rgba(239, 68, 68, 0.1);
                border: 1px solid rgba(239, 68, 68, 0.2);
                color: var(--danger);
                border-radius: 10px;
                padding: 10px;
                font-size: 13px;
                margin-bottom: 20px;
                font-weight: 600;
            }
            .btn-login {
                width: 100%;
                padding: 14px;
                background: var(--primary);
                border: none;
                color: #fff;
                font-size: 14px;
                font-weight: 700;
                border-radius: 12px;
                cursor: pointer;
                box-shadow: 0 4px 15px var(--primary-glow);
                transition: all 0.3s ease;
                margin-top: 10px;
            }
            .btn-login:hover {
                transform: translateY(-1px);
                box-shadow: 0 6px 20px var(--primary);
            }
            .footer-text {
                font-size: 11px;
                color: var(--text-muted);
                margin-top: 24px;
            }
        </style>
    </head>
    <body>
        <div class="login-container">
            <div class="brand-logo">NEARHUB PLATFORM</div>
            <div class="brand-subtitle">Insira suas credenciais administrativas para continuar</div>
            
            <?php if (!empty($login_error)): ?>
                <div class="error-banner"><?php echo $login_error; ?></div>
            <?php endif; ?>

            <form action="index.php" method="POST">
                <input type="hidden" name="action" value="login">
                <div class="form-group">
                    <label for="username">UsuÃ¡rio</label>
                    <input type="text" id="username" name="username" required autocomplete="username" placeholder="Seu usuÃ¡rio">
                </div>
                <div class="form-group" style="margin-bottom:15px;">
                    <label for="password">Senha de Acesso</label>
                    <input type="password" id="password" name="password" required autocomplete="current-password" placeholder="Sua senha">
                </div>
                <div class="form-group" style="display:flex; align-items:center; margin-bottom:24px;">
                    <input type="checkbox" id="remember" name="remember" style="width:auto; margin-right:10px; cursor:pointer;" checked>
                    <label for="remember" style="margin-bottom:0; cursor:pointer; font-weight: 500; font-size: 13px; text-transform:none; letter-spacing:0; color:var(--text-muted);">Lembrar-me neste dispositivo</label>
                </div>
                <button type="submit" class="btn-login">Entrar no Dashboard</button>
            </form>
            <div class="footer-text">ConexÃ£o criptografada de alta seguranÃ§a.</div>
        </div>
    </body>
    </html>
    <?php
    exit;
}

// Carrega as configuraÃ§Ãµes de dashboards extras configurados
$configsFile = __DIR__ . '/dashboards_config.json';
$extraDashboards = [];
if (file_exists($configsFile)) {
    $extraDashboards = json_decode(file_get_contents($configsFile), true) ?: [];
}

// Carrega os logs de acessos
$logFile = __DIR__ . '/access_logs.json';
$accessLogs = [];
if (file_exists($logFile)) {
    $accessLogs = json_decode(file_get_contents($logFile), true) ?: [];
}
// Inverte ordem para mostrar os acessos mais recentes primeiro
$accessLogs = array_reverse($accessLogs);

// Determina dia de hoje e ontem dinamicamente baseados no fuso brasileiro
date_default_timezone_set('America/Sao_Paulo');
$todayDay = intval(date('d'));
$yesterdayDay = intval(date('d', strtotime('-1 day')));
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Dashboard Financeiro & Funil - Capa de BÃ­blia</title>
  <!-- Google Fonts: Inter -->
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <!-- ApexCharts CDN -->
  <script src="https://cdn.jsdelivr.net/npm/apexcharts"></script>
  <style>
    :root {
      --bg-color: #0b0b0e;
      --card-bg: rgba(20, 20, 27, 0.6);
      --card-border: rgba(255, 255, 255, 0.08);
      --text-main: #f3f4f6;
      --text-muted: #9ca3af;
      --primary: #8b5cf6;
      --primary-glow: rgba(139, 92, 246, 0.15);
      --success: #10b981;
      --success-glow: rgba(16, 185, 129, 0.15);
      --danger: #ef4444;
      --danger-glow: rgba(239, 68, 68, 0.15);
      --warning: #f59e0b;
      --warning-glow: rgba(245, 158, 11, 0.15);
      --blue: #3b82f6;
      --blue-glow: rgba(59, 130, 246, 0.15);
    }

    * {
      box-sizing: border-box;
      margin: 0;
      padding: 0;
      font-family: 'Inter', sans-serif;
      -webkit-font-smoothing: antialiased;
    }

    body {
      background-color: var(--bg-color);
      color: var(--text-main);
      min-height: 100vh;
      padding: 24px;
      overflow-x: hidden;
      background-image: 
        radial-gradient(circle at 10% 20%, rgba(139, 92, 246, 0.08) 0%, transparent 40%),
        radial-gradient(circle at 90% 80%, rgba(16, 185, 129, 0.06) 0%, transparent 40%);
    }

    header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 32px;
      padding-bottom: 20px;
      border-bottom: 1px solid var(--card-border);
    }

    .brand h1 {
      font-size: 24px;
      font-weight: 800;
      letter-spacing: -0.5px;
      background: linear-gradient(to right, #ffffff, #a78bfa);
      -webkit-background-clip: text;
      -webkit-text-fill-color: transparent;
    }

    .brand p {
      font-size: 13px;
      color: var(--text-muted);
      margin-top: 4px;
    }

    .controls {
      display: flex;
      align-items: center;
      gap: 12px;
    }

    .controls select {
      background: var(--card-bg);
      border: 1px solid var(--card-border);
      color: var(--text-main);
      padding: 10px 20px;
      border-radius: 12px;
      font-size: 14px;
      font-weight: 600;
      outline: none;
      cursor: pointer;
      backdrop-filter: blur(12px);
      transition: all 0.3s ease;
    }

    .controls select:hover {
      border-color: var(--primary);
      box-shadow: 0 0 15px var(--primary-glow);
    }

    .sync-btn {
      background: var(--primary);
      border: 1px solid var(--primary);
      color: #fff;
      padding: 10px 20px;
      border-radius: 12px;
      font-size: 14px;
      font-weight: 700;
      display: inline-flex;
      align-items: center;
      gap: 8px;
      cursor: pointer;
      box-shadow: 0 0 15px var(--primary-glow);
      transition: all 0.3s ease;
      outline: none;
    }

    .sync-btn:hover {
      transform: translateY(-1px);
      box-shadow: 0 0 25px var(--primary);
    }

    .sync-btn:disabled {
      opacity: 0.6;
      cursor: not-allowed;
      transform: none;
      box-shadow: none;
    }

    .spinner-icon {
      transition: transform 0.5s linear;
    }

    .sync-btn.loading .spinner-icon {
      animation: spin 1s infinite linear;
    }

    @keyframes spin {
      from { transform: rotate(0deg); }
      to { transform: rotate(360deg); }
    }

    .drag-hint {
      font-size: 12px;
      color: var(--text-muted);
      background: rgba(255, 255, 255, 0.04);
      padding: 6px 12px;
      border-radius: 8px;
      border: 1px dashed var(--card-border);
    }

    /* Bento Grid Layout */
    .bento-grid {
      display: grid;
      grid-template-columns: repeat(4, 1fr);
      grid-gap: 20px;
      margin-bottom: 24px;
    }

    .card {
      background: var(--card-bg);
      border: 1px solid var(--card-border);
      border-radius: 20px;
      padding: 24px;
      backdrop-filter: blur(16px);
      box-shadow: 0 4px 30px rgba(0, 0, 0, 0.2);
      position: relative;
      overflow: hidden;
      cursor: grab;
      transition: transform 0.2s ease, border-color 0.2s ease, box-shadow 0.2s ease;
    }

    .card:active {
      cursor: grabbing;
    }

    .card.dragging {
      opacity: 0.4;
      border: 2px dashed var(--primary);
    }

    /* KPI Cards */
    .kpi-card {
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      min-height: 120px;
    }

    .kpi-card:hover {
      transform: translateY(-2px);
      border-color: rgba(255, 255, 255, 0.15);
    }

    .kpi-card.roi:hover {
      border-color: var(--primary);
      box-shadow: 0 0 20px var(--primary-glow);
    }

    .kpi-card.lucro:hover {
      border-color: var(--success);
      box-shadow: 0 0 20px var(--success-glow);
    }

    .kpi-card .label {
      font-size: 11px;
      font-weight: 700;
      color: var(--text-muted);
      text-transform: uppercase;
      letter-spacing: 0.8px;
    }

    .kpi-card .value {
      font-size: 28px;
      font-weight: 800;
      letter-spacing: -0.5px;
      margin: 8px 0;
    }

    .kpi-card .subtext {
      font-size: 11px;
      color: var(--text-muted);
      display: flex;
      align-items: center;
      gap: 6px;
    }

    .kpi-card .subtext span.up {
      color: var(--success);
      font-weight: 700;
    }

    /* Grid Areas */
    .col-span-2 {
      grid-column: span 2;
    }
    
    .col-span-3 {
      grid-column: span 3;
    }

    .col-span-4 {
      grid-column: span 4;
    }

    .chart-card {
      min-height: 380px;
      display: flex;
      flex-direction: column;
    }

    .chart-card .chart-header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 20px;
    }

    .chart-card .chart-title {
      font-size: 15px;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.5px;
      color: var(--text-main);
    }

    /* Transactions Table */
    .transactions-card {
      grid-column: span 4;
    }

    .table-container {
      overflow-x: auto;
      margin-top: 16px;
    }

    table {
      width: 100%;
      border-collapse: collapse;
      text-align: left;
    }

    th {
      font-size: 11px;
      font-weight: 700;
      color: var(--text-muted);
      text-transform: uppercase;
      padding: 14px 16px;
      border-bottom: 1px solid var(--card-border);
      letter-spacing: 0.5px;
    }

    td {
      font-size: 13px;
      padding: 14px 16px;
      border-bottom: 1px solid rgba(255, 255, 255, 0.03);
      color: var(--text-main);
    }

    tr:hover td {
      background: rgba(255, 255, 255, 0.02);
    }

    .status-badge {
      display: inline-flex;
      align-items: center;
      padding: 4px 10px;
      border-radius: 6px;
      font-size: 10px;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.5px;
    }

    .status-badge.pago {
      background-color: var(--success-glow);
      color: var(--success);
    }

    .status-badge.pendente {
      background-color: var(--warning-glow);
      color: var(--warning);
    }

    /* Pagination CSS */
    .pagination {
      display: flex;
      justify-content: flex-end;
      align-items: center;
      gap: 8px;
      margin-top: 20px;
      padding-top: 15px;
      border-top: 1px solid var(--card-border);
    }

    .pagination-btn {
      background: var(--card-bg);
      border: 1px solid var(--card-border);
      color: var(--text-main);
      padding: 8px 14px;
      border-radius: 8px;
      font-size: 13px;
      font-weight: 600;
      cursor: pointer;
      transition: all 0.2s ease;
    }

    .pagination-btn:hover:not(:disabled) {
      border-color: var(--primary);
      box-shadow: 0 0 10px var(--primary-glow);
    }

    .pagination-btn.active {
      background: var(--primary);
      border-color: var(--primary);
      color: #fff;
      box-shadow: 0 0 10px var(--primary-glow);
    }

    .pagination-btn:disabled {
      opacity: 0.4;
      cursor: not-allowed;
    }

    .pagination-info {
      font-size: 13px;
      color: var(--text-muted);
      margin-right: auto;
    }

    @media (max-width: 1024px) {
      .bento-grid {
        grid-template-columns: repeat(2, 1fr);
      }
      .col-span-2, .col-span-3, .col-span-4, .transactions-card {
        grid-column: span 2;
      }
    }

    @media (max-width: 640px) {
      .bento-grid {
        grid-template-columns: 1fr;
      }
      .col-span-2, .col-span-3, .col-span-4, .transactions-card {
        grid-column: span 1;
      }
      header {
        flex-direction: column;
        align-items: flex-start;
        gap: 16px;
      }
    }

    /* Navbar superior SPA */
    .navbar {
      display: flex;
      gap: 12px;
      margin-bottom: 28px;
      border-bottom: 1px solid var(--card-border);
      padding-bottom: 12px;
    }

    .nav-tab {
      background: rgba(255, 255, 255, 0.02);
      border: 1px solid var(--card-border);
      color: var(--text-muted);
      font-size: 14px;
      font-weight: 700;
      padding: 10px 18px;
      cursor: pointer;
      border-radius: 10px;
      transition: all 0.25s cubic-bezier(0.4, 0, 0.2, 1);
      display: inline-flex;
      align-items: center;
      gap: 8px;
    }

    .nav-tab:hover {
      color: var(--text-main);
      background: rgba(255, 255, 255, 0.05);
      border-color: rgba(255, 255, 255, 0.15);
    }

    .nav-tab.active {
      color: #fff;
      background: var(--primary);
      border-color: var(--primary);
      box-shadow: 0 0 15px var(--primary-glow);
    }

    /* Tabelas e elementos das Campanhas */
    .ads-table {
      width: 100%;
      border-collapse: collapse;
      margin-top: 12px;
    }

    .ads-table th, .ads-table td {
      padding: 12px 14px;
      text-align: left;
      border-bottom: 1px solid var(--card-border);
      font-size: 13px;
    }

    .ads-table th {
      color: var(--text-muted);
      font-weight: 700;
      text-transform: uppercase;
      font-size: 10px;
      letter-spacing: 0.8px;
    }

    .ads-table tr.campaign-row {
      background: rgba(255, 255, 255, 0.02);
      cursor: pointer;
      font-weight: 700;
    }

    .ads-table tr.set-row {
      background: rgba(255, 255, 255, 0.005);
      cursor: pointer;
      font-weight: 600;
      display: none;
    }

    .ads-table tr.cre-row {
      background: transparent;
      font-size: 12.5px;
      display: none;
    }

    .ads-table tr:hover {
      background: rgba(255, 255, 255, 0.04) !important;
    }

    .indent-1 {
      padding-left: 32px !important;
    }

    .indent-2 {
      padding-left: 48px !important;
    }

    .expand-icon {
      display: inline-block;
      transition: transform 0.2s ease;
      margin-right: 8px;
      font-family: monospace;
      color: var(--primary);
      font-size: 14px;
    }



    .badge {
      padding: 3px 8px;
      border-radius: 6px;
      font-size: 10px;
      font-weight: 700;
      text-transform: uppercase;
      display: inline-block;
    }

    .badge.active {
      background: var(--success-glow);
      color: var(--success);
      border: 1px solid rgba(16, 185, 129, 0.2);
    }

    .badge.paused {
      background: var(--danger-glow);
      color: var(--danger);
      border: 1px solid rgba(239, 68, 68, 0.2);
    }

    /* Estilos do Toggle Switch para Regras e Campanhas */
    .switch {
      position: relative;
      display: inline-block;
      width: 38px;
      height: 20px;
    }

    .switch input {
      opacity: 0;
      width: 0;
      height: 0;
    }

    .slider {
      position: absolute;
      cursor: pointer;
      top: 0;
      left: 0;
      right: 0;
      bottom: 0;
      background-color: rgba(255,255,255,0.1);
      transition: .3s;
      border-radius: 20px;
      border: 1px solid var(--card-border);
    }

    .slider:before {
      position: absolute;
      content: "";
      height: 12px;
      width: 12px;
      left: 3px;
      bottom: 3px;
      background-color: white;
      transition: .3s;
      border-radius: 50%;
    }

    input:checked + .slider {
      background-color: var(--primary);
      border-color: var(--primary);
      box-shadow: 0 0 8px var(--primary);
    }

    input:checked + .slider:before {
      transform: translateX(18px);
    }

    .rule-item {
      background: rgba(255,255,255,0.02);
      border: 1px solid var(--card-border);
      border-radius: 12px;
      padding: 14px 18px;
      display: flex;
      justify-content: space-between;
      align-items: center;
      transition: all 0.2s ease;
    }

    .rule-item:hover {
      border-color: rgba(255,255,255,0.15);
      background: rgba(255,255,255,0.03);
    }

    /* Inputs e UI de ConfiguraÃ§Ã£o */
    .form-control {
      width: 100%;
      padding: 10px 14px;
      background: rgba(0,0,0,0.3);
      border: 1px solid var(--card-border);
      color: #fff;
      border-radius: 8px;
      outline: none;
      font-size: 13px;
      transition: border-color 0.2s;
    }

    .form-control:focus {
      border-color: var(--primary);
      box-shadow: 0 0 8px var(--primary-glow);
    }

    .form-label {
      display: block;
      font-size: 11px;
      color: var(--text-muted);
      text-transform: uppercase;
      margin-bottom: 6px;
      font-weight: 600;
      letter-spacing: 0.5px;
    }
  </style>
</head>
<body>

  <header>
    <div class="brand" style="display:flex; align-items:center; gap:16px;">
      <div>
        <h1 id="header-title">CAPAS DE BÃBLIA</h1>
        <p>Dashboard de Performance Operacional & Funil Financeiro</p>
      </div>
      <div style="margin-left: 10px;">
        <select id="dashboard-select" onchange="changeDashboard(this.value)" style="background: rgba(139, 92, 246, 0.1); color: #fff; border: 1px solid var(--primary); padding: 6px 12px; border-radius: 8px; font-size: 12px; font-weight: bold; cursor: pointer; outline:none; transition: all 0.2s;">
          <option value="principal">Funil Principal (BÃ­blias)</option>
          <?php foreach ($extraDashboards as $sub => $cfg): ?>
              <option value="<?php echo htmlspecialchars($sub); ?>"><?php echo htmlspecialchars($cfg['name']); ?> (<?php echo htmlspecialchars($sub); ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
    
    <div class="controls">
      <span class="drag-hint">ðŸ’¡ Arraste os blocos para reorganizar o layout</span>
      <select id="dateFilter" onchange="handlePeriodChange(this.value)">
        <option value="TOTAL">MÃ¡ximo</option>
        <option value="<?php echo $todayDay; ?>">Hoje</option>
        <option value="<?php echo $yesterdayDay; ?>">Ontem</option>
        <option value="TOTAL">Ãšltimos 7 dias</option>
        <option value="TOTAL">Esse mÃªs</option>
        <option value="VACANT">MÃªs passado</option>
        <option value="CUSTOM">Personalizado...</option>
      </select>
      <div id="customDateRangeContainer" style="display: none; align-items: center; gap: 8px;">
        <input type="date" id="start-date" class="form-control" style="width: 135px; font-size: 12px; padding: 6px 10px; background: rgba(255,255,255,0.05); color: #fff; border: 1px solid var(--primary); border-radius: 8px; outline: none; transition: all 0.2s;" min="2026-07-02" max="2026-07-<?php echo sprintf('%02d', $todayDay); ?>">
        <span style="color: var(--text-muted); font-size: 12px;">atÃ©</span>
        <input type="date" id="end-date" class="form-control" style="width: 135px; font-size: 12px; padding: 6px 10px; background: rgba(255,255,255,0.05); color: #fff; border: 1px solid var(--primary); border-radius: 8px; outline: none; transition: all 0.2s;" min="2026-07-02" max="2026-07-<?php echo sprintf('%02d', $todayDay); ?>">
        <button onclick="applyCustomRange()" class="sync-btn" style="padding: 6px 12px; font-size: 12px; border-radius: 8px; font-weight: 600; cursor: pointer;">
          <span>Filtrar</span>
        </button>
      </div>
      <button id="btn-sync" class="sync-btn" onclick="triggerServerSync()">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" class="spinner-icon"><path d="M21.5 2v6h-6M21.34 15.57a10 10 0 1 1-.57-8.38l5.67-5.67"/></svg>
        <span>Atualizar Dados</span>
      </button>
      <a href="index.php?logout=1" class="sync-btn" style="background: rgba(239, 68, 68, 0.1); border-color: rgba(239, 68, 68, 0.2); color: var(--danger); text-decoration:none;" title="Sair do painel">
        <span>Sair</span>
      </a>
    </div>
  </header>

  <div class="navbar">
    <button class="nav-tab active" id="tab-btn-financeiro" onclick="switchTab('financeiro', this)">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>
      Painel Financeiro
    </button>
    <button class="nav-tab" id="tab-btn-campanhas" onclick="switchTab('campanhas', this)">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="3" width="20" height="14" rx="2" ry="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>
      Campanhas & Criativos
    </button>
    <button class="nav-tab" id="tab-btn-regras" onclick="switchTab('regras', this)">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/><polyline points="2 12 12 17 22 12"/></svg>
      Regras de AutomaÃ§Ã£o
    </button>
    <button class="nav-tab" id="tab-btn-integracoes" onclick="switchTab('integracoes', this)">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
      IntegraÃ§Ãµes & SeguranÃ§a
    </button>
  </div>

  <!-- ABA FINANCEIRO -->
  <section id="sec-financeiro">
    <div class="bento-grid" id="grid-container">
    
    <!-- KPI 1: Faturamento Bruto -->
    <div class="card kpi-card" draggable="true" id="card-bruto">
      <div class="label">Faturamento Bruto</div>
      <div class="value" id="kpi-bruto">R$ 0,00</div>
      <div class="subtext">PreÃ§o bruto pago pelos clientes</div>
    </div>

    <!-- KPI 2: Faturamento LÃ­quido Wiapy -->
    <div class="card kpi-card" draggable="true" id="card-liquido-wiapy">
      <div class="label">LÃ­quido Wiapy</div>
      <div class="value" id="kpi-liq-wiapy" style="color: #3b82f6;">R$ 0,00</div>
      <div class="subtext" id="kpi-taxas-pagas-wiapy">Taxas Wiapy: R$ 0,00</div>
    </div>

    <!-- KPI 3: Gasto Ads Facebook -->
    <div class="card kpi-card" draggable="true" id="card-gasto">
      <div class="label">Gasto Ads (Facebook)</div>
      <div class="value" id="kpi-gasto" style="color: #ef4444;">R$ 0,00</div>
      <div class="subtext" id="kpi-imposto">Imposto Facebook (12.15%): R$ 0,00</div>
    </div>

    <!-- KPI 4: Lucro LÃ­quido Caixa -->
    <div class="card kpi-card lucro" draggable="true" id="card-lucro">
      <div class="label">Lucro LÃ­quido Real</div>
      <div class="value" id="kpi-lucro" style="color: #10b981;">R$ 0,00</div>
      <div class="subtext">Caixa Real (LÃ­quido - Ads)</div>
    </div>

    <!-- KPI 5: ROI -->
    <div class="card kpi-card roi" draggable="true" id="card-roi">
      <div class="label">ROI do PerÃ­odo</div>
      <div class="value" id="kpi-roi" style="color: #8b5cf6;">0,00%</div>
      <div class="subtext"><span class="up" id="roi-status">Lucrativo</span></div>
    </div>

    <!-- KPI 10: Saldo Facebook Ads -->
    <div class="card kpi-card" draggable="true" id="card-saldo-ads">
      <div class="label">Saldo Facebook Ads</div>
      <div class="value" id="kpi-saldo-ads" style="color: #3b82f6;">R$ 0,00</div>
      <div class="subtext" id="kpi-saldo-ads-sub">Limite Restante: R$ 0,00</div>
    </div>

    <!-- KPI 6: CPA -->
    <div class="card kpi-card" draggable="true" id="card-cpa">
      <div class="label">CPA (Custo por AquisiÃ§Ã£o)</div>
      <div class="value" id="kpi-cpa" style="color: #f59e0b;">R$ 0,00</div>
      <div class="subtext">Custo mÃ©dio por venda paga</div>
    </div>

    <!-- KPI 7: Ticket MÃ©dio -->
    <div class="card kpi-card" draggable="true" id="card-aov">
      <div class="label">Ticket MÃ©dio (AOV)</div>
      <div class="value" id="kpi-aov">R$ 0,00</div>
      <div class="subtext">Valor mÃ©dio de compra cheia</div>
    </div>

    <!-- KPI 8: Aproveitamento de Bumps -->
    <div class="card kpi-card" draggable="true" id="card-take-rate">
      <div class="label">Aproveitamento de Bump</div>
      <div class="value" id="kpi-take-rate">0.00%</div>
      <div class="subtext">Take Rate de Orderbumps</div>
    </div>

    <!-- KPI 9: AprovaÃ§Ãµes Pix & CartÃ£o -->
    <div class="card kpi-card" draggable="true" id="card-aprovacoes">
      <div class="label">AprovaÃ§Ã£o de Checkout</div>
      <div class="value" id="kpi-aprovacao" style="font-size: 20px; font-weight: 800; margin-top: 12px;">
        PIX: <span id="aprov-pix" style="color: #10b981;">0.00%</span><br>
        CartÃ£o: <span id="aprov-cart" style="color: #3b82f6;">0.00%</span>
      </div>
      <div class="subtext">ConversÃ£o por meio de pagamento</div>
    </div>

    <!-- Chart 1: Funil de ConversÃ£o -->
    <div class="card chart-card col-span-2" draggable="true" id="card-chart-funnel">
      <div class="chart-header">
        <div class="chart-title">Funil de ConversÃ£o (Meta Ads)</div>
      </div>
      <div id="funnelChart" style="flex: 1;"></div>
    </div>

    <!-- Chart 2: Desempenho Financeiro DiÃ¡rio -->
    <div class="card chart-card col-span-2" draggable="true" id="card-chart-financial">
      <div class="chart-header">
        <div class="chart-title">Faturamento vs Gasto DiÃ¡rio</div>
      </div>
      <div id="financialChart" style="flex: 1;"></div>
    </div>

    <!-- Chart 4: Vendas por HorÃ¡rio -->
    <div class="card chart-card col-span-2" draggable="true" id="card-chart-hour">
      <div class="chart-header">
        <div class="chart-title">Vendas por HorÃ¡rio</div>
      </div>
      <div id="hourChart" style="flex: 1;"></div>
    </div>

    <!-- Chart 5: Vendas por Dia da Semana -->
    <div class="card chart-card" draggable="true" id="card-chart-weekday">
      <div class="chart-header">
        <div class="chart-title">Vendas por Dia da Semana</div>
      </div>
      <div id="weekdayChart" style="flex: 1;"></div>
    </div>

    <!-- Chart 3: DistribuiÃ§Ã£o de Orderbumps -->
    <div class="card chart-card" draggable="true" id="card-chart-donut">
      <div class="chart-header">
        <div class="chart-title">DivisÃ£o de Bumps</div>
      </div>
      <div id="donutChart" style="flex: 1;"></div>
    </div>

    <!-- Table: Extrato de TransaÃ§Ãµes Recentes -->
    <div class="card transactions-card" draggable="true" id="card-table">
      <div class="chart-header">
        <div class="chart-title">Extrato de Vendas em Tempo Real (Wiapy)</div>
      </div>
      <div class="table-container">
        <table>
          <thead>
            <tr>
              <th>Data/Hora</th>
              <th>Cliente</th>
              <th>Produto Adquirido</th>
              <th>Adicionais (Bumps)</th>
              <th>Forma</th>
              <th>Bruto</th>
              <th>LÃ­quido</th>
              <th>Status</th>
            </tr>
          </thead>
          <tbody id="transaction-rows">
            <!-- dynamic -->
          </tbody>
        </table>
      </div>
      <div class="pagination">
        <span class="pagination-info" id="pag-info">Mostrando 0-0 de 0 pedidos</span>
        <button class="pagination-btn" id="btn-prev" onclick="changePage(-1)">Anterior</button>
        <div id="page-buttons" style="display:flex; gap:6px;"></div>
        <button class="pagination-btn" id="btn-next" onclick="changePage(1)">PrÃ³ximo</button>
      </div>
    </div>

    </div>
  </section>

  <!-- ABA CAMPANHAS & CRIATIVOS -->
  <section id="sec-campanhas" style="display: none; width: 100%;">
    <div class="card" style="width: 100%; min-height: 400px; padding: 24px; margin-top: 16px;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
          <div>
            <h2 style="font-size: 18px; font-weight: 700; background: linear-gradient(to right, #fff, #a78bfa); -webkit-background-clip: text; -webkit-text-fill-color: transparent;">AtribuiÃ§Ã£o de UTMs e ROI de Campanhas</h2>
            <p style="font-size: 12px; color: var(--text-muted); margin-top: 4px;">RelatÃ³rio multinÃ­vel detalhado cruzando dados do Facebook Ads com as UTMs da Wiapy</p>
          </div>
        </div>
        <div style="overflow-x: auto;">
          <table class="ads-table">
            <thead>
              <tr>
                <th>Nome da Entidade (Campanha -> Conjunto -> Criativo)</th>
                <th style="width: 100px; text-align: center;">Liga / Desliga</th>
                <th>Status</th>
                <th>OrÃ§amento</th>
                <th>Cliques</th>
                <th>CPM</th>
                <th>CTR %</th>
                <th>CPC</th>
                <th>Gasto Ads (Meta)</th>
                <th>Vendas (Wiapy)</th>
                <th>Faturamento LÃ­quido</th>
                <th>CPA</th>
                <th>ROI %</th>
              </tr>
            </thead>
            <tbody id="ads-hierarchy-rows">
            </tbody>
          </table>
        </div>
        <div id="debug-diagnostics-box" style="margin-top: 20px; padding: 15px; background: rgba(255,255,255,0.05); border: 1px dashed var(--primary); border-radius: 10px; font-family: monospace; font-size: 12px; color: #a7f3d0; display: none;"></div>
      </div>
  </section>

  <!-- ABA REGRAS DE AUTOMACAO -->
  <section id="sec-regras" style="display: none;">
    <div class="bento-grid" style="grid-template-columns: repeat(3, 1fr); margin-top: 16px;">
      <!-- Card Form -->
      <div class="card" style="grid-column: span 1; padding: 24px;">
        <h2 style="font-size: 16px; font-weight: 700; margin-bottom: 16px; background: linear-gradient(to right, #fff, #a78bfa); -webkit-background-clip: text; -webkit-text-fill-color: transparent;">Nova Regra de AutomaÃ§Ã£o</h2>
        <form id="rule-form" onsubmit="createRule(event)">
          <div style="margin-bottom: 14px;">
            <label class="form-label">Nome da Regra</label>
            <input type="text" id="rule-name" class="form-control" placeholder="Ex: Pausar Conjunto CPA Alto" required>
          </div>
          <div style="margin-bottom: 14px;">
            <label class="form-label">NÃ­vel de OtimizaÃ§Ã£o</label>
            <select id="rule-level" class="form-control">
              <option value="CAMPAIGN">Campanhas (Campaigns)</option>
              <option value="ADSET" selected>Conjunto de AnÃºncios (Adsets)</option>
              <option value="AD">Criativos / AnÃºncios (Ads)</option>
            </select>
          </div>
          <div style="margin-bottom: 14px;">
            <label class="form-label">CondiÃ§Ã£o de Disparo</label>
            <div style="display: flex; gap: 8px;">
              <select id="rule-metric" class="form-control" style="width: 50%;">
                <option value="CPA">CPA</option>
                <option value="ROI">ROI</option>
                <option value="SPEND">Gasto</option>
                <option value="CLICKS">Cliques</option>
              </select>
              <select id="rule-operator" class="form-control" style="width: 25%;">
                <option value="GT">&gt;</option>
                <option value="LT">&lt;</option>
              </select>
              <input type="number" step="0.1" id="rule-value" class="form-control" placeholder="Valor" style="width: 25%;" required>
            </div>
          </div>
          <div style="margin-bottom: 18px;">
            <label class="form-label">AÃ§Ã£o</label>
            <select id="rule-action" class="form-control">
              <option value="PAUSE">Pausar Entidade (Meta Ads)</option>
              <option value="ALERT">Enviar Alerta no Painel</option>
            </select>
          </div>
          <button type="submit" class="sync-btn" style="width: 100%; padding: 12px; justify-content: center; font-weight: 700;">
            <span>Criar Regra de AutomaÃ§Ã£o</span>
          </button>
        </form>
      </div>

      <!-- Card Rules List -->
      <div class="card" style="grid-column: span 2; padding: 24px;">
        <h2 style="font-size: 16px; font-weight: 700; margin-bottom: 16px; background: linear-gradient(to right, #fff, #a78bfa); -webkit-background-clip: text; -webkit-text-fill-color: transparent;">Regras Ativas</h2>
        <div id="rules-list-container" style="display: flex; flex-direction: column; gap: 12px; max-height: 310px; overflow-y: auto; padding-right: 4px;">
          <!-- dynamic -->
        </div>
      </div>
    </div>
  </section>

  <!-- ABA INTEGRAÃ‡Ã•ES & SEGURANÃ‡A -->
  <section id="sec-integracoes" style="display: none;">
    <div class="bento-grid" style="grid-template-columns: repeat(3, 1fr); margin-top: 16px;">
      <!-- Criador de Dashboard -->
      <div class="card" style="grid-column: span 1; padding: 24px;">
        <h2 style="font-size: 16px; font-weight: 700; margin-bottom: 16px; background: linear-gradient(to right, #fff, #a78bfa); -webkit-background-clip: text; -webkit-text-fill-color: transparent;">Criador de Dashboard</h2>
        <p style="font-size: 12px; color: var(--text-muted); margin-bottom: 16px;">Registre e inicialize um novo funil de produto para monitoramento autÃ´nomo.</p>
        
        <form id="dashboard-creator-form" onsubmit="createDashboardConfig(event)">
          <div style="margin-bottom: 12px;">
            <label class="form-label">Nome do Produto / Funil</label>
            <input type="text" id="dash-name" class="form-control" placeholder="Ex: Produto Digital Alpha" required>
          </div>
          <div style="margin-bottom: 12px;">
            <label class="form-label">Subdomínio (sem pontos/espaços)</label>
            <input type="text" id="dash-subdomain" class="form-control" placeholder="Ex: oferta-alpha" required>
          </div>
          <div style="margin-bottom: 12px;">
            <label class="form-label">ID da AdAccount (Facebook)</label>
            <input type="text" id="dash-account-id" class="form-control" placeholder="Ex: act_0000000000000000" required>
          </div>
          <div style="margin-bottom: 12px;">
            <label class="form-label">ID do Pixel Meta</label>
            <input type="text" id="dash-pixel-id" class="form-control" placeholder="Ex: 000000000000000">
          </div>
          <div style="margin-bottom: 16px;">
            <label class="form-label">Meta Token de Acesso</label>
            <input type="password" id="dash-token" class="form-control" placeholder="Token longo da API do Meta">
          </div>
          
          <button type="submit" class="sync-btn" style="width: 100%; padding: 12px; justify-content: center; font-weight: 700;">
            <span>Criar Novo Funil</span>
          </button>
        </form>
      </div>

      <!-- ConfiguraÃ§Ã£o de Pixels e Gateway de Pagamento -->
      <div class="card" style="grid-column: span 1; padding: 24px; display: flex; flex-direction: column; justify-content: space-between;">
        <div>
          <h2 style="font-size: 16px; font-weight: 700; margin-bottom: 16px; background: linear-gradient(to right, #fff, #a78bfa); -webkit-background-clip: text; -webkit-text-fill-color: transparent;">Status de IntegraÃ§Ãµes</h2>
          
          <!-- Gateway Status -->
          <div style="background: rgba(255,255,255,0.02); border: 1px solid var(--card-border); border-radius: 12px; padding: 16px; margin-bottom: 16px;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 8px;">
              <span style="font-size: 12px; font-weight:700;">Gateway: Wiapy Checkout</span>
              <span class="status-badge pago" style="padding: 2px 8px; font-size:9px;">Conectado</span>
            </div>
            <p style="font-size: 11px; color: var(--text-muted);">SincronizaÃ§Ã£o via planilhas de Downloads ativa. IntegraÃ§Ã£o via API token em homologaÃ§Ã£o.</p>
          </div>

          <!-- Pixel Meta Status -->
          <div style="background: rgba(255,255,255,0.02); border: 1px solid var(--card-border); border-radius: 12px; padding: 16px; margin-bottom: 16px;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 8px;">
              <span style="font-size: 12px; font-weight:700;">Facebook Ads Graph API</span>
              <span class="status-badge pago" style="padding: 2px 8px; font-size:9px;">Ativa (v19.0)</span>
            </div>
            <p style="font-size: 11px; color: var(--text-muted);">Puxando dados de campanha, conjunto, anÃºncios e conversÃµes de Pixel em tempo real.</p>
          </div>
        </div>

        <div style="font-size:11px; color: var(--text-muted); line-height: 1.4; border-top: 1px solid var(--card-border); padding-top: 15px;">
          ðŸ’¡ <strong>Dica operacional:</strong> Para conectar gateways adicionais ou mudar a lÃ³gica de atribuiÃ§Ã£o, consulte o Operations Manager.
        </div>
      </div>

      <!-- Logs de SeguranÃ§a: Acesso ao Dashboard -->
      <div class="card" style="grid-column: span 1; padding: 24px;">
        <h2 style="font-size: 16px; font-weight: 700; margin-bottom: 16px; background: linear-gradient(to right, #fff, #a78bfa); -webkit-background-clip: text; -webkit-text-fill-color: transparent;">Auditoria de SeguranÃ§a (Acessos)</h2>
        <p style="font-size: 12px; color: var(--text-muted); margin-bottom: 14px;">Registros de sessÃµes e tentativas de login para auditoria de invasores:</p>
        
        <div style="max-height: 330px; overflow-y: auto; border: 1px solid var(--card-border); border-radius: 12px;">
          <table style="width: 100%; font-size: 11px;">
            <thead style="background: rgba(255,255,255,0.03); position: sticky; top:0;">
              <tr>
                <th style="padding: 8px 10px;">HorÃ¡rio</th>
                <th style="padding: 8px 10px;">IP</th>
                <th style="padding: 8px 10px;">UsuÃ¡rio</th>
                <th style="padding: 8px 10px;">Status</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($accessLogs)): ?>
                <tr>
                  <td colspan="4" style="text-align:center; padding: 20px; color: var(--text-muted);">Nenhum log gravado.</td>
                </tr>
              <?php else: ?>
                <?php foreach ($accessLogs as $log): ?>
                  <?php 
                    $badgeStyle = $log['status'] === 'Sucesso' 
                      ? 'color: var(--success); font-weight: bold;' 
                      : 'color: var(--danger); font-weight: bold;'; 
                  ?>
                  <tr>
                    <td style="padding: 8px 10px; border-bottom: 1px solid rgba(255,255,255,0.02);"><?php echo htmlspecialchars($log['timestamp']); ?></td>
                    <td style="padding: 8px 10px; border-bottom: 1px solid rgba(255,255,255,0.02);"><?php echo htmlspecialchars($log['ip']); ?></td>
                    <td style="padding: 8px 10px; border-bottom: 1px solid rgba(255,255,255,0.02);"><?php echo htmlspecialchars($log['username']); ?></td>
                    <td style="padding: 8px 10px; border-bottom: 1px solid rgba(255,255,255,0.02); <?php echo $badgeStyle; ?>"><?php echo htmlspecialchars($log['status']); ?></td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </section>

  <script>
    window.csrfToken = '<?php echo $_SESSION['csrf_token'] ?? ''; ?>';
    
    // Global interface error catcher to prevent silent failure
    window.addEventListener('error', function(e) {
      console.error("UI Uncaught Error:", e);
      const banner = document.createElement('div');
      banner.style.position = 'fixed';
      banner.style.top = '0';
      banner.style.left = '0';
      banner.style.width = '100%';
      banner.style.background = '#ef4444';
      banner.style.color = '#fff';
      banner.style.padding = '12px';
      banner.style.zIndex = '99999';
      banner.style.fontWeight = 'bold';
      banner.style.fontSize = '14px';
      banner.style.boxShadow = '0 4px 15px rgba(0,0,0,0.5)';
      banner.innerText = 'Erro de Interface: ' + e.message + ' em ' + e.filename + ':' + e.lineno;
      document.body.appendChild(banner);
    });

    let dbData = {};
    let activeSubdomain = 'principal';
    
    let funnelChartObj = null;
    let financialChartObj = null;
    let donutChartObj = null;
    let hourChartObj = null;
    let weekdayChartObj = null;
    
    let currentPage = 1;
    const rowsPerPage = 25;
    let currentFunnelPcts = [100, 0, 0, 0, 0];

    async function triggerServerSync() {
      const btn = document.getElementById('btn-sync');
      btn.disabled = true;
      btn.classList.add('loading');
      btn.querySelector('span').innerText = 'Atualizando...';
      
      try {
        const res = await fetch('sync.php?subdomain=' + activeSubdomain + '&t=' + Date.now());
        const data = await res.json();
        if (data.status === 'success') {
          console.log('SincronizaÃ§Ã£o concluÃ­da!');
          await loadData(true);
        } else {
          alert('Erro ao sincronizar dados: ' + data.message);
        }
      } catch (err) {
        console.error('Falha de conexÃ£o:', err);
        alert('Erro ao conectar com o servidor para atualizar os dados.');
      } finally {
        btn.disabled = false;
        btn.classList.remove('loading');
        btn.querySelector('span').innerText = 'Atualizar Dados';
      }
    }

    let lastLoadTime = 0;
    const RELOAD_COOLDOWN = 15000; // 15 segundos de cooldown

    // Carrega dados JSON dinamicamente
    async function loadData(force = false) {
      const now = Date.now();
      if (!force && (now - lastLoadTime < RELOAD_COOLDOWN)) {
        console.log('Ignorando atualizaÃ§Ã£o por cooldown.');
        return;
      }
      lastLoadTime = now;

      try {
        let jsonFile = 'dashboard_data.json';
        if (activeSubdomain !== 'principal') {
          jsonFile = 'dashboard_data_' + activeSubdomain + '.json';
        }
        
        const res = await fetch(jsonFile + '?t=' + Date.now());
        dbData = await res.json();
        
        // DestrÃ³i grÃ¡ficos antigos se jÃ¡ existirem para reinicializar
        destroyCharts();
        
        initCharts();
        updateDashboard('TOTAL');
        enableDragAndDrop();
        renderRules();
      } catch (err) {
        console.error('Falha ao carregar dados:', err);
        // Exibe dados vazios em caso de falha de carregamento do arquivo
        showEmptyData();
      }
    }

    function destroyCharts() {
      if (funnelChartObj) { funnelChartObj.destroy(); funnelChartObj = null; }
      if (financialChartObj) { financialChartObj.destroy(); financialChartObj = null; }
      if (donutChartObj) { donutChartObj.destroy(); donutChartObj = null; }
      if (hourChartObj) { hourChartObj.destroy(); hourChartObj = null; }
      if (weekdayChartObj) { weekdayChartObj.destroy(); weekdayChartObj = null; }
      
      document.querySelector("#funnelChart").innerHTML = "";
      document.querySelector("#financialChart").innerHTML = "";
      document.querySelector("#donutChart").innerHTML = "";
      document.querySelector("#hourChart").innerHTML = "";
      document.querySelector("#weekdayChart").innerHTML = "";
    }

    function formatBRL(val) {
      return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(val);
    }

    function resetAndFilter(val) {
      currentPage = 1;
      updateDashboard(val);
    }

    function mergeHierarchies(list) {
      const campMap = {};
      list.forEach(hierarchy => {
        if (!hierarchy) return;
        hierarchy.forEach(camp => {
          if (!campMap[camp.id]) {
            campMap[camp.id] = {
              id: camp.id,
              name: camp.name,
              status: camp.status,
              budget: camp.budget,
              spend: 0,
              clicks: 0,
              impressions: 0,
              vendas: 0,
              bruto: 0,
              liquido: 0,
              adsets: {}
            };
          }
          campMap[camp.id].spend += camp.spend;
          campMap[camp.id].clicks += camp.clicks;
          campMap[camp.id].impressions += camp.impressions;
          campMap[camp.id].vendas += camp.vendas;
          campMap[camp.id].bruto += camp.bruto;
          campMap[camp.id].liquido += camp.liquido;
          
          if (camp.adsets) {
            camp.adsets.forEach(adset => {
              if (!campMap[camp.id].adsets[adset.id]) {
                campMap[camp.id].adsets[adset.id] = {
                  id: adset.id,
                  name: adset.name,
                  status: adset.status,
                  budget: adset.budget,
                  spend: 0,
                  clicks: 0,
                  impressions: 0,
                  vendas: 0,
                  bruto: 0,
                  liquido: 0,
                  ads: {}
                };
              }
              campMap[camp.id].adsets[adset.id].spend += adset.spend;
              campMap[camp.id].adsets[adset.id].clicks += adset.clicks;
              campMap[camp.id].adsets[adset.id].impressions += adset.impressions;
              campMap[camp.id].adsets[adset.id].vendas += adset.vendas;
              campMap[camp.id].adsets[adset.id].bruto += adset.bruto;
              campMap[camp.id].adsets[adset.id].liquido += adset.liquido;
              
              if (adset.ads) {
                adset.ads.forEach(ad => {
                  if (!campMap[camp.id].adsets[adset.id].ads[ad.id]) {
                    campMap[camp.id].adsets[adset.id].ads[ad.id] = {
                      id: ad.id,
                      name: ad.name,
                      status: ad.status,
                      spend: 0,
                      clicks: 0,
                      impressions: 0,
                      vendas: 0,
                      bruto: 0,
                      liquido: 0
                    };
                  }
                  campMap[camp.id].adsets[adset.id].ads[ad.id].spend += ad.spend;
                  campMap[camp.id].adsets[adset.id].ads[ad.id].clicks += ad.clicks;
                  campMap[camp.id].adsets[adset.id].ads[ad.id].impressions += ad.impressions;
                  campMap[camp.id].adsets[adset.id].ads[ad.id].vendas += ad.vendas;
                  campMap[camp.id].adsets[adset.id].ads[ad.id].bruto += ad.bruto;
                  campMap[camp.id].adsets[adset.id].ads[ad.id].liquido += ad.liquido;
                });
              }
            });
          }
        });
      });
      
      return Object.values(campMap).map(camp => {
        const adsetsArray = Object.values(camp.adsets).map(adset => {
          const adsArray = Object.values(adset.ads);
          return { ...adset, ads: adsArray };
        });
        return { ...camp, adsets: adsetsArray };
      });
    }

    function applyCustomRange() {
      const startInput = document.getElementById('start-date').value;
      const endInput = document.getElementById('end-date').value;
      if (!startInput || !endInput) {
        alert("Por favor, selecione as datas de inÃ­cio e fim.");
        return;
      }
      
      const startParts = startInput.split('-');
      const endParts = endInput.split('-');
      
      const startDay = parseInt(startParts[2]);
      const endDay = parseInt(endParts[2]);
      
      if (startDay > endDay) {
        alert("A data de inÃ­cio deve ser anterior ou igual Ã  data de fim.");
        return;
      }
      
      resetAndFilter(`RANGE:${startDay}-${endDay}`);
    }

    function updateDashboard(dayFilter) {
      if (!dbData.consolidated) {
        showEmptyData();
        return;
      }
      
      const consolidated = dbData.consolidated;
      const days = dbData.days;
      
      let data = {};
      if (dayFilter === 'TOTAL') {
        data = consolidated;
      } else if (dayFilter.startsWith('RANGE:')) {
        const rangeParts = dayFilter.replace('RANGE:', '').split('-');
        const start = parseInt(rangeParts[0]);
        const end = parseInt(rangeParts[1]);
        
        data = {
          bruto: 0,
          taxa_gateway: 0,
          liquido: 0,
          gasto_ads: 0,
          gasto_real_ads: 0,
          cliques: 0,
          lucro_liquido: 0,
          roi: 0,
          aov: 0,
          bump_take_rate: 0,
          funnel: { cliques: 0, visitas_lp: 0, checkouts: 0, pendentes: 0, vendas: 0 },
          orderbumps: { whatsapp: 0, cadernos: 0, moldes: 0 },
          sales_by_hour: new Array(24).fill(0),
          sales_by_day_of_week: new Array(7).fill(0),
          ads_hierarchy: []
        };
        
        const hierarchiesToMerge = [];
        for (let d = start; d <= end; d++) {
          const dayData = days[d];
          if (dayData) {
            data.bruto += dayData.bruto;
            data.taxa_gateway += dayData.taxa_gateway;
            data.liquido += dayData.liquido;
            data.gasto_ads += dayData.gasto_ads;
            data.gasto_real_ads += dayData.gasto_real_ads;
            data.cliques += dayData.cliques;
            
            data.funnel.cliques += dayData.funnel.cliques;
            data.funnel.visitas_lp += dayData.funnel.visitas_lp;
            data.funnel.checkouts += dayData.funnel.checkouts;
            data.funnel.pendentes += dayData.funnel.pendentes;
            data.funnel.vendas += dayData.funnel.vendas;
            
            data.orderbumps.whatsapp += dayData.orderbumps.whatsapp;
            data.orderbumps.cadernos += dayData.orderbumps.cadernos;
            data.orderbumps.moldes += dayData.orderbumps.moldes;
            
            for (let h = 0; h < 24; h++) {
              data.sales_by_hour[h] += dayData.sales_by_hour[h];
            }
            for (let w = 0; w < 7; w++) {
              data.sales_by_day_of_week[w] += dayData.sales_by_day_of_week[w];
            }
            
            if (dayData.ads_hierarchy) {
              hierarchiesToMerge.push(dayData.ads_hierarchy);
            }
          }
        }
        
        data.lucro_liquido = data.bruto - data.taxa_gateway - data.gasto_real_ads;
        data.roi = data.gasto_real_ads > 0 ? (data.lucro_liquido / data.gasto_real_ads) : 0;
        data.aov = data.funnel.vendas > 0 ? (data.bruto / data.funnel.vendas) : 0;
        
        const totalBumps = data.orderbumps.whatsapp + data.orderbumps.cadernos + data.orderbumps.moldes;
        data.bump_take_rate = data.funnel.vendas > 0 ? (totalBumps / data.funnel.vendas) : 0;
        
        data.ads_hierarchy = mergeHierarchies(hierarchiesToMerge);
      } else {
        data = days[dayFilter] || {
          bruto: 0,
          taxa_gateway: 0,
          liquido: 0,
          gasto_ads: 0,
          gasto_real_ads: 0,
          cliques: 0,
          lucro_liquido: 0,
          roi: 0,
          aov: 0,
          bump_take_rate: 0,
          funnel: { cliques: 0, visitas_lp: 0, checkouts: 0, pendentes: 0, vendas: 0 },
          orderbumps: { whatsapp: 0, cadernos: 0, moldes: 0 },
          sales_by_hour: new Array(24).fill(0),
          sales_by_day_of_week: new Array(7).fill(0),
          ads_hierarchy: []
        };
      }

      // Atualiza KPIs
      document.getElementById('kpi-bruto').innerText = formatBRL(data.bruto);
      document.getElementById('kpi-liq-wiapy').innerText = formatBRL(data.liquido);
      document.getElementById('kpi-taxas-pagas-wiapy').innerText = `Taxas Wiapy: ${formatBRL(data.taxa_gateway)}`;
      
      document.getElementById('kpi-gasto').innerText = formatBRL(data.gasto_real_ads);
      const impostoFB = data.gasto_real_ads - data.gasto_ads;
      document.getElementById('kpi-imposto').innerText = `Imposto FB (12.15%): ${formatBRL(impostoFB)}`;

      document.getElementById('kpi-lucro').innerText = formatBRL(data.lucro_liquido);
      document.getElementById('kpi-roi').innerText = (data.roi * 100).toFixed(2) + '%';
      document.getElementById('kpi-aov').innerText = formatBRL(data.aov || 0);
      document.getElementById('kpi-take-rate').innerText = (data.bump_take_rate * 100).toFixed(2) + '%';
      
      const cpa = data.funnel.vendas > 0 ? (data.gasto_real_ads / data.funnel.vendas) : 0;
      document.getElementById('kpi-cpa').innerText = formatBRL(cpa);

      const fbAcc = dbData.facebook_account || { balance_display: "R$ 0,00", limit_remaining: 0, spend_cap: 0 };
      document.getElementById('kpi-saldo-ads').innerText = fbAcc.balance_display;
      
      const subLabel = document.getElementById('kpi-saldo-ads-sub');
      subLabel.innerText = `Limite: ${formatBRL(fbAcc.limit_remaining)} rest. de ${formatBRL(fbAcc.spend_cap)}`;
      
      if (fbAcc.limit_remaining < 50) {
        subLabel.style.color = "var(--danger)";
        subLabel.style.fontWeight = "bold";
      } else {
        subLabel.style.color = "var(--text-muted)";
        subLabel.style.fontWeight = "normal";
      }

      const roiLabel = document.getElementById('roi-status');
      if (data.roi > 0) {
        roiLabel.innerText = "Lucrativo";
        roiLabel.style.color = "var(--success)";
      } else {
        roiLabel.innerText = "PrejuÃ­zo";
        roiLabel.style.color = "var(--danger)";
      }

      // Calcula AprovaÃ§Ã£o baseada em cartÃµes e pix do histÃ³rico
      const transactions = dbData.transactions || [];
      const filteredTx = dayFilter === 'TOTAL' 
        ? transactions 
        : (dayFilter.startsWith('RANGE:') 
            ? transactions.filter(t => {
                const day = parseInt(t.data.split('/')[0]);
                const rangeParts = dayFilter.replace('RANGE:', '').split('-');
                const start = parseInt(rangeParts[0]);
                const end = parseInt(rangeParts[1]);
                return day >= start && day <= end;
              })
            : transactions.filter(t => {
                const day = parseInt(t.data.split('/')[0]);
                return day === parseInt(dayFilter);
              })
          );
      
      let totalPix = 0, paidPix = 0;
      let totalCart = 0, paidCart = 0;
      
      filteredTx.forEach(t => {
        const form = t.forma.toUpperCase();
        const paid = (t.status === "Pago");
        
        if (form.includes("PIX")) {
          totalPix++;
          if (paid) paidPix++;
        } else {
          totalCart++;
          if (paid) paidCart++;
        }
      });
      
      const ratePix = totalPix > 0 ? (paidPix / totalPix) * 100 : 0;
      const rateCart = totalCart > 0 ? (paidCart / totalCart) * 100 : 0;
      
      document.getElementById('aprov-pix').innerText = ratePix.toFixed(1) + '%';
      document.getElementById('aprov-cart').innerText = rateCart.toFixed(1) + '%';

      // Atualiza GrÃ¡fico do Funil
      const cliques = data.funnel.cliques || 1;
      const visitas = data.funnel.visitas_lp;
      const ic = data.funnel.checkouts;
      const iniciadas = data.funnel.vendas + data.funnel.pendentes;
      const pagas = data.funnel.vendas;

      const pctCliques = 100;
      const pctVisitas = ((visitas / cliques) * 100).toFixed(1);
      const pctICs = ((ic / cliques) * 100).toFixed(1);
      const pctIniciadas = ((iniciadas / cliques) * 100).toFixed(1);
      const pctPagas = ((pagas / cliques) * 100).toFixed(1);
      
      currentFunnelPcts = [pctCliques, pctVisitas, pctICs, pctIniciadas, pctPagas];

      if (funnelChartObj) {
        funnelChartObj.updateSeries([{
          name: 'UsuÃ¡rios',
          data: [cliques, visitas, ic, iniciadas, pagas]
        }]);
        funnelChartObj.updateOptions({
          dataLabels: {
            formatter: function (val, opt) {
              const idx = opt.dataPointIndex;
              const pct = currentFunnelPcts[idx];
              return val + " (" + Math.round(pct) + "%)";
            }
          }
        });
      }

      if (hourChartObj) {
        hourChartObj.updateSeries([{
          name: 'Vendas Aprovadas',
          data: [...data.sales_by_hour]
        }]);
      }

      if (weekdayChartObj) {
        weekdayChartObj.updateSeries([{
          name: 'Vendas Aprovadas',
          data: [...data.sales_by_day_of_week]
        }]);
      }

      if (donutChartObj) {
        donutChartObj.updateSeries([
          data.orderbumps.whatsapp,
          data.orderbumps.cadernos,
          data.orderbumps.moldes
        ]);
      }

      renderTablePage(filteredTx);
      renderAdsHierarchy(data.ads_hierarchy || []);
    }

    function renderTablePage(filteredTx) {
      const rowsContainer = document.getElementById('transaction-rows');
      rowsContainer.innerHTML = '';
      
      const totalRecords = filteredTx.length;
      const totalPages = Math.ceil(totalRecords / rowsPerPage) || 1;
      
      if (currentPage > totalPages) currentPage = totalPages;
      if (currentPage < 1) currentPage = 1;
      
      const start = (currentPage - 1) * rowsPerPage;
      const end = Math.min(start + rowsPerPage, totalRecords);
      const pageTx = filteredTx.slice(start, end);
      
      pageTx.forEach(t => {
        const row = document.createElement('tr');
        const normStatus = t.status.toLowerCase();
        let badgeClass = 'pendente';
        let statusText = 'Aguardando pagamento';
        
        if (normStatus === 'pago' || normStatus === 'paid' || normStatus === 'approved') {
          badgeClass = 'pago';
          statusText = 'Pago';
        }
        
        row.innerHTML = `
          <td>${t.data}</td>
          <td>${t.cliente}</td>
          <td>${t.produto}</td>
          <td style="font-size:12px; color:var(--text-muted);">${t.bumps || 'Nenhum'}</td>
          <td>${t.forma}</td>
          <td>${formatBRL(t.bruto)}</td>
          <td style="color:var(--success); font-weight:600;">${formatBRL(t.liquido)}</td>
          <td><span class="status-badge ${badgeClass}">${statusText}</span></td>
        `;
        rowsContainer.appendChild(row);
      });

      document.getElementById('pag-info').innerText = totalRecords > 0 
        ? `Mostrando ${start + 1}-${end} de ${totalRecords} pedidos` 
        : "Mostrando 0-0 de 0 pedidos";
        
      document.getElementById('btn-prev').disabled = (currentPage === 1);
      document.getElementById('btn-next').disabled = (currentPage === totalPages);
      
      const buttonsContainer = document.getElementById('page-buttons');
      buttonsContainer.innerHTML = '';
      
      let startPage = Math.max(1, currentPage - 2);
      let endPage = Math.min(totalPages, startPage + 4);
      if (endPage - startPage < 4) {
        startPage = Math.max(1, endPage - 4);
      }
      
      for (let p = startPage; p <= endPage; p++) {
        const btn = document.createElement('button');
        btn.className = `pagination-btn ${p === currentPage ? 'active' : ''}`;
        btn.innerText = p;
        btn.onclick = () => {
          currentPage = p;
          const currentFilter = document.getElementById('dateFilter').value;
          updateDashboard(currentFilter);
        };
        buttonsContainer.appendChild(btn);
      }
    }

    function changePage(direction) {
      currentPage += direction;
      const currentFilter = document.getElementById('dateFilter').value;
      updateDashboard(currentFilter);
    }

    function initCharts() {
      // 1. Funnel Chart
      const funnelOptions = {
        series: [{
          name: 'UsuÃ¡rios',
          data: [0, 0, 0, 0, 0]
        }],
        chart: { type: 'bar', height: 320, toolbar: { show: false } },
        plotOptions: {
          bar: {
            horizontal: true,
            barHeight: '70%',
            distributed: true,
            borderRadius: 8,
            dataLabels: { position: 'center' }
          }
        },
        colors: ['#3b82f6', '#6366f1', '#8b5cf6', '#f59e0b', '#10b981'],
        dataLabels: {
          enabled: true,
          textAnchor: 'middle',
          style: {
            colors: ['#fff'],
            fontWeight: 800,
            fontSize: '13px',
            fontFamily: 'Inter'
          },
          formatter: function (val, opt) {
            const idx = opt.dataPointIndex;
            const pct = currentFunnelPcts[idx];
            return val + " (" + Math.round(pct) + "%)";
          },
          dropShadow: { enabled: true }
        },
        xaxis: {
          categories: ['Cliques', 'Vis. LP', 'Checkouts', 'Vendas Iniciadas', 'Vendas Pagas'],
          labels: { show: false },
          axisBorder: { show: false },
          axisTicks: { show: false }
        },
        yaxis: {
          labels: {
            style: { colors: '#f3f4f6', fontSize: '11px', fontWeight: 600 }
          }
        },
        grid: { show: false },
        tooltip: {
          theme: 'dark',
          y: {
            formatter: function (val, opt) {
              const idx = opt.dataPointIndex;
              const pct = currentFunnelPcts[idx];
              return val + " usuÃ¡rios (" + pct + "%)";
            }
          }
        },
        legend: { show: false }
      };
      funnelChartObj = new ApexCharts(document.querySelector("#funnelChart"), funnelOptions);
      funnelChartObj.render();

      // 2. Financial Chart
      const finDays = dbData.days ? Object.keys(dbData.days).sort() : [];
      const seriesBruto = finDays.map(d => dbData.days[d].bruto);
      const seriesGasto = finDays.map(d => dbData.days[d].gasto_real_ads);

      const financialOptions = {
        series: [
          { name: 'Faturamento Bruto', type: 'column', data: seriesBruto },
          { name: 'Custo Ads c/ Imposto', type: 'line', data: seriesGasto }
        ],
        chart: { height: 320, type: 'line', toolbar: { show: false } },
        stroke: { width: [0, 3], curve: 'smooth' },
        colors: ['#10b981', '#ef4444'],
        plotOptions: { bar: { columnWidth: '45%', borderRadius: 6 } },
        fill: { opacity: [0.85, 1] },
        labels: finDays.map(d => `Dia ${d}`),
        markers: { size: 5 },
        xaxis: { type: 'category', labels: { style: { colors: 'var(--text-muted)' } } },
        yaxis: { 
          labels: { 
            formatter: function (val) {
              return "R$ " + val.toFixed(2).replace('.', ',');
            },
            style: { colors: 'var(--text-muted)' } 
          } 
        },
        tooltip: { theme: 'dark', shared: true, intersect: false },
        legend: { labels: { colors: 'var(--text-main)' } }
      };
      financialChartObj = new ApexCharts(document.querySelector("#financialChart"), financialOptions);
      financialChartObj.render();

      // 4. Hourly Sales Chart
      const hoursList = Array.from({ length: 24 }, (_, i) => `${String(i).padStart(2, '0')}:00`);
      const hourOptions = {
        series: [{ name: 'Vendas Aprovadas', data: new Array(24).fill(0) }],
        chart: { type: 'area', height: 320, toolbar: { show: false } },
        stroke: { curve: 'smooth', width: 2, colors: ['#10b981'] },
        fill: {
          type: 'gradient',
          gradient: { opacityFrom: 0.5, opacityTo: 0.1, colorStops: [{ offset: 0, color: '#10b981', opacity: 0.4 }, { offset: 100, color: '#10b981', opacity: 0 }] }
        },
        colors: ['#10b981'],
        xaxis: { 
          categories: hoursList,
          labels: { style: { colors: 'var(--text-muted)', fontSize: '10px' }, rotate: -45 }
        },
        yaxis: { 
          tickAmount: 4, 
          labels: { formatter: v => Math.floor(v) + ' vendas', style: { colors: 'var(--text-muted)' } } 
        },
        tooltip: { theme: 'dark' },
        markers: { size: 3 }
      };
      hourChartObj = new ApexCharts(document.querySelector("#hourChart"), hourOptions);
      hourChartObj.render();

      // 5. Weekday Sales Chart
      const weekdayOptions = {
        series: [{ name: 'Vendas Aprovadas', data: new Array(7).fill(0) }],
        chart: { type: 'bar', height: 320, toolbar: { show: false } },
        plotOptions: {
          bar: { borderRadius: 4, columnWidth: '50%', distributed: true }
        },
        colors: ['#3b82f6', '#10b981', '#8b5cf6', '#f59e0b', '#ec4899', '#14b8a6', '#f97316'],
        xaxis: {
          categories: ['Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sab', 'Dom'],
          labels: { style: { colors: 'var(--text-muted)', fontSize: '11px', fontWeight: 600 } }
        },
        yaxis: { 
          tickAmount: 4,
          labels: { formatter: v => Math.floor(v) + ' vendas', style: { colors: 'var(--text-muted)' } } 
        },
        legend: { show: false },
        tooltip: { theme: 'dark' }
      };
      weekdayChartObj = new ApexCharts(document.querySelector("#weekdayChart"), weekdayOptions);
      weekdayChartObj.render();

      // 3. Donut Chart
      const donutOptions = {
        series: [0, 0, 0],
        chart: { type: 'donut', height: 320 },
        labels: ['Whats Bump (R$2,99)', 'Cadernos Bump (R$10,00)', 'Moldes Bump (R$3,90)'],
        colors: ['#3b82f6', '#8b5cf6', '#10b981'],
        legend: { position: 'bottom', labels: { colors: 'var(--text-main)' } },
        tooltip: { theme: 'dark' },
        plotOptions: {
          pie: {
            donut: {
              size: '65%',
              background: 'transparent',
              labels: {
                show: true,
                name: { show: true, color: 'var(--text-main)' },
                value: { show: true, color: 'var(--text-main)', formatter: v => v + ' un.' },
                total: { show: true, color: 'var(--text-muted)', label: 'Total Bumps' }
              }
            }
          }
        }
      };
      donutChartObj = new ApexCharts(document.querySelector("#donutChart"), donutOptions);
      donutChartObj.render();
    }

    function enableDragAndDrop() {
      const container = document.getElementById('grid-container');
      const cards = document.querySelectorAll('.card');

      cards.forEach(card => {
        card.addEventListener('dragstart', () => card.classList.add('dragging'));
        card.addEventListener('dragend', () => card.classList.remove('dragging'));
      });

      container.addEventListener('dragover', e => {
        e.preventDefault();
        const afterElement = getDragAfterElement(container, e.clientX, e.clientY);
        const draggingCard = document.querySelector('.dragging');
        if (draggingCard) {
          if (afterElement == null) {
            container.appendChild(draggingCard);
          } else {
            container.insertBefore(draggingCard, afterElement);
          }
        }
      });
    }

    function getDragAfterElement(container, x, y) {
      const draggableElements = [...container.querySelectorAll('.card:not(.dragging)')];
      return draggableElements.reduce((closest, child) => {
        const box = child.getBoundingClientRect();
        const offset = y - box.top - box.height / 2;
        if (offset < 0 && offset > closest.offset) {
          return { offset: offset, element: child };
        } else {
          return closest;
        }
      }, { offset: Number.NEGATIVE_INFINITY }).element;
    }

    // SPA Navigation
    function switchTab(tabName, btn) {
      document.querySelectorAll('.nav-tab').forEach(t => t.classList.remove('active'));
      btn.classList.add('active');

      document.getElementById('sec-financeiro').style.display = 'none';
      document.getElementById('sec-campanhas').style.display = 'none';
      document.getElementById('sec-regras').style.display = 'none';
      document.getElementById('sec-integracoes').style.display = 'none';

      if (tabName === 'financeiro') {
        document.getElementById('sec-financeiro').style.display = 'block';
        document.querySelector('.drag-hint').style.display = 'inline';
      } else if (tabName === 'campanhas') {
        document.getElementById('sec-campanhas').style.display = 'block';
        document.querySelector('.drag-hint').style.display = 'none';
      } else if (tabName === 'regras') {
        document.getElementById('sec-regras').style.display = 'block';
        document.querySelector('.drag-hint').style.display = 'none';
      } else if (tabName === 'integracoes') {
        document.getElementById('sec-integracoes').style.display = 'block';
        document.querySelector('.drag-hint').style.display = 'none';
      }
    }

    function handlePeriodChange(val) {
      const customContainer = document.getElementById('customDateRangeContainer');
      if (val === 'CUSTOM') {
        customContainer.style.display = 'inline-flex';
        const startInput = document.getElementById('start-date');
        const endInput = document.getElementById('end-date');
        if (!startInput.value) startInput.value = '2026-07-02';
        if (!endInput.value) endInput.value = `2026-07-${String(<?php echo $todayDay; ?>).padStart(2, '0')}`;
        applyCustomRange();
      } else {
        customContainer.style.display = 'none';
        if (val === 'VACANT') {
          showEmptyData();
        } else {
          resetAndFilter(val);
        }
      }
    }

    function showEmptyData() {
      document.getElementById('kpi-bruto').innerText = formatBRL(0);
      document.getElementById('kpi-liq-wiapy').innerText = formatBRL(0);
      document.getElementById('kpi-taxas-pagas-wiapy').innerText = `Taxas Wiapy: ${formatBRL(0)}`;
      document.getElementById('kpi-gasto').innerText = formatBRL(0);
      document.getElementById('kpi-imposto').innerText = `Imposto FB (12.15%): ${formatBRL(0)}`;
      document.getElementById('kpi-lucro').innerText = formatBRL(0);
      document.getElementById('kpi-roi').innerText = '0.00%';
      document.getElementById('kpi-aov').innerText = formatBRL(0);
      document.getElementById('kpi-take-rate').innerText = '0.00%';
      document.getElementById('kpi-cpa').innerText = formatBRL(0);
      
      const roiLabel = document.getElementById('roi-status');
      roiLabel.innerText = "Sem Dados";
      roiLabel.style.color = "var(--text-muted)";
      
      if (funnelChartObj) funnelChartObj.updateSeries([{ name: 'UsuÃ¡rios', data: [0, 0, 0, 0, 0] }]);
      if (hourChartObj) hourChartObj.updateSeries([{ name: 'Vendas Aprovadas', data: Array(24).fill(0) }]);
      if (weekdayChartObj) weekdayChartObj.updateSeries([{ name: 'Vendas Aprovadas', data: Array(7).fill(0) }]);
      if (donutChartObj) donutChartObj.updateSeries([0, 0, 0]);
      
      renderTablePage([]);
      renderAdsHierarchy([]);
    }

    function renderAdsHierarchy(hierarchy = []) {
      const rowsContainer = document.getElementById('ads-hierarchy-rows');
      rowsContainer.innerHTML = '';
      
      if (!hierarchy || hierarchy.length === 0) {
        rowsContainer.innerHTML = `<tr><td colspan="12" style="text-align: center; color: var(--text-muted); padding: 30px;">Nenhuma campanha ativa no Meta Ads encontrada para atribuiÃ§Ã£o neste perÃ­odo.</td></tr>`;
        return;
      }
      
      hierarchy.forEach((camp, cIdx) => {
        const campRoi = camp.spend > 0 ? ((camp.liquido - camp.spend) / camp.spend * 100) : 0;
        const campColor = campRoi >= 0 ? 'var(--success)' : 'var(--danger)';
        const cStatusBadge = camp.status === 'ACTIVE' ? '<span class="badge active">Ativo</span>' : '<span class="badge paused">Pausado</span>';
        
        const campCpc = camp.clicks > 0 ? (camp.spend / camp.clicks) : 0;
        const campCtr = camp.impressions > 0 ? ((camp.clicks / camp.impressions) * 100) : 0;
        const campCpm = camp.impressions > 0 ? (camp.spend / (camp.impressions / 1000)) : 0;
        
        const cRow = document.createElement('tr');
        cRow.className = 'campaign-row';
        cRow.id = `camp-row-${cIdx}`;
        cRow.setAttribute('onclick', `toggleCampaignCollapse(${cIdx}, this)`);
        
        const isChecked = camp.status === 'ACTIVE' ? 'checked' : '';
        
        cRow.innerHTML = `
          <td style="cursor:pointer;"><span class="expand-icon">â–¶</span>ðŸ“‚ ${camp.name}</td>
          <td style="text-align: center;" onclick="event.stopPropagation();">
            <label class="switch">
              <input type="checkbox" ${isChecked} onchange="toggleMetaStatus('${camp.id}', 'campaign', this.checked)">
              <span class="slider"></span>
            </label>
          </td>
          <td>${cStatusBadge}</td>
          <td onclick="event.stopPropagation();">${camp.budget > 0 ? `<span style="font-weight:600; color:var(--primary);">${formatBRL(camp.budget)}</span> <span onclick="triggerBudgetEdit('${camp.id}', 'campaign', ${camp.budget})" style="cursor:pointer; margin-left: 6px; font-size:12px; filter: grayscale(1);" title="Editar orÃ§amento">âœï¸</span>` : `<span style="color:var(--text-muted); font-size:11px;">ABO (Conjunto)</span>`}</td>
          <td>${camp.clicks}</td>
          <td>${formatBRL(campCpm)}</td>
          <td>${campCtr.toFixed(2)}%</td>
          <td>${formatBRL(campCpc)}</td>
          <td>${formatBRL(camp.spend)}</td>
          <td>${camp.vendas}</td>
          <td>${formatBRL(camp.liquido)}</td>
          <td>${camp.vendas > 0 ? formatBRL(camp.spend / camp.vendas) : '-'}</td>
          <td style="color: ${campColor}; font-weight: bold;">${campRoi.toFixed(1)}%</td>
        `;
        rowsContainer.appendChild(cRow);
        
        if (camp.adsets && camp.adsets.length > 0) {
          camp.adsets.forEach((adset, sIdx) => {
            const adsetRoi = adset.spend > 0 ? ((adset.liquido - adset.spend) / adset.spend * 100) : 0;
            const adsetColor = adsetRoi >= 0 ? 'var(--success)' : 'var(--danger)';
            const sStatusBadge = adset.status === 'ACTIVE' ? '<span class="badge active">Ativo</span>' : '<span class="badge paused">Pausado</span>';
            
            const adsetCpc = adset.clicks > 0 ? (adset.spend / adset.clicks) : 0;
            const adsetCtr = adset.impressions > 0 ? ((adset.clicks / adset.impressions) * 100) : 0;
            const adsetCpm = adset.impressions > 0 ? (adset.spend / (adset.impressions / 1000)) : 0;
            
            const sRow = document.createElement('tr');
            sRow.className = `set-row camp-child-${cIdx}`;
            sRow.id = `set-row-${cIdx}-${sIdx}`;
            sRow.setAttribute('onclick', `toggleAdsetCollapse(${cIdx}, ${sIdx}, this)`);
            
            sRow.innerHTML = `
              <td class="indent-1" style="cursor:pointer;"><span class="expand-icon">â–¶</span>âš™ï¸ ${adset.name}</td>
              <td style="text-align: center;" onclick="event.stopPropagation();">
                <label class="switch">
                  <input type="checkbox" ${adset.status === 'ACTIVE' ? 'checked' : ''} onchange="toggleMetaStatus('${adset.id}', 'adset', this.checked)">
                  <span class="slider"></span>
                </label>
              </td>
              <td>${sStatusBadge}</td>
              <td onclick="event.stopPropagation();">${camp.budget > 0 ? `<span style="color:var(--text-muted); font-size:11px;">CBO (Campanha)</span>` : (adset.budget > 0 ? `<span style="font-weight:600; color:var(--primary);">${formatBRL(adset.budget)}</span> <span onclick="triggerBudgetEdit('${adset.id}', 'adset', ${adset.budget})" style="cursor:pointer; margin-left: 6px; font-size:12px; filter: grayscale(1);" title="Editar orÃ§amento">âœï¸</span>` : `<span style="color:var(--text-muted); font-size:11px;">Sem Limite</span>`)}</td>
              <td>${adset.clicks}</td>
              <td>${formatBRL(adsetCpm)}</td>
              <td>${adsetCtr.toFixed(2)}%</td>
              <td>${formatBRL(adsetCpc)}</td>
              <td>${formatBRL(adset.spend)}</td>
              <td>${adset.vendas}</td>
              <td>${formatBRL(adset.liquido)}</td>
              <td>${adset.vendas > 0 ? formatBRL(adset.spend / adset.vendas) : '-'}</td>
              <td style="color: ${adsetColor}; font-weight: bold;">${adsetRoi.toFixed(1)}%</td>
            `;
            rowsContainer.appendChild(sRow);
            
            if (adset.ads && adset.ads.length > 0) {
              adset.ads.forEach(ad => {
                const adRoi = ad.spend > 0 ? ((ad.liquido - ad.spend) / ad.spend * 100) : 0;
                const adColor = adRoi >= 0 ? 'var(--success)' : 'var(--danger)';
                const aStatusBadge = ad.status === 'ACTIVE' ? '<span class="badge active">Ativo</span>' : '<span class="badge paused">Pausado</span>';
                
                const adCpc = ad.clicks > 0 ? (ad.spend / ad.clicks) : 0;
                const adCtr = ad.impressions > 0 ? ((ad.clicks / ad.impressions) * 100) : 0;
                const adCpm = ad.impressions > 0 ? (ad.spend / (ad.impressions / 1000)) : 0;
                
                const aRow = document.createElement('tr');
                aRow.className = `cre-row camp-child-${cIdx} set-child-${cIdx}-${sIdx}`;
                aRow.innerHTML = `
                  <td class="indent-2">ðŸŽ¬ ${ad.name}</td>
                  <td style="text-align: center;" onclick="event.stopPropagation();">
                    <label class="switch">
                      <input type="checkbox" ${ad.status === 'ACTIVE' ? 'checked' : ''} onchange="toggleMetaStatus('${ad.id}', 'ad', this.checked)">
                      <span class="slider"></span>
                    </label>
                  </td>
                  <td>${aStatusBadge}</td>
                  <td>-</td>
                  <td>${ad.clicks}</td>
                  <td>${formatBRL(adCpm)}</td>
                  <td>${adCtr.toFixed(2)}%</td>
                  <td>${formatBRL(adCpc)}</td>
                  <td>${formatBRL(ad.spend)}</td>
                  <td>${ad.vendas}</td>
                  <td>${formatBRL(ad.liquido)}</td>
                  <td>${ad.vendas > 0 ? formatBRL(ad.spend / ad.vendas) : '-'}</td>
                  <td style="color: ${adColor}; font-weight: bold;">${adRoi.toFixed(1)}%</td>
                `;
                rowsContainer.appendChild(aRow);
              });
            }
          });
        }
      });
      runTableDiagnostics();
    }

    function toggleCampaignCollapse(cIdx, rowEl) {
      const isExpanded = rowEl.classList.toggle('row-expanded');
      const iconEl = rowEl.querySelector('.expand-icon');
      if (iconEl) iconEl.innerText = isExpanded ? 'â–¼' : 'â–¶';
      
      const dbg = document.getElementById('debug-diagnostics-box');
      if (dbg) {
        dbg.innerHTML += `[Click Campaign] cIdx=${cIdx}, isExpanded=${isExpanded}<br>`;
      }
      
      const adsets = document.querySelectorAll(`.set-row.camp-child-${cIdx}`);
      adsets.forEach(row => {
        if (isExpanded) {
          row.style.setProperty('display', 'table-row', 'important');
        } else {
          row.style.setProperty('display', 'none', 'important');
          row.classList.remove('row-expanded');
          const adsetIcon = row.querySelector('.expand-icon');
          if (adsetIcon) adsetIcon.innerText = 'â–¶';
        }
      });
      
      if (!isExpanded) {
        const ads = document.querySelectorAll(`.cre-row.camp-child-${cIdx}`);
        if (dbg) {
          dbg.innerHTML += `[Campaign Collapse] Hiding ${ads.length} ads<br>`;
        }
        ads.forEach(row => {
          row.style.setProperty('display', 'none', 'important');
        });
      }
    }

    function toggleAdsetCollapse(cIdx, sIdx, rowEl) {
      const isExpanded = rowEl.classList.toggle('row-expanded');
      const iconEl = rowEl.querySelector('.expand-icon');
      if (iconEl) iconEl.innerText = isExpanded ? 'â–¼' : 'â–¶';
      
      const selector = `.set-child-${cIdx}-${sIdx}`;
      const ads = document.querySelectorAll(selector);
      
      const dbg = document.getElementById('debug-diagnostics-box');
      if (dbg) {
        dbg.innerHTML += `[Click Adset] cIdx=${cIdx}, sIdx=${sIdx}, selector="${selector}", matched=${ads.length}, isExpanded=${isExpanded}<br>`;
      }
      
      ads.forEach(row => {
        if (isExpanded) {
          row.style.setProperty('display', 'table-row', 'important');
        } else {
          row.style.setProperty('display', 'none', 'important');
        }
        if (dbg) {
          dbg.innerHTML += `- Ad ${row.querySelector('td')?.innerText || ''} display set to "${row.style.display}" (computed: "${window.getComputedStyle(row).display}")<br>`;
        }
      });
    }

    async function toggleMetaStatus(id, type, active) {
      const status = active ? 'ACTIVE' : 'PAUSED';
      console.log(`Alterando status do ${type} ${id} para ${status}...`);
      
      try {
        const response = await fetch(`toggle_campaign.php?id=${id}&status=${status}&type=${type}&csrf_token=${window.csrfToken || ''}`);
        const resData = await response.json();
        
        if (resData.status === 'success') {
          console.log(`Sucesso: ${resData.message}`);
          await loadData(true);
        } else {
          alert('Erro ao alterar status no Meta Ads: ' + resData.message);
          await loadData(true);
        }
      } catch (err) {
        console.error('Falha de conexÃ£o ao gerenciar status:', err);
        alert('Erro ao alterar status. Verifique sua conexÃ£o ou servidor.');
        await loadData(true);
      }
    }

    function runTableDiagnostics() {
      try {
        const dbg = document.getElementById('debug-diagnostics-box');
        if (!dbg) return;
        dbg.style.display = 'block';
        dbg.innerHTML = '<b>[Diagnostics]</b> Rodando auditoria da tabela...<br>';
        
        const campaigns = document.querySelectorAll('.campaign-row');
        const adsets = document.querySelectorAll('.set-row');
        const ads = document.querySelectorAll('.cre-row');
        
        dbg.innerHTML += `- Campanhas no DOM: ${campaigns.length}<br>`;
        dbg.innerHTML += `- Conjuntos no DOM: ${adsets.length}<br>`;
        dbg.innerHTML += `- Criativos no DOM: ${ads.length}<br>`;
        
        ads.forEach((ad, idx) => {
          dbg.innerHTML += `- Ad ${idx} ("${ad.querySelector('td')?.innerText || ''}"): classes=["${ad.className}"], inline="${ad.style.display}", computed="${window.getComputedStyle(ad).display}"<br>`;
        });
      } catch (err) {
        console.error("Diagnostics error:", err);
      }
    }

    async function triggerBudgetEdit(id, type, currentBudget) {
      const newBudget = prompt(`Definir novo orÃ§amento diÃ¡rio (R$) para este ${type === 'campaign' ? 'Campanha' : 'Conjunto'}:`, currentBudget.toFixed(2));
      if (newBudget === null) return;
      const parsedBudget = parseFloat(newBudget);
      if (isNaN(parsedBudget) || parsedBudget <= 0) {
        alert("OrÃ§amento invÃ¡lido! Digite um valor numÃ©rico positivo maior que zero.");
        return;
      }
      
      console.log(`Atualizando orÃ§amento do ${type} ${id} para R$ ${parsedBudget.toFixed(2)}...`);
      try {
        const response = await fetch(`update_budget.php?id=${id}&type=${type}&budget=${parsedBudget}&csrf_token=${window.csrfToken || ''}`);
        const resData = await response.json();
        if (resData.status === 'success') {
          console.log(`Sucesso: ${resData.message}`);
          await loadData(true);
        } else {
          alert('Erro ao atualizar orÃ§amento no Meta Ads: ' + resData.message);
        }
      } catch (err) {
        console.error('Falha ao atualizar orÃ§amento:', err);
        alert('Erro ao atualizar orÃ§amento. Verifique sua conexÃ£o.');
      }
    }

    // Gerenciador de Dashboards
    function changeDashboard(val) {
      activeSubdomain = val;
      
      // Ajusta tÃ­tulo do header
      const headerTitle = document.getElementById('header-title');
      if (val === 'principal') {
        headerTitle.innerText = 'CAPAS DE BÃBLIA';
      } else {
        const option = document.querySelector(`#dashboard-select option[value="${val}"]`);
        headerTitle.innerText = option.innerText.split('(')[0].toUpperCase();
      }
      
      // Reseta pÃ¡gina e recarrega
      currentPage = 1;
      loadData(true);
    }

    // Envio do formulÃ¡rio do Criador de Dashboard
    async function createDashboardConfig(event) {
      event.preventDefault();
      
      const name = document.getElementById('dash-name').value;
      const subdomain = document.getElementById('dash-subdomain').value;
      const account_id = document.getElementById('dash-account-id').value;
      const pixel_id = document.getElementById('dash-pixel-id').value;
      const token = document.getElementById('dash-token').value;
      
      try {
        const response = await fetch('create_dashboard.php', {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json'
          },
          body: JSON.stringify({ name, subdomain, account_id, pixel_id, token, csrf_token: window.csrfToken || '' })
        });
        const resData = await response.json();
        
        if (resData.status === 'success') {
          alert(`Dashboard "${name}" registrado com sucesso! Atualizando painel...`);
          window.location.reload();
        } else {
          alert('Falha ao criar dashboard: ' + resData.message);
        }
      } catch (err) {
        console.error('Erro ao enviar dados do novo dashboard:', err);
        alert('Erro de conexÃ£o ao criar dashboard.');
      }
    }

    // Regras de AutomaÃ§Ã£o
    function renderRules() {
      const rulesContainer = document.getElementById('rules-list-container');
      rulesContainer.innerHTML = '';
      
      const rules = dbData.rules || [];
      if (rules.length === 0) {
        rulesContainer.innerHTML = `<div style="text-align: center; color: var(--text-muted); padding: 40px 10px; font-size: 13px;">Nenhuma regra ativa no momento. Crie uma regra ao lado para automatizar seus anÃºncios.</div>`;
        return;
      }
      
      rules.forEach((rule, idx) => {
        const checked = rule.status === 'active' ? 'checked' : '';
        const opStr = rule.operator === 'GT' ? '>' : '<';
        
        const ruleEl = document.createElement('div');
        ruleEl.className = 'rule-item';
        ruleEl.innerHTML = `
          <div style="flex: 1;">
            <div style="font-weight: 700; font-size: 14px; color: #fff;">${rule.name}</div>
            <div style="font-size: 12px; color: var(--text-muted); margin-top: 4px;">
              Se <span style="color: var(--primary); font-weight: 600;">${rule.metric} ${opStr} ${rule.value}</span> no nÃ­vel de <span style="font-weight: 600;">${rule.level}</span>
            </div>
            <div style="font-size: 11px; color: var(--text-muted); margin-top: 2px;">
              AÃ§Ã£o: <span style="color: var(--warning);">${rule.action === 'PAUSE' ? 'Pausar AnÃºncios' : 'Enviar Alerta'}</span>
            </div>
          </div>
          <div style="display: flex; align-items: center; gap: 14px;">
            <label class="switch">
              <input type="checkbox" ${checked} onchange="toggleRuleStatus(${idx}, this.checked)">
              <span class="slider"></span>
            </label>
            <button onclick="deleteRule(${idx})" style="background: none; border: none; color: var(--danger); cursor: pointer; display: inline-flex; align-items: center; padding: 4px;" title="Excluir regra">
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><line x1="10" y1="11" x2="10" y2="17"/><line x1="14" y1="11" x2="14" y2="17"/></svg>
            </button>
          </div>
        `;
        rulesContainer.appendChild(ruleEl);
      });
    }

    async function saveRulesToServer(rules) {
      try {
        const response = await fetch('save_rules.php', {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json'
          },
          body: JSON.stringify({ rules, csrf_token: window.csrfToken || '' })
        });
        const resData = await response.json();
        if (resData.status !== 'success') {
          console.error("Falha ao persistir as regras no JSON:", resData.message);
        }
      } catch (err) {
        console.error("Erro ao enviar regras para o servidor:", err);
      }
    }

    async function createRule(event) {
      event.preventDefault();
      
      const name = document.getElementById('rule-name').value;
      const level = document.getElementById('rule-level').value;
      const metric = document.getElementById('rule-metric').value;
      const operator = document.getElementById('rule-operator').value;
      const value = parseFloat(document.getElementById('rule-value').value);
      const action = document.getElementById('rule-action').value;
      
      const newRule = {
        name,
        level,
        metric,
        operator,
        value,
        action,
        status: 'active'
      };
      
      if (!dbData.rules) dbData.rules = [];
      dbData.rules.push(newRule);
      
      renderRules();
      document.getElementById('rule-form').reset();
      await saveRulesToServer(dbData.rules);
    }

    async function toggleRuleStatus(idx, checked) {
      if (dbData.rules && dbData.rules[idx]) {
        dbData.rules[idx].status = checked ? 'active' : 'inactive';
        await saveRulesToServer(dbData.rules);
      }
    }

    async function deleteRule(idx) {
      if (confirm("Tem certeza que deseja excluir esta regra de automaÃ§Ã£o?")) {
        if (dbData.rules) {
          dbData.rules.splice(idx, 1);
          renderRules();
          await saveRulesToServer(dbData.rules);
        }
      }
    }

    // Recarrega dados automaticamente ao voltar a focar na aba/janela suspensa
    document.addEventListener('visibilitychange', function() {
      if (document.visibilityState === 'visible') {
        console.log('Aba ativada. Sincronizando dados...');
        loadData(false); // Usa false para respeitar o cooldown de 15s
      }
    });

    window.addEventListener('focus', function() {
      console.log('Janela focada. Sincronizando dados...');
      loadData(false); // Usa false para respeitar o cooldown de 15s
    });

    // InicializaÃ§Ã£o
    loadData(true);
  </script>
</body>
</html>

