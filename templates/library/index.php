<?php

use Mythos\Core\Icons;
use Mythos\Services\FileValidator;

/** @var list<array<string, mixed>> $books */
/** @var int $bookCount */
/** @var int $totalBookCount */
/** @var string $viewMode */
/** @var string $currentSort */
/** @var array<string, string> $sortOptions */
/** @var array<string, mixed> $filters */
/** @var bool $hasActiveFilters */
/** @var list<array{label: string, removeUrl: string}> $activeFilterChips */
/** @var int $advancedFilterCount */
/** @var array<string, list<array<string, mixed>>> $facets */
/** @var string $currentQueryString */
/** @var array<int, float> $progressByBook */
/** @var list<array<string, mixed>> $continueReading */

$totalBookCount = $totalBookCount ?? $bookCount;
$sortOptions = $sortOptions ?? [];
$filters = $filters ?? [
    'q' => '', 'status' => '', 'format' => '', 'favorite' => false, 'rating' => '',
    'author' => null, 'series' => null, 'genre' => null, 'tag' => null, 'collection' => null, 'language' => '',
];
$hasActiveFilters = $hasActiveFilters ?? false;
$activeFilterChips = $activeFilterChips ?? [];
$advancedFilterCount = $advancedFilterCount ?? 0;
$facets = $facets ?? ['authors' => [], 'series' => [], 'genres' => [], 'tags' => [], 'collections' => [], 'formats' => [], 'languages' => []];
$currentQueryString = $currentQueryString ?? '';
$returnToUrl = '/library' . ($currentQueryString !== '' ? '?' . $currentQueryString : '');
$progressByBook = $progressByBook ?? [];
$continueReading = $continueReading ?? [];

$quickUrl = static function (array $override) use ($filters, $currentSort): string {
    $params = [];
    if ($filters['q'] !== '') {
        $params['q'] = $filters['q'];
    }
    if ($currentSort !== 'date_added_desc') {
        $params['sort'] = $currentSort;
    }
    foreach ($override as $k => $v) {
        if ($v === null || $v === '' || $v === false) {
            unset($params[$k]);
        } else {
            $params[$k] = $v === true ? '1' : (string) $v;
        }
    }
    $qs = http_build_query($params);
    return '/library' . ($qs !== '' ? '?' . $qs : '');
};
?>

<section class="library-header">
    <div>
        <h1 class="page-title">Your Bookshelf</h1>
        <p class="page-subtitle">
            <?php if ($totalBookCount === 0): ?>
                Your private shelves are quiet and ready.
            <?php elseif ($hasActiveFilters): ?>
                Showing <?= $e((string) $bookCount) ?> of <?= $e((string) $totalBookCount) ?> book<?= $totalBookCount === 1 ? '' : 's' ?>.
            <?php else: ?>
                <?= $e((string) $totalBookCount) ?> book<?= $totalBookCount === 1 ? '' : 's' ?> in your archive.
            <?php endif; ?>
        </p>
    </div>

    <div class="library-toolbar">
        <?php if ($totalBookCount > 0): ?>
            <form method="post" action="/library/preferences" class="view-toggle-group" aria-label="Shelf layout">
                <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                <input type="hidden" name="return_to" value="<?= $e($returnToUrl) ?>">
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

