<?php

use Mythos\Core\Icons;
use Mythos\Repositories\StatsRepository;

/** @var list<array<string, mixed>> $sessions */
/** @var array<string, mixed>|null $filterBook */
/** @var array<string, mixed> $readingSummary */

$returnUrl = $filterBook !== null ? '/history?book=' . (int) $filterBook['id'] : '/history';

// Group sessions by UTC date
$grouped = [];
foreach ($sessions as $s) {
    $day = substr((string) $s['opened_at'], 0, 10);
    $grouped[$day][] = $s;
}
?>

<section class="page-head">
    <div>
        <h1 class="page-title">Reading History</h1>
        <?php if ($filterBook !== null): ?>
            <p class="page-subtitle">
                Showing sessions for <a href="/books/<?= $e((string) $filterBook['id']) ?>" class="subtle-link"><strong><?= $e((string) $filterBook['title']) ?></strong></a>
                &middot; <a href="/history" class="subtle-link">Show all books</a>
            </p>
        <?php else: ?>
            <p class="page-subtitle">Chronological log of every reading session across your library.</p>
        <?php endif; ?>
    </div>
    <div class="page-head-actions">
        <a href="/stats" class="btn btn-outline btn-sm">
            <?= Icons::svg('chart', 'icon icon-sm') ?>
            <span>Statistics</span>
        </a>
        <a href="/annotations" class="btn btn-ghost btn-sm">
            <?= Icons::svg('notebook', 'icon icon-sm') ?>
            <span>Notebook</span>
        </a>
    </div>
</section>

<!-- Compact Summary Strip -->
<section class="kpi-grid kpi-grid-compact" aria-label="Reading history summary">
    <article class="card kpi-card">
        <div class="kpi-label">Total Time</div>
        <div class="kpi-value"><?= $e(StatsRepository::formatDuration((int) ($readingSummary['total_seconds'] ?? 0))) ?></div>
    </article>
    <article class="card kpi-card">
        <div class="kpi-label">Sessions</div>
        <div class="kpi-value"><?= $e((string) ($readingSummary['total_sessions'] ?? 0)) ?></div>
    </article>
    <article class="card kpi-card">
        <div class="kpi-label">Average Session</div>
        <div class="kpi-value"><?= $e(StatsRepository::formatDuration((int) ($readingSummary['average_session_seconds'] ?? 0))) ?></div>
    </article>
    <article class="card kpi-card">
        <div class="kpi-label">Current Streak</div>
        <div class="kpi-value">
            <?= $e((string) ($readingSummary['current_streak_days'] ?? 0)) ?>
            <span class="kpi-unit"><?= (int) ($readingSummary['current_streak_days'] ?? 0) === 1 ? 'day' : 'days' ?></span>
        </div>
    </article>
</section>

<?php if ($sessions === []): ?>
    <section class="empty-state card">
        <div class="empty-state-icon"><?= Icons::svg('clock', 'icon icon-lg') ?></div>
        <h2>No reading sessions logged yet</h2>
        <p class="text-muted">Sessions are recorded automatically whenever you read in the built-in reader.</p>
        <a href="/library" class="btn btn-primary">Open a Book</a>
    </section>
