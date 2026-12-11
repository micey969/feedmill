<?php
if ($argc === 1) {
  foreach (['render-audit', 'render-physical', 'render-variance', 'render-mixing', 'render-mixing-new', 'physical', 'physical-conflict', 'physical-audit-failure', 'variance', 'variance-conflict', 'variance-audit-failure', 'mixing', 'mixing-conflict', 'mixing-audit-failure', 'mixing-note', 'mixing-date', 'mixing-date-invalid', 'mixing-date-conflict'] as $case) {
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($case), $status);
    if ($status !== 0) {
      exit($status);
    }
  }
  exit;
}

require_once __DIR__ . '/../app/init.php';
require_once __DIR__ . '/../app/helpers/sheet_snapshot.php';
$testPort = getenv('SHEET_TEST_PORT');
if ($testPort === false || !ctype_digit($testPort)) {
  throw new RuntimeException('Set SHEET_TEST_PORT to an isolated local MySQL test server.');
}
$conn = new mysqli('127.0.0.1', 'root', '', 'test', (int) $testPort);
$conn->set_charset('utf8mb4');
session_id('sheet-test-' . bin2hex(random_bytes(8)));
session_start();
$_SESSION['user'] = 'sheet-test';
$_SESSION['role'] = 'admin';
$_SESSION['full_name'] = 'Test User';
$_SESSION['job_title'] = 'Tester';
$_SERVER['REQUEST_METHOD'] = 'POST';

function checkSheetTest(bool $condition, string $message): void
{
  if (!$condition) {
    throw new RuntimeException($message);
  }
}