<?php if ($totalBookCount > 0): ?>
    <section class="shelf-controls" aria-label="Search, filter, and sort books">
        <form method="get" action="/library" class="shelf-search-form" id="library-filter-form">
            <div class="shelf-bar-row">
                <div class="search-field-wrap" id="quick-search-wrap">
                    <span class="search-field-icon" aria-hidden="true"><?= Icons::svg('search', 'icon icon-sm') ?></span>
                    <label for="shelf-search-input" class="sr-only">Search library</label>
                    <input type="search"
                           id="shelf-search-input"
                           name="q"
                           class="search-input"
                           value="<?= $e((string) $filters['q']) ?>"
                           placeholder="Search title, author, series, tag, ISBN…"
                           autocomplete="off"
                           aria-autocomplete="list"
                           aria-controls="quick-search-menu"
                           aria-expanded="false">
                    <?php if ($filters['q'] !== ''): ?>
                        <a href="<?= $e($quickUrl(['q' => null])) ?>" class="search-clear-btn" aria-label="Clear search">
                            <?= Icons::svg('x', 'icon icon-xs') ?>
                        </a>
                    <?php endif; ?>
                    <div id="quick-search-menu" class="quick-search-menu" role="listbox" hidden></div>
                </div>

                <div class="shelf-bar-actions">
                    <div class="sort-select-wrap">
                        <label for="shelf-sort-select" class="sr-only">Sort books</label>
                        <select id="shelf-sort-select" name="sort" class="shelf-select" data-auto-submit>
                            <?php foreach ($sortOptions as $sortKey => $sortLabel): ?>
                                <option value="<?= $e($sortKey) ?>" <?= $currentSort === $sortKey ? 'selected' : '' ?>>
                                    Sort: <?= $e($sortLabel) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <button type="button"
                            id="filter-panel-toggle"
                            class="btn btn-outline btn-sm filter-toggle-btn<?= $advancedFilterCount > 0 ? ' is-active' : '' ?>"
                            aria-expanded="<?= $advancedFilterCount > 0 ? 'true' : 'false' ?>"
                            aria-controls="library-filter-panel">
                        <?= Icons::svg('sliders', 'icon icon-sm') ?>
                        <span>Filters</span>
                        <?php if ($advancedFilterCount > 0): ?>
                            <span class="filter-count-badge"><?= $e((string) $advancedFilterCount) ?></span>
                        <?php endif; ?>
                    </button>

                    <button type="submit" class="btn btn-primary btn-sm shelf-submit-btn">Search</button>
                </div>
            </div>

            <!-- Quick 1-tap shelf filters -->
            <div class="quick-filter-rail" role="navigation" aria-label="Quick filters">
                <a href="<?= $e($quickUrl(['status' => null, 'favorite' => null])) ?>"
                   class="quick-pill<?= !$hasActiveFilters ? ' is-active' : '' ?>">All</a>
                <a href="<?= $e($quickUrl(['status' => 'reading', 'favorite' => null])) ?>"
                   class="quick-pill<?= $filters['status'] === 'reading' && !$filters['favorite'] ? ' is-active' : '' ?>">Reading</a>
                <a href="<?= $e($quickUrl(['favorite' => true, 'status' => null])) ?>"
                   class="quick-pill<?= $filters['favorite'] && $filters['status'] === '' ? ' is-active' : '' ?>">&#9733; Favorites</a>
                <a href="<?= $e($quickUrl(['status' => 'finished', 'favorite' => null])) ?>"
                   class="quick-pill<?= $filters['status'] === 'finished' && !$filters['favorite'] ? ' is-active' : '' ?>">Finished</a>
                <a href="<?= $e($quickUrl(['status' => 'not_started', 'favorite' => null])) ?>"
                   class="quick-pill<?= $filters['status'] === 'not_started' && !$filters['favorite'] ? ' is-active' : '' ?>">Not Started</a>
                <a href="<?= $e($quickUrl(['status' => 'paused', 'favorite' => null])) ?>"
                   class="quick-pill<?= $filters['status'] === 'paused' && !$filters['favorite'] ? ' is-active' : '' ?>">Paused</a>
            </div>

            <!-- Expandable multi-facet filter panel -->
            <div id="library-filter-panel" class="filter-panel"<?= $advancedFilterCount === 0 ? ' hidden' : '' ?>>
                <div class="filter-grid">
                    <div class="filter-field">
                        <label for="filter-status">Reading Status</label>
                        <select id="filter-status" name="status" class="shelf-select">
                            <option value="">Any status</option>
                            <?php foreach (FileValidator::READING_STATUSES as $st): ?>
                                <option value="<?= $e($st) ?>" <?= $filters['status'] === $st ? 'selected' : '' ?>>
                                    <?= $e(FileValidator::readingStatusLabel($st)) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="filter-field">
                        <label for="filter-format">File Format</label>
                        <select id="filter-format" name="format" class="shelf-select">
                            <option value="">Any format</option>
                            <?php foreach (array_keys(FileValidator::FORMAT_MIME_MAP) as $fmt): ?>
                                <option value="<?= $e($fmt) ?>" <?= $filters['format'] === $fmt ? 'selected' : '' ?>>
                                    <?= $e(strtoupper($fmt)) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="filter-field">
                        <label for="filter-rating">Personal Rating</label>
                        <select id="filter-rating" name="rating" class="shelf-select">
                            <option value="">Any rating</option>
                            <option value="5" <?= $filters['rating'] === '5' ? 'selected' : '' ?>>5 Stars</option>
                            <option value="4" <?= $filters['rating'] === '4' ? 'selected' : '' ?>>4+ Stars</option>
                            <option value="3" <?= $filters['rating'] === '3' ? 'selected' : '' ?>>3+ Stars</option>
                            <option value="2" <?= $filters['rating'] === '2' ? 'selected' : '' ?>>2+ Stars</option>
                            <option value="1" <?= $filters['rating'] === '1' ? 'selected' : '' ?>>1+ Stars</option>
                            <option value="unrated" <?= $filters['rating'] === 'unrated' ? 'selected' : '' ?>>Unrated</option>
                        </select>
                    </div>

                    <?php if ($facets['collections'] !== []): ?>
                        <div class="filter-field">
                            <label for="filter-collection">Collection</label>
                            <select id="filter-collection" name="collection" class="shelf-select">
                                <option value="">Any collection</option>
                                <?php foreach ($facets['collections'] as $col): ?>
                                    <option value="<?= $e((string) $col['id']) ?>" <?= $filters['collection'] === (int) $col['id'] ? 'selected' : '' ?>>
                                        <?= $e((string) $col['name']) ?> (<?= $e((string) $col['book_count']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>

                    <?php if ($facets['series'] !== []): ?>
                        <div class="filter-field">
                            <label for="filter-series">Series</label>
                            <select id="filter-series" name="series" class="shelf-select">
                                <option value="">Any series</option>
                                <?php foreach ($facets['series'] as $ser): ?>
                                    <option value="<?= $e((string) $ser['id']) ?>" <?= $filters['series'] === (int) $ser['id'] ? 'selected' : '' ?>>
                                        <?= $e((string) $ser['name']) ?> (<?= $e((string) $ser['book_count']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>

                    <?php if ($facets['authors'] !== []): ?>
                        <div class="filter-field">
                            <label for="filter-author">Author</label>
                            <select id="filter-author" name="author" class="shelf-select">
                                <option value="">Any author</option>
                                <?php foreach ($facets['authors'] as $auth): ?>
                                    <option value="<?= $e((string) $auth['id']) ?>" <?= $filters['author'] === (int) $auth['id'] ? 'selected' : '' ?>>
                                        <?= $e((string) $auth['name']) ?> (<?= $e((string) $auth['book_count']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>

                    <?php if ($facets['genres'] !== []): ?>
                        <div class="filter-field">
                            <label for="filter-genre">Genre</label>
                            <select id="filter-genre" name="genre" class="shelf-select">
                                <option value="">Any genre</option>
                                <?php foreach ($facets['genres'] as $gen): ?>
                                    <option value="<?= $e((string) $gen['id']) ?>" <?= $filters['genre'] === (int) $gen['id'] ? 'selected' : '' ?>>
                                        <?= $e((string) $gen['name']) ?> (<?= $e((string) $gen['book_count']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>

                    <?php if ($facets['tags'] !== []): ?>
                        <div class="filter-field">
                            <label for="filter-tag">Tag</label>
                            <select id="filter-tag" name="tag" class="shelf-select">
                                <option value="">Any tag</option>
                                <?php foreach ($facets['tags'] as $tg): ?>
                                    <option value="<?= $e((string) $tg['id']) ?>" <?= $filters['tag'] === (int) $tg['id'] ? 'selected' : '' ?>>
                                        #<?= $e((string) $tg['name']) ?> (<?= $e((string) $tg['book_count']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>

                    <?php if ($facets['languages'] !== []): ?>
                        <div class="filter-field">
                            <label for="filter-language">Language</label>
                            <select id="filter-language" name="language" class="shelf-select">
                                <option value="">Any language</option>
                                <?php foreach ($facets['languages'] as $lang): ?>
                                    <option value="<?= $e((string) $lang['language']) ?>" <?= strcasecmp((string) $filters['language'], (string) $lang['language']) === 0 ? 'selected' : '' ?>>
                                        <?= $e((string) $lang['language']) ?> (<?= $e((string) $lang['book_count']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="filter-panel-footer">
                    <label class="checkbox-label">
                        <input type="checkbox" name="favorite" value="1" <?= !empty($filters['favorite']) ? 'checked' : '' ?>>
                        <span>Favorites only</span>
                    </label>

                    <div class="filter-panel-actions">
                        <?php if ($hasActiveFilters): ?>
                            <a href="/library" class="btn btn-ghost btn-sm">Clear All</a>
                        <?php endif; ?>
                        <button type="submit" class="btn btn-primary btn-sm">Apply Filters</button>
                    </div>
                </div>
            </div>
        </form>

        <?php if ($activeFilterChips !== []): ?>
            <div class="active-filters-bar" aria-label="Active filters">
                <?php foreach ($activeFilterChips as $chip): ?>
                    <a href="<?= $e($chip['removeUrl']) ?>" class="active-filter-chip" title="Remove filter">
                        <span><?= $e($chip['label']) ?></span>
                        <span class="active-filter-x" aria-hidden="true">&times;</span>
                    </a>
                <?php endforeach; ?>
                <a href="/library" class="active-filter-clear">Clear all</a>
            </div>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php if ($continueReading !== [] && !$hasActiveFilters): ?>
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

<?php if ($totalBookCount === 0): ?>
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
<?php elseif ($bookCount === 0): ?>
    <section class="empty-shelf-card" aria-label="No matching books">
        <div class="empty-shelf-icon" aria-hidden="true">&#128269;</div>
        <h2 class="empty-shelf-title">No books match your filters</h2>
        <p class="empty-shelf-text">
            Try broadening your search terms or clearing one of the active filters above.
        </p>
        <div class="empty-shelf-actions">
            <a href="/library" class="btn btn-primary">Reset All Filters</a>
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
                        $authorItems = $book['author_items'] ?? [];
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
                            <td class="text-secondary">
                                <?php if ($authorItems !== []): ?>
                                    <?php foreach ($authorItems as $idx => $aItem): ?>
                                        <?= $idx > 0 ? ', ' : '' ?><a href="/authors/<?= $e((string) $aItem['id']) ?>" class="subtle-link"><?= $e((string) $aItem['name']) ?></a>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    Unknown Author
                                <?php endif; ?>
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
