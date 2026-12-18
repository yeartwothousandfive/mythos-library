<?php

use Mythos\Repositories\BookRepository;
use Mythos\Services\FileValidator;

/** @var array<string, mixed> $author */
/** @var list<array<string, mixed>> $books */
/** @var array<int, list<string>> $rolesByBook */
/** @var string $currentSort */
/** @var array<int, float> $progressByBook */

$aid = (int) $author['id'];
$count = count($books);
$rolesByBook = $rolesByBook ?? [];
$progressByBook = $progressByBook ?? [];
?>

<nav class="breadcrumb" aria-label="Breadcrumb">
    <a href="/authors">Authors</a>
    <span aria-hidden="true">/</span>
    <span><?= $e((string) $author['name']) ?></span>
</nav>

<section class="library-header">
    <div>
        <h1 class="page-title"><?= $e((string) $author['name']) ?></h1>
        <p class="page-subtitle">
            <?= $e((string) $count) ?> work<?= $count === 1 ? '' : 's' ?> in your library
            <?php if (!empty($author['sort_name'])): ?>
                &middot; Sort name: <?= $e((string) $author['sort_name']) ?>
            <?php endif; ?>
        </p>
    </div>

    <div class="library-toolbar">
        <a href="/library?author=<?= $e((string) $aid) ?>" class="btn btn-ghost btn-sm">Filter in Bookshelf</a>
        <button type="button"
                class="btn btn-outline btn-sm"
                data-edit-entity="author"
                data-action="/authors/<?= $e((string) $aid) ?>/edit"
                data-name="<?= $e((string) $author['name']) ?>"
                data-sort-name="<?= $e((string) ($author['sort_name'] ?? '')) ?>"
                data-return="/authors/<?= $e((string) $aid) ?>">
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
</section>

<?php if ($count > 1): ?>
    <section class="org-filter-bar">
        <form method="get" action="/authors/<?= $e((string) $aid) ?>" class="sort-inline-form">
            <label for="author-sort-select" class="sr-only">Sort works</label>
            <select id="author-sort-select" name="sort" class="shelf-select" data-auto-submit>
                <?php foreach (BookRepository::SORT_OPTIONS as $sKey => $sLabel): ?>
                    <option value="<?= $e($sKey) ?>" <?= ($currentSort ?? 'series_order') === $sKey ? 'selected' : '' ?>>
                        Sort: <?= $e($sLabel) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <noscript><button type="submit" class="btn btn-outline btn-sm">Apply</button></noscript>
        </form>
    </section>
<?php endif; ?>

<?php if ($books === []): ?>
    <section class="empty-shelf-card">
        <h2 class="empty-shelf-title">No books linked to this author</h2>
        <p class="empty-shelf-text">Assign this author from any book&rsquo;s Edit page.</p>
    </section>
<?php else: ?>
    <section class="book-grid" aria-label="Books by author">
        <?php foreach ($books as $book): ?>
            <?php
            $bid = (int) $book['id'];
            $status = (string) ($book['reading_status'] ?? 'not_started');
            $roles = $rolesByBook[$bid] ?? ['author'];
            $isTranslatorOnly = $roles === ['translator'];
            $primaryFmt = $book['primary_format'] !== null ? strtoupper((string) $book['primary_format']) : 'FILE';
            ?>
            <article class="book-card">
                <a href="/books/<?= $e((string) $bid) ?>" class="book-card-link">
                    <div class="book-cover-frame">
                        <?php if (!empty($book['cover_storage_key'])): ?>
                            <img src="/books/<?= $e((string) $bid) ?>/cover" alt="Cover of <?= $e((string) $book['title']) ?>" class="book-cover-img" loading="lazy">
                        <?php else: ?>
                            <div class="book-cover-placeholder">
                                <span class="placeholder-spine" aria-hidden="true"></span>
                                <span class="placeholder-title"><?= $e((string) $book['title']) ?></span>
                                <span class="placeholder-author"><?= $e((string) $author['name']) ?></span>
                            </div>
                        <?php endif; ?>
                        <span class="cover-format-tag"><?= $e($isTranslatorOnly ? 'TRANSLATOR' : $primaryFmt) ?></span>
                        <?php if (!empty($book['is_favorite'])): ?>
                            <span class="cover-fav-badge" title="Favorite">&#9733;</span>
                        <?php endif; ?>
                        <?php $cardPercent = $progressByBook[$bid] ?? null; ?>
                        <?php if ($cardPercent !== null && $cardPercent > 0 && $cardPercent < 99 && $status !== 'finished'): ?>
                            <progress class="cover-progress" max="100" value="<?= $e((string) round($cardPercent)) ?>"></progress>
                        <?php endif; ?>
                    </div>
                    <div class="book-card-body">
                        <?php if (!empty($book['series_name'])): ?>
                            <p class="book-card-series">
                                <?= $e((string) $book['series_name']) ?>
                                <?php if ($book['series_volume'] !== null): ?>
                                    #<?= $e(rtrim(rtrim(number_format((float) $book['series_volume'], 2, '.', ''), '0'), '.')) ?>
                                <?php endif; ?>
                            </p>
                        <?php endif; ?>
                        <h2 class="book-card-title"><?= $e((string) $book['title']) ?></h2>
                        <div class="book-card-footer">
                            <span class="status-pill status-<?= $e($status) ?>"><?= $e(FileValidator::readingStatusLabel($status)) ?></span>
                            <?php if ($book['personal_rating'] !== null): ?>
                                <span class="rating-compact">&#9733; <?= $e((string) $book['personal_rating']) ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                </a>
            </article>
        <?php endforeach; ?>
    </section>
<?php endif; ?>

<dialog id="edit-entity-dialog" class="confirm-dialog" aria-labelledby="edit-entity-title">
    <form method="post" action="" id="edit-entity-form" class="dialog-inner">
        <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
        <input type="hidden" name="return_to" id="edit-entity-return" value="/authors/<?= $e((string) $aid) ?>">
        <h2 id="edit-entity-title" class="dialog-title">Edit Author</h2>
        <div class="form-field">
            <label for="edit-entity-name">Display Name <span class="req">*</span></label>
            <input type="text" id="edit-entity-name" name="name" required maxlength="255">
        </div>
        <div class="form-field" id="edit-entity-sort-wrap">
            <label for="edit-entity-sort">Sort Name (optional)</label>
            <input type="text" id="edit-entity-sort" name="sort_name" maxlength="255" placeholder="e.g. Le Guin, Ursula K.">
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
            <span id="delete-entity-note">Their books will remain safely in your library.</span>
        </p>
        <div class="dialog-actions">
            <button type="button" class="btn btn-outline" data-dialog-close>Cancel</button>
            <button type="submit" class="btn btn-danger">Remove</button>
        </div>
    </form>
</dialog>
