<?php /** @var string $content @var string $title */ ?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> - ERP Pneus</title>
<link rel="icon" type="image/png" sizes="64x64" href="<?= e(asset('favicon.png')) ?>">
<link rel="icon" sizes="any" href="<?= e(asset('favicon.ico')) ?>">
<link rel="apple-touch-icon" href="<?= e(asset('apple-touch-icon.png')) ?>">
<link rel="manifest" href="manifest.webmanifest">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Neto Rodas">
<meta name="apple-mobile-web-app-status-bar-style" content="black">
<meta name="theme-color" content="#070707">
<link rel="stylesheet" href="<?= e(asset('app.css')) ?>">
</head>
<body>
<?php foreach (take_flashes() as $f): ?>
  <div class="flash <?= $f['type'] === 'ok' ? 'ok' : 'err' ?>" style="margin:12px" role="status"><?= e($f['message']) ?></div>
<?php endforeach; ?>
<?= $content ?>
<script src="<?= e(asset('cep.js')) ?>"></script>
</body>
</html>