$case = $argv[1];
if ($case === 'render-audit') {
  $_SERVER['REQUEST_METHOD'] = 'GET';
  $conn->query('CREATE TEMPORARY TABLE audit_log (username VARCHAR(100), action_type VARCHAR(50), time_stamp TIMESTAMP NULL, ip_address VARCHAR(50), details TEXT)');
  $stmt = $conn->prepare('INSERT INTO audit_log VALUES (?, ?, NOW(), ?, ?)');
  $username = 'sheet-test';
  $action = 'UPDATE';
  $ip = '127.0.0.1';
  $details = "Updated stock:\nCorn 5 -> 7\nWheat 4 -> 3";
  $stmt->bind_param('ssss', $username, $action, $ip, $details);
  $stmt->execute();
  $stmt->close();
  ob_start();
  require __DIR__ . '/../public/admin/audit.php';
  $html = ob_get_clean();
  $dom = new DOMDocument();
  @$dom->loadHTML($html);
  $xpath = new DOMXPath($dom);
  $excerpts = $xpath->query('//td/div[contains(@class, "truncate")]');
  checkSheetTest($excerpts->length === 1 && $excerpts->item(0)->textContent === $details, 'Audit table must display a truncated excerpt.');
  $buttons = $xpath->query('//button[starts-with(@onclick, "openAuditModal(")]');
  $onclick = $buttons->length === 1 ? $buttons->item(0)->getAttribute('onclick') : '';
  $payload = json_decode(substr($onclick, strlen('openAuditModal(...'), -1), true);
  checkSheetTest(is_array($payload) && $payload[4] === $details, 'View Details must receive the full multiline audit entry.');
  $modal = $xpath->query('//*[@id="audit-details"]')->item(0);
  checkSheetTest($modal !== null && str_contains($modal->getAttribute('class'), 'whitespace-pre-wrap'), 'Audit details must preserve line breaks.');
  echo "render-audit passed\n";
  exit;
}
if (str_starts_with($case, 'render-')) {
  $_SERVER['REQUEST_METHOD'] = 'GET';
  $conn->query('CREATE TEMPORARY TABLE mixing_sheet (mixing_sheet_id INT, formula_id VARCHAR(50), miller_user_id INT, account_user_id INT, date_time DATETIME, note TEXT, required_production_tons INT, batch_configuration_tons DECIMAL(2,1), calculated_bags_produced DECIMAL(6,2), actual_bags_produced DECIMAL(6,2), variance_bags_produced DECIMAL(6,2), last_modified DATETIME)');
  $conn->query("INSERT INTO mixing_sheet VALUES (1, 'OLD', 1, 1, '2026-01-01 00:00:00', 'note', 2, 1, 88.18, 90, 1.82, '2026-01-01 00:00:00')");
  $conn->query('CREATE TEMPORARY TABLE v_ingredient_usage (mixing_sheet_id INT, formula_id VARCHAR(50), ingredients_id INT, ingredients VARCHAR(100), date_time DATETIME, required_production_tons INT, calculated_bags_produced DECIMAL(6,2), actual_bags_produced DECIMAL(6,2), variance_bags_produced DECIMAL(6,2), calculated_per_batch_used_kgs DECIMAL(6,2), calculated_total_used_kgs DECIMAL(7,2), actual_total_used_kgs DECIMAL(7,2), total_variance_kgs DECIMAL(7,2))');
  $conn->query("INSERT INTO v_ingredient_usage VALUES (1, 'OLD', 1, 'Ingredient', '2026-01-01', 2, 88.18, 90, 1.82, 10, 20, 21.25, 1.25)");
  $conn->query('CREATE TEMPORARY TABLE v_ingredients_closing_stock (closing_stock_id INT, date_time DATETIME, ingredients_id INT, ingredients VARCHAR(100), quantity_kgs DECIMAL(9,2))');
  $conn->query("INSERT INTO v_ingredients_closing_stock VALUES (10, '2026-01-01', 1, 'Ingredient', 5)");
  $conn->query('CREATE TEMPORARY TABLE v_formulas (formula_id VARCHAR(50), formula_name VARCHAR(100), description TEXT, ingredients_id INT, ingredients VARCHAR(100), quantity_kgs DECIMAL(6,2), formula_active_flag INT, ingredients_active_flag INT)');
  $conn->query("INSERT INTO v_formulas VALUES ('OLD', 'Feed', '', 1, 'Ingredient', 10, 1, 1)");
  $conn->query('CREATE TEMPORARY TABLE formula_metadata (formula_id VARCHAR(50), name VARCHAR(100), description TEXT)');
  $conn->query("INSERT INTO formula_metadata VALUES ('OLD', 'Feed', '')");
  $conn->query('CREATE TEMPORARY TABLE millers (user_id INT, full_name VARCHAR(100), job_title VARCHAR(100), active_flag INT)');
  $conn->query("INSERT INTO millers VALUES (1, 'Miller', 'Operator', 1)");
  $_GET = $case === 'render-physical' ? ['page' => 2] : ($case === 'render-mixing-new' ? [] : ['id' => 1]);
  ob_start();
  require __DIR__ . ($case === 'render-physical' ? '/../public/products/physical.php' : ($case === 'render-variance' ? '/../public/production/variance.php' : '/../public/production/mixing.php'));
  $html = ob_get_clean();
  $dom = new DOMDocument();
  @$dom->loadHTML($html);
  $xpath = new DOMXPath($dom);
  $field = $case === 'render-physical' ? 'quantities[10]' : ($case === 'render-variance' ? 'actual_qty[1]' : 'required_production_tons');
  $inputs = $xpath->query('//input[@name="' . $field . '"]');
  checkSheetTest($inputs->length === 1 && !$inputs->item(0)->hasAttribute('readonly') && !$inputs->item(0)->hasAttribute('disabled'), 'Sheet field must be editable.');
  if ($case === 'render-mixing' || $case === 'render-mixing-new') {
    $dateInput = $xpath->query('//input[@name="sheet_date"]')->item(0);
    checkSheetTest($dateInput !== null && $dateInput->hasAttribute('readonly') === ($case === 'render-mixing-new'), 'Only saved sheet dates should be editable.');
    $dateLabel = $xpath->query('//*[@id="sheet-date-print"]')->item(0);
    checkSheetTest($dateLabel !== null && str_contains($dateLabel->getAttribute('class'), 'date-print-label'), 'Print date must retain the formatted label.');
    if ($case === 'render-mixing') {
      checkSheetTest($dateInput->getAttribute('value') === '2026-01-01' && $dateLabel->textContent === 'Thursday 1 Jan, 2026', 'Saved sheet date and print format must match.');
    }
  }
  if ($case !== 'render-mixing-new') {
    checkSheetTest(str_contains($html, $case === 'render-physical' ? 'Update Physical Stock Count' : ($case === 'render-variance' ? 'Update Variance Record' : 'Update Mixing Sheet')), 'Update button missing.');
  }
  echo $case . " passed\n";
  exit;
}
$conflict = str_contains($case, 'conflict');
$auditFailure = str_contains($case, 'audit-failure');
$invalid = $case === 'mixing-date-invalid';
$conn->query('CREATE TEMPORARY TABLE audit_log (username VARCHAR(100), action_type VARCHAR(50), time_stamp TIMESTAMP NULL, ip_address VARCHAR(50)' . ($auditFailure ? '' : ', details TEXT') . ') ENGINE=InnoDB');
$conn->query('CREATE TEMPORARY TABLE mixing_sheet (mixing_sheet_id INT PRIMARY KEY, formula_id VARCHAR(50), miller_user_id INT, note TEXT, required_production_tons INT, batch_configuration_tons DECIMAL(2,1), calculated_bags_produced DECIMAL(6,2), actual_bags_produced DECIMAL(6,2), variance_bags_produced DECIMAL(6,2), last_modified DATETIME, date_time DATETIME) ENGINE=InnoDB');
$conn->query('CREATE TEMPORARY TABLE ingredient_usage (mixing_sheet_id INT, ingredients_id INT, calculated_per_batch_used_kgs DECIMAL(6,2), calculated_total_used_kgs DECIMAL(7,2), actual_total_used_kgs DECIMAL(7,2), total_variance_kgs DECIMAL(7,2), PRIMARY KEY (mixing_sheet_id, ingredients_id)) ENGINE=InnoDB');
$conn->query('CREATE TEMPORARY TABLE ingredients_closing_stock (closing_stock_id INT PRIMARY KEY, date_time DATETIME, ingredients_id INT, quantity_kgs DECIMAL(9,2)) ENGINE=InnoDB');
$conn->query('CREATE TEMPORARY TABLE ingredients (ingredients_id INT PRIMARY KEY, name VARCHAR(255), active_flag INT) ENGINE=InnoDB');
$conn->query('CREATE TEMPORARY TABLE millers (user_id INT, active_flag INT) ENGINE=InnoDB');
$conn->query('CREATE TEMPORARY TABLE v_formulas (formula_id VARCHAR(50), formula_active_flag INT, ingredients_id INT, ingredients_active_flag INT, quantity_kgs DECIMAL(6,2)) ENGINE=InnoDB');
$conn->query("INSERT INTO mixing_sheet VALUES (1, 'OLD', 1, 'old', 2, 1, 88.18, 90.00, 1.82, '2026-01-01 00:00:00', '2026-01-01 14:32:45')");
$conn->query('INSERT INTO ingredient_usage VALUES (1, 1, 10.00, 20.00, 21.25, 1.25), (1, 2, 5.00, 10.00, 9.00, -1.00)');
$conn->query("INSERT INTO v_formulas VALUES ('NEW', 1, 1, 1, 20.00), ('NEW', 1, 3, 1, 4.00)");
$conn->query("INSERT INTO ingredients VALUES (1, 'Corn', 1), (2, 'Wheat', 0), (3, 'Soy', 1)");
$conn->query("INSERT INTO ingredients_closing_stock VALUES (10, '2026-01-01 00:00:00', 1, 5.00), (11, '2026-01-01 00:00:00', 2, 4.50), (12, '2026-01-01 00:00:00', 3, 8.00)");
$_POST['_csrf_token'] = csrfToken();
$stmt = $conn->prepare('SELECT * FROM mixing_sheet WHERE mixing_sheet_id = ?');
$id = 1;
$stmt->bind_param('i', $id);
$stmt->execute();
$sheet = $stmt->get_result()->fetch_assoc();
$stmt->close();
$stmt = $conn->prepare('SELECT ingredients_id, calculated_per_batch_used_kgs, calculated_total_used_kgs, actual_total_used_kgs, total_variance_kgs FROM ingredient_usage WHERE mixing_sheet_id = ? ORDER BY ingredients_id');
$stmt->bind_param('i', $id);
$stmt->execute();
$usage = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

