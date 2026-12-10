<?php

function logAction(mysqli $conn, string $username, string $action, string $details = ''): void
{
  $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

  $stmt = $conn->prepare(
    'INSERT INTO audit_log (username, action_type, time_stamp, ip_address, details)
    VALUES (?, ?, NOW(), ?, ?)'
  );

  if (!$stmt) {
    return;
  }

  $stmt->bind_param('ssss', $username, $action, $ip, $details);
  $stmt->execute();
  $stmt->close();
}

function logActionRequired(mysqli $conn, string $username, string $action, string $details): void
{
  $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
  $stmt = $conn->prepare('INSERT INTO audit_log (username, action_type, time_stamp, ip_address, details) VALUES (?, ?, NOW(), ?, ?)');
  if (!$stmt) {
    throw new RuntimeException('Unable to prepare audit entry.');
  }
  try {
    $stmt->bind_param('ssss', $username, $action, $ip, $details);
    if (!$stmt->execute()) {
      throw new RuntimeException('Unable to save audit entry.');
    }
  } finally {
    $stmt->close();
  }
}
