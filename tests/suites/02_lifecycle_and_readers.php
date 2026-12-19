<?php

declare(strict_types=1);

use Mythos\Controllers\ReaderController;
use Mythos\Core\Auth;
use Mythos\Core\Csrf;
use Mythos\Core\RateLimiter;
use Mythos\Core\Request;
use Mythos\Core\Router;
use Mythos\Core\View;
use Mythos\Repositories\BookRepository;
use Mythos\Repositories\ReadingRepository;
use Mythos\Storage\LocalStorage;

/**
 * Suite 02: RateLimiter, Router Auth & CSRF Policy, Phase 2 Upload/Book Lifecycle & Phase 3 Readers.
 *
 * @param array<string, mixed> $state
 */
return static function (array &$state): void {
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

    $sampleEpubPath = (string) ($state['sampleEpubPath'] ?? '');
    if ($sampleEpubPath === '' || !is_file($sampleEpubPath)) {
        $sampleEpubPath = (string) $state['tmpDir'] . '/earthsea.epub';
        createSampleEpub($sampleEpubPath);
        $state['sampleEpubPath'] = $sampleEpubPath;
    }

    echo "\n7. RateLimiter, Router guards & Phase 2 E2E book lifecycle\n";

    // Route security policy audit (ensures App::boot() keeps auth & CSRF locked down by default)
    $publicAllowlist = ['/', '/login', '/logout', '/lock', '/health', '/health/ready', '/webhook/telegram', '/api/v1/auth/login'];
    $csrfOptOutAllowlist = ['/login', '/logout', '/lock', '/webhook/telegram', '/share-target', '/api/local-storage/upload'];
    $unexpectedPublic = [];
    $unexpectedNoCsrf = [];
    $unexpectedBearerNonApi = [];
    foreach ($router->routes() as $r) {
        if (!$r['requireAuth'] && !in_array($r['pattern'], $publicAllowlist, true)) {
            $unexpectedPublic[] = $r['method'] . ' ' . $r['pattern'];
        }
        $authMode = (string) ($r['authMode'] ?? 'session');
        if ($authMode === 'bearer') {
            if (!str_starts_with($r['pattern'], '/api/v1/')) {
                $unexpectedBearerNonApi[] = $r['method'] . ' ' . $r['pattern'];
            }
            continue;
        }
        if (in_array($r['method'], ['POST', 'PUT', 'PATCH', 'DELETE'], true) && !$r['requireCsrf'] && !in_array($r['pattern'], $csrfOptOutAllowlist, true)) {
            $unexpectedNoCsrf[] = $r['method'] . ' ' . $r['pattern'];
        }
    }
    assertTrue($unexpectedPublic === [], 'App::boot() restricts unauthenticated routes strictly to the public allowlist');
    assertTrue($unexpectedNoCsrf === [], 'App::boot() enforces router-level CSRF on all mutating session routes outside explicit opt-outs');
    assertTrue($unexpectedBearerNonApi === [], 'App::boot() scopes Bearer auth strictly to /api/v1/* routes');

    // RateLimiter tests
    $now = 1700000000;
    assertTrue($limiter->remainingLockoutSeconds($now) === 0, 'Starts unlocked');
    for ($i = 1; $i <= 4; $i++) {
        $res = $limiter->recordFailure('203.0.113.5', $now);
        assertTrue($res['locked_seconds'] === 0, "Attempt {$i} does not lock yet");
    }
    $fifth = $limiter->recordFailure('203.0.113.5', $now);
    assertTrue($fifth['locked_seconds'] === 300, '5th failed attempt triggers 5-minute lockout');
    assertTrue($limiter->remainingLockoutSeconds($now + 100) === 200, 'Lockout countdown tracks remaining time');
    for ($i = 6; $i <= 9; $i++) {
        $limiter->recordFailure('203.0.113.5', $now + 400);
    }
    $tenth = $limiter->recordFailure('203.0.113.5', $now + 400);
    assertTrue($tenth['locked_seconds'] === 1800, '10th failed attempt triggers 30-minute lockout');
    $limiter->reset();
    assertTrue($limiter->remainingLockoutSeconds($now + 400) === 0, 'Reset clears lockout state');

    // Verify unauthenticated blocking on Phase 1–6 routes
    assertTrue($router->dispatch(new Request('GET', '/library'), $auth, $view)->status() === 302, 'Unauthenticated GET /library redirects to /');
    assertTrue($router->dispatch(new Request('GET', '/manage'), $auth, $view)->status() === 302, 'Unauthenticated GET /manage redirects to /');
    assertTrue($router->dispatch(new Request('GET', '/books/1/cover'), $auth, $view)->status() === 302, 'Unauthenticated GET /books/1/cover is blocked');
    assertTrue($router->dispatch(new Request('POST', '/api/uploads/init', [], [], ['accept' => 'application/json']), $auth, $view)->status() === 401, 'Unauthenticated POST /api/uploads/init returns 401 JSON');
    assertTrue($router->dispatch(new Request('GET', '/collections'), $auth, $view)->status() === 302, 'Unauthenticated GET /collections redirects to /');
    assertTrue($router->dispatch(new Request('GET', '/api/search', ['q' => 'test'], [], ['accept' => 'application/json']), $auth, $view)->status() === 401, 'Unauthenticated GET /api/search returns 401 JSON');
    assertTrue($router->dispatch(new Request('GET', '/annotations'), $auth, $view)->status() === 302, 'Unauthenticated GET /annotations redirects to /');
    assertTrue($router->dispatch(new Request('GET', '/stats'), $auth, $view)->status() === 302, 'Unauthenticated GET /stats redirects to /');
    assertTrue($router->dispatch(new Request('GET', '/history'), $auth, $view)->status() === 302, 'Unauthenticated GET /history redirects to /');
    assertTrue($router->dispatch(new Request('GET', '/api/books/1/annotations', [], [], ['accept' => 'application/json']), $auth, $view)->status() === 401, 'Unauthenticated GET /api/books/1/annotations returns 401 JSON');
    assertTrue($router->dispatch(new Request('POST', '/api/books/1/sessions', [], [], ['accept' => 'application/json']), $auth, $view)->status() === 401, 'Unauthenticated POST /api/books/1/sessions returns 401 JSON');
    assertTrue($router->dispatch(new Request('GET', '/system'), $auth, $view)->status() === 302, 'Unauthenticated GET /system redirects to /');
    assertTrue($router->dispatch(new Request('GET', '/system/backup/download'), $auth, $view)->status() === 302, 'Unauthenticated GET /system/backup/download redirects to /');

    // Unlock with valid 6-digit PIN
    $loginResult = $auth->attemptLogin('482913', '203.0.113.5');
    assertTrue($loginResult['ok'] === true, 'Valid 6-digit PIN unlocks session');
    $csrf = Csrf::token();
    $state['csrf'] = $csrf;

    // Router-level CSRF guard rejects missing token on HTML form POST cleanly
    $badFormCsrf = $router->dispatch(new Request('POST', '/library/preferences', [], ['view' => 'list']), $auth, $view);
    assertTrue($badFormCsrf->status() === 302 && $badFormCsrf->header('Location') === '/library', 'Router rejects missing CSRF on authenticated HTML form POST with redirect');

    // Test quota rejection (config cap is 2 MB)
    $quotaReq = new Request(
        'POST',
        '/api/uploads/init',
        [],
        [],
        ['accept' => 'application/json', 'x-csrf-token' => $csrf],
        '127.0.0.1',
        false,
        json_encode(['filename' => 'huge.pdf', 'size' => 3 * 1024 * 1024])
    );
    $quotaRes = $router->dispatch($quotaReq, $auth, $view);
    assertTrue($quotaRes->status() === 422 && str_contains($quotaRes->body(), 'storage cap'), 'Rejects upload exceeding storage cap');

    // Full direct upload pipeline with real EPUB
    $epubBytes = (string) file_get_contents($sampleEpubPath);
    $epubSha = hash('sha256', $epubBytes);

    $initReq = new Request(
        'POST',
        '/api/uploads/init',
        [],
        [],
        ['accept' => 'application/json', 'x-csrf-token' => $csrf],
        '127.0.0.1',
        false,
        json_encode(['filename' => 'earthsea.epub', 'size' => strlen($epubBytes), 'sha256' => $epubSha])
    );
    $initRes = $router->dispatch($initReq, $auth, $view);
    $initData = json_decode($initRes->body(), true);
    assertTrue($initRes->status() === 200 && !empty($initData['upload_id']) && !empty($initData['upload_url']), 'Upload init returns upload_id and signed upload_url');

    // Perform direct PUT to signed URL
    $parsedUrl = parse_url((string) $initData['upload_url']);
    parse_str((string) ($parsedUrl['query'] ?? ''), $putQuery);
    $putReq = new Request('PUT', (string) $parsedUrl['path'], $putQuery, [], ['content-type' => 'application/epub+zip'], '127.0.0.1', false, $epubBytes);
    $putRes = $router->dispatch($putReq, $auth, $view);
    assertTrue($putRes->status() === 204, 'Direct signed PUT stores book payload');

    // Finalize upload
    $completeReq = new Request(
        'POST',
        '/api/uploads/complete',
        [],
        [],
        ['accept' => 'application/json', 'x-csrf-token' => $csrf],
        '127.0.0.1',
        false,
        json_encode(['upload_id' => $initData['upload_id'], 'sha256' => $epubSha])
    );
    $completeRes = $router->dispatch($completeReq, $auth, $view);
    $completeData = json_decode($completeRes->body(), true);
    assertTrue($completeRes->status() === 200 && !empty($completeData['book_id']) && $completeData['has_cover'] === true, 'Upload complete extracts EPUB metadata & cover and saves book');
    $bookId = (int) $completeData['book_id'];
    $state['deletedBookId'] = $bookId;

    $savedBook = $repo->findBookById($bookId);
    assertTrue($savedBook !== null && $savedBook['title'] === 'A Wizard of Earthsea', 'Saved book has extracted EPUB title');
    assertTrue($savedBook['authors'] === ['Ursula K. Le Guin'], 'Saved book has extracted EPUB author');
    $storedFileKey = (string) $savedBook['files'][0]['storage_key'];
    $storedCoverKey = (string) $savedBook['cover_storage_key'];

    // Verify HTML page rendering for Bookshelf, Manage, Book Details, and Edit Form
    $libHtmlRes = $router->dispatch(new Request('GET', '/library'), $auth, $view);
    assertTrue($libHtmlRes->status() === 200 && str_contains($libHtmlRes->body(), 'A Wizard of Earthsea'), 'GET /library renders uploaded book card');
    $manageHtmlRes = $router->dispatch(new Request('GET', '/manage'), $auth, $view);
    assertTrue($manageHtmlRes->status() === 200 && str_contains($manageHtmlRes->body(), 'Upload Books'), 'GET /manage renders upload studio & inventory');
    $showHtmlRes = $router->dispatch(new Request('GET', "/books/{$bookId}"), $auth, $view);
    assertTrue($showHtmlRes->status() === 200 && str_contains($showHtmlRes->body(), '9780547773742'), 'GET /books/{id} renders full book details');
    $editHtmlRes = $router->dispatch(new Request('GET', "/books/{$bookId}/edit"), $auth, $view);
    assertTrue($editHtmlRes->status() === 200 && str_contains($editHtmlRes->body(), 'Edit Book Details'), 'GET /books/{id}/edit renders edit form');

    // Verify authenticated cover proxy + ETag 304
    $coverRes = $router->dispatch(new Request('GET', "/books/{$bookId}/cover"), $auth, $view);
    assertTrue($coverRes->status() === 200 && $coverRes->header('Content-Type') === 'image/png', 'Authenticated /books/{id}/cover streams cover PNG');
    $etag = (string) $coverRes->header('ETag');
    $cover304 = $router->dispatch(new Request('GET', "/books/{$bookId}/cover", [], [], ['if-none-match' => $etag]), $auth, $view);
    assertTrue($cover304->status() === 304, 'Cover proxy returns 304 Not Modified on matching ETag');

    // Test spoofed PDF upload rejection + automatic orphaned storage cleanup
    $spoofBytes = 'This is definitely not a PDF file';
    $spoofInit = json_decode(
        $router->dispatch(new Request('POST', '/api/uploads/init', [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode(['filename' => 'fake.pdf', 'size' => strlen($spoofBytes)])), $auth, $view)->body(),
        true
    );
    $spoofParsed = parse_url((string) $spoofInit['upload_url']);
    parse_str((string) ($spoofParsed['query'] ?? ''), $spoofQuery);
    $spoofKey = (string) $spoofQuery['key'];
    $router->dispatch(new Request('PUT', (string) $spoofParsed['path'], $spoofQuery, [], ['content-type' => 'application/pdf'], '127.0.0.1', false, $spoofBytes), $auth, $view);
    assertTrue($storage->headObject($spoofKey) !== null, 'Spoofed payload exists in storage prior to verification');

    $spoofComplete = $router->dispatch(new Request('POST', '/api/uploads/complete', [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode(['upload_id' => $spoofInit['upload_id']])), $auth, $view);
    assertTrue($spoofComplete->status() === 422, 'Spoofed PDF fails magic-byte verification with 422');
    assertTrue($storage->headObject($spoofKey) === null, 'Rejected spoofed object is automatically deleted from storage');

    // Attach second format (.txt) to existing book
    $txtBytes = "A Wizard of Earthsea — Plain text notes edition.\n";
    $txtInit = json_decode(
        $router->dispatch(new Request('POST', '/api/uploads/init', [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode(['filename' => 'earthsea.txt', 'size' => strlen($txtBytes), 'book_id' => $bookId])), $auth, $view)->body(),
        true
    );
    $txtParsed = parse_url((string) $txtInit['upload_url']);
    parse_str((string) ($txtParsed['query'] ?? ''), $txtQuery);
    $router->dispatch(new Request('PUT', (string) $txtParsed['path'], $txtQuery, [], ['content-type' => 'text/plain'], '127.0.0.1', false, $txtBytes), $auth, $view);
    $txtComplete = json_decode(
        $router->dispatch(new Request('POST', '/api/uploads/complete', [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode(['upload_id' => $txtInit['upload_id']])), $auth, $view)->body(),
        true
    );
    assertTrue(!empty($txtComplete['file_id']), 'Attaches additional TXT format to existing book');
    $secondFileId = (int) $txtComplete['file_id'];
    $secondFileKey = (string) $repo->findFileById($bookId, $secondFileId)['storage_key'];

    // Download file
    $dlRes = $router->dispatch(new Request('GET', "/books/{$bookId}/files/{$secondFileId}/download"), $auth, $view);
    assertTrue($dlRes->status() === 200 && $dlRes->body() === $txtBytes, 'Authenticated download serves attached file');

    // Phase 3: Built-in readers, format-specific progress, reader preferences & mobile shell
    echo "\n8. Phase 3 Readers, format-specific progress & mobile app shell\n";

    assertTrue(ReaderController::engineForFormat('epub') === 'foliate', 'EPUB routes to foliate-js engine');
    assertTrue(ReaderController::engineForFormat('cbz') === 'foliate', 'CBZ routes to foliate-js engine');
    assertTrue(ReaderController::engineForFormat('mobi') === 'foliate', 'MOBI routes to foliate-js engine');
    assertTrue(ReaderController::engineForFormat('pdf') === 'pdf', 'PDF routes to PDF.js engine');
    assertTrue(ReaderController::engineForFormat('txt') === 'txt', 'TXT routes to plain-text engine');
    assertTrue(ReaderController::engineForFormat('cbr') === 'unsupported', 'CBR reports clean unsupported fallback');

    $emptyResumeRes = $router->dispatch(new Request('GET', '/reading'), $auth, $view);
    assertTrue($emptyResumeRes->status() === 302 && $emptyResumeRes->header('Location') === '/library', 'GET /reading redirects to /library when nothing is in progress');

    $primaryFileId = (int) $savedBook['files'][0]['id'];
    $epubReadRes = $router->dispatch(new Request('GET', "/books/{$bookId}/read"), $auth, $view);
    assertTrue($epubReadRes->status() === 200 && str_contains($epubReadRes->body(), 'data-engine="foliate"') && str_contains($epubReadRes->body(), 'id="reader-mini"'), 'GET /books/{id}/read renders foliate reader shell');
    $readerCsp = (string) $epubReadRes->header('Content-Security-Policy');
    assertTrue(str_contains($readerCsp, "frame-src 'self' blob:") && str_contains($readerCsp, "frame-ancestors 'self'") && str_contains($readerCsp, "script-src 'self' 'wasm-unsafe-eval'") && str_contains($readerCsp, "object-src 'none'") && $epubReadRes->header('X-Frame-Options') === 'SAMEORIGIN', 'Reader page sends hardened reader CSP allowing same-origin blob/srcdoc chapter frames');
    assertTrue($repo->findBookById($bookId)['reading_status'] === 'reading', 'Opening reader transitions not_started book to reading');

    $txtReadRes = $router->dispatch(new Request('GET', "/books/{$bookId}/read", ['file' => (string) $secondFileId]), $auth, $view);
    assertTrue($txtReadRes->status() === 200 && str_contains($txtReadRes->body(), 'data-engine="txt"'), 'GET /books/{id}/read?file={txtId} selects TXT engine');

    $srcRes = $router->dispatch(new Request('GET', "/api/books/{$bookId}/files/{$secondFileId}/source", [], [], ['accept' => 'application/json']), $auth, $view);
    $srcData = json_decode($srcRes->body(), true);
    assertTrue($srcRes->status() === 200 && ($srcData['url'] ?? '') === "/books/{$bookId}/files/{$secondFileId}/raw", 'Reader source API returns inline raw URL for local storage');
    $rawRes = $router->dispatch(new Request('GET', "/books/{$bookId}/files/{$secondFileId}/raw"), $auth, $view);
    assertTrue($rawRes->status() === 200 && $rawRes->header('Content-Disposition') === 'inline' && $rawRes->body() === $txtBytes, 'Inline raw endpoint streams file bytes for reader');

    $badCsrfProg = $router->dispatch(new Request('POST', "/api/books/{$bookId}/progress", [], [], ['accept' => 'application/json', 'x-csrf-token' => 'wrong'], '127.0.0.1', false, json_encode(['format' => 'epub', 'position' => ['cfi' => 'epubcfi(/6/4)']])), $auth, $view);
    assertTrue($badCsrfProg->status() === 403, 'Progress API rejects invalid CSRF token with 403');

    $epubProgRes = $router->dispatch(new Request('POST', "/api/books/{$bookId}/progress", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
        'format' => 'epub',
        'file_id' => $primaryFileId,
        'position' => ['cfi' => 'epubcfi(/6/8!/4/2/1:0)', 'fraction' => 0.42],
        'label' => 'Chapter 4',
        'percent' => 42.0,
    ])), $auth, $view);
    assertTrue($epubProgRes->status() === 200, 'Saves EPUB CFI reading progress');

    $txtProgRes = $router->dispatch(new Request('POST', "/api/books/{$bookId}/progress", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
        'format' => 'txt',
        'file_id' => $secondFileId,
        'position' => ['paraIndex' => 18, 'fraction' => 0.75],
        'label' => 'Para 19 / 25',
        'percent' => 75.0,
    ])), $auth, $view);
    assertTrue($txtProgRes->status() === 200, 'Saves TXT paragraph reading progress for same book');

    $savedProgress = $readingRepo->progressForBook($bookId);
    assertTrue(isset($savedProgress['epub'], $savedProgress['txt']), 'Keeps independent saved progress per format on the same book');
    assertTrue(($savedProgress['epub']['position']['cfi'] ?? '') === 'epubcfi(/6/8!/4/2/1:0)' && (int) ($savedProgress['txt']['position']['paraIndex'] ?? 0) === 18, 'Preserves exact format-specific position payloads');

    $resumeRes = $router->dispatch(new Request('GET', '/reading'), $auth, $view);
    assertTrue($resumeRes->status() === 302 && $resumeRes->header('Location') === "/books/{$bookId}/read", 'GET /reading jumps straight into the most recently read book');

    $libWithProg = $router->dispatch(new Request('GET', '/library'), $auth, $view);
    assertTrue(str_contains($libWithProg->body(), 'Continue Reading') && str_contains($libWithProg->body(), 'class="tabbar"') && str_contains($libWithProg->body(), 'manifest.webmanifest'), 'Bookshelf renders Continue Reading rail, mobile tabbar, and PWA manifest');

    $detailWithProg = $router->dispatch(new Request('GET', "/books/{$bookId}"), $auth, $view);
    assertTrue(str_contains($detailWithProg->body(), 'Continue Reading') && str_contains($detailWithProg->body(), 'data-back'), 'Book detail renders Continue Reading CTA and mobile back button');

    $prefRes = $router->dispatch(new Request('POST', '/api/reader/preferences', [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
        'preferences' => ['theme' => 'sepia', 'fontSize' => 999, 'fontFamily' => 'serif', 'lineHeight' => 1.8, 'flow' => 'scrolled', 'mangaMode' => true],
    ])), $auth, $view);
    $prefData = json_decode($prefRes->body(), true);
    assertTrue($prefRes->status() === 200 && ($prefData['preferences']['theme'] ?? '') === 'sepia' && ($prefData['preferences']['fontSize'] ?? 0) === 260 && ($prefData['preferences']['mangaMode'] ?? false) === true, 'Reader preferences API clamps and persists settings');

    $finishProgRes = $router->dispatch(new Request('POST', "/api/books/{$bookId}/progress", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
        'format' => 'epub',
        'file_id' => $primaryFileId,
        'position' => ['cfi' => 'epubcfi(/6/20!/4/2/1:0)', 'fraction' => 0.995],
        'percent' => 99.5,
    ])), $auth, $view);
    assertTrue($finishProgRes->status() === 200 && $repo->findBookById($bookId)['reading_status'] === 'finished', 'Reaching >= 99% automatically marks book as finished');

    $favRes = $router->dispatch(new Request('POST', "/books/{$bookId}/favorite", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf]), $auth, $view);
    assertTrue(json_decode($favRes->body(), true)['is_favorite'] === true, 'Favorite toggle marks book as favorite');

    $statusRes = $router->dispatch(new Request('POST', "/books/{$bookId}/status", [], ['_csrf' => $csrf, 'reading_status' => 'reading']), $auth, $view);
    assertTrue($statusRes->status() === 302 && $repo->findBookById($bookId)['reading_status'] === 'reading', 'Updates reading status cleanly');

    $rateRes = $router->dispatch(new Request('POST', "/books/{$bookId}/rating", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode(['personal_rating' => 4])), $auth, $view);
    assertTrue($rateRes->status() === 200 && json_decode($rateRes->body(), true)['personal_rating'] === 4 && $repo->findBookById($bookId)['personal_rating'] === 4, 'Quick rating endpoint sets 4-star rating');

    $invalidRateRes = $router->dispatch(new Request('POST', "/books/{$bookId}/rating", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode(['personal_rating' => 6])), $auth, $view);
    assertTrue($invalidRateRes->status() === 422 && $repo->findBookById($bookId)['personal_rating'] === 4, 'Quick rating endpoint rejects out-of-range rating');

    $clearRateRes = $router->dispatch(new Request('POST', "/books/{$bookId}/rating", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode(['personal_rating' => null])), $auth, $view);
    assertTrue($clearRateRes->status() === 200 && json_decode($clearRateRes->body(), true)['personal_rating'] === null && $repo->findBookById($bookId)['personal_rating'] === null, 'Quick rating endpoint clears rating to unrated');

    $detailSliderHtml = $router->dispatch(new Request('GET', "/books/{$bookId}"), $auth, $view)->body();
    assertTrue(str_contains($detailSliderHtml, 'data-star-slider') && str_contains($detailSliderHtml, "data-rating-url=\"/books/{$bookId}/rating\""), 'Book detail renders interactive 5-star slider');

    $editSliderHtml = $router->dispatch(new Request('GET', "/books/{$bookId}/edit"), $auth, $view)->body();
    assertTrue(str_contains($editSliderHtml, 'data-star-slider') && str_contains($editSliderHtml, 'name="personal_rating"'), 'Edit book page renders interactive 5-star slider');

    $editRes = $router->dispatch(new Request('POST', "/books/{$bookId}/edit", [], [
        '_csrf' => $csrf,
        'title' => 'A Wizard of Earthsea (Illustrated)',
        'authors' => 'Ursula K. Le Guin',
        'series_name' => 'Earthsea Cycle',
        'series_volume' => '1',
        'reading_status' => 'finished',
        'personal_rating' => '5',
        'is_favorite' => '1',
        'genres' => 'Fantasy, Classic',
        'tags' => 'reread, favorite',
        'remove_cover' => '1',
    ]), $auth, $view);
    assertTrue($editRes->status() === 302, 'Edit book metadata succeeds');
    $editedBook = $repo->findBookById($bookId);
    assertTrue($editedBook['title'] === 'A Wizard of Earthsea (Illustrated)' && $editedBook['series_name'] === 'Earthsea Cycle' && $editedBook['personal_rating'] === 5, 'Persists edited title, series, and rating');
    assertTrue($editedBook['cover_storage_key'] === null && $storage->headObject($storedCoverKey) === null, 'Removing cover clears DB key and deletes old cover from storage');

    $delRes = $router->dispatch(new Request('POST', "/books/{$bookId}/delete", [], ['_csrf' => $csrf, 'return_to' => '/library']), $auth, $view);
    assertTrue($delRes->status() === 302 && $delRes->header('Location') === '/library', 'Safe delete redirects to /library');
    assertTrue($repo->findBookById($bookId) === null, 'Deleted book is removed from database');
    assertTrue($storage->headObject($storedFileKey) === null && $storage->headObject($secondFileKey) === null, 'Safe delete removes ALL attached book files from storage');
};
