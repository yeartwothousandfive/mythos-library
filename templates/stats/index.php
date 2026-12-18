<?php

use Mythos\Core\Icons;
use Mythos\Repositories\StatsRepository;
use Mythos\Services\FileValidator;

/** @var array<string, mixed> $stats */
/** @var list<array<string, mixed>> $recentSessions */
/** @var int $maxStorageBytes */

$catalog = $stats['catalog'];
$reading = $stats['reading'];
$ann = $stats['annotations'];
$statusCounts = $stats['status_counts'];
$formats = $stats['format_breakdown'];
$ratings = $stats['rating_distribution'];
$daily = $stats['daily_activity'];
$monthly = $stats['monthly_activity'];
$mostRead = $stats['most_read'];
$recentlyFinished = $stats['recently_finished'];
$topGenres = $stats['top_genres'];
$topAuthors = $stats['top_authors'];
$currentYear = (string) ($stats['current_year'] ?? gmdate('Y'));

$totalBooks = max(0, (int) $catalog['total_books']);
$storagePct = $maxStorageBytes > 0
    ? min(100.0, round(((int) $catalog['total_size_bytes'] / $maxStorageBytes) * 100, 1))
    : 0.0;

$maxDailyMin = 1;
foreach ($daily as $d) {
    if ((int) $d['minutes'] > $maxDailyMin) {
        $maxDailyMin = (int) $d['minutes'];
    }
}
$maxMonthlyMin = 1;
foreach ($monthly as $m) {
    if ((int) $m['minutes'] > $maxMonthlyMin) {
        $maxMonthlyMin = (int) $m['minutes'];
    }
}
$maxRatingCount = max(1, max($ratings));
$maxGenreBooks = !empty($topGenres) ? max(1, (int) $topGenres[0]['book_count']) : 1;
$maxFormatCount = !empty($formats) ? max(1, (int) $formats[0]['count']) : 1;
?>

<section class="page-head">
    <div>
        <h1 class="page-title">Personal Statistics</h1>
        <p class="page-subtitle">Your reading pace, streaks, catalog breakdown, and notebook insights.</p>
    </div>
    <div class="page-head-actions">
        <a href="/history" class="btn btn-outline btn-sm">
            <?= Icons::svg('clock', 'icon icon-sm') ?>
            <span>Reading History</span>
        </a>
        <a href="/annotations" class="btn btn-ghost btn-sm">
            <?= Icons::svg('notebook', 'icon icon-sm') ?>
            <span>Notebook (<?= $e((string) $ann['total']) ?>)</span>
        </a>
    </div>
</section>

