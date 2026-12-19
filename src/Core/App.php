<?php

declare(strict_types=1);

namespace Mythos\Core;

use Mythos\Config\Config;
use Mythos\Controllers\AnnotationController;
use Mythos\Controllers\Api\MobileApiController;
use Mythos\Controllers\Api\MobileUploadController;
use Mythos\Controllers\AuthController;
use Mythos\Controllers\BookController;
use Mythos\Controllers\LibraryController;
use Mythos\Controllers\OrganizationController;
use Mythos\Controllers\ReaderController;
use Mythos\Controllers\StatsController;
use Mythos\Controllers\SystemController;
use Mythos\Controllers\TelegramController;
use Mythos\Controllers\UploadController;
use Mythos\Repositories\AnnotationRepository;
use Mythos\Repositories\BookRepository;
use Mythos\Repositories\OrganizationRepository;
use Mythos\Repositories\ReadingRepository;
use Mythos\Repositories\SmartShelfRepository;
use Mythos\Repositories\StatsRepository;
use Mythos\Services\BackupService;
use Mythos\Services\MetadataLookupService;
use Mythos\Services\PreflightService;
use Mythos\Services\TelegramBotService;
use Mythos\Storage\StorageInterface;
use PDO;

/**
 * Single source of truth for controller wiring and route registration.
 * Shared by public/index.php and automated tests so production and test routing never drift.
 */
