<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/autoload.php';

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
use Mythos\Core\Database;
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
use Mythos\Services\TelegramBotService;
use Mythos\Storage\StorageFactory;

$rootDir = dirname(__DIR__);
$config = Config::load($rootDir);
$view = new View($rootDir . '/templates');
$request = Request::fromGlobals();

// Allow direct browser uploads to the configured private Cloudflare R2 endpoint origin
Response::setExtraConnectSrc($config->r2Origin());
Response::setProductionHttps($config->isProduction() && $request->isHttps());

try {
    // Minimal health check works even before database/session bootstrap (and over internal HTTP on Render)
    if (($request->method() === 'GET' || $request->method() === 'HEAD') && $request->path() === '/health') {
        Response::json(['status' => 'ok'], 200)->send();
        exit;
    }

    // Block known AI crawlers, scrapers, vulnerability scanners & exploit probes before touching the database
    if (BotGuard::shouldBlock($request)) {
        BotGuard::blockedResponse()->send();
        exit;
    }

    // Enforce HTTPS in production for all non-health requests (Render passes X-Forwarded-Proto: https)
    if ($config->isProduction() && $config->forceHttps() && !$request->isHttps()) {
        $httpsBase = preg_replace('/^http:\/\//i', 'https://', $config->appUrl());
        if (is_string($httpsBase) && str_starts_with(strtolower($httpsBase), 'https://')) {
            Response::redirect($httpsBase . $request->fullPathWithQuery(), 301)->send();
            exit;
        }
    }

    $pdo = Database::connect($config);
    $rateLimiter = new RateLimiter($pdo, $config->appKey());
    $auth = new Auth($config, $pdo, $rateLimiter);

    // Avoid creating stray browser session rows in DB for stateless Telegram webhook deliveries
    $isTelegramWebhook = $request->method() === 'POST' && $request->path() === '/webhook/telegram';
    if (!$isTelegramWebhook) {
        $auth->startSession($request->isHttps());
    }

    $storage = StorageFactory::create($config);
    $bookRepository = new BookRepository($pdo);
    $readingRepository = new ReadingRepository($pdo);
    $orgRepository = new OrganizationRepository($pdo);
    $smartShelfRepository = new SmartShelfRepository($pdo);
    $annotationRepository = new AnnotationRepository($pdo);
    $statsRepository = new StatsRepository($pdo);
    $telegramService = new TelegramBotService($config->telegramBotToken());

    $authController = new AuthController($config, $auth, $view);
    $libraryController = new LibraryController($config, $bookRepository, $view, $readingRepository, $orgRepository, $smartShelfRepository);
    $bookController = new BookController($config, $bookRepository, $storage, $view, $readingRepository, $orgRepository, $annotationRepository, $statsRepository);
    $uploadController = new UploadController($config, $bookRepository, $storage);
    $readerController = new ReaderController($config, $bookRepository, $readingRepository, $storage, $view, $annotationRepository);
    $orgController = new OrganizationController($config, $bookRepository, $orgRepository, $view, $readingRepository, $smartShelfRepository);
    $annotationController = new AnnotationController($config, $bookRepository, $annotationRepository, $view);
    $statsController = new StatsController($config, $bookRepository, $statsRepository, $view);
    $systemController = new SystemController($config, $pdo, $auth, $bookRepository, $storage, $view, null, null, $telegramService);
    $telegramController = new TelegramController($config, $bookRepository, $storage, $telegramService);

    $router = new Router();

    // Public routes (authentication & health)
    $router->get('/', [$authController, 'showLockScreen'], requireAuth: false);
    $router->post('/login', [$authController, 'login'], requireAuth: false);
    $router->post('/logout', [$authController, 'logout'], requireAuth: false);
    $router->post('/lock', [$authController, 'lockBeacon'], requireAuth: false);
    $router->get('/health', [$libraryController, 'health'], requireAuth: false);
    $router->post('/webhook/telegram', [$telegramController, 'webhook'], requireAuth: false);

    // Private authenticated routes (server-enforced)
    $router->post('/heartbeat', [$authController, 'heartbeat'], requireAuth: true);

    // Bookshelf
    $router->get('/library', [$libraryController, 'index'], requireAuth: true);
    $router->post('/library/preferences', [$libraryController, 'updatePreferences'], requireAuth: true);

    // Manage Books & Book Lifecycle (Phase 2)
    $router->get('/manage', [$bookController, 'manage'], requireAuth: true);
    $router->get('/books/upload', [$bookController, 'manage'], requireAuth: true);
    $router->get('/books/{id}', [$bookController, 'show'], requireAuth: true);
    $router->get('/books/{id}/edit', [$bookController, 'editForm'], requireAuth: true);
    $router->post('/books/{id}/edit', [$bookController, 'update'], requireAuth: true);
    $router->post('/books/{id}/delete', [$bookController, 'delete'], requireAuth: true);
    $router->post('/books/{id}/favorite', [$bookController, 'toggleFavorite'], requireAuth: true);
    $router->post('/books/{id}/status', [$bookController, 'updateStatus'], requireAuth: true);
    $router->post('/books/{id}/rating', [$bookController, 'updateRating'], requireAuth: true);
    $router->get('/books/{id}/cover', [$bookController, 'cover'], requireAuth: true);
    $router->get('/books/{id}/files/{fileId}/download', [$bookController, 'downloadFile'], requireAuth: true);
    $router->post('/books/{id}/files/{fileId}/primary', [$bookController, 'setPrimaryFile'], requireAuth: true);
    $router->post('/books/{id}/files/{fileId}/delete', [$bookController, 'deleteFile'], requireAuth: true);
    $router->post('/books/bulk', [$bookController, 'bulkAction'], requireAuth: true);
    $router->post('/api/books/bulk', [$bookController, 'bulkAction'], requireAuth: true);
    $router->get('/api/metadata/search', [$bookController, 'metadataSearch'], requireAuth: true);
    $router->get('/api/metadata/cover-preview', [$bookController, 'metadataCoverPreview'], requireAuth: true);
    $router->post('/share-target', [$bookController, 'shareTargetFallback'], requireAuth: true);

    // Built-in readers & format-specific progress (Phase 3 & Phase 7 Cross-Device Sync)
    $router->get('/reading', [$readerController, 'resume'], requireAuth: true);
    $router->get('/books/{id}/read', [$readerController, 'read'], requireAuth: true);
    $router->get('/books/{id}/files/{fileId}/raw', [$readerController, 'raw'], requireAuth: true);
    $router->get('/api/books/{id}/files/{fileId}/source', [$readerController, 'source'], requireAuth: true);
    $router->get('/api/books/{id}/progress', [$readerController, 'getProgress'], requireAuth: true);
    $router->post('/api/books/{id}/progress', [$readerController, 'saveProgress'], requireAuth: true);
    $router->post('/api/reader/preferences', [$readerController, 'savePreferences'], requireAuth: true);

    // Direct-to-R2 Upload API (Phase 2)
    $router->post('/api/uploads/init', [$uploadController, 'init'], requireAuth: true);
    $router->post('/api/uploads/complete', [$uploadController, 'complete'], requireAuth: true);
    $router->post('/api/uploads/abort', [$uploadController, 'abort'], requireAuth: true);
    $router->put('/api/local-storage/upload', [$uploadController, 'localUpload'], requireAuth: true);

    // Organization: Collections, Series, Authors, Genres, Tags & Quick Search (Phase 4)
    $router->get('/collections', [$orgController, 'collections'], requireAuth: true);
    $router->post('/collections', [$orgController, 'createCollection'], requireAuth: true);
    $router->get('/collections/{id}', [$orgController, 'showCollection'], requireAuth: true);
    $router->post('/collections/{id}/edit', [$orgController, 'updateCollection'], requireAuth: true);
    $router->post('/collections/{id}/delete', [$orgController, 'deleteCollection'], requireAuth: true);
    $router->post('/collections/{id}/books', [$orgController, 'addBookToCollection'], requireAuth: true);
    $router->post('/collections/{id}/books/{bookId}/remove', [$orgController, 'removeBookFromCollection'], requireAuth: true);
    $router->post('/books/{id}/collections', [$orgController, 'updateBookCollections'], requireAuth: true);

    $router->get('/series', [$orgController, 'series'], requireAuth: true);
    $router->get('/series/{id}', [$orgController, 'showSeries'], requireAuth: true);
    $router->post('/series/{id}/edit', [$orgController, 'updateSeries'], requireAuth: true);
    $router->post('/series/{id}/delete', [$orgController, 'deleteSeries'], requireAuth: true);

    $router->get('/authors', [$orgController, 'authors'], requireAuth: true);
    $router->get('/authors/{id}', [$orgController, 'showAuthor'], requireAuth: true);
    $router->post('/authors/{id}/edit', [$orgController, 'updateAuthor'], requireAuth: true);
    $router->post('/authors/{id}/delete', [$orgController, 'deleteAuthor'], requireAuth: true);

    $router->get('/genres', [$orgController, 'genres'], requireAuth: true);
    $router->post('/genres/{id}/edit', [$orgController, 'updateGenre'], requireAuth: true);
    $router->post('/genres/{id}/delete', [$orgController, 'deleteGenre'], requireAuth: true);

    $router->get('/tags', [$orgController, 'tags'], requireAuth: true);
    $router->post('/tags/{id}/edit', [$orgController, 'updateTag'], requireAuth: true);
    $router->post('/tags/{id}/delete', [$orgController, 'deleteTag'], requireAuth: true);

    // Smart Shelves (Dynamic Rule-Based Collections — Phase 7)
    $router->get('/smart-shelves', [$orgController, 'smartShelves'], requireAuth: true);
    $router->post('/smart-shelves', [$orgController, 'createSmartShelf'], requireAuth: true);
    $router->get('/smart-shelves/{id}', [$orgController, 'showSmartShelf'], requireAuth: true);
    $router->post('/smart-shelves/{id}/edit', [$orgController, 'updateSmartShelf'], requireAuth: true);
    $router->post('/smart-shelves/{id}/delete', [$orgController, 'deleteSmartShelf'], requireAuth: true);

    $router->get('/api/search', [$orgController, 'quickSearch'], requireAuth: true);

    // Bookmarks, Highlights, Notes, Reading History & Statistics (Phase 5)
    $router->get('/annotations', [$annotationController, 'index'], requireAuth: true);
    $router->get('/books/{id}/annotations/export', [$annotationController, 'exportMarkdown'], requireAuth: true);
    $router->get('/api/books/{id}/annotations', [$annotationController, 'listForBook'], requireAuth: true);
    $router->post('/api/books/{id}/bookmarks', [$annotationController, 'createBookmark'], requireAuth: true);
    $router->post('/api/books/{id}/bookmarks/{itemId}/update', [$annotationController, 'updateBookmark'], requireAuth: true);
    $router->post('/api/books/{id}/bookmarks/{itemId}/delete', [$annotationController, 'deleteBookmark'], requireAuth: true);
    $router->post('/api/books/{id}/highlights', [$annotationController, 'createHighlight'], requireAuth: true);
    $router->post('/api/books/{id}/highlights/{itemId}/update', [$annotationController, 'updateHighlight'], requireAuth: true);
    $router->post('/api/books/{id}/highlights/{itemId}/delete', [$annotationController, 'deleteHighlight'], requireAuth: true);
    $router->post('/api/books/{id}/notes', [$annotationController, 'createNote'], requireAuth: true);
    $router->post('/api/books/{id}/notes/{itemId}/update', [$annotationController, 'updateNote'], requireAuth: true);
    $router->post('/api/books/{id}/notes/{itemId}/delete', [$annotationController, 'deleteNote'], requireAuth: true);

    $router->get('/stats', [$statsController, 'stats'], requireAuth: true);
    $router->get('/history', [$statsController, 'history'], requireAuth: true);
    $router->post('/history/{id}/delete', [$statsController, 'deleteHistory'], requireAuth: true);
    $router->post('/api/books/{id}/sessions', [$statsController, 'startSession'], requireAuth: true);
    $router->post('/api/books/{id}/sessions/{sessionId}', [$statsController, 'updateSession'], requireAuth: true);

    // Production Diagnostics, Backup/Restore & Storage Integrity (Phase 6)
    $router->get('/system', [$systemController, 'index'], requireAuth: true);
    $router->get('/system/backup/download', [$systemController, 'downloadBackup'], requireAuth: true);
    $router->post('/system/backup/verify', [$systemController, 'verifyBackup'], requireAuth: true);
    $router->post('/system/backup/restore', [$systemController, 'restoreBackup'], requireAuth: true);
    $router->post('/system/storage/audit', [$systemController, 'auditStorage'], requireAuth: true);
    $router->post('/system/storage/prune', [$systemController, 'pruneOrphans'], requireAuth: true);
    $router->post('/system/sessions/prune', [$systemController, 'pruneSessions'], requireAuth: true);
    $router->post('/system/telegram/status', [$systemController, 'telegramStatus'], requireAuth: true);
    $router->post('/system/telegram/register', [$systemController, 'telegramRegisterWebhook'], requireAuth: true);
    $router->post('/system/telegram/remove', [$systemController, 'telegramRemoveWebhook'], requireAuth: true);

    $response = $router->dispatch($request, $auth, $view);
    $response->send();
} catch (Throwable $e) {
    // Never log PINs, session IDs, or sensitive secrets — log only error class/message/file/line
    error_log(sprintf(
        '[Mythos Error] %s: %s in %s:%d',
        get_class($e),
        $e->getMessage(),
        $e->getFile(),
        $e->getLine()
    ));

    if ($request->expectsJson()) {
        Response::json(['error' => 'An internal server error occurred.'], 500)->send();
        exit;
    }

    try {
        $html = $view->render('errors/500', [
            'pageTitle' => 'Something Went Wrong — Mythos Library',
            'debugMessage' => !$config->isProduction() ? $e->getMessage() : null,
        ], 'layouts/auth');
        Response::html($html, 500)->send();
    } catch (Throwable) {
        Response::html('<h1>500 Internal Server Error</h1><p>Please try again shortly.</p>', 500)->send();
    }
}