register_shutdown_function(static function () use ($conn, $case, $conflict, $auditFailure, $invalid): void {
  $logs = (int) $conn->query('SELECT COUNT(*) FROM audit_log')->fetch_row()[0];
  if (str_starts_with($case, 'physical')) {
    $value = $conn->query('SELECT quantity_kgs FROM ingredients_closing_stock WHERE closing_stock_id = 10')->fetch_row()[0];
    checkSheetTest((float) $value === (($conflict || $auditFailure) ? 5.0 : 7.25), 'Physical stock was not saved correctly.');
  } elseif (str_starts_with($case, 'variance')) {
    $row = $conn->query('SELECT actual_total_used_kgs, total_variance_kgs FROM ingredient_usage WHERE ingredients_id = 1')->fetch_assoc();
    checkSheetTest((float) $row['actual_total_used_kgs'] === (($conflict || $auditFailure) ? 21.25 : 23.75), 'Actual usage was not saved correctly.');
    checkSheetTest((float) $row['total_variance_kgs'] === (($conflict || $auditFailure) ? 1.25 : 3.75), 'Usage variance was not recalculated.');
  } else {
    $sheet = $conn->query('SELECT formula_id, actual_bags_produced, variance_bags_produced, date_time FROM mixing_sheet WHERE mixing_sheet_id = 1')->fetch_assoc();
    $rows = $conn->query('SELECT ingredients_id, actual_total_used_kgs, total_variance_kgs FROM ingredient_usage ORDER BY ingredients_id')->fetch_all(MYSQLI_ASSOC);
    if ($conflict || $auditFailure || $invalid || $case === 'mixing-note' || $case === 'mixing-date') {
      checkSheetTest($sheet['formula_id'] === 'OLD' && count($rows) === 2, 'Failed update was not rolled back.');
      checkSheetTest((float) $sheet['variance_bags_produced'] === 1.82 && (float) $rows[0]['actual_total_used_kgs'] === 21.25, 'Existing actuals or variance changed unexpectedly.');
    } else {
      checkSheetTest($sheet['formula_id'] === 'NEW' && (float) $sheet['actual_bags_produced'] === 90.0 && (float) $sheet['variance_bags_produced'] === -86.37, 'Mixing sheet bags were not preserved and recalculated.');
      checkSheetTest(count($rows) === 2 && (int) $rows[0]['ingredients_id'] === 1 && (float) $rows[0]['actual_total_used_kgs'] === 21.25 && (float) $rows[0]['total_variance_kgs'] === -58.75, 'Matching ingredient actual was not preserved.');
      checkSheetTest((int) $rows[1]['ingredients_id'] === 3 && $rows[1]['actual_total_used_kgs'] === null, 'New ingredient actual must be blank.');
    }
    $expectedDateTime = $case === 'mixing-date' ? '2026-02-02 14:32:45' : ($case === 'mixing-date-conflict' ? '2026-01-02 14:32:45' : '2026-01-01 14:32:45');
    checkSheetTest($sheet['date_time'] === $expectedDateTime, 'Sheet date or original time was not preserved correctly.');
  }
  checkSheetTest($logs === (($conflict || $auditFailure || $invalid) ? 0 : 1), 'Audit entry was not written correctly.');
  if ($logs === 1) {
    $details = $conn->query('SELECT details FROM audit_log')->fetch_row()[0];
    checkSheetTest(str_contains($details, ' -> '), 'Audit entry must include before and after values.');
    if ($case === 'physical') {
      checkSheetTest(str_contains($details, ":\nCorn 5.00 kg  -> 7.25\nWheat 4.50 kg  -> 3.00"), 'Audit must list each changed ingredient and its quantities on a separate line.');
      checkSheetTest(!str_contains($details, 'Soy'), 'Unchanged ingredients must not appear as edits.');
    } elseif ($case === 'variance') {
      checkSheetTest(str_contains($details, ":\nactual bags 90.00 -> 91.50\ningredient #1 actual kg 21.25 -> 23.75"), 'Audit must list each variance change on a separate line.');
    } elseif ($case === 'mixing') {
      checkSheetTest(str_contains($details, ":\nformula_id \"OLD\" -> \"NEW\"\nnote \"old\" -> \"updated\"\nrequired_production_tons 2 -> 4\n"), 'Audit must list metadata changes on separate lines.');
      checkSheetTest(str_contains($details, "\nremoved ingredient #2 ") && str_contains($details, "\ningredient #1 per batch kg 10.00 -> 20\ningredient #1 total kg 20.00 -> 80\n") && str_contains($details, "\nadded ingredient #3 "), 'Audit must list each ingredient change on a separate line.');
    } elseif ($case === 'mixing-date') {
      checkSheetTest(str_contains($details, "date 2026-01-01 -> 2026-02-02"), 'Date edits must be recorded in the audit log.');
    }
  }
  echo $case . " passed\n";
});

