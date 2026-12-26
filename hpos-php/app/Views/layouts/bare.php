<?php /** @var string $content @var string $title */ ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> · HPOS</title>
<link rel="icon" href="<?= e(url('/favicon.ico')) ?>" sizes="16x16 32x32 48x48">
<link rel="icon" href="<?= e(asset('favicon.png')) ?>" type="image/png" sizes="48x48">
<link rel="apple-touch-icon" href="<?= e(asset('apple-touch-icon.png')) ?>" sizes="180x180">
<script src="<?= e(asset('js/theme.js')) ?>"></script>
<link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/mobile.css')) ?>" media="screen">
<script src="<?= e(asset('js/app.js')) ?>" defer></script>
<script src="<?= e(asset('js/mobile.js')) ?>" defer></script>
</head>
<body class="bare">
<main class="bare-content">
  <?php require __DIR__ . '/page_help.php'; ?>
  <?php foreach (App\Core\Flash::take() as $f): ?>
    <div class="alert alert-<?= e($f['type']) ?>" role="status"><?= e($f['message']) ?></div>
  <?php endforeach; ?>
  <?= $content ?>
</main>
</body>
</html>
