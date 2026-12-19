<?php

use Mythos\Core\Icons;
use Mythos\Services\FileValidator;

/** @var list<array<string, mixed>> $smartShelves */
/** @var string $searchQuery */
/** @var array<string, int> $hubCounts */
/** @var string $activeTab */
/** @var array<string, list<array<string, mixed>>> $facets */
/** @var array<string, string> $sortOptions */

$facets = $facets ?? ['authors' => [], 'series' => [], 'genres' => [], 'tags' => [], 'collections' => [], 'formats' => [], 'languages' => []];
$sortOptions = $sortOptions ?? [];

require __DIR__ . '/_tabs.php';
?>

<section class="library-header">
    <div>
        <h1 class="page-title">Smart Shelves</h1>
        <p class="page-subtitle">Dynamic, rule-based shelves that automatically stay up to date as your cloud library grows.</p>
    </div>

    <div class="library-toolbar">
        <button type="button" class="btn btn-primary" data-open-dialog="create-smart-shelf-dialog">
            + New Smart Shelf
        </button>
    </div>
</section>

<section class="org-filter-bar">
    <form method="get" action="/smart-shelves" class="org-search-form">
        <div class="search-field-wrap">
            <span class="search-field-icon" aria-hidden="true"><?= Icons::svg('search', 'icon icon-sm') ?></span>
            <label for="org-search-smart" class="sr-only">Filter smart shelves</label>
            <input type="search"
                   id="org-search-smart"
                   name="q"
                   class="search-input"
                   value="<?= $e($searchQuery ?? '') ?>"
                   placeholder="Filter smart shelves…">
            <?php if (($searchQuery ?? '') !== ''): ?>
                <a href="/smart-shelves" class="search-clear-btn" aria-label="Clear filter"><?= Icons::svg('x', 'icon icon-xs') ?></a>
            <?php endif; ?>
        </div>
        <button type="submit" class="btn btn-outline btn-sm">Filter</button>
    </form>
</section>

<?php if ($smartShelves === []): ?>
    <section class="empty-shelf-card">
        <div class="empty-shelf-icon" aria-hidden="true"><?= Icons::svg('sparkles', 'icon icon-lg') ?></div>
        <h2 class="empty-shelf-title">
            <?= ($searchQuery ?? '') !== '' ? 'No matching smart shelves' : 'No smart shelves yet' ?>
        </h2>
        <p class="empty-shelf-text">
            <?= ($searchQuery ?? '') !== ''
                ? 'No smart shelves matched your filter.'
                : 'Create rule-based shelves like "Unread Sci-Fi", "5-Star Favorites", or "EPUBs to Finish" — or save any active filter right from your Bookshelf.' ?>
        </p>
        <div class="empty-shelf-actions">
            <?php if (($searchQuery ?? '') !== ''): ?>
                <a href="/smart-shelves" class="btn btn-outline">Show All Smart Shelves</a>
            <?php else: ?>
                <button type="button" class="btn btn-primary" data-open-dialog="create-smart-shelf-dialog">
                    Create Your First Smart Shelf
                </button>
            <?php endif; ?>
        </div>
    </section>
<?php else: ?>
    <section class="org-card-grid" aria-label="Smart shelves">
        <?php foreach ($smartShelves as $shelf): ?>
            <?php
            $sid = (int) $shelf['id'];
            $count = (int) $shelf['book_count'];
            $covers = $shelf['cover_books'] ?? [];
            $pills = $shelf['rule_pills'] ?? [];
            ?>
            <article class="org-card">
                <a href="/smart-shelves/<?= $e((string) $sid) ?>" class="org-card-link">
                    <div class="cover-collage cover-collage-<?= $e((string) min(4, max(1, count($covers)))) ?>">
                        <?php if ($covers === []): ?>
                            <div class="cover-collage-empty">
                                <?= Icons::svg('sparkles', 'icon icon-lg') ?>
                            </div>
                        <?php else: ?>
                            <?php foreach ($covers as $cBook): ?>
                                <div class="cover-collage-tile">
                                    <?php if (!empty($cBook['has_cover'])): ?>
                                        <img src="/books/<?= $e((string) $cBook['id']) ?>/cover" alt="" loading="lazy">
                                    <?php else: ?>
                                        <span class="cover-collage-mono"><?= $e(strtoupper(mb_substr((string) $cBook['title'], 0, 1, 'UTF-8'))) ?></span>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>

                    <div class="org-card-body">
                        <h2 class="org-card-title"><?= $e((string) $shelf['name']) ?></h2>
                        <?php if (!empty($shelf['description'])): ?>
                            <p class="org-card-desc"><?= $e((string) $shelf['description']) ?></p>
                        <?php endif; ?>
                        <?php if ($pills !== []): ?>
                            <div class="smart-rule-pills">
                                <?php foreach (array_slice($pills, 0, 3) as $pill): ?>
                                    <span class="smart-rule-pill"><?= $e((string) $pill) ?></span>
                                <?php endforeach; ?>
                                <?php if (count($pills) > 3): ?>
                                    <span class="smart-rule-pill">+<?= $e((string) (count($pills) - 3)) ?></span>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <p class="org-card-meta">
                            <?= $e((string) $count) ?> matching book<?= $count === 1 ? '' : 's' ?>
                        </p>
                    </div>
                </a>

                <div class="org-card-actions">
                    <a href="/smart-shelves/<?= $e((string) $sid) ?>" class="btn btn-ghost btn-sm">Open</a>
                    <button type="button"
                            class="btn btn-danger-outline btn-sm"
                            data-delete-entity="smart shelf"
                            data-action="/smart-shelves/<?= $e((string) $sid) ?>/delete"
                            data-name="<?= $e((string) $shelf['name']) ?>"
                            data-note="Your books will stay safely in your library.">
                        Delete
                    </button>
                </div>
            </article>
        <?php endforeach; ?>
    </section>
