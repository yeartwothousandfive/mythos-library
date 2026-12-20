<?php

declare(strict_types=1);

namespace Mythos\Controllers;

use Mythos\Config\Config;
use Mythos\Core\AuditLogger;
use Mythos\Core\Auth;
use Mythos\Core\Csrf;
use Mythos\Core\Flash;
use Mythos\Core\Logger;
use Mythos\Core\MobileAuth;
use Mythos\Core\RateLimiter;
use Mythos\Core\Request;
use Mythos\Core\Response;
use Mythos\Core\View;
use Mythos\Repositories\BookRepository;
use Mythos\Services\BackupService;
use Mythos\Services\FileValidator;
use Mythos\Services\PreflightService;
use Mythos\Services\TelegramBotService;
use Mythos\Storage\StorageInterface;
use PDO;
use Throwable;

/**
 * Phase 6 — Production Diagnostics, Backup/Restore Verification, Storage Audit & Maintenance.
 * Strictly PIN-protected behind Router's authentication guard.
 */
final class SystemController
{
    private const MAX_BACKUP_UPLOAD_BYTES = 26214400; // 25 MB max JSON/GZIP metadata backup upload

    private Config $config;
    private PDO $pdo;
    private Auth $auth;
    private BookRepository $books;
    private StorageInterface $storage;
    private BackupService $backup;
    private PreflightService $preflight;
    private TelegramBotService $telegram;
    private View $view;
    private ?AuditLogger $audit;
    private ?RateLimiter $rateLimiter;
    private ?MobileAuth $mobileAuth;

    public function __construct(
        Config $config,
        PDO $pdo,
        Auth $auth,
        BookRepository $books,
        StorageInterface $storage,
        View $view,
        ?BackupService $backup = null,
        ?PreflightService $preflight = null,
        ?TelegramBotService $telegram = null,
        ?AuditLogger $audit = null,
        ?RateLimiter $rateLimiter = null,
        ?MobileAuth $mobileAuth = null
    ) {
        $this->config = $config;
        $this->pdo = $pdo;
        $this->auth = $auth;
        $this->books = $books;
        $this->storage = $storage;
        $this->view = $view;
        $this->backup = $backup ?? new BackupService();
        $this->preflight = $preflight ?? new PreflightService();
        $this->telegram = $telegram ?? new TelegramBotService($config->telegramBotToken());
        $this->audit = $audit;
        $this->rateLimiter = $rateLimiter;
        $this->mobileAuth = $mobileAuth;
    }

    /**
     * GET /system — System Diagnostics, Backup/Restore & Storage Integrity page.
     */
    public function index(Request $request): Response
    {
        return $this->renderSystemPage($request);
    }

    /**
     * GET /system/backup/download[?format=json|gz] — Downloads a verified snapshot of the library database.
     */
    public function downloadBackup(Request $request): Response
    {
        if ($this->rateLimiter !== null) {
            $rl = $this->rateLimiter->consumeBucket('system_backup', $request->clientIp(), 15, 60);
            if (!$rl['allowed']) {
                Flash::set('error', 'Too many backup requests. Please wait a minute and try again.');
                return Response::redirect('/system');
            }
        }

        $wantPlain = strtolower((string) ($request->query('format') ?? 'gz')) === 'json';
        $useGzip = !$wantPlain && function_exists('gzencode');

        $snapshot = $this->backup->exportSnapshot($this->pdo, [
            'app_env' => $this->config->appEnv(),
            'storage_backend' => $this->storage->backendName(),
        ], $this->config->appKey());
        $bytes = BackupService::encodeSnapshot($snapshot, $useGzip);

        $stamp = gmdate('Ymd-His');
        $ext = $useGzip ? 'json.gz' : 'json';
        $filename = "mythos-library-backup-{$stamp}.{$ext}";
        $mime = $useGzip ? 'application/gzip' : 'application/json; charset=UTF-8';

        $this->audit?->record('backup.download', 'ok', $request->clientIp(), $filename, [
            'format' => $ext,
            'books' => (int) ($snapshot['counts']['books'] ?? 0),
        ]);

        return Response::binary($bytes, $mime, [
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'X-Backup-SHA256' => (string) $snapshot['integrity_sha256'],
        ]);
    }