<!-- Hero KPI Grid -->
<section class="kpi-grid" aria-label="Key reading metrics">
    <article class="card kpi-card">
        <div class="kpi-head">
            <span class="kpi-label">Total Reading Time</span>
            <span class="kpi-icon"><?= Icons::svg('clock', 'icon icon-sm') ?></span>
        </div>
        <div class="kpi-value"><?= $e(StatsRepository::formatDuration((int) $reading['total_seconds'])) ?></div>
        <div class="kpi-sub">
            <?= $e(StatsRepository::formatDuration((int) $reading['seconds_7d'])) ?> last 7d &middot;
            <?= $e(StatsRepository::formatDuration((int) $reading['seconds_30d'])) ?> last 30d
        </div>
    </article>

    <article class="card kpi-card">
        <div class="kpi-head">
            <span class="kpi-label">Books Finished</span>
            <span class="kpi-icon"><?= Icons::svg('check', 'icon icon-sm') ?></span>
        </div>
        <div class="kpi-value"><?= $e((string) $reading['books_finished_total']) ?></div>
        <div class="kpi-sub">
            <?= $e((string) $reading['books_finished_year']) ?> in <?= $e($currentYear) ?> &middot;
            <?= $e((string) $reading['books_finished_month']) ?> this month
        </div>
    </article>

    <article class="card kpi-card">
        <div class="kpi-head">
            <span class="kpi-label">Reading Streak</span>
            <span class="kpi-icon"><?= Icons::svg('flame', 'icon icon-sm') ?></span>
        </div>
        <div class="kpi-value">
            <?= $e((string) $reading['current_streak_days']) ?>
            <span class="kpi-unit"><?= (int) $reading['current_streak_days'] === 1 ? 'day' : 'days' ?></span>
        </div>
        <div class="kpi-sub">
            Best streak: <?= $e((string) $reading['longest_streak_days']) ?>d &middot;
            <?= $e((string) $reading['active_days_total']) ?> active days
        </div>
    </article>

    <article class="card kpi-card">
        <div class="kpi-head">
            <span class="kpi-label">Library Catalog</span>
            <span class="kpi-icon"><?= Icons::svg('library', 'icon icon-sm') ?></span>
        </div>
        <div class="kpi-value"><?= $e((string) $totalBooks) ?></div>
        <div class="kpi-sub">
            <?= $e((string) $catalog['total_files']) ?> files &middot;
            <?= $e(FileValidator::formatBytes((int) $catalog['total_size_bytes'])) ?>
            (<?= $e((string) $storagePct) ?>%)
        </div>
    </article>

    <article class="card kpi-card">
        <div class="kpi-head">
            <span class="kpi-label">Notebook</span>
            <span class="kpi-icon"><?= Icons::svg('notebook', 'icon icon-sm') ?></span>
        </div>
        <div class="kpi-value"><?= $e((string) $ann['total']) ?></div>
        <div class="kpi-sub">
            <?= $e((string) $ann['highlights']) ?> highlights &middot;
            <?= $e((string) $ann['notes']) ?> notes &middot;
            <?= $e((string) $ann['bookmarks']) ?> bookmarks
        </div>
    </article>

    <article class="card kpi-card">
        <div class="kpi-head">
            <span class="kpi-label">Average Rating</span>
            <span class="kpi-icon"><?= Icons::svg('star', 'icon icon-sm') ?></span>
        </div>
        <div class="kpi-value">
            <?= $catalog['average_rating'] !== null ? $e(number_format((float) $catalog['average_rating'], 1)) . ' ★' : '—' ?>
        </div>
        <div class="kpi-sub">
            <?= $e((string) $catalog['rated_count']) ?> rated &middot;
            <?= $e((string) $catalog['favorites_count']) ?> favorites
        </div>
    </article>
</section>

