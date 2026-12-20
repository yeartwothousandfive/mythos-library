<?php

use Mythos\Core\Icons;
use Mythos\Services\FileValidator;

/** @var array<string, mixed> $preflight */
/** @var int $bookCount */
/** @var int $usedBytes */
/** @var int $maxBytes */
/** @var float $percentUsed */
/** @var bool $storageConfigured */
/** @var string $storageBackend */
/** @var array<string, mixed>|null $verifyReport */
/** @var array<string, mixed>|null $auditReport */
/** @var string|null $auditError */
/** @var bool $telegramConfigured */
/** @var bool $telegramHasToken */
/** @var int $telegramAllowedCount */
/** @var bool $telegramHasCustomSecret */
/** @var string $telegramWebhookUrl */
/** @var array<string, mixed>|null $telegramReport */
/** @var string|null $telegramError */

$telegramConfigured = !empty($telegramConfigured);
$telegramHasToken = !empty($telegramHasToken);
$telegramAllowedCount = (int) ($telegramAllowedCount ?? 0);
$telegramHasCustomSecret = !empty($telegramHasCustomSecret);
$telegramWebhookUrl = (string) ($telegramWebhookUrl ?? '');
$telegramReport = is_array($telegramReport ?? null) ? $telegramReport : null;
$telegramError = is_string($telegramError ?? null) ? $telegramError : null;

$summary = $preflight['summary'] ?? [];
$checks = $preflight['checks'] ?? [];
$overall = (string) ($preflight['overall'] ?? 'warn');

$overallLabel = match ($overall) {
    'pass' => 'Production Ready',
    'fail' => 'Action Required',
    default => 'Ready with Notices',
};
$overallClass = match ($overall) {
    'pass' => 'status-pill-pass',
    'fail' => 'status-pill-fail',
    default => 'status-pill-warn',
};
?>

<section class="page-head">
    <div>
        <h1 class="page-title">System &amp; Backup</h1>
        <p class="page-subtitle">Production hardening diagnostics, verifiable snapshots, atomic restore, and storage integrity.</p>
    </div>
    <div class="page-head-actions">
        <span class="status-pill <?= $e($overallClass) ?>"><?= $e($overallLabel) ?></span>
        <a href="/system/backup/download" class="btn btn-primary btn-sm" download>
            <?= Icons::svg('download', 'icon icon-sm') ?>
            <span>Download Backup (.json.gz)</span>
        </a>
    </div>
</section>

<!-- Overview KPIs -->
<section class="kpi-grid" aria-label="System overview">
    <article class="card kpi-card">
        <div class="kpi-head">
            <span class="kpi-label">Environment</span>
            <span class="kpi-icon"><?= Icons::svg('shield', 'icon icon-sm') ?></span>
        </div>
        <div class="kpi-value"><?= $e(strtoupper((string) ($summary['app_env'] ?? 'local'))) ?></div>
        <div class="kpi-sub">
            PHP <?= $e((string) ($summary['php_version'] ?? PHP_VERSION)) ?> &middot;
            Idle lock <?= $e((string) ($summary['session_idle_minutes'] ?? 15)) ?>m
        </div>
    </article>

    <article class="card kpi-card">
        <div class="kpi-head">
            <span class="kpi-label">Database</span>
            <span class="kpi-icon"><?= Icons::svg('database', 'icon icon-sm') ?></span>
        </div>
        <div class="kpi-value"><?= $e(strtoupper((string) ($summary['db_driver'] ?? 'mysql'))) ?></div>
        <div class="kpi-sub">
            <?= !empty($summary['db_tls']) ? 'TLS encrypted' : 'Local / unencrypted' ?> &middot;
            <?= $e((string) ($summary['applied_migrations'] ?? 0)) ?> migrations
        </div>
    </article>

    <article class="card kpi-card">
        <div class="kpi-head">
            <span class="kpi-label">Object Storage</span>
            <span class="kpi-icon"><?= Icons::svg('layers', 'icon icon-sm') ?></span>
        </div>
        <div class="kpi-value"><?= $e(FileValidator::formatBytes($usedBytes)) ?></div>
        <div class="kpi-sub">
            <?= $e($storageBackend) ?> &middot;
            <?= $e((string) $percentUsed) ?>% of <?= $e(FileValidator::formatBytes($maxBytes)) ?>
        </div>
    </article>

    <article class="card kpi-card">
        <div class="kpi-head">
            <span class="kpi-label">Active Sessions</span>
            <span class="kpi-icon"><?= Icons::svg('lock', 'icon icon-sm') ?></span>
        </div>
        <div class="kpi-value"><?= $e((string) ($summary['active_sessions'] ?? 0)) ?></div>
        <div class="kpi-sub">
            <?= $e((string) ($summary['expired_sessions'] ?? 0)) ?> expired &middot;
            <?= $e((string) $bookCount) ?> books cataloged
        </div>
    </article>
