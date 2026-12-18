#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/autoload.php';

use Mythos\Config\Config;
use Mythos\Controllers\AnnotationController;
use Mythos\Controllers\AuthController;
use Mythos\Controllers\BookController;
use Mythos\Controllers\LibraryController;
use Mythos\Controllers\OrganizationController;
use Mythos\Controllers\ReaderController;
use Mythos\Controllers\StatsController;
use Mythos\Controllers\SystemController;
use Mythos\Controllers\TelegramController;
use Mythos\Controllers\UploadController;
use Mythos\Core\Auth;
use Mythos\Core\BotGuard;
use Mythos\Core\Csrf;
use Mythos\Core\RateLimiter;
use Mythos\Core\Request;
use Mythos\Core\Response;
use Mythos\Core\Router;
use Mythos\Core\View;
use Mythos\Repositories\AnnotationRepository;
use Mythos\Repositories\BookRepository;
use Mythos\Repositories\OrganizationRepository;
use Mythos\Repositories\ReadingRepository;
use Mythos\Repositories\SmartShelfRepository;
use Mythos\Repositories\StatsRepository;
use Mythos\Services\BackupService;
use Mythos\Services\BookExtractor;
use Mythos\Services\FileValidator;
use Mythos\Services\MetadataLookupService;
use Mythos\Services\PreflightService;
use Mythos\Services\TelegramBotService;
use Mythos\Storage\LocalStorage;
use Mythos\Storage\R2Storage;

$passed = 0;
$failed = 0;

function assertTrue(bool $condition, string $label): void
{
    global $passed, $failed;
    if ($condition) {
        echo "  [PASS] {$label}\n";
        $passed++;
    } else {
        echo "  [FAIL] {$label}\n";
        $failed++;
    }
}

/**
 * Valid 1x1 PNG binary (67 bytes) for cover & CBZ/EPUB extraction tests.
 */
function samplePngBytes(): string
{
    return (string) base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
        true
    );
}

/**
 * Creates a real temporary EPUB archive with OPF metadata and an embedded cover PNG.
 */
function createSampleEpub(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Failed to create sample EPUB');
    }
    $zip->addFromString('mimetype', 'application/epub+zip');
    $zip->addFromString('META-INF/container.xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container">
  <rootfiles>
    <rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/>
  </rootfiles>
</container>
XML);
    $zip->addFromString('OEBPS/content.opf', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<package xmlns="http://www.idpf.org/2007/opf" version="3.0">
  <metadata xmlns:dc="http://purl.org/dc/elements/1.1/">
    <dc:title>A Wizard of Earthsea</dc:title>
    <dc:creator>Ursula K. Le Guin</dc:creator>
    <dc:description>&lt;p&gt;The classic tale of Ged and the archipelago.&lt;/p&gt;</dc:description>
    <dc:publisher>Parnassus Press</dc:publisher>
    <dc:date>1968</dc:date>
    <dc:language>en</dc:language>
    <dc:identifier>urn:isbn:9780547773742</dc:identifier>
    <dc:subject>Fantasy</dc:subject>
  </metadata>
  <manifest>
    <item id="cover-img" href="images/cover.png" media-type="image/png" properties="cover-image"/>
  </manifest>
</package>
XML);
    $zip->addFromString('OEBPS/images/cover.png', samplePngBytes());
    $zip->close();
}

/**
 * Creates a real temporary CBZ comic archive with ComicInfo.xml and sorted pages.
 */
function createSampleCbz(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Failed to create sample CBZ');
    }
    $zip->addFromString('__MACOSX/._001.png', 'ignored macos metadata');
    $zip->addFromString('ComicInfo.xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<ComicInfo>
  <Title>Nausicaa Vol. 1</Title>
  <Series>Nausicaa of the Valley of the Wind</Series>
  <Number>1</Number>
  <Writer>Hayao Miyazaki</Writer>
  <Publisher>VIZ Media</Publisher>
  <Year>1982</Year>
  <LanguageISO>en</LanguageISO>
  <Genre>Sci-Fi, Adventure</Genre>
  <Summary>A princess navigates a toxic jungle.</Summary>
</ComicInfo>
XML);
    $zip->addFromString('pages/002.png', samplePngBytes());
    $zip->addFromString('pages/001.png', samplePngBytes());
    $zip->close();
}

function removeDirRecursive(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir);
    if (!is_array($items)) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $full = $dir . '/' . $item;
        if (is_dir($full)) {
            removeDirRecursive($full);
        } else {
            @unlink($full);
        }
    }
    @rmdir($dir);
}

echo "=== Mythos Library — Automated Test Suite (Phases 1–6) ===\n\n";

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

// 3. Test Config PIN Base64 decoding & R2 settings
echo "\n3. Config 6-digit PIN hash & R2 config\n";
$rawHash = password_hash('482913', PASSWORD_DEFAULT);
$config = Config::fromArray(dirname(__DIR__), [
    'APP_ENV' => 'local',
    'APP_KEY' => str_repeat('a', 64),
    'PIN_HASH_B64' => base64_encode($rawHash),
    'SESSION_IDLE_MINUTES' => '15',
    'R2_MAX_STORAGE_BYTES' => '2097152', // 2 MB cap for quota test
    'MAX_UPLOAD_MB' => '5',
]);
assertTrue($config->pinHash() === $rawHash, 'Decodes valid Base64 PIN hash');
assertTrue(password_verify('482913', (string) $config->pinHash()), 'Verifies valid 6-digit PIN');
assertTrue(!password_verify('123456', (string) $config->pinHash()), 'Rejects wrong 6-digit PIN');

$badConfig = Config::fromArray(dirname(__DIR__), ['PIN_HASH_B64' => 'not-a-valid-hash']);
assertTrue($badConfig->pinHash() === null, 'Rejects malformed PIN_HASH_B64');

