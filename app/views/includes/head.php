<?php
  //Default page title if none is provided
  $pageTitle = $pageTitle ?? 'ECGC Feeds Production';
?>

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?php echo htmlspecialchars($pageTitle); ?></title>
  <link href="<?php echo htmlspecialchars(publicUrl('assets/css/output.css')); ?>" rel="stylesheet">
  <script>window.feedmillPublicUrl = <?php echo json_encode(rtrim(publicUrl(), '/'), JSON_UNESCAPED_SLASHES); ?>; window.feedmillCsrfToken = <?php echo json_encode(csrfToken(), JSON_UNESCAPED_SLASHES); ?>;</script>
  <script src="<?php echo htmlspecialchars(publicUrl('assets/js/preserve_form_values.js')); ?>"></script>
  <script src="<?php echo htmlspecialchars(publicUrl('assets/js/prevent_enter_submit.js')); ?>" defer></script>
  <?php if (isset($timeout, $_SESSION['user'], $_SESSION['last_activity'])): ?>
  <script>window.feedmillSessionDeadline = Date.now() + <?php echo max(0, ($_SESSION['last_activity'] + $timeout) * 1000 - (int) (microtime(true) * 1000)); ?>;</script>
  <script src="<?php echo htmlspecialchars(publicUrl('assets/js/timeout.js')); ?>" defer></script>
  <?php endif; ?>
  <script src="<?php echo htmlspecialchars(publicUrl('assets/js/modals.js')); ?>"></script>
</head>