</section>

<!-- Production Readiness Checklist -->
<section class="card system-panel" aria-labelledby="preflight-heading">
    <div class="system-panel-head">
        <div>
            <h2 id="preflight-heading" class="section-heading">Production Readiness Checklist</h2>
            <p class="muted-text">
                <?= $e((string) ($preflight['passed'] ?? 0)) ?> passed,
                <?= $e((string) ($preflight['warnings'] ?? 0)) ?> notice(s),
                <?= $e((string) ($preflight['failed'] ?? 0)) ?> blocker(s).
                Secrets are never displayed.
            </p>
        </div>
        <form method="post" action="/system/sessions/prune" class="inline-form">
            <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
            <button type="submit" class="btn btn-outline btn-sm">
                <?= Icons::svg('refresh', 'icon icon-sm') ?>
                <span>Prune Expired Sessions</span>
            </button>
        </form>
    </div>

    <ul class="preflight-list">
        <?php foreach ($checks as $check): ?>
            <?php
            $cStatus = (string) ($check['status'] ?? 'warn');
            $cBadgeClass = match ($cStatus) {
                'pass' => 'status-pill-pass',
                'fail' => 'status-pill-fail',
                default => 'status-pill-warn',
            };
            $cBadgeText = match ($cStatus) {
                'pass' => 'Pass',
                'fail' => 'Fail',
                default => 'Notice',
            };
            ?>
            <li class="preflight-item">
                <div class="preflight-item-main">
                    <span class="status-pill <?= $e($cBadgeClass) ?>"><?= $e($cBadgeText) ?></span>
                    <strong class="preflight-label"><?= $e((string) ($check['label'] ?? '')) ?></strong>
                </div>
                <p class="preflight-detail"><?= $e((string) ($check['detail'] ?? '')) ?></p>
            </li>
        <?php endforeach; ?>
    </ul>
</section>