final class App
{
    /**
     * Builds all repositories, controllers, and registers every HTTP route on a Router.
     *
     * @param array{
     *     metadataLookup?: MetadataLookupService|null,
     *     backupService?: BackupService|null,
     *     preflightService?: PreflightService|null,
     *     telegramService?: TelegramBotService|null
     * } $overrides Optional service overrides for tests
     * @return array{
     *     router: Router,
     *     repositories: array{
     *         books: BookRepository,
     *         reading: ReadingRepository,
     *         org: OrganizationRepository,
     *         smartShelves: SmartShelfRepository,
     *         annotations: AnnotationRepository,
     *         stats: StatsRepository
     *     },
     *     controllers: array{
     *         auth: AuthController,
     *         library: LibraryController,
     *         book: BookController,
     *         upload: UploadController,
     *         reader: ReaderController,
     *         org: OrganizationController,
     *         annotation: AnnotationController,
     *         stats: StatsController,
     *         system: SystemController,
     *         telegram: TelegramController
     *     }
     * }
     */
    public static function boot(
        Config $config,
        PDO $pdo,
        Auth $auth,
        StorageInterface $storage,
        View $view,
        array $overrides = []
    ): array {
        $bookRepository = new BookRepository($pdo);
        $readingRepository = new ReadingRepository($pdo);
        $orgRepository = new OrganizationRepository($pdo);
        $smartShelfRepository = new SmartShelfRepository($pdo);
        $annotationRepository = new AnnotationRepository($pdo);
        $statsRepository = new StatsRepository($pdo);

        $telegramService = $overrides['telegramService'] ?? new TelegramBotService($config->telegramBotToken());
        $metadataLookup = $overrides['metadataLookup'] ?? null;
        $backupService = $overrides['backupService'] ?? null;
        $preflightService = $overrides['preflightService'] ?? null;
        $rateLimiter = $overrides['rateLimiter'] ?? new RateLimiter($pdo, $config->appKey());
        $auditLogger = $overrides['auditLogger'] ?? new AuditLogger($pdo, $config->appKey());
        $mobileAuth = $overrides['mobileAuth'] ?? new MobileAuth($config, $pdo, $rateLimiter, $auditLogger);

        $authController = new AuthController($config, $auth, $view, $auditLogger);
        $libraryController = new LibraryController($config, $bookRepository, $view, $readingRepository, $orgRepository, $smartShelfRepository, $pdo);
        $bookController = new BookController(
            $config,
            $bookRepository,
            $storage,
            $view,
            $readingRepository,
            $orgRepository,
            $annotationRepository,
            $statsRepository,
            $metadataLookup,
            $auditLogger,
            $rateLimiter
        );
        $uploadController = new UploadController($config, $bookRepository, $storage, $rateLimiter);
        $readerController = new ReaderController($config, $bookRepository, $readingRepository, $storage, $view, $annotationRepository);
        $orgController = new OrganizationController($config, $bookRepository, $orgRepository, $view, $readingRepository, $smartShelfRepository);
        $annotationController = new AnnotationController($config, $bookRepository, $annotationRepository, $view);
        $statsController = new StatsController($config, $bookRepository, $statsRepository, $view);
        $systemController = new SystemController($config, $pdo, $auth, $bookRepository, $storage, $view, $backupService, $preflightService, $telegramService, $auditLogger, $rateLimiter, $mobileAuth);
        $telegramController = new TelegramController($config, $bookRepository, $storage, $telegramService, $rateLimiter, $auditLogger);
        $mobileApiController = new MobileApiController(
            $config,
            $pdo,
            $mobileAuth,
            $bookRepository,
            $readingRepository,
            $orgRepository,
            $smartShelfRepository,
            $annotationRepository,
            $statsRepository,
            $storage,
            $auditLogger,
            $rateLimiter
        );
        $mobileUploadController = new MobileUploadController(
            $config,
            $pdo,
            $mobileAuth,
            $bookRepository,
            $storage,
            $rateLimiter
        );

        $router = new Router();
        $router->setAuditLogger($auditLogger);
        $router->setMobileAuth($mobileAuth);

        // Public routes (authentication, health & stateless webhook)
        // AuthController handles CSRF with custom lock-screen/beacon responses on /login, /logout, /lock
        $router->get('/', [$authController, 'showLockScreen'], requireAuth: false);
        $router->post('/login', [$authController, 'login'], requireAuth: false, requireCsrf: false);
        $router->post('/logout', [$authController, 'logout'], requireAuth: false, requireCsrf: false);
        $router->post('/lock', [$authController, 'lockBeacon'], requireAuth: false, requireCsrf: false);
        $router->get('/health', [$libraryController, 'health'], requireAuth: false);
        $router->get('/health/ready', [$libraryController, 'ready'], requireAuth: false);
        $router->post('/webhook/telegram', [$telegramController, 'webhook'], requireAuth: false, requireCsrf: false);

        // Private authenticated routes (server-enforced auth + router-enforced CSRF on POST/PUT)
        $router->post('/heartbeat', [$authController, 'heartbeat'], requireAuth: true);

        // Bookshelf
        $router->get('/library', [$libraryController, 'index'], requireAuth: true);
        $router->post('/library/preferences', [$libraryController, 'updatePreferences'], requireAuth: true);

        // Manage Books & Book Lifecycle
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
        // OS PWA Share Target fallback (no CSRF token attached by browser share sheet; read-only redirect)
        $router->post('/share-target', [$bookController, 'shareTargetFallback'], requireAuth: true, requireCsrf: false);

        // Built-in readers & format-specific progress
        $router->get('/reading', [$readerController, 'resume'], requireAuth: true);
        $router->get('/books/{id}/read', [$readerController, 'read'], requireAuth: true);
        $router->get('/books/{id}/files/{fileId}/raw', [$readerController, 'raw'], requireAuth: true);
        $router->get('/api/books/{id}/files/{fileId}/source', [$readerController, 'source'], requireAuth: true);
        $router->get('/api/books/{id}/progress', [$readerController, 'getProgress'], requireAuth: true);
        $router->post('/api/books/{id}/progress', [$readerController, 'saveProgress'], requireAuth: true);
        $router->post('/api/reader/preferences', [$readerController, 'savePreferences'], requireAuth: true);

        // Direct-to-R2 Upload API
        $router->post('/api/uploads/init', [$uploadController, 'init'], requireAuth: true);
        $router->post('/api/uploads/complete', [$uploadController, 'complete'], requireAuth: true);
        $router->post('/api/uploads/abort', [$uploadController, 'abort'], requireAuth: true);
        // Local dev upload PUT is authorized via HMAC-signed query parameters (mirrors R2 presigned PUT)
        $router->put('/api/local-storage/upload', [$uploadController, 'localUpload'], requireAuth: true, requireCsrf: false);

        // Organization: Collections, Series, Authors, Genres, Tags & Quick Search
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

        // Smart Shelves
        $router->get('/smart-shelves', [$orgController, 'smartShelves'], requireAuth: true);
        $router->post('/smart-shelves', [$orgController, 'createSmartShelf'], requireAuth: true);
        $router->get('/smart-shelves/{id}', [$orgController, 'showSmartShelf'], requireAuth: true);
        $router->post('/smart-shelves/{id}/edit', [$orgController, 'updateSmartShelf'], requireAuth: true);
        $router->post('/smart-shelves/{id}/delete', [$orgController, 'deleteSmartShelf'], requireAuth: true);

        $router->get('/api/search', [$orgController, 'quickSearch'], requireAuth: true);

        // Bookmarks, Highlights, Notes, Reading History & Statistics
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

        // Production Diagnostics, Backup/Restore & Storage Integrity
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
        $router->post('/system/mobile-tokens/{id}/revoke', [$systemController, 'revokeMobileToken'], requireAuth: true);
        $router->post('/system/mobile-tokens/revoke-all', [$systemController, 'revokeAllMobileTokens'], requireAuth: true);
        $router->post('/system/library/erase', [$systemController, 'eraseLibrary'], requireAuth: true);

        // Mobile API v1 — Stateless Bearer-authenticated JSON endpoints for native mobile clients
        $router->post('/api/v1/auth/login', [$mobileApiController, 'login'], requireAuth: false, requireCsrf: false, authMode: 'bearer');
        $router->get('/api/v1/auth/me', [$mobileApiController, 'me'], requireAuth: true, authMode: 'bearer');
        $router->post('/api/v1/auth/logout', [$mobileApiController, 'logout'], requireAuth: true, requireCsrf: false, authMode: 'bearer');
        $router->post('/api/v1/auth/revoke-all', [$mobileApiController, 'revokeAll'], requireAuth: true, requireCsrf: false, authMode: 'bearer');

        $router->get('/api/v1/sync', [$mobileApiController, 'sync'], requireAuth: true, authMode: 'bearer');
        $router->get('/api/v1/books', [$mobileApiController, 'listBooks'], requireAuth: true, authMode: 'bearer');
        $router->get('/api/v1/books/{id}', [$mobileApiController, 'showBook'], requireAuth: true, authMode: 'bearer');
        $router->patch('/api/v1/books/{id}', [$mobileApiController, 'updateBook'], requireAuth: true, requireCsrf: false, authMode: 'bearer');
        $router->delete('/api/v1/books/{id}', [$mobileApiController, 'deleteBook'], requireAuth: true, requireCsrf: false, authMode: 'bearer');
        $router->post('/api/v1/books/{id}/favorite', [$mobileApiController, 'toggleFavorite'], requireAuth: true, requireCsrf: false, authMode: 'bearer');
        $router->post('/api/v1/books/{id}/status', [$mobileApiController, 'updateStatus'], requireAuth: true, requireCsrf: false, authMode: 'bearer');
        $router->post('/api/v1/books/{id}/rating', [$mobileApiController, 'updateRating'], requireAuth: true, requireCsrf: false, authMode: 'bearer');
        $router->get('/api/v1/books/{id}/cover', [$mobileApiController, 'cover'], requireAuth: true, authMode: 'bearer');

        $router->get('/api/v1/books/{id}/files/{fileId}/source', [$mobileApiController, 'fileSource'], requireAuth: true, authMode: 'bearer');
        $router->get('/api/v1/books/{id}/files/{fileId}/raw', [$mobileApiController, 'fileRaw'], requireAuth: true, authMode: 'bearer');
        $router->get('/api/v1/books/{id}/progress', [$mobileApiController, 'getProgress'], requireAuth: true, authMode: 'bearer');
        $router->post('/api/v1/books/{id}/progress', [$mobileApiController, 'saveProgress'], requireAuth: true, requireCsrf: false, authMode: 'bearer');
        $router->get('/api/v1/reader/preferences', [$mobileApiController, 'getReaderPreferences'], requireAuth: true, authMode: 'bearer');
        $router->post('/api/v1/reader/preferences', [$mobileApiController, 'saveReaderPreferences'], requireAuth: true, requireCsrf: false, authMode: 'bearer');

        $router->get('/api/v1/annotations', [$mobileApiController, 'listAllAnnotations'], requireAuth: true, authMode: 'bearer');
        $router->get('/api/v1/books/{id}/annotations', [$mobileApiController, 'listBookAnnotations'], requireAuth: true, authMode: 'bearer');
        $router->post('/api/v1/books/{id}/bookmarks', [$mobileApiController, 'createBookmark'], requireAuth: true, requireCsrf: false, authMode: 'bearer');
        $router->patch('/api/v1/books/{id}/bookmarks/{itemId}', [$mobileApiController, 'updateBookmark'], requireAuth: true, requireCsrf: false, authMode: 'bearer');
        $router->delete('/api/v1/books/{id}/bookmarks/{itemId}', [$mobileApiController, 'deleteBookmark'], requireAuth: true, requireCsrf: false, authMode: 'bearer');
        $router->post('/api/v1/books/{id}/highlights', [$mobileApiController, 'createHighlight'], requireAuth: true, requireCsrf: false, authMode: 'bearer');
        $router->patch('/api/v1/books/{id}/highlights/{itemId}', [$mobileApiController, 'updateHighlight'], requireAuth: true, requireCsrf: false, authMode: 'bearer');
        $router->delete('/api/v1/books/{id}/highlights/{itemId}', [$mobileApiController, 'deleteHighlight'], requireAuth: true, requireCsrf: false, authMode: 'bearer');
        $router->post('/api/v1/books/{id}/notes', [$mobileApiController, 'createNote'], requireAuth: true, requireCsrf: false, authMode: 'bearer');
        $router->patch('/api/v1/books/{id}/notes/{itemId}', [$mobileApiController, 'updateNote'], requireAuth: true, requireCsrf: false, authMode: 'bearer');
        $router->delete('/api/v1/books/{id}/notes/{itemId}', [$mobileApiController, 'deleteNote'], requireAuth: true, requireCsrf: false, authMode: 'bearer');

        $router->post('/api/v1/books/{id}/sessions', [$mobileApiController, 'startSession'], requireAuth: true, requireCsrf: false, authMode: 'bearer');
        $router->patch('/api/v1/books/{id}/sessions/{sessionId}', [$mobileApiController, 'updateSession'], requireAuth: true, requireCsrf: false, authMode: 'bearer');
        $router->get('/api/v1/stats', [$mobileApiController, 'stats'], requireAuth: true, authMode: 'bearer');
        $router->get('/api/v1/history', [$mobileApiController, 'history'], requireAuth: true, authMode: 'bearer');

        $router->get('/api/v1/collections', [$mobileApiController, 'listCollections'], requireAuth: true, authMode: 'bearer');
        $router->post('/api/v1/collections', [$mobileApiController, 'createCollection'], requireAuth: true, requireCsrf: false, authMode: 'bearer');
        $router->get('/api/v1/series', [$mobileApiController, 'listSeries'], requireAuth: true, authMode: 'bearer');
        $router->get('/api/v1/authors', [$mobileApiController, 'listAuthors'], requireAuth: true, authMode: 'bearer');
        $router->get('/api/v1/smart-shelves', [$mobileApiController, 'listSmartShelves'], requireAuth: true, authMode: 'bearer');
        $router->get('/api/v1/search', [$mobileApiController, 'quickSearch'], requireAuth: true, authMode: 'bearer');

        $router->post('/api/v1/uploads/init', [$mobileUploadController, 'init'], requireAuth: true, requireCsrf: false, authMode: 'bearer');
        $router->post('/api/v1/uploads/complete', [$mobileUploadController, 'complete'], requireAuth: true, requireCsrf: false, authMode: 'bearer');
        $router->post('/api/v1/uploads/abort', [$mobileUploadController, 'abort'], requireAuth: true, requireCsrf: false, authMode: 'bearer');
        $router->put('/api/v1/local-storage/upload', [$mobileUploadController, 'localUpload'], requireAuth: true, requireCsrf: false, authMode: 'bearer');

        return [
            'router' => $router,
            'repositories' => [
                'books' => $bookRepository,
                'reading' => $readingRepository,
                'org' => $orgRepository,
                'smartShelves' => $smartShelfRepository,
                'annotations' => $annotationRepository,
                'stats' => $statsRepository,
            ],
            'controllers' => [
                'auth' => $authController,
                'library' => $libraryController,
                'book' => $bookController,
                'upload' => $uploadController,
                'reader' => $readerController,
                'org' => $orgController,
                'annotation' => $annotationController,
                'stats' => $statsController,
                'system' => $systemController,
                'telegram' => $telegramController,
                'mobileApi' => $mobileApiController,
                'mobileUpload' => $mobileUploadController,
            ],
            'mobileAuth' => $mobileAuth,
        ];
    }
}
