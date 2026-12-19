<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/autoload.php';

use Mythos\Config\Config;
use Mythos\Core\App;
use Mythos\Core\Auth;
use Mythos\Core\BotGuard;
use Mythos\Core\Database;
use Mythos\Core\RateLimiter;
use Mythos\Core\Request;
use Mythos\Core\Response;
use Mythos\Core\View;
use Mythos\Storage\StorageFactory;

$rootDir = dirname(__DIR__);
$config = Config::load($rootDir);
$view = new View($rootDir . '/templates', $rootDir . '/public');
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
    $app = App::boot($config, $pdo, $auth, $storage, $view);

    $response = $app['router']->dispatch($request, $auth, $view);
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