<?php endif; ?>

<!-- Create Smart Shelf Dialog -->
<dialog id="create-smart-shelf-dialog" class="confirm-dialog confirm-dialog-wide" aria-labelledby="create-smart-title">
    <form method="post" action="/smart-shelves" class="dialog-inner">
        <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
        <h2 id="create-smart-title" class="dialog-title">New Smart Shelf</h2>
        <p class="dialog-text">Choose one or more rules. Any book matching all selected rules appears here automatically.</p>

        <div class="form-grid-2">
            <div class="form-field">
                <label for="smart-name">Shelf Name <span class="req">*</span></label>
                <input type="text" id="smart-name" name="name" required maxlength="180" placeholder="e.g. Unread Sci-Fi, 5-Star Favorites">
            </div>
            <div class="form-field">
                <label for="smart-sort">Default Sort</label>
                <select id="smart-sort" name="sort_order">
                    <?php foreach ($sortOptions as $sk => $sl): ?>
                        <option value="<?= $e($sk) ?>"><?= $e($sl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="form-field">
            <label for="smart-desc">Description (optional)</label>
            <input type="text" id="smart-desc" name="description" maxlength="500" placeholder="Short note about this dynamic shelf">
        </div>

        <div class="form-grid-2">
            <div class="form-field">
                <label for="smart-rule-q">Keyword Match</label>
                <input type="text" id="smart-rule-q" name="rule_q" maxlength="200" placeholder="Title, author, synopsis, tag…">
            </div>

            <div class="form-field">
                <label for="smart-rule-status">Reading Status</label>
                <select id="smart-rule-status" name="rule_status">
                    <option value="">Any status</option>
                    <?php foreach (FileValidator::READING_STATUSES as $st): ?>
                        <option value="<?= $e($st) ?>"><?= $e(FileValidator::readingStatusLabel($st)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-field">
                <label for="smart-rule-format">Format</label>
                <select id="smart-rule-format" name="rule_format">
                    <option value="">Any format</option>
                    <?php foreach (array_keys(FileValidator::FORMAT_MIME_MAP) as $fmt): ?>
                        <option value="<?= $e($fmt) ?>"><?= $e(strtoupper($fmt)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-field">
                <label for="smart-rule-rating">Personal Rating</label>
                <select id="smart-rule-rating" name="rule_rating">
                    <option value="">Any rating</option>
                    <option value="5">5 Stars</option>
                    <option value="4">4+ Stars</option>
                    <option value="3">3+ Stars</option>
                    <option value="2">2+ Stars</option>
                    <option value="1">1+ Stars</option>
                    <option value="unrated">Unrated</option>
                </select>
            </div>

            <?php if ($facets['genres'] !== []): ?>
                <div class="form-field">
                    <label for="smart-rule-genre">Genre</label>
                    <select id="smart-rule-genre" name="rule_genre">
                        <option value="">Any genre</option>
                        <?php foreach ($facets['genres'] as $gen): ?>
                            <option value="<?= $e((string) $gen['id']) ?>"><?= $e((string) $gen['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>

            <?php if ($facets['tags'] !== []): ?>
                <div class="form-field">
                    <label for="smart-rule-tag">Tag</label>
                    <select id="smart-rule-tag" name="rule_tag">
                        <option value="">Any tag</option>
                        <?php foreach ($facets['tags'] as $tg): ?>
                            <option value="<?= $e((string) $tg['id']) ?>">#<?= $e((string) $tg['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>

            <?php if ($facets['authors'] !== []): ?>
                <div class="form-field">
                    <label for="smart-rule-author">Author</label>
                    <select id="smart-rule-author" name="rule_author">
                        <option value="">Any author</option>
                        <?php foreach ($facets['authors'] as $auth): ?>
                            <option value="<?= $e((string) $auth['id']) ?>"><?= $e((string) $auth['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>

            <?php if ($facets['series'] !== []): ?>
                <div class="form-field">
                    <label for="smart-rule-series">Series</label>
                    <select id="smart-rule-series" name="rule_series">
                        <option value="">Any series</option>
                        <?php foreach ($facets['series'] as $ser): ?>
                            <option value="<?= $e((string) $ser['id']) ?>"><?= $e((string) $ser['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>

            <?php if ($facets['collections'] !== []): ?>
                <div class="form-field">
                    <label for="smart-rule-collection">Collection</label>
                    <select id="smart-rule-collection" name="rule_collection">
                        <option value="">Any collection</option>
                        <?php foreach ($facets['collections'] as $col): ?>
                            <option value="<?= $e((string) $col['id']) ?>"><?= $e((string) $col['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>

            <?php if ($facets['languages'] !== []): ?>
                <div class="form-field">
                    <label for="smart-rule-language">Language</label>
                    <select id="smart-rule-language" name="rule_language">
                        <option value="">Any language</option>
                        <?php foreach ($facets['languages'] as $lang): ?>
                            <option value="<?= $e((string) $lang['language']) ?>"><?= $e((string) $lang['language']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
        </div>

        <label class="checkbox-label mt-sm">
            <input type="checkbox" name="rule_favorite" value="1">
            <span>Favorites only</span>
        </label>

        <div class="dialog-actions mt-1">
            <button type="button" class="btn btn-outline" data-dialog-close>Cancel</button>
            <button type="submit" class="btn btn-primary">Create Smart Shelf</button>
        </div>
    </form>
</dialog>

<!-- Reusable Delete Dialog -->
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
