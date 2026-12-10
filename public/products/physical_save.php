<?php
require_once __DIR__ . '/../../app/init.php';
require_once __DIR__ . '/../../app/middleware/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  exit('Method not allowed.');
}

$stockDate = is_string($_POST['stock_date'] ?? null) ? trim($_POST['stock_date']) : '';
$quantities = $_POST['quantities'] ?? [];
$recordDate = is_string($_POST['record_date'] ?? null) ? $_POST['record_date'] : '';

if ($recordDate !== '') {
  $redirect = static function (string $key, string $value) use ($recordDate): never {
    header('Location: ' . publicUrl('products/physical.php') . '?' . http_build_query(['date' => $recordDate, $key => $value]));
    exit;
  };
  $snapshot = is_string($_POST['snapshot'] ?? null) ? $_POST['snapshot'] : '';
  if (!is_array($quantities) || substr($recordDate, 0, 10) !== $stockDate) {
    $redirect('error', 'invalid');
  }
  $transactionStarted = false;
  $failureStatus = 'save';
  try {
    if (!$conn->begin_transaction()) {
      throw new RuntimeException('Unable to start stock update.');
    }
    $transactionStarted = true;
    $stmt = $conn->prepare('SELECT stock.closing_stock_id, stock.quantity_kgs, ingredient.name AS ingredient_name FROM ingredients_closing_stock AS stock LEFT JOIN ingredients AS ingredient ON ingredient.ingredients_id = stock.ingredients_id WHERE stock.date_time = ? ORDER BY stock.closing_stock_id FOR UPDATE');
    $stmt->bind_param('s', $recordDate);
    if (!$stmt->execute()) {
      throw new RuntimeException('Unable to load stock count.');
    }
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $currentSnapshot = hash('sha256', json_encode(array_map(static fn($row) => [$row['closing_stock_id'], $row['quantity_kgs']], $rows)));
    if (!$rows || !hash_equals($currentSnapshot, $snapshot)) {
      $failureStatus = 'conflict';
      throw new RuntimeException('Stock count changed or no longer exists.');
    }
    if (count($quantities) !== count($rows)) {
      $failureStatus = 'invalid';
      throw new RuntimeException('All stock quantities are required.');
    }
    $update = $conn->prepare('UPDATE ingredients_closing_stock SET quantity_kgs = ? WHERE closing_stock_id = ?');
    $changes = [];
    foreach ($rows as $row) {
      $id = (int) $row['closing_stock_id'];
      $quantity = $quantities[$id] ?? null;
      if (!is_string($quantity) || !preg_match('/^\d+(?:\.\d{1,2})?$/D', $quantity) || (float) $quantity > 9999999.99) {
        $failureStatus = 'invalid';
        throw new RuntimeException('Invalid stock quantity.');
      }
      $update->bind_param('si', $quantity, $id);
      if (!$update->execute()) {
        throw new RuntimeException('Unable to update stock quantity.');
      }
      if ((float) $row['quantity_kgs'] !== (float) $quantity) {
        if ($row['ingredient_name'] === null) {
          throw new RuntimeException('Unable to identify ingredient for stock row #' . $id);
        }
        $changes[] = $row['ingredient_name'] . ' ' . $row['quantity_kgs'] . ' kg ' . ' -> ' . number_format((float) $quantity, 2, '.', '');
      }
    }
    $update->close();
    logActionRequired($conn, $_SESSION['user'] ?? 'unknown', 'UPDATE', 'Updated physical stock ' . $recordDate . ':' . ($changes ? "\n" . implode("\n", $changes) : ' no changes'));
    if (!$conn->commit()) {
      throw new RuntimeException('Unable to commit stock update.');
    }
    $transactionStarted = false;
  } catch (Throwable $error) {
    if ($transactionStarted) {
      $conn->rollback();
    }
    error_log('physical_save: ' . $error->getMessage());
    $redirect('error', $failureStatus);
  }
  $redirect('success', '1');
}

$date = DateTime::createFromFormat('!Y-m-d', $stockDate);
if (!$date || $date->format('Y-m-d') !== $stockDate || !is_array($quantities)) {
  header('Location: ' . publicUrl('products/physical.php?error=invalid'));
  exit;
}

if ($stockDate > date('Y-m-d')) {
  header('Location: ' . publicUrl('products/physical.php?error=future'));
  exit;
}

$stockDateTime = $stockDate . ' 00:00:00';
$ingredientStmt = null;
$insertStmt = null;
$transactionStarted = false;
$failureStatus = 'save';

try {
  $ingredientStmt = $conn->prepare('SELECT ingredients_id FROM ingredients WHERE name = ? AND active_flag = 1 LIMIT 1');
  $insertStmt = $conn->prepare('INSERT INTO ingredients_closing_stock (date_time, ingredients_id, quantity_kgs) VALUES (?, ?, ?)');
  if (!$ingredientStmt || !$insertStmt) {
    throw new RuntimeException('Unable to prepare the stock entry.');
  }
  $conn->begin_transaction();
  $transactionStarted = true;

  $dupStmt = $conn->prepare('SELECT 1 FROM ingredients_closing_stock WHERE DATE(date_time) = ? LIMIT 1 FOR UPDATE');
  if (!$dupStmt) {
    throw new RuntimeException('Unable to check existing stock entries.');
  }
  $dupStmt->bind_param('s', $stockDate);
  $dupStmt->execute();
  $exists = $dupStmt->get_result()->num_rows > 0;
  $dupStmt->close();
  if ($exists) {
    $failureStatus = 'duplicate';
    throw new RuntimeException('A stock entry already exists for this date.');
  }

  foreach ($quantities as $ingredientName => $quantity) {
    if (!is_string($ingredientName)) {
      continue;
    }
    if ($quantity === '') {
      $quantity = '0';
    }
    if (!is_scalar($quantity) || !preg_match('/^\d+(?:\.\d{1,2})?$/', (string) $quantity) || (float) $quantity > 9999999.99) {
      $failureStatus = 'invalid';
      throw new RuntimeException('Every quantity must be a number from 0 to 9999999.99 with no more than two decimal places.');
    }

    $ingredientName = trim($ingredientName);
    $quantityKgs = (string) $quantity;
    $ingredientStmt->bind_param('s', $ingredientName);
    if (!$ingredientStmt->execute()) {
      throw new RuntimeException('Unable to find ingredient: ' . $ingredientName);
    }
    $ingredientId = $ingredientStmt->get_result()->fetch_assoc()['ingredients_id'] ?? null;
    if ($ingredientId === null) {
      $failureStatus = 'invalid';
      throw new RuntimeException('Unknown ingredient: ' . $ingredientName);
    }

    $insertStmt->bind_param('sis', $stockDateTime, $ingredientId, $quantityKgs);
    if (!$insertStmt->execute()) {
      throw new RuntimeException('Unable to save ingredient: ' . $ingredientName);
    }
  }

  $conn->commit();
  $transactionStarted = false;
  logAction($conn, $_SESSION['user'] ?? 'unknown', 'ADD', 'Saved physical stock for ' . $stockDate);
} catch (Throwable $error) {
  if ($transactionStarted) {
    $conn->rollback();
  }
  header('Location: ' . publicUrl('products/physical.php?error=' . $failureStatus));
  exit;
} finally {
  if ($ingredientStmt instanceof mysqli_stmt) {
    $ingredientStmt->close();
  }
  if ($insertStmt instanceof mysqli_stmt) {
    $insertStmt->close();
  }
}

header('Location: ' . publicUrl('products/physical.php?success=1'));
exit;