<!-- Charts Row: Last 30 Days & 12-Month Trend -->
<section class="stats-two-col">
    <article class="card stats-panel">
        <div class="section-header-row">
            <div>
                <h2 class="section-title">Last 30 Days</h2>
                <p class="field-hint">
                    Daily reading minutes &middot; <?= $e((string) $reading['total_sessions']) ?> total sessions
                    (avg <?= $e(StatsRepository::formatDuration((int) $reading['average_session_seconds'])) ?>)
                </p>
            </div>
        </div>

        <div class="chart-wrap">
            <svg class="bar-chart-svg" viewBox="0 0 600 170" role="img" aria-label="Daily reading minutes over the last 30 days">
                <line x1="0" y1="140" x2="600" y2="140" class="chart-axis" />
                <?php foreach ($daily as $idx => $day): ?>
                    <?php
                    $mins = (int) $day['minutes'];
                    $barH = $mins > 0 ? max(4, (int) round(($mins / $maxDailyMin) * 124)) : 2;
                    $x = $idx * 20 + 3;
                    $y = 140 - $barH;
                    $cls = $mins > 0 ? 'chart-bar is-active' : 'chart-bar is-empty';
                    ?>
                    <g>
                        <title><?= $e($day['label']) ?>: <?= $e(StatsRepository::formatDuration((int) $day['seconds'])) ?> (<?= $e((string) $day['sessions']) ?> sessions)</title>
                        <rect x="<?= $e((string) $x) ?>" y="<?= $e((string) $y) ?>" width="14" height="<?= $e((string) $barH) ?>" rx="3" class="<?= $e($cls) ?>" />
                        <?php if ($idx === 0 || $idx === 9 || $idx === 19 || $idx === 29): ?>
                            <text x="<?= $e((string) ($x + 7)) ?>" y="160" text-anchor="middle" class="chart-label"><?= $e($day['label']) ?></text>
                        <?php endif; ?>
                    </g>
                <?php endforeach; ?>
            </svg>
        </div>
    </article>

    <article class="card stats-panel">
        <div class="section-header-row">
            <div>
                <h2 class="section-title">12-Month Activity</h2>
                <p class="field-hint">Monthly reading minutes (bars) &amp; books finished (counts above bars)</p>
            </div>
        </div>

        <div class="chart-wrap">
            <svg class="bar-chart-svg" viewBox="0 0 600 170" role="img" aria-label="Monthly reading minutes and books finished over the last 12 months">
                <line x1="0" y1="140" x2="600" y2="140" class="chart-axis" />
                <?php foreach ($monthly as $idx => $m): ?>
                    <?php
                    $mins = (int) $m['minutes'];
                    $fin = (int) $m['finished_count'];
                    $barH = $mins > 0 ? max(5, (int) round(($mins / $maxMonthlyMin) * 112)) : 2;
                    $x = $idx * 50 + 11;
                    $y = 140 - $barH;
                    $cls = $mins > 0 ? 'chart-bar is-active' : 'chart-bar is-empty';
                    ?>
                    <g>
                        <title><?= $e($m['full_label']) ?>: <?= $e(StatsRepository::formatDuration((int) $m['seconds'])) ?>, <?= $e((string) $fin) ?> finished</title>
                        <rect x="<?= $e((string) $x) ?>" y="<?= $e((string) $y) ?>" width="28" height="<?= $e((string) $barH) ?>" rx="4" class="<?= $e($cls) ?>" />
                        <?php if ($fin > 0): ?>
                            <text x="<?= $e((string) ($x + 14)) ?>" y="<?= $e((string) max(14, $y - 6)) ?>" text-anchor="middle" class="chart-badge-label"><?= $e((string) $fin) ?></text>
                        <?php endif; ?>
                        <text x="<?= $e((string) ($x + 14)) ?>" y="160" text-anchor="middle" class="chart-label"><?= $e($m['label']) ?></text>
                    </g>
                <?php endforeach; ?>
            </svg>
        </div>
    </article>
</section>

<!-- Breakdown Row: Status, Formats, Ratings -->
<section class="stats-three-col">
    <article class="card stats-panel">
        <h2 class="section-title">Reading Status</h2>
        <ul class="meter-list">
            <?php foreach (FileValidator::READING_STATUSES as $st): ?>
                <?php
                $cnt = (int) ($statusCounts[$st] ?? 0);
                $pct = $totalBooks > 0 ? round(($cnt / $totalBooks) * 100) : 0;
                ?>
                <li class="meter-row">
                    <div class="meter-head">
                        <a href="/library?status=<?= $e($st) ?>" class="subtle-link"><?= $e(FileValidator::readingStatusLabel($st)) ?></a>
                        <span class="meter-val"><?= $e((string) $cnt) ?> <span class="text-muted">(<?= $e((string) $pct) ?>%)</span></span>
                    </div>
                    <progress class="stat-meter" max="<?= $e((string) max(1, $totalBooks)) ?>" value="<?= $e((string) $cnt) ?>"></progress>
                </li>
            <?php endforeach; ?>
        </ul>
    </article>

    <article class="card stats-panel">
        <h2 class="section-title">Stored Formats</h2>
        <?php if ($formats === []): ?>
            <p class="field-hint">No book files uploaded yet.</p>
        <?php else: ?>
            <ul class="meter-list">
                <?php foreach ($formats as $fmt): ?>
                    <li class="meter-row">
                        <div class="meter-head">
                            <a href="/library?format=<?= $e((string) $fmt['format']) ?>" class="subtle-link">
                                <span class="format-badge"><?= $e(strtoupper((string) $fmt['format'])) ?></span>
                            </a>
                            <span class="meter-val">
                                <?= $e((string) $fmt['count']) ?>
                                <span class="text-muted">&middot; <?= $e(FileValidator::formatBytes((int) $fmt['bytes'])) ?></span>
                            </span>
                        </div>
                        <progress class="stat-meter" max="<?= $e((string) $maxFormatCount) ?>" value="<?= $e((string) $fmt['count']) ?>"></progress>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </article>

    <article class="card stats-panel">
        <h2 class="section-title">Personal Ratings</h2>
        <ul class="meter-list">
            <?php for ($star = 5; $star >= 1; $star--): ?>
                <?php $cnt = (int) ($ratings[$star] ?? 0); ?>
                <li class="meter-row">
                    <div class="meter-head">
                        <a href="/library?rating=<?= $e((string) $star) ?>" class="subtle-link">
                            <?= $e(str_repeat('★', $star)) ?><span class="text-muted"><?= $e(str_repeat('☆', 5 - $star)) ?></span>
                        </a>
                        <span class="meter-val"><?= $e((string) $cnt) ?></span>
                    </div>
                    <progress class="stat-meter" max="<?= $e((string) $maxRatingCount) ?>" value="<?= $e((string) $cnt) ?>"></progress>
                </li>
            <?php endfor; ?>
        </ul>
    </article>
