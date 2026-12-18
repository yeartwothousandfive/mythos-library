<?php

use Mythos\Core\Icons;

/** @var list<array<string, mixed>> $collections */
/** @var string $searchQuery */
/** @var array<string, int> $hubCounts */
/** @var string $activeTab */

require __DIR__ . '/_tabs.php';
?>

<section class="library-header">
    <div>
        <h1 class="page-title">Custom Collections</h1>
        <p class="page-subtitle">Curate personal shelves, reading lists, and themed anthologies.</p>
    </div>

    <div class="library-toolbar">
        <button type="button" class="btn btn-primary" data-open-dialog="create-collection-dialog">
            + New Collection
        </button>
    </div>
</section>

<section class="org-filter-bar">
    <form method="get" action="/collections" class="org-search-form">
        <div class="search-field-wrap">
            <span class="search-field-icon" aria-hidden="true"><?= Icons::svg('search', 'icon icon-sm') ?></span>
            <label for="org-search-collections" class="sr-only">Filter collections</label>
            <input type="search"
                   id="org-search-collections"
                   name="q"
                   class="search-input"
                   value="<?= $e($searchQuery ?? '') ?>"
                   placeholder="Filter collections…">
            <?php if (($searchQuery ?? '') !== ''): ?>
                <a href="/collections" class="search-clear-btn" aria-label="Clear filter"><?= Icons::svg('x', 'icon icon-xs') ?></a>
            <?php endif; ?>
        </div>
        <button type="submit" class="btn btn-outline btn-sm">Filter</button>
    </form>
</section>

<?php if ($collections === []): ?>
    <section class="empty-shelf-card">
        <div class="empty-shelf-icon" aria-hidden="true">&#128193;</div>
        <h2 class="empty-shelf-title">
            <?= ($searchQuery ?? '') !== '' ? 'No matching collections' : 'No custom collections yet' ?>
        </h2>
        <p class="empty-shelf-text">
            <?= ($searchQuery ?? '') !== ''
                ? 'No collections matched your filter.'
                : 'Group books into themed reading lists — like "Summer Reads", "Sci-Fi Essentials", or "Comfort Re-reads".' ?>
        </p>
        <div class="empty-shelf-actions">
            <?php if (($searchQuery ?? '') !== ''): ?>
                <a href="/collections" class="btn btn-outline">Show All Collections</a>
            <?php else: ?>
                <button type="button" class="btn btn-primary" data-open-dialog="create-collection-dialog">
                    Create Your First Collection
                </button>
            <?php endif; ?>
        </div>
    </section>
<?php else: ?>
    <section class="org-card-grid" aria-label="Custom collections">
        <?php foreach ($collections as $col): ?>
            <?php
            $cid = (int) $col['id'];
            $count = (int) $col['book_count'];
            $covers = $col['cover_books'] ?? [];
            ?>
            <article class="org-card">
                <a href="/collections/<?= $e((string) $cid) ?>" class="org-card-link">
                    <div class="cover-collage cover-collage-<?= $e((string) min(4, max(1, count($covers)))) ?>">
                        <?php if ($covers === []): ?>
                            <div class="cover-collage-empty">
                                <?= Icons::svg('folder', 'icon icon-lg') ?>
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
                        <h2 class="org-card-title"><?= $e((string) $col['name']) ?></h2>
                        <?php if (!empty($col['description'])): ?>
                            <p class="org-card-desc"><?= $e((string) $col['description']) ?></p>
                        <?php endif; ?>
                        <p class="org-card-meta">
                            <?= $e((string) $count) ?> book<?= $count === 1 ? '' : 's' ?>
                        </p>
                    </div>
                </a>

                <div class="org-card-actions">
                    <button type="button"
                            class="btn btn-ghost btn-sm"
                            data-edit-entity="collection"
                            data-action="/collections/<?= $e((string) $cid) ?>/edit"
                            data-name="<?= $e((string) $col['name']) ?>"
                            data-description="<?= $e((string) ($col['description'] ?? '')) ?>"
                            data-return="/collections">
                        Edit
                    </button>
                    <button type="button"
                            class="btn btn-danger-outline btn-sm"
                            data-delete-entity="collection"
                            data-action="/collections/<?= $e((string) $cid) ?>/delete"
                            data-name="<?= $e((string) $col['name']) ?>"
                            data-note="Your books will stay safely in your library.">
                        Delete
                    </button>
                </div>
            </article>
        <?php endforeach; ?>
    </section>
<?php endif; ?>

<!-- Create Collection Dialog -->
<dialog id="create-collection-dialog" class="confirm-dialog" aria-labelledby="create-col-title">
    <form method="post" action="/collections" class="dialog-inner">
        <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
        <h2 id="create-col-title" class="dialog-title">New Collection</h2>
        <div class="form-field">
            <label for="new-col-name">Collection Name <span class="req">*</span></label>
            <input type="text" id="new-col-name" name="name" required maxlength="180" placeholder="e.g. Weekend Reads">
        </div>
        <div class="form-field">
            <label for="new-col-desc">Description</label>
            <textarea id="new-col-desc" name="description" rows="3" maxlength="2000" placeholder="Optional note about this shelf…"></textarea>
        </div>
        <div class="dialog-actions">
            <button type="button" class="btn btn-outline" data-dialog-close>Cancel</button>
            <button type="submit" class="btn btn-primary">Create Collection</button>
        </div>
    </form>
</dialog>

<!-- Shared Edit Entity Dialog -->
<dialog id="edit-entity-dialog" class="confirm-dialog" aria-labelledby="edit-entity-title">
    <form method="post" action="" id="edit-entity-form" class="dialog-inner">
        <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
        <input type="hidden" name="return_to" id="edit-entity-return" value="/collections">
        <h2 id="edit-entity-title" class="dialog-title">Edit Collection</h2>
        <div class="form-field">
            <label for="edit-entity-name">Name <span class="req">*</span></label>
            <input type="text" id="edit-entity-name" name="name" required maxlength="180">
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

<!-- Shared Delete Entity Dialog -->
<dialog id="delete-entity-dialog" class="confirm-dialog" aria-labelledby="delete-entity-title">
    <form method="post" action="" id="delete-entity-form" class="dialog-inner">
        <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
        <h2 id="delete-entity-title" class="dialog-title">Delete Collection?</h2>
        <p class="dialog-text">
            Remove <strong id="delete-entity-name">this item</strong>?
            <span id="delete-entity-note">Your books will stay safely in your library.</span>
        </p>
        <div class="dialog-actions">
            <button type="button" class="btn btn-outline" data-dialog-close>Cancel</button>
            <button type="submit" class="btn btn-danger">Delete</button>
        </div>
    </form>
</dialog>