<!-- Backup, Verification & Restore -->
<section class="system-two-col" aria-label="Backup and restore tools">
    <article class="card system-panel">
        <h2 class="section-heading">Export &amp; Verify Snapshot</h2>
        <p class="muted-text">
            Snapshots include every book, series, author, genre, tag, collection, file manifest, reading progress,
            bookmark, highlight, note, and reading session — signed with a SHA-256 integrity digest. Ephemeral
            sessions, lockout rows, and secrets are never exported.
        </p>

        <div class="system-action-row">
            <a href="/system/backup/download" class="btn btn-primary btn-sm" download>
                <?= Icons::svg('download', 'icon icon-sm') ?>
                <span>Download Compressed (.json.gz)</span>
            </a>
            <a href="/system/backup/download?format=json" class="btn btn-outline btn-sm" download>
                <?= Icons::svg('file-text', 'icon icon-sm') ?>
                <span>Download Plain JSON</span>
            </a>
        </div>

        <hr class="system-divider">

        <h3 class="system-subheading">Verify a Backup File (Read-Only)</h3>
        <p class="muted-text">
            Upload any `.json` or `.json.gz` backup to validate its SHA-256 integrity digest, schema version, and
            foreign-key consistency without modifying your library.
        </p>

        <form method="post" action="/system/backup/verify" enctype="multipart/form-data" class="system-form">
            <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
            <label class="field-label" for="verify-backup-file">Backup file (.json or .json.gz)</label>
            <input
                type="file"
                id="verify-backup-file"
                name="backup_file"
                accept=".json,.gz,application/json,application/gzip"
                class="input-control"
                required
            >
            <div>
                <button type="submit" class="btn btn-outline btn-sm">
                    <?= Icons::svg('check', 'icon icon-sm') ?>
                    <span>Verify Integrity</span>
                </button>
            </div>
        </form>

        <?php if (is_array($verifyReport)): ?>
            <div class="system-report <?= !empty($verifyReport['ok']) ? 'system-report-pass' : 'system-report-fail' ?>">
                <div class="system-report-head">
                    <strong>
                        <?= !empty($verifyReport['ok']) ? 'Backup Verified Cleanly' : 'Backup Verification Failed' ?>
                    </strong>
                    <span class="muted-text"><?= $e((string) ($verifyReport['filename'] ?? '')) ?></span>
                </div>

                <?php if (!empty($verifyReport['errors'])): ?>
                    <ul class="system-error-list">
                        <?php foreach ($verifyReport['errors'] as $err): ?>
                            <li><?= $e((string) $err) ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <dl class="system-kv-grid">
                        <div>
                            <dt>Exported</dt>
                            <dd><?= $e((string) ($verifyReport['exported_at'] ?? 'Unknown')) ?></dd>
                        </div>
                        <div>
                            <dt>SHA-256 Digest</dt>
                            <dd><?= !empty($verifyReport['digest_valid']) ? 'Valid' : 'Invalid' ?></dd>
                        </div>
                        <div>
                            <dt>Books</dt>
                            <dd><?= $e((string) ($verifyReport['counts']['books'] ?? 0)) ?></dd>
                        </div>
                        <div>
                            <dt>Total Rows</dt>
                            <dd><?= $e((string) ($verifyReport['total_rows'] ?? 0)) ?></dd>
                        </div>
                        <div>
                            <dt>Highlights &amp; Notes</dt>
                            <dd>
                                <?= $e((string) (($verifyReport['counts']['highlights'] ?? 0) + ($verifyReport['counts']['notes'] ?? 0))) ?>
                            </dd>
                        </div>
                        <div>
                            <dt>Referenced R2 Size</dt>
                            <dd><?= $e(FileValidator::formatBytes((int) ($verifyReport['book_files_bytes'] ?? 0))) ?></dd>
                        </div>
                    </dl>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </article>

    <article class="card system-panel system-panel-danger">
        <div class="system-danger-head">
            <?= Icons::svg('alert-triangle', 'icon icon-sm') ?>
            <h2 class="section-heading">Atomic Database Restore</h2>
        </div>
        <p class="muted-text">
            Restores all 18 library tables from a verified Mythos snapshot in a single atomic transaction while keeping
            your active PIN session intact. If verification fails, the database is untouched. Book &amp; cover binary
            objects remain in your private R2 bucket (back up R2 separately via <code>rclone</code> as documented in
            <code>docs/BACKUP_RESTORE.md</code>).
        </p>

        <form method="post" action="/system/backup/restore" enctype="multipart/form-data" class="system-form">
            <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">

            <label class="field-label" for="restore-backup-file">Verified backup file (.json or .json.gz)</label>
            <input
                type="file"
                id="restore-backup-file"
                name="backup_file"
                accept=".json,.gz,application/json,application/gzip"
                class="input-control"
                required
            >

            <label class="checkbox-label">
                <input type="checkbox" name="confirm_replace" value="1" required>
                <span>I understand this replaces all current catalog metadata, collections, progress, and annotations with the snapshot.</span>
            </label>

            <label class="field-label" for="restore-confirm-phrase">Type <strong>RESTORE</strong> to confirm</label>
            <input
                type="text"
                id="restore-confirm-phrase"
                name="confirm_phrase"
                class="input-control"
                placeholder="RESTORE"
                autocomplete="off"
                required
            >

            <div>
                <button type="submit" class="btn btn-danger btn-sm">
                    <?= Icons::svg('upload', 'icon icon-sm') ?>
                    <span>Verify &amp; Restore Database</span>
                </button>
            </div>
        </form>
    </article>
