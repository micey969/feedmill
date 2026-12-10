<?php
require_once __DIR__ . '/../../app/init.php';
require_once __DIR__ . '/../../app/middleware/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  exit('Method not allowed.');
}

if (isset($_POST['mixing_sheet_id'])) {
  require __DIR__ . '/../../app/helpers/mixing_update.php';
  exit;
}

$formulaId = trim((string) ($_POST['formula_id'] ?? ''));
$batchInput = (string) ($_POST['batch_tonnes'] ?? '');
$productionInput = filter_var($_POST['required_production_tons'] ?? null, FILTER_VALIDATE_INT);
$millerId = filter_var($_POST['miller_user_id'] ?? null, FILTER_VALIDATE_INT);
$sheetDate = date('Y-m-d');
$note = trim((string) ($_POST['note'] ?? ''));
$batchSizes = ['0.5' => 0.5, '1' => 1.0, '2' => 2.0];
$maxProductionByBatch = ['0.5' => 5, '1' => 10, '2' => 20];
$date = DateTime::createFromFormat('!Y-m-d', $sheetDate);

if ($formulaId === '' || !isset($batchSizes[$batchInput]) || $productionInput === false || $productionInput < 1 || $productionInput > 127 || $millerId === false || $millerId <= 0 || !$date || $date->format('Y-m-d') !== $sheetDate) {
  header('Location: ' . publicUrl('production/mixing.php?error=invalid'));
  exit;
}

$batchTonnes = $batchSizes[$batchInput];
$calculatedBagsProduced = round(($productionInput * 1000) / 22.6796, 2);
$batchCount = $productionInput / $batchTonnes;
if (abs($batchCount - round($batchCount)) > 0.000001) {
  header('Location: ' . publicUrl('production/mixing.php?error=invalid'));
  exit;
}
$batchCount = (int) round($batchCount);

if ($batchCount > 10 || $productionInput > $maxProductionByBatch[$batchInput] || ($batchInput === '2' && $productionInput % 2 !== 0)) {
  header('Location: ' . publicUrl('production/mixing.php?error=invalid'));
  exit;
}

$username = (string) ($_SESSION['user'] ?? '');
$accountStmt = null;
$formulaStmt = null;
$millerStmt = null;
try {
  $accountStmt = $conn->prepare('SELECT user_id FROM accounts WHERE username = ? AND active_flag = 1 LIMIT 1');
  $formulaStmt = $conn->prepare('SELECT ingredients_id, quantity_kgs FROM v_formulas WHERE formula_id = ? AND formula_active_flag = 1 AND ingredients_id IS NOT NULL AND ingredients_active_flag = 1 ORDER BY ingredients_id');
  $millerStmt = $conn->prepare('SELECT user_id FROM millers WHERE user_id = ? AND active_flag = 1 LIMIT 1');
  if (!$accountStmt || !$formulaStmt || !$millerStmt) {
    throw new RuntimeException('Unable to prepare the mixing sheet.');
  }
  $accountStmt->bind_param('s', $username);
  $accountStmt->execute();
  $account = $accountStmt->get_result()->fetch_assoc();
  $formulaStmt->bind_param('s', $formulaId);
  $formulaStmt->execute();
  $formulaIngredients = $formulaStmt->get_result()->fetch_all(MYSQLI_ASSOC);
  $millerStmt->bind_param('i', $millerId);
  $millerStmt->execute();
  $miller = $millerStmt->get_result()->fetch_assoc();
} catch (Throwable $error) {
  header('Location: ' . publicUrl('production/mixing.php?error=save'));
  exit;
} finally {
  foreach ([$accountStmt, $formulaStmt, $millerStmt] as $statement) {
    if ($statement instanceof mysqli_stmt) {
      $statement->close();
    }
  }
}

if (!$account || !$miller || !$formulaIngredients) {
  header('Location: ' . publicUrl('production/mixing.php?error=invalid'));
  exit;
}

$usageRows = [];
foreach ($formulaIngredients as $ingredient) {
  $perBatch = (float) $ingredient['quantity_kgs'] * $batchTonnes;
  $total = $perBatch * $batchCount;
  if ($perBatch > 9999.99 || $total > 99999.99) {
    header('Location: ' . publicUrl('production/mixing.php?error=invalid'));
    exit;
  }
  $usageRows[] = [(int) $ingredient['ingredients_id'], $perBatch, $total];
}

$dateTime = $sheetDate . ' ' . date('H:i:s');
$accountId = (int) $account['user_id'];
$insertSheet = $conn->prepare('INSERT INTO mixing_sheet (formula_id, miller_user_id, account_user_id, date_time, note, required_production_tons, calculated_bags_produced, batch_configuration_tons) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
$insertUsage = $conn->prepare('INSERT INTO ingredient_usage (mixing_sheet_id, ingredients_id, calculated_per_batch_used_kgs, calculated_total_used_kgs) VALUES (?, ?, ?, ?)');
if (!$insertSheet || !$insertUsage) {
  header('Location: ' . publicUrl('production/mixing.php?error=save'));
  exit;
}

$transactionStarted = false;
try {
  $conn->begin_transaction();
  $transactionStarted = true;
  $insertSheet->bind_param('siissidd', $formulaId, $millerId, $accountId, $dateTime, $note, $productionInput, $calculatedBagsProduced, $batchTonnes);
  if (!$insertSheet->execute()) {
    throw new RuntimeException('Unable to save sheet metadata.');
  }
  $mixingSheetId = (int) $conn->insert_id;
  foreach ($usageRows as [$ingredientId, $perBatch, $total]) {
    $insertUsage->bind_param('iidd', $mixingSheetId, $ingredientId, $perBatch, $total);
    if (!$insertUsage->execute()) {
      throw new RuntimeException('Unable to save ingredient usage.');
    }
  }
  $conn->commit();
  $transactionStarted = false;
  logAction($conn, $username, 'ADD', 'Created mixing sheet #' . $mixingSheetId . ' for ' . $formulaId . ' (' . $productionInput . ' tonnes)');
} catch (Throwable $error) {
  if ($transactionStarted) {
    $conn->rollback();
  }
  header('Location: ' . publicUrl('production/mixing.php?error=save'));
  exit;
} finally {
  $insertSheet->close();
  $insertUsage->close();
}

header('Location: ' . publicUrl('production/mixing.php?page=1&saved=1'));
exit;