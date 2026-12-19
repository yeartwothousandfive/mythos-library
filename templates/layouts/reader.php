<?php

use Mythos\Core\Icons;

/** @var string $content */
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark" class="reader-html">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow, noarchive, nosnippet, noimageindex">
    <meta name="color-scheme" content="dark light">
    <meta name="theme-color" content="#10181e">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="mythos-csrf" content="<?= $e($csrfToken ?? '') ?>">
    <meta name="mythos-idle-minutes" content="<?= $e((string) ($sessionIdleMinutes ?? 15)) ?>">
    <title><?= $e($pageTitle ?? 'Mythos Library') ?></title>
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" href="/icons/mythos-mark.svg" type="image/svg+xml">
    <link rel="icon" href="/icons/icon-192.png" type="image/png">
    <link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">
    <link rel="stylesheet" href="<?= $e($asset('/assets/css/theme.css')) ?>">
    <link rel="stylesheet" href="<?= $e($asset('/assets/css/reader.css')) ?>">
    <script src="<?= $e($asset('/assets/js/theme.js')) ?>" defer></script>
    <script src="<?= $e($asset('/assets/js/session-guard.js')) ?>" defer></script>
    <script src="<?= $e($asset('/assets/js/offline-store.js')) ?>" defer></script>
    <script type="module" src="<?= $e($asset('/assets/js/reader/app.js')) ?>"></script>
</head>
<body class="reader-body">
    <!-- Instant privacy curtain shown the moment the tab hides or closes -->
    <div id="privacy-curtain" class="privacy-curtain" hidden aria-hidden="true">
        <div class="privacy-curtain-inner">
            <div class="brand-monogram" aria-hidden="true"><?= Icons::brandMark() ?></div>
            <p class="privacy-curtain-title">Mythos Library Locked</p>
            <p class="privacy-curtain-sub">Enter your 6-digit PIN to resume reading.</p>
        </div>
    </div>

    <?= $content ?>
</body>
</html>
