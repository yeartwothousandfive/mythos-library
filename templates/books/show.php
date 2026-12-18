<?php

use Mythos\Services\FileValidator;

/** @var array<string, mixed> $book */
/** @var int $maxUploadMb */
/** @var int $maxUploadBytes */
/** @var bool $storageConfigured */
/** @var array<string, array<string, mixed>> $readingProgress */
/** @var list<array<string, mixed>> $allCollections */

$readingProgress = $readingProgress ?? [];
$allCollections = $allCollections ?? [];

$bookId = (int) $book['id'];
$authors = $book['authors'] ?? [];
$authorItems = $book['author_items'] ?? [];
$translators = $book['translators'] ?? [];
$translatorItems = $book['translator_items'] ?? [];
$genres = $book['genres'] ?? [];
$genreItems = $book['genre_items'] ?? [];
$tags = $book['tags'] ?? [];
$tagItems = $book['tag_items'] ?? [];
$bookCollections = $book['collections'] ?? [];
$assignedCollectionIds = array_map(static fn (array $c): int => (int) $c['id'], $bookCollections);
$files = $book['files'] ?? [];
$status = (string) ($book['reading_status'] ?? 'not_started');
$isFavorite = !empty($book['is_favorite']);
$primaryFile = $files[0] ?? null;

// Pick the file the "Read" button opens: the most recently read format, else the first renderable file.
$readFile = null;
$latestFormat = $readingProgress !== [] ? (string) array_key_first($readingProgress) : null;
foreach ($files as $candidateFile) {
    if ($latestFormat !== null && (string) $candidateFile['format'] === $latestFormat) {
        $readFile = $candidateFile;
        break;
    }
}
if ($readFile === null) {
    foreach ($files as $candidateFile) {
        if ((string) $candidateFile['format'] !== 'cbr') {
            $readFile = $candidateFile;
            break;
        }
    }
}
$readFile ??= $primaryFile;
$readPercent = $readFile !== null ? ($readingProgress[(string) $readFile['format']]['progress_percent'] ?? null) : null;
$hasProgress = $readPercent !== null && (float) $readPercent > 0.0;
?>

<nav class="breadcrumb" aria-label="Breadcrumb">
    <a href="/library">Bookshelf</a>
    <span aria-hidden="true">/</span>
    <span><?= $e((string) $book['title']) ?></span>
</nav>

