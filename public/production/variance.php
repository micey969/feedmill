<?php
require_once __DIR__ . '/../../app/init.php';
require_once __DIR__ . '/../../app/middleware/auth.php';

$sheetIds = [];
$sheetIdsResult = $conn->query('SELECT DISTINCT mixing_sheet_id FROM v_ingredient_usage ORDER BY mixing_sheet_id DESC');
if ($sheetIdsResult) {
  while ($row = $sheetIdsResult->fetch_assoc()) {
    $sheetIds[] = (int) $row['mixing_sheet_id'];
  }
}
$sheetCount = count($sheetIds);
$currentPage = 1;
$requestedSheetId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if (isset($_GET['page'])) {
  $currentPage = max(1, (int) $_GET['page']);
} elseif ($requestedSheetId) {
  $requestedPosition = array_search($requestedSheetId, $sheetIds, true);
  if ($requestedPosition !== false) {
    $currentPage = $requestedPosition + 1;
  }
}
$currentPage = max(1, min($currentPage, max(1, $sheetCount)));
$sheetId = $sheetIds[$currentPage - 1] ?? null;
$sheet = null;
$ingredients = [];
$calculatedIngredientTotal = 0.0;
$actualIngredientTotal = 0.0;
$ingredientVarianceTotal = 0.0;

if ($sheetCount > 0) {
  $usageStmt = $conn->prepare('SELECT mixing_sheet_id, formula_id, ingredients_id, ingredients, date_time, required_production_tons, calculated_bags_produced, actual_bags_produced, variance_bags_produced, calculated_total_used_kgs, actual_total_used_kgs, total_variance_kgs FROM v_ingredient_usage WHERE mixing_sheet_id = ? ORDER BY ingredients_id');
  $usageStmt->bind_param('i', $sheetId);
  $usageStmt->execute();
  $usageResult = $usageStmt->get_result();
  $versionStmt = $conn->prepare('SELECT last_modified FROM mixing_sheet WHERE mixing_sheet_id = ?');
  $versionStmt->bind_param('i', $sheetId);
  $versionStmt->execute();
  $versionRow = $versionStmt->get_result()->fetch_row();
  $sheetLastModified = (string) ($versionRow[0] ?? '');
  $versionStmt->close();
  while ($row = $usageResult->fetch_assoc()) {
    if ($sheet === null) {
      $sheet = $row;
    }
    $ingredients[] = $row;
    $calculatedQuantity = (float) $row['calculated_total_used_kgs'];
    $actualQuantity = (int) ($row['actual_total_used_kgs'] ?? 0);
    $calculatedIngredientTotal += $calculatedQuantity;
    $actualIngredientTotal += $actualQuantity;
    $ingredientVarianceTotal += $actualQuantity - $calculatedQuantity;
  }
  $usageStmt->close();
}

$quantitiesComplete = $ingredients !== [];
foreach ($ingredients as $ingredient) {
  if ($ingredient['actual_total_used_kgs'] === null) {
    $quantitiesComplete = false;
    break;
  }
}
$isReadOnly = $quantitiesComplete && $sheet['actual_bags_produced'] !== null;

function variancePageUrl(?int $id): string {
  return htmlspecialchars(publicUrl('production/variance.php' . ($id === null ? '' : '?id=' . $id)), ENT_QUOTES, 'UTF-8');
}

function varianceNumber($value, int $decimals = 2): string {
  return number_format((float) $value, $decimals, '.', ',');
}

function varianceQuantityNumber($value): string {
  return varianceNumber($value, 2);
}
?>

<!DOCTYPE html>
<html lang="en">
<?php 
  $pageTitle = 'ECGC - Materials Used';
  require_once __DIR__ . '/../../app/views/includes/head.php'; 
?>