</section>

<!-- Top Genres & Top Authors -->
<section class="stats-two-col">
    <article class="card stats-panel">
        <div class="section-header-row">
            <h2 class="section-title">Top Genres</h2>
            <a href="/genres" class="subtle-link">All Genres &rarr;</a>
        </div>
        <?php if ($topGenres === []): ?>
            <p class="field-hint">Tag books with genres to see your favorite categories here.</p>
        <?php else: ?>
            <ul class="meter-list">
                <?php foreach ($topGenres as $g): ?>
                    <li class="meter-row">
                        <div class="meter-head">
                            <a href="/library?genre=<?= $e((string) $g['id']) ?>" class="subtle-link"><?= $e((string) $g['name']) ?></a>
                            <span class="meter-val">
                                <?= $e((string) $g['book_count']) ?> <?= (int) $g['book_count'] === 1 ? 'book' : 'books' ?>
                                <?php if ((int) $g['finished_count'] > 0): ?>
                                    <span class="text-muted">&middot; <?= $e((string) $g['finished_count']) ?> finished</span>
                                <?php endif; ?>
                            </span>
                        </div>
                        <progress class="stat-meter" max="<?= $e((string) $maxGenreBooks) ?>" value="<?= $e((string) $g['book_count']) ?>"></progress>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </article>

    <article class="card stats-panel">
        <div class="section-header-row">
            <h2 class="section-title">Top Authors</h2>
            <a href="/authors" class="subtle-link">All Authors &rarr;</a>
        </div>
        <?php if ($topAuthors === []): ?>
            <p class="field-hint">Authors will appear here once books are added to your shelf.</p>
        <?php else: ?>
            <ul class="rank-list">
                <?php foreach ($topAuthors as $a): ?>
                    <li class="rank-row">
                        <a href="/authors/<?= $e((string) $a['id']) ?>" class="rank-name"><?= $e((string) $a['name']) ?></a>
                        <span class="rank-meta">
                            <?= $e((string) $a['book_count']) ?> <?= (int) $a['book_count'] === 1 ? 'book' : 'books' ?>
                            <?php if ((int) $a['finished_count'] > 0): ?>
                                &middot; <?= $e((string) $a['finished_count']) ?> finished
                            <?php endif; ?>
                            <?php if ((int) $a['total_seconds'] > 0): ?>
                                &middot; <?= $e(StatsRepository::formatDuration((int) $a['total_seconds'])) ?>
                            <?php endif; ?>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </article>
</section>

