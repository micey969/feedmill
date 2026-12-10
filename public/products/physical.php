<?php
require_once __DIR__ . '/../../app/init.php';
require_once __DIR__ . '/../../app/middleware/auth.php';

$currentPage = max(1, (int) ($_GET['page'] ?? 1));
$stockPageError = '';
$stockError = match ($_GET['error'] ?? '') {
  'invalid' => 'Check the stock date and ingredient quantities, then try again.',
  'future' => 'Stock entries cannot be dated in the future.',
  'duplicate' => 'A physical stock count has already been saved for that date.',
  'conflict' => 'This stock count was changed by another user. Reload it and re-enter your changes.',
  'save' => 'The physical stock count could not be saved. Please try again.',
  default => '',
};
$stockSuccess = isset($_GET['success']);
$ingredients = [];
$stockDates = [];

try {
  $dateResult = $conn->query('SELECT date_time FROM v_ingredients_closing_stock GROUP BY date_time ORDER BY date_time DESC');
  if (!$dateResult) {
    throw new RuntimeException('Unable to load stock history.');
  }
  while ($row = $dateResult->fetch_assoc()) {
    $stockDates[] = $row['date_time'];
  }

  $totalPages = 1 + count($stockDates);
  if (is_string($_GET['date'] ?? null)) {
    $position = array_search($_GET['date'], $stockDates, true);
    if ($position !== false) {
      $currentPage = $position + 2;
    }
  }
  $currentPage = min($currentPage, $totalPages);
  $selectedDate = null;
  $isNewEntry = $currentPage === 1;

  if ($isNewEntry) {
    $ingredientResult = $conn->query('SELECT name AS ingredient FROM ingredients WHERE active_flag = 1 ORDER BY name ASC');
    if (!$ingredientResult) {
      throw new RuntimeException('Unable to load active ingredients.');
    }
    while ($row = $ingredientResult->fetch_assoc()) {
      $ingredients[] = ['name' => $row['ingredient'], 'quantity' => ''];
    }
  }

  if ($currentPage > 1) {
    $selectedDate = $stockDates[$currentPage - 2] ?? null;
    if ($selectedDate !== null) {
      $stockStmt = $conn->prepare('SELECT closing_stock_id, ingredients AS ingredient, quantity_kgs FROM v_ingredients_closing_stock WHERE date_time = ? ORDER BY closing_stock_id ASC');
      if (!$stockStmt) {
        throw new RuntimeException('Unable to load the saved stock record.');
      }
    $stockStmt->bind_param('s', $selectedDate);
    $stockStmt->execute();
    $stockSnapshotRows = [];
    foreach ($stockStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
      $ingredients[] = ['id' => $row['closing_stock_id'], 'name' => $row['ingredient'], 'quantity' => $row['quantity_kgs']];
      $stockSnapshotRows[] = [$row['closing_stock_id'], $row['quantity_kgs']];
    }
    $stockStmt->close();
    $stockSnapshot = hash('sha256', json_encode($stockSnapshotRows));
    usort($ingredients, static fn($a, $b) => strcasecmp($a['name'], $b['name']));
    }
  }
} catch (Throwable $error) {
  $stockPageError = 'Stock records could not be loaded. Please refresh the page or try again later.';
  $ingredients = [];
  $stockDates = [];
  $selectedDate = null;
  $currentPage = 1;
  $totalPages = 1;
  $isNewEntry = true;
}

$ingredientColumns = array_chunk($ingredients, max(1, (int) ceil(count($ingredients) / 3)));
$ingredientColumns = array_pad($ingredientColumns, 3, []);
$formDate = $isNewEntry ? date('Y-m-d') : date('Y-m-d', strtotime($selectedDate));
$pageUrl = publicUrl('products/physical.php');
?>

<!DOCTYPE html>
<html lang="en">

<!-- Dynamic Head Component -->
<?php 
  $pageTitle = 'ECGC - Actual Daily Physical Stock';
  require_once __DIR__ . '/../../app/views/includes/head.php'; 
?>