<body class="bg-slate-100 h-screen text-slate-800 font-sans antialiased flex flex-col md:flex-row overflow-hidden">
  <?php require_once __DIR__ . '/../../app/views/includes/sidebar.php'; ?>

  <main id="main-content" class="flex-1 flex flex-col min-w-0 overflow-y-auto h-screen">
    <div class="h-1.5 shrink-0 bg-red-600 w-full sticky top-0 z-10 no-print"></div>

    <header class="bg-white border-b border-slate-200 px-6 sm:px-8 py-4 flex flex-wrap items-center justify-between gap-4 sticky top-1.5 z-10 shadow-xs">
      <div>
        <nav class="flex items-center gap-2 text-xs text-slate-400 font-medium">
          <a href="<?php echo htmlspecialchars(publicUrl('index.php'), ENT_QUOTES, 'UTF-8'); ?>" class="hover:text-red-600 transition">Main Hub</a>
          <span>/</span><span class="text-slate-600">Production</span>
        </nav>
        <h1 class="text-lg font-bold text-slate-900">Materials Used</h1>
      </div>

      <div class="flex items-center gap-3 no-print">
        <nav aria-label="Mixing sheet variance pagination" class="flex items-center bg-slate-100 p-1 rounded-xl border border-slate-200 text-xs font-medium">
          <?php
            $varianceNav = [
              ['Last Record', 1, $currentPage === 1, 'M11 19l-7-7 7-7m8 14l-7-7 7-7'],
              ['Next Record', max(1, $currentPage - 1), $currentPage === 1, 'M15 19l-7-7 7-7'],
            ];
            $varianceNavAfter = [
              ['Previous Record', min($sheetCount, $currentPage + 1), $currentPage >= $sheetCount, 'M9 5l7 7-7 7'],
              ['First Record', $sheetCount, $currentPage >= $sheetCount, 'M13 5l7 7-7 7M5 5l7 7-7 7'],
            ];
            $renderVarianceNav = function (array $items) {
              foreach ($items as [$label, $page, $disabled, $path]) {
                $href = htmlspecialchars(publicUrl('production/variance.php?page=' . $page), ENT_QUOTES, 'UTF-8');
                echo '<a href="' . $href . '" class="px-2 py-1 ' . ($disabled ? 'text-slate-300 pointer-events-none' : 'text-slate-600 hover:text-slate-900 hover:bg-white') . ' rounded-lg transition" title="' . $label . '" aria-label="' . $label . '">'
                  . '<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="' . $path . '"></path></svg></a>';
              }
            };
            $renderVarianceNav($varianceNav);
          ?>
          <span class="px-3 font-semibold text-slate-700" aria-live="polite"><?php echo $sheetId !== null ? 'Sheet #' . (int) $sheetId : 'No Records'; ?></span>
          <?php $renderVarianceNav($varianceNavAfter); ?>
      </div>
    </header>

    <div id="printable-content" class="p-6 sm:p-8 max-w-6xl space-y-6">
      <?php if (isset($_GET['success'])): ?>
        <div class="p-3 bg-emerald-50 border border-emerald-200 text-emerald-800 rounded-lg text-sm" role="status"><?php echo $quantitiesComplete && !$isReadOnly ? 'Actual quantities saved. Enter actual bags to finalize the record.' : 'Variance saved.'; ?></div>
      <?php endif; ?>
      <?php if (isset($_GET['error'])): ?>
        <?php $varianceError = match ($_GET['error']) {
          'finalized' => 'This mixing sheet variance has already been finalized and cannot be edited.',
          'conflict' => 'This mixing sheet was modified by another user while you were editing. Reload the sheet and re-enter your values.',
          'invalid' => 'The submitted variance is invalid. Check the bag and ingredient quantities, then try again.',
          default => 'The variance could not be saved. Please try again.',
        }; ?>
        <div class="p-3 bg-red-50 border border-red-200 text-red-800 rounded-lg text-sm" role="alert"><?php echo htmlspecialchars($varianceError); ?></div>
      <?php endif; ?>

      <?php if ($isReadOnly): ?>
        <div class="p-3 bg-slate-100 border border-slate-200 text-slate-600 rounded-lg text-sm flex items-center gap-2" role="status">
          <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"></path></svg>
          <span>This record is read-only.</span>
        </div>
      <?php elseif ($quantitiesComplete): ?>
        <div class="p-3 bg-slate-100 border border-slate-200 text-slate-600 rounded-lg text-sm" role="status">Actual quantities are saved and cannot be changed. Enter actual bags to finalize the record.</div>
      <?php endif; ?>

      <?php if ($sheet === null): ?>
        <div class="bg-white rounded-xl border border-slate-200 p-8 text-center text-sm text-slate-500">No mixing sheet ingredient usage records were found.</div>
      <?php else: ?>
        <form action="<?php echo htmlspecialchars(publicUrl('production/variance_save.php'), ENT_QUOTES, 'UTF-8'); ?>" method="POST" class="space-y-6">
          <?php echo csrfField(); ?>
          <input type="hidden" name="mixing_sheet_id" value="<?php echo (int) $sheetId; ?>">
          <input type="hidden" name="last_modified" value="<?php echo htmlspecialchars($sheetLastModified); ?>">

          <section class="bg-white rounded-2xl border border-slate-200 shadow-xs p-5 grid grid-cols-1 md:grid-cols-3 gap-4">
            <div>
              <label class="block text-[10px] font-bold text-slate-400 uppercase tracking-wider">Sheet Number</label>
              <p class="text-base font-mono font-bold text-slate-900"><?php echo (int) $sheetId; ?></p>
            </div>
            <div>
              <label class="block text-[10px] font-bold text-slate-400 uppercase tracking-wider">Date</label>
              <p class="text-sm font-semibold text-slate-800"><?php echo htmlspecialchars(date('n/j/Y', strtotime($sheet['date_time'])), ENT_QUOTES, 'UTF-8'); ?></p>
            </div>
            <div>
              <label class="block text-[10px] font-bold text-slate-400 uppercase tracking-wider">Feed Type</label>
              <p class="text-sm font-mono font-bold text-red-600"><?php echo htmlspecialchars($sheet['formula_id'], ENT_QUOTES, 'UTF-8'); ?></p>
            </div>
          </section>

          <section class="grid grid-cols-2 lg:grid-cols-3 gap-4">
            <div class="bg-white p-4 rounded-2xl border border-slate-200 shadow-xs">
              <p class="text-[10px] font-bold text-slate-400 uppercase tracking-wider">Bags Produced</p>
              <p class="text-xl font-mono font-bold text-slate-900 mt-1"><?php echo varianceNumber($sheet['calculated_bags_produced']); ?></p>
            </div>
            <div class="bg-white p-4 rounded-2xl border border-slate-200 shadow-xs">
              <label for="actual-bags" class="block text-[10px] font-bold text-slate-500 uppercase tracking-wider mb-1">Actual Bags</label>
              <input id="actual-bags" name="actual_bags" type="number" min="0" max="9999.99" step="0.01" <?php echo $quantitiesComplete && !$isReadOnly ? 'required' : ''; ?> value="<?php echo htmlspecialchars((string) ($sheet['actual_bags_produced'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" <?php echo $isReadOnly ? 'readonly disabled' : ''; ?> class="w-full bg-slate-50 border border-slate-300 rounded-lg px-2.5 py-1 text-sm font-mono font-bold text-slate-900 focus:bg-white focus:outline-none focus:ring-2 focus:ring-red-600 disabled:opacity-60 disabled:cursor-not-allowed">
            </div>
            <div class="bg-white p-4 rounded-2xl border border-slate-200 shadow-xs">
              <p class="text-[10px] font-bold text-slate-400 uppercase tracking-wider">Bag Variance</p>
              <p id="bag-variance" class="text-xl font-mono font-bold text-red-600 mt-1"><?php echo varianceNumber((float) ($sheet['actual_bags_produced'] ?? 0) - (float) $sheet['calculated_bags_produced']); ?></p>
            </div>
          </section>

          <section class="bg-white rounded-2xl border border-slate-200 shadow-xs overflow-hidden">
            <div class="p-5 border-b border-slate-100 flex items-center justify-between">
              <h2 class="text-sm font-bold text-slate-900 uppercase tracking-wider">Raw Ingredients Usage &amp; Variance</h2>
              <span class="text-xs text-slate-400 font-medium">Quantities measured in Kg</span>
            </div>
            <div class="overflow-x-auto">
              <table class="w-full text-left text-xs border-collapse">
                <thead>
                  <tr class="bg-slate-50 text-slate-600 font-bold uppercase tracking-wider border-b border-slate-200">
                    <th class="py-3 px-5">Raw Ingredient</th>
                    <th class="py-3 px-5 text-right w-44">Quantity Used</th>
                    <th class="py-3 px-5 text-right w-48">Actual Qty Used</th>
                    <th class="py-3 px-5 text-right w-44">Variance</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 font-medium text-slate-800">
                  <?php foreach ($ingredients as $ingredient): ?>
                    <tr class="hover:bg-slate-50/50 transition">
                      <td class="py-3 px-5 font-bold text-slate-900"><?php echo htmlspecialchars($ingredient['ingredients'], ENT_QUOTES, 'UTF-8'); ?></td>
                      <td class="py-3 px-5 text-right font-mono font-semibold"><?php echo varianceQuantityNumber($ingredient['calculated_total_used_kgs']); ?></td>
                      <td class="py-3 px-5">
                        <input type="number" min="0" max="99999.99" step="0.01" required name="actual_qty[<?php echo (int) $ingredient['ingredients_id']; ?>]" value="<?php echo htmlspecialchars((string) ($ingredient['actual_total_used_kgs'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" data-calculated="<?php echo number_format((float) $ingredient['calculated_total_used_kgs'], 2, '.', ''); ?>" <?php echo $quantitiesComplete ? 'readonly disabled' : ''; ?> class="actual-quantity w-full text-right bg-slate-50 border border-slate-300 rounded-lg px-2.5 py-1.5 font-mono text-xs font-semibold focus:bg-white focus:ring-1 focus:ring-red-600 disabled:opacity-60 disabled:cursor-not-allowed">
                      </td>
                      <td class="py-3 px-5 text-right font-mono font-semibold ingredient-variance"><?php echo varianceQuantityNumber((int) ($ingredient['actual_total_used_kgs'] ?? 0) - (float) $ingredient['calculated_total_used_kgs']); ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
                <tfoot><tr class="bg-slate-50 border-t-2 border-slate-300 font-bold text-slate-900">
                  <td class="py-3.5 px-5 uppercase tracking-wider">Total</td>
                  <td id="calculated-total" class="py-3.5 px-5 text-right font-mono text-sm"><?php echo varianceQuantityNumber($calculatedIngredientTotal); ?></td>
                  <td id="actual-total" class="py-3.5 px-5 text-right font-mono text-sm"><?php echo varianceNumber($actualIngredientTotal); ?></td>
                  <td id="variance-total" class="py-3.5 px-5 text-right font-mono text-sm text-slate-600"><?php echo varianceQuantityNumber($ingredientVarianceTotal); ?></td>
                </tr></tfoot>
              </table>
            </div>
            <?php if (!$isReadOnly): ?>
              <div class="p-4 bg-slate-50 border-t border-slate-200 flex items-center justify-end gap-3 no-print">
                <a href="<?php echo variancePageUrl($sheetId); ?>" class="px-5 py-2 bg-rose-50 hover:bg-rose-100 text-rose-700 font-bold text-xs rounded-xl border border-rose-200 transition">Undo Changes</a>
                <button type="submit" class="px-6 py-2 bg-red-600 hover:bg-red-700 text-white font-bold text-xs rounded-xl shadow-lg shadow-red-600/20 transition flex items-center gap-1.5">
                  <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg><span>Save Variance Record</span>
                </button>
              </div>
            <?php endif; ?>
          </section>
        </form>
      <?php endif; ?>
    </div>
  </main>

  <script>
    const actualBagsInput = document.getElementById('actual-bags');
    const bagVarianceOutput = document.getElementById('bag-variance');
    const quantityInputs = document.querySelectorAll('.actual-quantity');

    function updateVarianceTotals() {
      if (actualBagsInput && bagVarianceOutput) {
        const bagsProduced = <?php echo $sheet === null ? '0' : json_encode((float) $sheet['calculated_bags_produced']); ?>;
        bagVarianceOutput.textContent = (Number(actualBagsInput.value || 0) - bagsProduced).toFixed(2);
      }

      let actualTotal = 0;
      let varianceTotal = 0;
      quantityInputs.forEach((input) => {
        const actual = Number(input.value || 0);
        const variance = actual - Number(input.dataset.calculated || 0);
        const varianceCell = input.closest('tr').querySelector('.ingredient-variance');
        actualTotal += actual;
        varianceTotal += variance;
        varianceCell.textContent = variance.toFixed(2);
      });
      const actualTotalOutput = document.getElementById('actual-total');
      const varianceTotalOutput = document.getElementById('variance-total');
      if (actualTotalOutput) actualTotalOutput.textContent = actualTotal.toFixed(2);
      if (varianceTotalOutput) varianceTotalOutput.textContent = varianceTotal.toFixed(2);
    }

    actualBagsInput?.addEventListener('input', updateVarianceTotals);
    quantityInputs.forEach((input) => input.addEventListener('input', updateVarianceTotals));
    updateVarianceTotals();
  </script>
  <script src="<?php echo htmlspecialchars(publicUrl('assets/js/non_negative_numbers.js')); ?>"></script>
</body>
</html>
