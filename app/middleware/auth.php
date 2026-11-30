<?php

require_once __DIR__ . '/../init.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
  session_start();
}

$timeout = 600;
$sessionRequest = $sessionRequest ?? false;

if (!isset($_SESSION['user'])) {
  if ($sessionRequest) {
    http_response_code(401);
    exit;
  }
  header('Location: ' . publicUrl('login.php'));
  exit;
}

if (isset($_SESSION['last_activity'])) {
  $inactiveTime = time() - $_SESSION['last_activity'];

  if ($inactiveTime >= $timeout) {
    logAction($conn, $_SESSION['user'], 'TIMEOUT', 'Session timed out after 10 minutes of inactivity');
    session_unset();
    session_destroy();

    if ($sessionRequest) {
      http_response_code(401);
      exit;
    }
    header('Location: ' . publicUrl('login.php?timeout=1'));
    exit;
  }
}

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($requestMethod, ['GET', 'HEAD', 'OPTIONS'], true) && !csrfValidateRequest()) {
  http_response_code(403);
  exit('Invalid or missing CSRF token.');
}

$role = $_SESSION['role'] ?? 'user';
$scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
$currentPage = ltrim(substr($scriptName, strlen(PUBLIC_URL)), '/');
$userAllowedPages = [
  'index.php',
  'session_activity.php',
  'production/mixing.php',
  'production/mixing_save.php',
  'reports/materials.php',
  'reports/sold.php',
  'reports/feeds.php',
  'reports/summary.php',
  'reports/print_log.php',
];
$technicianAllowedPages = [
  'session_activity.php',
  'admin/accounts.php',
  'admin/accounts_save.php',
  'admin/accounts_update.php',
  'admin/audit.php',
];

if (($role === 'user' && !in_array($currentPage, $userAllowedPages, true))
    || ($role === 'technician' && !in_array($currentPage, $technicianAllowedPages, true))) {
  http_response_code(403);
  require APP_PATH . '/views/errors/access_denied.php';
  exit;
}

if (!$sessionRequest || $_SERVER['REQUEST_METHOD'] === 'POST') {
  $_SESSION['last_activity'] = time();
}
