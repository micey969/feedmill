<?php
require_once __DIR__ . '/sheet_snapshot.php';

$sheetId = filter_var($_POST['mixing_sheet_id'] ?? null, FILTER_VALIDATE_INT);
$redirect = static function (string $status, bool $success = false) use ($sheetId): never {
  $query = ['id' => $sheetId, $success ? 'saved' : 'error' => $status];
  header('Location: ' . publicUrl('production/mixing.php') . '?' . http_build_query($query));
  exit;
};
$formulaId = is_string($_POST['formula_id'] ?? null) ? trim($_POST['formula_id']) : '';
$batchInput = is_string($_POST['batch_tonnes'] ?? null) ? $_POST['batch_tonnes'] : '';
$production = filter_var($_POST['required_production_tons'] ?? null, FILTER_VALIDATE_INT);
$millerId = filter_var($_POST['miller_user_id'] ?? null, FILTER_VALIDATE_INT);
$sheetDate = is_string($_POST['sheet_date'] ?? null) ? trim($_POST['sheet_date']) : '';
$date = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $sheetDate) ? DateTime::createFromFormat('!Y-m-d', $sheetDate) : false;
$validSheetDate = $date && $date->format('Y-m-d') === $sheetDate && $sheetDate >= '1000-01-01';
$note = is_string($_POST['note'] ?? null) ? trim($_POST['note']) : '';
$snapshot = is_string($_POST['snapshot'] ?? null) ? $_POST['snapshot'] : '';
$batchSizes = ['0.5' => 0.5, '1' => 1.0, '2' => 2.0];
$maxProduction = ['0.5' => 5, '1' => 10, '2' => 20];
if (!$sheetId || $sheetId < 1 || $formulaId === '' || !isset($batchSizes[$batchInput]) || !$production || $production < 1 || $production > $maxProduction[$batchInput] || !$millerId || $millerId < 1 || !$validSheetDate || ($batchInput === '2' && $production % 2 !== 0)) {
  $redirect('invalid');
}
$batchTonnes = $batchSizes[$batchInput];
$batchCount = $production / $batchTonnes;
$failure = 'save';
$transactionStarted = false;
try {
  if (!$conn->begin_transaction()) {
    throw new RuntimeException('Unable to start mixing sheet update.');
  }
  $transactionStarted = true;
  $stmt = $conn->prepare('SELECT * FROM mixing_sheet WHERE mixing_sheet_id = ? FOR UPDATE');
  $stmt->bind_param('i', $sheetId);
  if (!$stmt->execute()) {
    throw new RuntimeException('Unable to load mixing sheet.');
  }
  $sheet = $stmt->get_result()->fetch_assoc();
  $stmt->close();
  $stmt = $conn->prepare('SELECT ingredients_id, calculated_per_batch_used_kgs, calculated_total_used_kgs, actual_total_used_kgs, total_variance_kgs FROM ingredient_usage WHERE mixing_sheet_id = ? ORDER BY ingredients_id FOR UPDATE');
  $stmt->bind_param('i', $sheetId);
  if (!$stmt->execute()) {
    throw new RuntimeException('Unable to load ingredient usage.');
  }
  $usage = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
  $stmt->close();
  if (!$sheet || !hash_equals(mixingSheetSnapshot($sheet, $usage), $snapshot)) {
    $failure = 'conflict';
    throw new RuntimeException('Mixing sheet changed or no longer exists.');
  }
  if ($millerId !== (int) $sheet['miller_user_id']) {
    $stmt = $conn->prepare('SELECT user_id FROM millers WHERE user_id = ? AND active_flag = 1');
    $stmt->bind_param('i', $millerId);
    if (!$stmt->execute()) {
      throw new RuntimeException('Unable to validate miller.');
    }
    $validMiller = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    if (!$validMiller) {
      $failure = 'invalid';
      throw new RuntimeException('Invalid miller.');
    }
  }
  $formulaChanged = $formulaId !== $sheet['formula_id'];
  $productionChanged = $production !== (int) $sheet['required_production_tons'] || $batchTonnes !== (float) $sheet['batch_configuration_tons'];
  $changes = [];
  $oldDate = $sheet['date_time'] === null ? null : substr($sheet['date_time'], 0, 10);
  if ($oldDate !== $sheetDate) {
    $changes[] = 'date ' . ($oldDate ?? 'blank') . ' -> ' . $sheetDate;
  }
  $dateTime = $sheetDate . ' ' . ($sheet['date_time'] === null ? '00:00:00' : substr($sheet['date_time'], 11, 8));
  foreach (['formula_id' => $formulaId, 'miller_user_id' => $millerId, 'note' => $note, 'required_production_tons' => $production, 'batch_configuration_tons' => $batchTonnes] as $field => $value) {
    $different = in_array($field, ['miller_user_id', 'required_production_tons', 'batch_configuration_tons'], true)
      ? (float) $sheet[$field] !== (float) $value : (string) $sheet[$field] !== (string) $value;
    if ($different) {
      $changes[] = $field . ' ' . json_encode($sheet[$field]) . ' -> ' . json_encode($value);
    }
  }
  if ($formulaChanged || $productionChanged) {
    $oldUsage = [];
    foreach ($usage as $row) {
      $oldUsage[(int) $row['ingredients_id']] = $row;
    }
    if ($formulaChanged) {
      $stmt = $conn->prepare('SELECT ingredients_id, quantity_kgs FROM v_formulas WHERE formula_id = ? AND formula_active_flag = 1 AND ingredients_id IS NOT NULL AND ingredients_active_flag = 1 ORDER BY ingredients_id');
      $stmt->bind_param('s', $formulaId);
      if (!$stmt->execute()) {
        throw new RuntimeException('Unable to load formula ingredients.');
      }
      $formulaIngredients = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
      $stmt->close();
    } else {
      $formulaIngredients = array_map(static fn($row) => [
        'ingredients_id' => $row['ingredients_id'],
        'quantity_kgs' => (float) $row['calculated_per_batch_used_kgs'] / (float) $sheet['batch_configuration_tons'],
      ], $usage);
    }
    if (!$formulaIngredients) {
      $failure = 'invalid';
      throw new RuntimeException('No formula ingredients found.');
    }
    $newUsage = [];
    foreach ($formulaIngredients as $ingredient) {
      $id = (int) $ingredient['ingredients_id'];
      $rawPerBatch = (float) $ingredient['quantity_kgs'] * $batchTonnes;
      $perBatch = round($rawPerBatch, 2);
      $total = round($rawPerBatch * $batchCount, 2);
      if ($perBatch > 9999.99 || $total > 99999.99) {
        $failure = 'invalid';
        throw new RuntimeException('Calculated ingredient quantity exceeds its limit.');
      }
      $actual = $oldUsage[$id]['actual_total_used_kgs'] ?? null;
      $variance = $actual === null ? null : round((float) $actual - $total, 2);
      $newUsage[$id] = [$perBatch, $total, $actual, $variance];
    }
    $delete = $conn->prepare('DELETE FROM ingredient_usage WHERE mixing_sheet_id = ? AND ingredients_id = ?');
    $update = $conn->prepare('UPDATE ingredient_usage SET calculated_per_batch_used_kgs = ?, calculated_total_used_kgs = ?, total_variance_kgs = ? WHERE mixing_sheet_id = ? AND ingredients_id = ?');
    $insert = $conn->prepare('INSERT INTO ingredient_usage (mixing_sheet_id, ingredients_id, calculated_per_batch_used_kgs, calculated_total_used_kgs) VALUES (?, ?, ?, ?)');
    foreach ($oldUsage as $id => $row) {
      if (!isset($newUsage[$id])) {
        $delete->bind_param('ii', $sheetId, $id);
        if (!$delete->execute()) {
          throw new RuntimeException('Unable to remove ingredient usage.');
        }
        $changes[] = 'removed ingredient #' . $id . ' calculated kg ' . $row['calculated_total_used_kgs'] . ', actual kg ' . ($row['actual_total_used_kgs'] ?? 'blank');
      }
    }
    foreach ($newUsage as $id => [$perBatch, $total, $actual, $variance]) {
      if (isset($oldUsage[$id])) {
        $update->bind_param('dddii', $perBatch, $total, $variance, $sheetId, $id);
        if (!$update->execute()) {
          throw new RuntimeException('Unable to update ingredient usage.');
        }
        if ((float) $oldUsage[$id]['calculated_per_batch_used_kgs'] !== $perBatch) {
          $changes[] = 'ingredient #' . $id . ' per batch kg ' . $oldUsage[$id]['calculated_per_batch_used_kgs'] . ' -> ' . $perBatch;
        }
        if ((float) $oldUsage[$id]['calculated_total_used_kgs'] !== $total) {
          $changes[] = 'ingredient #' . $id . ' total kg ' . $oldUsage[$id]['calculated_total_used_kgs'] . ' -> ' . $total;
        }
      } else {
        $insert->bind_param('iidd', $sheetId, $id, $perBatch, $total);
        if (!$insert->execute()) {
          throw new RuntimeException('Unable to add ingredient usage.');
        }
        $changes[] = 'added ingredient #' . $id . ' total kg ' . $total . ', actual kg blank';
      }
    }
    $delete->close();
    $update->close();
    $insert->close();
  }
  $calculatedBags = $productionChanged ? round($production * 1000 / 22.6796, 2) : (float) $sheet['calculated_bags_produced'];
  $bagVariance = $productionChanged
    ? ($sheet['actual_bags_produced'] === null ? null : round((float) $sheet['actual_bags_produced'] - $calculatedBags, 2))
    : $sheet['variance_bags_produced'];
  $stmt = $conn->prepare('UPDATE mixing_sheet SET formula_id = ?, miller_user_id = ?, note = ?, required_production_tons = ?, batch_configuration_tons = ?, calculated_bags_produced = ?, variance_bags_produced = ?, date_time = ? WHERE mixing_sheet_id = ?');
  $stmt->bind_param('sisidddsi', $formulaId, $millerId, $note, $production, $batchTonnes, $calculatedBags, $bagVariance, $dateTime, $sheetId);
  if (!$stmt->execute()) {
    throw new RuntimeException('Unable to update mixing sheet.');
  }
  $stmt->close();
  logActionRequired($conn, $_SESSION['user'] ?? 'unknown', 'UPDATE', 'Updated mixing sheet #' . $sheetId . ':' . ($changes ? "\n" . implode("\n", $changes) : ' no changes'));
  if (!$conn->commit()) {
    throw new RuntimeException('Unable to commit mixing sheet update.');
  }
  $transactionStarted = false;
} catch (Throwable $error) {
  if ($transactionStarted) {
    $conn->rollback();
  }
  error_log('mixing_update: ' . $error->getMessage());
  $redirect($failure);
}
$redirect('1', true);