</section>

<!-- Storage Integrity Audit -->
<section class="card system-panel" aria-labelledby="audit-heading">
    <div class="system-panel-head">
        <div>
            <h2 id="audit-heading" class="section-heading">Storage Integrity Audit</h2>
            <p class="muted-text">
                Cross-checks every book file and cover recorded in the database against live objects in
                <strong><?= $e($storageBackend) ?></strong> (`books/` and `covers/` prefixes).
            </p>
        </div>
        <div class="page-head-actions">
            <form method="post" action="/system/storage/audit" class="inline-form">
                <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                <button type="submit" class="btn btn-outline btn-sm"<?= !$storageConfigured ? ' disabled' : '' ?>>
                    <?= Icons::svg('search', 'icon icon-sm') ?>
                    <span>Run Storage Audit</span>
                </button>
            </form>
            <form method="post" action="/system/storage/prune" class="inline-form"
                  data-confirm-title="Prune Orphaned Storage Objects?"
                  data-confirm-message="Permanently delete unreferenced objects under books/ and covers/ that are older than 1 hour?"
                  data-confirm-accept="Prune Orphans">
                <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                <button type="submit" class="btn btn-ghost btn-sm"<?= !$storageConfigured ? ' disabled' : '' ?>>
                    <?= Icons::svg('trash', 'icon icon-sm') ?>
                    <span>Prune Old Orphans (&gt;1h)</span>
                </button>
            </form>
        </div>
    </div>

    <?php if ($auditError !== null): ?>
        <div class="alert alert-error"><?= $e($auditError) ?></div>
    <?php elseif (is_array($auditReport)): ?>
        <div class="system-report <?= !empty($auditReport['ok']) ? 'system-report-pass' : 'system-report-fail' ?>">
            <dl class="system-kv-grid">
                <div>
                    <dt>Database References</dt>
                    <dd><?= $e((string) ($auditReport['db_referenced_count'] ?? 0)) ?></dd>
                </div>
                <div>
                    <dt>Matched in Storage</dt>
                    <dd><?= $e((string) ($auditReport['matched_count'] ?? 0)) ?></dd>
                </div>
                <div>
                    <dt>Missing Objects</dt>
                    <dd><?= $e((string) count($auditReport['missing_in_storage'] ?? [])) ?></dd>
                </div>
                <div>
                    <dt>Orphaned Objects</dt>
                    <dd>
                        <?= $e((string) count($auditReport['orphaned_in_storage'] ?? [])) ?>
                        (<?= $e(FileValidator::formatBytes((int) ($auditReport['orphaned_bytes'] ?? 0))) ?>)
                    </dd>
                </div>
            </dl>

            <?php if (!empty($auditReport['missing_in_storage'])): ?>
                <h3 class="system-subheading">Missing in Storage (Restore from R2 Backup)</h3>
                <ul class="system-error-list">
                    <?php foreach ($auditReport['missing_in_storage'] as $miss): ?>
                        <li>
                            <strong><?= $e((string) $miss['title']) ?></strong>
                            (<?= $e((string) $miss['type']) ?>) — <code><?= $e((string) $miss['key']) ?></code>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <?php if (!empty($auditReport['orphaned_in_storage'])): ?>
                <h3 class="system-subheading">Orphaned Objects in Storage</h3>
                <ul class="system-orphan-list">
                    <?php foreach ($auditReport['orphaned_in_storage'] as $orp): ?>
                        <li>
                            <code><?= $e((string) $orp['key']) ?></code>
                            <span class="muted-text">(<?= $e(FileValidator::formatBytes((int) $orp['size'])) ?>)</span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <p class="muted-text">Click <strong>Run Storage Audit</strong> to compare database references with live storage objects.</p>
    <?php endif; ?>
