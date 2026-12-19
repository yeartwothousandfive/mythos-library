<?php

use Mythos\Core\Icons;
use Mythos\Services\FileValidator;

/** @var array<string, mixed> $shelf */
/** @var list<array<string, mixed>> $books */
/** @var array<string, list<array<string, mixed>>> $facets */
/** @var list<string> $rulePills */
/** @var string $currentSort */
/** @var array<string, string> $sortOptions */
/** @var array<int, float> $progressByBook */

$sid = (int) $shelf['id'];
$rules = $shelf['rules'] ?? [];
$facets = $facets ?? ['authors' => [], 'series' => [], 'genres' => [], 'tags' => [], 'collections' => [], 'formats' => [], 'languages' => []];
$progressByBook = $progressByBook ?? [];
?>

<nav class="breadcrumb" aria-label="Breadcrumb">
    <a href="/smart-shelves">Smart Shelves</a>
    <span aria-hidden="true">/</span>
    <span><?= $e((string) $shelf['name']) ?></span>
</nav>

<section class="library-header">
    <div>
        <h1 class="page-title"><?= $e((string) $shelf['name']) ?></h1>
        <p class="page-subtitle">
            <?= !empty($shelf['description']) ? $e((string) $shelf['description']) . ' · ' : '' ?>
            <?= $e((string) count($books)) ?> matching book<?= count($books) === 1 ? '' : 's' ?>
        </p>
        <?php if ($rulePills !== []): ?>
            <div class="smart-rule-pills mt-sm">
                <?php foreach ($rulePills as $pill): ?>
                    <span class="smart-rule-pill"><?= $e((string) $pill) ?></span>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <div class="library-toolbar">
        <button type="button" class="btn btn-outline btn-sm" data-open-dialog="edit-smart-shelf-dialog">
            Edit Rules
        </button>
        <button type="button"
                class="btn btn-danger-outline btn-sm"
                data-delete-entity="smart shelf"
                data-action="/smart-shelves/<?= $e((string) $sid) ?>/delete"
                data-name="<?= $e((string) $shelf['name']) ?>"
                data-note="Your books will stay safely in your library.">
            Delete
        </button>
    </div>
</section>

<?php if ($books === []): ?>
    <section class="empty-shelf-card">
        <div class="empty-shelf-icon" aria-hidden="true"><?= Icons::svg('sparkles', 'icon icon-lg') ?></div>
        <h2 class="empty-shelf-title">No books match these rules yet</h2>
        <p class="empty-shelf-text">
            Whenever you upload or update a book that matches this shelf&rsquo;s rules, it will appear here automatically.
        </p>
        <div class="empty-shelf-actions">
            <button type="button" class="btn btn-outline" data-open-dialog="edit-smart-shelf-dialog">Adjust Rules</button>
            <a href="/library" class="btn btn-primary">Browse Bookshelf</a>
        </div>
    </section>
<?php else: ?>
    <section class="book-grid" aria-label="Smart shelf books">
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
                        <?php if (!empty($book['series_name'])): ?>
                            <p class="book-card-series">
                                <?= $e((string) $book['series_name']) ?>
                                <?php if ($book['series_volume'] !== null): ?>
                                    #<?= $e(rtrim(rtrim(number_format((float) $book['series_volume'], 2, '.', ''), '0'), '.')) ?>
                                <?php endif; ?>
                            </p>
                        <?php endif; ?>
                        <h2 class="book-card-title" title="<?= $e((string) $book['title']) ?>">
                            <?= $e((string) $book['title']) ?>
                        </h2>
                        <p class="book-card-author"><?= $e($authorStr) ?></p>

                        <div class="book-card-footer">
                            <span class="status-pill status-<?= $e($status) ?>">
                                <?= $e(FileValidator::readingStatusLabel($status)) ?>
                            </span>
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

