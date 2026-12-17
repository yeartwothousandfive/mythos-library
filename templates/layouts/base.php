<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="mythos-csrf" content="<?= $e($csrfToken ?? '') ?>">
    <meta name="mythos-idle-minutes" content="<?= $e((string) ($sessionIdleMinutes ?? 15)) ?>">
    <title><?= $e($pageTitle ?? 'Mythos Library') ?></title>
    <link rel="stylesheet" href="/assets/css/theme.css">
    <link rel="stylesheet" href="/assets/css/app.css">
    <script src="/assets/js/theme.js" defer></script>
    <script src="/assets/js/session-guard.js" defer></script>
    <?php foreach (($extraScripts ?? []) as $scriptSrc): ?>
        <script src="<?= $e($scriptSrc) ?>" defer></script>
    <?php endforeach; ?>
</head>
<body class="app-body">
    <!-- Instant privacy curtain shown the moment the tab hides or closes -->
    <div id="privacy-curtain" class="privacy-curtain" hidden aria-hidden="true">
        <div class="privacy-curtain-inner">
            <div class="brand-monogram" aria-hidden="true">M</div>
            <p class="privacy-curtain-title">Mythos Library Locked</p>
            <p class="privacy-curtain-sub">Enter your 6-digit PIN to resume reading.</p>
        </div>
    </div>

    <header class="topbar">
        <div class="topbar-inner">
            <a href="/library" class="brand-link">
                <span class="brand-monogram brand-monogram-sm" aria-hidden="true">M</span>
                <span class="brand-name">Mythos Library</span>
            </a>

            <nav class="main-nav" aria-label="Primary navigation">
                <a href="/library" class="nav-link<?= ($activeNav ?? '') === 'library' ? ' is-active' : '' ?>">Bookshelf</a>
                <a href="/manage" class="nav-link<?= ($activeNav ?? '') === 'manage' ? ' is-active' : '' ?>">Manage Books</a>
                <span class="nav-link is-disabled" title="Available in Phase 4">Collections</span>
                <span class="nav-link is-disabled" title="Available in Phase 5">Statistics</span>
            </nav>

            <div class="topbar-actions">
                <button type="button" id="theme-toggle" class="btn btn-ghost" aria-label="Toggle light or dark theme">
                    <span data-theme-label>Light Theme</span>
                </button>

                <form method="post" action="/logout" class="inline-form">
                    <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                    <button type="submit" class="btn btn-outline">Lock Library</button>
                </form>
            </div>
        </div>
    </header>

    <main class="page-main">
        <?php if (!empty($flashes) && is_array($flashes)): ?>
            <div class="flash-stack" role="status" aria-live="polite">
                <?php foreach ($flashes as $flash): ?>
                    <?php
                    $fType = match ($flash['type'] ?? 'info') {
                        'success' => 'alert-success',
                        'error' => 'alert-error',
                        'warning' => 'alert-warning',
                        default => 'alert-info',
                    };
                    ?>
                    <div class="alert <?= $fType ?>"><?= $e((string) ($flash['message'] ?? '')) ?></div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?= $content ?>
    </main>
</body>
</html>
