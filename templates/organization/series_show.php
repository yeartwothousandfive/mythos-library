<?php

use Mythos\Services\FileValidator;

/** @var array<string, mixed> $series */
/** @var list<array<string, mixed>> $books */
/** @var array<int, float> $progressByBook */

$sid = (int) $series['id'];
$count = count($books);
$finished = (int) ($series['finished_count'] ?? 0);
$pct = $count > 0 ? round(($finished / $count) * 100) : 0;
$progressByBook = $progressByBook ?? [];
?>

<nav class="breadcrumb" aria-label="Breadcrumb">
    <a href="/series">Series</a>
    <span aria-hidden="true">/</span>
    <span><?= $e((string) $series['name']) ?></span>
</nav>

<section class="library-header">
    <div>
        <h1 class="page-title"><?= $e((string) $series['name']) ?></h1>
        <p class="page-subtitle">
            <?= $e((string) $count) ?> volume<?= $count === 1 ? '' : 's' ?>
            <?php if ($count > 0): ?>
                &middot; <?= $e((string) $finished) ?> of <?= $e((string) $count) ?> finished (<?= $e((string) $pct) ?>%)
            <?php endif; ?>
        </p>
        <?php if (!empty($series['description'])): ?>
            <p class="org-detail-desc"><?= $e((string) $series['description']) ?></p>
        <?php endif; ?>
    </div>

    <div class="library-toolbar">
        <a href="/library?series=<?= $e((string) $sid) ?>&amp;sort=series_order" class="btn btn-ghost btn-sm">Filter in Bookshelf</a>
        <button type="button"
                class="btn btn-outline btn-sm"
                data-edit-entity="series"
                data-action="/series/<?= $e((string) $sid) ?>/edit"
                data-name="<?= $e((string) $series['name']) ?>"
                data-description="<?= $e((string) ($series['description'] ?? '')) ?>"
                data-return="/series/<?= $e((string) $sid) ?>">
            Edit
        </button>
        <button type="button"
                class="btn btn-danger-outline btn-sm"
                data-delete-entity="series"
                data-action="/series/<?= $e((string) $sid) ?>/delete"
                data-name="<?= $e((string) $series['name']) ?>"
                data-note="All books will stay in your library, unlinked from this series.">
            Delete
        </button>
    </div>
</section>

<?php if ($count > 0): ?>
    <div class="series-detail-progress-wrap">
        <progress class="series-progress series-progress-lg" max="100" value="<?= $e((string) $pct) ?>"></progress>
    </div>
<?php endif; ?>

<?php if ($books === []): ?>
    <section class="empty-shelf-card">
        <h2 class="empty-shelf-title">No books in this series yet</h2>
        <p class="empty-shelf-text">Edit any book and set its Series field to &ldquo;<?= $e((string) $series['name']) ?>&rdquo;.</p>
    </section>
<?php else: ?>
    <section class="book-grid" aria-label="Volumes in series">
        <?php foreach ($books as $book): ?>
            <?php
            $bid = (int) $book['id'];
            $authorStr = $book['authors'] !== [] ? implode(', ', $book['authors']) : 'Unknown Author';
            $status = (string) ($book['reading_status'] ?? 'not_started');
            $volLabel = $book['series_volume'] !== null
                ? 'Book ' . rtrim(rtrim(number_format((float) $book['series_volume'], 2, '.', ''), '0'), '.')
                : 'Unnumbered';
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
                                <span class="placeholder-author"><?= $e($authorStr) ?></span>
                            </div>
                        <?php endif; ?>
                        <span class="cover-format-tag"><?= $e($volLabel) ?></span>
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
        <input type="hidden" name="return_to" id="edit-entity-return" value="/series/<?= $e((string) $sid) ?>">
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