</section>

<!-- Telegram Bot Ingestion (Forward Books to Library) -->
<section class="card system-panel" id="telegram-bot-panel" aria-labelledby="telegram-bot-heading">
    <div class="system-panel-head">
        <div>
            <h2 id="telegram-bot-heading" class="section-heading">Telegram Bot Ingestion</h2>
            <p class="muted-text">
                Forward ebook files (<strong>EPUB, PDF, CBZ, CBR, MOBI, TXT</strong> &mdash; up to 20 MB) to your private Telegram bot
                to extract metadata &amp; covers and upload them straight into Mythos Library.
            </p>
        </div>
        <div class="page-head-actions">
            <span class="status-pill <?= $telegramConfigured ? 'status-pill-pass' : 'status-pill-warn' ?>">
                <?= $telegramConfigured ? 'Configured' : 'Not Configured' ?>
            </span>
            <form method="post" action="/system/telegram/status" class="inline-form">
                <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                <button type="submit" class="btn btn-outline btn-sm"<?= !$telegramConfigured ? ' disabled' : '' ?>>
                    <?= Icons::svg('refresh', 'icon icon-sm') ?>
                    <span>Check Bot Status</span>
                </button>
            </form>
            <form method="post" action="/system/telegram/register" class="inline-form">
                <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                <button type="submit" class="btn btn-primary btn-sm"<?= !$telegramConfigured ? ' disabled' : '' ?>>
                    <?= Icons::svg('send', 'icon icon-sm') ?>
                    <span>Register Webhook</span>
                </button>
            </form>
            <form method="post" action="/system/telegram/remove" class="inline-form"
                  data-confirm-title="Remove Telegram Webhook?"
                  data-confirm-message="Disconnect your Telegram bot from this library? Forwarded files will no longer be imported until re-registered."
                  data-confirm-accept="Remove Webhook">
                <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                <button type="submit" class="btn btn-ghost btn-sm"<?= !$telegramHasToken ? ' disabled' : '' ?>>
                    <?= Icons::svg('x', 'icon icon-sm') ?>
                    <span>Remove Webhook</span>
                </button>
            </form>
        </div>
    </div>

    <dl class="system-kv-grid">
        <div>
            <dt>Bot Token</dt>
            <dd><?= $telegramHasToken ? 'Configured (hidden)' : 'Missing TELEGRAM_BOT_TOKEN' ?></dd>
        </div>
        <div>
            <dt>Allowed Telegram Users</dt>
            <dd><?= $telegramAllowedCount > 0 ? $e((string) $telegramAllowedCount) . ' allowlisted ID(s)' : 'Missing TELEGRAM_ALLOWED_USER_ID' ?></dd>
        </div>
        <div>
            <dt>Webhook Secret</dt>
            <dd><?= $telegramHasCustomSecret ? 'Custom TELEGRAM_WEBHOOK_SECRET' : 'Auto-derived from APP_KEY' ?></dd>
        </div>
        <div>
            <dt>Webhook Endpoint</dt>
            <dd><code><?= $e($telegramWebhookUrl) ?></code></dd>
        </div>
    </dl>

    <?php if ($telegramError !== null): ?>
        <div class="alert alert-error mt-1"><?= $e($telegramError) ?></div>
    <?php elseif (is_array($telegramReport)): ?>
        <div class="system-report mt-1 <?= !empty($telegramReport['ok']) ? 'system-report-pass' : 'system-report-fail' ?>">
            <dl class="system-kv-grid">
                <div>
                    <dt>Bot Identity</dt>
                    <dd>
                        <strong><?= $e((string) ($telegramReport['bot_username'] ?? 'Unknown')) ?></strong>
                        (<?= $e((string) ($telegramReport['bot_name'] ?? '')) ?>)
                    </dd>
                </div>
                <div>
                    <dt>Registered Webhook</dt>
                    <dd>
                        <?php if (!empty($telegramReport['webhook_url'])): ?>
                            <code><?= $e((string) $telegramReport['webhook_url']) ?></code>
                            <?= !empty($telegramReport['url_matches']) ? '(Matches)' : '(Mismatch — click Register Webhook)' ?>
                        <?php else: ?>
                            Not registered yet &mdash; click <strong>Register Webhook</strong>
                        <?php endif; ?>
                    </dd>
                </div>
                <div>
                    <dt>Pending Updates</dt>
                    <dd><?= $e((string) ($telegramReport['pending_update_count'] ?? 0)) ?></dd>
                </div>
                <div>
                    <dt>Last Telegram Error</dt>
                    <dd><?= !empty($telegramReport['last_error_message']) ? $e((string) $telegramReport['last_error_message']) : 'None' ?></dd>
                </div>
            </dl>
        </div>
    <?php elseif (!$telegramConfigured): ?>
        <p class="muted-text mt-1">
            To enable: (1) create a bot with <code>@BotFather</code> for <code>TELEGRAM_BOT_TOKEN</code>,
            (2) get your numeric user ID (e.g. via <code>@userinfobot</code>) for <code>TELEGRAM_ALLOWED_USER_ID</code>,
            (3) add both env vars on Render, then click <strong>Register Webhook</strong> above.
        </p>
    <?php else: ?>
        <p class="muted-text mt-1">
            Click <strong>Register Webhook</strong> once after deploying to connect Telegram to this server, or
            <strong>Check Bot Status</strong> to verify the active webhook. Optional captions support
            <code>#tags</code> and <code>status:reading</code>.
        </p>
    <?php endif; ?>
