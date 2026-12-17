<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?= $e($pageTitle ?? 'Mythos Library') ?></title>
    <link rel="stylesheet" href="/assets/css/theme.css">
    <link rel="stylesheet" href="/assets/css/app.css">
    <script src="/assets/js/theme.js" defer></script>
    <script src="/assets/js/pin.js" defer></script>
</head>
<body class="auth-body">
    <main class="auth-shell">
        <?= $content ?>
    </main>
</body>
</html>
