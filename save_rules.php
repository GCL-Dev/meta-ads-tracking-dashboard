<?php
header('Content-Type: application/json');
session_start();

error_reporting(0);
ini_set('display_errors', 0);

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    echo json_encode(['status' => 'error', 'message' => 'Não autorizado']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawInput = file_get_contents('php://input');
    $inputData = json_decode($rawInput, true) ?: [];
    
    $csrfToken = $inputData['csrf_token'] ?? '';
    if ($csrfToken !== ($_SESSION['csrf_token'] ?? '')) {
        echo json_encode(['status' => 'error', 'message' => 'CSRF Token inválido']);
        exit;
    }
    
    if (isset($inputData['rules'])) {
        $jsonPath = __DIR__ . '/dashboard_data.json';
        if (file_exists($jsonPath)) {
            $fp = fopen($jsonPath, 'c+');
            if (!$fp) {
                echo json_encode(array('status' => 'error', 'message' => 'Failed to open database file'));
                exit;
            }
            
            flock($fp, LOCK_EX);
            rewind($fp);
            $fileSize = filesize($jsonPath);
            $content = $fileSize > 0 ? fread($fp, $fileSize) : '{}';
            $currentJson = json_decode($content, true) ?: array();
            
            $currentJson['rules'] = $inputData['rules'];
            
            ftruncate($fp, 0);
            rewind($fp);
            if (fwrite($fp, json_encode($currentJson, JSON_PRETTY_PRINT))) {
                fflush($fp);
                flock($fp, LOCK_UN);
                fclose($fp);
                echo json_encode(array('status' => 'success', 'message' => 'Rules saved successfully'));
            } else {
                flock($fp, LOCK_UN);
                fclose($fp);
                echo json_encode(array('status' => 'error', 'message' => 'Failed to write data to JSON'));
            }
        } else {
            echo json_encode(array('status' => 'error', 'message' => 'dashboard_data.json not found'));
        }
    } else {
        echo json_encode(array('status' => 'error', 'message' => 'Missing rules parameter'));
    }
} else {
    echo json_encode(array('status' => 'error', 'message' => 'Invalid request method'));
}
