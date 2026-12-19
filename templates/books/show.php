<?php

use Mythos\Core\Icons;
use Mythos\Repositories\AnnotationRepository;
use Mythos\Repositories\StatsRepository;
use Mythos\Services\FileValidator;

/** @var array<string, mixed> $book */
/** @var int $maxUploadMb */
/** @var int $maxUploadBytes */
/** @var bool $storageConfigured */
/** @var array<string, array<string, mixed>> $readingProgress */
/** @var list<array<string, mixed>> $allCollections */
/** @var array{bookmarks: list<array<string, mixed>>, highlights: list<array<string, mixed>>, notes: list<array<string, mixed>>} $annotations */
/** @var array{total_seconds: int, session_count: int, last_session_at: ?string} $readingSummary */
/** @var list<array<string, mixed>> $recentHistory */

$readingProgress = $readingProgress ?? [];
$allCollections = $allCollections ?? [];
$annotations = $annotations ?? ['bookmarks' => [], 'highlights' => [], 'notes' => []];
$readingSummary = $readingSummary ?? ['total_seconds' => 0, 'session_count' => 0, 'last_session_at' => null];
$recentHistory = $recentHistory ?? [];
$bookHighlights = $annotations['highlights'] ?? [];
$bookNotes = $annotations['notes'] ?? [];
$bookBookmarks = $annotations['bookmarks'] ?? [];
$totalAnnotations = count($bookHighlights) + count($bookNotes) + count($bookBookmarks);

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
                <?php if ($readFile !== null && (string) $readFile['format'] !== 'cbr'): ?>
                    <button type="button"
                            id="offline-pin-btn"
                            class="btn btn-outline btn-full offline-pin-btn"
                            data-book-id="<?= $e((string) $bookId) ?>"
                            data-file-id="<?= $e((string) $readFile['id']) ?>"
                            data-book-title="<?= $e((string) $book['title']) ?>"
                            data-book-format="<?= $e((string) $readFile['format']) ?>"
                            data-book-filename="<?= $e((string) $readFile['original_filename']) ?>"
                            aria-pressed="false"
                            hidden>
                        <?= Icons::svg('cloud-download', 'icon icon-sm') ?>
                        <span data-offline-label>Pin Offline</span>
                    </button>
                    <p id="offline-pin-status" class="field-hint offline-pin-status" role="status" aria-live="polite" hidden></p>
                <?php endif; ?>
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

            <button type="button"
                    class="btn btn-danger-outline btn-sm ml-auto"
                    data-delete-book-id="<?= $e((string) $bookId) ?>"
                    data-delete-book-title="<?= $e((string) $book['title']) ?>"
                    data-delete-return="/library">
                Delete Book
            </button>
        </div>

        <!-- Play Store-style Interactive 5-Star Rating Slider -->
        <?php
        $currentRating = $book['personal_rating'] !== null ? (int) $book['personal_rating'] : 0;
        $ratingLabels = [
            0 => 'Slide or tap to rate',
            1 => '1 / 5 · Didn’t like it',
            2 => '2 / 5 · It was okay',
            3 => '3 / 5 · Liked it',
            4 => '4 / 5 · Really liked it',
            5 => '5 / 5 · Masterpiece',
        ];
        ?>
        <form method="post"
              action="/books/<?= $e((string) $bookId) ?>/rating"
              class="book-rating-bar star-rating-widget"
              data-star-slider
              data-rating-url="/books/<?= $e((string) $bookId) ?>/rating"
              data-rating-value="<?= $e((string) $currentRating) ?>"
              data-empty-label="Slide or tap to rate">
            <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
            <input type="hidden" name="personal_rating" value="<?= $currentRating > 0 ? $e((string) $currentRating) : '' ?>" data-rating-input>

            <div class="star-rating-head">
                <span class="star-rating-title">Rate this book</span>
                <span class="star-rating-caption<?= $currentRating > 0 ? ' is-rated' : '' ?>" data-rating-caption aria-live="polite">
                    <?= $e($ratingLabels[$currentRating] ?? $ratingLabels[0]) ?>
                </span>
            </div>

            <div class="star-rating-controls">
                <div class="star-slider-track"
                     data-star-track
                     role="slider"
                     tabindex="0"
                     aria-label="Personal rating"
                     aria-valuemin="0"
                     aria-valuemax="5"
                     aria-valuenow="<?= $e((string) $currentRating) ?>"
                     aria-valuetext="<?= $e($currentRating > 0 ? $currentRating . ' out of 5 stars' : 'Unrated') ?>">
                    <?php for ($s = 1; $s <= 5; $s++): ?>
                        <span class="star-slider-item<?= $s <= $currentRating ? ' is-filled' : '' ?>" data-star-value="<?= $s ?>" aria-hidden="true">
                            <svg viewBox="0 0 24 24" class="star-slider-svg" focusable="false">
                                <path d="M12 2.4l2.92 5.91 6.53.95-4.72 4.6 1.11 6.5L12 17.27l-5.84 3.09 1.11-6.5-4.72-4.6 6.53-.95L12 2.4z"/>
                            </svg>
                        </span>
                    <?php endfor; ?>
                </div>

                <button type="button"
                        class="star-rating-clear"
                        data-rating-clear
                        aria-label="Clear rating"
                        <?= $currentRating === 0 ? 'hidden' : '' ?>>
                    Clear
                </button>

                <span class="star-rating-status" data-rating-status aria-live="polite"></span>
            </div>

            <noscript>
                <div class="star-rating-noscript">
                    <?php for ($s = 1; $s <= 5; $s++): ?>
                        <button type="submit" name="personal_rating" value="<?= $s ?>" class="btn btn-sm btn-outline"><?= $s ?> ★</button>
                    <?php endfor; ?>
                    <button type="submit" name="personal_rating" value="" class="btn btn-sm btn-ghost">Clear</button>
                </div>
            </noscript>
        </form>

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
                                    <form method="post" action="/books/<?= $e((string) $bookId) ?>/files/<?= $e((string) $file['id']) ?>/delete" class="inline-form"
                                          data-confirm-title="Remove Attached File?" data-confirm-message="Permanently delete this file from cloud storage?" data-confirm-accept="Remove">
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
                        <!-- Omit accept attribute so mobile OS file pickers don't grey out .cbz/.cbr/.mobi files; validated in uploader.js & UploadController -->
                        <label for="attach-file-input" class="sr-only">Choose book file to attach</label>
                        <input type="file"
                               id="attach-file-input"
                               class="file-input-inline">
                        <button type="button" id="attach-upload-btn" class="btn btn-outline btn-sm" disabled>
                            Upload Format
                        </button>
                    </div>
                    <div id="attach-status" class="attach-status" role="status" aria-live="polite" hidden></div>
                </div>
            <?php endif; ?>
        </section>

        <!-- Reading Activity & History (Phase 5) -->
        <section class="card detail-activity-card" aria-label="Reading activity">
            <div class="section-header-row">
                <div>
                    <h2 class="section-title">Reading Activity</h2>
                    <p class="field-hint">Automatically tracked whenever you read this book in Mythos.</p>
                </div>
                <?php if ((int) $readingSummary['session_count'] > 0): ?>
                    <a href="/history?book=<?= $e((string) $bookId) ?>" class="btn btn-ghost btn-sm">Full Book History &rarr;</a>
                <?php endif; ?>
            </div>

            <dl class="meta-grid">
                <div class="meta-item">
                    <dt>Time Read</dt>
                    <dd><?= $e(StatsRepository::formatDuration((int) $readingSummary['total_seconds'])) ?></dd>
                </div>
                <div class="meta-item">
                    <dt>Sessions</dt>
                    <dd><?= $e((string) $readingSummary['session_count']) ?></dd>
                </div>
                <div class="meta-item">
                    <dt>Started</dt>
                    <dd><?= !empty($book['started_at']) ? $e(substr((string) $book['started_at'], 0, 10)) : '—' ?></dd>
                </div>
                <div class="meta-item">
                    <dt>Finished</dt>
                    <dd><?= !empty($book['finished_at']) ? $e(substr((string) $book['finished_at'], 0, 10)) : '—' ?></dd>
                </div>
            </dl>

            <?php if ($recentHistory !== []): ?>
                <ul class="history-compact-list mt-1">
                    <?php foreach ($recentHistory as $sess): ?>
                        <li class="history-compact-row">
                            <span class="history-compact-date"><?= $e(substr((string) $sess['opened_at'], 0, 16)) ?> UTC</span>
                            <div class="history-compact-meta">
                                <?php if (!empty($sess['format'])): ?>
                                    <span class="format-badge"><?= $e(strtoupper((string) $sess['format'])) ?></span>
                                <?php endif; ?>
                                <span><?= $e(StatsRepository::formatDuration((int) $sess['duration_seconds'])) ?></span>
                                <?php if ($sess['progress_start'] !== null && $sess['progress_end'] !== null): ?>
                                    <span class="text-muted">
                                        <?= $e((string) round((float) $sess['progress_start'])) ?>%&rarr;<?= $e((string) round((float) $sess['progress_end'])) ?>%
                                    </span>
                                <?php endif; ?>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <!-- Notebook: Highlights, Notes & Bookmarks (Phase 5) -->
        <section class="card detail-notebook-card" id="annotations" aria-label="Book highlights, notes, and bookmarks">
            <div class="section-header-row">
                <div>
                    <h2 class="section-title">Notebook (<?= $e((string) $totalAnnotations) ?>)</h2>
                    <p class="field-hint">Highlights, personal notes, and saved bookmarks for this book.</p>
                </div>
                <?php if ($totalAnnotations > 0): ?>
                    <a href="/books/<?= $e((string) $bookId) ?>/annotations/export" class="btn btn-outline btn-sm" download>
                        <?= Icons::svg('download', 'icon icon-xs') ?>
                        <span>Export Markdown</span>
                    </a>
                <?php endif; ?>
            </div>

            <div class="book-ann-tabs" role="tablist" aria-label="Book annotation sections">
                <button type="button" class="book-ann-tab is-active" role="tab" aria-selected="true" data-book-ann-tab="highlights">
                    Highlights <span class="pill-count"><?= $e((string) count($bookHighlights)) ?></span>
                </button>
                <button type="button" class="book-ann-tab" role="tab" aria-selected="false" data-book-ann-tab="notes">
                    Notes <span class="pill-count"><?= $e((string) count($bookNotes)) ?></span>
                </button>
                <button type="button" class="book-ann-tab" role="tab" aria-selected="false" data-book-ann-tab="bookmarks">
                    Bookmarks <span class="pill-count"><?= $e((string) count($bookBookmarks)) ?></span>
                </button>
            </div>

            <!-- Highlights Panel -->
            <div class="book-ann-panel" data-book-ann-panel="highlights" role="tabpanel">
                <?php if ($bookHighlights === []): ?>
                    <p class="field-hint">No highlights yet. Select text in the reader or save a memorable quote below.</p>
                <?php else: ?>
                    <div class="book-ann-list">
                        <?php foreach ($bookHighlights as $hl): ?>
                            <?php
                            $hlId = (int) $hl['id'];
                            $canJump = is_array($hl['position'] ?? null) && empty($hl['position']['manual']);
                            $jumpHref = '/books/' . $bookId . '/read?highlight=' . $hlId
                                . (!empty($hl['book_file_id']) ? '&file=' . (int) $hl['book_file_id'] : '');
                            ?>
                            <article class="annotation-item annotation-hl-<?= $e((string) $hl['color']) ?>">
                                <blockquote class="annotation-quote"><?= nl2br($e((string) $hl['selected_text'])) ?></blockquote>
                                <?php if (!empty($hl['note'])): ?>
                                    <div class="annotation-commentary"><?= nl2br($e((string) $hl['note'])) ?></div>
                                <?php endif; ?>
                                <div class="annotation-item-foot">
                                    <span class="field-hint">
                                        <?= $e(AnnotationRepository::colorLabel((string) $hl['color'])) ?>
                                        <?php if (!empty($hl['location_label'])): ?>
                                            &middot; <?= $e((string) $hl['location_label']) ?>
                                        <?php endif; ?>
                                        &middot; <?= $e(substr((string) $hl['created_at'], 0, 10)) ?>
                                    </span>
                                    <div class="annotation-actions">
                                        <?php if ($canJump): ?>
                                            <a href="<?= $e($jumpHref) ?>" class="btn btn-ghost btn-sm">Jump</a>
                                        <?php endif; ?>
                                        <button type="button"
                                                class="btn btn-ghost btn-sm"
                                                data-edit-highlight
                                                data-book-id="<?= $e((string) $bookId) ?>"
                                                data-item-id="<?= $e((string) $hlId) ?>"
                                                data-color="<?= $e((string) $hl['color']) ?>"
                                                data-quote="<?= $e((string) $hl['selected_text']) ?>"
                                                data-note="<?= $e((string) ($hl['note'] ?? '')) ?>"
                                                data-return-to="/books/<?= $e((string) $bookId) ?>#annotations">
                                            Edit
                                        </button>
                                        <form method="post" action="/api/books/<?= $e((string) $bookId) ?>/highlights/<?= $e((string) $hlId) ?>/delete" class="inline-form">
                                            <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                                            <input type="hidden" name="return_to" value="/books/<?= $e((string) $bookId) ?>#annotations">
                                            <button type="submit" class="btn btn-danger-outline btn-sm">Delete</button>
                                        </form>
                                    </div>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <details class="book-ann-add-box mt-1">
                    <summary class="btn btn-outline btn-sm">+ Save Quote / Highlight</summary>
                    <form method="post" action="/api/books/<?= $e((string) $bookId) ?>/highlights" class="book-ann-form mt-1">
                        <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                        <input type="hidden" name="return_to" value="/books/<?= $e((string) $bookId) ?>#annotations">
                        <div class="form-field">
                            <label for="new-hl-text" class="field-label">Passage</label>
                            <textarea id="new-hl-text" name="selected_text" rows="3" required maxlength="4000" placeholder="Paste or type a passage from the book&hellip;"></textarea>
                        </div>
                        <div class="form-row-2">
                            <div class="form-field">
                                <label for="new-hl-color" class="field-label">Color</label>
                                <select id="new-hl-color" name="color" class="status-select">
                                    <?php foreach (AnnotationRepository::HIGHLIGHT_COLORS as $c): ?>
                                        <option value="<?= $e($c) ?>"><?= $e(AnnotationRepository::colorLabel($c)) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-field">
                                <label for="new-hl-loc" class="field-label">Chapter / Page (optional)</label>
                                <input type="text" id="new-hl-loc" name="location_label" maxlength="255" placeholder="e.g. Chapter 4, p. 82">
                            </div>
                        </div>
                        <div class="form-field">
                            <label for="new-hl-note" class="field-label">Commentary (optional)</label>
                            <textarea id="new-hl-note" name="note" rows="2" maxlength="12000" placeholder="Why does this passage stand out?"></textarea>
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm">Save Highlight</button>
                    </form>
                </details>
            </div>

            <!-- Notes Panel -->
            <div class="book-ann-panel" data-book-ann-panel="notes" role="tabpanel" hidden>
                <?php if ($bookNotes === []): ?>
                    <p class="field-hint">No notes for this book yet. Write a quick thought or review below.</p>
                <?php else: ?>
                    <div class="book-ann-list">
                        <?php foreach ($bookNotes as $nt): ?>
                            <?php
                            $ntId = (int) $nt['id'];
                            $canJump = is_array($nt['position'] ?? null);
                            $jumpHref = '/books/' . $bookId . '/read?note=' . $ntId
                                . (!empty($nt['book_file_id']) ? '&file=' . (int) $nt['book_file_id'] : '');
                            ?>
                            <article class="annotation-item">
                                <?php if (!empty($nt['title'])): ?>
                                    <h3 class="annotation-note-title"><?= $e((string) $nt['title']) ?></h3>
                                <?php endif; ?>
                                <div class="annotation-note-body"><?= nl2br($e((string) $nt['body'])) ?></div>
                                <div class="annotation-item-foot">
                                    <span class="field-hint">
                                        <?php if (!empty($nt['location_label'])): ?>
                                            <?= $e((string) $nt['location_label']) ?> &middot;
                                        <?php endif; ?>
                                        <?= $e(substr((string) ($nt['updated_at'] ?? $nt['created_at']), 0, 10)) ?>
                                    </span>
                                    <div class="annotation-actions">
                                        <?php if ($canJump): ?>
                                            <a href="<?= $e($jumpHref) ?>" class="btn btn-ghost btn-sm">Jump</a>
                                        <?php endif; ?>
                                        <button type="button"
                                                class="btn btn-ghost btn-sm"
                                                data-edit-note
                                                data-book-id="<?= $e((string) $bookId) ?>"
                                                data-item-id="<?= $e((string) $ntId) ?>"
                                                data-title="<?= $e((string) ($nt['title'] ?? '')) ?>"
                                                data-body="<?= $e((string) $nt['body']) ?>"
                                                data-return-to="/books/<?= $e((string) $bookId) ?>#annotations">
                                            Edit
                                        </button>
                                        <form method="post" action="/api/books/<?= $e((string) $bookId) ?>/notes/<?= $e((string) $ntId) ?>/delete" class="inline-form">
                                            <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                                            <input type="hidden" name="return_to" value="/books/<?= $e((string) $bookId) ?>#annotations">
                                            <button type="submit" class="btn btn-danger-outline btn-sm">Delete</button>
                                        </form>
                                    </div>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <form method="post" action="/api/books/<?= $e((string) $bookId) ?>/notes" class="book-ann-form mt-1">
                    <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                    <input type="hidden" name="return_to" value="/books/<?= $e((string) $bookId) ?>#annotations">
                    <h3 class="subsection-title">Add a Note</h3>
                    <div class="form-field">
                        <label for="new-note-title" class="sr-only">Note title (optional)</label>
                        <input type="text" id="new-note-title" name="title" maxlength="255" placeholder="Title (optional)">
                    </div>
                    <div class="form-field">
                        <label for="new-note-body" class="sr-only">Note body</label>
                        <textarea id="new-note-body" name="body" rows="3" required maxlength="12000" placeholder="Write thoughts, themes, or reading notes&hellip;"></textarea>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm">Save Note</button>
                </form>
            </div>

            <!-- Bookmarks Panel -->
            <div class="book-ann-panel" data-book-ann-panel="bookmarks" role="tabpanel" hidden>
                <?php if ($bookBookmarks === []): ?>
                    <p class="field-hint">No bookmarks saved yet. Tap the bookmark icon inside the reader to save your place.</p>
                <?php else: ?>
                    <div class="book-ann-list">
                        <?php foreach ($bookBookmarks as $bm): ?>
                            <?php
                            $bmId = (int) $bm['id'];
                            $jumpHref = '/books/' . $bookId . '/read?bookmark=' . $bmId
                                . (!empty($bm['book_file_id']) ? '&file=' . (int) $bm['book_file_id'] : '');
                            ?>
                            <article class="annotation-item annotation-bm-item">
                                <div class="annotation-bookmark-label">
                                    <?= Icons::svg('bookmark', 'icon icon-sm') ?>
                                    <strong><?= $e((string) $bm['label']) ?></strong>
                                    <?php if (!empty($bm['format'])): ?>
                                        <span class="format-badge"><?= $e(strtoupper((string) $bm['format'])) ?></span>
                                    <?php endif; ?>
                                </div>
                                <div class="annotation-item-foot">
                                    <span class="field-hint">
                                        <?php if (!empty($bm['location_label']) && $bm['location_label'] !== $bm['label']): ?>
                                            <?= $e((string) $bm['location_label']) ?> &middot;
                                        <?php endif; ?>
                                        <?= $e(substr((string) $bm['created_at'], 0, 10)) ?>
                                    </span>
                                    <div class="annotation-actions">
                                        <a href="<?= $e($jumpHref) ?>" class="btn btn-primary btn-sm">Jump</a>
                                        <button type="button"
                                                class="btn btn-ghost btn-sm"
                                                data-edit-bookmark
                                                data-book-id="<?= $e((string) $bookId) ?>"
                                                data-item-id="<?= $e((string) $bmId) ?>"
                                                data-label="<?= $e((string) $bm['label']) ?>"
                                                data-return-to="/books/<?= $e((string) $bookId) ?>#annotations">
                                            Rename
                                        </button>
                                        <form method="post" action="/api/books/<?= $e((string) $bookId) ?>/bookmarks/<?= $e((string) $bmId) ?>/delete" class="inline-form">
                                            <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                                            <input type="hidden" name="return_to" value="/books/<?= $e((string) $bookId) ?>#annotations">
                                            <button type="submit" class="btn btn-danger-outline btn-sm">Remove</button>
                                        </form>
                                    </div>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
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

<?php require dirname(__DIR__) . '/annotations/_edit_dialogs.php'; ?>
