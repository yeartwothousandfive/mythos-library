<?php

use Mythos\Core\Icons;

/** @var string $content */

$activeNav = $activeNav ?? '';
$appBarTitle = $appBarTitle ?? trim((string) preg_replace('/\s+[—-]\s+Mythos Library$/u', '', (string) ($pageTitle ?? 'Mythos Library')));
$backHref = $backHref ?? null;
?>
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
    <meta name="mythos-csrf" content="<?= $e($csrfToken ?? '') ?>">
    <meta name="mythos-idle-minutes" content="<?= $e((string) ($sessionIdleMinutes ?? 15)) ?>">
    <title><?= $e($pageTitle ?? 'Mythos Library') ?></title>
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" href="/icons/mythos-mark.svg" type="image/svg+xml">
    <link rel="icon" href="/icons/icon-192.png" type="image/png">
    <link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">
    <link rel="stylesheet" href="<?= $e($asset('/assets/css/theme.css')) ?>">
    <link rel="stylesheet" href="<?= $e($asset('/assets/css/app.css')) ?>">
    <link rel="stylesheet" href="<?= $e($asset('/assets/css/shell.css')) ?>">
    <script src="<?= $e($asset('/assets/js/theme.js')) ?>" defer></script>
    <script src="<?= $e($asset('/assets/js/session-guard.js')) ?>" defer></script>
    <script src="<?= $e($asset('/assets/js/offline-store.js')) ?>" defer></script>
    <script src="<?= $e($asset('/assets/js/app-shell.js')) ?>" defer></script>
    <?php foreach (($extraScripts ?? []) as $scriptSrc): ?>
        <script src="<?= $e($asset((string) $scriptSrc)) ?>" defer></script>
    <?php endforeach; ?>