<?php else: ?>
    <div class="history-timeline">
        <?php foreach ($grouped as $day => $daySessions): ?>
            <?php
            $dayTotalSec = 0;
            foreach ($daySessions as $ds) {
                $dayTotalSec += (int) $ds['duration_seconds'];
            }
            ?>
            <section class="history-day-group">
                <header class="history-day-head">
                    <h2 class="history-day-title"><?= $e($day) ?></h2>
                    <span class="field-hint">
                        <?= $e((string) count($daySessions)) ?> <?= count($daySessions) === 1 ? 'session' : 'sessions' ?>
                        &middot; <?= $e(StatsRepository::formatDuration($dayTotalSec)) ?>
                    </span>
                </header>

                <div class="history-day-cards">
                    <?php foreach ($daySessions as $s): ?>
                        <?php
                        $bid = (int) $s['book_id'];
                        $readHref = '/books/' . $bid . '/read' . (!empty($s['book_file_id']) ? '?file=' . (int) $s['book_file_id'] : '');
                        $delta = $s['progress_delta'];
                        ?>
                        <article class="card history-session-card">
                            <a href="/books/<?= $e((string) $bid) ?>" class="history-session-cover">
                                <?php if (!empty($s['cover_storage_key'])): ?>
                                    <img src="/books/<?= $e((string) $bid) ?>/cover" alt="" class="annotation-mini-cover" loading="lazy">
                                <?php else: ?>
                                    <span class="annotation-mini-cover annotation-mini-placeholder" aria-hidden="true">
                                        <?= $e(mb_strtoupper(mb_substr((string) $s['book_title'], 0, 1))) ?>
                                    </span>
                                <?php endif; ?>
                            </a>

                            <div class="history-session-info">
                                <div class="history-session-top">
                                    <a href="/books/<?= $e((string) $bid) ?>" class="history-session-title"><?= $e((string) $s['book_title']) ?></a>
                                    <?php if (!empty($s['format'])): ?>
                                        <span class="format-badge"><?= $e(strtoupper((string) $s['format'])) ?></span>
                                    <?php endif; ?>
                                </div>

                                <?php if (!empty($s['authors'])): ?>
                                    <div class="field-hint"><?= $e(implode(', ', $s['authors'])) ?></div>
                                <?php endif; ?>

                                <div class="history-session-metrics">
                                    <span class="history-metric-pill">
                                        <?= Icons::svg('clock', 'icon icon-xs') ?>
                                        <?= $e(StatsRepository::formatDuration((int) $s['duration_seconds'])) ?>
                                    </span>
                                    <?php if ($s['progress_start'] !== null && $s['progress_end'] !== null): ?>
                                        <span class="history-metric-pill">
                                            <?= $e((string) round((float) $s['progress_start'])) ?>% &rarr; <?= $e((string) round((float) $s['progress_end'])) ?>%
                                            <?php if ($delta !== null && $delta > 0): ?>
                                                <span class="history-delta-pos">(+<?= $e((string) round((float) $delta)) ?>%)</span>
                                            <?php endif; ?>
                                        </span>
                                    <?php endif; ?>
                                    <time class="field-hint" datetime="<?= $e((string) $s['opened_at']) ?>" data-utc="<?= $e((string) $s['opened_at']) ?>"><?= $e(substr((string) $s['opened_at'], 11, 5)) ?> UTC</time>
                                </div>
                            </div>

                            <div class="history-session-actions">
                                <a href="<?= $e($readHref) ?>" class="btn btn-outline btn-sm">Resume</a>
                                <form method="post" action="/history/<?= $e((string) $s['id']) ?>/delete" class="inline-form"
                                      data-confirm-title="Remove Reading Session?" data-confirm-message="Delete this session from your reading history?" data-confirm-accept="Remove">
                                    <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                                    <input type="hidden" name="return_to" value="<?= $e($returnUrl) ?>">
                                    <button type="submit" class="btn btn-ghost btn-sm" aria-label="Remove reading session" title="Remove session">
                                        <?= Icons::svg('trash', 'icon icon-xs') ?>
                                    </button>
                                </form>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endforeach; ?>
    </div>

    <?php if (($totalPages ?? 1) > 1): ?>
        <?php
        $pg = (int) ($page ?? 1);
        $tp = (int) ($totalPages ?? 1);
        $histPageUrl = static function (int $target) use ($filterBook): string {
            $p = [];
            if ($filterBook !== null) {
                $p['book'] = (string) $filterBook['id'];
            }
            if ($target > 1) {
                $p['page'] = (string) $target;
            }
            $qs = http_build_query($p);
            return '/history' . ($qs !== '' ? '?' . $qs : '');
        };
        ?>
        <nav class="pagination-bar" aria-label="Reading history pagination">
            <span class="pagination-info">Page <?= $e((string) $pg) ?> of <?= $e((string) $tp) ?> (<?= $e((string) ($totalSessions ?? count($sessions))) ?> sessions)</span>
            <div class="pagination-actions">
                <?php if ($pg > 1): ?>
                    <a href="<?= $e($histPageUrl($pg - 1)) ?>" class="btn btn-outline btn-sm">&larr; Newer</a>
                <?php endif; ?>
                <?php if ($pg < $tp): ?>
                    <a href="<?= $e($histPageUrl($pg + 1)) ?>" class="btn btn-outline btn-sm">Older &rarr;</a>
                <?php endif; ?>
            </div>
        </nav>
    <?php endif; ?>
<?php endif; ?>
