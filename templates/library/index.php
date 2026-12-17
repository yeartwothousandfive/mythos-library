<?php

use Mythos\Services\FileValidator;

/** @var list<array<string, mixed>> $books */
/** @var int $bookCount */
/** @var string $viewMode */
/** @var string $currentSort */
/** @var array<int, float> $progressByBook */
/** @var list<array<string, mixed>> $continueReading */

$progressByBook = $progressByBook ?? [];
$continueReading = $continueReading ?? [];
?>

<section class="library-header">
    <div>
        <h1 class="page-title">Your Bookshelf</h1>
        <p class="page-subtitle">
            <?= $bookCount === 0
                ? 'Your private shelves are quiet and ready.'
                : $e((string) $bookCount) . ' book' . ($bookCount === 1 ? '' : 's') . ' in your archive.' ?>
        </p>
    </div>

    <div class="library-toolbar">
        <?php if ($bookCount > 0): ?>
            <form method="post" action="/library/preferences" class="view-toggle-group" aria-label="Shelf layout">
                <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                <button type="submit" name="view" value="grid"
                        class="btn btn-sm <?= $viewMode === 'grid' ? 'btn-primary' : 'btn-outline' ?>"
                        aria-pressed="<?= $viewMode === 'grid' ? 'true' : 'false' ?>">
                    Grid
                </button>
                <button type="submit" name="view" value="list"
                        class="btn btn-sm <?= $viewMode === 'list' ? 'btn-primary' : 'btn-outline' ?>"
                        aria-pressed="<?= $viewMode === 'list' ? 'true' : 'false' ?>">
                    List
                </button>
            </form>
        <?php endif; ?>

        <a href="/manage" class="btn btn-primary">+ Upload Book</a>
    </div>
</section>

<?php if ($continueReading !== []): ?>
    <section class="continue-section" aria-label="Continue reading">
        <h2 class="section-heading">Continue Reading</h2>
        <div class="continue-rail">
            <?php foreach ($continueReading as $item): ?>
                <a href="/books/<?= $e((string) $item['id']) ?>/read" class="continue-card">
                    <div class="continue-cover">
                        <?php if (!empty($item['cover_storage_key'])): ?>
                            <img src="/books/<?= $e((string) $item['id']) ?>/cover" alt="" class="book-cover-img" loading="lazy">
                        <?php else: ?>
                            <div class="book-cover-placeholder">
                                <span class="placeholder-spine" aria-hidden="true"></span>
                                <span class="placeholder-title"><?= $e((string) $item['title']) ?></span>
                            </div>
                        <?php endif; ?>
                        <progress class="cover-progress" max="100" value="<?= $e((string) round((float) $item['progress_percent'])) ?>"
                                  aria-label="<?= $e((string) round((float) $item['progress_percent'])) ?>% read"></progress>
                    </div>
                    <p class="continue-title"><?= $e((string) $item['title']) ?></p>
                    <p class="continue-meta"><?= $e((string) round((float) $item['progress_percent'])) ?>% &middot; <?= $e(strtoupper((string) $item['format'])) ?></p>
                </a>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>

<?php if ($bookCount === 0): ?>
    <section class="empty-shelf-card" aria-label="Empty bookshelf">
        <div class="empty-shelf-icon" aria-hidden="true">&#128214;</div>
        <h2 class="empty-shelf-title">No books uploaded yet</h2>
        <p class="empty-shelf-text">
            Upload your EPUB, PDF, CBZ, CBR, MOBI, or TXT files directly to private storage.
            Covers and book metadata are extracted automatically for EPUB and CBZ files, and you can
            customize any cover or detail afterward.
        </p>
        <div class="empty-shelf-actions">
            <a href="/manage" class="btn btn-primary">Upload Your First Book</a>
        </div>
    </section>
