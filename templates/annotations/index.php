<?php

use Mythos\Core\Icons;
use Mythos\Repositories\AnnotationRepository;

/** @var list<array<string, mixed>> $items */
/** @var array{bookmarks: int, highlights: int, notes: int, total: int} $counts */
/** @var list<array{id: int, title: string, count: int}> $booksWithNotes */
/** @var string $filterType */
/** @var string $filterColor */
/** @var int|null $filterBookId */
/** @var string $searchQuery */

$buildQuery = static function (array $overrides) use ($filterType, $filterColor, $filterBookId, $searchQuery): string {
    $params = array_merge([
        'type' => $filterType,
        'color' => $filterColor,
        'book' => $filterBookId !== null ? (string) $filterBookId : '',
        'q' => $searchQuery,
    ], $overrides);
    $clean = [];
    foreach ($params as $k => $v) {
        if ($v === '' || $v === null) {
            continue;
        }
        if ($k === 'type' && $v === 'all') {
            continue;
        }
        $clean[$k] = (string) $v;
    }
    $qs = http_build_query($clean);
    return '/annotations' . ($qs !== '' ? '?' . $qs : '');
};

$hasActiveFilter = $filterType !== 'all' || $filterColor !== '' || $filterBookId !== null || $searchQuery !== '';
$currentReturnUrl = $buildQuery([]);
?>

<section class="page-head">
    <div>
        <h1 class="page-title">Personal Notebook</h1>
        <p class="page-subtitle">All your highlights, reading notes, and bookmarks gathered across every book.</p>
    </div>
    <div class="page-head-actions">
        <a href="/stats" class="btn btn-outline btn-sm">
            <?= Icons::svg('chart', 'icon icon-sm') ?>
            <span>Statistics</span>
        </a>
        <a href="/history" class="btn btn-ghost btn-sm">
            <?= Icons::svg('clock', 'icon icon-sm') ?>
            <span>Reading History</span>
        </a>
    </div>
</section>

<!-- Type Filter Pills -->
<nav class="shelf-pills" aria-label="Filter notebook by type">
    <a href="<?= $e($buildQuery(['type' => 'all', 'color' => ''])) ?>"
       class="shelf-pill<?= $filterType === 'all' ? ' is-active' : '' ?>">
        All <span class="pill-count"><?= $e((string) $counts['total']) ?></span>
    </a>
    <a href="<?= $e($buildQuery(['type' => 'highlight'])) ?>"
       class="shelf-pill<?= $filterType === 'highlight' ? ' is-active' : '' ?>">
        Highlights <span class="pill-count"><?= $e((string) $counts['highlights']) ?></span>
    </a>
    <a href="<?= $e($buildQuery(['type' => 'note', 'color' => ''])) ?>"
       class="shelf-pill<?= $filterType === 'note' ? ' is-active' : '' ?>">
        Notes <span class="pill-count"><?= $e((string) $counts['notes']) ?></span>
    </a>
    <a href="<?= $e($buildQuery(['type' => 'bookmark', 'color' => ''])) ?>"
       class="shelf-pill<?= $filterType === 'bookmark' ? ' is-active' : '' ?>">
        Bookmarks <span class="pill-count"><?= $e((string) $counts['bookmarks']) ?></span>
    </a>
</nav>

