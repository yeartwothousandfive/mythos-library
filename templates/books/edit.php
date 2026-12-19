<?php

use Mythos\Services\FileValidator;

/** @var array<string, mixed> $book */
/** @var list<string> $authorNames */
/** @var list<string> $seriesNames */
/** @var list<string> $genreNames */
/** @var list<string> $tagNames */
/** @var list<array<string, mixed>> $allCollections */
/** @var bool $storageConfigured */

$authorNames = $authorNames ?? [];
$allCollections = $allCollections ?? [];
$assignedCollectionIds = array_map(static fn (array $c): int => (int) $c['id'], $book['collections'] ?? []);

$bookId = (int) $book['id'];
$authorsStr = implode(', ', $book['authors'] ?? []);
$translatorsStr = implode(', ', $book['translators'] ?? []);
$genresStr = implode(', ', $book['genres'] ?? []);
$tagsStr = implode(', ', $book['tags'] ?? []);
$status = (string) ($book['reading_status'] ?? 'not_started');
$rating = $book['personal_rating'] !== null ? (int) $book['personal_rating'] : null;
$volStr = $book['series_volume'] !== null
    ? rtrim(rtrim(number_format((float) $book['series_volume'], 2, '.', ''), '0'), '.')
    : '';
?>

<nav class="breadcrumb" aria-label="Breadcrumb">
    <a href="/library">Bookshelf</a>
    <span aria-hidden="true">/</span>
    <a href="/books/<?= $e((string) $bookId) ?>"><?= $e((string) $book['title']) ?></a>
    <span aria-hidden="true">/</span>
    <span>Edit</span>
</nav>

<section class="library-header">
    <div>
        <h1 class="page-title">Edit Book Details</h1>
        <p class="page-subtitle">Refine metadata, reading status, genres, tags, or replace the cover image.</p>
    </div>
    <div class="library-toolbar mobile-hide">
        <a href="/books/<?= $e((string) $bookId) ?>" class="btn btn-outline">Cancel</a>
    </div>
</section>

<!-- Online Metadata & Cover Lookup (Open Library & Google Books) -->
<section class="card metadata-lookup-card" id="metadata-lookup-studio" aria-label="Online metadata lookup">
    <div class="metadata-lookup-head">
        <div>
            <h2 class="section-title">Lookup Metadata Online</h2>
            <p class="field-hint">Search Google Books &amp; Open Library by ISBN, title, or author to autofill missing descriptions, details, and cover art.</p>
        </div>
    </div>
    <div class="metadata-lookup-bar">
        <label for="metadata-lookup-query" class="sr-only">Search ISBN, title, or author</label>
        <input type="search"
               id="metadata-lookup-query"
               class="search-input"
               placeholder="Enter ISBN, title, or author…"
               value="<?= $e(!empty($book['isbn']) ? (string) $book['isbn'] : trim((string) $book['title'] . ($authorsStr !== '' ? ' ' . explode(',', $authorsStr)[0] : ''))) ?>">
        <label for="metadata-lookup-provider" class="sr-only">Metadata provider</label>
        <select id="metadata-lookup-provider" class="shelf-select">
            <option value="all">All Sources</option>
            <option value="google">Google Books</option>
            <option value="openlibrary">Open Library</option>
        </select>
        <button type="button" id="metadata-lookup-btn" class="btn btn-primary btn-sm">Search Online</button>
    </div>
    <div id="metadata-lookup-status" class="field-hint mt-sm" role="status" aria-live="polite" hidden></div>
    <div id="metadata-lookup-results" class="metadata-results-grid" hidden></div>
</section>

