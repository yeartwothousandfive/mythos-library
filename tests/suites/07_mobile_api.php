<?php

declare(strict_types=1);

use Mythos\Core\Auth;
use Mythos\Core\Csrf;
use Mythos\Core\Logger;
use Mythos\Core\RateLimiter;
use Mythos\Core\Request;
use Mythos\Core\Router;
use Mythos\Core\View;
use Mythos\Repositories\BookRepository;
use Mythos\Storage\LocalStorage;

/**
 * Suite 07: Mobile API v1 — Stateless Bearer Auth, Sync, Reader Progress, Annotations,
 * Direct-to-Storage Uploads, Apache Header Extraction & Web Device Revocation.
 *
 * @param array<string, mixed> $state
 */
return static function (array &$state): void {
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
    $tmpDir = (string) $state['tmpDir'];

    echo "\n16. Mobile API v1 (Stateless Bearer Auth, Sync, Uploads & Revocation)\n";

    // 16a. Request::bearerToken() & Logger Bearer token scrubbing
    $bearerReq = new Request('GET', '/api/v1/auth/me', [], [], ['Authorization' => 'Bearer mythos_m1_' . str_repeat('b', 64)]);
    assertTrue($bearerReq->bearerToken() === 'mythos_m1_' . str_repeat('b', 64), 'Request::bearerToken() extracts Bearer token accurately');
    $scrubbedBearer = Logger::scrub('Header Authorization: Bearer mythos_m1_' . str_repeat('c', 64));
    assertTrue(!str_contains($scrubbedBearer, str_repeat('c', 16)), 'Logger::scrub() redacts Bearer and mythos_m1_ tokens');

    // 16b. Unauthenticated /api/v1/* requests always return 401 JSON with WWW-Authenticate
    $unauthMe = $router->dispatch(new Request('GET', '/api/v1/auth/me'), $auth, $view);
    assertTrue(
        $unauthMe->status() === 401 && str_contains((string) $unauthMe->header('WWW-Authenticate'), 'Bearer'),
        'Unauthenticated GET /api/v1/auth/me returns 401 JSON with WWW-Authenticate: Bearer'
    );

    $unknownV1 = $router->dispatch(new Request('GET', '/api/v1/does-not-exist'), $auth, $view);
    assertTrue($unknownV1->status() === 404 && str_contains($unknownV1->body(), '"error"'), 'Unknown /api/v1/* route returns clean 404 JSON');

    // 16c. Mobile PIN login shares RateLimiter & issues hashed revocable Bearer token
    $limiter->reset();
    $badPinRes = $router->dispatch(new Request(
        'POST',
        '/api/v1/auth/login',
        [],
        [],
        ['content-type' => 'application/json'],
        '198.51.100.88',
        true,
        (string) json_encode(['pin' => '000000', 'device_name' => 'Pixel 9', 'app_version' => '1.0.0'])
    ), $auth, $view);
    $badPinData = json_decode($badPinRes->body(), true);
    assertTrue(
        $badPinRes->status() === 401 && ($badPinData['reason'] ?? '') === 'invalid_pin' && ($badPinData['attempts_until_lock'] ?? 0) === 4,
        'POST /api/v1/auth/login rejects wrong PIN and decrements shared RateLimiter bucket'
    );

    $limiter->reset();
    $loginRes = $router->dispatch(new Request(
        'POST',
        '/api/v1/auth/login',
        [],
        [],
        ['content-type' => 'application/json'],
        '198.51.100.88',
        true,
        (string) json_encode(['pin' => '482913', 'device_name' => 'Pixel 9 Pro', 'app_version' => '1.0.0'])
    ), $auth, $view);
    $loginData = json_decode($loginRes->body(), true);
    $rawToken = (string) ($loginData['token'] ?? '');
    $tokenId = (int) ($loginData['token_id'] ?? 0);
    assertTrue(
        $loginRes->status() === 200
        && str_starts_with($rawToken, 'mythos_m1_')
        && $tokenId > 0
        && !empty($loginData['expires_at']),
        'POST /api/v1/auth/login verifies valid 6-digit PIN and issues mythos_m1_ Bearer token'
    );

    // Ensure raw token is NOT stored in DB (only HMAC hash)
    $storedHash = (string) $pdo->query("SELECT token_hash FROM api_tokens WHERE id = {$tokenId}")->fetchColumn();
    assertTrue(
        strlen($storedHash) === 64 && $storedHash !== $rawToken && !str_contains($storedHash, 'mythos_m1_'),
        'api_tokens stores only a 64-char keyed HMAC hash, never the raw Bearer token'
    );

    $authHeaders = ['authorization' => 'Bearer ' . $rawToken, 'accept' => 'application/json'];

    // 16d. Authenticated GET /api/v1/auth/me works even when PHP web session is logged out
    $savedSession = $_SESSION;
    $_SESSION = [];
    $meRes = $router->dispatch(new Request('GET', '/api/v1/auth/me', [], [], $authHeaders), $auth, $view);
    $meData = json_decode($meRes->body(), true);
    assertTrue(
        $meRes->status() === 200 && ($meData['device']['device_name'] ?? '') === 'Pixel 9 Pro',
        'GET /api/v1/auth/me authenticates statelessly via Bearer token without PHP session'
    );

    // 16e. Stateless DB-backed direct upload lifecycle (init -> PUT -> complete)
    $epubPath = $tmpDir . '/mobile_earthsea.epub';
    createSampleEpub($epubPath);
    $epubBytes = (string) file_get_contents($epubPath);
    $epubSha = hash('sha256', $epubBytes);

    $initRes = $router->dispatch(new Request(
        'POST',
        '/api/v1/uploads/init',
        [],
        [],
        $authHeaders,
        '127.0.0.1',
        false,
        (string) json_encode([
            'filename' => 'A Wizard of Earthsea Mobile.epub',
            'size' => strlen($epubBytes),
            'sha256' => $epubSha,
        ])
    ), $auth, $view);
    $initData = json_decode($initRes->body(), true);
    $uploadId = (string) ($initData['upload_id'] ?? '');
    $uploadUrl = (string) ($initData['upload_url'] ?? '');
    assertTrue(
        $initRes->status() === 200
        && strlen($uploadId) === 32
        && str_starts_with($uploadUrl, '/api/v1/local-storage/upload?')
        && ($initData['requires_auth'] ?? false) === true,
        'POST /api/v1/uploads/init issues DB-backed ticket and local dev upload URL'
    );

    $parsedUploadUrl = parse_url($uploadUrl);
    $uploadQuery = [];
    parse_str((string) ($parsedUploadUrl['query'] ?? ''), $uploadQuery);
    $putRes = $router->dispatch(new Request(
        'PUT',
        (string) ($parsedUploadUrl['path'] ?? ''),
        $uploadQuery,
        [],
        $authHeaders,
        '127.0.0.1',
        false,
        $epubBytes
    ), $auth, $view);
    assertTrue($putRes->status() === 200, 'PUT /api/v1/local-storage/upload stores EPUB bytes cleanly');

    $completeRes = $router->dispatch(new Request(
        'POST',
        '/api/v1/uploads/complete',
        [],
        [],
        $authHeaders,
        '127.0.0.1',
        false,
        (string) json_encode(['upload_id' => $uploadId, 'sha256' => $epubSha])
    ), $auth, $view);
    $completeData = json_decode($completeRes->body(), true);
    $mobileBookId = (int) ($completeData['book_id'] ?? 0);
    assertTrue(
        $completeRes->status() === 201
        && $mobileBookId > 0
        && ($completeData['has_cover'] ?? false) === true
        && ($completeData['title'] ?? '') === 'A Wizard of Earthsea',
        'POST /api/v1/uploads/complete validates magic bytes, extracts metadata & cover, and creates book'
    );

    // 16f. Sync (full + delta), Book detail, Cover ETag 304, File Source & Raw
    $syncRes = $router->dispatch(new Request('GET', '/api/v1/sync', [], [], $authHeaders), $auth, $view);
    $syncData = json_decode($syncRes->body(), true);
    assertTrue(
        $syncRes->status() === 200
        && ($syncData['full_sync'] ?? false) === true
        && in_array($mobileBookId, $syncData['existing_book_ids'] ?? [], true)
        && !empty($syncData['server_time_utc']),
        'GET /api/v1/sync returns full catalog snapshot with existing_book_ids for deletion pruning'
    );

    $deltaRes = $router->dispatch(new Request('GET', '/api/v1/sync', ['since' => '2099-01-01T00:00:00Z'], [], $authHeaders), $auth, $view);
    $deltaData = json_decode($deltaRes->body(), true);
    assertTrue(
        $deltaRes->status() === 200
        && ($deltaData['full_sync'] ?? true) === false
        && ($deltaData['books'] ?? null) === []
        && in_array($mobileBookId, $deltaData['existing_book_ids'] ?? [], true),
        'GET /api/v1/sync?since=... performs incremental delta sync while preserving existing_book_ids'
    );

    $coverRes = $router->dispatch(new Request('GET', "/api/v1/books/{$mobileBookId}/cover", [], [], $authHeaders), $auth, $view);
    $coverEtag = (string) $coverRes->header('ETag');
    $cover304 = $router->dispatch(new Request('GET', "/api/v1/books/{$mobileBookId}/cover", [], [], array_merge($authHeaders, ['if-none-match' => $coverEtag])), $auth, $view);
    assertTrue($coverRes->status() === 200 && $coverEtag !== '' && $cover304->status() === 304, 'GET /api/v1/books/{id}/cover supports ETag and 304 Not Modified');

    $detailRes = $router->dispatch(new Request('GET', "/api/v1/books/{$mobileBookId}", [], [], $authHeaders), $auth, $view);
    $detailData = json_decode($detailRes->body(), true);
    $mobileFileId = (int) ($detailData['book']['files'][0]['id'] ?? 0);
    $sourceRes = $router->dispatch(new Request('GET', "/api/v1/books/{$mobileBookId}/files/{$mobileFileId}/source", [], [], $authHeaders), $auth, $view);
    $sourceData = json_decode($sourceRes->body(), true);
    assertTrue(
        $sourceRes->status() === 200
        && ($sourceData['url'] ?? '') === "/api/v1/books/{$mobileBookId}/files/{$mobileFileId}/raw"
        && ($sourceData['requires_auth'] ?? false) === true
        && ($sourceData['sha256'] ?? '') === $epubSha,
        'GET /api/v1/books/{id}/files/{fileId}/source returns URL, requires_auth flag, and SHA-256 checksum'
    );

    $rawRes = $router->dispatch(new Request('GET', "/api/v1/books/{$mobileBookId}/files/{$mobileFileId}/raw", [], [], $authHeaders), $auth, $view);
    assertTrue($rawRes->status() === 200, 'GET /api/v1/books/{id}/files/{fileId}/raw streams local book bytes');

    // 16g. Conflict-safe reading progress sync & Annotations CRUD
    $prog1 = $router->dispatch(new Request(
        'POST',
        "/api/v1/books/{$mobileBookId}/progress",
        [],
        [],
        $authHeaders,
        '127.0.0.1',
        false,
        (string) json_encode([
            'file_id' => $mobileFileId,
            'format' => 'epub',
            'position' => ['cfi' => 'epubcfi(/6/4!/4/2/1:0)', 'sectionIndex' => 2, 'fraction' => 0.45],
            'label' => 'Chapter 2',
            'percent' => 45.0,
        ])
    ), $auth, $view);
    assertTrue($prog1->status() === 200, 'POST /api/v1/books/{id}/progress saves EPUB CFI position');

    $progConflict = $router->dispatch(new Request(
        'POST',
        "/api/v1/books/{$mobileBookId}/progress",
        [],
        [],
        $authHeaders,
        '127.0.0.1',
        false,
        (string) json_encode([
            'file_id' => $mobileFileId,
            'format' => 'epub',
            'position' => ['cfi' => 'epubcfi(/6/2!/4/2/1:0)', 'sectionIndex' => 1, 'fraction' => 0.15],
            'percent' => 15.0,
            'base_updated_at' => '2020-01-01T00:00:00Z',
        ])
    ), $auth, $view);
    assertTrue($progConflict->status() === 409, 'POST /api/v1/books/{id}/progress detects stale base_updated_at with 409 Conflict');

    $hlCreate = $router->dispatch(new Request(
        'POST',
        "/api/v1/books/{$mobileBookId}/highlights",
        [],
        [],
        $authHeaders,
        '127.0.0.1',
        false,
        (string) json_encode([
            'file_id' => $mobileFileId,
            'format' => 'epub',
            'selected_text' => 'Only in silence the word',
            'color' => 'amber',
            'note' => 'Opening epigraph',
            'position' => ['cfi' => 'epubcfi(/6/2!/4/2/1:0)', 'sectionIndex' => 0, 'fraction' => 0.02],
            'location_label' => 'Prologue',
        ])
    ), $auth, $view);
    $hlData = json_decode($hlCreate->body(), true);
    $hlId = (int) ($hlData['highlight']['id'] ?? 0);
    assertTrue($hlCreate->status() === 201 && $hlId > 0, 'POST /api/v1/books/{id}/highlights creates CFI highlight');

    $hlPatch = $router->dispatch(new Request(
        'PATCH',
        "/api/v1/books/{$mobileBookId}/highlights/{$hlId}",
        [],
        [],
        $authHeaders,
        '127.0.0.1',
        false,
        (string) json_encode(['color' => 'sky'])
    ), $auth, $view);
    $hlPatchData = json_decode($hlPatch->body(), true);
    assertTrue(
        $hlPatch->status() === 200
        && ($hlPatchData['highlight']['color'] ?? '') === 'sky'
        && ($hlPatchData['highlight']['note'] ?? '') === 'Opening epigraph',
        'PATCH /api/v1/books/{id}/highlights/{itemId} updates color while preserving existing note'
    );

    $hlDel = $router->dispatch(new Request('DELETE', "/api/v1/books/{$mobileBookId}/highlights/{$hlId}", [], [], $authHeaders), $auth, $view);
    assertTrue($hlDel->status() === 200, 'DELETE /api/v1/books/{id}/highlights/{itemId} deletes highlight cleanly');

    // 16h. Favorite, Status, Rating, Metadata PATCH, Filters, Sessions & Book DELETE
    $favRes = $router->dispatch(new Request('POST', "/api/v1/books/{$mobileBookId}/favorite", [], [], $authHeaders), $auth, $view);
    $statRes = $router->dispatch(new Request('POST', "/api/v1/books/{$mobileBookId}/status", [], [], $authHeaders, '127.0.0.1', false, (string) json_encode(['reading_status' => 'reading'])), $auth, $view);
    $rateRes = $router->dispatch(new Request('POST', "/api/v1/books/{$mobileBookId}/rating", [], [], $authHeaders, '127.0.0.1', false, (string) json_encode(['rating' => 5])), $auth, $view);
    $patchBookRes = $router->dispatch(new Request('PATCH', "/api/v1/books/{$mobileBookId}", [], [], $authHeaders, '127.0.0.1', false, (string) json_encode(['subtitle' => 'Earthsea #1', 'tags' => ['mobile-filter-tag']])), $auth, $view);
    $patchBookData = json_decode($patchBookRes->body(), true);
    assertTrue(
        $favRes->status() === 200
        && $statRes->status() === 200
        && $rateRes->status() === 200
        && $patchBookRes->status() === 200
        && ($patchBookData['book']['subtitle'] ?? '') === 'Earthsea #1',
        'Mobile API updates favorite, status, rating, and book metadata cleanly'
    );

    // Regression: malformed/missing rating payload returns 422 instead of wiping rating; explicit null clears it
    $badRateRes = $router->dispatch(new Request('POST', "/api/v1/books/{$mobileBookId}/rating", [], [], $authHeaders, '127.0.0.1', false, '{}'), $auth, $view);
    $afterBadRate = $repo->findBookById($mobileBookId);
    $clearRateRes = $router->dispatch(new Request('POST', "/api/v1/books/{$mobileBookId}/rating", [], [], $authHeaders, '127.0.0.1', false, (string) json_encode(['rating' => null])), $auth, $view);
    $afterClearRate = $repo->findBookById($mobileBookId);
    assertTrue(
        $badRateRes->status() === 422
        && (int) ($afterBadRate['personal_rating'] ?? 0) === 5
        && $clearRateRes->status() === 200
        && is_array($afterClearRate)
        && $afterClearRate['personal_rating'] === null,
        'POST /api/v1/books/{id}/rating rejects missing key with 422 and clears rating on explicit null'
    );

    // Regression: invalid reading_status on PATCH returns 422 instead of coercing to not_started
    $badPatchRes = $router->dispatch(new Request('PATCH', "/api/v1/books/{$mobileBookId}", [], [], $authHeaders, '127.0.0.1', false, (string) json_encode(['reading_status' => 'bogus_status'])), $auth, $view);
    assertTrue($badPatchRes->status() === 422, 'PATCH /api/v1/books/{id} rejects invalid reading_status with 422');

    // Regression: GET /api/v1/books tag filter matches BookRepository filter keys (not silently ignored)
    $tagId = (int) ($patchBookData['book']['tag_items'][0]['id'] ?? 0);
    $filteredListRes = $router->dispatch(new Request('GET', '/api/v1/books', ['tag' => (string) $tagId], [], $authHeaders), $auth, $view);
    $filteredListData = json_decode($filteredListRes->body(), true);
    $nonMatchingListRes = $router->dispatch(new Request('GET', '/api/v1/books', ['tag' => '999999'], [], $authHeaders), $auth, $view);
    $nonMatchingListData = json_decode($nonMatchingListRes->body(), true);
    assertTrue(
        $filteredListRes->status() === 200
        && $tagId > 0
        && count($filteredListData['books'] ?? []) === 1
        && (int) ($filteredListData['books'][0]['id'] ?? 0) === $mobileBookId
        && count($nonMatchingListData['books'] ?? []) === 0,
        'GET /api/v1/books enforces entity filters (tag/collection/series/author/genre)'
    );

    // Regression: POST + PATCH /api/v1/books/{id}/sessions/{sessionId} works when bookId != sessionId
    $sessStartRes = $router->dispatch(new Request(
        'POST',
        "/api/v1/books/{$mobileBookId}/sessions",
        [],
        [],
        $authHeaders,
        '127.0.0.1',
        false,
        (string) json_encode(['format' => 'epub', 'file_id' => $mobileFileId, 'progress_start' => 10.0])
    ), $auth, $view);
    $sessStartData = json_decode($sessStartRes->body(), true);
    $mobileSessionId = (int) ($sessStartData['session_id'] ?? 0);
    $sessPatchRes = $router->dispatch(new Request(
        'PATCH',
        "/api/v1/books/{$mobileBookId}/sessions/{$mobileSessionId}",
        [],
        [],
        $authHeaders,
        '127.0.0.1',
        false,
        (string) json_encode(['duration_seconds' => 180, 'progress_end' => 25.5])
    ), $auth, $view);
    assertTrue(
        $sessStartRes->status() === 201 && $mobileSessionId > 0 && $sessPatchRes->status() === 200,
        'PATCH /api/v1/books/{id}/sessions/{sessionId} updates session with correct (bookId, sessionId) order'
    );

    // Regression: GET /api/v1/sync includes existing_annotation_ids alongside existing_book_ids
    $syncCheckRes = $router->dispatch(new Request('GET', '/api/v1/sync', [], [], $authHeaders), $auth, $view);
    $syncCheckData = json_decode($syncCheckRes->body(), true);
    assertTrue(
        $syncCheckRes->status() === 200
        && isset($syncCheckData['existing_annotation_ids']['bookmarks'])
        && isset($syncCheckData['existing_annotation_ids']['highlights'])
        && isset($syncCheckData['existing_annotation_ids']['notes']),
        'GET /api/v1/sync returns existing_annotation_ids for offline annotation deletion pruning'
    );

    // Regression: DELETE /api/v1/books/{id} deletes both book file and cover objects from storage
    $beforeDeleteBook = $repo->findBookById($mobileBookId);
    $deletedFileKey = (string) ($beforeDeleteBook['files'][0]['storage_key'] ?? '');
    $deletedCoverKey = (string) ($beforeDeleteBook['cover_storage_key'] ?? '');
    $delBookRes = $router->dispatch(new Request('DELETE', "/api/v1/books/{$mobileBookId}", [], [], $authHeaders), $auth, $view);
    assertTrue(
        $delBookRes->status() === 200
        && $deletedFileKey !== ''
        && $storage->headObject($deletedFileKey) === null
        && ($deletedCoverKey === '' || $storage->headObject($deletedCoverKey) === null),
        'DELETE /api/v1/books/{id} removes book files and cover objects from storage without leaking orphans'
    );

    // 16i. /system Connected Mobile Devices panel + web revocation invalidates Bearer token immediately
    $_SESSION = $savedSession;
    if (!$auth->isAuthenticated()) {
        $auth->attemptLogin('482913', '127.0.0.1');
    }
    $csrf = Csrf::token();
    $sysRes = $router->dispatch(new Request('GET', '/system'), $auth, $view);
    assertTrue(
        $sysRes->status() === 200
        && str_contains($sysRes->body(), 'Mobile App &amp; Connected Devices')
        && str_contains($sysRes->body(), 'Pixel 9 Pro')
        && !preg_match('/\sstyle\s*=/i', $sysRes->body()),
        'GET /system renders Mobile App & Connected Devices panel with active device and zero inline styles'
    );

    $revokeWebRes = $router->dispatch(new Request('POST', "/system/mobile-tokens/{$tokenId}/revoke", [], ['_csrf' => $csrf]), $auth, $view);
    $meAfterRevoke = $router->dispatch(new Request('GET', '/api/v1/auth/me', [], [], $authHeaders), $auth, $view);
    assertTrue(
        $revokeWebRes->status() === 302 && $meAfterRevoke->status() === 401,
        'POST /system/mobile-tokens/{id}/revoke immediately invalidates the mobile Bearer token'
    );

    @unlink($epubPath);
};