</section>

<!-- Offline Device Storage (This Browser Only — Opt-In IndexedDB Cache) -->
<section class="card system-panel" id="offline-storage-panel" aria-labelledby="offline-storage-heading">
    <div class="system-panel-head">
        <div>
            <h2 id="offline-storage-heading" class="section-heading">Offline Device Storage (This Browser)</h2>
            <p class="muted-text">
                Books are only stored locally on this device when you explicitly tap <strong>Pin Offline</strong> on a book&rsquo;s page.
                Note: pinned files live in this browser&rsquo;s IndexedDB for offline reading on this device; use <strong>Clear All Offline Data</strong> on shared devices.
            </p>
        </div>
        <div class="page-head-actions">
            <button type="button" id="clear-offline-data-btn" class="btn btn-danger-outline btn-sm" disabled>
                <?= Icons::svg('trash', 'icon icon-sm') ?>
                <span>Clear All Offline Data</span>
            </button>
        </div>
    </div>

    <dl class="system-kv-grid" id="offline-storage-stats">
        <div>
            <dt>Pinned Books</dt>
            <dd id="offline-stat-count">Checking&hellip;</dd>
        </div>
        <div>
            <dt>Local Cache Size</dt>
            <dd id="offline-stat-size">&mdash;</dd>
        </div>
        <div>
            <dt>Pending Progress Sync</dt>
            <dd id="offline-stat-pending">&mdash;</dd>
        </div>
    </dl>

    <div id="offline-storage-message" class="field-hint mt-sm" role="status" aria-live="polite" hidden></div>
    <ul id="offline-pinned-list" class="preflight-list mt-1" hidden></ul>
</section>