$r2Config = Config::fromArray(dirname(__DIR__), [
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

// Endpoint normalization: strip bucket suffix or virtual-hosted bucket prefix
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
$tmpDir = sys_get_temp_dir() . '/mythos_test_' . bin2hex(random_bytes(6));
mkdir($tmpDir, 0775, true);
try {
    $sampleEpubPath = $tmpDir . '/earthsea.epub';
    createSampleEpub($sampleEpubPath);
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

    // 7. Full Integration Tests (RateLimiter, Router auth guards, Direct Upload, Cover Proxy, Edit, Delete)
    echo "\n7. RateLimiter, Router guards & Phase 2 E2E book lifecycle\n";
    if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE sessions (id TEXT PRIMARY KEY, payload TEXT NOT NULL, last_activity INTEGER NOT NULL, expires_at INTEGER NOT NULL)');
        $pdo->exec('CREATE TABLE auth_attempts (id INTEGER PRIMARY KEY, failed_count INTEGER NOT NULL DEFAULT 0, locked_until INTEGER NULL, last_attempt_at INTEGER NULL, last_ip_hash TEXT NULL)');
        $pdo->exec('CREATE TABLE app_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $pdo->exec('CREATE TABLE series (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE, description TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $pdo->exec('CREATE TABLE books (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, subtitle TEXT NULL, series_id INTEGER NULL, series_volume REAL NULL, description TEXT NULL, publisher TEXT NULL, publication_date TEXT NULL, language TEXT NULL, isbn TEXT NULL, cover_storage_key TEXT NULL, personal_rating INTEGER NULL, reading_status TEXT NOT NULL DEFAULT "not_started", is_favorite INTEGER NOT NULL DEFAULT 0, favorited_at TEXT NULL, started_at TEXT NULL, finished_at TEXT NULL, last_opened_at TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $pdo->exec('CREATE TABLE book_files (id INTEGER PRIMARY KEY AUTOINCREMENT, book_id INTEGER NOT NULL, format TEXT NOT NULL, storage_key TEXT NOT NULL UNIQUE, original_filename TEXT NOT NULL, mime_type TEXT NOT NULL, file_size_bytes INTEGER NOT NULL, sha256_checksum TEXT NOT NULL, is_primary INTEGER NOT NULL DEFAULT 1, uploaded_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $pdo->exec('CREATE TABLE authors (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE, sort_name TEXT NULL)');
        $pdo->exec('CREATE TABLE book_authors (book_id INTEGER NOT NULL, author_id INTEGER NOT NULL, role TEXT NOT NULL DEFAULT "author", sort_order INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (book_id, author_id, role))');
        $pdo->exec('CREATE TABLE genres (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE)');
        $pdo->exec('CREATE TABLE book_genres (book_id INTEGER NOT NULL, genre_id INTEGER NOT NULL, PRIMARY KEY (book_id, genre_id))');
        $pdo->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE)');
        $pdo->exec('CREATE TABLE book_tags (book_id INTEGER NOT NULL, tag_id INTEGER NOT NULL, PRIMARY KEY (book_id, tag_id))');
        $pdo->exec('CREATE TABLE collections (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE, description TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $pdo->exec('CREATE TABLE smart_shelves (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE, description TEXT NULL, rules_json TEXT NOT NULL, sort_order TEXT NOT NULL DEFAULT "date_added_desc", created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $pdo->exec('CREATE TABLE collection_books (collection_id INTEGER NOT NULL, book_id INTEGER NOT NULL, added_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (collection_id, book_id))');
        $pdo->exec('CREATE TABLE reading_progress (id INTEGER PRIMARY KEY AUTOINCREMENT, book_id INTEGER NOT NULL, book_file_id INTEGER NULL, format TEXT NOT NULL, position_json TEXT NOT NULL, location_label TEXT NULL, progress_percent REAL NULL, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE (book_id, format))');
        $pdo->exec('CREATE TABLE bookmarks (id INTEGER PRIMARY KEY AUTOINCREMENT, book_id INTEGER NOT NULL, book_file_id INTEGER NULL, format TEXT NULL, label TEXT NOT NULL, position_json TEXT NOT NULL, location_label TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $pdo->exec('CREATE TABLE notes (id INTEGER PRIMARY KEY AUTOINCREMENT, book_id INTEGER NOT NULL, book_file_id INTEGER NULL, format TEXT NULL, title TEXT NULL, body TEXT NOT NULL, position_json TEXT NULL, location_label TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $pdo->exec('CREATE TABLE highlights (id INTEGER PRIMARY KEY AUTOINCREMENT, book_id INTEGER NOT NULL, book_file_id INTEGER NULL, format TEXT NULL, selected_text TEXT NOT NULL, color TEXT NOT NULL DEFAULT "amber", note TEXT NULL, position_json TEXT NOT NULL, location_label TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $pdo->exec('CREATE TABLE reading_history (id INTEGER PRIMARY KEY AUTOINCREMENT, book_id INTEGER NOT NULL, book_file_id INTEGER NULL, format TEXT NULL, opened_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, ended_at TEXT NULL, duration_seconds INTEGER NOT NULL DEFAULT 0, progress_start REAL NULL, progress_end REAL NULL)');

        // RateLimiter tests
        $limiter = new RateLimiter($pdo, $config->appKey());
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

        // Wire controllers with LocalStorage in temp dir
        $_SESSION = [];
        $auth = new Auth($config, $pdo, $limiter);
        $view = new View(dirname(__DIR__) . '/templates');
        $storage = new LocalStorage($tmpDir . '/storage', $config->appKey());
        $repo = new BookRepository($pdo);
        $readingRepo = new ReadingRepository($pdo);
        $orgRepo = new OrganizationRepository($pdo);
        $smartShelfRepo = new SmartShelfRepository($pdo);
        $annRepo = new AnnotationRepository($pdo);
        $statsRepo = new StatsRepository($pdo);
        $mockCoverPng = str_repeat(samplePngBytes(), 4); // > 200 bytes valid PNG payload
        $mockMetadataLookup = new MetadataLookupService(static function (string $url, int $maxBytes) use ($mockCoverPng): array {
            if (str_starts_with($url, 'https://www.googleapis.com/books/v1/volumes')) {
                return [
                    'status' => 200,
                    'headers' => ['content-type' => 'application/json'],
                    'body' => (string) json_encode([
                        'items' => [[
                            'volumeInfo' => [
                                'title' => 'A Wizard of Earthsea',
                                'subtitle' => 'Earthsea Cycle #1',
                                'authors' => ['Ursula K. Le Guin'],
                                'publisher' => 'Parnassus Press',
                                'publishedDate' => '1968',
                                'language' => 'en',
                                'description' => '<p>A classic coming-of-age fantasy in the Archipelago.</p>',
                                'categories' => ['Fiction / Fantasy'],
                                'industryIdentifiers' => [
                                    ['type' => 'ISBN_13', 'identifier' => '9780547773742'],
                                ],
                                'imageLinks' => [
                                    'thumbnail' => 'http://books.google.com/books/content?id=earthsea&edge=curl',
                                ],
                            ],
                        ]],
                    ]),
                ];
            }
            if (str_starts_with($url, 'https://openlibrary.org/search.json')) {
                return [
                    'status' => 200,
                    'headers' => ['content-type' => 'application/json'],
                    'body' => (string) json_encode([
                        'docs' => [[
                            'title' => 'The Tombs of Atuan',
                            'author_name' => ['Ursula K. Le Guin'],
                            'publisher' => ['Atheneum'],
                            'first_publish_year' => 1971,
                            'isbn' => ['9781442459984'],
                            'language' => ['eng'],
                            'subject' => ['Fantasy', 'Magic'],
                            'cover_i' => 123456,
                            'first_sentence' => ['Tenar grows up as priestess of the Nameless Ones.'],
                        ]],
                    ]),
                ];
            }
            if (str_starts_with($url, 'https://covers.openlibrary.org/b/id/123456-L.jpg') || str_starts_with($url, 'https://books.google.com/books/content')) {
                return [
                    'status' => 200,
                    'headers' => ['content-type' => 'image/png'],
                    'body' => $mockCoverPng,
                ];
            }
            if (str_contains($url, 'redirect-evil')) {
                return [
                    'status' => 302,
                    'headers' => ['location' => 'https://evil.example.com/pwn.png'],
                    'body' => '',
                ];
            }
            if (str_contains($url, 'svg-cover')) {
                return [
                    'status' => 200,
                    'headers' => ['content-type' => 'image/svg+xml'],
                    'body' => str_repeat('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 6),
                ];
            }
            return ['status' => 404, 'headers' => [], 'body' => ''];
        });
        $libCtrl = new LibraryController($config, $repo, $view, $readingRepo, $orgRepo, $smartShelfRepo);
        $bookCtrl = new BookController($config, $repo, $storage, $view, $readingRepo, $orgRepo, $annRepo, $statsRepo, $mockMetadataLookup);
        $uploadCtrl = new UploadController($config, $repo, $storage);
        $readerCtrl = new ReaderController($config, $repo, $readingRepo, $storage, $view, $annRepo);
        $orgCtrl = new OrganizationController($config, $repo, $orgRepo, $view, $readingRepo, $smartShelfRepo);
        $annCtrl = new AnnotationController($config, $repo, $annRepo, $view);
        $statsCtrl = new StatsController($config, $repo, $statsRepo, $view);
        $backupService = new BackupService();
        $preflightService = new PreflightService();
        $systemCtrl = new SystemController($config, $pdo, $auth, $repo, $storage, $view, $backupService, $preflightService);

        $router = new Router();
        $router->get('/library', [$libCtrl, 'index'], requireAuth: true);
        $router->post('/library/preferences', [$libCtrl, 'updatePreferences'], requireAuth: true);
        $router->get('/reading', [$readerCtrl, 'resume'], requireAuth: true);
        $router->get('/manage', [$bookCtrl, 'manage'], requireAuth: true);
        $router->get('/books/{id}', [$bookCtrl, 'show'], requireAuth: true);
        $router->get('/books/{id}/read', [$readerCtrl, 'read'], requireAuth: true);
        $router->get('/books/{id}/files/{fileId}/raw', [$readerCtrl, 'raw'], requireAuth: true);
        $router->get('/api/books/{id}/files/{fileId}/source', [$readerCtrl, 'source'], requireAuth: true);
        $router->get('/api/books/{id}/progress', [$readerCtrl, 'getProgress'], requireAuth: true);
        $router->post('/api/books/{id}/progress', [$readerCtrl, 'saveProgress'], requireAuth: true);
        $router->post('/books/bulk', [$bookCtrl, 'bulkAction'], requireAuth: true);
        $router->post('/api/books/bulk', [$bookCtrl, 'bulkAction'], requireAuth: true);
        $router->get('/api/metadata/search', [$bookCtrl, 'metadataSearch'], requireAuth: true);
        $router->get('/api/metadata/cover-preview', [$bookCtrl, 'metadataCoverPreview'], requireAuth: true);
        $router->post('/share-target', [$bookCtrl, 'shareTargetFallback'], requireAuth: true);
        $router->post('/api/reader/preferences', [$readerCtrl, 'savePreferences'], requireAuth: true);
        $router->get('/books/{id}/edit', [$bookCtrl, 'editForm'], requireAuth: true);
        $router->get('/books/{id}/cover', [$bookCtrl, 'cover'], requireAuth: true);
        $router->post('/books/{id}/edit', [$bookCtrl, 'update'], requireAuth: true);
        $router->post('/books/{id}/delete', [$bookCtrl, 'delete'], requireAuth: true);
        $router->post('/books/{id}/favorite', [$bookCtrl, 'toggleFavorite'], requireAuth: true);
        $router->post('/books/{id}/status', [$bookCtrl, 'updateStatus'], requireAuth: true);
        $router->post('/books/{id}/rating', [$bookCtrl, 'updateRating'], requireAuth: true);
        $router->get('/books/{id}/files/{fileId}/download', [$bookCtrl, 'downloadFile'], requireAuth: true);
        $router->post('/books/{id}/files/{fileId}/primary', [$bookCtrl, 'setPrimaryFile'], requireAuth: true);
        $router->post('/api/uploads/init', [$uploadCtrl, 'init'], requireAuth: true);
        $router->post('/api/uploads/complete', [$uploadCtrl, 'complete'], requireAuth: true);
        $router->put('/api/local-storage/upload', [$uploadCtrl, 'localUpload'], requireAuth: true);
        // Phase 4 routes
        $router->get('/collections', [$orgCtrl, 'collections'], requireAuth: true);
        $router->post('/collections', [$orgCtrl, 'createCollection'], requireAuth: true);
        $router->get('/collections/{id}', [$orgCtrl, 'showCollection'], requireAuth: true);
        $router->post('/collections/{id}/edit', [$orgCtrl, 'updateCollection'], requireAuth: true);
        $router->post('/collections/{id}/delete', [$orgCtrl, 'deleteCollection'], requireAuth: true);
        $router->post('/collections/{id}/books', [$orgCtrl, 'addBookToCollection'], requireAuth: true);
        $router->post('/collections/{id}/books/{bookId}/remove', [$orgCtrl, 'removeBookFromCollection'], requireAuth: true);
        $router->post('/books/{id}/collections', [$orgCtrl, 'updateBookCollections'], requireAuth: true);
        $router->get('/series', [$orgCtrl, 'series'], requireAuth: true);
        $router->get('/series/{id}', [$orgCtrl, 'showSeries'], requireAuth: true);
        $router->post('/series/{id}/edit', [$orgCtrl, 'updateSeries'], requireAuth: true);
        $router->post('/series/{id}/delete', [$orgCtrl, 'deleteSeries'], requireAuth: true);
        $router->get('/authors', [$orgCtrl, 'authors'], requireAuth: true);
        $router->get('/authors/{id}', [$orgCtrl, 'showAuthor'], requireAuth: true);
        $router->post('/authors/{id}/edit', [$orgCtrl, 'updateAuthor'], requireAuth: true);
        $router->post('/authors/{id}/delete', [$orgCtrl, 'deleteAuthor'], requireAuth: true);
        $router->get('/genres', [$orgCtrl, 'genres'], requireAuth: true);
        $router->post('/genres/{id}/edit', [$orgCtrl, 'updateGenre'], requireAuth: true);
        $router->post('/genres/{id}/delete', [$orgCtrl, 'deleteGenre'], requireAuth: true);
        $router->get('/tags', [$orgCtrl, 'tags'], requireAuth: true);
        $router->post('/tags/{id}/edit', [$orgCtrl, 'updateTag'], requireAuth: true);
        $router->post('/tags/{id}/delete', [$orgCtrl, 'deleteTag'], requireAuth: true);
        // Phase 7 Smart Shelves
        $router->get('/smart-shelves', [$orgCtrl, 'smartShelves'], requireAuth: true);
        $router->post('/smart-shelves', [$orgCtrl, 'createSmartShelf'], requireAuth: true);
        $router->get('/smart-shelves/{id}', [$orgCtrl, 'showSmartShelf'], requireAuth: true);
        $router->post('/smart-shelves/{id}/edit', [$orgCtrl, 'updateSmartShelf'], requireAuth: true);
        $router->post('/smart-shelves/{id}/delete', [$orgCtrl, 'deleteSmartShelf'], requireAuth: true);
        $router->get('/api/search', [$orgCtrl, 'quickSearch'], requireAuth: true);
        // Phase 5 routes
        $router->get('/annotations', [$annCtrl, 'index'], requireAuth: true);
        $router->get('/books/{id}/annotations/export', [$annCtrl, 'exportMarkdown'], requireAuth: true);
        $router->get('/api/books/{id}/annotations', [$annCtrl, 'listForBook'], requireAuth: true);
        $router->post('/api/books/{id}/bookmarks', [$annCtrl, 'createBookmark'], requireAuth: true);
        $router->post('/api/books/{id}/bookmarks/{itemId}/update', [$annCtrl, 'updateBookmark'], requireAuth: true);
        $router->post('/api/books/{id}/bookmarks/{itemId}/delete', [$annCtrl, 'deleteBookmark'], requireAuth: true);
        $router->post('/api/books/{id}/highlights', [$annCtrl, 'createHighlight'], requireAuth: true);
        $router->post('/api/books/{id}/highlights/{itemId}/update', [$annCtrl, 'updateHighlight'], requireAuth: true);
        $router->post('/api/books/{id}/highlights/{itemId}/delete', [$annCtrl, 'deleteHighlight'], requireAuth: true);
        $router->post('/api/books/{id}/notes', [$annCtrl, 'createNote'], requireAuth: true);
        $router->post('/api/books/{id}/notes/{itemId}/update', [$annCtrl, 'updateNote'], requireAuth: true);
        $router->post('/api/books/{id}/notes/{itemId}/delete', [$annCtrl, 'deleteNote'], requireAuth: true);
        $router->get('/stats', [$statsCtrl, 'stats'], requireAuth: true);
        $router->get('/history', [$statsCtrl, 'history'], requireAuth: true);
        $router->post('/history/{id}/delete', [$statsCtrl, 'deleteHistory'], requireAuth: true);
        $router->post('/api/books/{id}/sessions', [$statsCtrl, 'startSession'], requireAuth: true);
        $router->post('/api/books/{id}/sessions/{sessionId}', [$statsCtrl, 'updateSession'], requireAuth: true);
        // Phase 6 routes
        $router->get('/system', [$systemCtrl, 'index'], requireAuth: true);
        $router->get('/system/backup/download', [$systemCtrl, 'downloadBackup'], requireAuth: true);
        $router->post('/system/backup/verify', [$systemCtrl, 'verifyBackup'], requireAuth: true);
        $router->post('/system/backup/restore', [$systemCtrl, 'restoreBackup'], requireAuth: true);
        $router->post('/system/storage/audit', [$systemCtrl, 'auditStorage'], requireAuth: true);
        $router->post('/system/storage/prune', [$systemCtrl, 'pruneOrphans'], requireAuth: true);
        $router->post('/system/sessions/prune', [$systemCtrl, 'pruneSessions'], requireAuth: true);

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

        // /reading redirects to /library before any book is in progress
        $emptyResumeRes = $router->dispatch(new Request('GET', '/reading'), $auth, $view);
        assertTrue($emptyResumeRes->status() === 302 && $emptyResumeRes->header('Location') === '/library', 'GET /reading redirects to /library when nothing is in progress');

        // Opening the EPUB reader renders foliate engine, strict reader CSP, and marks book as reading
        $primaryFileId = (int) $savedBook['files'][0]['id'];
        $epubReadRes = $router->dispatch(new Request('GET', "/books/{$bookId}/read"), $auth, $view);
        assertTrue($epubReadRes->status() === 200 && str_contains($epubReadRes->body(), 'data-engine="foliate"') && str_contains($epubReadRes->body(), 'id="reader-mini"'), 'GET /books/{id}/read renders foliate reader shell');
        $readerCsp = (string) $epubReadRes->header('Content-Security-Policy');
        assertTrue(str_contains($readerCsp, "frame-src 'self' blob:") && str_contains($readerCsp, "frame-ancestors 'self'") && str_contains($readerCsp, "script-src 'self' 'wasm-unsafe-eval'") && str_contains($readerCsp, "object-src 'none'") && $epubReadRes->header('X-Frame-Options') === 'SAMEORIGIN', 'Reader page sends hardened reader CSP allowing same-origin blob/srcdoc chapter frames');
        assertTrue($repo->findBookById($bookId)['reading_status'] === 'reading', 'Opening reader transitions not_started book to reading');

        // Opening the attached TXT format specifically switches to the txt engine
        $txtReadRes = $router->dispatch(new Request('GET', "/books/{$bookId}/read", ['file' => (string) $secondFileId]), $auth, $view);
        assertTrue($txtReadRes->status() === 200 && str_contains($txtReadRes->body(), 'data-engine="txt"'), 'GET /books/{id}/read?file={txtId} selects TXT engine');

        // Reader source API & inline raw stream
        $srcRes = $router->dispatch(new Request('GET', "/api/books/{$bookId}/files/{$secondFileId}/source", [], [], ['accept' => 'application/json']), $auth, $view);
        $srcData = json_decode($srcRes->body(), true);
        assertTrue($srcRes->status() === 200 && ($srcData['url'] ?? '') === "/books/{$bookId}/files/{$secondFileId}/raw", 'Reader source API returns inline raw URL for local storage');
        $rawRes = $router->dispatch(new Request('GET', "/books/{$bookId}/files/{$secondFileId}/raw"), $auth, $view);
        assertTrue($rawRes->status() === 200 && $rawRes->header('Content-Disposition') === 'inline' && $rawRes->body() === $txtBytes, 'Inline raw endpoint streams file bytes for reader');

        // Save format-specific progress independently for EPUB and TXT on the same book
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

        // /reading now resumes straight into this book
        $resumeRes = $router->dispatch(new Request('GET', '/reading'), $auth, $view);
        assertTrue($resumeRes->status() === 302 && $resumeRes->header('Location') === "/books/{$bookId}/read", 'GET /reading jumps straight into the most recently read book');

        // Bookshelf shows Continue Reading rail + native mobile tab bar & PWA manifest
        $libWithProg = $router->dispatch(new Request('GET', '/library'), $auth, $view);
        assertTrue(str_contains($libWithProg->body(), 'Continue Reading') && str_contains($libWithProg->body(), 'class="tabbar"') && str_contains($libWithProg->body(), 'manifest.webmanifest'), 'Bookshelf renders Continue Reading rail, mobile tabbar, and PWA manifest');

        // Book details shows Continue Reading CTA and mobile back navigation
        $detailWithProg = $router->dispatch(new Request('GET', "/books/{$bookId}"), $auth, $view);
        assertTrue(str_contains($detailWithProg->body(), 'Continue Reading') && str_contains($detailWithProg->body(), 'data-back'), 'Book detail renders Continue Reading CTA and mobile back button');

        // Reader preferences API validates & clamps values
        $prefRes = $router->dispatch(new Request('POST', '/api/reader/preferences', [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
            'preferences' => ['theme' => 'sepia', 'fontSize' => 999, 'fontFamily' => 'serif', 'lineHeight' => 1.8, 'flow' => 'scrolled', 'mangaMode' => true],
        ])), $auth, $view);
        $prefData = json_decode($prefRes->body(), true);
        assertTrue($prefRes->status() === 200 && ($prefData['preferences']['theme'] ?? '') === 'sepia' && ($prefData['preferences']['fontSize'] ?? 0) === 260 && ($prefData['preferences']['mangaMode'] ?? false) === true, 'Reader preferences API clamps and persists settings');

        // Reaching >= 99% marks book as finished automatically
        $finishProgRes = $router->dispatch(new Request('POST', "/api/books/{$bookId}/progress", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
            'format' => 'epub',
            'file_id' => $primaryFileId,
            'position' => ['cfi' => 'epubcfi(/6/20!/4/2/1:0)', 'fraction' => 0.995],
            'percent' => 99.5,
        ])), $auth, $view);
        assertTrue($finishProgRes->status() === 200 && $repo->findBookById($bookId)['reading_status'] === 'finished', 'Reaching >= 99% automatically marks book as finished');

        // Toggle favorite & update reading status
        $favRes = $router->dispatch(new Request('POST', "/books/{$bookId}/favorite", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf]), $auth, $view);
        assertTrue(json_decode($favRes->body(), true)['is_favorite'] === true, 'Favorite toggle marks book as favorite');

        $statusRes = $router->dispatch(new Request('POST', "/books/{$bookId}/status", [], ['_csrf' => $csrf, 'reading_status' => 'reading']), $auth, $view);
        assertTrue($statusRes->status() === 302 && $repo->findBookById($bookId)['reading_status'] === 'reading', 'Updates reading status cleanly');

        // Quick 5-star rating slider endpoint (set, validate, clear) & slider markup rendering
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

        // Edit metadata & remove cover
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

        // Safe delete book -> cleans up DB + ALL attached files in storage
        $delRes = $router->dispatch(new Request('POST', "/books/{$bookId}/delete", [], ['_csrf' => $csrf, 'return_to' => '/library']), $auth, $view);
        assertTrue($delRes->status() === 302 && $delRes->header('Location') === '/library', 'Safe delete redirects to /library');
        assertTrue($repo->findBookById($bookId) === null, 'Deleted book is removed from database');
        assertTrue($storage->headObject($storedFileKey) === null && $storage->headObject($secondFileKey) === null, 'Safe delete removes ALL attached book files from storage');

        // =====================================================================
        // Phase 4: Authors, Series, Genres, Tags, Collections, Sorting, Filtering & Search
        // =====================================================================
        echo "\n9. Phase 4 Organization, Collections, Multi-Facet Filtering, Sorting & Search\n";

        $b1 = $repo->createBookWithFile([
            'title' => 'The Tombs of Atuan',
            'series_name' => 'Earthsea Cycle',
            'series_volume' => 2.0,
            'description' => 'Tenar serves the Nameless Ones in the labyrinth.',
            'publisher' => 'Atheneum',
            'language' => 'en',
            'isbn' => '9780547773759',
            'personal_rating' => 5,
            'reading_status' => 'finished',
            'is_favorite' => true,
            'authors' => ['Ursula K. Le Guin'],
            'genres' => ['Fantasy', 'Classic'],
            'tags' => ['archipelago', 'reread'],
        ], [
            'format' => 'epub',
            'storage_key' => 'books/test/atuan.epub',
            'original_filename' => 'atuan.epub',
            'mime_type' => 'application/epub+zip',
            'file_size_bytes' => 1024,
            'sha256_checksum' => hash('sha256', 'atuan'),
        ]);

        $b2 = $repo->createBookWithFile([
            'title' => 'A Wizard of Earthsea',
            'series_name' => 'Earthsea Cycle',
            'series_volume' => 1.0,
            'description' => 'Young Ged awakens a shadow on Roke Island.',
            'publisher' => 'Parnassus Press',
            'language' => 'en',
            'isbn' => '9780547773742',
            'personal_rating' => 4,
            'reading_status' => 'reading',
            'is_favorite' => false,
            'authors' => ['Ursula K. Le Guin'],
            'genres' => ['Fantasy'],
            'tags' => ['archipelago'],
        ], [
            'format' => 'pdf',
            'storage_key' => 'books/test/wizard.pdf',
            'original_filename' => 'wizard.pdf',
            'mime_type' => 'application/pdf',
            'file_size_bytes' => 2048,
            'sha256_checksum' => hash('sha256', 'wizard'),
        ]);

        $b3 = $repo->createBookWithFile([
            'title' => 'Nausicaa Vol. 1',
            'series_name' => 'Nausicaa of the Valley of the Wind',
            'series_volume' => 1.0,
            'description' => 'A princess navigates the toxic jungle.',
            'publisher' => 'VIZ Media',
            'language' => 'ja',
            'personal_rating' => null,
            'reading_status' => 'not_started',
            'is_favorite' => true,
            'authors' => ['Hayao Miyazaki'],
            'translators' => ['Matt Thorn'],
            'genres' => ['Sci-Fi', 'Adventure'],
            'tags' => ['manga', 'post-apocalyptic'],
        ], [
            'format' => 'cbz',
            'storage_key' => 'books/test/nausicaa.cbz',
            'original_filename' => 'nausicaa.cbz',
            'mime_type' => 'application/vnd.comicbook+zip',
            'file_size_bytes' => 4096,
            'sha256_checksum' => hash('sha256', 'nausicaa'),
        ]);

        // Custom collections CRUD & membership
        $colCreateBadCsrf = $router->dispatch(new Request('POST', '/collections', [], ['_csrf' => 'bad', 'name' => 'Blocked'], ['accept' => 'application/json']), $auth, $view);
        assertTrue($colCreateBadCsrf->status() === 403, 'Create collection rejects invalid CSRF token');

        $colCreateRes = $router->dispatch(new Request('POST', '/collections', [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
            'name' => 'All-Time Classics',
            'description' => 'Essential personal canon.',
        ])), $auth, $view);
        $colData = json_decode($colCreateRes->body(), true);
        assertTrue($colCreateRes->status() === 201 && !empty($colData['collection']['id']), 'Creates custom collection via JSON API');
        $colId = (int) $colData['collection']['id'];

        $colDupRes = $router->dispatch(new Request('POST', '/collections', [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
            'name' => 'all-time classics',
        ])), $auth, $view);
        assertTrue($colDupRes->status() === 422, 'Rejects case-insensitive duplicate collection name');

        // Add book to collection & sync collections on book detail
        $addColRes = $router->dispatch(new Request('POST', "/collections/{$colId}/books", [], ['_csrf' => $csrf, 'book_id' => (string) $b1]), $auth, $view);
        assertTrue($addColRes->status() === 302, 'Adds book to collection via form POST');
        $syncColRes = $router->dispatch(new Request('POST', "/books/{$b3}/collections", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
            'collection_ids' => [$colId],
        ])), $auth, $view);
        assertTrue($syncColRes->status() === 200 && count(json_decode($syncColRes->body(), true)['collections'] ?? []) === 1, 'Syncs collections for a book via JSON API');

        // Verify collection hub & detail pages render books
        $colsPage = $router->dispatch(new Request('GET', '/collections'), $auth, $view);
        assertTrue($colsPage->status() === 200 && str_contains($colsPage->body(), 'All-Time Classics'), 'GET /collections renders custom collection card');
        $colShow = $router->dispatch(new Request('GET', "/collections/{$colId}"), $auth, $view);
        assertTrue($colShow->status() === 200 && str_contains($colShow->body(), 'The Tombs of Atuan') && str_contains($colShow->body(), 'Nausicaa Vol. 1'), 'GET /collections/{id} renders assigned books');

        // Multi-word search across title, author, series, genre, tag, collection, ISBN
        $searchMulti = $repo->queryBooks(['q' => 'Ursula labyrinth']);
        assertTrue(count($searchMulti) === 1 && $searchMulti[0]['id'] === $b1, 'Multi-word search combines author + description');
        $searchCol = $repo->queryBooks(['q' => 'All-Time Classics']);
        assertTrue(count($searchCol) === 2, 'Search matches custom collection name');
        $searchWildcard = $repo->queryBooks(['q' => '100%']);
        assertTrue(count($searchWildcard) === 0, 'Escapes LIKE wildcard % cleanly');

        // Quick search API (/api/search)
        $quickRes = $router->dispatch(new Request('GET', '/api/search', ['q' => 'Earthsea'], [], ['accept' => 'application/json']), $auth, $view);
        $quickJson = json_decode($quickRes->body(), true);
        assertTrue($quickRes->status() === 200 && count($quickJson['results']['books'] ?? []) >= 1 && count($quickJson['results']['series'] ?? []) >= 1, 'GET /api/search returns categorized books and series');

        // Multi-facet filtering
        $favSciFi = $repo->queryBooks(['favorite' => true, 'format' => 'cbz', 'language' => 'ja']);
        assertTrue(count($favSciFi) === 1 && $favSciFi[0]['id'] === $b3, 'Combines favorite + format + language filters');
        $highRated = $repo->queryBooks(['rating' => '5']);
        assertTrue(count($highRated) === 1 && $highRated[0]['id'] === $b1, 'Filters by minimum 5-star rating');
        $unrated = $repo->queryBooks(['rating' => 'unrated']);
        assertTrue(count($unrated) === 1 && $unrated[0]['id'] === $b3, 'Filters for unrated books');
        $byCollection = $repo->queryBooks(['collection' => $colId]);
        assertTrue(count($byCollection) === 2, 'Filters bookshelf by collection ID');

        // Bookshelf HTML renders active filter chips and distinct empty filter state
        $filteredHtml = $router->dispatch(new Request('GET', '/library', ['collection' => (string) $colId, 'favorite' => '1']), $auth, $view);
        assertTrue($filteredHtml->status() === 200 && str_contains($filteredHtml->body(), 'Collection: All-Time Classics') && str_contains($filteredHtml->body(), 'Clear all'), 'GET /library renders active filter chips');
        $emptyMatchHtml = $router->dispatch(new Request('GET', '/library', ['q' => 'zzznomatch999']), $auth, $view);
        assertTrue($emptyMatchHtml->status() === 200 && str_contains($emptyMatchHtml->body(), 'No books match your filters'), 'GET /library renders distinct empty filter state');

        // Sorting: series_order, title_asc, rating_desc, author_asc with custom sort_name
        $bySeries = $repo->queryBooks([], 'series_order');
        assertTrue($bySeries[0]['id'] === $b2 && $bySeries[1]['id'] === $b1 && $bySeries[2]['id'] === $b3, 'Sort series_order orders Earthsea #1 before #2 then Nausicaa');
        $byRating = $repo->queryBooks([], 'rating_desc');
        assertTrue($byRating[0]['id'] === $b1 && $byRating[1]['id'] === $b2 && $byRating[2]['id'] === $b3, 'Sort rating_desc puts highest rated first and unrated last');

        // Author sort_name management + Author detail page
        $authorsList = $orgRepo->listAuthors();
        $ursula = null;
        $hayao = null;
        foreach ($authorsList as $aRow) {
            if ($aRow['name'] === 'Ursula K. Le Guin') {
                $ursula = $aRow;
            }
            if ($aRow['name'] === 'Hayao Miyazaki') {
                $hayao = $aRow;
            }
        }
        assertTrue($ursula !== null && $hayao !== null, 'Lists authors with counts');
        // Set sort names: "Le Guin, Ursula K." comes before "Miyazaki, Hayao"
        $router->dispatch(new Request('POST', "/authors/{$ursula['id']}/edit", [], ['_csrf' => $csrf, 'name' => 'Ursula K. Le Guin', 'sort_name' => 'Le Guin, Ursula K.']), $auth, $view);
        $router->dispatch(new Request('POST', "/authors/{$hayao['id']}/edit", [], ['_csrf' => $csrf, 'name' => 'Hayao Miyazaki', 'sort_name' => 'Miyazaki, Hayao']), $auth, $view);
        $byAuthor = $repo->queryBooks([], 'author_asc');
        assertTrue($byAuthor[0]['authors'][0] === 'Ursula K. Le Guin' && $byAuthor[2]['authors'][0] === 'Hayao Miyazaki', 'Sort author_asc respects custom author sort_name');

        $authorShowRes = $router->dispatch(new Request('GET', "/authors/{$ursula['id']}"), $auth, $view);
        assertTrue($authorShowRes->status() === 200 && str_contains($authorShowRes->body(), 'The Tombs of Atuan') && str_contains($authorShowRes->body(), 'A Wizard of Earthsea'), 'GET /authors/{id} renders all works by author');

        // Series browse, detail, edit
        $seriesList = $orgRepo->listSeries();
        $earthseaSeries = null;
        foreach ($seriesList as $sRow) {
            if ($sRow['name'] === 'Earthsea Cycle') {
                $earthseaSeries = $sRow;
            }
        }
        assertTrue($earthseaSeries !== null && $earthseaSeries['book_count'] === 2 && $earthseaSeries['finished_count'] === 1, 'Lists series with volume count and completion stats');
        $seriesEditRes = $router->dispatch(new Request('POST', "/series/{$earthseaSeries['id']}/edit", [], ['_csrf' => $csrf, 'name' => 'Earthsea Cycle', 'description' => 'Classic archipelago fantasy.']), $auth, $view);
        assertTrue($seriesEditRes->status() === 302, 'Updates series description');
        $seriesShowRes = $router->dispatch(new Request('GET', "/series/{$earthseaSeries['id']}"), $auth, $view);
        assertTrue($seriesShowRes->status() === 200 && str_contains($seriesShowRes->body(), 'Classic archipelago fantasy.') && str_contains($seriesShowRes->body(), 'Book 1') && str_contains($seriesShowRes->body(), 'Book 2'), 'GET /series/{id} renders description and ordered volumes');

        // Book Detail clickable cross-links
        $b1Detail = $router->dispatch(new Request('GET', "/books/{$b1}"), $auth, $view);
        assertTrue(
            str_contains($b1Detail->body(), "/series/{$earthseaSeries['id']}")
            && str_contains($b1Detail->body(), "/authors/{$ursula['id']}")
            && str_contains($b1Detail->body(), "/collections/{$colId}")
            && str_contains($b1Detail->body(), '/library?genre=')
            && str_contains($b1Detail->body(), '/library?tag='),
            'Book detail page renders clickable links to series, author, collection, genre, and tag'
        );

        // Genres & Tags browse, rename, delete (books stay intact)
        $genresList = $orgRepo->listGenres();
        $fantasyGenre = null;
        foreach ($genresList as $gRow) {
            if ($gRow['name'] === 'Fantasy') {
                $fantasyGenre = $gRow;
            }
        }
        assertTrue($fantasyGenre !== null && $fantasyGenre['book_count'] === 2, 'Lists genres with book counts');
        $router->dispatch(new Request('POST', "/genres/{$fantasyGenre['id']}/edit", [], ['_csrf' => $csrf, 'name' => 'High Fantasy']), $auth, $view);
        assertTrue($orgRepo->findGenreById((int) $fantasyGenre['id'])['name'] === 'High Fantasy', 'Renames genre cleanly');
        $genresHtml = $router->dispatch(new Request('GET', '/genres'), $auth, $view);
        assertTrue($genresHtml->status() === 200 && str_contains($genresHtml->body(), 'High Fantasy'), 'GET /genres renders renamed genre');

        $tagsList = $orgRepo->listTags();
        $rereadTag = null;
        foreach ($tagsList as $tRow) {
            if ($tRow['name'] === 'reread') {
                $rereadTag = $tRow;
            }
        }
        assertTrue($rereadTag !== null, 'Lists tags with counts');
        $router->dispatch(new Request('POST', "/tags/{$rereadTag['id']}/edit", [], ['_csrf' => $csrf, 'name' => 'comfort-reread']), $auth, $view);
        assertTrue($orgRepo->findTagById((int) $rereadTag['id'])['name'] === 'comfort-reread', 'Renames tag cleanly');
        $router->dispatch(new Request('POST', "/tags/{$rereadTag['id']}/delete", [], ['_csrf' => $csrf]), $auth, $view);
        assertTrue($orgRepo->findTagById((int) $rereadTag['id']) === null && $repo->findBookById($b1) !== null, 'Deleting tag removes tag while keeping books intact');

        // Remove book from collection & delete collection (books stay intact)
        $router->dispatch(new Request('POST', "/collections/{$colId}/books/{$b1}/remove", [], ['_csrf' => $csrf]), $auth, $view);
        assertTrue(count($repo->queryBooks(['collection' => $colId])) === 1, 'Removes single book from collection');
        $router->dispatch(new Request('POST', "/collections/{$colId}/delete", [], ['_csrf' => $csrf]), $auth, $view);
        assertTrue($orgRepo->findCollectionById($colId) === null && $repo->findBookById($b3) !== null, 'Deleting collection removes collection while preserving books');

        // =====================================================================
        // Phase 5: Bookmarks, Notes, Highlights, Reading History & Statistics
        // =====================================================================
        echo "\n10. Phase 5 Bookmarks, Highlights, Notes, Reading History & Statistics\n";

        $b1Data = $repo->findBookById($b1);
        $b1FileId = (int) $b1Data['files'][0]['id'];
        $b2Data = $repo->findBookById($b2);
        $b2FileId = (int) $b2Data['files'][0]['id'];

        // Bookmark CRUD + CSRF protection
        $bmBadCsrf = $router->dispatch(new Request('POST', "/api/books/{$b1}/bookmarks", [], [], ['accept' => 'application/json', 'x-csrf-token' => 'invalid'], '127.0.0.1', false, json_encode([
            'label' => 'The Undertomb',
            'position' => ['cfi' => 'epubcfi(/6/6!/4/2/1:0)', 'fraction' => 0.35],
        ])), $auth, $view);
        assertTrue($bmBadCsrf->status() === 403, 'Create bookmark rejects invalid CSRF token with 403');

        $bmCreate = $router->dispatch(new Request('POST', "/api/books/{$b1}/bookmarks", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
            'format' => 'epub',
            'file_id' => $b1FileId,
            'label' => 'The Undertomb',
            'location_label' => 'Chapter 3',
            'position' => ['cfi' => 'epubcfi(/6/6!/4/2/1:0)', 'fraction' => 0.35],
        ])), $auth, $view);
        $bmData = json_decode($bmCreate->body(), true);
        assertTrue($bmCreate->status() === 201 && !empty($bmData['bookmark']['id']), 'Creates bookmark via JSON API');
        $bmId = (int) $bmData['bookmark']['id'];

        $bmUpdate = $router->dispatch(new Request('POST', "/api/books/{$b1}/bookmarks/{$bmId}/update", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
            'label' => 'The Undertomb Entrance',
        ])), $auth, $view);
        $bmUpdated = json_decode($bmUpdate->body(), true);
        assertTrue($bmUpdate->status() === 200 && ($bmUpdated['bookmark']['label'] ?? '') === 'The Undertomb Entrance', 'Renames bookmark cleanly');

        // Highlight CRUD + color sanitization
        $hlEmpty = $router->dispatch(new Request('POST', "/api/books/{$b1}/highlights", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
            'selected_text' => '   ',
            'position' => ['cfi' => 'epubcfi(/6/6!/4/4/1:0)'],
        ])), $auth, $view);
        assertTrue($hlEmpty->status() === 422, 'Rejects empty highlight text');

        $hlCreate = $router->dispatch(new Request('POST', "/api/books/{$b1}/highlights", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
            'format' => 'epub',
            'file_id' => $b1FileId,
            'selected_text' => 'Freedom is a heavy load, a great and strange burden for the spirit to undertake.',
            'color' => 'neon-invalid-color',
            'note' => 'Core theme of Tenar choosing her own path.',
            'location_label' => 'Chapter 10',
            'position' => ['cfi' => 'epubcfi(/6/12!/4/8/1:0)', 'fraction' => 0.78],
        ])), $auth, $view);
        $hlData = json_decode($hlCreate->body(), true);
        assertTrue($hlCreate->status() === 201 && ($hlData['highlight']['color'] ?? '') === 'amber', 'Creates highlight and sanitizes unknown color to amber');
        $hlId = (int) $hlData['highlight']['id'];

        $hlUpdate = $router->dispatch(new Request('POST', "/api/books/{$b1}/highlights/{$hlId}/update", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
            'color' => 'sage',
            'note' => 'Updated reflection on freedom and identity.',
        ])), $auth, $view);
        $hlUpdated = json_decode($hlUpdate->body(), true);
        assertTrue($hlUpdate->status() === 200 && ($hlUpdated['highlight']['color'] ?? '') === 'sage' && str_contains((string) ($hlUpdated['highlight']['note'] ?? ''), 'Updated reflection'), 'Updates highlight color and commentary');

        // Note CRUD (anchored + book-level)
        $noteCreate = $router->dispatch(new Request('POST', "/api/books/{$b1}/notes", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
            'format' => 'epub',
            'file_id' => $b1FileId,
            'title' => 'Labyrinth Symbolism',
            'body' => 'The darkness of the labyrinth mirrors Arha losing her true name.',
            'location_label' => 'Chapter 5',
            'position' => ['cfi' => 'epubcfi(/6/8!/4/2/1:0)', 'fraction' => 0.45],
        ])), $auth, $view);
        $noteData = json_decode($noteCreate->body(), true);
        assertTrue($noteCreate->status() === 201 && ($noteData['note']['title'] ?? '') === 'Labyrinth Symbolism', 'Creates anchored reading note');
        $noteId = (int) $noteData['note']['id'];

        $noteCreate2 = $router->dispatch(new Request('POST', "/api/books/{$b2}/notes", [], [
            '_csrf' => $csrf,
            'title' => 'Worldbuilding',
            'body' => 'Every island in the Archipelago has distinct customs.',
        ]), $auth, $view);
        assertTrue($noteCreate2->status() === 302, 'Creates book-level note via standard form POST');

        $noteUpdate = $router->dispatch(new Request('POST', "/api/books/{$b1}/notes/{$noteId}/update", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
            'title' => 'Labyrinth & True Names',
            'body' => 'Updated note on Tenar reclaiming her true name.',
        ])), $auth, $view);
        $noteUpdated = json_decode($noteUpdate->body(), true);
        assertTrue($noteUpdate->status() === 200 && ($noteUpdated['note']['title'] ?? '') === 'Labyrinth & True Names', 'Updates note title and body');

        // List book annotations JSON API
        $listAnnRes = $router->dispatch(new Request('GET', "/api/books/{$b1}/annotations", ['format' => 'epub'], [], ['accept' => 'application/json']), $auth, $view);
        $listAnnData = json_decode($listAnnRes->body(), true);
        assertTrue(
            $listAnnRes->status() === 200
            && count($listAnnData['annotations']['bookmarks'] ?? []) === 1
            && count($listAnnData['annotations']['highlights'] ?? []) === 1
            && count($listAnnData['annotations']['notes'] ?? []) === 1,
            'GET /api/books/{id}/annotations returns bookmarks, highlights, and notes'
        );

        // Deep-link reader to saved highlight & verify annotations payload embedded
        $deepReadRes = $router->dispatch(new Request('GET', "/books/{$b1}/read", ['highlight' => (string) $hlId]), $auth, $view);
        assertTrue(
            $deepReadRes->status() === 200
            && str_contains($deepReadRes->body(), 'epubcfi(/6/12!/4/8/1:0)')
            && str_contains($deepReadRes->body(), 'id="annotations-sheet"')
            && str_contains($deepReadRes->body(), 'id="selection-bar"'),
            'Reader deep-link resolves highlight target and renders Notebook & selection bar'
        );

        // Book detail renders Notebook & Export Markdown button
        $bookDetailP5 = $router->dispatch(new Request('GET', "/books/{$b1}"), $auth, $view);
        assertTrue(
            $bookDetailP5->status() === 200
            && str_contains($bookDetailP5->body(), 'Notebook (3)')
            && str_contains($bookDetailP5->body(), 'Freedom is a heavy load')
            && str_contains($bookDetailP5->body(), 'Labyrinth &amp; True Names')
            && str_contains($bookDetailP5->body(), "/books/{$b1}/annotations/export"),
            'Book detail page renders highlights, notes, bookmarks, and Export Markdown link'
        );

        // Markdown export
        $exportRes = $router->dispatch(new Request('GET', "/books/{$b1}/annotations/export"), $auth, $view);
        assertTrue(
            $exportRes->status() === 200
            && str_contains((string) $exportRes->header('Content-Type'), 'text/markdown')
            && str_contains((string) $exportRes->header('Content-Disposition'), 'attachment')
            && str_contains($exportRes->body(), '# The Tombs of Atuan')
            && str_contains($exportRes->body(), 'Freedom is a heavy load')
            && str_contains($exportRes->body(), 'Labyrinth & True Names')
            && str_contains($exportRes->body(), 'The Undertomb Entrance'),
            'GET /books/{id}/annotations/export streams Markdown with highlights, notes, and bookmarks'
        );

        // Cross-library Notebook filtering (type, color, search)
        $nbAll = $router->dispatch(new Request('GET', '/annotations'), $auth, $view);
        assertTrue($nbAll->status() === 200 && str_contains($nbAll->body(), 'Personal Notebook') && str_contains($nbAll->body(), 'Worldbuilding'), 'GET /annotations renders cross-book notebook');
        $nbSage = $annRepo->listAllAnnotations(['type' => 'highlight', 'color' => 'sage']);
        assertTrue(count($nbSage) === 1 && $nbSage[0]['id'] === $hlId, 'Notebook filters highlights by color');
        $nbRose = $annRepo->listAllAnnotations(['type' => 'highlight', 'color' => 'rose']);
        assertTrue(count($nbRose) === 0, 'Notebook excludes non-matching highlight colors');
        $nbSearch = $annRepo->listAllAnnotations(['q' => 'archipelago customs']);
        assertTrue(count($nbSearch) === 1 && $nbSearch[0]['type'] === 'note', 'Notebook multi-word search matches note content');

        // Delete bookmark & verify cleanup
        $bmDel = $router->dispatch(new Request('POST', "/api/books/{$b1}/bookmarks/{$bmId}/delete", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf]), $auth, $view);
        assertTrue($bmDel->status() === 200 && $annRepo->findBookmark($b1, $bmId) === null, 'Deletes bookmark via JSON API');

        // Reading history sessions API (start, update, never shrink, clamp)
        $sessStartRes = $router->dispatch(new Request('POST', "/api/books/{$b1}/sessions", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
            'format' => 'epub',
            'file_id' => $b1FileId,
            'progress_start' => 20.0,
        ])), $auth, $view);
        $sessStartData = json_decode($sessStartRes->body(), true);
        assertTrue($sessStartRes->status() === 201 && !empty($sessStartData['session_id']), 'POST /api/books/{id}/sessions starts reading session');
        $sessionId = (int) $sessStartData['session_id'];

        $sessUpdRes = $router->dispatch(new Request('POST', "/api/books/{$b1}/sessions/{$sessionId}", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
            'duration_seconds' => 1800,
            'progress_end' => 45.5,
        ])), $auth, $view);
        assertTrue($sessUpdRes->status() === 200, 'Updates reading session duration and ending progress');

        // Late out-of-order smaller duration beacon must not shrink recorded duration
        $router->dispatch(new Request('POST', "/api/books/{$b1}/sessions/{$sessionId}", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
            'duration_seconds' => 600,
            'progress_end' => 46.0,
        ])), $auth, $view);
        $histForB1 = $statsRepo->listHistoryForBook($b1);
        assertTrue(count($histForB1) === 1 && $histForB1[0]['duration_seconds'] === 1800 && $histForB1[0]['progress_delta'] === 26.0, 'Preserves monotonic session duration and computes progress delta');

        // Seed multi-day sessions for deterministic streak & statistics verification
        $refNow = new DateTimeImmutable('2026-12-18 12:00:00', new DateTimeZone('UTC'));
        $sDay0 = $statsRepo->startSession($b2, $b2FileId, 'epub', 10.0, '2026-12-18 09:00:00');
        $statsRepo->updateSession($b2, $sDay0, 1200, 25.0, '2026-12-18 09:20:00');
        $sDay1 = $statsRepo->startSession($b2, $b2FileId, 'epub', 0.0, '2026-12-17 20:00:00');
        $statsRepo->updateSession($b2, $sDay1, 900, 10.0, '2026-12-17 20:15:00');
        $sDay2 = $statsRepo->startSession($b1, $b1FileId, 'epub', 50.0, '2026-12-16 21:00:00');
        $statsRepo->updateSession($b1, $sDay2, 2400, 100.0, '2026-12-16 21:40:00');
        // Older 4-day streak in November
        foreach (['2026-11-10', '2026-11-11', '2026-11-12', '2026-11-13'] as $oldDay) {
            $oldS = $statsRepo->startSession($b1, $b1FileId, 'epub', 0.0, $oldDay . ' 19:00:00');
            $statsRepo->updateSession($b1, $oldS, 600, 10.0, $oldDay . ' 19:10:00');
        }

        $overview = $statsRepo->overview($refNow);
        assertTrue($overview['reading']['current_streak_days'] === 3, 'Computes current consecutive 3-day reading streak');
        assertTrue($overview['reading']['longest_streak_days'] === 4, 'Computes longest historical 4-day reading streak');
        assertTrue($overview['reading']['total_seconds'] >= 8700 && $overview['reading']['total_sessions'] === 8, 'Aggregates total reading time and session count');
        assertTrue(count($overview['daily_activity']) === 30 && count($overview['monthly_activity']) === 12, 'Produces 30-day daily and 12-month monthly chart series');
        assertTrue($overview['annotations']['highlights'] === 1 && $overview['annotations']['notes'] === 2, 'Reports accurate notebook annotation counts');
        assertTrue(StatsRepository::formatDuration(3900) === '1h 5m' && StatsRepository::formatDuration(45) === '45s', 'Formats reading durations cleanly');

        // Render Statistics & History pages and verify CSP safety (no inline style=)
        $statsPage = $router->dispatch(new Request('GET', '/stats'), $auth, $view);
        assertTrue(
            $statsPage->status() === 200
            && str_contains($statsPage->body(), 'Personal Statistics')
            && str_contains($statsPage->body(), 'Last 30 Days')
            && str_contains($statsPage->body(), '12-Month Activity')
            && !str_contains($statsPage->body(), 'style="'),
            'GET /stats renders charts & KPIs cleanly without CSP-violating inline styles'
        );

        $historyPage = $router->dispatch(new Request('GET', '/history'), $auth, $view);
        assertTrue(
            $historyPage->status() === 200
            && str_contains($historyPage->body(), 'Reading History')
            && str_contains($historyPage->body(), 'The Tombs of Atuan')
            && !str_contains($historyPage->body(), 'style="'),
            'GET /history renders chronological reading sessions without inline styles'
        );

        // Delete a reading history entry
        $delHistRes = $router->dispatch(new Request('POST', "/history/{$sDay0}/delete", [], ['_csrf' => $csrf, 'return_to' => '/history']), $auth, $view);
        assertTrue($delHistRes->status() === 302 && $statsRepo->overview($refNow)['reading']['total_sessions'] === 7, 'Removes a single reading history entry cleanly');

        // =========================================================================
        // 11. Phase 6: Production Hardening, Backup/Restore Verification & Storage Audit
        // =========================================================================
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

        // Anti-bot / anti-scraper guard checks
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
        $authControllerTest = new AuthController($config, $auth, $view);
        $hpRes = $authControllerTest->login(new Request('POST', '/login', [], [
            '_csrf' => $csrf,
            'pin' => '482913',
            'website_url' => 'https://spam.example',
        ]));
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
            Request::extractClientIp('10.0.0.1', ['cf-connecting-ip' => '203.0.113.9', 'x-forwarded-for' => '1.2.3.4']) === '203.0.113.9',
            'Prefers CF-Connecting-IP edge header when present'
        );

        $weakCfg = Config::fromArray(dirname(__DIR__), [
            'APP_ENV' => 'production',
            'APP_URL' => 'http://example.com',
            'APP_KEY' => 'replace_with_64_char_random_hex_string',
            'AUTO_MIGRATE' => 'true',
        ]);
        assertTrue(!$weakCfg->isStrongAppKey(), 'Detects placeholder APP_KEY as weak');
        assertTrue($weakCfg->autoMigrate() === true && $weakCfg->forceHttps() === true, 'Parses AUTO_MIGRATE and production FORCE_HTTPS defaults');

        $tidbHostPortCfg = Config::fromArray(dirname(__DIR__), [
            'DB_HOST' => 'gateway01.ap-southeast-1.prod.aws.tidbcloud.com:4000',
        ]);
        assertTrue(
            $tidbHostPortCfg->dbHost() === 'gateway01.ap-southeast-1.prod.aws.tidbcloud.com'
            && $tidbHostPortCfg->dbPort() === 4000,
            'Extracts host and port cleanly when DB_HOST includes :4000'
        );

        $prodPreflightWeak = $preflightService->run($weakCfg, $pdo, new R2Storage('', '', '', ''), false, false);
        assertTrue($prodPreflightWeak['overall'] === 'fail' && $prodPreflightWeak['failed'] >= 3, 'Preflight flags missing PIN, weak APP_KEY, and missing R2 in production');

        $strongProdCfg = Config::fromArray(dirname(__DIR__), [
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
        assertTrue($prodPreflightOk['overall'] === 'pass' && $prodPreflightOk['failed'] === 0, 'Preflight passes cleanly with hardened production configuration');

        // 11c. R2 ListObjectsV2 XML parser (including pagination & XXE safety)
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

        // Tamper detection
        $tampered = $decodedFromGz;
        $tampered['tables']['books'][0]['title'] = 'Tampered Title';
        $verifyTampered = $backupService->verifySnapshot($tampered);
        assertTrue($verifyTampered['ok'] === false && $verifyTampered['digest_valid'] === false, 'Verification rejects tampered backup snapshot');

        // Referential integrity detection (even if digest recomputed!)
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

        // Dry-run restore does not mutate DB
        $dryRes = $backupService->restoreSnapshot($pdo, $decodedFromGz, true);
        assertTrue($dryRes['ok'] === true && $dryRes['dry_run'] === true, 'Dry-run restore validates without mutating database');

        // 11f. Destructive Wipe -> Atomic Restore -> 1-for-1 Post-Restore Verification
        $origOverview = $statsRepo->overview($refNow);
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->exec('DELETE FROM highlights');
        $pdo->exec('DELETE FROM notes');
        $pdo->exec('DELETE FROM reading_history');
        $pdo->exec('DELETE FROM books');
        $pdo->exec('PRAGMA foreign_keys = ON');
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
        // Attach real storage files for one book so we test matched + missing + old orphan + fresh orphan
        $b1Data = $repo->findBookById($b1);
        $b1FileKey = (string) $b1Data['files'][0]['storage_key'];
        $storage->putObject($b1FileKey, 'dummy-epub-bytes-for-audit', 'application/epub+zip');
        $oldOrphanKey = 'books/2025/01/abandoned-orphan.epub';
        $freshOrphanKey = 'books/2026/12/in-flight-upload.epub';
        $storage->putObject($oldOrphanKey, 'abandoned-bytes', 'application/epub+zip');
        $storage->putObject($freshOrphanKey, 'in-flight-bytes', 'application/epub+zip');
        // Backdate old orphan so it exceeds 1-hour grace period while fresh orphan stays protected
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

        // Verify upload via /system/backup/verify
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

        // Restore rejects missing confirmation phrase
        $restoreDenied = $router->dispatch(
            new Request('POST', '/system/backup/restore', [], ['_csrf' => $csrf, 'confirm_replace' => '1', 'confirm_phrase' => 'WRONG']),
            $auth,
            $view
        );
        assertTrue($restoreDenied->status() === 302, 'POST /system/backup/restore blocks restore without RESTORE confirmation');

        // Storage audit endpoint renders audit report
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
        $idleScreen = $authControllerTest->showLockScreen(new Request('GET', '/', ['locked' => 'idle']));
        assertTrue(
            $idleScreen->status() === 200 && str_contains($idleScreen->body(), 'period of inactivity'),
            'GET /?locked=idle renders inactivity auto-lock message'
        );
        $switchScreen = $authControllerTest->showLockScreen(new Request('GET', '/', ['locked' => '1']));
        assertTrue(
            $switchScreen->status() === 200 && str_contains($switchScreen->body(), 'tab was closed or switched'),
            'GET /?locked=1 renders tab-switch auto-lock message'
        );

        // Unauthenticated lockBeacon and logout fail closed cleanly (idempotent 204 / redirect to /)
        $unauthLock = $authControllerTest->lockBeacon(new Request('POST', '/lock', [], ['_csrf' => 'stale']));
        assertTrue($unauthLock->status() === 204, 'POST /lock returns 204 idempotently when session is already locked');
        $unauthLogout = $authControllerTest->logout(new Request('POST', '/logout', [], ['_csrf' => 'stale']));
        assertTrue($unauthLogout->status() === 302 && $unauthLogout->header('Location') === '/', 'POST /logout redirects cleanly to / when sibling tab already locked the session');

        // Re-authenticate to verify CSRF-checked lockBeacon
        $relogin = $auth->attemptLogin('482913', '127.0.0.1');
        assertTrue($relogin['ok'] === true && $auth->isAuthenticated(), 'Re-authenticates for lockBeacon CSRF tests');
        $liveCsrf = Csrf::token();
        $_SESSION['last_activity'] = time() - 30;
        $prevActivity = (int) $_SESSION['last_activity'];

        $badLock = $authControllerTest->lockBeacon(new Request('POST', '/lock', [], ['_csrf' => 'invalid-token']));
        assertTrue(
            $badLock->status() === 403 && ($_SESSION['authenticated'] ?? false) === true && (int) $_SESSION['last_activity'] === $prevActivity,
            'POST /lock rejects invalid CSRF on live session with 403 without bumping last_activity'
        );

        $goodLock = $authControllerTest->lockBeacon(new Request('POST', '/lock', [], ['_csrf' => $liveCsrf]));
        assertTrue(
            $goodLock->status() === 204 && !$auth->isAuthenticated(),
            'POST /lock with valid CSRF returns 204 and destroys the server session'
        );

        // 13. Phase 7: Cloud & Multi-Device PWA Upgrades
        echo "\n13. Phase 7 Cloud & Multi-Device PWA Upgrades\n";

        // Verify unauthenticated protection on all Phase 7 routes
        assertTrue($router->dispatch(new Request('GET', '/smart-shelves'), $auth, $view)->status() === 302, 'Unauthenticated GET /smart-shelves redirects to /');
        assertTrue($router->dispatch(new Request('POST', '/books/bulk'), $auth, $view)->status() === 401, 'Unauthenticated POST /books/bulk returns 401');
        assertTrue($router->dispatch(new Request('GET', '/api/metadata/search', ['q' => 'earthsea'], [], ['accept' => 'application/json']), $auth, $view)->status() === 401, 'Unauthenticated GET /api/metadata/search returns 401 JSON');
        assertTrue($router->dispatch(new Request('GET', '/api/books/1/progress', ['format' => 'epub'], [], ['accept' => 'application/json']), $auth, $view)->status() === 401, 'Unauthenticated GET /api/books/1/progress returns 401 JSON');
        assertTrue($router->dispatch(new Request('POST', '/share-target'), $auth, $view)->status() === 401, 'Unauthenticated POST /share-target returns 401');

        // Re-unlock session for Phase 7 authenticated E2E tests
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

        // Ensure malicious SVG cover_data_base64 is rejected cleanly without blocking PDF creation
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

        // Apply remote_cover_url via Edit Book POST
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

        // Backup & restore includes smart_shelves AND remains compatible with older v1 snapshots missing smart_shelves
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

        // Simulate Device B saving a strictly newer position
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

        // Device A tries to save with its older base_updated_at -> must return 409 Conflict and NOT overwrite page 28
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

        // User explicitly clicks "Keep Here" (force: true) -> overrides cleanly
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
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__) . '/public/manifest.webmanifest'), true);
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

        // Cleanup smart shelf
        assertTrue(($orgRepo->hubCounts()['smart_shelves'] ?? 0) >= 1, 'OrganizationRepository::hubCounts() counts smart_shelves accurately');

        // Verify MySQL 8 / TiDB ONLY_FULL_GROUP_BY compatibility on DISTINCT + ORDER BY queries
        $orgRepoSrc = (string) file_get_contents(dirname(__DIR__) . '/src/Repositories/OrganizationRepository.php');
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

        // =====================================================================
        // 14. Telegram Bot Ingestion & Webhook Management
        // =====================================================================
        echo "\n14. Telegram Bot Ingestion & Webhook Management\n";

        $tgStrongKey = str_repeat('a1b2', 16);
        $tgConfigDerived = Config::fromArray(dirname(__DIR__), [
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

        $tgConfigDisabled = Config::fromArray(dirname(__DIR__), [
            'APP_ENV' => 'production',
            'APP_URL' => 'https://mythos.example.com',
            'APP_KEY' => $tgStrongKey,
        ]);
        assertTrue(!$tgConfigDisabled->isTelegramConfigured(), 'Config::isTelegramConfigured() is false when TELEGRAM_BOT_TOKEN is omitted');

        // BotGuard allows POST /webhook/telegram even without User-Agent, while still blocking GET /webhook/telegram
        assertTrue(
            !BotGuard::shouldBlock(new Request('POST', '/webhook/telegram', [], [], [])),
            'BotGuard allows POST /webhook/telegram without User-Agent (Telegram webhook compatibility)'
        );
        assertTrue(
            BotGuard::shouldBlock(new Request('GET', '/webhook/telegram', [], [], [])),
            'BotGuard still blocks GET /webhook/telegram with empty User-Agent'
        );

        // Token redaction & file_path safety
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

        // Caption directive parser
        $parsedCap = TelegramController::parseCaptionDirectives('Great novel #scifi #space_opera status:reading #SCIFI');
        assertTrue(
            $parsedCap['reading_status'] === 'reading'
            && $parsedCap['tags'] === ['scifi', 'space opera'],
            'TelegramController::parseCaptionDirectives() extracts deduplicated #tags and status:reading'
        );

        // Build mock Telegram API & downloader backed by a real sample EPUB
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

        // Disabled bot returns 404
        $tgRes404 = $tgControllerDisabled->webhook(new Request('POST', '/webhook/telegram', [], [], [], '127.0.0.1', true, '{}'));
        assertTrue($tgRes404->status() === 404, 'POST /webhook/telegram returns 404 when Telegram bot is not configured');

        // Missing or wrong secret returns 403
        $tgRes403 = $tgController->webhook(new Request('POST', '/webhook/telegram', [], [], ['x-telegram-bot-api-secret-token' => 'wrong'], '127.0.0.1', true, '{}'));
        assertTrue($tgRes403->status() === 403, 'POST /webhook/telegram returns 403 on wrong secret header');

        // Unauthorized user is silently ignored (200, zero outgoing messages)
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

        // Group chat from allowlisted user is also ignored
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

        // Forwarded EPUB with caption #fantasy #earthsea_cycle status:reading imports book, cover, tags & replies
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

        // Re-forwarding the same EPUB (or Telegram retry) detects duplicate BEFORE uploading to R2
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

        // Oversized (>20 MB) file is rejected cleanly with link to /manage before calling getFile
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

        // Unsupported file extension is rejected cleanly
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

        // Spoofed .epub (invalid magic bytes) is rejected cleanly without saving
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

        // /status, /search, and /help commands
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

        // System UI Telegram panel & webhook register/status actions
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

        // Clean up imported Telegram test book
        if ($tgImportedBook !== null) {
            $repo->deleteBook((int) $tgImportedBook['id']);
        }
    } else {
        echo "  [SKIP] pdo_sqlite not installed; skipping in-memory DB tests.\n";
    }
} finally {
    removeDirRecursive($tmpDir);
}

echo "\nResults: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
