<?php

use Mythos\Services\FileValidator;

/** @var list<array<string, mixed>> $books */
/** @var list<string> $seriesNames */
/** @var int $usedBytes */
/** @var int $maxBytes */
/** @var float $percentUsed */
/** @var int $maxUploadMb */
/** @var int $maxUploadBytes */
/** @var string $storageBackend */
/** @var bool $storageConfigured */
/** @var bool $storageIsLocal */
?>

<section class="library-header">
    <div>
        <h1 class="page-title">Manage Books</h1>
        <p class="page-subtitle">Upload ebooks &amp; comics directly to private storage, inspect metadata, and maintain your archive.</p>
    </div>
    <div class="library-toolbar mobile-hide">
        <a href="/library" class="btn btn-outline">&larr; Back to Bookshelf</a>
    </div>
</section>

<!-- Storage Usage Card -->
<section class="card storage-card" aria-label="Storage usage">
    <div class="storage-header">
        <div>
            <h2 class="section-title">Storage Capacity</h2>
            <p class="storage-meta">
                <strong><?= $e(FileValidator::formatBytes($usedBytes)) ?></strong> used of
                <strong><?= $e(FileValidator::formatBytes($maxBytes)) ?></strong> safety cap
                (<?= $e(number_format($percentUsed, 1)) ?>%)
            </p>
        </div>
        <span class="backend-pill <?= $storageConfigured ? ($storageIsLocal ? 'is-local' : 'is-r2') : 'is-error' ?>">
            <?= $e($storageConfigured ? $storageBackend : 'R2 Not Configured') ?>
        </span>
    </div>

    <progress class="storage-progress" value="<?= $e((string) $percentUsed) ?>" max="100">
        <?= $e(number_format($percentUsed, 1)) ?>%
    </progress>

    <?php if (!$storageConfigured): ?>
        <div class="alert alert-error mt-1">
            Cloudflare R2 credentials are missing. Set <code>R2_ENDPOINT</code>, <code>R2_BUCKET</code>,
            <code>R2_ACCESS_KEY_ID</code>, and <code>R2_SECRET_ACCESS_KEY</code> in your environment before uploading in production.
        </div>
    <?php elseif ($storageIsLocal): ?>
        <p class="field-hint mt-sm">
            Running in local development fallback mode (<code>storage/local/</code>). Configure R2 environment variables in <code>.env</code> anytime to test direct Cloudflare R2 uploads.
        </p>
    <?php endif; ?>
</section>

<!-- Direct-to-R2 Upload Studio -->
<section class="card upload-card"
         id="upload-studio"
         data-max-bytes="<?= $e((string) $maxUploadBytes) ?>"
         data-max-mb="<?= $e((string) $maxUploadMb) ?>"
         aria-label="Upload books">
    <div class="section-header-row">
        <div>
            <h2 class="section-title">Upload Books</h2>
            <p class="field-hint">
                Supported formats: <strong>EPUB, PDF, CBZ, CBR, MOBI, TXT</strong> &middot; Max <?= $e((string) $maxUploadMb) ?> MB per file.
                EPUB &amp; CBZ covers and metadata are extracted automatically.
            </p>
        </div>
    </div>

    <div class="upload-dropzone" id="upload-dropzone" tabindex="0" role="button" aria-label="Choose or drop book files to upload">
        <!-- Omit accept attribute so mobile OS file pickers (Android/iOS) don't grey out .cbz/.cbr/.mobi files with unknown MIME/UTI mappings; validated in uploader.js & UploadController -->
        <input type="file"
               id="book-file-input"
               class="sr-only"
               tabindex="-1"
               aria-hidden="true"
               multiple
               <?= !$storageConfigured ? 'disabled' : '' ?>>
        <div class="dropzone-icon" aria-hidden="true">&#8682;</div>
        <p class="dropzone-title">Drop book files here or click to browse</p>
        <p class="dropzone-sub">Select one book to customize metadata before upload, or select multiple files to batch upload.</p>
    </div>

    <!-- Optional quick metadata overrides (shown when a single file is queued) -->
    <div id="single-upload-overrides" class="upload-overrides" hidden>
        <h3 class="subsection-title">Optional Metadata Overrides</h3>
        <p class="field-hint">Leave blank to auto-extract from EPUB, CBZ, or MOBI metadata.</p>
        <div class="form-grid-2">
            <div class="form-field">
                <label for="upload-title">Title</label>
                <input type="text" id="upload-title" maxlength="500" placeholder="Auto-detect from book">
            </div>
            <div class="form-field">
                <label for="upload-authors">Author(s)</label>
                <input type="text" id="upload-authors" maxlength="400" placeholder="Comma-separated, e.g. Ursula K. Le Guin">
            </div>
            <div class="form-field">
                <label for="upload-series">Series</label>
                <input type="text" id="upload-series" list="series-suggestions" maxlength="255" placeholder="Optional series name">
            </div>
            <div class="form-field">
                <label for="upload-status">Reading Status</label>
                <select id="upload-status">
                    <option value="not_started">Not Started</option>
                    <option value="reading">Reading</option>
                    <option value="paused">Paused</option>
                    <option value="finished">Finished</option>
                    <option value="abandoned">Abandoned</option>
                </select>
            </div>
        </div>
        <datalist id="series-suggestions">
            <?php foreach ($seriesNames as $sName): ?>
                <option value="<?= $e($sName) ?>"></option>
            <?php endforeach; ?>
        </datalist>
    </div>

    <!-- Upload Queue & Live Progress -->
    <div id="upload-queue-wrap" class="upload-queue-wrap" hidden>
        <div id="upload-queue" class="upload-queue" aria-live="polite"></div>
        <div class="upload-actions">
            <button type="button" id="start-upload-btn" class="btn btn-primary" <?= !$storageConfigured ? 'disabled' : '' ?>>
                Start Upload
            </button>
            <button type="button" id="clear-queue-btn" class="btn btn-ghost">Clear</button>
        </div>
    </div>
