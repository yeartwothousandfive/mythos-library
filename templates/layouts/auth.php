<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow, noarchive, nosnippet, noimageindex">
    <meta name="color-scheme" content="dark light">
    <meta name="theme-color" content="#141e25">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="Mythos">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <title><?= $e($pageTitle ?? 'Mythos Library') ?></title>
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" href="/icons/mythos-mark.svg" type="image/svg+xml">
    <link rel="icon" href="/icons/icon-192.png" type="image/png">
    <link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">
    <link rel="stylesheet" href="<?= $e($asset('/assets/css/theme.css')) ?>">
    <link rel="stylesheet" href="<?= $e($asset('/assets/css/app.css')) ?>">
    <link rel="stylesheet" href="<?= $e($asset('/assets/css/shell.css')) ?>">
    <script src="<?= $e($asset('/assets/js/theme.js')) ?>" defer></script>
    <script src="<?= $e($asset('/assets/js/pin.js')) ?>" defer></script>
</head>
<body class="auth-body">
    <main class="auth-shell">
        <?= $content ?>
    </main>
</body>
</html>
