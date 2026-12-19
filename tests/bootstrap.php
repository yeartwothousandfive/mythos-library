<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/autoload.php';

use Mythos\Config\Config;
use Mythos\Core\App;
use Mythos\Core\Auth;
use Mythos\Core\Migrator;
use Mythos\Core\RateLimiter;
use Mythos\Core\View;
use Mythos\Services\BackupService;
use Mythos\Services\MetadataLookupService;
use Mythos\Services\PreflightService;
use Mythos\Storage\LocalStorage;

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

function setTestForeignKeyChecks(PDO $pdo, bool $enabled): void
{
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        $pdo->exec('PRAGMA foreign_keys = ' . ($enabled ? 'ON' : 'OFF'));
    } else {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = ' . ($enabled ? '1' : '0'));
    }
}

/**
 * Creates a clean test database:
 * - If TEST_DB_DSN is set (e.g., MySQL 8 in GitHub Actions CI), connects to MySQL,
 *   enforces STRICT_TRANS_TABLES + ONLY_FULL_GROUP_BY + UTC, and applies real SQL migrations.
 * - Otherwise uses fast in-memory SQLite (when pdo_sqlite is available).
 */
function createTestPdo(string $rootDir): ?PDO
{
    $dsn = getenv('TEST_DB_DSN');
    if (is_string($dsn) && trim($dsn) !== '') {
        $user = (string) (getenv('TEST_DB_USER') ?: 'root');
        $pass = (string) (getenv('TEST_DB_PASS') ?: '');
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
        $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION,ONLY_FULL_GROUP_BY'");
        Migrator::migrate($pdo, $rootDir . '/database/migrations');
        return $pdo;
    }

    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return null;
    }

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
    $pdo->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, event_type TEXT NOT NULL, outcome TEXT NOT NULL DEFAULT "ok", ip_hash TEXT NULL, request_id TEXT NULL, target TEXT NULL, details_json TEXT NULL)');
    $pdo->exec('CREATE TABLE rate_limits (bucket_key TEXT PRIMARY KEY, window_started_at INTEGER NOT NULL, hit_count INTEGER NOT NULL DEFAULT 1, expires_at INTEGER NOT NULL)');
    $pdo->exec('CREATE TABLE api_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, token_hash TEXT NOT NULL UNIQUE, device_name TEXT NOT NULL, device_platform TEXT NOT NULL DEFAULT "android", app_version TEXT NULL, last_used_at TEXT NULL, expires_at TEXT NOT NULL, revoked_at TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
    $pdo->exec('CREATE TABLE pending_uploads (upload_id TEXT PRIMARY KEY, token_id INTEGER NULL, storage_key TEXT NOT NULL, format TEXT NOT NULL, mime_type TEXT NOT NULL, original_filename TEXT NOT NULL, declared_size INTEGER NOT NULL, book_id INTEGER NULL, expires_at INTEGER NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');

    return $pdo;
}

function createMockMetadataLookup(): MetadataLookupService
{
    $mockCoverPng = str_repeat(samplePngBytes(), 4); // > 200 bytes valid PNG payload
    return new MetadataLookupService(static function (string $url, int $maxBytes) use ($mockCoverPng): array {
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
}

/**
 * Boots the full Mythos application via Mythos\Core\App (exact same router as public/index.php).
 *
 * @return array<string, mixed>
 */
function createTestContext(string $rootDir, string $tmpDir, Config $config, PDO $pdo): array
{
    $_SESSION = [];
    $limiter = new RateLimiter($pdo, $config->appKey());
    $auth = new Auth($config, $pdo, $limiter);
    $view = new View($rootDir . '/templates', $rootDir . '/public');
    $storage = new LocalStorage($tmpDir . '/storage', $config->appKey());
    $mockMetadataLookup = createMockMetadataLookup();
    $backupService = new BackupService();
    $preflightService = new PreflightService();

    $app = App::boot($config, $pdo, $auth, $storage, $view, [
        'metadataLookup' => $mockMetadataLookup,
        'backupService' => $backupService,
        'preflightService' => $preflightService,
    ]);

    return [
        'rootDir' => $rootDir,
        'tmpDir' => $tmpDir,
        'config' => $config,
        'pdo' => $pdo,
        'limiter' => $limiter,
        'auth' => $auth,
        'view' => $view,
        'storage' => $storage,
        'router' => $app['router'],
        'repo' => $app['repositories']['books'],
        'readingRepo' => $app['repositories']['reading'],
        'orgRepo' => $app['repositories']['org'],
        'smartShelfRepo' => $app['repositories']['smartShelves'],
        'annRepo' => $app['repositories']['annotations'],
        'statsRepo' => $app['repositories']['stats'],
        'controllers' => $app['controllers'],
        'mockMetadataLookup' => $mockMetadataLookup,
        'backupService' => $backupService,
        'preflightService' => $preflightService,
    ];
}
