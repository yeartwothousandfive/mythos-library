<?php

declare(strict_types=1);

use Mythos\Config\Config;
use Mythos\Controllers\AuthController;
use Mythos\Core\Auth;
use Mythos\Core\BotGuard;
use Mythos\Core\Csrf;
use Mythos\Core\RateLimiter;
use Mythos\Core\Request;
use Mythos\Core\Response;
use Mythos\Core\Router;
use Mythos\Core\View;
use Mythos\Repositories\BookRepository;
use Mythos\Repositories\StatsRepository;
use Mythos\Services\BackupService;
use Mythos\Services\PreflightService;
use Mythos\Storage\LocalStorage;
use Mythos\Storage\R2Storage;

/**
 * Suite 04: Phase 6 Production Hardening, Backup/Restore, Storage Audit & Auth Lock Beacon.
 *
 * @param array<string, mixed> $state
 */
return static function (array &$state): void {
    $rootDir = (string) $state['rootDir'];
    $tmpDir = (string) $state['tmpDir'];
    $rawHash = (string) $state['rawHash'];
    /** @var Config $config */
    $config = $state['config'];
    /** @var PDO $pdo */
    $pdo = $state['pdo'];
    /** @var RateLimiter $limiter */
    $limiter = $state['limiter'];
    /** @var Auth $auth */
    $auth = $state['auth'];
    /** @var View $view */
    $view = $state['view'];
    /** @var LocalStorage $storage */
    $storage = $state['storage'];
    /** @var Router $router */
    $router = $state['router'];
    /** @var BookRepository $repo */
    $repo = $state['repo'];
    /** @var StatsRepository $statsRepo */
    $statsRepo = $state['statsRepo'];
    /** @var BackupService $backupService */
    $backupService = $state['backupService'];
    /** @var PreflightService $preflightService */
    $preflightService = $state['preflightService'];
    /** @var AuthController $authControllerTest */
    $authControllerTest = $state['controllers']['auth'];

    if (!$auth->isAuthenticated()) {
        $auth->attemptLogin('482913', '203.0.113.5');
    }
    $csrf = Csrf::token();
    $b1 = (int) ($state['b1'] ?? 1);
    $bookId = (int) ($state['deletedBookId'] ?? $b1);
    $refNow = $state['refNow'] ?? new DateTimeImmutable('2026-12-18 12:00:00', new DateTimeZone('UTC'));

    echo "\n11. Phase 6 Production Hardening, Backup/Restore Verification & Storage Audit\n";

    // 11a. Security headers (HSTS, X-Robots-Tag, COOP, CORP) & Anti-Bot Guard
    Response::setProductionHttps(false);
    $localResp = Response::html('<p>ok</p>');
    assertTrue($localResp->header('Strict-Transport-Security') === null, 'Omits HSTS on non-production HTTP responses');
    assertTrue(
        str_contains((string) $localResp->header('X-Robots-Tag'), 'noindex, nofollow, noarchive')
        && str_contains((string) $localResp->header('X-Robots-Tag'), 'noai, noimageai'),
        'Sets hardened anti-indexing & anti-AI X-Robots-Tag on all responses'
    );
    assertTrue($localResp->header('Cross-Origin-Opener-Policy') === 'same-origin' && $localResp->header('Cross-Origin-Resource-Policy') === 'same-origin', 'Sets COOP and CORP same-origin headers');

    assertTrue(BotGuard::shouldBlock(new Request('GET', '/', [], [], ['user-agent' => 'Mozilla/5.0 (compatible; GPTBot/1.0)'])) === true, 'BotGuard blocks GPTBot AI crawler');
    assertTrue(BotGuard::shouldBlock(new Request('GET', '/library', [], [], ['user-agent' => 'ClaudeBot/1.0'])) === true, 'BotGuard blocks ClaudeBot AI crawler');
    assertTrue(BotGuard::shouldBlock(new Request('GET', '/', [], [], ['user-agent' => 'Scrapy/2.11 (+https://scrapy.org)'])) === true, 'BotGuard blocks Scrapy scraper');
    assertTrue(BotGuard::shouldBlock(new Request('GET', '/', [], [], ['user-agent' => 'Mozilla/5.0 HeadlessChrome/120.0'])) === true, 'BotGuard blocks HeadlessChrome');
    assertTrue(BotGuard::shouldBlock(new Request('GET', '/', [], [], [])) === true, 'BotGuard blocks empty User-Agent');
    assertTrue(BotGuard::shouldBlock(new Request('GET', '/.env', [], [], ['user-agent' => 'Mozilla/5.0 Firefox/162.0'])) === true, 'BotGuard blocks /.env scanner probe');
    assertTrue(BotGuard::shouldBlock(new Request('GET', '/wp-login.php', [], [], ['user-agent' => 'Mozilla/5.0 Firefox/162.0'])) === true, 'BotGuard blocks /wp-login.php scanner probe');
    assertTrue(BotGuard::shouldBlock(new Request('GET', '/.git/config', [], [], ['user-agent' => 'Mozilla/5.0 Firefox/162.0'])) === true, 'BotGuard blocks /.git/config probe');
    assertTrue(BotGuard::shouldBlock(new Request('GET', '/library', [], [], ['user-agent' => 'Mozilla/5.0 (Android 16; Mobile; rv:162.0) Gecko/162.0 Firefox/162.0'])) === false, 'BotGuard allows Firefox Android browser');
    assertTrue(BotGuard::shouldBlock(new Request('GET', '/health', [], [], ['user-agent' => 'Go-http-client/2.0'])) === false, 'BotGuard always allows Render /health check');
    assertTrue(BotGuard::shouldBlock(new Request('HEAD', '/', [], [], ['user-agent' => 'Go-http-client/1.1'])) === false, 'BotGuard allows Render internal readiness probe on /');

    // Honeypot trap on PIN login rejects automated form fillers with 403
    $hpRes = $router->dispatch(new Request('POST', '/login', [], [
        '_csrf' => $csrf,
        'pin' => '482913',
        'website_url' => 'https://spam.example',
    ]), $auth, $view);
    assertTrue($hpRes->status() === 403, 'PIN login honeypot rejects auto-filled bot submissions with 403');
    $limiter->reset();

    Response::setProductionHttps(true);
    $prodResp = Response::html('<p>ok</p>');
    assertTrue(str_contains((string) $prodResp->header('Strict-Transport-Security'), 'max-age=31536000'), 'Emits HSTS header in production HTTPS mode');
    Response::setProductionHttps(false);

    // 11b. Hardened reverse-proxy IP extraction & Config helpers
    assertTrue(
        Request::extractClientIp('10.0.0.1', ['x-forwarded-for' => '1.2.3.4, 198.51.100.42, 10.0.0.5']) === '198.51.100.42',
        'Selects rightmost public IP from X-Forwarded-For (resists spoofed leftmost IP)'
    );
    assertTrue(
        Request::extractClientIp('10.0.0.1', ['cf-connecting-ip' => '203.0.113.9', 'x-forwarded-for' => '1.2.3.4'], null, true) === '203.0.113.9',
        'Prefers CF-Connecting-IP edge header when trustCloudflare=true'
    );
    assertTrue(
        Request::extractClientIp('10.0.0.1', ['cf-connecting-ip' => '203.0.113.9', 'x-forwarded-for' => '1.2.3.4']) === '1.2.3.4',
        'Ignores CF-Connecting-IP by default when trustCloudflare is omitted'
    );

    $weakCfg = Config::fromArray($rootDir, [
        'APP_ENV' => 'production',
        'APP_URL' => 'http://example.com',
        'APP_KEY' => 'replace_with_64_char_random_hex_string',
        'AUTO_MIGRATE' => 'true',
    ]);
    assertTrue(!$weakCfg->isStrongAppKey(), 'Detects placeholder APP_KEY as weak');
    assertTrue($weakCfg->autoMigrate() === true && $weakCfg->forceHttps() === true, 'Parses AUTO_MIGRATE and production FORCE_HTTPS defaults');

    $tidbHostPortCfg = Config::fromArray($rootDir, [
        'DB_HOST' => 'gateway01.ap-southeast-1.prod.aws.tidbcloud.com:4000',
    ]);
    assertTrue(
        $tidbHostPortCfg->dbHost() === 'gateway01.ap-southeast-1.prod.aws.tidbcloud.com'
        && $tidbHostPortCfg->dbPort() === 4000,
        'Extracts host and port cleanly when DB_HOST includes :4000'
    );

    $prodPreflightWeak = $preflightService->run($weakCfg, $pdo, new R2Storage('', '', '', ''), false, false);
    assertTrue($prodPreflightWeak['overall'] === 'fail' && $prodPreflightWeak['failed'] >= 3, 'Preflight flags missing PIN, weak APP_KEY, and missing R2 in production');

    $strongProdCfg = Config::fromArray($rootDir, [
        'APP_ENV' => 'production',
        'APP_URL' => 'https://mythos.onrender.com',
        'APP_KEY' => bin2hex(random_bytes(32)),
        'PIN_HASH_B64' => base64_encode($rawHash),
        'R2_ENDPOINT' => 'https://acct123.r2.cloudflarestorage.com',
        'R2_BUCKET' => 'mythos-private',
        'R2_ACCESS_KEY_ID' => 'AKIAEXAMPLE',
        'R2_SECRET_ACCESS_KEY' => 'secret-value',
    ]);
    $strongProdStorage = new R2Storage(
        $strongProdCfg->r2Endpoint(),
        $strongProdCfg->r2Bucket(),
        $strongProdCfg->r2AccessKeyId(),
        $strongProdCfg->r2SecretAccessKey()
    );
    $prodPreflightOk = $preflightService->run($strongProdCfg, $pdo, $strongProdStorage, true, false);
    $dbDriver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $preflightStatusOk = $dbDriver === 'sqlite'
        ? $prodPreflightOk['overall'] === 'pass'
        : in_array($prodPreflightOk['overall'], ['pass', 'warn'], true);
    assertTrue($preflightStatusOk && $prodPreflightOk['failed'] === 0, 'Preflight passes cleanly with hardened production configuration');

    // 11c. R2 ListObjectsV2 XML parser
    $sampleListXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">
  <Name>mythos-private</Name>
  <IsTruncated>true</IsTruncated>
  <NextContinuationToken>tok-next-page</NextContinuationToken>
  <Contents>
    <Key>books/2026/05/sample.epub</Key>
    <LastModified>2026-05-01T12:00:00.000Z</LastModified>
    <Size>45678</Size>
  </Contents>
  <Contents>
    <Key>covers/2026/05/cover.png</Key>
    <LastModified>2026-05-02T12:00:00.000Z</LastModified>
    <Size>1234</Size>
  </Contents>
</ListBucketResult>
XML;
    $parsedList = R2Storage::parseListObjectsV2Xml($sampleListXml);
    assertTrue(
        count($parsedList['objects']) === 2
        && $parsedList['objects'][0]['key'] === 'books/2026/05/sample.epub'
        && $parsedList['objects'][0]['size'] === 45678
        && $parsedList['is_truncated'] === true
        && $parsedList['next_token'] === 'tok-next-page',
        'Parses R2 ListObjectsV2 XML with sizes, timestamps, and continuation token'
    );

    // 11d. Session pruning
    $pdo->exec("INSERT INTO sessions (id, payload, last_activity, expires_at) VALUES ('sess-expired', 'x', 100, 200), ('sess-active', 'y', " . time() . ', ' . (time() + 900) . ')');
    $prunedSess = $auth->pruneExpiredSessions();
    assertTrue($prunedSess === 1 && (int) $pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn() === 1, 'Prunes expired sessions while preserving active sessions');

    // 11e. Full Backup Export, Gzip Round-Trip, Tamper & Referential Verification
    $snapshot = $backupService->exportSnapshot($pdo, ['test' => true]);
    assertTrue($snapshot['format'] === BackupService::FORMAT_VERSION, 'Exports snapshot with canonical format version');
    assertTrue(!isset($snapshot['tables']['sessions']) && !isset($snapshot['tables']['auth_attempts']), 'Snapshot excludes ephemeral sessions and auth_attempts tables');
    assertTrue(preg_match('/^[a-f0-9]{64}$/', (string) $snapshot['integrity_sha256']) === 1, 'Snapshot includes 64-hex SHA-256 integrity digest');
    assertTrue(($snapshot['counts']['books'] ?? 0) === 3 && ($snapshot['counts']['highlights'] ?? 0) >= 1 && ($snapshot['counts']['notes'] ?? 0) >= 2, 'Snapshot captures books, highlights, and notes counts');

    $gzBytes = BackupService::encodeSnapshot($snapshot, true);
    $decodedFromGz = BackupService::decodeSnapshot($gzBytes);
    $verifyOk = $backupService->verifySnapshot($decodedFromGz);
    assertTrue($verifyOk['ok'] === true && $verifyOk['digest_valid'] === true, 'Gzip encode/decode round-trip passes SHA-256 and FK verification');

    $tampered = $decodedFromGz;
    $tampered['tables']['books'][0]['title'] = 'Tampered Title';
    $verifyTampered = $backupService->verifySnapshot($tampered);
    assertTrue($verifyTampered['ok'] === false && $verifyTampered['digest_valid'] === false, 'Verification rejects tampered backup snapshot');

    $brokenFk = $decodedFromGz;
    $brokenFk['tables']['bookmarks'][] = [
        'id' => 9999,
        'book_id' => 999999,
        'book_file_id' => null,
        'format' => 'epub',
        'label' => 'Broken FK',
        'position_json' => '{}',
        'location_label' => 'X',
        'created_at' => '2026-05-01 00:00:00',
    ];
    $brokenFk['integrity_sha256'] = BackupService::computeTablesDigest($brokenFk['tables']);
    $verifyBrokenFk = $backupService->verifySnapshot($brokenFk);
    assertTrue($verifyBrokenFk['ok'] === false && $verifyBrokenFk['digest_valid'] === true, 'Verification catches broken foreign-key references');

    $dryRes = $backupService->restoreSnapshot($pdo, $decodedFromGz, true);
    assertTrue($dryRes['ok'] === true && $dryRes['dry_run'] === true, 'Dry-run restore validates without mutating database');

    // 11f. Destructive Wipe -> Atomic Restore -> 1-for-1 Post-Restore Verification
    $origOverview = $statsRepo->overview($refNow);
    setTestForeignKeyChecks($pdo, false);
    $pdo->exec('DELETE FROM highlights');
    $pdo->exec('DELETE FROM notes');
    $pdo->exec('DELETE FROM reading_history');
    $pdo->exec('DELETE FROM books');
    setTestForeignKeyChecks($pdo, true);
    assertTrue($repo->countBooks() === 0, 'Simulated data loss empties books table prior to restore drill');

    $restoreRes = $backupService->restoreSnapshot($pdo, $decodedFromGz, false);
    assertTrue($restoreRes['ok'] === true && $restoreRes['verified_counts']['books'] === 3, 'Atomic restore recovers all books and verifies row counts 1-for-1');
    $postOverview = $statsRepo->overview($refNow);
    assertTrue(
        $postOverview['catalog']['total_books'] === $origOverview['catalog']['total_books']
        && $postOverview['annotations']['total'] === $origOverview['annotations']['total']
        && $postOverview['reading']['total_sessions'] === $origOverview['reading']['total_sessions']
        && (int) $pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn() === 1,
        'Post-restore catalog, annotations, reading sessions match 1-for-1 and active session is preserved'
    );

    // 11g. Storage Integrity Audit & Safe Orphan Pruning
    $b1Data = $repo->findBookById($b1);
    $b1FileKey = (string) $b1Data['files'][0]['storage_key'];
    $storage->putObject($b1FileKey, 'dummy-epub-bytes-for-audit', 'application/epub+zip');
    $oldOrphanKey = 'books/2025/01/abandoned-orphan.epub';
    $freshOrphanKey = 'books/2026/12/in-flight-upload.epub';
    $storage->putObject($oldOrphanKey, 'abandoned-bytes', 'application/epub+zip');
    $storage->putObject($freshOrphanKey, 'in-flight-bytes', 'application/epub+zip');
    touch($tmpDir . '/storage/' . $oldOrphanKey, time() - 7200);

    $auditBefore = $backupService->auditStorage($pdo, $storage);
    assertTrue(
        $auditBefore['matched_count'] === 1
        && count($auditBefore['missing_in_storage']) === 2
        && count($auditBefore['orphaned_in_storage']) === 2,
        'Storage audit accurately detects matched, missing, and orphaned objects'
    );

    $pruneResult = $backupService->pruneOrphanedObjects($pdo, $storage, 3600);
    assertTrue(
        $pruneResult['deleted_count'] === 1
        && $pruneResult['skipped_recent_count'] === 1
        && $storage->headObject($oldOrphanKey) === null
        && $storage->headObject($freshOrphanKey) !== null
        && $storage->headObject($b1FileKey) !== null,
        'Orphan cleanup deletes only old unreferenced objects while protecting fresh uploads and live books'
    );

    // 11h. Authenticated /system Web UI, Backup Download & Restore Form Protection
    $sysPage = $router->dispatch(new Request('GET', '/system'), $auth, $view);
    assertTrue(
        $sysPage->status() === 200
        && str_contains($sysPage->body(), 'Production Readiness Checklist')
        && str_contains($sysPage->body(), 'Atomic Database Restore')
        && !str_contains($sysPage->body(), 'style="'),
        'GET /system renders diagnostics & backup UI without CSP-violating inline styles'
    );

    $dlBackupRes = $router->dispatch(new Request('GET', '/system/backup/download'), $auth, $view);
    $dlDecoded = BackupService::decodeSnapshot($dlBackupRes->body());
    assertTrue(
        $dlBackupRes->status() === 200
        && str_contains((string) $dlBackupRes->header('Content-Disposition'), 'mythos-library-backup-')
        && $backupService->verifySnapshot($dlDecoded)['ok'] === true,
        'GET /system/backup/download streams valid verifiable gzipped snapshot'
    );

    $tmpBackupFile = $tmpDir . '/upload-backup.json.gz';
    file_put_contents($tmpBackupFile, $dlBackupRes->body());
    $verifyWebRes = $router->dispatch(
        new Request('POST', '/system/backup/verify', [], ['_csrf' => $csrf], [], '127.0.0.1', false, null, [
            'backup_file' => [
                'name' => 'upload-backup.json.gz',
                'tmp_name' => $tmpBackupFile,
                'size' => filesize($tmpBackupFile),
                'error' => UPLOAD_ERR_OK,
            ],
        ]),
        $auth,
        $view
    );
    assertTrue(
        $verifyWebRes->status() === 200 && str_contains($verifyWebRes->body(), 'Backup Verified Cleanly'),
        'POST /system/backup/verify validates uploaded backup file and renders report'
    );

    $restoreDenied = $router->dispatch(
        new Request('POST', '/system/backup/restore', [], ['_csrf' => $csrf, 'confirm_replace' => '1', 'confirm_phrase' => 'WRONG']),
        $auth,
        $view
    );
    assertTrue($restoreDenied->status() === 302, 'POST /system/backup/restore blocks restore without RESTORE confirmation');

    $auditWebRes = $router->dispatch(new Request('POST', '/system/storage/audit', [], ['_csrf' => $csrf]), $auth, $view);
    assertTrue(
        $auditWebRes->status() === 200 && str_contains($auditWebRes->body(), 'Database References'),
        'POST /system/storage/audit renders live storage integrity report'
    );

    // Lock destroys session and blocks again
    $auth->lock();
    assertTrue($router->dispatch(new Request('GET', '/manage'), $auth, $view)->status() === 302, 'After lock(), GET /manage is immediately blocked again');
    assertTrue($router->dispatch(new Request('GET', "/books/{$bookId}/read"), $auth, $view)->status() === 302, 'After lock(), GET /books/{id}/read is immediately blocked');
    assertTrue($router->dispatch(new Request('POST', "/api/books/{$bookId}/progress", [], [], ['accept' => 'application/json']), $auth, $view)->status() === 401, 'After lock(), POST /api/books/{id}/progress returns 401 JSON');
    assertTrue($router->dispatch(new Request('GET', '/collections'), $auth, $view)->status() === 302, 'After lock(), GET /collections is immediately blocked');
    assertTrue($router->dispatch(new Request('GET', '/api/search', ['q' => 'Earthsea'], [], ['accept' => 'application/json']), $auth, $view)->status() === 401, 'After lock(), GET /api/search returns 401 JSON');
    assertTrue($router->dispatch(new Request('GET', '/annotations'), $auth, $view)->status() === 302, 'After lock(), GET /annotations is immediately blocked');
    assertTrue($router->dispatch(new Request('GET', '/stats'), $auth, $view)->status() === 302, 'After lock(), GET /stats is immediately blocked');
    assertTrue($router->dispatch(new Request('GET', '/history'), $auth, $view)->status() === 302, 'After lock(), GET /history is immediately blocked');
    assertTrue($router->dispatch(new Request('POST', "/api/books/{$b1}/sessions", [], [], ['accept' => 'application/json']), $auth, $view)->status() === 401, 'After lock(), POST /api/books/{id}/sessions returns 401 JSON');
    assertTrue($router->dispatch(new Request('GET', '/system'), $auth, $view)->status() === 302, 'After lock(), GET /system is immediately blocked');
    assertTrue($router->dispatch(new Request('GET', '/system/backup/download'), $auth, $view)->status() === 302, 'After lock(), GET /system/backup/download is immediately blocked');

    // 12. Session lock beacon, cross-tab logout race & idle lock screen messaging
    echo "\n12. Hardened lockBeacon(), logout(), and lock screen notices\n";
    $idleScreen = $router->dispatch(new Request('GET', '/', ['locked' => 'idle']), $auth, $view);
    assertTrue(
        $idleScreen->status() === 200 && str_contains($idleScreen->body(), 'period of inactivity'),
        'GET /?locked=idle renders inactivity auto-lock message'
    );
    $switchScreen = $router->dispatch(new Request('GET', '/', ['locked' => '1']), $auth, $view);
    assertTrue(
        $switchScreen->status() === 200 && str_contains($switchScreen->body(), 'tab was closed or switched'),
        'GET /?locked=1 renders tab-switch auto-lock message'
    );

    $unauthLock = $router->dispatch(new Request('POST', '/lock', [], ['_csrf' => 'stale']), $auth, $view);
    assertTrue($unauthLock->status() === 204, 'POST /lock returns 204 idempotently when session is already locked');
    $unauthLogout = $router->dispatch(new Request('POST', '/logout', [], ['_csrf' => 'stale']), $auth, $view);
    assertTrue($unauthLogout->status() === 302 && $unauthLogout->header('Location') === '/', 'POST /logout redirects cleanly to / when sibling tab already locked the session');

    $relogin = $auth->attemptLogin('482913', '127.0.0.1');
    assertTrue($relogin['ok'] === true && $auth->isAuthenticated(), 'Re-authenticates for lockBeacon CSRF tests');
    $liveCsrf = Csrf::token();
    $_SESSION['last_activity'] = time() - 30;
    $prevActivity = (int) $_SESSION['last_activity'];

    $badLock = $router->dispatch(new Request('POST', '/lock', [], ['_csrf' => 'invalid-token']), $auth, $view);
    assertTrue(
        $badLock->status() === 403 && ($_SESSION['authenticated'] ?? false) === true && (int) $_SESSION['last_activity'] === $prevActivity,
        'POST /lock rejects invalid CSRF on live session with 403 without bumping last_activity'
    );

    $goodLock = $router->dispatch(new Request('POST', '/lock', [], ['_csrf' => $liveCsrf]), $auth, $view);
    assertTrue(
        $goodLock->status() === 204 && !$auth->isAuthenticated(),
        'POST /lock with valid CSRF returns 204 and destroys the server session'
    );
};