    /**
     * POST /system/backup/verify — Non-destructively verifies an uploaded backup file.
     */
    public function verifyBackup(Request $request): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            Flash::set('error', 'Security token expired. Please try again.');
            return Response::redirect('/system');
        }

        $upload = $this->readUploadedBackup($request);
        if ($upload['error'] !== null) {
            Flash::set('error', $upload['error']);
            return Response::redirect('/system');
        }

        try {
            $snapshot = BackupService::decodeSnapshot((string) $upload['bytes']);
            $report = $this->backup->verifySnapshot($snapshot, $this->config->appKey());
            $report['filename'] = $upload['filename'];
            $this->audit?->record('backup.verify', $report['ok'] ? 'ok' : 'invalid', $request->clientIp(), (string) $upload['filename']);
        } catch (Throwable $e) {
            Logger::warning('backup.verify_error', $e->getMessage());
            $report = [
                'ok' => false,
                'filename' => $upload['filename'],
                'format' => 'invalid',
                'exported_at' => '',
                'digest_valid' => false,
                'hmac_valid' => null,
                'counts' => [],
                'total_rows' => 0,
                'storage_objects' => 0,
                'book_files_bytes' => 0,
                'errors' => [Logger::scrub($e->getMessage())],
                'warnings' => [],
            ];
            $this->audit?->record('backup.verify', 'error', $request->clientIp(), (string) $upload['filename']);
        }

        return $this->renderSystemPage($request, verifyReport: $report);
    }

    /**
     * POST /system/backup/restore — Atomically restores a verified backup after explicit confirmation.
     */
    public function restoreBackup(Request $request): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            Flash::set('error', 'Security token expired. Restore aborted.');
            return Response::redirect('/system');
        }

        $confirmCheck = $request->post('confirm_replace') === '1';
        $confirmWord = strtoupper(trim((string) ($request->post('confirm_phrase') ?? '')));
        if (!$confirmCheck || $confirmWord !== 'RESTORE') {
            Flash::set('error', 'Restore cancelled: tick the confirmation box and type RESTORE to proceed.');
            return Response::redirect('/system');
        }

        $upload = $this->readUploadedBackup($request);
        if ($upload['error'] !== null) {
            Flash::set('error', $upload['error']);
            return Response::redirect('/system');
        }

        try {
            $snapshot = BackupService::decodeSnapshot((string) $upload['bytes']);
            $result = $this->backup->restoreSnapshot($this->pdo, $snapshot, false);

            if (!$result['ok']) {
                $this->audit?->record('backup.restore', 'denied', $request->clientIp(), (string) $upload['filename']);
                Flash::set('error', 'Backup verification failed — database was not modified: ' . implode(' ', $result['errors']));
                return Response::redirect('/system');
            }

            $booksCount = (int) ($result['verified_counts']['books'] ?? 0);
            $totalRows = (int) $result['total_rows'];
            $this->audit?->record('backup.restore', 'ok', $request->clientIp(), (string) $upload['filename'], [
                'books' => $booksCount,
                'total_rows' => $totalRows,
            ]);
            Flash::set(
                'success',
                sprintf(
                    'Library restored and verified cleanly: %d book(s), %d total database row(s). Run a Storage Integrity Audit below to confirm all R2 files are present.',
                    $booksCount,
                    $totalRows
                )
            );
        } catch (Throwable $e) {
            Logger::error('backup.restore_failed', $e->getMessage());
            $this->audit?->record('backup.restore', 'error', $request->clientIp(), (string) $upload['filename']);
            Flash::set('error', 'Restore failed safely (no partial changes applied). Reference ID: ' . Logger::requestId());
        }

        return Response::redirect('/system');
    }

    /**
     * POST /system/storage/audit — Compares database records against live storage objects.
     */
    public function auditStorage(Request $request): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            Flash::set('error', 'Security token expired. Please try again.');
            return Response::redirect('/system');
        }

        $auditError = null;
        $auditReport = null;

        if (!$this->storage->isConfigured()) {
            $auditError = 'Storage backend is not configured yet.';
        } else {
            try {
                $auditReport = $this->backup->auditStorage($this->pdo, $this->storage);
            } catch (Throwable $e) {
                Logger::error('storage.audit_failed', $e->getMessage());
                $auditError = 'Storage audit could not complete. Check server logs (Ref: ' . Logger::requestId() . ').';
            }
        }

        return $this->renderSystemPage($request, auditReport: $auditReport, auditError: $auditError);
    }

    /**
     * POST /system/storage/prune — Deletes unreferenced storage objects older than 1 hour.
     */
    public function pruneOrphans(Request $request): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            Flash::set('error', 'Security token expired. Please try again.');
            return Response::redirect('/system');
        }

        if (!$this->storage->isConfigured()) {
            Flash::set('error', 'Storage backend is not configured.');
            return Response::redirect('/system');
        }

        try {
            $result = $this->backup->pruneOrphanedObjects($this->pdo, $this->storage, 3600);
            $this->audit?->record('storage.prune', 'ok', $request->clientIp(), 'storage', [
                'deleted' => $result['deleted_count'],
                'reclaimed_bytes' => $result['reclaimed_bytes'],
            ]);
            if ($result['deleted_count'] === 0 && $result['skipped_recent_count'] === 0) {
                Flash::set('info', 'No orphaned storage objects were found.');
            } elseif ($result['deleted_count'] === 0 && $result['skipped_recent_count'] > 0) {
                Flash::set(
                    'info',
                    sprintf(
                        'Skipped %d recent unreferenced object(s) (< 1 hour old) to protect in-progress uploads.',
                        $result['skipped_recent_count']
                    )
                );
            } else {
                Flash::set(
                    'success',
                    sprintf(
                        'Removed %d orphaned storage object(s), reclaiming %s.',
                        $result['deleted_count'],
                        FileValidator::formatBytes($result['reclaimed_bytes'])
                    )
                );
            }
        } catch (Throwable $e) {
            Logger::error('storage.prune_failed', $e->getMessage());
            Flash::set('error', 'Could not prune orphaned storage objects. Check server logs (Ref: ' . Logger::requestId() . ').');
        }

        return Response::redirect('/system');
    }

    /**
     * POST /system/sessions/prune — Deletes expired rows from the sessions table.
     */
    public function pruneSessions(Request $request): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            Flash::set('error', 'Security token expired. Please try again.');
            return Response::redirect('/system');
        }

        try {
            $removed = $this->auth->pruneExpiredSessions();
            Flash::set(
                'success',
                $removed > 0
                    ? "Removed {$removed} expired session record(s)."
                    : 'No expired sessions needed cleanup.'
            );
        } catch (Throwable $e) {
            error_log('[Mythos Session Prune] ' . $e->getMessage());
            Flash::set('error', 'Failed to prune expired sessions.');
        }

        return Response::redirect('/system');
    }

    /**
     * POST /system/telegram/status — Queries Telegram getMe + getWebhookInfo for live diagnostics.
     */
    public function telegramStatus(Request $request): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            Flash::set('error', 'Security token expired. Please try again.');
            return Response::redirect('/system');
        }

        if (!$this->config->isTelegramConfigured()) {
            return $this->renderSystemPage(
                $request,
                telegramError: 'Telegram Bot is not fully configured yet. Set TELEGRAM_BOT_TOKEN and TELEGRAM_ALLOWED_USER_ID in your environment.'
            );
        }

        try {
            $me = $this->telegram->getMe();
            $webhook = $this->telegram->getWebhookInfo();
            $expectedUrl = $this->config->telegramWebhookUrl();
            $liveUrl = trim((string) ($webhook['url'] ?? ''));

            $report = [
                'ok' => $liveUrl !== '' && $liveUrl === $expectedUrl && empty($webhook['last_error_message']),
                'bot_username' => isset($me['username']) ? '@' . (string) $me['username'] : 'Unknown',
                'bot_name' => (string) ($me['first_name'] ?? 'Mythos Bot'),
                'webhook_url' => $liveUrl,
                'expected_url' => $expectedUrl,
                'url_matches' => $liveUrl !== '' && $liveUrl === $expectedUrl,
                'pending_update_count' => (int) ($webhook['pending_update_count'] ?? 0),
                'last_error_message' => isset($webhook['last_error_message']) && is_string($webhook['last_error_message'])
                    ? $webhook['last_error_message']
                    : null,
            ];

            return $this->renderSystemPage($request, telegramReport: $report);
        } catch (Throwable $e) {
            $safeErr = TelegramBotService::maskToken($e->getMessage(), $this->config->telegramBotToken());
            error_log('[Mythos Telegram Status] ' . $safeErr);
            return $this->renderSystemPage($request, telegramError: 'Could not query Telegram Bot API: ' . $safeErr);
        }
    }

    /**
     * POST /system/telegram/register — Registers the HTTPS webhook and bot commands with Telegram.
     */
    public function telegramRegisterWebhook(Request $request): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            Flash::set('error', 'Security token expired. Please try again.');
            return Response::redirect('/system');
        }

        if (!$this->config->isTelegramConfigured()) {
            Flash::set('error', 'Set TELEGRAM_BOT_TOKEN and TELEGRAM_ALLOWED_USER_ID before registering the webhook.');
            return Response::redirect('/system');
        }

        $webhookUrl = $this->config->telegramWebhookUrl();
        $secret = $this->config->telegramWebhookSecret();

        try {
            $this->telegram->setWebhook($webhookUrl, $secret);
            $commandsOk = false;
            try {
                $commandsOk = $this->telegram->setMyCommands();
            } catch (Throwable) {
                // Non-fatal: webhook registration succeeded
            }

            $this->audit?->record('telegram.webhook_register', 'ok', $request->clientIp(), $webhookUrl);
            Flash::set(
                'success',
                sprintf(
                    'Telegram webhook registered at %s%s. Forward any EPUB/PDF to your bot to import it!',
                    $webhookUrl,
                    $commandsOk ? ' (bot commands synced)' : ''
                )
            );
        } catch (Throwable $e) {
            $safeErr = TelegramBotService::maskToken($e->getMessage(), $this->config->telegramBotToken());
            Logger::error('telegram.register_failed', $safeErr);
            $this->audit?->record('telegram.webhook_register', 'error', $request->clientIp(), $webhookUrl);
            Flash::set('error', 'Failed to register Telegram webhook: ' . $safeErr);
        }

        return Response::redirect('/system');
    }

    /**
     * POST /system/telegram/remove — Deletes the registered webhook from Telegram.
     */
    public function telegramRemoveWebhook(Request $request): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            Flash::set('error', 'Security token expired. Please try again.');
            return Response::redirect('/system');
        }

        if ($this->config->telegramBotToken() === '') {
            Flash::set('error', 'TELEGRAM_BOT_TOKEN is not configured.');
            return Response::redirect('/system');
        }

        try {
            $this->telegram->deleteWebhook(false);
            $this->audit?->record('telegram.webhook_remove', 'ok', $request->clientIp(), 'telegram');
            Flash::set('success', 'Telegram webhook removed. Your bot will stop sending updates to Mythos Library.');
        } catch (Throwable $e) {
            $safeErr = TelegramBotService::maskToken($e->getMessage(), $this->config->telegramBotToken());
            Logger::error('telegram.remove_failed', $safeErr);
            Flash::set('error', 'Failed to remove Telegram webhook: ' . $safeErr);
        }

        return Response::redirect('/system');
    }

    /**
     * POST /system/library/erase — Complete library erasure (GDPR/user data control).
     * Requires explicit checkbox, typing ERASE, and verifying the owner's 6-digit PIN.
     */
    public function eraseLibrary(Request $request): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            Flash::set('error', 'Security token expired. Erasure cancelled.');
            return Response::redirect('/system');
        }

        $confirmCheck = $request->post('confirm_erase') === '1';
        $confirmPhrase = strtoupper(trim((string) ($request->post('confirm_phrase') ?? '')));
        $pin = trim((string) ($request->post('confirm_pin') ?? ''));
        $pinHash = $this->config->pinHash();

        if (!$confirmCheck || $confirmPhrase !== 'ERASE') {
            Flash::set('error', 'Erasure cancelled: tick the confirmation box and type ERASE to proceed.');
            return Response::redirect('/system');
        }

        if ($this->rateLimiter !== null) {
            $rl = $this->rateLimiter->consumeBucket('library_erase', $request->clientIp(), 5, 300);
            if (!$rl['allowed']) {
                Flash::set('error', 'Too many erasure attempts. Please wait a few minutes before retrying.');
                return Response::redirect('/system');
            }
            $lockedSecs = $this->rateLimiter->remainingLockoutSeconds();
            if ($lockedSecs > 0) {
                Flash::set('error', "PIN verification is temporarily locked ({$lockedSecs}s remaining).");
                return Response::redirect('/system');
            }
        }

        if ($pinHash === null || preg_match('/^\d{6}$/', $pin) !== 1 || !password_verify($pin, $pinHash)) {
            $this->rateLimiter?->recordFailure($request->clientIp());
            $this->audit?->record('library.erase', 'denied', $request->clientIp(), 'library');
            Flash::set('error', 'Erasure cancelled: your 6-digit PIN did not match.');
            return Response::redirect('/system');
        }

        try {
            $result = $this->backup->eraseAllLibraryData($this->pdo, $this->storage);
            $this->audit?->record('library.erase', 'ok', $request->clientIp(), 'library', $result);
            $failedNote = $result['failed_objects'] > 0
                ? sprintf(' (%d storage object(s) could not be deleted — run Storage Audit to retry.)', $result['failed_objects'])
                : '';
            Flash::set(
                $result['failed_objects'] > 0 ? 'warning' : 'success',
                sprintf(
                    'Library completely erased: removed %d database row(s) and %d stored file(s).%s',
                    $result['deleted_rows'],
                    $result['deleted_objects'],
                    $failedNote
                )
            );
        } catch (Throwable $e) {
            Logger::error('library.erase_failed', $e->getMessage());
            $this->audit?->record('library.erase', 'error', $request->clientIp(), 'library');
            Flash::set('error', 'Library erasure failed safely. Reference ID: ' . Logger::requestId());
        }

        return Response::redirect('/system');
    }

    /**
     * POST /system/mobile-tokens/{id}/revoke — Revokes a single native mobile device token.
     *
     * @param array<string, string> $params
     */
    public function revokeMobileToken(Request $request, array $params): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            Flash::set('error', 'Security token expired. Please try again.');
            return Response::redirect('/system');
        }

        $rawId = trim((string) ($params['id'] ?? ''));
        $tokenId = (ctype_digit($rawId) && strlen($rawId) <= 18) ? (int) $rawId : 0;
        if ($tokenId > 0 && $this->mobileAuth?->revokeToken($tokenId, $request->clientIp())) {
            Flash::set('success', 'Disconnected mobile device token.');
        } else {
            Flash::set('warning', 'Device token was already revoked or not found.');
        }

        return Response::redirect('/system#mobile-devices-panel');
    }

    /**
     * POST /system/mobile-tokens/revoke-all — Revokes every active mobile device token.
     */
    public function revokeAllMobileTokens(Request $request): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            Flash::set('error', 'Security token expired. Please try again.');
            return Response::redirect('/system');
        }

        $count = $this->mobileAuth?->revokeAllTokens($request->clientIp()) ?? 0;
        Flash::set('success', sprintf('Disconnected %d mobile device token(s).', $count));
        return Response::redirect('/system#mobile-devices-panel');
    }

    /**
     * @param array<string, mixed>|null $verifyReport
     * @param array<string, mixed>|null $auditReport
     * @param array<string, mixed>|null $telegramReport
     */
    private function renderSystemPage(
        Request $request,
        ?array $verifyReport = null,
        ?array $auditReport = null,
        ?string $auditError = null,
        ?array $telegramReport = null,
        ?string $telegramError = null
    ): Response {
        $preflight = $this->preflight->run(
            $this->config,
            $this->pdo,
            $this->storage,
            $request->isHttps(),
            false
        );

        $usedBytes = 0;
        $bookCount = 0;
        try {
            $usedBytes = $this->books->totalStorageUsedBytes();
            $bookCount = $this->books->countBooks();
        } catch (Throwable) {
            // Non-fatal
        }

        $maxBytes = $this->config->r2MaxStorageBytes();
        $percentUsed = $maxBytes > 0 ? min(100.0, round(($usedBytes / $maxBytes) * 100, 1)) : 0.0;

        $html = $this->view->render('system/index', [
            'pageTitle' => 'System & Backup — Mythos Library',
            'activeNav' => 'system',
            'csrfToken' => Csrf::token(),
            'sessionIdleMinutes' => $this->config->sessionIdleMinutes(),
            'flashes' => Flash::consume(),
            'extraScripts' => ['/assets/js/system-offline.js'],
            'preflight' => $preflight,
            'bookCount' => $bookCount,
            'usedBytes' => $usedBytes,
            'maxBytes' => $maxBytes,
            'percentUsed' => $percentUsed,
            'storageConfigured' => $this->storage->isConfigured(),
            'storageBackend' => $this->storage->backendName(),
            'verifyReport' => $verifyReport,
            'auditReport' => $auditReport,
            'auditError' => $auditError,
            'auditLogs' => $this->audit?->recent(25) ?? [],
            'telegramConfigured' => $this->config->isTelegramConfigured(),
            'telegramHasToken' => $this->config->telegramBotToken() !== '',
            'telegramAllowedCount' => count($this->config->telegramAllowedUserIds()),
            'telegramHasCustomSecret' => $this->config->hasCustomTelegramWebhookSecret(),
            'telegramWebhookUrl' => $this->config->telegramWebhookUrl(),
            'telegramReport' => $telegramReport,
            'telegramError' => $telegramError,
            'mobileTokens' => $this->mobileAuth?->listActiveTokens() ?? [],
            'mobileServerUrl' => $this->config->appUrl(),
        ], 'layouts/base');

        return Response::html($html);
    }

    /**
     * @return array{bytes: ?string, filename: string, error: ?string}
     */
    private function readUploadedBackup(Request $request): array
    {
        $file = $request->file('backup_file');
        if ($file === null || !isset($file['error'])) {
            return ['bytes' => null, 'filename' => '', 'error' => 'Please choose a .json or .json.gz backup file.'];
        }

        $errCode = (int) $file['error'];
        if ($errCode === UPLOAD_ERR_NO_FILE) {
            return ['bytes' => null, 'filename' => '', 'error' => 'Please choose a .json or .json.gz backup file.'];
        }
        if ($errCode !== UPLOAD_ERR_OK) {
            return ['bytes' => null, 'filename' => '', 'error' => 'Backup file upload failed (code ' . $errCode . ').'];
        }

        $tmpPath = (string) ($file['tmp_name'] ?? '');
        $name = FileValidator::sanitizeFilename((string) ($file['name'] ?? 'backup.json'));
        $size = (int) ($file['size'] ?? 0);

        if ($size <= 0 || $size > self::MAX_BACKUP_UPLOAD_BYTES) {
            return ['bytes' => null, 'filename' => $name, 'error' => 'Backup file must be between 1 byte and 25 MB.'];
        }

        if ($tmpPath === '' || !is_file($tmpPath) || !is_readable($tmpPath)) {
            return ['bytes' => null, 'filename' => $name, 'error' => 'Unable to read uploaded backup file.'];
        }

        $bytes = file_get_contents($tmpPath);
        if (!is_string($bytes) || $bytes === '') {
            return ['bytes' => null, 'filename' => $name, 'error' => 'Uploaded backup file is empty.'];
        }

        return ['bytes' => $bytes, 'filename' => $name, 'error' => null];
    }
}