<form method="post"
      action="/books/<?= $e((string) $bookId) ?>/edit"
      enctype="multipart/form-data"
      class="edit-layout">
    <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
    <input type="hidden" name="remote_cover_url" id="field-remote-cover-url" value="">

    <!-- Left: Metadata Fields -->
    <div class="card edit-form-card">
        <div class="form-field">
            <label for="field-title">Title <span class="req">*</span></label>
            <input type="text" id="field-title" name="title" required maxlength="500"
                   value="<?= $e((string) $book['title']) ?>">
        </div>

        <div class="form-field">
            <label for="field-subtitle">Subtitle</label>
            <input type="text" id="field-subtitle" name="subtitle" maxlength="500"
                   value="<?= $e((string) ($book['subtitle'] ?? '')) ?>">
        </div>

        <div class="form-grid-2">
            <div class="form-field">
                <label for="field-authors">Author(s)</label>
                <input type="text" id="field-authors" name="authors" list="edit-author-list" maxlength="500"
                       placeholder="Comma-separated"
                       value="<?= $e($authorsStr) ?>">
                <datalist id="edit-author-list">
                    <?php foreach ($authorNames as $aName): ?>
                        <option value="<?= $e($aName) ?>"></option>
                    <?php endforeach; ?>
                </datalist>
            </div>

            <div class="form-field">
                <label for="field-translators">Translator(s)</label>
                <input type="text" id="field-translators" name="translators" list="edit-author-list" maxlength="500"
                       placeholder="Comma-separated"
                       value="<?= $e($translatorsStr) ?>">
            </div>
        </div>

        <div class="form-grid-2">
            <div class="form-field">
                <label for="field-series">Series</label>
                <input type="text" id="field-series" name="series_name" list="edit-series-list" maxlength="255"
                       value="<?= $e((string) ($book['series_name'] ?? '')) ?>">
                <datalist id="edit-series-list">
                    <?php foreach ($seriesNames as $sName): ?>
                        <option value="<?= $e($sName) ?>"></option>
                    <?php endforeach; ?>
                </datalist>
            </div>

            <div class="form-field">
                <label for="field-volume">Volume / Book Number</label>
                <input type="number" id="field-volume" name="series_volume" step="0.01" min="0" max="99999"
                       placeholder="e.g. 1 or 2.5"
                       value="<?= $e($volStr) ?>">
            </div>
        </div>

        <div class="form-grid-3">
            <div class="form-field">
                <label for="field-status">Reading Status</label>
                <select id="field-status" name="reading_status">
                    <?php foreach (FileValidator::READING_STATUSES as $st): ?>
                        <option value="<?= $e($st) ?>" <?= $status === $st ? 'selected' : '' ?>>
                            <?= $e(FileValidator::readingStatusLabel($st)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-field">
                <label id="field-rating-label">Personal Rating</label>
                <?php
                $currentRating = $rating ?? 0;
                $ratingLabels = [
                    0 => 'Unrated — slide or tap',
                    1 => '1 / 5 · Didn’t like it',
                    2 => '2 / 5 · It was okay',
                    3 => '3 / 5 · Liked it',
                    4 => '4 / 5 · Really liked it',
                    5 => '5 / 5 · Masterpiece',
                ];
                ?>
                <div class="star-rating-widget star-rating-widget--form"
                     data-star-slider
                     data-rating-value="<?= $e((string) $currentRating) ?>"
                     data-empty-label="Unrated — slide or tap">
                    <input type="hidden" id="field-rating" name="personal_rating" value="<?= $currentRating > 0 ? $e((string) $currentRating) : '' ?>" data-rating-input>

                    <div class="star-rating-controls">
                        <div class="star-slider-track"
                             data-star-track
                             role="slider"
                             tabindex="0"
                             aria-labelledby="field-rating-label"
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
                    </div>

                    <span class="star-rating-caption<?= $currentRating > 0 ? ' is-rated' : '' ?>" data-rating-caption aria-live="polite">
                        <?= $e($ratingLabels[$currentRating] ?? $ratingLabels[0]) ?>
                    </span>
                </div>
                <noscript>
                    <select name="personal_rating">
                        <option value="">Unrated</option>
                        <?php for ($r = 5; $r >= 1; $r--): ?>
                            <option value="<?= $r ?>" <?= $rating === $r ? 'selected' : '' ?>>
                                <?= $r ?> / 5 Stars
                            </option>
                        <?php endfor; ?>
                    </select>
                </noscript>
            </div>

            <div class="form-field form-checkbox-align">
                <label class="checkbox-label">
                    <input type="checkbox" name="is_favorite" value="1" <?= !empty($book['is_favorite']) ? 'checked' : '' ?>>
                    <span>Mark as Favorite</span>
                </label>
            </div>
        </div>

        <div class="form-grid-2">
            <div class="form-field">
                <label for="field-publisher">Publisher</label>
                <input type="text" id="field-publisher" name="publisher" maxlength="255"
                       value="<?= $e((string) ($book['publisher'] ?? '')) ?>">
            </div>

            <div class="form-field">
                <label for="field-pubdate">Publication Date</label>
                <input type="text" id="field-pubdate" name="publication_date" maxlength="32"
                       placeholder="e.g. 2024 or 1965-08-01"
                       value="<?= $e((string) ($book['publication_date'] ?? '')) ?>">
            </div>

            <div class="form-field">
                <label for="field-language">Language</label>
                <input type="text" id="field-language" name="language" maxlength="32"
                       placeholder="e.g. en, ja, fr"
                       value="<?= $e((string) ($book['language'] ?? '')) ?>">
            </div>

            <div class="form-field">
                <label for="field-isbn">ISBN</label>
                <input type="text" id="field-isbn" name="isbn" maxlength="32"
                       value="<?= $e((string) ($book['isbn'] ?? '')) ?>">
            </div>
        </div>

        <div class="form-grid-2">
            <div class="form-field">
                <label for="field-genres">Genres</label>
                <input type="text" id="field-genres" name="genres" list="edit-genre-list" maxlength="500"
                       placeholder="Comma-separated, e.g. Fantasy, Sci-Fi"
                       value="<?= $e($genresStr) ?>">
                <datalist id="edit-genre-list">
                    <?php foreach ($genreNames as $gName): ?>
                        <option value="<?= $e($gName) ?>"></option>
                    <?php endforeach; ?>
                </datalist>
            </div>

            <div class="form-field">
                <label for="field-tags">Tags</label>
                <input type="text" id="field-tags" name="tags" list="edit-tag-list" maxlength="500"
                       placeholder="Comma-separated, e.g. classics, comfort-read"
                       value="<?= $e($tagsStr) ?>">
                <datalist id="edit-tag-list">
                    <?php foreach ($tagNames as $tName): ?>
                        <option value="<?= $e($tName) ?>"></option>
                    <?php endforeach; ?>
                </datalist>
            </div>
        </div>

        <?php if ($allCollections !== []): ?>
            <div class="form-field">
                <label>Collections</label>
                <input type="hidden" name="collections_submitted" value="1">
                <div class="edit-collections-grid">
                    <?php foreach ($allCollections as $col): ?>
                        <?php $cid = (int) $col['id']; ?>
                        <label class="checkbox-pill">
                            <input type="checkbox"
                                   name="collection_ids[]"
                                   value="<?= $e((string) $cid) ?>"
                                   <?= in_array($cid, $assignedCollectionIds, true) ? 'checked' : '' ?>>
                            <span><?= $e((string) $col['name']) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <div class="form-field">
            <label for="field-description">Description / Synopsis</label>
            <textarea id="field-description" name="description" rows="6" maxlength="20000"><?= $e((string) ($book['description'] ?? '')) ?></textarea>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary">Save Changes</button>
            <a href="/books/<?= $e((string) $bookId) ?>" class="btn btn-ghost">Cancel</a>
        </div>
    </div>

    <!-- Right: Cover Image Manager -->
    <aside class="card edit-cover-card">
        <h2 class="section-title">Book Cover</h2>
        <div class="edit-cover-preview" id="cover-preview-box">
            <?php if (!empty($book['cover_storage_key'])): ?>
                <img src="/books/<?= $e((string) $bookId) ?>/cover"
                     alt="Current cover"
                     id="cover-preview-img"
                     class="book-detail-cover-img">
            <?php else: ?>
                <div class="book-cover-placeholder book-cover-placeholder-md" id="cover-preview-placeholder">
                    <span class="placeholder-spine" aria-hidden="true"></span>
                    <span class="placeholder-title"><?= $e((string) $book['title']) ?></span>
                </div>
                <img src="" alt="New cover preview" id="cover-preview-img" class="book-detail-cover-img" hidden>
            <?php endif; ?>
        </div>

        <div class="form-field mt-1">
            <label for="field-cover-image">Upload Custom Cover</label>
            <input type="file"
                   id="field-cover-image"
                   name="cover_image"
                   accept="image/jpeg,image/png,image/webp,image/gif"
                   class="file-input-block"
                   <?= !$storageConfigured ? 'disabled' : '' ?>>
            <p class="field-hint">JPEG, PNG, WebP, or GIF &middot; Max 5 MB.</p>
            <p class="field-hint is-info" id="remote-cover-badge" hidden>
                Online cover selected — click <strong>Save Changes</strong> to apply.
                <button type="button" id="clear-remote-cover-btn" class="btn-link-inline">Undo</button>
            </p>
        </div>

        <?php if (!empty($book['cover_storage_key'])): ?>
            <label class="checkbox-label mt-sm">
                <input type="checkbox" name="remove_cover" value="1">
                <span>Remove existing cover image</span>
            </label>
        <?php endif; ?>
    </aside>
</form>