</head>
<body class="app-body" data-active-nav="<?= $e($activeNav) ?>">
    <!-- Instant privacy curtain shown the moment the tab hides or closes -->
    <div id="privacy-curtain" class="privacy-curtain" hidden aria-hidden="true">
        <div class="privacy-curtain-inner">
            <div class="brand-monogram" aria-hidden="true"><?= Icons::brandMark() ?></div>
            <p class="privacy-curtain-title">Mythos Library Locked</p>
            <p class="privacy-curtain-sub">Enter your 6-digit PIN to resume reading.</p>
        </div>
    </div>

    <a href="#main-content" class="skip-link">Skip to content</a>

    <header class="topbar">
        <div class="topbar-inner">
            <!-- Mobile app bar: back button (or brand) + screen title + quick lock -->
            <?php if ($backHref !== null): ?>
                <a href="<?= $e($backHref) ?>" class="appbar-btn appbar-back" data-back aria-label="Back">
                    <?= Icons::svg('chevron-left') ?>
                </a>
            <?php else: ?>
                <a href="/library" class="appbar-brand" aria-label="Mythos Library">
                    <span class="brand-monogram brand-monogram-sm" aria-hidden="true"><?= Icons::brandMark() ?></span>
                </a>
            <?php endif; ?>
            <div class="appbar-title"><?= $e($appBarTitle) ?></div>

            <!-- Desktop / wide layout brand + navigation -->
            <a href="/library" class="brand-link" aria-label="Mythos Library">
                <span class="brand-monogram brand-monogram-sm" aria-hidden="true"><?= Icons::brandMark() ?></span>
                <span class="brand-text-stack">
                    <span class="brand-name">Mythos</span>
                    <span class="brand-sub">Library</span>
                </span>
            </a>

            <nav class="main-nav" aria-label="Primary navigation">
                <a href="/library" class="nav-link<?= $activeNav === 'library' ? ' is-active' : '' ?>"<?= $activeNav === 'library' ? ' aria-current="page"' : '' ?>>Bookshelf</a>
                <a href="/reading" class="nav-link">Continue Reading</a>
                <a href="/collections" class="nav-link<?= $activeNav === 'collections' ? ' is-active' : '' ?>"<?= $activeNav === 'collections' ? ' aria-current="page"' : '' ?>>Collections</a>
                <a href="/annotations" class="nav-link<?= $activeNav === 'annotations' ? ' is-active' : '' ?>"<?= $activeNav === 'annotations' ? ' aria-current="page"' : '' ?>>Notebook</a>
                <a href="/manage" class="nav-link<?= $activeNav === 'manage' ? ' is-active' : '' ?>"<?= $activeNav === 'manage' ? ' aria-current="page"' : '' ?>>Manage Books</a>
                <a href="/stats" class="nav-link<?= $activeNav === 'stats' ? ' is-active' : '' ?>"<?= $activeNav === 'stats' ? ' aria-current="page"' : '' ?>>Statistics</a>
                <a href="/system" class="nav-link<?= $activeNav === 'system' ? ' is-active' : '' ?>"<?= $activeNav === 'system' ? ' aria-current="page"' : '' ?>>System</a>
            </nav>

            <div class="topbar-actions">
                <button type="button" class="btn btn-ghost topbar-theme" data-theme-toggle aria-label="Toggle light or dark theme">
                    <span data-theme-label>Light Theme</span>
                </button>

                <form method="post" action="/logout" class="inline-form">
                    <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                    <button type="submit" class="btn btn-outline topbar-lock">Lock Library</button>
                    <button type="submit" class="appbar-btn appbar-lock" aria-label="Lock library">
                        <?= Icons::svg('lock') ?>
                    </button>
                </form>
            </div>
        </div>
    </header>

    <main class="page-main" id="main-content">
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

    <!-- Native-style bottom tab bar (phones & small tablets) -->
    <nav class="tabbar" aria-label="App navigation">
        <a href="/library" class="tab<?= $activeNav === 'library' ? ' is-active' : '' ?>"<?= $activeNav === 'library' ? ' aria-current="page"' : '' ?>>
            <?= Icons::svg('library', 'icon tab-icon') ?>
            <span class="tab-label">Shelf</span>
        </a>
        <a href="/reading" class="tab">
            <?= Icons::svg('book-open', 'icon tab-icon') ?>
            <span class="tab-label">Reading</span>
        </a>
        <a href="/collections" class="tab<?= $activeNav === 'collections' ? ' is-active' : '' ?>"<?= $activeNav === 'collections' ? ' aria-current="page"' : '' ?>>
            <?= Icons::svg('folder', 'icon tab-icon') ?>
            <span class="tab-label">Browse</span>
        </a>
        <a href="/manage" class="tab<?= $activeNav === 'manage' ? ' is-active' : '' ?>"<?= $activeNav === 'manage' ? ' aria-current="page"' : '' ?>>
            <?= Icons::svg('plus-circle', 'icon tab-icon') ?>
            <span class="tab-label">Add</span>
        </a>
        <button type="button" class="tab" id="more-open" aria-haspopup="dialog" aria-controls="more-sheet" aria-expanded="false">
            <?= Icons::svg('more', 'icon tab-icon') ?>
            <span class="tab-label">More</span>
        </button>
    </nav>

    <!-- "More" bottom sheet -->
    <div class="sheet-root" id="more-sheet" hidden>
        <div class="sheet-scrim" data-sheet-close></div>
        <div class="sheet" role="dialog" aria-modal="true" aria-labelledby="more-sheet-title">
            <div class="sheet-handle" aria-hidden="true"></div>
            <div class="sheet-header">
                <h2 class="sheet-title" id="more-sheet-title">More</h2>
                <button type="button" class="btn btn-ghost btn-sm" data-sheet-close aria-label="Close menu">Close</button>
            </div>

            <ul class="sheet-list">
                <li>
                    <a href="/collections" class="sheet-item">
                        <span class="sheet-item-icon"><?= Icons::svg('folder') ?></span>
                        <span class="sheet-item-text">Collections</span>
                    </a>
                </li>
                <li>
                    <a href="/smart-shelves" class="sheet-item">
                        <span class="sheet-item-icon"><?= Icons::svg('sparkles') ?></span>
                        <span class="sheet-item-text">Smart Shelves</span>
                    </a>
                </li>
                <li>
                    <a href="/series" class="sheet-item">
                        <span class="sheet-item-icon"><?= Icons::svg('layers') ?></span>
                        <span class="sheet-item-text">Series</span>
                    </a>
                </li>
                <li>
                    <a href="/authors" class="sheet-item">
                        <span class="sheet-item-icon"><?= Icons::svg('user') ?></span>
                        <span class="sheet-item-text">Authors</span>
                    </a>
                </li>
                <li>
                    <a href="/genres" class="sheet-item">
                        <span class="sheet-item-icon"><?= Icons::svg('bookmark') ?></span>
                        <span class="sheet-item-text">Genres</span>
                    </a>
                </li>
                <li>
                    <a href="/tags" class="sheet-item">
                        <span class="sheet-item-icon"><?= Icons::svg('tag') ?></span>
                        <span class="sheet-item-text">Tags</span>
                    </a>
                </li>
                <li>
                    <a href="/annotations" class="sheet-item">
                        <span class="sheet-item-icon"><?= Icons::svg('notebook') ?></span>
                        <span class="sheet-item-text">Notebook &amp; Highlights</span>
                    </a>
                </li>
                <li>
                    <a href="/history" class="sheet-item">
                        <span class="sheet-item-icon"><?= Icons::svg('clock') ?></span>
                        <span class="sheet-item-text">Reading History</span>
                    </a>
                </li>
                <li>
                    <a href="/stats" class="sheet-item">
                        <span class="sheet-item-icon"><?= Icons::svg('chart') ?></span>
                        <span class="sheet-item-text">Statistics</span>
                    </a>
                </li>
                <li>
                    <a href="/system" class="sheet-item">
                        <span class="sheet-item-icon"><?= Icons::svg('shield') ?></span>
                        <span class="sheet-item-text">System &amp; Backup</span>
                    </a>
                </li>
                <li>
                    <button type="button" class="sheet-item" data-theme-toggle>
                        <span class="sheet-item-icon sheet-icon-dark"><?= Icons::svg('moon') ?></span>
                        <span class="sheet-item-icon sheet-icon-light"><?= Icons::svg('sun') ?></span>
                        <span class="sheet-item-text" data-theme-label>Light Theme</span>
                    </button>
                </li>
                <li>
                    <form method="post" action="/logout">
                        <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                        <button type="submit" class="sheet-item sheet-item-danger">
                            <span class="sheet-item-icon"><?= Icons::svg('lock') ?></span>
                            <span class="sheet-item-text">Lock Library</span>
                        </button>
                    </form>
                </li>
            </ul>
        </div>
    </div>

    <!-- Reusable accessible confirmation modal for destructive actions -->
    <dialog id="mythos-confirm-dialog" class="confirm-dialog" aria-labelledby="mythos-confirm-title">
        <div class="dialog-inner">
            <h2 id="mythos-confirm-title" class="dialog-title">Confirm Action</h2>
            <p id="mythos-confirm-message" class="dialog-text">Are you sure you want to continue?</p>
            <div class="dialog-actions">
                <button type="button" class="btn btn-outline" data-confirm-close>Cancel</button>
                <button type="button" class="btn btn-danger" id="mythos-confirm-accept">Confirm</button>
            </div>
        </div>
    </dialog>
</body>
</html>