if (str_starts_with($case, 'physical')) {
  $stmt = $conn->prepare('SELECT closing_stock_id, quantity_kgs FROM ingredients_closing_stock WHERE date_time = ? ORDER BY closing_stock_id');
  $recordDate = '2026-01-01 00:00:00';
  $stmt->bind_param('s', $recordDate);
  $stmt->execute();
  $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
  $stmt->close();
  $_POST += ['record_date' => '2026-01-01 00:00:00', 'stock_date' => '2026-01-01', 'quantities' => [10 => '7.25', 11 => '3.00', 12 => '8.00'], 'snapshot' => $conflict ? 'stale' : hash('sha256', json_encode(array_map(static fn($row) => [$row['closing_stock_id'], $row['quantity_kgs']], $rows)))];
  require __DIR__ . '/../public/products/physical_save.php';
} elseif (str_starts_with($case, 'variance')) {
  $snapshot = hash('sha256', json_encode([$sheet['last_modified'], $sheet['actual_bags_produced'], array_map(static fn($row) => [$row['ingredients_id'], $row['calculated_total_used_kgs'], $row['actual_total_used_kgs']], $usage)]));
  $_POST += ['mixing_sheet_id' => '1', 'last_modified' => $sheet['last_modified'], 'actual_bags' => '91.50', 'actual_qty' => [1 => '23.75', 2 => '9.00'], 'snapshot' => $conflict ? 'stale' : $snapshot];
  require __DIR__ . '/../public/production/variance_save.php';
} else {
  $metadataOnly = $case === 'mixing-note' || str_starts_with($case, 'mixing-date');
  $_POST += ['mixing_sheet_id' => '1', 'formula_id' => $metadataOnly ? 'OLD' : 'NEW', 'batch_tonnes' => '1', 'required_production_tons' => $metadataOnly ? '2' : '4', 'miller_user_id' => '1', 'note' => 'updated', 'sheet_date' => $invalid ? '2026-02-30' : ($case === 'mixing-date' ? '2026-02-02' : '2026-01-01'), 'snapshot' => $conflict ? 'stale' : mixingSheetSnapshot($sheet, $usage)];
  if ($case === 'mixing-date-conflict') {
    $_POST['snapshot'] = mixingSheetSnapshot($sheet, $usage);
    $conn->query("UPDATE mixing_sheet SET date_time = '2026-01-02 14:32:45' WHERE mixing_sheet_id = 1");
  }
  require __DIR__ . '/../public/production/mixing_save.php';
}
