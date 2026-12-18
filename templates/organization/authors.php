<?php

use Mythos\Core\Icons;

/** @var list<array<string, mixed>> $authors */
/** @var string $searchQuery */
/** @var array<string, int> $hubCounts */
/** @var string $activeTab */

require __DIR__ . '/_tabs.php';
?>

<section class="library-header">
    <div>
        <h1 class="page-title">Authors &amp; Translators</h1>
        <p class="page-subtitle">Browse every creator in your archive, edit display names, or set custom sort names.</p>
    </div>
</section>

<section class="org-filter-bar">
    <form method="get" action="/authors" class="org-search-form">
        <div class="search-field-wrap">
            <span class="search-field-icon" aria-hidden="true"><?= Icons::svg('search', 'icon icon-sm') ?></span>
            <label for="org-search-authors" class="sr-only">Filter authors</label>
            <input type="search"
                   id="org-search-authors"
                   name="q"
                   class="search-input"
                   value="<?= $e($searchQuery ?? '') ?>"
                   placeholder="Filter authors…">
            <?php if (($searchQuery ?? '') !== ''): ?>
                <a href="/authors" class="search-clear-btn" aria-label="Clear filter"><?= Icons::svg('x', 'icon icon-xs') ?></a>
            <?php endif; ?>
        </div>
        <button type="submit" class="btn btn-outline btn-sm">Filter</button>
    </form>
</section>

<?php if ($authors === []): ?>
    <section class="empty-shelf-card">
        <div class="empty-shelf-icon" aria-hidden="true">&#9997;</div>
        <h2 class="empty-shelf-title">
            <?= ($searchQuery ?? '') !== '' ? 'No matching authors' : 'No authors cataloged yet' ?>
        </h2>
        <p class="empty-shelf-text">Authors are added automatically when you upload or edit books.</p>
        <div class="empty-shelf-actions">
            <a href="<?= ($searchQuery ?? '') !== '' ? '/authors' : '/library' ?>" class="btn btn-outline">
                <?= ($searchQuery ?? '') !== '' ? 'Show All Authors' : 'Back to Bookshelf' ?>
            </a>
        </div>
    </section>
<?php else: ?>
    <section class="author-grid" aria-label="Authors list">
        <?php foreach ($authors as $author): ?>
            <?php
            $aid = (int) $author['id'];
            $count = (int) $author['book_count'];
            $covers = $author['cover_books'] ?? [];
            ?>
            <article class="taxonomy-card">
                <a href="/authors/<?= $e((string) $aid) ?>" class="taxonomy-card-main">
                    <div class="author-avatar" aria-hidden="true">
                        <?= $e(strtoupper(mb_substr((string) $author['name'], 0, 1, 'UTF-8'))) ?>
                    </div>
                    <div class="taxonomy-card-info">
                        <h2 class="taxonomy-card-title"><?= $e((string) $author['name']) ?></h2>
                        <p class="taxonomy-card-meta">
                            <?= $e((string) $count) ?> book<?= $count === 1 ? '' : 's' ?>
                            <?php if (!empty($author['sort_name'])): ?>
                                &middot; Sort: <?= $e((string) $author['sort_name']) ?>
                            <?php endif; ?>
                        </p>
                    </div>
                    <?php if ($covers !== []): ?>
                        <div class="mini-cover-stack" aria-hidden="true">
                            <?php foreach ($covers as $cb): ?>
                                <span class="mini-cover-pill">
                                    <?php if (!empty($cb['has_cover'])): ?>
                                        <img src="/books/<?= $e((string) $cb['id']) ?>/cover" alt="" loading="lazy">
                                    <?php else: ?>
                                        <span><?= $e(strtoupper(mb_substr((string) $cb['title'], 0, 1, 'UTF-8'))) ?></span>
                                    <?php endif; ?>
                                </span>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </a>
                <div class="taxonomy-card-actions">
                    <button type="button"
                            class="btn btn-ghost btn-sm"
                            data-edit-entity="author"
                            data-action="/authors/<?= $e((string) $aid) ?>/edit"
                            data-name="<?= $e((string) $author['name']) ?>"
                            data-sort-name="<?= $e((string) ($author['sort_name'] ?? '')) ?>"
                            data-return="/authors">
                        Edit
                    </button>
                    <button type="button"
                            class="btn btn-danger-outline btn-sm"
                            data-delete-entity="author"
                            data-action="/authors/<?= $e((string) $aid) ?>/delete"
                            data-name="<?= $e((string) $author['name']) ?>"
                            data-note="Their books will remain in your library.">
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
        <input type="hidden" name="return_to" id="edit-entity-return" value="/authors">
        <h2 id="edit-entity-title" class="dialog-title">Edit Author</h2>
        <div class="form-field">
            <label for="edit-entity-name">Display Name <span class="req">*</span></label>
            <input type="text" id="edit-entity-name" name="name" required maxlength="255">
        </div>
        <div class="form-field" id="edit-entity-sort-wrap">
            <label for="edit-entity-sort">Sort Name (optional)</label>
            <input type="text" id="edit-entity-sort" name="sort_name" maxlength="255" placeholder="e.g. Le Guin, Ursula K.">
            <p class="field-hint">Used when sorting your bookshelf by Author (A–Z).</p>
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
        <h2 id="delete-entity-title" class="dialog-title">Remove Author?</h2>
        <p class="dialog-text">
            Remove <strong id="delete-entity-name">this author</strong>?
            <span id="delete-entity-note">All books will remain safely in your library.</span>
        </p>
        <div class="dialog-actions">
            <button type="button" class="btn btn-outline" data-dialog-close>Cancel</button>
            <button type="submit" class="btn btn-danger">Remove</button>
        </div>
    </form>
</dialog>