<section class="book-detail-layout">
    <!-- Left Column: Cover Art -->
    <aside class="book-detail-cover-col">
        <div class="book-detail-cover-frame">
            <?php if (!empty($book['cover_storage_key'])): ?>
                <img src="/books/<?= $e((string) $bookId) ?>/cover"
                     alt="Cover of <?= $e((string) $book['title']) ?>"
                     class="book-detail-cover-img">
            <?php else: ?>
                <div class="book-cover-placeholder book-cover-placeholder-lg">
                    <span class="placeholder-spine" aria-hidden="true"></span>
                    <span class="placeholder-title"><?= $e((string) $book['title']) ?></span>
                    <span class="placeholder-author">
                        <?= $e($authors !== [] ? implode(', ', $authors) : 'Unknown Author') ?>
                    </span>
                </div>
            <?php endif; ?>
        </div>

        <div class="detail-cover-actions">
            <?php if ($primaryFile !== null): ?>
                <a href="/books/<?= $e((string) $bookId) ?>/read<?= $readFile !== null ? '?file=' . $e((string) $readFile['id']) : '' ?>"
                   class="btn btn-primary btn-full btn-read">
                    <?= $hasProgress
                        ? 'Continue Reading &middot; ' . $e((string) round((float) $readPercent)) . '%'
                        : 'Start Reading' ?>
                </a>
                <?php if ($hasProgress): ?>
                    <progress class="detail-progress" max="100" value="<?= $e((string) round((float) $readPercent)) ?>"
                              aria-label="Reading progress"></progress>
                <?php endif; ?>
                <a href="/books/<?= $e((string) $bookId) ?>/files/<?= $e((string) $primaryFile['id']) ?>/download"
                   class="btn btn-outline btn-full"
                   download>
                    Download <?= $e(strtoupper((string) $primaryFile['format'])) ?>
                </a>
            <?php endif; ?>
            <a href="/books/<?= $e((string) $bookId) ?>/edit" class="btn btn-ghost btn-full">Edit Details &amp; Cover</a>
        </div>
    </aside>

    <!-- Right Column: Metadata & Controls -->
    <div class="book-detail-main">
        <header class="book-detail-header">
            <?php if (!empty($book['series_name'])): ?>
                <p class="book-series-eyebrow">
                    <?php if (!empty($book['series_id'])): ?>
                        <a href="/series/<?= $e((string) $book['series_id']) ?>" class="eyebrow-link">
                            <?= $e((string) $book['series_name']) ?>
                            <?php if ($book['series_volume'] !== null): ?>
                                &middot; Book <?= $e(rtrim(rtrim(number_format((float) $book['series_volume'], 2, '.', ''), '0'), '.')) ?>
                            <?php endif; ?>
                        </a>
                    <?php else: ?>
                        <?= $e((string) $book['series_name']) ?>
                        <?php if ($book['series_volume'] !== null): ?>
                            &middot; Book <?= $e(rtrim(rtrim(number_format((float) $book['series_volume'], 2, '.', ''), '0'), '.')) ?>
                        <?php endif; ?>
                    <?php endif; ?>
                </p>
            <?php endif; ?>

            <h1 class="book-detail-title"><?= $e((string) $book['title']) ?></h1>

            <?php if (!empty($book['subtitle'])): ?>
                <p class="book-detail-subtitle"><?= $e((string) $book['subtitle']) ?></p>
            <?php endif; ?>

            <p class="book-detail-authors">
                <?php if ($authorItems !== []): ?>
                    By
                    <?php foreach ($authorItems as $idx => $aItem): ?>
                        <?= $idx > 0 ? ', ' : '' ?><a href="/authors/<?= $e((string) $aItem['id']) ?>" class="author-detail-link"><strong><?= $e((string) $aItem['name']) ?></strong></a>
                    <?php endforeach; ?>
                <?php elseif ($authors !== []): ?>
                    By <strong><?= $e(implode(', ', $authors)) ?></strong>
                <?php else: ?>
                    <span class="text-muted">Author not specified</span>
                <?php endif; ?>
                <?php if ($translatorItems !== []): ?>
                    <span class="text-muted">
                        &middot; Translated by
                        <?php foreach ($translatorItems as $idx => $tItem): ?>
                            <?= $idx > 0 ? ', ' : '' ?><a href="/authors/<?= $e((string) $tItem['id']) ?>" class="subtle-link"><?= $e((string) $tItem['name']) ?></a>
                        <?php endforeach; ?>
                    </span>
                <?php elseif ($translators !== []): ?>
                    <span class="text-muted">&middot; Translated by <?= $e(implode(', ', $translators)) ?></span>
                <?php endif; ?>
            </p>
        </header>

        <!-- Quick Controls Bar -->
        <div class="quick-controls-bar">
            <form method="post" action="/books/<?= $e((string) $bookId) ?>/status" class="status-quick-form" id="quick-status-form">
                <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                <label for="quick-status-select" class="sr-only">Reading Status</label>
                <select name="reading_status" id="quick-status-select" class="status-select">
                    <?php foreach (FileValidator::READING_STATUSES as $st): ?>
                        <option value="<?= $e($st) ?>" <?= $status === $st ? 'selected' : '' ?>>
                            <?= $e(FileValidator::readingStatusLabel($st)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <noscript><button type="submit" class="btn btn-sm btn-outline">Save</button></noscript>
            </form>

            <form method="post" action="/books/<?= $e((string) $bookId) ?>/favorite" class="inline-form">
                <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                <button type="submit"
                        id="favorite-toggle-btn"
                        data-favorite-url="/books/<?= $e((string) $bookId) ?>/favorite"
                        class="btn btn-sm <?= $isFavorite ? 'btn-primary' : 'btn-outline' ?>"
                        aria-pressed="<?= $isFavorite ? 'true' : 'false' ?>">
                    <span data-fav-icon><?= $isFavorite ? '&#9733;' : '&#9734;' ?></span>
                    <span data-fav-label><?= $isFavorite ? 'Favorited' : 'Favorite' ?></span>
                </button>
            </form>

            <?php if ($book['personal_rating'] !== null): ?>
                <div class="rating-display" aria-label="Personal rating: <?= $e((string) $book['personal_rating']) ?> out of 5">
                    <?php for ($s = 1; $s <= 5; $s++): ?>
                        <span class="star <?= $s <= (int) $book['personal_rating'] ? 'is-filled' : '' ?>">&#9733;</span>
                    <?php endfor; ?>
                </div>
            <?php endif; ?>

            <button type="button"
                    class="btn btn-danger-outline btn-sm ml-auto"
                    data-delete-book-id="<?= $e((string) $bookId) ?>"
                    data-delete-book-title="<?= $e((string) $book['title']) ?>"
                    data-delete-return="/library">
                Delete Book
            </button>
        </div>

        <!-- Synopsis -->
        <section class="detail-section">
            <h2 class="subsection-title">Description</h2>
            <?php if (!empty($book['description'])): ?>
                <div class="book-description"><?= nl2br($e((string) $book['description'])) ?></div>
            <?php else: ?>
                <p class="text-muted">No description added yet. <a href="/books/<?= $e((string) $bookId) ?>/edit">Add one &rarr;</a></p>
            <?php endif; ?>
        </section>

        <!-- Metadata Grid -->
        <section class="detail-section">
            <h2 class="subsection-title">Publication &amp; Archive Metadata</h2>
            <dl class="meta-grid">
                <div class="meta-item">
                    <dt>Publisher</dt>
                    <dd><?= $e($book['publisher'] ?? '—') ?></dd>
                </div>
                <div class="meta-item">
                    <dt>Published</dt>
                    <dd><?= $e($book['publication_date'] ?? '—') ?></dd>
                </div>
                <div class="meta-item">
                    <dt>Language</dt>
                    <dd><?= $e($book['language'] ?? '—') ?></dd>
                </div>
                <div class="meta-item">
                    <dt>ISBN</dt>
                    <dd><?= $e($book['isbn'] ?? '—') ?></dd>
                </div>
                <div class="meta-item">
                    <dt>Added</dt>
                    <dd><?= $e(substr((string) ($book['created_at'] ?? ''), 0, 10)) ?></dd>
                </div>
                <div class="meta-item">
                    <dt>Total Size</dt>
                    <dd><?= $e(FileValidator::formatBytes((int) ($book['total_size_bytes'] ?? 0))) ?></dd>
                </div>
            </dl>
        </section>

        <!-- Genres & Tags -->
        <?php if ($genreItems !== [] || $tagItems !== []): ?>
            <section class="detail-section">
                <h2 class="subsection-title">Genres &amp; Tags</h2>
                <div class="chip-list">
                    <?php foreach ($genreItems as $gItem): ?>
                        <a href="/library?genre=<?= $e((string) $gItem['id']) ?>" class="chip chip-genre chip-link"><?= $e((string) $gItem['name']) ?></a>
                    <?php endforeach; ?>
                    <?php foreach ($tagItems as $tItem): ?>
                        <a href="/library?tag=<?= $e((string) $tItem['id']) ?>" class="chip chip-tag chip-link">#<?= $e((string) $tItem['name']) ?></a>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <!-- Custom Collections -->
        <section class="detail-section">
            <div class="subsection-header-row">
                <h2 class="subsection-title">Collections</h2>
                <button type="button"
                        class="btn btn-ghost btn-sm"
                        data-open-dialog="book-collections-dialog">
                    <?= $bookCollections !== [] ? 'Manage Collections' : '+ Add to Collection' ?>
                </button>
            </div>
            <?php if ($bookCollections !== []): ?>
                <div class="chip-list">
                    <?php foreach ($bookCollections as $col): ?>
                        <a href="/collections/<?= $e((string) $col['id']) ?>" class="chip chip-collection chip-link">
                            <?= $e((string) $col['name']) ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p class="field-hint">Not in any custom collection yet.</p>
            <?php endif; ?>
        </section>

        <!-- Attached Files Card -->
        <section class="card files-card" aria-label="Attached book files">
            <div class="section-header-row">
                <div>
                    <h2 class="section-title">Stored Files (<?= $e((string) count($files)) ?>)</h2>
                    <p class="field-hint">Private files stored securely in object storage with SHA-256 verification.</p>
                </div>
            </div>

            <?php if ($files === []): ?>
                <p class="text-muted">No files attached to this book.</p>
            <?php else: ?>
                <ul class="file-list">
                    <?php foreach ($files as $file): ?>
                        <li class="file-row">
                            <div class="file-row-info">
                                <span class="format-badge"><?= $e(strtoupper((string) $file['format'])) ?></span>
                                <div>
                                    <div class="file-row-name">
                                        <?= $e((string) $file['original_filename']) ?>
                                        <?php if (!empty($file['is_primary'])): ?>
                                            <span class="primary-badge">Primary</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="file-row-meta">
                                        <?= $e(FileValidator::formatBytes((int) $file['file_size_bytes'])) ?>
                                        &middot; SHA-256: <code><?= $e(substr((string) $file['sha256_checksum'], 0, 12)) ?>&hellip;</code>
                                    </div>
                                </div>
                            </div>

                            <div class="file-row-actions">
                                <?php if ((string) $file['format'] !== 'cbr'): ?>
                                    <?php $fileProgress = $readingProgress[(string) $file['format']]['progress_percent'] ?? null; ?>
                                    <a href="/books/<?= $e((string) $bookId) ?>/read?file=<?= $e((string) $file['id']) ?>"
                                       class="btn btn-primary btn-sm">
                                        <?= $fileProgress !== null && (float) $fileProgress > 0 ? 'Resume ' . $e((string) round((float) $fileProgress)) . '%' : 'Read' ?>
                                    </a>
                                <?php endif; ?>
                                <a href="/books/<?= $e((string) $bookId) ?>/files/<?= $e((string) $file['id']) ?>/download"
                                   class="btn btn-outline btn-sm"
                                   download>
                                    Download
                                </a>

                                <?php if (empty($file['is_primary']) && count($files) > 1): ?>
                                    <form method="post" action="/books/<?= $e((string) $bookId) ?>/files/<?= $e((string) $file['id']) ?>/primary" class="inline-form">
                                        <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                                        <button type="submit" class="btn btn-ghost btn-sm">Set Primary</button>
                                    </form>
                                <?php endif; ?>

                                <?php if (count($files) > 1): ?>
                                    <form method="post" action="/books/<?= $e((string) $bookId) ?>/files/<?= $e((string) $file['id']) ?>/delete" class="inline-form">
                                        <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                                        <button type="submit" class="btn btn-danger-outline btn-sm">Remove</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <!-- Attach Additional Format -->
            <?php if ($storageConfigured): ?>
                <div class="attach-format-box"
                     id="attach-format-studio"
                     data-book-id="<?= $e((string) $bookId) ?>"
                     data-max-bytes="<?= $e((string) $maxUploadBytes) ?>"
                     data-max-mb="<?= $e((string) $maxUploadMb) ?>">
                    <h3 class="subsection-title">Attach Another Format</h3>
                    <p class="field-hint">Keep multiple editions or formats (e.g., EPUB + PDF) under the same book entry.</p>
                    <div class="attach-row">
                        <input type="file"
                               id="attach-file-input"
                               class="file-input-inline"
                               accept=".epub,.pdf,.cbz,.cbr,.mobi,.txt">
                        <button type="button" id="attach-upload-btn" class="btn btn-outline btn-sm" disabled>
                            Upload Format
                        </button>
                    </div>
                    <div id="attach-status" class="attach-status" hidden></div>
                </div>
            <?php endif; ?>
        </section>
    </div>
</section>

<!-- Safe Delete Confirmation Dialog -->
<dialog id="delete-book-dialog" class="confirm-dialog" aria-labelledby="delete-dialog-title">
    <form method="post" action="" id="delete-book-form" class="dialog-inner">
        <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
        <input type="hidden" name="return_to" id="delete-return-to" value="/library">
        <h2 id="delete-dialog-title" class="dialog-title">Delete Book Permanently?</h2>
        <p class="dialog-text">
            Are you sure you want to delete <strong id="delete-dialog-book-name">this book</strong>?
            All attached ebook files, its cover image in private storage, and its metadata will be permanently removed.
        </p>
        <div class="dialog-actions">
            <button type="button" class="btn btn-outline" data-dialog-close>Cancel</button>
            <button type="submit" class="btn btn-danger">Delete Permanently</button>
        </div>
    </form>
</dialog>

<!-- Manage Book Collections Dialog -->
<dialog id="book-collections-dialog" class="confirm-dialog" aria-labelledby="book-collections-dialog-title">
    <div class="dialog-inner">
        <h2 id="book-collections-dialog-title" class="dialog-title">Manage Collections</h2>
        <p class="dialog-text">Choose which custom shelves include <strong><?= $e((string) $book['title']) ?></strong>.</p>

        <?php if ($allCollections !== []): ?>
            <form method="post" action="/books/<?= $e((string) $bookId) ?>/collections">
                <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                <div class="collection-checklist">
                    <?php foreach ($allCollections as $col): ?>
                        <?php $cid = (int) $col['id']; ?>
                        <label class="checklist-row">
                            <input type="checkbox"
                                   name="collection_ids[]"
                                   value="<?= $e((string) $cid) ?>"
                                   <?= in_array($cid, $assignedCollectionIds, true) ? 'checked' : '' ?>>
                            <span class="checklist-name"><?= $e((string) $col['name']) ?></span>
                            <span class="checklist-count"><?= $e((string) $col['book_count']) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <div class="dialog-actions mt-1">
                    <button type="button" class="btn btn-outline" data-dialog-close>Cancel</button>
                    <button type="submit" class="btn btn-primary">Save Collections</button>
                </div>
            </form>
        <?php else: ?>
            <p class="field-hint">You haven&rsquo;t created any collections yet. Create your first one below:</p>
        <?php endif; ?>

        <form method="post" action="/collections" class="quick-new-collection-form">
            <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
            <input type="hidden" name="book_id" value="<?= $e((string) $bookId) ?>">
            <label for="quick-new-collection-name" class="subsection-title">Create &amp; Add to New Collection</label>
            <div class="quick-inline-row">
                <input type="text"
                       id="quick-new-collection-name"
                       name="name"
                       required
                       maxlength="180"
                       placeholder="e.g. Weekend Reads, Sci-Fi Canon">
                <button type="submit" class="btn btn-outline btn-sm">Create</button>
            </div>
        </form>
    </div>
</dialog>
