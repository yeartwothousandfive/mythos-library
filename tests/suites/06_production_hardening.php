<?php

declare(strict_types=1);

use Mythos\Config\Config;
use Mythos\Core\AuditLogger;
use Mythos\Core\Auth;
use Mythos\Core\Csrf;
use Mythos\Core\DbSessionHandler;
use Mythos\Core\Logger;
use Mythos\Core\RateLimiter;
use Mythos\Core\Request;
use Mythos\Core\Router;
use Mythos\Core\View;
use Mythos\Repositories\AnnotationRepository;
use Mythos\Repositories\BookRepository;
use Mythos\Repositories\ReadingRepository;
use Mythos\Services\BackupService;
use Mythos\Services\BookExtractor;
use Mythos\Services\TelegramBotService;
use Mythos\Storage\LocalStorage;

/**
 * Suite 06: Production Hardening — Security, Concurrency, Validation, Performance, Ops & Compliance Regressions.
 *
 * @param array<string, mixed> $state
 */
return static function (array &$state): void {
    /** @var PDO $pdo */
    $pdo = $state['pdo'];
    /** @var Config $config */
    $config = $state['config'];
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
    /** @var ReadingRepository $readingRepo */
    $readingRepo = $state['readingRepo'];
    /** @var AnnotationRepository $annRepo */
    $annRepo = $state['annRepo'];
    /** @var BackupService $backupService */
    $backupService = $state['backupService'];
    $tmpDir = (string) $state['tmpDir'];
    $rootDir = (string) $state['rootDir'];

    echo "\n15. Production Hardening (Security, Concurrency, Validation, Ops & Compliance)\n";

    // 15a. Logger request ID + automatic secret scrubbing
    $reqId = Logger::initRequestId('req-test-12345678');
    assertTrue($reqId === 'req-test-12345678', 'Logger preserves valid incoming X-Request-Id');
    $fallbackId = Logger::initRequestId("bad\nheader");
    assertTrue(strlen($fallbackId) === 24 && ctype_xdigit($fallbackId), 'Logger rejects malformed X-Request-Id and generates fresh hex ID');
    Logger::registerSecrets(['123456:SuperSecretBotTokenXYZ', 'my-super-secret-db-pass']);
    $scrubbed = Logger::scrub('Failed https://api.telegram.org/bot123456%3ASuperSecretBotTokenXYZ/getMe with my-super-secret-db-pass');
    assertTrue(!str_contains($scrubbed, 'SuperSecretBotTokenXYZ') && !str_contains($scrubbed, 'my-super-secret-db-pass'), 'Logger::scrub() redacts raw and URL-encoded secrets');

    // 15b. TelegramBotService::maskToken() URL-encoded redaction
    $tgToken = '999999:AbCdEfGhIjKlMnOpQrStUvWxYz';
    $tgErr = 'cURL error on https://api.telegram.org/bot' . rawurlencode($tgToken) . '/getMe';
    assertTrue(!str_contains(TelegramBotService::maskToken($tgErr, $tgToken), 'AbCdEfGhIj'), 'TelegramBotService::maskToken() scrubs URL-encoded bot tokens');

    // 15c. Trusted proxy IP spoofing defense
    assertTrue(
        Request::extractClientIp('198.51.100.77', ['x-forwarded-for' => '1.2.3.4', 'cf-connecting-ip' => '5.6.7.8']) === '198.51.100.77',
        'Request::extractClientIp() ignores spoofed forwarded headers from untrusted public peers'
    );
    assertTrue(
        Request::extractClientIp('10.0.0.1', ['cf-connecting-ip' => '203.0.113.9', 'x-forwarded-for' => '198.51.100.42'], null, false) === '198.51.100.42',
        'Request::extractClientIp() ignores CF-Connecting-IP when TRUST_CLOUDFLARE_HEADERS=false'
    );
    assertTrue(
        Request::isTrustedProxy('172.20.5.12', ['172.16.0.0/12']) === true
        && Request::isTrustedProxy('172.32.0.1', ['172.16.0.0/12']) === false,
        'Request::isTrustedProxy() evaluates CIDR subnet masks accurately'
    );

    // 15d. DbSessionHandler strict mode, length cap, cross-engine upsert & GC
    $sessHandler = new DbSessionHandler($pdo, 900);
    $validSid = bin2hex(random_bytes(16));
    assertTrue($sessHandler->validateId($validSid) === false, 'DbSessionHandler::validateId() rejects unknown session ID (enforces use_strict_mode)');
    assertTrue($sessHandler->validateId(str_repeat('a', 150)) === false, 'DbSessionHandler::validateId() rejects >128-char session ID');
    assertTrue($sessHandler->validateId('bad_chars!@#1234567890') === false, 'DbSessionHandler::validateId() rejects invalid session ID charset');
    assertTrue($sessHandler->write($validSid, 'authenticated|b:1;') === true, 'DbSessionHandler::write() inserts new session cleanly');
    assertTrue($sessHandler->validateId($validSid) === true, 'DbSessionHandler::validateId() accepts active persisted session');
    assertTrue($sessHandler->write($validSid, 'authenticated|b:1;updated|i:2;') === true, 'DbSessionHandler::write() updates existing session via cross-engine upsert');
    assertTrue($sessHandler->read($validSid) === 'authenticated|b:1;updated|i:2;', 'DbSessionHandler::read() returns latest payload');
    assertTrue($sessHandler->updateTimestamp($validSid, '') === true, 'DbSessionHandler::updateTimestamp() refreshes session expiry');
    assertTrue($sessHandler->destroy($validSid) === true && $sessHandler->validateId($validSid) === false, 'DbSessionHandler::destroy() deletes session cleanly');
    $sessHandler->close();

    // 15e. RateLimiter quiet-period decay & endpoint rate-limit buckets
    $limiter->reset();
    $baseNow = 1750000000;
    for ($i = 0; $i < 4; $i++) {
        $limiter->recordFailure('198.51.100.9', $baseNow);
    }
    $decayed = $limiter->recordFailure('198.51.100.9', $baseNow + 90000);
    assertTrue($decayed['failed_count'] === 1 && $decayed['locked_seconds'] === 0, 'RateLimiter decays stale failure count after 24h quiet period');
    $limiter->reset();

    $b1Res = $limiter->consumeBucket('test_api', '198.51.100.10', 2, 60, $baseNow);
    $b2Res = $limiter->consumeBucket('test_api', '198.51.100.10', 2, 60, $baseNow);
    $b3Res = $limiter->consumeBucket('test_api', '198.51.100.10', 2, 60, $baseNow);
    $b4Res = $limiter->consumeBucket('test_api', '198.51.100.10', 2, 60, $baseNow + 65);
    assertTrue($b1Res['allowed'] && $b2Res['allowed'] && !$b3Res['allowed'] && $b3Res['retry_after'] > 0 && $b4Res['allowed'], 'RateLimiter::consumeBucket() enforces per-endpoint limits and resets after window');

    // 15f. Auth absolute max lifetime & __Host- cookie selection
    $prodCfg = Config::fromArray($rootDir, [
        'APP_ENV' => 'production',
        'APP_KEY' => str_repeat('a', 64),
        'SESSION_IDLE_MINUTES' => '15',
        'SESSION_MAX_HOURS' => '1',
    ]);
    $prodAuth = new Auth($prodCfg, $pdo, $limiter);
    assertTrue($prodAuth->cookieName(true) === '__Host-mythos_session' && $prodAuth->cookieName(false) === 'mythos_session', 'Auth uses __Host- session cookie prefix in production HTTPS');
    $savedSession = $_SESSION;
    $_SESSION = [
        'authenticated' => true,
        'authenticated_at' => $baseNow - 4000, // > 1 hour max lifetime
        'last_activity' => $baseNow - 10,      // recently active via heartbeat
    ];
    assertTrue($prodAuth->isAuthenticated($baseNow) === false, 'Auth enforces absolute SESSION_MAX_HOURS even when kept active by heartbeats');
    $_SESSION = $savedSession;

    // 15g. AuditLogger persistence & listing
    $audit = new AuditLogger($pdo, $config->appKey());
    $audit->record('test.hardening_event', 'ok', '203.0.113.55', 'book:99', ['note' => 'verified']);
    $recentAudit = $audit->recent(10);
    assertTrue(
        $recentAudit !== [] && ($recentAudit[0]['event_type'] ?? '') === 'test.hardening_event' && ($recentAudit[0]['target'] ?? '') === 'book:99',
        'AuditLogger records and retrieves structured security audit events'
    );

    // 15h. BookRepository::setSetting() repeated identical-value save (regression for MySQL Duplicate Key crash)
    $repo->setSetting('bookshelf_view', 'grid');
    $repo->setSetting('bookshelf_view', 'grid');
    $repo->setSetting('bookshelf_view', 'list');
    $repo->setSetting('bookshelf_view', 'grid');
    assertTrue($repo->getSetting('bookshelf_view') === 'grid', 'BookRepository::setSetting() handles repeated identical values cleanly without duplicate-key errors');

    // 15i. Unicode case-folding dedup + deleteFile book_file_id cleanup + deleteBook annotation cleanup
    $uniBookId = $repo->createBookWithFile([
        'title' => 'Unicode Dedup Test Book',
        'authors' => ['Émile Zola', 'émile zola', 'ÉMILE ZOLA'],
        'translators' => [],
        'genres' => ['Classics', 'classics'],
        'tags' => ['Café', 'café'],
        'reading_status' => 'reading',
    ], [
        'format' => 'txt',
        'storage_key' => 'books/uni-test-' . bin2hex(random_bytes(4)) . '.txt',
        'original_filename' => 'uni.txt',
        'mime_type' => 'text/plain',
        'file_size_bytes' => 128,
        'sha256_checksum' => hash('sha256', 'uni-test-' . bin2hex(random_bytes(4))),
    ]);
    $uniBook = $repo->findBookById($uniBookId);
    assertTrue(
        $uniBook !== null && count($uniBook['authors']) === 1 && count($uniBook['tags']) === 1,
        'BookRepository deduplicates Unicode authors and tags case-insensitively without PK collision'
    );
    $uniFileId = (int) $uniBook['files'][0]['id'];
    $uniSecondFileId = $repo->attachFileToBook($uniBookId, [
        'format' => 'epub',
        'storage_key' => 'books/uni-test2-' . bin2hex(random_bytes(4)) . '.epub',
        'original_filename' => 'uni.epub',
        'mime_type' => 'application/epub+zip',
        'file_size_bytes' => 256,
        'sha256_checksum' => hash('sha256', 'uni-test2-' . bin2hex(random_bytes(4))),
    ], false);
    $hl = $annRepo->createHighlight($uniBookId, $uniSecondFileId, 'epub', 'A memorable quote', 'amber', 'Original note', ['cfi' => 'epubcfi(/6/2)'], 'Ch 1');
    assertTrue($hl !== null, 'Creates highlight linked to secondary book_file_id');

    // Ensure partial JSON highlight update preserves existing note
    if (!$auth->isAuthenticated()) {
        $auth->attemptLogin('482913', '127.0.0.1');
    }
    $csrf = Csrf::token();
    $hlPartialRes = $router->dispatch(new Request(
        'POST',
        "/api/books/{$uniBookId}/highlights/{$hl['id']}/update",
        [],
        [],
        ['accept' => 'application/json', 'x-csrf-token' => $csrf],
        '127.0.0.1',
        false,
        json_encode(['color' => 'sky'])
    ), $auth, $view);
    $hlPartialData = json_decode($hlPartialRes->body(), true);
    assertTrue(
        $hlPartialRes->status() === 200
        && ($hlPartialData['highlight']['color'] ?? '') === 'sky'
        && ($hlPartialData['highlight']['note'] ?? '') === 'Original note',
        'AnnotationController::updateHighlight() preserves existing note on partial JSON color-only update'
    );

    // Deleting a book file nulls out book_file_id on highlights rather than leaving dangling references
    $repo->deleteFile($uniBookId, $uniSecondFileId);
    $hlAfterFileDel = $annRepo->findHighlight($uniBookId, (int) $hl['id']);
    assertTrue($hlAfterFileDel !== null && $hlAfterFileDel['book_file_id'] === null, 'BookRepository::deleteFile() nulls dangling book_file_id references in annotations');

    // Deleting the book removes all annotations (even on SQLite without FK cascades)
    $repo->deleteBook($uniBookId);
    assertTrue($annRepo->findHighlight($uniBookId, (int) $hl['id']) === null, 'BookRepository::deleteBook() cleans up child highlights/notes/bookmarks/history');

    // 15j. Server-side validation on BookController::update(), overflow IDs, and ReadingRepository ISO-8601 sync
    $valBookId = $repo->createBookWithFile([
        'title' => 'Validation Test Book',
        'authors' => ['Tester'],
        'personal_rating' => 4,
        'reading_status' => 'reading',
    ], [
        'format' => 'txt',
        'storage_key' => 'books/val-test-' . bin2hex(random_bytes(4)) . '.txt',
        'original_filename' => 'val.txt',
        'mime_type' => 'text/plain',
        'file_size_bytes' => 64,
        'sha256_checksum' => hash('sha256', 'val-test-' . bin2hex(random_bytes(4))),
    ]);

    // Invalid personal_rating should be rejected, NOT silently wipe existing rating 4
    $badRatingRes = $router->dispatch(new Request('POST', "/books/{$valBookId}/edit", [], [
        '_csrf' => $csrf,
        'title' => 'Validation Test Book',
        'personal_rating' => '99',
        'reading_status' => 'reading',
    ]), $auth, $view);
    $afterBadRating = $repo->findBookById($valBookId);
    assertTrue(
        $badRatingRes->status() === 302
        && $badRatingRes->header('Location') === "/books/{$valBookId}/edit"
        && ($afterBadRating['personal_rating'] ?? null) === 4,
        'POST /books/{id}/edit rejects out-of-range rating instead of silently clearing existing rating'
    );

    // series_volume = 0 should be rejected
    $badVolRes = $router->dispatch(new Request('POST', "/books/{$valBookId}/edit", [], [
        '_csrf' => $csrf,
        'title' => 'Validation Test Book',
        'series_name' => 'Test Series',
        'series_volume' => '0',
        'reading_status' => 'reading',
    ]), $auth, $view);
    assertTrue($badVolRes->status() === 302 && $badVolRes->header('Location') === "/books/{$valBookId}/edit", 'POST /books/{id}/edit rejects non-positive series_volume=0');

    // Overflow ID (> 18 digits) returns 404 instead of clamping to PHP_INT_MAX
    $overflowRes = $router->dispatch(new Request('GET', '/books/99999999999999999999999999'), $auth, $view);
    assertTrue($overflowRes->status() === 404, 'BaseController::parseId() rejects integer-overflow IDs with 404');

    // ISO-8601 Z timestamp still triggers 409 conflict properly in ReadingRepository
    $readingRepo->saveProgress($valBookId, null, 'txt', ['offset' => 100], 'Para 5', 25.0);
    $isoConflict = $readingRepo->saveProgressWithSync($valBookId, null, 'txt', ['offset' => 50], 'Para 2', 10.0, '2020-01-01T00:00:00Z', false);
    assertTrue($isoConflict['conflict'] === true, 'ReadingRepository::saveProgressWithSync() parses ISO-8601 Z timestamps accurately for conflict detection');

    $repo->deleteBook($valBookId);

    // 15k. BackupService gzip-bomb cap, HMAC verification, missing last_modified fail-closed, storage_key traversal
    $bombPayload = gzencode(str_repeat('A', 20000), 9);
    $bombCaught = false;
    try {
        BackupService::decodeSnapshot((string) $bombPayload, 4096);
    } catch (RuntimeException) {
        $bombCaught = true;
    }
    assertTrue($bombCaught, 'BackupService::decodeSnapshot() rejects payloads exceeding decompressed byte ceiling');

    $signedSnap = $backupService->exportSnapshot($pdo, [], $config->appKey());
    assertTrue(!empty($signedSnap['integrity_hmac']), 'BackupService::exportSnapshot() attaches keyed integrity_hmac when APP_KEY supplied');
    $hmacOk = $backupService->verifySnapshot($signedSnap, $config->appKey());
    assertTrue($hmacOk['ok'] === true && $hmacOk['hmac_valid'] === true, 'BackupService::verifySnapshot() validates matching HMAC signature');
    $hmacMismatch = $backupService->verifySnapshot($signedSnap, 'different-server-app-key-12345678901234567890');
    assertTrue($hmacMismatch['hmac_valid'] === false && $hmacMismatch['warnings'] !== [], 'BackupService::verifySnapshot() warns on mismatched HMAC signature');

    assertTrue(
        BackupService::isSafeStorageKey('books/2026/12/test.epub') === true
        && BackupService::isSafeStorageKey('../etc/passwd') === false
        && BackupService::isSafeStorageKey('/books/abs.epub') === false,
        'BackupService::isSafeStorageKey() blocks traversal and absolute paths'
    );

    // BookExtractor rejects extreme ComicInfo <Number> values safely
    $cbzExtreme = $tmpDir . '/extreme_vol.cbz';
    $z = new ZipArchive();
    $z->open($cbzExtreme, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('ComicInfo.xml', '<?xml version="1.0"?><ComicInfo><Title>Extreme</Title><Number>-999</Number></ComicInfo>');
    $z->addFromString('001.png', samplePngBytes());
    $z->close();
    $extExtreme = BookExtractor::extractFromFile('cbz', $cbzExtreme);
    assertTrue($extExtreme['series_volume'] === null, 'BookExtractor ignores invalid negative ComicInfo <Number>');
    @unlink($cbzExtreme);

    // 15l. Readiness endpoint (/health/ready), X-Request-Id header & System Audit Log / Privacy UI
    $readyRes = $router->dispatch(new Request('GET', '/health/ready'), $auth, $view);
    $readyData = json_decode($readyRes->body(), true);
    assertTrue(
        $readyRes->status() === 200
        && ($readyData['status'] ?? '') === 'ready'
        && $readyRes->header('X-Request-Id') !== null,
        'GET /health/ready verifies DB + config readiness and emits X-Request-Id'
    );

    $sysRes = $router->dispatch(new Request('GET', '/system'), $auth, $view);
    assertTrue(
        $sysRes->status() === 200
        && str_contains($sysRes->body(), 'Security Audit Log')
        && str_contains($sysRes->body(), 'Privacy, External Services')
        && str_contains($sysRes->body(), 'Erase Entire Library')
        && !preg_match('/\sstyle\s*=/i', $sysRes->body()),
        'GET /system renders Security Audit Log, Privacy Disclosure & Erase panel with zero inline styles'
    );

    // Smart Shelf delete dialog IDs match organization.js
    $ssHtml = $router->dispatch(new Request('GET', '/smart-shelves'), $auth, $view)->body();
    assertTrue(str_contains($ssHtml, 'id="delete-entity-dialog"') && str_contains($ssHtml, 'id="delete-entity-form"'), 'Smart Shelves page uses matching #delete-entity-dialog IDs for organization.js');

    // Full library erase rejects wrong PIN / missing phrase cleanly
    $eraseBadRes = $router->dispatch(new Request('POST', '/system/library/erase', [], [
        '_csrf' => $csrf,
        'confirm_erase' => '1',
        'confirm_phrase' => 'ERASE',
        'confirm_pin' => '000000',
    ]), $auth, $view);
    assertTrue($eraseBadRes->status() === 302 && $repo->countBooks() > 0, 'POST /system/library/erase rejects wrong PIN without deleting library');
    $limiter->reset();

    // Atomic PIN attempt reservation closes concurrent brute-force TOCTOU window
    $res1 = $limiter->reserveAttempt('198.51.100.20', $baseNow);
    $res2 = $limiter->reserveAttempt('198.51.100.20', $baseNow);
    $res3 = $limiter->reserveAttempt('198.51.100.20', $baseNow);
    $res4 = $limiter->reserveAttempt('198.51.100.20', $baseNow);
    $res5 = $limiter->reserveAttempt('198.51.100.20', $baseNow);
    $res6 = $limiter->reserveAttempt('198.51.100.20', $baseNow);
    assertTrue(
        $res1['allowed'] && $res5['allowed'] && $res5['locked_seconds'] === 300 && !$res6['allowed'] && $res6['locked_seconds'] === 300,
        'RateLimiter::reserveAttempt() atomically trips 5-minute lockout on 5th reservation and blocks 6th'
    );
    $limiter->reset();

    // ReadingRepository::updatePreferences() atomic upsert handles repeated writes cleanly
    $prefA = $readingRepo->updatePreferences(['theme' => 'sepia', 'fontSize' => 115]);
    $prefB = $readingRepo->updatePreferences(['theme' => 'light']);
    assertTrue(
        $prefA['theme'] === 'sepia' && $prefB['theme'] === 'light' && $prefB['fontSize'] === 115,
        'ReadingRepository::updatePreferences() atomically upserts and merges partial preferences'
    );
};
