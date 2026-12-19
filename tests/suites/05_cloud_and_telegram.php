<?php

declare(strict_types=1);

use Mythos\Config\Config;
use Mythos\Controllers\SystemController;
use Mythos\Controllers\TelegramController;
use Mythos\Core\Auth;
use Mythos\Core\BotGuard;
use Mythos\Core\Csrf;
use Mythos\Core\Request;
use Mythos\Core\Router;
use Mythos\Core\View;
use Mythos\Repositories\BookRepository;
use Mythos\Repositories\OrganizationRepository;
use Mythos\Repositories\ReadingRepository;
use Mythos\Repositories\SmartShelfRepository;
use Mythos\Services\BackupService;
use Mythos\Services\MetadataLookupService;
use Mythos\Services\TelegramBotService;
use Mythos\Storage\LocalStorage;

/**
 * Suite 05: Phase 7 Cloud & Multi-Device PWA Upgrades + Telegram Bot Ingestion & Webhook Management.
 *
 * @param array<string, mixed> $state
 */
return static function (array &$state): void {
    $rootDir = (string) $state['rootDir'];
    $tmpDir = (string) $state['tmpDir'];
    /** @var PDO $pdo */
    $pdo = $state['pdo'];
    /** @var Auth $auth */
    $auth = $state['auth'];
    /** @var View $view */
    $view = $state['view'];
    /** @var Router $router */
    $router = $state['router'];
    /** @var BookRepository $repo */
    $repo = $state['repo'];
    /** @var ReadingRepository $readingRepo */
    $readingRepo = $state['readingRepo'];
    /** @var OrganizationRepository $orgRepo */
    $orgRepo = $state['orgRepo'];
    /** @var SmartShelfRepository $smartShelfRepo */
    $smartShelfRepo = $state['smartShelfRepo'];
    /** @var MetadataLookupService $mockMetadataLookup */
    $mockMetadataLookup = $state['mockMetadataLookup'];
    /** @var BackupService $backupService */
    $backupService = $state['backupService'];

    echo "\n13. Phase 7 Cloud & Multi-Device PWA Upgrades\n";

    // Ensure logged out before unauthenticated checks
    if ($auth->isAuthenticated()) {
        $auth->lock();
    }

    assertTrue($router->dispatch(new Request('GET', '/smart-shelves'), $auth, $view)->status() === 302, 'Unauthenticated GET /smart-shelves redirects to /');
    assertTrue($router->dispatch(new Request('POST', '/books/bulk'), $auth, $view)->status() === 401, 'Unauthenticated POST /books/bulk returns 401');
    assertTrue($router->dispatch(new Request('GET', '/api/metadata/search', ['q' => 'earthsea'], [], ['accept' => 'application/json']), $auth, $view)->status() === 401, 'Unauthenticated GET /api/metadata/search returns 401 JSON');
    assertTrue($router->dispatch(new Request('GET', '/api/books/1/progress', ['format' => 'epub'], [], ['accept' => 'application/json']), $auth, $view)->status() === 401, 'Unauthenticated GET /api/books/1/progress returns 401 JSON');
    assertTrue($router->dispatch(new Request('POST', '/share-target'), $auth, $view)->status() === 401, 'Unauthenticated POST /share-target returns 401');

    assertTrue($auth->attemptLogin('482913', '203.0.113.5')['ok'] === true, 'Re-authenticates for Phase 7 tests');
    $csrf7 = Csrf::token();

    // 13a. Online Metadata & Cover Lookup (SSRF allowlist + Google Books + Open Library)
    assertTrue(MetadataLookupService::isAllowedCoverUrl('https://covers.openlibrary.org/b/id/123456-L.jpg'), 'Allowlists HTTPS covers.openlibrary.org');
    assertTrue(MetadataLookupService::isAllowedCoverUrl('https://books.google.com/books/content?id=abc'), 'Allowlists HTTPS books.google.com');
    assertTrue(!MetadataLookupService::isAllowedCoverUrl('http://covers.openlibrary.org/b/id/1.jpg'), 'Blocks non-HTTPS cover URL');
    assertTrue(!MetadataLookupService::isAllowedCoverUrl('https://127.0.0.1/secret.png'), 'Blocks loopback SSRF cover URL');
    assertTrue(!MetadataLookupService::isAllowedCoverUrl('https://169.254.169.254/latest/meta-data/'), 'Blocks cloud metadata SSRF URL');
    assertTrue(!MetadataLookupService::isAllowedCoverUrl('https://evil.example.com/cover.jpg'), 'Blocks arbitrary external host cover URL');
    assertTrue(!MetadataLookupService::isAllowedCoverUrl('https://covers.openlibrary.org:8443/b/id/1.jpg'), 'Blocks non-443 port on cover URL');

    $redirectCheck = $mockMetadataLookup->fetchCoverImage('https://covers.openlibrary.org/redirect-evil', 5242880);
    assertTrue($redirectCheck['ok'] === false, 'Blocks cover redirect to disallowed external host');
    $svgCoverCheck = $mockMetadataLookup->fetchCoverImage('https://covers.openlibrary.org/svg-cover', 5242880);
    assertTrue($svgCoverCheck['ok'] === false, 'Blocks SVG payload returned by remote cover URL');

    $metaSearchRes = $router->dispatch(
        new Request('GET', '/api/metadata/search', ['q' => 'Earthsea', 'provider' => 'all'], [], ['accept' => 'application/json']),
        $auth,
        $view
    );
    $metaSearchJson = json_decode($metaSearchRes->body(), true);
    assertTrue(
        $metaSearchRes->status() === 200
        && ($metaSearchJson['ok'] ?? false) === true
        && count($metaSearchJson['results'] ?? []) === 2
        && str_starts_with((string) ($metaSearchJson['results'][0]['cover_preview_url'] ?? ''), '/api/metadata/cover-preview?url='),
        'GET /api/metadata/search aggregates Google Books + Open Library with same-origin CSP-safe cover_preview_url'
    );

    $previewOk = $router->dispatch(
        new Request('GET', '/api/metadata/cover-preview', ['url' => 'https://covers.openlibrary.org/b/id/123456-L.jpg']),
        $auth,
        $view
    );
    assertTrue($previewOk->status() === 200 && $previewOk->header('Content-Type') === 'image/png', 'GET /api/metadata/cover-preview proxies allowlisted cover image');

    $previewBlocked = $router->dispatch(
        new Request('GET', '/api/metadata/cover-preview', ['url' => 'https://127.0.0.1/admin']),
        $auth,
        $view
    );
    assertTrue($previewBlocked->status() === 400, 'GET /api/metadata/cover-preview rejects non-allowlisted SSRF URL with 400');

    // 13b. Client-Side PDF Cover Generation on Upload & Manage CSP
    $managePage = $router->dispatch(new Request('GET', '/manage'), $auth, $view);
    assertTrue(
        $managePage->status() === 200
        && str_contains((string) $managePage->header('Content-Security-Policy'), "worker-src 'self' blob:")
        && str_contains((string) $managePage->header('Content-Security-Policy'), "style-src 'self';"),
        'GET /manage emits CSP permitting same-origin PDF.js worker while keeping style-src strict'
    );

    $pdfPayload = "%PDF-1.7\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
    $pdfSha = hash('sha256', $pdfPayload);
    $pdfInitRes = $router->dispatch(
        new Request('POST', '/api/uploads/init', [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf7], '127.0.0.1', false, (string) json_encode([
            'filename' => 'cloud-handbook.pdf',
            'size' => strlen($pdfPayload),
            'sha256' => $pdfSha,
        ])),
        $auth,
        $view
    );
    $pdfInit = json_decode($pdfInitRes->body(), true);
    $pdfParsed = parse_url((string) ($pdfInit['upload_url'] ?? ''));
    parse_str((string) ($pdfParsed['query'] ?? ''), $pdfPutQuery);
    $router->dispatch(new Request('PUT', (string) ($pdfParsed['path'] ?? ''), $pdfPutQuery, [], ['content-type' => 'application/pdf'], '127.0.0.1', false, $pdfPayload), $auth, $view);

    $pdfCompleteRes = $router->dispatch(
        new Request('POST', '/api/uploads/complete', [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf7], '127.0.0.1', false, (string) json_encode([
            'upload_id' => $pdfInit['upload_id'] ?? '',
            'sha256' => $pdfSha,
            'cover_data_base64' => 'data:image/png;base64,' . base64_encode(samplePngBytes()),
        ])),
        $auth,
        $view
    );
    $pdfComplete = json_decode($pdfCompleteRes->body(), true);
    $pdfBookId = (int) ($pdfComplete['book_id'] ?? 0);
    assertTrue($pdfCompleteRes->status() === 200 && $pdfBookId > 0 && ($pdfComplete['has_cover'] ?? false) === true, 'PDF upload saves validated client-rendered cover_data_base64');

    $pdfInit2 = json_decode($router->dispatch(
        new Request('POST', '/api/uploads/init', [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf7], '127.0.0.1', false, (string) json_encode([
            'filename' => 'svg-test.pdf',
            'size' => strlen($pdfPayload),
            'sha256' => $pdfSha,
        ])),
        $auth,
        $view
    )->body(), true);
    $pdfParsed2 = parse_url((string) ($pdfInit2['upload_url'] ?? ''));
    parse_str((string) ($pdfParsed2['query'] ?? ''), $pdfPutQuery2);
    $router->dispatch(new Request('PUT', (string) ($pdfParsed2['path'] ?? ''), $pdfPutQuery2, [], ['content-type' => 'application/pdf'], '127.0.0.1', false, $pdfPayload), $auth, $view);
    $pdfSvgComplete = json_decode($router->dispatch(
        new Request('POST', '/api/uploads/complete', [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf7], '127.0.0.1', false, (string) json_encode([
            'upload_id' => $pdfInit2['upload_id'] ?? '',
            'sha256' => $pdfSha,
            'cover_data_base64' => 'data:image/svg+xml;base64,' . base64_encode('<svg><script>alert(1)</script></svg>'),
        ])),
        $auth,
        $view
    )->body(), true);
    $pdfBookId2 = (int) ($pdfSvgComplete['book_id'] ?? 0);
    assertTrue($pdfBookId2 > 0 && ($pdfSvgComplete['has_cover'] ?? true) === false, 'PDF upload rejects malicious SVG cover_data_base64 cleanly');

    $editRemoteRes = $router->dispatch(
        new Request('POST', "/books/{$pdfBookId2}/edit", [], [
            '_csrf' => $csrf7,
            'title' => 'Remote Covered PDF',
            'reading_status' => 'not_started',
            'remote_cover_url' => 'https://covers.openlibrary.org/b/id/123456-L.jpg',
        ]),
        $auth,
        $view
    );
    $refreshedPdf2 = $repo->findBookById($pdfBookId2);
    assertTrue($editRemoteRes->status() === 302 && !empty($refreshedPdf2['cover_storage_key']), 'POST /books/{id}/edit downloads & stores allowlisted remote_cover_url');

    // 13c. Smart Shelves CRUD, Dynamic Querying & Backup Compatibility
    $emptyRuleRes = $smartShelfRepo->create('Empty Rules', null, []);
    assertTrue($emptyRuleRes['ok'] === false, 'SmartShelfRepository rejects smart shelf with zero filter rules');

    $ssCreateRes = $router->dispatch(
        new Request('POST', '/smart-shelves', [], [
            '_csrf' => $csrf7,
            'name' => 'Unread PDFs',
            'description' => 'PDF documents waiting to be read',
            'rule_format' => 'pdf',
            'rule_status' => 'not_started',
            'sort_order' => 'title_asc',
        ]),
        $auth,
        $view
    );
    assertTrue($ssCreateRes->status() === 302 && str_starts_with((string) $ssCreateRes->header('Location'), '/smart-shelves/'), 'POST /smart-shelves creates dynamic smart shelf');
    $smartShelfId = (int) basename((string) $ssCreateRes->header('Location'));

    $ssIndexRes = $router->dispatch(new Request('GET', '/smart-shelves'), $auth, $view);
    assertTrue(
        $ssIndexRes->status() === 200
        && str_contains($ssIndexRes->body(), 'Unread PDFs')
        && !str_contains($ssIndexRes->body(), ' style="'),
        'GET /smart-shelves renders dynamic shelves cleanly without inline styles'
    );

    $ssShowRes = $router->dispatch(new Request('GET', "/smart-shelves/{$smartShelfId}"), $auth, $view);
    assertTrue(
        $ssShowRes->status() === 200
        && str_contains($ssShowRes->body(), 'Remote Covered PDF')
        && str_contains($ssShowRes->body(), 'Format: PDF'),
        'GET /smart-shelves/{id} dynamically lists matching books and rule pills'
    );

    $snapWithSmart = $backupService->exportSnapshot($pdo);
    assertTrue(($snapWithSmart['counts']['smart_shelves'] ?? 0) >= 1, 'BackupService exports smart_shelves table in snapshot');
    assertTrue($backupService->verifySnapshot($snapWithSmart)['ok'] === true, 'BackupService verifies snapshot containing smart_shelves');

    $legacySnap = $snapWithSmart;
    unset($legacySnap['tables']['smart_shelves']);
    $legacySnap['integrity_sha256'] = BackupService::computeTablesDigest($legacySnap['tables']);
    assertTrue($backupService->verifySnapshot($legacySnap)['ok'] === true, 'BackupService stays backward-compatible with older v1 snapshots without smart_shelves');

    // 13d. Bulk Editing on Bookshelf
    $bulkStatusRes = $router->dispatch(
        new Request('POST', '/api/books/bulk', [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf7], '127.0.0.1', false, (string) json_encode([
            'book_ids' => [$pdfBookId, $pdfBookId2],
            'action' => 'status',
            'status' => 'reading',
        ])),
        $auth,
        $view
    );
    $bulkStatusJson = json_decode($bulkStatusRes->body(), true);
    assertTrue(
        $bulkStatusRes->status() === 200
        && ($bulkStatusJson['affected'] ?? 0) === 2
        && ($repo->findBookById($pdfBookId)['reading_status'] ?? '') === 'reading',
        'POST /api/books/bulk updates reading status across multiple books'
    );

    $bulkTagRes = $router->dispatch(
        new Request('POST', '/api/books/bulk', [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf7], '127.0.0.1', false, (string) json_encode([
            'book_ids' => [$pdfBookId, $pdfBookId2],
            'action' => 'tag_add',
            'tags' => 'cloud-sync, reference',
        ])),
        $auth,
        $view
    );
    assertTrue(
        $bulkTagRes->status() === 200
        && in_array('cloud-sync', $repo->findBookById($pdfBookId)['tags'] ?? [], true),
        'POST /api/books/bulk attaches tags to multiple selected books'
    );

    $bulkSeriesRes = $router->dispatch(
        new Request('POST', '/api/books/bulk', [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf7], '127.0.0.1', false, (string) json_encode([
            'book_ids' => [$pdfBookId, $pdfBookId2],
            'action' => 'series_set',
            'series_name' => 'Cloud Manuals',
        ])),
        $auth,
        $view
    );
    assertTrue(
        $bulkSeriesRes->status() === 200
        && ($repo->findBookById($pdfBookId2)['series_name'] ?? '') === 'Cloud Manuals',
        'POST /api/books/bulk assigns series across selected books'
    );

    // 13e. Smart Cross-Device Resume (Conflict-Safe Progress Sync)
    $progSave1 = $router->dispatch(
        new Request('POST', "/api/books/{$pdfBookId}/progress", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf7], '127.0.0.1', false, (string) json_encode([
            'format' => 'pdf',
            'position' => ['page' => 12, 'zoom' => 1.0],
            'label' => 'Page 12',
            'percent' => 40.0,
        ])),
        $auth,
        $view
    );
    $progSave1Json = json_decode($progSave1->body(), true);
    assertTrue(
        $progSave1->status() === 200 && ($progSave1Json['ok'] ?? false) === true && !empty($progSave1Json['updated_at']),
        'POST /api/books/{id}/progress returns updated_at sync timestamp'
    );

    $pdo->prepare('UPDATE reading_progress SET position_json = ?, location_label = ?, progress_percent = ?, updated_at = ? WHERE book_id = ? AND format = ?')
        ->execute([json_encode(['page' => 28, 'zoom' => 1.0]), 'Page 28', 85.0, '2099-01-01 00:00:00', $pdfBookId, 'pdf']);

    $progGet = $router->dispatch(
        new Request('GET', "/api/books/{$pdfBookId}/progress", ['format' => 'pdf'], [], ['accept' => 'application/json']),
        $auth,
        $view
    );
    $progGetJson = json_decode($progGet->body(), true);
    assertTrue(
        $progGet->status() === 200 && (int) ($progGetJson['progress']['position']['page'] ?? 0) === 28,
        'GET /api/books/{id}/progress returns latest cross-device position'
    );

    $progConflict = $router->dispatch(
        new Request('POST', "/api/books/{$pdfBookId}/progress", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf7], '127.0.0.1', false, (string) json_encode([
            'format' => 'pdf',
            'position' => ['page' => 13, 'zoom' => 1.0],
            'label' => 'Page 13',
            'percent' => 43.0,
            'base_updated_at' => (string) $progSave1Json['updated_at'],
        ])),
        $auth,
        $view
    );
    $progConflictJson = json_decode($progConflict->body(), true);
    assertTrue(
        $progConflict->status() === 409
        && ($progConflictJson['conflict'] ?? false) === true
        && (int) ($progConflictJson['server_progress']['position']['page'] ?? 0) === 28
        && (int) ($readingRepo->progressForBookFormat($pdfBookId, 'pdf')['position']['page'] ?? 0) === 28,
        'Stale device progress save returns 409 Conflict and preserves newer cross-device position'
    );

    $progForce = $router->dispatch(
        new Request('POST', "/api/books/{$pdfBookId}/progress", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf7], '127.0.0.1', false, (string) json_encode([
            'format' => 'pdf',
            'position' => ['page' => 13, 'zoom' => 1.0],
            'label' => 'Page 13',
            'percent' => 43.0,
            'base_updated_at' => (string) $progSave1Json['updated_at'],
            'force' => true,
        ])),
        $auth,
        $view
    );
    assertTrue(
        $progForce->status() === 200
        && (int) ($readingRepo->progressForBookFormat($pdfBookId, 'pdf')['position']['page'] ?? 0) === 13,
        'Forced progress save ("Keep Here") overrides intentionally'
    );

    // 13f. PWA Manifest Share Target, Offline Pin UI, Metadata Lookup UI, Reader Sync Banner & System Offline Panel
    $manifest = json_decode((string) file_get_contents($rootDir . '/public/manifest.webmanifest'), true);
    assertTrue(
        is_array($manifest) && ($manifest['share_target']['action'] ?? '') === '/share-target',
        'manifest.webmanifest defines valid PWA Web Share Target at /share-target'
    );

    $sysPage7 = $router->dispatch(new Request('GET', '/system'), $auth, $view);
    assertTrue(
        $sysPage7->status() === 200
        && str_contains($sysPage7->body(), 'id="offline-storage-panel"')
        && str_contains($sysPage7->body(), 'id="clear-offline-data-btn"')
        && !str_contains($sysPage7->body(), ' style="'),
        'GET /system renders Offline Device Storage panel with 1-tap Clear button and zero inline styles'
    );

    $bookShow7 = $router->dispatch(new Request('GET', "/books/{$pdfBookId}"), $auth, $view);
    assertTrue(
        $bookShow7->status() === 200
        && str_contains($bookShow7->body(), 'id="offline-pin-btn"')
        && !str_contains($bookShow7->body(), ' style="'),
        'GET /books/{id} renders opt-in Pin Offline button without inline styles'
    );

    $bookEdit7 = $router->dispatch(new Request('GET', "/books/{$pdfBookId}/edit"), $auth, $view);
    assertTrue(
        $bookEdit7->status() === 200
        && str_contains($bookEdit7->body(), 'id="metadata-lookup-studio"')
        && !str_contains($bookEdit7->body(), ' style="'),
        'GET /books/{id}/edit renders Online Metadata Lookup card without inline styles'
    );

    $readerPage7 = $router->dispatch(new Request('GET', "/books/{$pdfBookId}/read"), $auth, $view);
    assertTrue(
        $readerPage7->status() === 200
        && str_contains($readerPage7->body(), 'id="reader-sync-banner"'),
        'GET /books/{id}/read renders Cross-Device Resume sync banner'
    );

    // 13g. Bulk Delete cleans up books & stored files cleanly
    $bulkDeleteRes = $router->dispatch(
        new Request('POST', '/api/books/bulk', [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf7], '127.0.0.1', false, (string) json_encode([
            'book_ids' => [$pdfBookId, $pdfBookId2],
            'action' => 'delete',
        ])),
        $auth,
        $view
    );
    assertTrue(
        $bulkDeleteRes->status() === 200
        && $repo->findBookById($pdfBookId) === null
        && $repo->findBookById($pdfBookId2) === null,
        'POST /api/books/bulk delete removes selected books and cleans up stored files'
    );

    assertTrue(($orgRepo->hubCounts()['smart_shelves'] ?? 0) >= 1, 'OrganizationRepository::hubCounts() counts smart_shelves accurately');

    $orgRepoSrc = (string) file_get_contents($rootDir . '/src/Repositories/OrganizationRepository.php');
    assertTrue(
        str_contains($orgRepoSrc, 'SELECT DISTINCT ba.author_id, b.id, b.title, b.cover_storage_key, b.created_at')
        && str_contains($orgRepoSrc, 'GROUP BY a.id, a.name, a.sort_name'),
        'OrganizationRepository author queries include ORDER BY columns for MySQL 8/TiDB ONLY_FULL_GROUP_BY'
    );
    $authorsPage7 = $router->dispatch(new Request('GET', '/authors'), $auth, $view);
    assertTrue(
        $authorsPage7->status() === 200 && str_contains($authorsPage7->body(), 'Authors &amp; Translators'),
        'GET /authors renders cleanly with cover previews'
    );

    $ssDelRes = $router->dispatch(new Request('POST', "/smart-shelves/{$smartShelfId}/delete", [], ['_csrf' => $csrf7]), $auth, $view);
    assertTrue($ssDelRes->status() === 302 && $smartShelfRepo->findById($smartShelfId) === null, 'POST /smart-shelves/{id}/delete removes smart shelf cleanly');

    // =========================================================================
    // 14. Telegram Bot Ingestion & Webhook Management
    // =========================================================================
    echo "\n14. Telegram Bot Ingestion & Webhook Management\n";

    $tgStrongKey = str_repeat('a1b2', 16);
    $tgConfigDerived = Config::fromArray($rootDir, [
        'APP_ENV' => 'production',
        'APP_URL' => 'https://mythos.example.com',
        'APP_KEY' => $tgStrongKey,
        'TELEGRAM_BOT_TOKEN' => '123456:TEST_SECRET_TOKEN_XYZ',
        'TELEGRAM_ALLOWED_USER_ID' => '424242, 999001',
    ]);
    assertTrue($tgConfigDerived->isTelegramConfigured(), 'Config::isTelegramConfigured() succeeds with token, allowed user IDs, and derived APP_KEY secret');
    assertTrue($tgConfigDerived->telegramAllowedUserIds() === [424242, 999001], 'Config parses comma-separated TELEGRAM_ALLOWED_USER_ID values');
    assertTrue($tgConfigDerived->isTelegramAllowedUser(424242) && !$tgConfigDerived->isTelegramAllowedUser(111111), 'Config::isTelegramAllowedUser() enforces allowlist');
    assertTrue(strlen($tgConfigDerived->telegramWebhookSecret()) === 64 && !$tgConfigDerived->hasCustomTelegramWebhookSecret(), 'Config derives deterministic 64-char webhook secret from APP_KEY when custom secret omitted');

    $tgConfigDisabled = Config::fromArray($rootDir, [
        'APP_ENV' => 'production',
        'APP_URL' => 'https://mythos.example.com',
        'APP_KEY' => $tgStrongKey,
    ]);
    assertTrue(!$tgConfigDisabled->isTelegramConfigured(), 'Config::isTelegramConfigured() is false when TELEGRAM_BOT_TOKEN is omitted');

    assertTrue(
        !BotGuard::shouldBlock(new Request('POST', '/webhook/telegram', [], [], [])),
        'BotGuard allows POST /webhook/telegram without User-Agent (Telegram webhook compatibility)'
    );
    assertTrue(
        BotGuard::shouldBlock(new Request('GET', '/webhook/telegram', [], [], [])),
        'BotGuard still blocks GET /webhook/telegram with empty User-Agent'
    );

    assertTrue(
        TelegramBotService::maskToken('Error calling /bot123456:TEST_SECRET_TOKEN_XYZ/getMe', '123456:TEST_SECRET_TOKEN_XYZ') === 'Error calling /bot[REDACTED_BOT_TOKEN]/getMe',
        'TelegramBotService::maskToken() scrubs bot tokens from error strings'
    );
    assertTrue(
        TelegramBotService::isSafeTelegramFilePath('documents/file_42.epub')
        && !TelegramBotService::isSafeTelegramFilePath('../etc/passwd')
        && !TelegramBotService::isSafeTelegramFilePath('https://evil.example/a.epub'),
        'TelegramBotService::isSafeTelegramFilePath() rejects traversal and external URLs'
    );

    $parsedCap = TelegramController::parseCaptionDirectives('Great novel #scifi #space_opera status:reading #SCIFI');
    assertTrue(
        $parsedCap['reading_status'] === 'reading'
        && $parsedCap['tags'] === ['scifi', 'space opera'],
        'TelegramController::parseCaptionDirectives() extracts deduplicated #tags and status:reading'
    );

    $tgEpubPath = $tmpDir . '/telegram_earthsea.epub';
    createSampleEpub($tgEpubPath);
    $tgEpubBytes = (string) file_get_contents($tgEpubPath);

    $tgApiCalls = [];
    $tgMockDownloadPayload = $tgEpubBytes;
    $tgService = new TelegramBotService(
        $tgConfigDerived->telegramBotToken(),
        static function (string $method, array $params) use (&$tgApiCalls, &$tgMockDownloadPayload): array {
            $tgApiCalls[] = ['method' => $method, 'params' => $params];
            return match ($method) {
                'getFile' => [
                    'status' => 200,
                    'body' => (string) json_encode([
                        'ok' => true,
                        'result' => [
                            'file_id' => $params['file_id'] ?? 'f1',
                            'file_path' => 'documents/earthsea.epub',
                            'file_size' => strlen($tgMockDownloadPayload),
                        ],
                    ]),
                ],
                'getMe' => [
                    'status' => 200,
                    'body' => (string) json_encode([
                        'ok' => true,
                        'result' => ['id' => 777, 'username' => 'mythos_test_bot', 'first_name' => 'Mythos Bot'],
                    ]),
                ],
                'getWebhookInfo' => [
                    'status' => 200,
                    'body' => (string) json_encode([
                        'ok' => true,
                        'result' => [
                            'url' => 'https://mythos.example.com/webhook/telegram',
                            'pending_update_count' => 0,
                        ],
                    ]),
                ],
                default => [
                    'status' => 200,
                    'body' => (string) json_encode(['ok' => true, 'result' => true]),
                ],
            };
        },
        static function (string $filePath, string $destPath, int $maxBytes) use (&$tgMockDownloadPayload): int {
            if (strlen($tgMockDownloadPayload) > $maxBytes) {
                throw new RuntimeException('Downloaded file exceeded maximum allowed size.');
            }
            file_put_contents($destPath, $tgMockDownloadPayload);
            return strlen($tgMockDownloadPayload);
        }
    );

    $tgStorage = new LocalStorage($tmpDir . '/tg_storage', $tgStrongKey);
    $tgControllerDisabled = new TelegramController($tgConfigDisabled, $repo, $tgStorage, new TelegramBotService(''));
    $tgController = new TelegramController($tgConfigDerived, $repo, $tgStorage, $tgService);
    $tgSecret = $tgConfigDerived->telegramWebhookSecret();

    $tgRes404 = $tgControllerDisabled->webhook(new Request('POST', '/webhook/telegram', [], [], [], '127.0.0.1', true, '{}'));
    assertTrue($tgRes404->status() === 404, 'POST /webhook/telegram returns 404 when Telegram bot is not configured');

    $tgRes403 = $tgController->webhook(new Request('POST', '/webhook/telegram', [], [], ['x-telegram-bot-api-secret-token' => 'wrong'], '127.0.0.1', true, '{}'));
    assertTrue($tgRes403->status() === 403, 'POST /webhook/telegram returns 403 on wrong secret header');

    $tgApiCalls = [];
    $tgUnauthPayload = (string) json_encode([
        'update_id' => 1001,
        'message' => [
            'message_id' => 10,
            'from' => ['id' => 888888],
            'chat' => ['id' => 888888, 'type' => 'private'],
            'text' => '/status',
        ],
    ]);
    $tgUnauthRes = $tgController->webhook(new Request('POST', '/webhook/telegram', [], [], ['x-telegram-bot-api-secret-token' => $tgSecret], '127.0.0.1', true, $tgUnauthPayload));
    assertTrue(
        $tgUnauthRes->status() === 200 && $tgApiCalls === [],
        'POST /webhook/telegram silently ignores unauthorized Telegram user IDs without sending replies'
    );

    $tgApiCalls = [];
    $tgGroupPayload = (string) json_encode([
        'update_id' => 1002,
        'message' => [
            'message_id' => 11,
            'from' => ['id' => 424242],
            'chat' => ['id' => -10012345, 'type' => 'group'],
            'text' => '/status',
        ],
    ]);
    $tgGroupRes = $tgController->webhook(new Request('POST', '/webhook/telegram', [], [], ['x-telegram-bot-api-secret-token' => $tgSecret], '127.0.0.1', true, $tgGroupPayload));
    assertTrue(
        $tgGroupRes->status() === 200 && $tgApiCalls === [],
        'POST /webhook/telegram ignores group chats even from allowlisted users'
    );

    $tgApiCalls = [];
    $tgBooksBefore = $repo->countBooks();
    $tgImportPayload = (string) json_encode([
        'update_id' => 1003,
        'message' => [
            'message_id' => 20,
            'from' => ['id' => 424242],
            'chat' => ['id' => 424242, 'type' => 'private'],
            'caption' => '#fantasy #earthsea_cycle status:reading',
            'document' => [
                'file_id' => 'BQACAgIAAxkBA_earthsea',
                'file_name' => 'A Wizard of Earthsea.epub',
                'mime_type' => 'application/epub+zip',
                'file_size' => strlen($tgEpubBytes),
            ],
        ],
    ]);
    $tgImportRes = $tgController->webhook(new Request('POST', '/webhook/telegram', [], [], ['x-telegram-bot-api-secret-token' => $tgSecret], '127.0.0.1', true, $tgImportPayload));
    $tgImportJson = json_decode($tgImportRes->body(), true);
    $tgSentMessages = array_values(array_filter($tgApiCalls, static fn (array $c): bool => $c['method'] === 'sendMessage'));
    $tgLastReply = (string) ($tgSentMessages[0]['params']['text'] ?? '');
    $tgMatchedBooks = $repo->queryBooks(['q' => 'A Wizard of Earthsea'], 'date_added_desc');
    $tgImportedBook = $tgMatchedBooks !== [] ? $repo->findBookById((int) $tgMatchedBooks[0]['id']) : null;

    assertTrue(
        $tgImportRes->status() === 200
        && ($tgImportJson['action'] ?? '') === 'imported'
        && $repo->countBooks() === $tgBooksBefore + 1
        && $tgImportedBook !== null
        && $tgImportedBook['title'] === 'A Wizard of Earthsea'
        && in_array('Ursula K. Le Guin', $tgImportedBook['authors'] ?? [], true)
        && !empty($tgImportedBook['cover_storage_key'])
        && $tgImportedBook['reading_status'] === 'reading'
        && in_array('earthsea cycle', $tgImportedBook['tags'] ?? [], true)
        && str_contains($tgLastReply, 'Added to Mythos Library')
        && str_contains($tgLastReply, 'https://mythos.example.com/books/' . $tgImportedBook['id']),
        'Forwarded EPUB imports book, author, embedded cover, caption tags/status, and replies with links'
    );

    $tgApiCalls = [];
    $tgStorageCountBeforeDup = count($tgStorage->listObjects(''));
    $tgDupRes = $tgController->webhook(new Request('POST', '/webhook/telegram', [], [], ['x-telegram-bot-api-secret-token' => $tgSecret], '127.0.0.1', true, $tgImportPayload));
    $tgDupJson = json_decode($tgDupRes->body(), true);
    $tgDupReplies = array_values(array_filter($tgApiCalls, static fn (array $c): bool => $c['method'] === 'sendMessage'));
    assertTrue(
        $tgDupRes->status() === 200
        && ($tgDupJson['action'] ?? '') === 'duplicate'
        && $repo->countBooks() === $tgBooksBefore + 1
        && count($tgStorage->listObjects('')) === $tgStorageCountBeforeDup
        && str_contains((string) ($tgDupReplies[0]['params']['text'] ?? ''), 'Already in your library'),
        'Duplicate EPUB forward/retry is caught by SHA-256 without creating duplicate DB rows or storage objects'
    );

    $tgApiCalls = [];
    $tgBigPayload = (string) json_encode([
        'update_id' => 1004,
        'message' => [
            'message_id' => 21,
            'from' => ['id' => 424242],
            'chat' => ['id' => 424242, 'type' => 'private'],
            'document' => [
                'file_id' => 'BQACAgIAAxkBA_huge',
                'file_name' => 'Huge Manga Omnibus.cbz',
                'file_size' => 25 * 1024 * 1024,
            ],
        ],
    ]);
    $tgBigRes = $tgController->webhook(new Request('POST', '/webhook/telegram', [], [], ['x-telegram-bot-api-secret-token' => $tgSecret], '127.0.0.1', true, $tgBigPayload));
    $tgBigJson = json_decode($tgBigRes->body(), true);
    $tgBigGetFileCalls = array_filter($tgApiCalls, static fn (array $c): bool => $c['method'] === 'getFile');
    assertTrue(
        $tgBigRes->status() === 200
        && ($tgBigJson['action'] ?? '') === 'exceeds_telegram_limit'
        && count($tgBigGetFileCalls) === 0
        && str_contains((string) ($tgApiCalls[0]['params']['text'] ?? ''), 'https://mythos.example.com/manage'),
        'File exceeding Telegram 20 MB Bot API limit is rejected before download with web upload link'
    );

    $tgApiCalls = [];
    $tgBadExtPayload = (string) json_encode([
        'update_id' => 1005,
        'message' => [
            'message_id' => 22,
            'from' => ['id' => 424242],
            'chat' => ['id' => 424242, 'type' => 'private'],
            'document' => [
                'file_id' => 'BQACAgIAAxkBA_exe',
                'file_name' => 'not-a-book.exe',
                'file_size' => 1234,
            ],
        ],
    ]);
    $tgBadExtRes = $tgController->webhook(new Request('POST', '/webhook/telegram', [], [], ['x-telegram-bot-api-secret-token' => $tgSecret], '127.0.0.1', true, $tgBadExtPayload));
    assertTrue(
        $tgBadExtRes->status() === 200
        && (json_decode($tgBadExtRes->body(), true)['action'] ?? '') === 'unsupported_format'
        && str_contains((string) ($tgApiCalls[0]['params']['text'] ?? ''), 'Unsupported file format'),
        'Unsupported file extension is rejected cleanly with supported format list'
    );

    $tgApiCalls = [];
    $tgMockDownloadPayload = 'THIS_IS_NOT_A_ZIP_EPUB_FILE';
    $tgSpoofPayload = (string) json_encode([
        'update_id' => 1006,
        'message' => [
            'message_id' => 23,
            'from' => ['id' => 424242],
            'chat' => ['id' => 424242, 'type' => 'private'],
            'document' => [
                'file_id' => 'BQACAgIAAxkBA_spoof',
                'file_name' => 'spoofed.epub',
                'file_size' => strlen($tgMockDownloadPayload),
            ],
        ],
    ]);
    $tgSpoofRes = $tgController->webhook(new Request('POST', '/webhook/telegram', [], [], ['x-telegram-bot-api-secret-token' => $tgSecret], '127.0.0.1', true, $tgSpoofPayload));
    $tgSpoofReplies = array_values(array_filter($tgApiCalls, static fn (array $c): bool => $c['method'] === 'sendMessage'));
    assertTrue(
        $tgSpoofRes->status() === 200
        && (json_decode($tgSpoofRes->body(), true)['action'] ?? '') === 'invalid_magic_bytes'
        && $repo->countBooks() === $tgBooksBefore + 1
        && str_contains((string) ($tgSpoofReplies[0]['params']['text'] ?? ''), 'File validation failed'),
        'Spoofed .epub with invalid magic bytes is rejected before storing'
    );

    $tgApiCalls = [];
    $tgStatusPayload = (string) json_encode([
        'update_id' => 1007,
        'message' => [
            'message_id' => 24,
            'from' => ['id' => 424242],
            'chat' => ['id' => 424242, 'type' => 'private'],
            'text' => '/status',
        ],
    ]);
    $tgController->webhook(new Request('POST', '/webhook/telegram', [], [], ['x-telegram-bot-api-secret-token' => $tgSecret], '127.0.0.1', true, $tgStatusPayload));
    assertTrue(
        str_contains((string) ($tgApiCalls[0]['params']['text'] ?? ''), 'Mythos Library Status')
        && str_contains((string) ($tgApiCalls[0]['params']['text'] ?? ''), 'Storage:'),
        '/status command replies with library book count and storage usage'
    );

    $tgApiCalls = [];
    $tgSearchPayload = (string) json_encode([
        'update_id' => 1008,
        'message' => [
            'message_id' => 25,
            'from' => ['id' => 424242],
            'chat' => ['id' => 424242, 'type' => 'private'],
            'text' => '/search Earthsea',
        ],
    ]);
    $tgController->webhook(new Request('POST', '/webhook/telegram', [], [], ['x-telegram-bot-api-secret-token' => $tgSecret], '127.0.0.1', true, $tgSearchPayload));
    assertTrue(
        str_contains((string) ($tgApiCalls[0]['params']['text'] ?? ''), 'A Wizard of Earthsea')
        && str_contains((string) ($tgApiCalls[0]['params']['text'] ?? ''), 'Ursula K. Le Guin'),
        '/search command returns matching library books with authors and links'
    );

    $sysTgController = new SystemController($tgConfigDerived, $pdo, $auth, $repo, $tgStorage, $view, null, null, $tgService);
    $sysTgPage = $sysTgController->index(new Request('GET', '/system'));
    assertTrue(
        $sysTgPage->status() === 200
        && str_contains($sysTgPage->body(), 'id="telegram-bot-panel"')
        && str_contains($sysTgPage->body(), 'https://mythos.example.com/webhook/telegram')
        && !str_contains($sysTgPage->body(), ' style="'),
        'GET /system renders Telegram Bot Ingestion panel with zero inline styles'
    );

    $tgApiCalls = [];
    $regRes = $sysTgController->telegramRegisterWebhook(new Request('POST', '/system/telegram/register', [], ['_csrf' => $csrf7]));
    $regMethods = array_column($tgApiCalls, 'method');
    assertTrue(
        $regRes->status() === 302
        && in_array('setWebhook', $regMethods, true)
        && in_array('setMyCommands', $regMethods, true),
        'POST /system/telegram/register registers webhook and syncs bot commands'
    );

    $tgApiCalls = [];
    $statusUiRes = $sysTgController->telegramStatus(new Request('POST', '/system/telegram/status', [], ['_csrf' => $csrf7]));
    assertTrue(
        $statusUiRes->status() === 200
        && str_contains($statusUiRes->body(), '@mythos_test_bot')
        && str_contains($statusUiRes->body(), '(Matches)'),
        'POST /system/telegram/status renders live Telegram bot identity and matching webhook URL'
    );

    if ($tgImportedBook !== null) {
        $repo->deleteBook((int) $tgImportedBook['id']);
    }
};