<body class="bg-slate-100 h-screen text-slate-800 font-sans antialiased flex flex-col md:flex-row overflow-hidden">

  <!-- ================= SIDEBAR NAVIGATION ================= -->
  <?php require_once __DIR__ . '/../../app/views/includes/sidebar.php'; ?>

  <!-- ================= MAIN WORKSPACE ================= -->
  <main id="main-content" class="flex-1 flex flex-col min-w-0 overflow-y-auto h-screen">
    <div class="h-1.5 shrink-0 bg-red-600 w-full sticky top-0 z-10"></div>

    <header class="bg-white border-b border-slate-200 px-6 sm:px-8 py-4 flex flex-wrap items-center justify-between gap-4 sticky top-1.5 z-10 shadow-xs">
      <div>
        <nav class="flex items-center gap-2 text-xs text-slate-400 font-medium">
          <a href="<?php echo htmlspecialchars(publicUrl('index.php')); ?>" class="hover:text-red-600 transition">Main Hub</a>
          <span>/</span>
          <span class="text-slate-600">Product Management</span>
        </nav>
        <h1 class="text-lg font-bold text-slate-900">Physical Stock</h1>
      </div>

      <!-- Navigation & Action Buttons -->
      <div class="flex items-center gap-3">
        <!-- Record Navigation Toolbar -->
        <div class="flex items-center bg-slate-100 p-1 rounded-xl border border-slate-200 text-xs font-medium">
          <a href="<?php echo htmlspecialchars($pageUrl); ?>" class="px-2 py-1 <?php echo $currentPage === 1 ? 'text-slate-300 pointer-events-none' : 'text-slate-600 hover:text-slate-900 hover:bg-white'; ?> rounded-lg transition" title="New Entry">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 19l-7-7 7-7m8 14l-7-7 7-7"></path></svg>
          </a>
          <a href="<?php echo htmlspecialchars($pageUrl . '?page=' . max(1, $currentPage - 1)); ?>" class="px-2 py-1 <?php echo $currentPage === 1 ? 'text-slate-300 pointer-events-none' : 'text-slate-600 hover:text-slate-900 hover:bg-white'; ?> rounded-lg transition" title="Previous Record">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"></path></svg>
          </a>
          <span class="px-3 font-semibold text-slate-700"><?php echo $isNewEntry ? 'New Stock Entry' : htmlspecialchars(date('M j, Y', strtotime($selectedDate))); ?></span>
          <a href="<?php echo htmlspecialchars($pageUrl . '?page=' . min($totalPages, $currentPage + 1)); ?>" class="px-2 py-1 <?php echo $currentPage === $totalPages ? 'text-slate-300 pointer-events-none' : 'text-slate-600 hover:text-slate-900 hover:bg-white'; ?> rounded-lg transition" title="Next Record">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path></svg>
          </a>
          <a href="<?php echo htmlspecialchars($pageUrl . '?page=' . $totalPages); ?>" class="px-2 py-1 <?php echo $currentPage === $totalPages ? 'text-slate-300 pointer-events-none' : 'text-slate-600 hover:text-slate-900 hover:bg-white'; ?> rounded-lg transition" title="Last Record">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 5l7 7-7 7M5 5l7 7-7 7"></path></svg>
          </a>
        </div>
      </div>
    </header>

    <!-- Printable Content Container -->
    <div id="printable-content" class="p-6 sm:p-8 max-w-7xl space-y-6">

      <?php if ($stockError !== ''): ?>
        <div class="no-print border border-red-200 bg-red-50 px-4 py-3 text-xs font-semibold text-red-800" role="alert"><?php echo htmlspecialchars($stockError); ?></div>
      <?php elseif ($stockSuccess): ?>
        <div class="no-print border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-semibold text-emerald-800" role="status">Physical stock saved successfully.</div>
      <?php endif; ?>
      <?php if ($stockPageError !== ''): ?>
        <div class="no-print border border-red-200 bg-red-50 px-4 py-3 text-xs font-semibold text-red-800" role="alert"><?php echo htmlspecialchars($stockPageError); ?></div>
      <?php endif; ?>

      <!-- Sheet Top Header -->
      <div id="sheet-header" class="text-center border-b border-slate-200 pb-4 hidden">
        <h2 class="text-xl font-black text-slate-900 tracking-tight">East Caribbean Feeds Limited</h2>
        <h3 class="text-xl font-bold text-red-600 uppercase tracking-wide mt-0.5">Physical Stock</h3>
      </div>
      
      <form action="physical_save.php" method="POST" class="space-y-6">
        <?php echo csrfField(); ?>
        <?php if (!$isNewEntry): ?>
          <input type="hidden" name="record_date" value="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8'); ?>">
          <input type="hidden" name="snapshot" value="<?php echo $stockSnapshot; ?>">
        <?php endif; ?>

        <div class="bg-white p-5 rounded-2xl border border-slate-200 shadow-xs flex flex-wrap items-center justify-between gap-4">
          <div class="flex items-center gap-6">
            <div>
              <label class="block text-[10px] font-bold text-slate-500 uppercase tracking-wider mb-1">Stock Take Date</label>
              <input type="date" name="stock_date" max="<?php echo date('Y-m-d'); ?>" value="<?php echo htmlspecialchars($formDate); ?>" <?php echo $isNewEntry ? '' : 'readonly'; ?> required class="bg-slate-50 border border-slate-300 rounded-lg px-3 py-1.5 text-xs font-semibold text-slate-800 focus:bg-white focus:outline-none focus:ring-2 focus:ring-red-600">
            </div>
          </div>

          <div class="flex items-center gap-2">
            <span class="no-print inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-semibold <?php echo $isNewEntry ? 'bg-blue-50 text-blue-700 border-blue-200' : 'bg-slate-100 text-slate-700 border-slate-200'; ?> border">
              <span class="w-2 h-2 rounded-full <?php echo $isNewEntry ? 'bg-blue-500' : 'bg-slate-500'; ?>"></span>
              <?php echo $isNewEntry ? 'New stock entry' : 'Saved stock record'; ?>
            </span>
            <span class="text-xs text-slate-500 font-medium"><?php echo count($ingredients); ?> <?php echo $isNewEntry ? 'active ingredients' : 'recorded ingredients'; ?></span>
          </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 print-columns">
          <?php foreach ($ingredientColumns as $columnIndex => $columnIngredients): ?>
            <div class="bg-white rounded-2xl border border-slate-200 shadow-xs overflow-hidden print-column">
              <div class="p-4 space-y-3 text-xs print-column-body">
                <?php foreach ($columnIngredients as $ingredient): ?>
                  <div class="flex items-center justify-between gap-3 print-row">
                    <label for="ingredient-<?php echo (int) $columnIndex . '-' . htmlspecialchars((string) crc32($ingredient['name'])); ?>" class="font-bold text-slate-800 truncate"><?php echo htmlspecialchars($ingredient['name']); ?></label>
                    <input id="ingredient-<?php echo (int) $columnIndex . '-' . htmlspecialchars((string) crc32($ingredient['name'])); ?>" type="number" name="quantities[<?php echo htmlspecialchars((string) ($isNewEntry ? $ingredient['name'] : $ingredient['id']), ENT_QUOTES, 'UTF-8'); ?>]" min="0" max="9999999.99" step="0.01" <?php echo $isNewEntry ? '' : 'required'; ?> value="<?php echo htmlspecialchars((string) $ingredient['quantity']); ?>" class="w-32 text-right bg-slate-50 border border-slate-300 rounded-lg px-2.5 py-1.5 font-mono font-semibold text-slate-900 focus:bg-white focus:ring-2 focus:ring-red-600">
                  </div>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
        
        <div class="bg-white rounded-2xl border border-slate-200 p-4 shadow-xs flex items-center justify-between no-print">
          <p class="text-xs text-slate-500 font-medium">Verify physical counts prior to saving stock records.</p>
            <div class="flex items-center gap-3">
              <button type="reset" class="px-5 py-2 bg-rose-50 hover:bg-rose-100 text-rose-700 font-bold text-xs rounded-xl border border-rose-200 transition">Reset Counts</button>
              <button type="submit" class="px-6 py-2 bg-red-600 hover:bg-red-700 text-white font-bold text-xs rounded-xl shadow-lg shadow-red-600/20 transition flex items-center gap-1.5">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                <span><?php echo $isNewEntry ? 'Save Physical Stock Count' : 'Update Physical Stock Count'; ?></span>
              </button>
            </div>
          </div>
      </form>
    </div>
  </main>

  <script src="<?php echo htmlspecialchars(publicUrl('assets/js/non_negative_numbers.js')); ?>"></script>
</body>
</html>
