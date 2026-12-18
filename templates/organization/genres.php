<?php

use Mythos\Core\Icons;

/** @var list<array{id: int, name: string, book_count: int}> $genres */
/** @var string $searchQuery */
/** @var array<string, int> $hubCounts */
/** @var string $activeTab */

require __DIR__ . '/_tabs.php';
?>

<section class="library-header">
    <div>
        <h1 class="page-title">Genres</h1>
        <p class="page-subtitle">Explore your library by literary genre, rename categories, or clean up duplicates.</p>
    </div>
</section>

<section class="org-filter-bar">
    <form method="get" action="/genres" class="org-search-form">
        <div class="search-field-wrap">
            <span class="search-field-icon" aria-hidden="true"><?= Icons::svg('search', 'icon icon-sm') ?></span>
            <label for="org-search-genres" class="sr-only">Filter genres</label>
            <input type="search"
                   id="org-search-genres"
                   name="q"
                   class="search-input"
                   value="<?= $e($searchQuery ?? '') ?>"
                   placeholder="Filter genres…">
            <?php if (($searchQuery ?? '') !== ''): ?>
                <a href="/genres" class="search-clear-btn" aria-label="Clear filter"><?= Icons::svg('x', 'icon icon-xs') ?></a>
            <?php endif; ?>
        </div>
        <button type="submit" class="btn btn-outline btn-sm">Filter</button>
    </form>
</section>

<?php if ($genres === []): ?>
    <section class="empty-shelf-card">
        <div class="empty-shelf-icon" aria-hidden="true">&#127991;</div>
        <h2 class="empty-shelf-title">
            <?= ($searchQuery ?? '') !== '' ? 'No matching genres' : 'No genres added yet' ?>
        </h2>
        <p class="empty-shelf-text">Genres are extracted from EPUB/CBZ metadata or added when editing a book.</p>
        <div class="empty-shelf-actions">
            <a href="<?= ($searchQuery ?? '') !== '' ? '/genres' : '/library' ?>" class="btn btn-outline">
                <?= ($searchQuery ?? '') !== '' ? 'Show All Genres' : 'Back to Bookshelf' ?>
            </a>
        </div>
    </section>
<?php else: ?>
    <section class="taxonomy-list-grid" aria-label="Genres">
        <?php foreach ($genres as $genre): ?>
            <?php $gid = (int) $genre['id']; ?>
            <article class="taxonomy-card">
                <a href="/library?genre=<?= $e((string) $gid) ?>" class="taxonomy-card-main">
                    <div class="taxonomy-card-info">
                        <h2 class="taxonomy-card-title"><?= $e((string) $genre['name']) ?></h2>
                        <p class="taxonomy-card-meta">
                            <?= $e((string) $genre['book_count']) ?> book<?= (int) $genre['book_count'] === 1 ? '' : 's' ?>
                        </p>
                    </div>
                </a>
                <div class="taxonomy-card-actions">
                    <button type="button"
                            class="btn btn-ghost btn-sm"
                            data-edit-entity="genre"
                            data-action="/genres/<?= $e((string) $gid) ?>/edit"
                            data-name="<?= $e((string) $genre['name']) ?>">
                        Rename
                    </button>
                    <button type="button"
                            class="btn btn-danger-outline btn-sm"
                            data-delete-entity="genre"
                            data-action="/genres/<?= $e((string) $gid) ?>/delete"
                            data-name="<?= $e((string) $genre['name']) ?>"
                            data-note="This genre will be removed from linked books without deleting any books.">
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
        <h2 id="edit-entity-title" class="dialog-title">Rename Genre</h2>
        <div class="form-field">
            <label for="edit-entity-name">Genre Name <span class="req">*</span></label>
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
        <h2 id="delete-entity-title" class="dialog-title">Delete Genre?</h2>
        <p class="dialog-text">
            Remove <strong id="delete-entity-name">this genre</strong>?
            <span id="delete-entity-note">Books will stay safely in your library.</span>
        </p>
        <div class="dialog-actions">
            <button type="button" class="btn btn-outline" data-dialog-close>Cancel</button>
            <button type="submit" class="btn btn-danger">Delete</button>
        </div>
    </form>
</dialog>