<!-- Most Read & Recently Finished -->
<section class="stats-two-col">
    <article class="card stats-panel">
        <h2 class="section-title">Most Read Books</h2>
        <?php if ($mostRead === []): ?>
            <p class="field-hint">Open books in the built-in reader to track time spent reading.</p>
        <?php else: ?>
            <ul class="mini-book-list">
                <?php foreach ($mostRead as $mb): ?>
                    <li class="mini-book-row">
                        <a href="/books/<?= $e((string) $mb['id']) ?>" class="mini-book-link">
                            <?php if (!empty($mb['cover_storage_key'])): ?>
                                <img src="/books/<?= $e((string) $mb['id']) ?>/cover" alt="" class="annotation-mini-cover" loading="lazy">
                            <?php else: ?>
                                <span class="annotation-mini-cover annotation-mini-placeholder" aria-hidden="true">
                                    <?= $e(mb_strtoupper(mb_substr((string) $mb['title'], 0, 1))) ?>
                                </span>
                            <?php endif; ?>
                            <div class="mini-book-info">
                                <div class="mini-book-title"><?= $e((string) $mb['title']) ?></div>
                                <div class="field-hint">
                                    <?= $e(StatsRepository::formatDuration((int) $mb['total_seconds'])) ?>
                                    &middot; <?= $e((string) $mb['session_count']) ?> <?= (int) $mb['session_count'] === 1 ? 'session' : 'sessions' ?>
                                </div>
                            </div>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </article>

    <article class="card stats-panel">
        <h2 class="section-title">Recently Finished</h2>
        <?php if ($recentlyFinished === []): ?>
            <p class="field-hint">Completed books will be celebrated here as you finish them.</p>
        <?php else: ?>
            <ul class="mini-book-list">
                <?php foreach ($recentlyFinished as $fb): ?>
                    <li class="mini-book-row">
                        <a href="/books/<?= $e((string) $fb['id']) ?>" class="mini-book-link">
                            <?php if (!empty($fb['cover_storage_key'])): ?>
                                <img src="/books/<?= $e((string) $fb['id']) ?>/cover" alt="" class="annotation-mini-cover" loading="lazy">
                            <?php else: ?>
                                <span class="annotation-mini-cover annotation-mini-placeholder" aria-hidden="true">
                                    <?= $e(mb_strtoupper(mb_substr((string) $fb['title'], 0, 1))) ?>
                                </span>
                            <?php endif; ?>
                            <div class="mini-book-info">
                                <div class="mini-book-title"><?= $e((string) $fb['title']) ?></div>
                                <div class="field-hint">
                                    Finished <?= $e(substr((string) $fb['finished_at'], 0, 10)) ?>
                                    <?php if ($fb['personal_rating'] !== null): ?>
                                        &middot; <?= $e((string) $fb['personal_rating']) ?>/5 ★
                                    <?php endif; ?>
                                </div>
                            </div>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </article>
</section>

<!-- Recent Reading Sessions Preview -->
<section class="card stats-panel">
    <div class="section-header-row">
        <div>
            <h2 class="section-title">Recent Reading Sessions</h2>
            <p class="field-hint">Latest sessions recorded automatically by the built-in reader.</p>
        </div>
        <a href="/history" class="btn btn-outline btn-sm">Full History &rarr;</a>
    </div>

    <?php if ($recentSessions === []): ?>
        <p class="field-hint">No reading sessions recorded yet. Open any book in the reader to begin logging history.</p>
    <?php else: ?>
        <ul class="history-compact-list">
            <?php foreach ($recentSessions as $s): ?>
                <li class="history-compact-row">
                    <a href="/books/<?= $e((string) $s['book_id']) ?>" class="history-compact-title">
                        <?= $e((string) $s['book_title']) ?>
                    </a>
                    <div class="history-compact-meta">
                        <?php if (!empty($s['format'])): ?>
                            <span class="format-badge"><?= $e(strtoupper((string) $s['format'])) ?></span>
                        <?php endif; ?>
                        <span><?= $e(StatsRepository::formatDuration((int) $s['duration_seconds'])) ?></span>
                        <?php if ($s['progress_start'] !== null && $s['progress_end'] !== null): ?>
                            <span class="text-muted">
                                <?= $e((string) round((float) $s['progress_start'])) ?>%&rarr;<?= $e((string) round((float) $s['progress_end'])) ?>%
                            </span>
                        <?php endif; ?>
                        <time class="text-muted"><?= $e(substr((string) $s['opened_at'], 0, 16)) ?></time>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