<?php elseif ($viewMode === 'list'): ?>
    <section class="card table-card" aria-label="Books list view">
        <div class="table-wrap">
            <table class="book-table">
                <thead>
                    <tr>
                        <th>Book</th>
                        <th>Author(s)</th>
                        <th>Format</th>
                        <th>Status</th>
                        <th>Size</th>
                        <th class="col-actions">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($books as $book): ?>
                        <?php
                        $authorStr = $book['authors'] !== [] ? implode(', ', $book['authors']) : 'Unknown Author';
                        $status = (string) ($book['reading_status'] ?? 'not_started');
                        ?>
                        <tr>
                            <td>
                                <a href="/books/<?= $e((string) $book['id']) ?>" class="table-book-link">
                                    <span class="table-thumb">
                                        <?php if (!empty($book['cover_storage_key'])): ?>
                                            <img src="/books/<?= $e((string) $book['id']) ?>/cover"
                                                 alt=""
                                                 loading="lazy">
                                        <?php else: ?>
                                            <span class="table-thumb-fallback" aria-hidden="true">
                                                <?= $e(strtoupper(mb_substr((string) $book['title'], 0, 1, 'UTF-8'))) ?>
                                            </span>
                                        <?php endif; ?>
                                    </span>
                                    <span class="table-book-meta">
                                        <span class="table-book-title">
                                            <?= $e((string) $book['title']) ?>
                                            <?php if (!empty($book['is_favorite'])): ?>
                                                <span class="fav-star" title="Favorite" aria-label="Favorite">&#9733;</span>
                                            <?php endif; ?>
                                        </span>
                                        <?php if (!empty($book['series_name'])): ?>
                                            <span class="table-book-sub">
                                                <?= $e((string) $book['series_name']) ?>
                                                <?php if ($book['series_volume'] !== null): ?>
                                                    #<?= $e(rtrim(rtrim(number_format((float) $book['series_volume'], 2, '.', ''), '0'), '.')) ?>
                                                <?php endif; ?>
                                            </span>
                                        <?php endif; ?>
                                    </span>
                                </a>
                            </td>
                            <td class="text-secondary"><?= $e($authorStr) ?></td>
                            <td>
                                <div class="badge-row">
                                    <?php foreach ($book['formats'] as $fmt): ?>
                                        <span class="format-badge"><?= $e(strtoupper((string) $fmt)) ?></span>
                                    <?php endforeach; ?>
                                </div>
                            </td>
                            <td>
                                <span class="status-pill status-<?= $e($status) ?>">
                                    <?= $e(FileValidator::readingStatusLabel($status)) ?>
                                </span>
                            </td>
                            <td class="text-muted"><?= $e(FileValidator::formatBytes((int) $book['total_size_bytes'])) ?></td>
                            <td class="col-actions">
                                <a href="/books/<?= $e((string) $book['id']) ?>/read" class="btn btn-primary btn-sm">Read</a>
                                <a href="/books/<?= $e((string) $book['id']) ?>" class="btn btn-ghost btn-sm">Details</a>
                                <a href="/books/<?= $e((string) $book['id']) ?>/edit" class="btn btn-outline btn-sm">Edit</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php else: ?>
    <section class="book-grid" aria-label="Books grid view">
        <?php foreach ($books as $book): ?>
            <?php
            $authorStr = $book['authors'] !== [] ? implode(', ', $book['authors']) : 'Unknown Author';
            $status = (string) ($book['reading_status'] ?? 'not_started');
            $primaryFmt = $book['primary_format'] !== null ? strtoupper((string) $book['primary_format']) : 'FILE';
            ?>
            <article class="book-card">
                <a href="/books/<?= $e((string) $book['id']) ?>" class="book-card-link">
                    <div class="book-cover-frame">
                        <?php if (!empty($book['cover_storage_key'])): ?>
                            <img src="/books/<?= $e((string) $book['id']) ?>/cover"
                                 alt="Cover of <?= $e((string) $book['title']) ?>"
                                 class="book-cover-img"
                                 loading="lazy">
                        <?php else: ?>
                            <div class="book-cover-placeholder">
                                <span class="placeholder-spine" aria-hidden="true"></span>
                                <span class="placeholder-title"><?= $e((string) $book['title']) ?></span>
                                <span class="placeholder-author"><?= $e($authorStr) ?></span>
                            </div>
                        <?php endif; ?>

                        <span class="cover-format-tag"><?= $e($primaryFmt) ?></span>
                        <?php if (!empty($book['is_favorite'])): ?>
                            <span class="cover-fav-badge" title="Favorite" aria-label="Favorite">&#9733;</span>
                        <?php endif; ?>
                        <?php $cardPercent = $progressByBook[(int) $book['id']] ?? null; ?>
                        <?php if ($cardPercent !== null && $cardPercent > 0 && $cardPercent < 99 && $status !== 'finished'): ?>
                            <progress class="cover-progress" max="100" value="<?= $e((string) round($cardPercent)) ?>"
                                      aria-label="<?= $e((string) round($cardPercent)) ?>% read"></progress>
                        <?php endif; ?>
                    </div>

                    <div class="book-card-body">
                        <h2 class="book-card-title" title="<?= $e((string) $book['title']) ?>">
                            <?= $e((string) $book['title']) ?>
                        </h2>
                        <p class="book-card-author"><?= $e($authorStr) ?></p>

                        <div class="book-card-footer">
                            <span class="status-pill status-<?= $e($status) ?>">
                                <?= $e(FileValidator::readingStatusLabel($status)) ?>
                            </span>
                            <?php if ($book['personal_rating'] !== null): ?>
                                <span class="rating-compact" aria-label="Rated <?= $e((string) $book['personal_rating']) ?> out of 5">
                                    &#9733; <?= $e((string) $book['personal_rating']) ?>
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>
                </a>
            </article>
        <?php endforeach; ?>
    </section>
<?php endif; ?>
