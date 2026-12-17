<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/autoload.php';

use Mythos\Config\Config;
use Mythos\Controllers\AuthController;
use Mythos\Controllers\BookController;
use Mythos\Controllers\LibraryController;
use Mythos\Controllers\UploadController;
use Mythos\Core\Auth;
use Mythos\Core\Database;
use Mythos\Core\RateLimiter;
use Mythos\Core\Request;
use Mythos\Core\Response;
use Mythos\Core\Router;
use Mythos\Core\View;
use Mythos\Repositories\BookRepository;
use Mythos\Storage\StorageFactory;

$rootDir = dirname(__DIR__);
$config = Config::load($rootDir);
$view = new View($rootDir . '/templates');
$request = Request::fromGlobals();

// Allow direct browser uploads to the configured private Cloudflare R2 endpoint origin
Response::setExtraConnectSrc($config->r2Origin());

try {
    // Minimal health check works even before database/session bootstrap
    if ($request->method() === 'GET' && $request->path() === '/health') {
        Response::json(['status' => 'ok'], 200)->send();
        exit;
    }

    $pdo = Database::connect($config);
    $rateLimiter = new RateLimiter($pdo, $config->appKey());
    $auth = new Auth($config, $pdo, $rateLimiter);
    $auth->startSession($request->isHttps());

    $storage = StorageFactory::create($config);
    $bookRepository = new BookRepository($pdo);

    $authController = new AuthController($config, $auth, $view);
    $libraryController = new LibraryController($config, $bookRepository, $view);
    $bookController = new BookController($config, $bookRepository, $storage, $view);
    $uploadController = new UploadController($config, $bookRepository, $storage);

    $router = new Router();

    // Public routes (authentication & health)
    $router->get('/', [$authController, 'showLockScreen'], requireAuth: false);
    $router->post('/login', [$authController, 'login'], requireAuth: false);
    $router->post('/lock', [$authController, 'lockBeacon'], requireAuth: false);
    $router->get('/health', [$libraryController, 'health'], requireAuth: false);

    // Private authenticated routes (server-enforced)
    $router->post('/logout', [$authController, 'logout'], requireAuth: true);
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
    $router->get('/books/{id}/cover', [$bookController, 'cover'], requireAuth: true);
    $router->get('/books/{id}/files/{fileId}/download', [$bookController, 'downloadFile'], requireAuth: true);
    $router->post('/books/{id}/files/{fileId}/primary', [$bookController, 'setPrimaryFile'], requireAuth: true);
    $router->post('/books/{id}/files/{fileId}/delete', [$bookController, 'deleteFile'], requireAuth: true);

    // Direct-to-R2 Upload API (Phase 2)
    $router->post('/api/uploads/init', [$uploadController, 'init'], requireAuth: true);
    $router->post('/api/uploads/complete', [$uploadController, 'complete'], requireAuth: true);
    $router->post('/api/uploads/abort', [$uploadController, 'abort'], requireAuth: true);
    $router->put('/api/local-storage/upload', [$uploadController, 'localUpload'], requireAuth: true);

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