<!-- Mobile App & Connected Devices -->
<?php
$mobileTokenRows = is_array($mobileTokens ?? null) ? $mobileTokens : [];
$serverUrlDisplay = is_string($mobileServerUrl ?? null) ? $mobileServerUrl : '';
?>
<section class="card system-panel" id="mobile-devices-panel" aria-labelledby="mobile-devices-heading">
    <div class="system-panel-head">
        <div>
            <h2 id="mobile-devices-heading" class="section-heading">Mobile App &amp; Connected Devices</h2>
            <p class="muted-text">
                Connect the native Android app using your server URL below and your 6-digit PIN. Tokens are stored hashed on the server and can be revoked immediately.
            </p>
        </div>
        <?php if ($mobileTokenRows !== []): ?>
            <form method="post"
                  action="/system/mobile-tokens/revoke-all"
                  class="inline-form"
                  data-confirm-title="Disconnect All Mobile Devices?"
                  data-confirm-message="This will immediately sign out every connected mobile device until you unlock them again with your 6-digit PIN."
                  data-confirm-accept="Disconnect All">
                <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                <button type="submit" class="btn btn-danger btn-sm">
                    <span>Disconnect All Devices</span>
                </button>
            </form>
        <?php endif; ?>
    </div>

    <?php if ($serverUrlDisplay !== ''): ?>
        <dl class="system-kv-grid">
            <div>
                <dt>Server URL for Mobile App</dt>
                <dd><code><?= $e($serverUrlDisplay) ?></code></dd>
            </div>
            <div>
                <dt>API Version</dt>
                <dd><code>/api/v1</code> (Bearer Token)</dd>
            </div>
            <div>
                <dt>Connected Devices</dt>
                <dd><?= $e((string) count($mobileTokenRows)) ?></dd>
            </div>
        </dl>
    <?php endif; ?>

    <?php if ($mobileTokenRows === []): ?>
        <p class="muted-text mt-sm">No mobile devices are currently connected.</p>
    <?php else: ?>
        <div class="audit-log-table-wrap mt-1">
            <table class="audit-log-table">
                <thead>
                    <tr>
                        <th scope="col">Device</th>
                        <th scope="col">Platform</th>
                        <th scope="col">App Version</th>
                        <th scope="col">Last Active</th>
                        <th scope="col">Expires</th>
                        <th scope="col">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($mobileTokenRows as $tok): ?>
                        <?php
                        $tokId = (int) ($tok['id'] ?? 0);
                        $tokLast = (string) ($tok['last_used_at'] ?? $tok['created_at'] ?? '');
                        $tokExp = (string) ($tok['expires_at'] ?? '');
                        ?>
                        <tr>
                            <td><strong><?= $e((string) ($tok['device_name'] ?? 'Mobile Device')) ?></strong></td>
                            <td><code><?= $e((string) ($tok['device_platform'] ?? 'android')) ?></code></td>
                            <td><?= !empty($tok['app_version']) ? $e((string) $tok['app_version']) : '&mdash;' ?></td>
                            <td><time datetime="<?= $e($tokLast) ?>" data-utc="<?= $e($tokLast) ?>"><?= $e($tokLast) ?> UTC</time></td>
                            <td><time datetime="<?= $e($tokExp) ?>" data-utc="<?= $e($tokExp) ?>"><?= $e($tokExp) ?> UTC</time></td>
                            <td>
                                <form method="post"
                                      action="/system/mobile-tokens/<?= $e((string) $tokId) ?>/revoke"
                                      class="inline-form"
                                      data-confirm-title="Revoke Device Access?"
                                      data-confirm-message="This will immediately sign out <?= $e((string) ($tok['device_name'] ?? 'this device')) ?> until you unlock it again with your 6-digit PIN."
                                      data-confirm-accept="Revoke">
                                    <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
                                    <button type="submit" class="btn btn-outline btn-sm">Revoke</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<!-- Security Audit Log -->
