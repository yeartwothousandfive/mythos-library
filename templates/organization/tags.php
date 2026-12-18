<?php

use Mythos\Core\Icons;

/** @var list<array{id: int, name: string, book_count: int}> $tags */
/** @var string $searchQuery */
/** @var array<string, int> $hubCounts */
/** @var string $activeTab */

require __DIR__ . '/_tabs.php';
?>

<section class="library-header">
    <div>
        <h1 class="page-title">Tags</h1>
        <p class="page-subtitle">Personal keywords, moods, and cross-cutting labels across your shelves.</p>
    </div>
</section>

<section class="org-filter-bar">
    <form method="get" action="/tags" class="org-search-form">
        <div class="search-field-wrap">
            <span class="search-field-icon" aria-hidden="true"><?= Icons::svg('search', 'icon icon-sm') ?></span>
            <label for="org-search-tags" class="sr-only">Filter tags</label>
            <input type="search"
                   id="org-search-tags"
                   name="q"
                   class="search-input"
                   value="<?= $e($searchQuery ?? '') ?>"
                   placeholder="Filter tags…">
            <?php if (($searchQuery ?? '') !== ''): ?>
                <a href="/tags" class="search-clear-btn" aria-label="Clear filter"><?= Icons::svg('x', 'icon icon-xs') ?></a>
            <?php endif; ?>
        </div>
        <button type="submit" class="btn btn-outline btn-sm">Filter</button>
    </form>
</section>

<?php if ($tags === []): ?>
    <section class="empty-shelf-card">
        <div class="empty-shelf-icon" aria-hidden="true">#</div>
        <h2 class="empty-shelf-title">
            <?= ($searchQuery ?? '') !== '' ? 'No matching tags' : 'No tags created yet' ?>
        </h2>
        <p class="empty-shelf-text">Add custom tags like &ldquo;comfort-read&rdquo; or &ldquo;reread&rdquo; when editing any book.</p>
        <div class="empty-shelf-actions">
            <a href="<?= ($searchQuery ?? '') !== '' ? '/tags' : '/library' ?>" class="btn btn-outline">
                <?= ($searchQuery ?? '') !== '' ? 'Show All Tags' : 'Back to Bookshelf' ?>
            </a>
        </div>
    </section>
<?php else: ?>
    <section class="taxonomy-list-grid" aria-label="Tags">
        <?php foreach ($tags as $tag): ?>
            <?php $tid = (int) $tag['id']; ?>
            <article class="taxonomy-card">
                <a href="/library?tag=<?= $e((string) $tid) ?>" class="taxonomy-card-main">
                    <div class="taxonomy-card-info">
                        <h2 class="taxonomy-card-title">#<?= $e((string) $tag['name']) ?></h2>
                        <p class="taxonomy-card-meta">
                            <?= $e((string) $tag['book_count']) ?> book<?= (int) $tag['book_count'] === 1 ? '' : 's' ?>
                        </p>
                    </div>
                </a>
                <div class="taxonomy-card-actions">
                    <button type="button"
                            class="btn btn-ghost btn-sm"
                            data-edit-entity="tag"
                            data-action="/tags/<?= $e((string) $tid) ?>/edit"
                            data-name="<?= $e((string) $tag['name']) ?>">
                        Rename
                    </button>
                    <button type="button"
                            class="btn btn-danger-outline btn-sm"
                            data-delete-entity="tag"
                            data-action="/tags/<?= $e((string) $tid) ?>/delete"
                            data-name="#<?= $e((string) $tag['name']) ?>"
                            data-note="This tag will be removed from linked books without deleting any books.">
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
        <h2 id="edit-entity-title" class="dialog-title">Rename Tag</h2>
        <div class="form-field">
            <label for="edit-entity-name">Tag Name <span class="req">*</span></label>
            <input type="text" id="edit-entity-name" name="name" required maxlength="120">
        </div>
        <div class="dialog-actions">
            <button type="button" class="btn btn-outline" data-dialog-close>Cancel</button>
            <button type="submit" class="btn btn-primary">Save</button>
        </div>
    </form>
</dialog>

<dialog id="delete-entity-dialog" class="confirm-dialog" aria-labelledby="delete-entity-title">
    <form method="post" action="" id="delete-entity-form" class="dialog-inner">
        <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
        <h2 id="delete-entity-title" class="dialog-title">Delete Tag?</h2>
        <p class="dialog-text">
            Remove <strong id="delete-entity-name">this tag</strong>?
            <span id="delete-entity-note">Books will stay safely in your library.</span>
        </p>
        <div class="dialog-actions">
            <button type="button" class="btn btn-outline" data-dialog-close>Cancel</button>
            <button type="submit" class="btn btn-danger">Delete</button>
        </div>
    </form>
</dialog>
