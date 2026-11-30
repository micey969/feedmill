<?php

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)
    || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') {
  http_response_code(400);
  exit;
}

$sessionRequest = true;
require_once __DIR__ . '/../app/middleware/auth.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode([
  'remainingMs' => max(0, ($_SESSION['last_activity'] + $timeout) * 1000 - (int) (microtime(true) * 1000)),
]);