<?php $auditRows = is_array($auditLogs ?? null) ? $auditLogs : []; ?>
<section class="card system-panel" id="security-audit-log-panel" aria-labelledby="audit-log-heading">
    <div class="system-panel-head">
        <div>
            <h2 id="audit-log-heading" class="section-heading">Security Audit Log</h2>
            <p class="muted-text">
                Recent authentication, deletion, backup, and webhook events recorded server-side (latest 25 entries; IPs are keyed-HMAC hashed and secrets are never logged).
            </p>
        </div>
    </div>

    <?php if ($auditRows === []): ?>
        <p class="muted-text">No security audit events recorded yet.</p>
    <?php else: ?>
        <div class="audit-log-table-wrap">
            <table class="audit-log-table">
                <thead>
                    <tr>
                        <th scope="col">Time</th>
                        <th scope="col">Event</th>
                        <th scope="col">Outcome</th>
                        <th scope="col">Target</th>
                        <th scope="col">Request ID</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($auditRows as $ev): ?>
                        <?php
                        $evOutcome = (string) ($ev['outcome'] ?? 'ok');
                        $evClass = match ($evOutcome) {
                            'ok' => 'status-pill-pass',
                            'denied', 'blocked', 'error', 'invalid' => 'status-pill-fail',
                            default => 'status-pill-warn',
                        };
                        $evTs = (string) ($ev['created_at'] ?? '');
                        ?>
                        <tr>
                            <td><time datetime="<?= $e($evTs) ?>" data-utc="<?= $e($evTs) ?>"><?= $e($evTs) ?> UTC</time></td>
                            <td><code><?= $e((string) ($ev['event_type'] ?? '')) ?></code></td>
                            <td><span class="<?= $evClass ?>"><?= $e(strtoupper($evOutcome)) ?></span></td>
                            <td><?= !empty($ev['target']) ? $e((string) $ev['target']) : '&mdash;' ?></td>
                            <td><code><?= $e(substr((string) ($ev['request_id'] ?? ''), 0, 12)) ?></code></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<!-- Privacy, Data Handling & Complete Library Erasure -->
<section class="card system-panel system-danger-zone" id="privacy-data-panel" aria-labelledby="privacy-data-heading">
    <h2 id="privacy-data-heading" class="section-heading">Privacy, External Services &amp; Data Control</h2>
    <p class="muted-text">
        Mythos Library is a self-hosted personal archive with <strong>zero analytics, zero tracking scripts, and zero third-party ads</strong>.
        Optional outbound network calls occur only when you invoke them:
    </p>
    <ul class="privacy-disclosure-list">
        <li><strong>Metadata Lookup (Google Books &amp; Open Library):</strong> Only sends the title, author, or ISBN you explicitly search on the Edit Book screen.</li>
        <li><strong>Cloudflare R2 &amp; TiDB / MySQL:</strong> Stores your encrypted-in-transit library metadata and private book binaries under your own cloud accounts.</li>
        <li><strong>Telegram Bot Ingestion (optional):</strong> Receives files you forward to your private Telegram bot and replies via Telegram Bot API.</li>
        <li><strong>Open-Source Notices:</strong> Vendored reader engines (PDF.js Apache-2.0, Foliate-js MIT, zip.js BSD-3-Clause, fflate MIT) and Lucide icons (ISC) are documented in <code>public/assets/vendor/THIRD_PARTY_LICENSES.md</code>.</li>
    </ul>

    <details class="mt-1">
        <summary class="field-label">Danger Zone: Erase Entire Library Data &amp; Stored Files</summary>
        <p class="muted-text mt-sm">
            Permanently deletes all 18 library tables (books, annotations, reading history, collections, settings) and removes all book &amp; cover files from storage.
            Download a backup snapshot first if you want a copy.
        </p>
        <form method="post" action="/system/library/erase" class="system-form mt-sm">
            <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
            <label class="checkbox-label">
                <input type="checkbox" name="confirm_erase" value="1" required>
                <span>I understand this permanently erases my entire library and cannot be undone.</span>
            </label>
            <label class="field-label" for="erase-confirm-phrase">Type <strong>ERASE</strong> to confirm</label>
            <input type="text" id="erase-confirm-phrase" name="confirm_phrase" class="input-control" placeholder="ERASE" autocomplete="off" required>
            <label class="field-label" for="erase-confirm-pin">Confirm your 6-digit PIN</label>
            <input type="password" id="erase-confirm-pin" name="confirm_pin" class="input-control" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="off" required>
            <div>
                <button type="submit" class="btn btn-danger btn-sm">
                    <?= Icons::svg('trash', 'icon icon-sm') ?>
                    <span>Erase Entire Library</span>
                </button>
            </div>
        </form>
    </details>
</section>
