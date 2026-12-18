<?php

use Mythos\Core\Icons;

/** @var string $activeTab */
/** @var array{collections: int, smart_shelves: int, series: int, authors: int, genres: int, tags: int} $hubCounts */

$hubCounts = $hubCounts ?? ['collections' => 0, 'smart_shelves' => 0, 'series' => 0, 'authors' => 0, 'genres' => 0, 'tags' => 0];
$tabs = [
    'collections' => ['label' => 'Collections', 'href' => '/collections', 'icon' => 'folder'],
    'smart_shelves' => ['label' => 'Smart Shelves', 'href' => '/smart-shelves', 'icon' => 'sparkles'],
    'series' => ['label' => 'Series', 'href' => '/series', 'icon' => 'layers'],
    'authors' => ['label' => 'Authors', 'href' => '/authors', 'icon' => 'user'],
    'genres' => ['label' => 'Genres', 'href' => '/genres', 'icon' => 'bookmark'],
    'tags' => ['label' => 'Tags', 'href' => '/tags', 'icon' => 'tag'],
];
?>
<nav class="org-tabs" aria-label="Browse library by category">
    <?php foreach ($tabs as $key => $tab): ?>
        <a href="<?= $e($tab['href']) ?>"
           class="org-tab<?= ($activeTab ?? '') === $key ? ' is-active' : '' ?>"
           <?= ($activeTab ?? '') === $key ? 'aria-current="page"' : '' ?>>
            <?= Icons::svg($tab['icon'], 'icon icon-sm') ?>
            <span><?= $e($tab['label']) ?></span>
            <span class="org-tab-count"><?= $e((string) ($hubCounts[$key] ?? 0)) ?></span>
        </a>
    <?php endforeach; ?>
</nav>
