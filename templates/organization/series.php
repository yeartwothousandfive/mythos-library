<?php

use Mythos\Core\Icons;

/** @var list<array<string, mixed>> $seriesList */
/** @var string $searchQuery */
/** @var array<string, int> $hubCounts */
/** @var string $activeTab */

require __DIR__ . '/_tabs.php';
?>

<section class="library-header">
    <div>
        <h1 class="page-title">Series</h1>
        <p class="page-subtitle">Browse multi-volume epics, trilogies, and manga runs in reading order.</p>
    </div>
</section>

<section class="org-filter-bar">
    <form method="get" action="/series" class="org-search-form">
        <div class="search-field-wrap">
            <span class="search-field-icon" aria-hidden="true"><?= Icons::svg('search', 'icon icon-sm') ?></span>
            <label for="org-search-series" class="sr-only">Filter series</label>
            <input type="search"
                   id="org-search-series"
                   name="q"
                   class="search-input"
                   value="<?= $e($searchQuery ?? '') ?>"
                   placeholder="Filter series…">
            <?php if (($searchQuery ?? '') !== ''): ?>
                <a href="/series" class="search-clear-btn" aria-label="Clear filter"><?= Icons::svg('x', 'icon icon-xs') ?></a>
            <?php endif; ?>
        </div>
        <button type="submit" class="btn btn-outline btn-sm">Filter</button>
    </form>
</section>

<?php if ($seriesList === []): ?>
    <section class="empty-shelf-card">
        <div class="empty-shelf-icon" aria-hidden="true">&#128218;</div>
        <h2 class="empty-shelf-title">
            <?= ($searchQuery ?? '') !== '' ? 'No matching series' : 'No series organized yet' ?>
        </h2>
        <p class="empty-shelf-text">
            Assign a series name and volume number when uploading or editing a book, or upload CBZ files with ComicInfo metadata.
        </p>
        <div class="empty-shelf-actions">
            <a href="<?= ($searchQuery ?? '') !== '' ? '/series' : '/library' ?>" class="btn btn-outline">
                <?= ($searchQuery ?? '') !== '' ? 'Show All Series' : 'Back to Bookshelf' ?>
            </a>
        </div>
    </section>
<?php else: ?>
    <section class="org-card-grid" aria-label="Book series">
        <?php foreach ($seriesList as $ser): ?>
            <?php
            $sid = (int) $ser['id'];
            $count = (int) $ser['book_count'];
            $finished = (int) $ser['finished_count'];
            $pct = $count > 0 ? round(($finished / $count) * 100) : 0;
            $covers = $ser['cover_books'] ?? [];
            ?>
            <article class="org-card">
                <a href="/series/<?= $e((string) $sid) ?>" class="org-card-link">
                    <div class="cover-collage cover-collage-<?= $e((string) min(4, max(1, count($covers)))) ?>">
                        <?php if ($covers === []): ?>
                            <div class="cover-collage-empty">
                                <?= Icons::svg('layers', 'icon icon-lg') ?>
                            </div>
                        <?php else: ?>
                            <?php foreach ($covers as $cBook): ?>
                                <div class="cover-collage-tile">
                                    <?php if (!empty($cBook['has_cover'])): ?>
                                        <img src="/books/<?= $e((string) $cBook['id']) ?>/cover" alt="" loading="lazy">
                                    <?php else: ?>
                                        <span class="cover-collage-mono"><?= $e(strtoupper(mb_substr((string) $cBook['title'], 0, 1, 'UTF-8'))) ?></span>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>

                    <div class="org-card-body">
                        <h2 class="org-card-title"><?= $e((string) $ser['name']) ?></h2>
                        <?php if (!empty($ser['description'])): ?>
                            <p class="org-card-desc"><?= $e((string) $ser['description']) ?></p>
                        <?php endif; ?>
                        <p class="org-card-meta">
                            <?= $e((string) $count) ?> volume<?= $count === 1 ? '' : 's' ?>
                            <?php if ($count > 0): ?>
                                &middot; <?= $e((string) $finished) ?>/<?= $e((string) $count) ?> finished
                            <?php endif; ?>
                        </p>
                        <?php if ($count > 0): ?>
                            <progress class="series-progress" max="100" value="<?= $e((string) $pct) ?>"></progress>
                        <?php endif; ?>
                    </div>
                </a>

                <div class="org-card-actions">
                    <button type="button"
                            class="btn btn-ghost btn-sm"
                            data-edit-entity="series"
                            data-action="/series/<?= $e((string) $sid) ?>/edit"
                            data-name="<?= $e((string) $ser['name']) ?>"
                            data-description="<?= $e((string) ($ser['description'] ?? '')) ?>"
                            data-return="/series">
                        Edit
                    </button>
                    <button type="button"
                            class="btn btn-danger-outline btn-sm"
                            data-delete-entity="series"
                            data-action="/series/<?= $e((string) $sid) ?>/delete"
                            data-name="<?= $e((string) $ser['name']) ?>"
                            data-note="All books will stay in your library, unlinked from this series.">
                        Delete
                    </button>
                </div>
            </article>
        <?php endforeach; ?>
    </section>
<?php endif; ?>

<dialog id="edit-entity-dialog" class="confirm-dialog" aria-labelledby="edit-entity-title">
    <form method="post" action="" id="edit-entity-form" class="dialog-inner">
        <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
        <input type="hidden" name="return_to" id="edit-entity-return" value="/series">
        <h2 id="edit-entity-title" class="dialog-title">Edit Series</h2>
        <div class="form-field">
            <label for="edit-entity-name">Series Name <span class="req">*</span></label>
            <input type="text" id="edit-entity-name" name="name" required maxlength="255">
        </div>
        <div class="form-field" id="edit-entity-desc-wrap">
            <label for="edit-entity-desc">Description</label>
            <textarea id="edit-entity-desc" name="description" rows="3" maxlength="2000"></textarea>
        </div>
        <div class="dialog-actions">
            <button type="button" class="btn btn-outline" data-dialog-close>Cancel</button>
            <button type="submit" class="btn btn-primary">Save Changes</button>
        </div>
    </form>
</dialog>

<dialog id="delete-entity-dialog" class="confirm-dialog" aria-labelledby="delete-entity-title">
    <form method="post" action="" id="delete-entity-form" class="dialog-inner">
        <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
        <h2 id="delete-entity-title" class="dialog-title">Remove Series?</h2>
        <p class="dialog-text">
            Remove <strong id="delete-entity-name">this series</strong>?
            <span id="delete-entity-note">All books will remain safely in your library.</span>
        </p>
        <div class="dialog-actions">
            <button type="button" class="btn btn-outline" data-dialog-close>Cancel</button>
            <button type="submit" class="btn btn-danger">Remove</button>
        </div>
    </form>
</dialog>