<!-- Edit Smart Shelf Rules Dialog -->
<dialog id="edit-smart-shelf-dialog" class="confirm-dialog confirm-dialog-wide" aria-labelledby="edit-smart-title">
    <form method="post" action="/smart-shelves/<?= $e((string) $sid) ?>/edit" class="dialog-inner">
        <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
        <h2 id="edit-smart-title" class="dialog-title">Edit Smart Shelf Rules</h2>

        <div class="form-grid-2">
            <div class="form-field">
                <label for="edit-smart-name">Shelf Name <span class="req">*</span></label>
                <input type="text" id="edit-smart-name" name="name" required maxlength="180" value="<?= $e((string) $shelf['name']) ?>">
            </div>
            <div class="form-field">
                <label for="edit-smart-sort">Default Sort</label>
                <select id="edit-smart-sort" name="sort_order">
                    <?php foreach ($sortOptions as $sk => $sl): ?>
                        <option value="<?= $e($sk) ?>" <?= ($shelf['sort_order'] ?? '') === $sk ? 'selected' : '' ?>><?= $e($sl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="form-field">
            <label for="edit-smart-desc">Description</label>
            <input type="text" id="edit-smart-desc" name="description" maxlength="500" value="<?= $e((string) ($shelf['description'] ?? '')) ?>">
        </div>

        <div class="form-grid-2">
            <div class="form-field">
                <label for="edit-rule-q">Keyword Match</label>
                <input type="text" id="edit-rule-q" name="rule_q" maxlength="200" value="<?= $e((string) ($rules['q'] ?? '')) ?>">
            </div>

            <div class="form-field">
                <label for="edit-rule-status">Reading Status</label>
                <select id="edit-rule-status" name="rule_status">
                    <option value="">Any status</option>
                    <?php foreach (FileValidator::READING_STATUSES as $st): ?>
                        <option value="<?= $e($st) ?>" <?= ($rules['status'] ?? '') === $st ? 'selected' : '' ?>>
                            <?= $e(FileValidator::readingStatusLabel($st)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-field">
                <label for="edit-rule-format">Format</label>
                <select id="edit-rule-format" name="rule_format">
                    <option value="">Any format</option>
                    <?php foreach (array_keys(FileValidator::FORMAT_MIME_MAP) as $fmt): ?>
                        <option value="<?= $e($fmt) ?>" <?= ($rules['format'] ?? '') === $fmt ? 'selected' : '' ?>>
                            <?= $e(strtoupper($fmt)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-field">
                <label for="edit-rule-rating">Personal Rating</label>
                <select id="edit-rule-rating" name="rule_rating">
                    <option value="">Any rating</option>
                    <option value="5" <?= ($rules['rating'] ?? '') === '5' ? 'selected' : '' ?>>5 Stars</option>
                    <option value="4" <?= ($rules['rating'] ?? '') === '4' ? 'selected' : '' ?>>4+ Stars</option>
                    <option value="3" <?= ($rules['rating'] ?? '') === '3' ? 'selected' : '' ?>>3+ Stars</option>
                    <option value="2" <?= ($rules['rating'] ?? '') === '2' ? 'selected' : '' ?>>2+ Stars</option>
                    <option value="1" <?= ($rules['rating'] ?? '') === '1' ? 'selected' : '' ?>>1+ Stars</option>
                    <option value="unrated" <?= ($rules['rating'] ?? '') === 'unrated' ? 'selected' : '' ?>>Unrated</option>
                </select>
            </div>

            <?php if ($facets['genres'] !== []): ?>
                <div class="form-field">
                    <label for="edit-rule-genre">Genre</label>
                    <select id="edit-rule-genre" name="rule_genre">
                        <option value="">Any genre</option>
                        <?php foreach ($facets['genres'] as $gen): ?>
                            <option value="<?= $e((string) $gen['id']) ?>" <?= ($rules['genre'] ?? null) === (int) $gen['id'] ? 'selected' : '' ?>>
                                <?= $e((string) $gen['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>

            <?php if ($facets['tags'] !== []): ?>
                <div class="form-field">
                    <label for="edit-rule-tag">Tag</label>
                    <select id="edit-rule-tag" name="rule_tag">
                        <option value="">Any tag</option>
                        <?php foreach ($facets['tags'] as $tg): ?>
                            <option value="<?= $e((string) $tg['id']) ?>" <?= ($rules['tag'] ?? null) === (int) $tg['id'] ? 'selected' : '' ?>>
                                #<?= $e((string) $tg['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>

            <?php if ($facets['authors'] !== []): ?>
                <div class="form-field">
                    <label for="edit-rule-author">Author</label>
                    <select id="edit-rule-author" name="rule_author">
                        <option value="">Any author</option>
                        <?php foreach ($facets['authors'] as $auth): ?>
                            <option value="<?= $e((string) $auth['id']) ?>" <?= ($rules['author'] ?? null) === (int) $auth['id'] ? 'selected' : '' ?>>
                                <?= $e((string) $auth['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>

            <?php if ($facets['series'] !== []): ?>
                <div class="form-field">
                    <label for="edit-rule-series">Series</label>
                    <select id="edit-rule-series" name="rule_series">
                        <option value="">Any series</option>
                        <?php foreach ($facets['series'] as $ser): ?>
                            <option value="<?= $e((string) $ser['id']) ?>" <?= ($rules['series'] ?? null) === (int) $ser['id'] ? 'selected' : '' ?>>
                                <?= $e((string) $ser['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>

            <?php if ($facets['collections'] !== []): ?>
                <div class="form-field">
                    <label for="edit-rule-collection">Collection</label>
                    <select id="edit-rule-collection" name="rule_collection">
                        <option value="">Any collection</option>
                        <?php foreach ($facets['collections'] as $col): ?>
                            <option value="<?= $e((string) $col['id']) ?>" <?= ($rules['collection'] ?? null) === (int) $col['id'] ? 'selected' : '' ?>>
                                <?= $e((string) $col['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>

            <?php if ($facets['languages'] !== []): ?>
                <div class="form-field">
                    <label for="edit-rule-language">Language</label>
                    <select id="edit-rule-language" name="rule_language">
                        <option value="">Any language</option>
                        <?php foreach ($facets['languages'] as $lang): ?>
                            <option value="<?= $e((string) $lang['language']) ?>" <?= strcasecmp((string) ($rules['language'] ?? ''), (string) $lang['language']) === 0 ? 'selected' : '' ?>>
                                <?= $e((string) $lang['language']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
        </div>

        <label class="checkbox-label mt-sm">
            <input type="checkbox" name="rule_favorite" value="1" <?= !empty($rules['favorite']) ? 'checked' : '' ?>>
            <span>Favorites only</span>
        </label>

        <div class="dialog-actions mt-1">
            <button type="button" class="btn btn-outline" data-dialog-close>Cancel</button>
            <button type="submit" class="btn btn-primary">Save Rules</button>
        </div>
    </form>
</dialog>

<!-- Delete Dialog -->
<dialog id="delete-entity-dialog" class="confirm-dialog" aria-labelledby="delete-entity-title">
    <form method="post" action="" id="delete-entity-form" class="dialog-inner">
        <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
        <h2 id="delete-entity-title" class="dialog-title">Delete Smart Shelf?</h2>
        <p class="dialog-text">
            Remove <strong id="delete-entity-name">this smart shelf</strong>?
            <span id="delete-entity-note">Your books will stay safely in your library.</span>
        </p>
        <div class="dialog-actions">
            <button type="button" class="btn btn-outline" data-dialog-close>Cancel</button>
            <button type="submit" class="btn btn-danger">Delete</button>
        </div>
    </form>
</dialog>