<!-- Search, Book & Color Filter Bar -->
<form method="get" action="/annotations" class="notebook-toolbar card">
    <?php if ($filterType !== 'all'): ?>
        <input type="hidden" name="type" value="<?= $e($filterType) ?>">
    <?php endif; ?>
    <?php if ($filterColor !== ''): ?>
        <input type="hidden" name="color" value="<?= $e($filterColor) ?>">
    <?php endif; ?>

    <div class="notebook-toolbar-row">
        <div class="search-field-wrap">
            <label for="notebook-search" class="sr-only">Search highlights, notes and bookmarks</label>
            <input type="search"
                   id="notebook-search"
                   name="q"
                   value="<?= $e($searchQuery) ?>"
                   placeholder="Search passages, notes, bookmarks, or book titles&hellip;"
                   class="search-input">
        </div>

        <?php if ($booksWithNotes !== []): ?>
            <div class="notebook-book-select-wrap">
                <label for="notebook-book-filter" class="sr-only">Filter by book</label>
                <select id="notebook-book-filter" name="book" class="status-select">
                    <option value="">All Books</option>
                    <?php foreach ($booksWithNotes as $bOpt): ?>
                        <option value="<?= $e((string) $bOpt['id']) ?>" <?= $filterBookId === (int) $bOpt['id'] ? 'selected' : '' ?>>
                            <?= $e((string) $bOpt['title']) ?> (<?= $e((string) $bOpt['count']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>

        <button type="submit" class="btn btn-primary btn-sm">Filter</button>
        <?php if ($hasActiveFilter): ?>
            <a href="/annotations" class="btn btn-ghost btn-sm">Reset</a>
        <?php endif; ?>
    </div>

    <?php if ($filterType === 'all' || $filterType === 'highlight'): ?>
        <div class="notebook-color-row" aria-label="Filter highlights by color">
            <span class="field-hint">Highlight color:</span>
            <a href="<?= $e($buildQuery(['color' => ''])) ?>"
               class="color-filter-chip<?= $filterColor === '' ? ' is-active' : '' ?>">Any</a>
            <?php foreach (AnnotationRepository::HIGHLIGHT_COLORS as $c): ?>
                <a href="<?= $e($buildQuery(['type' => 'highlight', 'color' => $c])) ?>"
                   class="color-filter-chip color-chip-<?= $e($c) ?><?= $filterColor === $c ? ' is-active' : '' ?>">
                    <span class="color-dot dot-<?= $e($c) ?>" aria-hidden="true"></span>
                    <span><?= $e(AnnotationRepository::colorLabel($c)) ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</form>

<?php if ($items === []): ?>
    <section class="empty-state card">
        <div class="empty-state-icon"><?= Icons::svg('notebook', 'icon icon-lg') ?></div>
        <?php if ($hasActiveFilter): ?>
            <h2>No matching notebook entries</h2>
            <p class="text-muted">Try adjusting your search words, color filter, or book filter.</p>
            <a href="/annotations" class="btn btn-outline">Show All Notebook Entries</a>
        <?php else: ?>
            <h2>Your notebook is empty</h2>
            <p class="text-muted">Highlight passages while reading, bookmark pages, or jot down notes on any book detail page and they will appear here.</p>
            <a href="/library" class="btn btn-primary">Browse Bookshelf</a>
        <?php endif; ?>
    </section>
<?php else: ?>
    <div class="notebook-stream">
        <?php foreach ($items as $item): ?>
            <?php
            $type = (string) $item['type'];
            $bid = (int) $item['book_id'];
            $itemId = (int) $item['id'];
            $canJump = is_array($item['position'] ?? null) && empty($item['position']['manual']);
            $jumpUrl = '/books/' . $bid . '/read?' . $type . '=' . $itemId
                . (!empty($item['book_file_id']) ? '&file=' . (int) $item['book_file_id'] : '');
            $cardClass = 'card annotation-card annotation-type-' . $type
                . ($type === 'highlight' ? ' annotation-hl-' . (string) ($item['color'] ?? 'amber') : '');
            ?>
            <article class="<?= $e($cardClass) ?>">
                <header class="annotation-card-head">
                    <div class="annotation-book-meta">
                        <a href="/books/<?= $e((string) $bid) ?>" class="annotation-book-link">
                            <?php if (!empty($item['cover_storage_key'])): ?>
                                <img src="/books/<?= $e((string) $bid) ?>/cover" alt="" class="annotation-mini-cover" loading="lazy">
                            <?php else: ?>
                                <span class="annotation-mini-cover annotation-mini-placeholder" aria-hidden="true">
                                    <?= $e(mb_strtoupper(mb_substr((string) $item['book_title'], 0, 1))) ?>
                                </span>
                            <?php endif; ?>
                            <span class="annotation-book-title"><?= $e((string) $item['book_title']) ?></span>
                        </a>
                        <span class="annotation-kind-badge kind-<?= $e($type) ?>">
                            <?php if ($type === 'highlight'): ?>
                                <?= $e(AnnotationRepository::colorLabel((string) $item['color'])) ?> Highlight
                            <?php elseif ($type === 'note'): ?>
                                Note
                            <?php else: ?>
                                Bookmark
                            <?php endif; ?>
                        </span>
                    </div>
                    <?php $itemTs = (string) ($item['updated_at'] ?? $item['created_at']); ?>
                    <time class="annotation-date" datetime="<?= $e($itemTs) ?>" data-utc="<?= $e($itemTs) ?>"><?= $e(substr($itemTs, 0, 10)) ?></time>
                </header>

                <div class="annotation-card-content">
                    <?php if ($type === 'highlight'): ?>
                        <blockquote class="annotation-quote"><?= nl2br($e((string) $item['selected_text'])) ?></blockquote>
                        <?php if (!empty($item['note'])): ?>
                            <div class="annotation-commentary"><?= nl2br($e((string) $item['note'])) ?></div>
                        <?php endif; ?>
                    <?php elseif ($type === 'note'): ?>
                        <?php if (!empty($item['title'])): ?>
                            <h2 class="annotation-note-title"><?= $e((string) $item['title']) ?></h2>
                        <?php endif; ?>
                        <div class="annotation-note-body"><?= nl2br($e((string) $item['body'])) ?></div>
                    <?php else: ?>
                        <div class="annotation-bookmark-label">
                            <?= Icons::svg('bookmark', 'icon icon-sm') ?>
                            <strong><?= $e((string) $item['label']) ?></strong>
                        </div>
                    <?php endif; ?>
                </div>

                <footer class="annotation-card-foot">
                    <div class="annotation-loc">
                        <?php if (!empty($item['location_label'])): ?>
                            <span><?= $e((string) $item['location_label']) ?></span>
                        <?php endif; ?>
                        <?php if (!empty($item['format'])): ?>
                            <span class="format-badge"><?= $e(strtoupper((string) $item['format'])) ?></span>
                        <?php endif; ?>
                    </div>

                    <div class="annotation-actions">
                        <?php if ($canJump): ?>
                            <a href="<?= $e($jumpUrl) ?>" class="btn btn-ghost btn-sm">Open in Reader</a>
                        <?php endif; ?>

                        <?php if ($type === 'highlight'): ?>
                            <button type="button"
                                    class="btn btn-ghost btn-sm"
                                    data-edit-highlight
                                    data-book-id="<?= $e((string) $bid) ?>"
                                    data-item-id="<?= $e((string) $itemId) ?>"
                                    data-color="<?= $e((string) $item['color']) ?>"
                                    data-quote="<?= $e((string) $item['selected_text']) ?>"
                                    data-note="<?= $e((string) ($item['note'] ?? '')) ?>"
                                    data-return-to="<?= $e($currentReturnUrl) ?>">
                                Edit
                            </button>
                            <form method="post" action="/api/books/<?= $e((string) $bid) ?>/highlights/<?= $e((string) $itemId) ?>/delete" class="inline-form"
                                  data-confirm-title="Delete Highlight?" data-confirm-message="Remove this highlight and its commentary permanently?" data-confirm-accept="Delete">
                                <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                                <input type="hidden" name="return_to" value="<?= $e($currentReturnUrl) ?>">
                                <button type="submit" class="btn btn-danger-outline btn-sm">Delete</button>
                            </form>
                        <?php elseif ($type === 'note'): ?>
                            <button type="button"
                                    class="btn btn-ghost btn-sm"
                                    data-edit-note
                                    data-book-id="<?= $e((string) $bid) ?>"
                                    data-item-id="<?= $e((string) $itemId) ?>"
                                    data-title="<?= $e((string) ($item['title'] ?? '')) ?>"
                                    data-body="<?= $e((string) $item['body']) ?>"
                                    data-return-to="<?= $e($currentReturnUrl) ?>">
                                Edit
                            </button>
                            <form method="post" action="/api/books/<?= $e((string) $bid) ?>/notes/<?= $e((string) $itemId) ?>/delete" class="inline-form"
                                  data-confirm-title="Delete Note?" data-confirm-message="Permanently delete this reading note?" data-confirm-accept="Delete">
                                <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                                <input type="hidden" name="return_to" value="<?= $e($currentReturnUrl) ?>">
                                <button type="submit" class="btn btn-danger-outline btn-sm">Delete</button>
                            </form>
                        <?php else: ?>
                            <button type="button"
                                    class="btn btn-ghost btn-sm"
                                    data-edit-bookmark
                                    data-book-id="<?= $e((string) $bid) ?>"
                                    data-item-id="<?= $e((string) $itemId) ?>"
                                    data-label="<?= $e((string) $item['label']) ?>"
                                    data-return-to="<?= $e($currentReturnUrl) ?>">
                                Rename
                            </button>
                            <form method="post" action="/api/books/<?= $e((string) $bid) ?>/bookmarks/<?= $e((string) $itemId) ?>/delete" class="inline-form"
                                  data-confirm-title="Remove Bookmark?" data-confirm-message="Remove this bookmark permanently?" data-confirm-accept="Remove">
                                <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                                <input type="hidden" name="return_to" value="<?= $e($currentReturnUrl) ?>">
                                <button type="submit" class="btn btn-danger-outline btn-sm">Remove</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </footer>
            </article>
        <?php endforeach; ?>
    </div>

    <?php if (($totalPages ?? 1) > 1): ?>
        <?php
        $pg = (int) ($page ?? 1);
        $tp = (int) ($totalPages ?? 1);
        $annParams = array_filter([
            'type' => ($filterType ?? 'all') !== 'all' ? $filterType : null,
            'color' => ($filterColor ?? '') !== '' ? $filterColor : null,
            'book' => ($filterBookId ?? null) !== null ? (string) $filterBookId : null,
            'q' => ($searchQuery ?? '') !== '' ? $searchQuery : null,
        ]);
        $annPageUrl = static function (int $target) use ($annParams): string {
            $p = $annParams;
            if ($target > 1) {
                $p['page'] = (string) $target;
            }
            $qs = http_build_query($p);
            return '/annotations' . ($qs !== '' ? '?' . $qs : '');
        };
        ?>
        <nav class="pagination-bar" aria-label="Notebook pagination">
            <span class="pagination-info">Page <?= $e((string) $pg) ?> of <?= $e((string) $tp) ?> (<?= $e((string) ($totalMatched ?? count($items))) ?> entries)</span>
            <div class="pagination-actions">
                <?php if ($pg > 1): ?>
                    <a href="<?= $e($annPageUrl($pg - 1)) ?>" class="btn btn-outline btn-sm">&larr; Previous</a>
                <?php endif; ?>
                <?php if ($pg < $tp): ?>
                    <a href="<?= $e($annPageUrl($pg + 1)) ?>" class="btn btn-outline btn-sm">Next &rarr;</a>
                <?php endif; ?>
            </div>
        </nav>
    <?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/_edit_dialogs.php'; ?>