</section>

<!-- Inventory Table -->
<section class="card table-card" aria-label="Library inventory">
    <div class="section-header-row card-pad-header">
        <h2 class="section-title">Library Inventory (<?= $e((string) count($books)) ?>)</h2>
    </div>

    <?php if ($books === []): ?>
        <div class="empty-inline">
            <p class="text-secondary">No books in your library yet. Use the upload box above to add your first book.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="book-table">
                <thead>
                    <tr>
                        <th>Book</th>
                        <th>Formats</th>
                        <th>Status</th>
                        <th>Size</th>
                        <th>Added</th>
                        <th class="col-actions">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($books as $book): ?>
                        <?php
                        $authorStr = $book['authors'] !== [] ? implode(', ', $book['authors']) : 'Unknown Author';
                        $status = (string) ($book['reading_status'] ?? 'not_started');
                        $addedDate = substr((string) ($book['created_at'] ?? ''), 0, 10);
                        ?>
                        <tr>
                            <td>
                                <a href="/books/<?= $e((string) $book['id']) ?>" class="table-book-link">
                                    <span class="table-thumb">
                                        <?php if (!empty($book['cover_storage_key'])): ?>
                                            <img src="/books/<?= $e((string) $book['id']) ?>/cover" alt="" loading="lazy">
                                        <?php else: ?>
                                            <span class="table-thumb-fallback" aria-hidden="true">
                                                <?= $e(strtoupper(mb_substr((string) $book['title'], 0, 1, 'UTF-8'))) ?>
                                            </span>
                                        <?php endif; ?>
                                    </span>
                                    <span class="table-book-meta">
                                        <span class="table-book-title"><?= $e((string) $book['title']) ?></span>
                                        <span class="table-book-sub"><?= $e($authorStr) ?></span>
                                    </span>
                                </a>
                            </td>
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
                            <td class="text-muted"><?= $e($addedDate) ?></td>
                            <td class="col-actions">
                                <a href="/books/<?= $e((string) $book['id']) ?>" class="btn btn-ghost btn-sm">View</a>
                                <a href="/books/<?= $e((string) $book['id']) ?>/edit" class="btn btn-outline btn-sm">Edit</a>
                                <button type="button"
                                        class="btn btn-danger-outline btn-sm"
                                        data-delete-book-id="<?= $e((string) $book['id']) ?>"
                                        data-delete-book-title="<?= $e((string) $book['title']) ?>"
                                        data-delete-return="/manage">
                                    Delete
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<!-- Reusable Safe Delete Confirmation Dialog -->
<dialog id="delete-book-dialog" class="confirm-dialog" aria-labelledby="delete-dialog-title">
    <form method="post" action="" id="delete-book-form" class="dialog-inner">
        <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
        <input type="hidden" name="return_to" id="delete-return-to" value="/manage">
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
