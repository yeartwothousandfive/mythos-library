<?php

use Mythos\Repositories\BookRepository;
use Mythos\Services\FileValidator;

/** @var array<string, mixed> $collection */
/** @var list<array<string, mixed>> $books */
/** @var list<array{id: int, title: string}> $availableBooks */
/** @var string $currentSort */
/** @var array<int, float> $progressByBook */

$cid = (int) $collection['id'];
$count = count($books);
$progressByBook = $progressByBook ?? [];
?>

<nav class="breadcrumb" aria-label="Breadcrumb">
    <a href="/collections">Collections</a>
    <span aria-hidden="true">/</span>
    <span><?= $e((string) $collection['name']) ?></span>
</nav>

<section class="library-header">
    <div>
        <h1 class="page-title"><?= $e((string) $collection['name']) ?></h1>
        <p class="page-subtitle">
            <?= $e((string) $count) ?> book<?= $count === 1 ? '' : 's' ?>
            <?php if (!empty($collection['description'])): ?>
                &middot; <?= $e((string) $collection['description']) ?>
            <?php endif; ?>
        </p>
    </div>

    <div class="library-toolbar">
        <a href="/library?collection=<?= $e((string) $cid) ?>" class="btn btn-ghost btn-sm">Filter in Bookshelf</a>
        <button type="button"
                class="btn btn-outline btn-sm"
                data-edit-entity="collection"
                data-action="/collections/<?= $e((string) $cid) ?>/edit"
                data-name="<?= $e((string) $collection['name']) ?>"
                data-description="<?= $e((string) ($collection['description'] ?? '')) ?>"
                data-return="/collections/<?= $e((string) $cid) ?>">
            Edit
        </button>
        <button type="button"
                class="btn btn-danger-outline btn-sm"
                data-delete-entity="collection"
                data-action="/collections/<?= $e((string) $cid) ?>/delete"
                data-name="<?= $e((string) $collection['name']) ?>"
                data-note="Your books will stay safely in your library.">
            Delete
        </button>
    </div>
</section>

<!-- Add Book + Sort Bar -->
<section class="card org-action-bar">
    <?php if ($availableBooks !== []): ?>
        <form method="post" action="/collections/<?= $e((string) $cid) ?>/books" class="add-to-col-form">
            <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
            <label for="add-book-select" class="sr-only">Add book to collection</label>
            <select id="add-book-select" name="book_id" class="shelf-select" required>
                <option value="">Choose a book to add…</option>
                <?php foreach ($availableBooks as $bOpt): ?>
                    <option value="<?= $e((string) $bOpt['id']) ?>"><?= $e((string) $bOpt['title']) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-primary btn-sm">+ Add Book</button>
        </form>
    <?php else: ?>
        <p class="field-hint">All books in your library are already in this collection.</p>
    <?php endif; ?>

    <?php if ($count > 1): ?>
        <form method="get" action="/collections/<?= $e((string) $cid) ?>" class="sort-inline-form">
            <label for="col-sort-select" class="sr-only">Sort collection</label>
            <select id="col-sort-select" name="sort" class="shelf-select" data-auto-submit>
                <?php foreach (BookRepository::SORT_OPTIONS as $sKey => $sLabel): ?>
                    <option value="<?= $e($sKey) ?>" <?= ($currentSort ?? 'title_asc') === $sKey ? 'selected' : '' ?>>
                        Sort: <?= $e($sLabel) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <noscript><button type="submit" class="btn btn-outline btn-sm">Apply</button></noscript>
        </form>
    <?php endif; ?>
</section>

<?php if ($books === []): ?>
    <section class="empty-shelf-card">
        <div class="empty-shelf-icon" aria-hidden="true">&#128218;</div>
        <h2 class="empty-shelf-title">This collection is empty</h2>
        <p class="empty-shelf-text">Add books above, or open any book&rsquo;s detail page to assign it here.</p>
        <div class="empty-shelf-actions">
            <a href="/library" class="btn btn-outline">Browse Bookshelf</a>
        </div>
    </section>
<?php else: ?>
    <section class="book-grid" aria-label="Books in collection">
        <?php foreach ($books as $book): ?>
            <?php
            $bid = (int) $book['id'];
            $authorStr = $book['authors'] !== [] ? implode(', ', $book['authors']) : 'Unknown Author';
            $status = (string) ($book['reading_status'] ?? 'not_started');
            $primaryFmt = $book['primary_format'] !== null ? strtoupper((string) $book['primary_format']) : 'FILE';
            ?>
            <article class="book-card book-card-removable">
                <a href="/books/<?= $e((string) $bid) ?>" class="book-card-link">
                    <div class="book-cover-frame">
                        <?php if (!empty($book['cover_storage_key'])): ?>
                            <img src="/books/<?= $e((string) $bid) ?>/cover" alt="Cover of <?= $e((string) $book['title']) ?>" class="book-cover-img" loading="lazy">
                        <?php else: ?>
                            <div class="book-cover-placeholder">
                                <span class="placeholder-spine" aria-hidden="true"></span>
                                <span class="placeholder-title"><?= $e((string) $book['title']) ?></span>
                                <span class="placeholder-author"><?= $e($authorStr) ?></span>
                            </div>
                        <?php endif; ?>
                        <span class="cover-format-tag"><?= $e($primaryFmt) ?></span>
                        <?php if (!empty($book['is_favorite'])): ?>
                            <span class="cover-fav-badge" title="Favorite">&#9733;</span>
                        <?php endif; ?>
                        <?php $cardPercent = $progressByBook[$bid] ?? null; ?>
                        <?php if ($cardPercent !== null && $cardPercent > 0 && $cardPercent < 99 && $status !== 'finished'): ?>
                            <progress class="cover-progress" max="100" value="<?= $e((string) round($cardPercent)) ?>"></progress>
                        <?php endif; ?>
                    </div>
                    <div class="book-card-body">
                        <h2 class="book-card-title"><?= $e((string) $book['title']) ?></h2>
                        <p class="book-card-author"><?= $e($authorStr) ?></p>
                        <div class="book-card-footer">
                            <span class="status-pill status-<?= $e($status) ?>"><?= $e(FileValidator::readingStatusLabel($status)) ?></span>
                        </div>
                    </div>
                </a>
                <form method="post" action="/collections/<?= $e((string) $cid) ?>/books/<?= $e((string) $bid) ?>/remove" class="card-remove-form">
                    <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                    <button type="submit" class="btn btn-ghost btn-sm btn-full">Remove from Collection</button>
                </form>
            </article>
        <?php endforeach; ?>
    </section>
<?php endif; ?>

<dialog id="edit-entity-dialog" class="confirm-dialog" aria-labelledby="edit-entity-title">
    <form method="post" action="" id="edit-entity-form" class="dialog-inner">
        <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
        <input type="hidden" name="return_to" id="edit-entity-return" value="/collections/<?= $e((string) $cid) ?>">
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

<dialog id="delete-entity-dialog" class="confirm-dialog" aria-labelledby="delete-entity-title">
    <form method="post" action="" id="delete-entity-form" class="dialog-inner">
        <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
        <h2 id="delete-entity-title" class="dialog-title">Delete Collection?</h2>
        <p class="dialog-text">
            Remove <strong id="delete-entity-name">this collection</strong>?
            <span id="delete-entity-note">Your books will stay safely in your library.</span>
        </p>
        <div class="dialog-actions">
            <button type="button" class="btn btn-outline" data-dialog-close>Cancel</button>
            <button type="submit" class="btn btn-danger">Delete</button>
        </div>
    </form>
</dialog>
