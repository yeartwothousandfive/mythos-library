<?php

declare(strict_types=1);

use Mythos\Config\Config;
use Mythos\Core\Auth;
use Mythos\Core\BotGuard;
use Mythos\Core\Csrf;
use Mythos\Core\Logger;
use Mythos\Core\Migrator;
use Mythos\Core\Request;
use Mythos\Core\Response;
use Mythos\Core\View;
use Mythos\Services\BookExtractor;
use Mythos\Services\FileValidator;
use Mythos\Storage\R2Storage;

/**
 * Suite 01: Stateless Core Units (Auth, CSRF, Config, R2 SigV4, FileValidator, BookExtractor, Migrator, View::asset).
 *
 * @param array<string, mixed> $state
 */
return static function (array &$state): void {
    $rootDir = (string) $state['rootDir'];
    $tmpDir = (string) $state['tmpDir'];
    $rawHash = (string) $state['rawHash'];
    /** @var Config $config */
    $config = $state['config'];

    // 1. Test open-redirect protection on next path
    echo "1. Auth::sanitizeNextPath()\n";
    assertTrue(Auth::sanitizeNextPath(null) === '/library', 'Defaults null to /library');
    assertTrue(Auth::sanitizeNextPath('') === '/library', 'Defaults empty string to /library');
    assertTrue(Auth::sanitizeNextPath('/books/42') === '/books/42', 'Allows safe local book path');
    assertTrue(Auth::sanitizeNextPath('/read/7?page=3') === '/read/7?page=3', 'Allows safe local reader path with query');
    assertTrue(Auth::sanitizeNextPath('//evil.com') === '/library', 'Blocks protocol-relative redirect');
    assertTrue(Auth::sanitizeNextPath('https://evil.com') === '/library', 'Blocks external HTTPS redirect');
    assertTrue(Auth::sanitizeNextPath('/lock') === '/library', 'Blocks redirect back to /lock');
    assertTrue(Auth::sanitizeNextPath("/library\r\nX-Injected: 1") === '/library', 'Blocks header injection newlines');
    assertTrue(Auth::sanitizeNextPath("/\t/evil.com") === '/library', 'Blocks ASCII tab protocol-relative open redirect');
    assertTrue(Auth::sanitizeNextPath("/foo\\bar") === '/library', 'Blocks backslash open-redirect obfuscation');

    // Audit hardening: BotGuard, IPv4-mapped IPv6 proxy matching, Logger scrubbing & Config::fromArray isolation
    assertTrue(BotGuard::inspect(new Request('GET', '/health/ready')) === null, 'BotGuard exempts /health/ready');
    assertTrue(
        BotGuard::inspect(new Request('GET', '/api/v1/sync', [], [], ['user-agent' => 'MythosAndroid/1.0.0 (Android 35; Pixel 8)'])) === null,
        'BotGuard allows MythosAndroid companion app User-Agent'
    );
    assertTrue(
        BotGuard::inspect(new Request('GET', '/wp-login%2ephp', [], [], ['user-agent' => 'Mozilla/5.0'])) === 'probe_path',
        'BotGuard blocks percent-encoded scanner probe paths'
    );
    assertTrue(
        Request::isTrustedProxy('::ffff:10.0.0.5', ['10.0.0.0/8']) === true,
        'Request::isTrustedProxy() unwraps IPv4-mapped IPv6 addresses'
    );
    $scrubSample = Logger::scrub('GET /x?X-Amz-Signature=deadbeef123456&X-Amz-Credential=abc%2F2026 Cookie: __Host-mythos_session=sess1234567890');
    assertTrue(
        !str_contains($scrubSample, 'deadbeef123456') && !str_contains($scrubSample, 'sess1234567890'),
        'Logger::scrub() redacts SigV4 signatures and session cookie tokens'
    );
    putenv('MYTHOS_TEST_ISOLATION=from_env');
    $isoCfg = Config::fromArray($rootDir, ['MYTHOS_TEST_ISOLATION' => 'from_array']);
    assertTrue($isoCfg->get('MYTHOS_TEST_ISOLATION') === 'from_array', 'Config::fromArray() ignores ambient OS getenv() overrides');
    putenv('MYTHOS_TEST_ISOLATION');

    // 2. Test CSRF token generation & validation
    echo "\n2. Csrf token lifecycle\n";
    $_SESSION = [];
    $token = Csrf::token();
    assertTrue(strlen($token) === 64, 'Generates 64-char hex CSRF token');
    assertTrue(Csrf::verify($token) === true, 'Verifies matching CSRF token');
    assertTrue(Csrf::verify('wrong-token') === false, 'Rejects invalid CSRF token');
    assertTrue(Csrf::verify(null) === false, 'Rejects missing CSRF token');
    $newToken = Csrf::regenerate();
    assertTrue($newToken !== $token && Csrf::verify($newToken) && !Csrf::verify($token), 'Rotates CSRF token cleanly');

    // 3. Test Config PIN Base64 decoding, R2 settings, View::asset & Migrator splitter
    echo "\n3. Config 6-digit PIN hash, R2 config, View::asset & Migrator\n";
    assertTrue($config->pinHash() === $rawHash, 'Decodes valid Base64 PIN hash');
    assertTrue(password_verify('482913', (string) $config->pinHash()), 'Verifies valid 6-digit PIN');
    assertTrue(!password_verify('123456', (string) $config->pinHash()), 'Rejects wrong 6-digit PIN');

    $badConfig = Config::fromArray($rootDir, ['PIN_HASH_B64' => 'not-a-valid-hash']);
    assertTrue($badConfig->pinHash() === null, 'Rejects malformed PIN_HASH_B64');

    $r2Config = Config::fromArray($rootDir, [
        'R2_ENDPOINT' => 'https://abc123.r2.cloudflarestorage.com/',
        'R2_BUCKET' => 'mythos-private',
        'R2_ACCESS_KEY_ID' => 'AKIAEXAMPLE',
        'R2_SECRET_ACCESS_KEY' => 'SECRETEXAMPLE',
    ]);
    assertTrue($r2Config->isR2Configured() === true, 'Detects complete R2 config');
    assertTrue($r2Config->r2Origin() === 'https://abc123.r2.cloudflarestorage.com', 'Extracts clean R2 origin for CSP');

    Response::setExtraConnectSrc($r2Config->r2Origin());
    $cspResp = Response::html('ok');
    assertTrue(
        str_contains((string) $cspResp->header('Content-Security-Policy'), "connect-src 'self' https://abc123.r2.cloudflarestorage.com;"),
        'CSP connect-src includes configured R2 endpoint origin'
    );
    Response::setExtraConnectSrc(null);

    $view = new View($rootDir . '/templates', $rootDir . '/public');
    $versionedCss = $view->asset('/assets/css/app.css');
    assertTrue(preg_match('#^/assets/css/app\.css\?v=\d+$#', $versionedCss) === 1, 'View::asset() appends ?v=<mtime> cache-buster for existing static assets');
    assertTrue($view->asset('/assets/does-not-exist.js') === '/assets/does-not-exist.js', 'View::asset() returns missing asset path unchanged');

    $splitSql = Migrator::splitStatements(
        "-- leading comment\r\nCREATE TABLE `t` (`a` VARCHAR(20) DEFAULT 'x;y');\r\n/* block ; comment */\r\nINSERT INTO `t` VALUES ('hello; -- not comment');\r\n"
    );
    assertTrue(
        count($splitSql) === 2
        && str_contains($splitSql[0], "DEFAULT 'x;y'")
        && str_contains($splitSql[1], "'hello; -- not comment'"),
        'Migrator::splitStatements() preserves semicolons inside quotes and handles CRLF + block comments'
    );

    // 4. Test R2Storage AWS SigV4 presigned URLs
    echo "\n4. R2Storage AWS SigV4 presigning\n";
    $r2 = new R2Storage(
        'https://acct123.r2.cloudflarestorage.com',
        'mythos-private',
        'R2KEYID123',
        'R2SECRET456'
    );
    $putSigned = $r2->presignPut('books/2026/12/sample.epub', 'application/epub+zip', 12345, 900, 1700000000);
    assertTrue(str_starts_with($putSigned['url'], 'https://acct123.r2.cloudflarestorage.com/mythos-private/books/2026/12/sample.epub?'), 'Presigned PUT uses path-style R2 URL');
    assertTrue(str_contains($putSigned['url'], 'X-Amz-Algorithm=AWS4-HMAC-SHA256'), 'Presigned PUT specifies AWS4-HMAC-SHA256');
    assertTrue(str_contains($putSigned['url'], rawurlencode('R2KEYID123/20231114/auto/s3/aws4_request')), 'Presigned PUT uses auto/s3/aws4_request scope');
    assertTrue(str_contains($putSigned['url'], 'X-Amz-SignedHeaders=host'), 'Presigned PUT signs host cleanly for cross-browser compatibility');
    assertTrue(preg_match('/&X-Amz-Signature=[a-f0-9]{64}$/', $putSigned['url']) === 1, 'Presigned PUT ends with 64-hex SigV4 signature');

    $r2WithBucketPath = new R2Storage(
        'https://acct123.r2.cloudflarestorage.com/mythos-private/',
        'mythos-private',
        'R2KEYID123',
        'R2SECRET456'
    );
    $putFromBucketUrl = $r2WithBucketPath->presignPut('books/2026/12/sample.epub', 'application/epub+zip', 12345, 900, 1700000000);
    assertTrue($putFromBucketUrl['url'] === $putSigned['url'], 'R2Storage strips trailing /<bucket> from R2_ENDPOINT cleanly');

    assertTrue(
        R2Storage::normalizeEndpoint('https://mythos-private.acct123.r2.cloudflarestorage.com', 'mythos-private') === 'https://acct123.r2.cloudflarestorage.com',
        'R2Storage converts virtual-hosted R2 endpoint to path-style account endpoint'
    );
    assertTrue(
        R2Storage::normalizeEndpoint('"acct123.r2.cloudflarestorage.com/mythos-private"', 'mythos-private') === 'https://acct123.r2.cloudflarestorage.com',
        'R2Storage normalizes missing scheme, quotes, and bucket path on R2_ENDPOINT'
    );
    assertTrue(
        R2Storage::formatHttpError('R2 PUT', 403, '<Error><Code>SignatureDoesNotMatch</Code><Message>Bad sig</Message></Error>') === 'R2 PUT failed with HTTP status 403 (SignatureDoesNotMatch: Bad sig)',
        'R2Storage extracts S3 XML error code and message for diagnostics'
    );

    $getSigned = $r2->presignGet('books/2026/12/sample.epub', 300, 'My Book.epub', 1700000000);
    assertTrue(str_contains($getSigned, 'response-content-disposition='), 'Presigned GET includes Content-Disposition attachment filename');
    assertTrue(preg_match('/&X-Amz-Signature=[a-f0-9]{64}$/', $getSigned) === 1, 'Presigned GET ends with valid 64-hex signature');

    // 5. Test FileValidator (formats, magic bytes, cover validation)
    echo "\n5. FileValidator formats, magic bytes & covers\n";
    assertTrue(FileValidator::detectFormatFromFilename('book.EPUB') === 'epub', 'Detects uppercase .EPUB extension');
    assertTrue(FileValidator::detectFormatFromFilename('archive.exe') === null, 'Rejects unsupported .exe extension');
    assertTrue(FileValidator::titleFromFilename('the_odyssey-homer.epub') === 'the odyssey homer', 'Derives readable title from filename');
    assertTrue(FileValidator::sanitizeFilename("../../evil/\x00book.pdf") === 'book.pdf', 'Strips path traversal and control bytes from filename');

    assertTrue(FileValidator::validateMagicBytes('epub', "PK\x03\x04rest") === true, 'Accepts ZIP magic bytes for EPUB');
    assertTrue(FileValidator::validateMagicBytes('cbz', "PK\x03\x04rest") === true, 'Accepts ZIP magic bytes for CBZ');
    assertTrue(FileValidator::validateMagicBytes('pdf', "%PDF-1.7\n...") === true, 'Accepts %PDF- header for PDF');
    assertTrue(FileValidator::validateMagicBytes('cbr', "Rar!\x1A\x07\x01\x00data") === true, 'Accepts RAR5 magic bytes for CBR');
    $fakeMobi = str_pad('My_Mobi_Book', 60, "\x00") . 'BOOKMOBI' . str_repeat("\x00", 20);
    assertTrue(FileValidator::validateMagicBytes('mobi', $fakeMobi) === true, 'Accepts BOOKMOBI header at offset 60');
    assertTrue(FileValidator::validateMagicBytes('txt', "Chapter 1\nIt was a bright cold day.") === true, 'Accepts valid UTF-8 plain text');

    assertTrue(FileValidator::validateMagicBytes('pdf', 'Hello not a PDF') === false, 'Rejects plain text masquerading as PDF');
    assertTrue(FileValidator::validateMagicBytes('epub', '%PDF-1.7') === false, 'Rejects PDF masquerading as EPUB');
    assertTrue(FileValidator::validateMagicBytes('txt', "MZ\x90\x00\x03binary\x00") === false, 'Rejects binary executable masquerading as TXT');

    $pngCheck = FileValidator::validateCoverImage(samplePngBytes());
    assertTrue($pngCheck['ok'] === true && $pngCheck['mime'] === 'image/png' && $pngCheck['ext'] === 'png', 'Accepts valid PNG cover image');
    $svgCheck = FileValidator::validateCoverImage('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
    assertTrue($svgCheck['ok'] === false, 'Rejects SVG cover upload (XSS prevention)');
    $oversizedCheck = FileValidator::validateCoverImage(samplePngBytes(), 10);
    assertTrue($oversizedCheck['ok'] === false, 'Rejects cover exceeding max byte size');

    // 6. Test BookExtractor (EPUB, CBZ, MOBI)
    echo "\n6. BookExtractor metadata & cover extraction\n";
    $sampleEpubPath = $tmpDir . '/earthsea.epub';
    createSampleEpub($sampleEpubPath);
    $state['sampleEpubPath'] = $sampleEpubPath;

    $epubMeta = BookExtractor::extractFromFile('epub', $sampleEpubPath);
    assertTrue($epubMeta['title'] === 'A Wizard of Earthsea', 'Extracts EPUB title');
    assertTrue($epubMeta['authors'] === ['Ursula K. Le Guin'], 'Extracts EPUB author');
    assertTrue($epubMeta['publisher'] === 'Parnassus Press', 'Extracts EPUB publisher');
    assertTrue($epubMeta['isbn'] === '9780547773742', 'Extracts EPUB ISBN');
    assertTrue($epubMeta['cover_mime'] === 'image/png' && !empty($epubMeta['cover_bytes']), 'Extracts & validates EPUB cover image');

    $sampleCbzPath = $tmpDir . '/nausicaa.cbz';
    createSampleCbz($sampleCbzPath);
    $cbzMeta = BookExtractor::extractFromFile('cbz', $sampleCbzPath);
    assertTrue($cbzMeta['title'] === 'Nausicaa Vol. 1', 'Extracts CBZ ComicInfo title');
    assertTrue($cbzMeta['series_name'] === 'Nausicaa of the Valley of the Wind', 'Extracts CBZ series');
    assertTrue($cbzMeta['series_volume'] === 1.0, 'Extracts CBZ volume number');
    assertTrue($cbzMeta['authors'] === ['Hayao Miyazaki'], 'Extracts CBZ writer');
    assertTrue($cbzMeta['cover_mime'] === 'image/png' && !empty($cbzMeta['cover_bytes']), 'Extracts first valid page from CBZ as cover (ignoring __MACOSX)');

    $mobiMeta = BookExtractor::extractFromMobiHeader($fakeMobi);
    assertTrue($mobiMeta['title'] === 'My Mobi Book', 'Extracts MOBI PalmDB title from header');
};
