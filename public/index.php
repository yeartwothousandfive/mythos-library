<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/autoload.php';

use Mythos\Config\Config;
use Mythos\Core\App;
use Mythos\Core\AuditLogger;
use Mythos\Core\Auth;
use Mythos\Core\BotGuard;
use Mythos\Core\Database;
use Mythos\Core\Logger;
use Mythos\Core\RateLimiter;
use Mythos\Core\Request;
use Mythos\Core\Response;
use Mythos\Core\View;
use Mythos\Storage\StorageFactory;

$rootDir = dirname(__DIR__);
$config = Config::load($rootDir);

// Register runtime secrets for automatic log scrubbing before any error can be logged
Logger::registerSecrets([
    $config->appKey(),
    $config->dbPass(),
    $config->r2SecretAccessKey(),
    $config->telegramBotToken(),
    $config->telegramWebhookSecret(),
    $config->pinHash() ?? '',
]);

$view = new View($rootDir . '/templates', $rootDir . '/public');
$request = Request::fromGlobals($config->trustedProxies(), $config->trustCloudflareHeaders());
Logger::initRequestId($request->header('x-request-id'));

// Allow direct browser uploads to the configured private Cloudflare R2 endpoint origin
Response::setExtraConnectSrc($config->r2Origin());
Response::setProductionHttps($config->isProduction() && $request->isHttps());

// Capture uncatchable PHP fatals (OOM, max_execution_time) with structured logging and clean 500 output
register_shutdown_function(static function () use ($request): void {
    $err = error_get_last();
    if (!is_array($err) || !in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        return;
    }

    Logger::error('http.fatal', (string) ($err['message'] ?? 'Fatal PHP error'), [
        'file' => basename((string) ($err['file'] ?? '')),
        'line' => (int) ($err['line'] ?? 0),
        'path' => $request->path(),
    ]);

    if (!headers_sent()) {
        if ($request->expectsJson()) {
            Response::json(['error' => 'An internal server error occurred.', 'request_id' => Logger::requestId()], 500)->send();
        } else {
            Response::html('<h1>500 Internal Server Error</h1><p>Please try again shortly.</p>', 500)->send();
        }
    }
});

try {
    // Minimal liveness check works even before database/session bootstrap (and over internal HTTP on Render)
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
    $isLocalReadyProbe = $request->path() === '/health/ready' && in_array($request->clientIp(), ['127.0.0.1', '::1'], true);
    if ($config->isProduction() && $config->forceHttps() && !$request->isHttps() && !$isLocalReadyProbe && $config->isConfiguredPublicAppUrl()) {
        $httpsBase = preg_replace('/^http:\/\//i', 'https://', $config->appUrl());
        if (is_string($httpsBase) && str_starts_with(strtolower($httpsBase), 'https://')) {
            Response::redirect($httpsBase . $request->fullPathWithQuery(), 301)->send();
            exit;
        }
    }

    // Fail closed in production if critical security configuration (APP_KEY or PIN_HASH_B64) is missing/weak
    if ($config->isProduction() && (!$config->isStrongAppKey() || $config->pinHash() === null)) {
        Logger::error('config.invalid_production', 'Missing or weak APP_KEY or PIN_HASH_B64 in production');
        if ($request->expectsJson() || $request->path() === '/health/ready') {
            Response::json(['status' => 'degraded', 'error' => 'Service temporarily unavailable.'], 503)->send();
        } else {
            Response::html(
                '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Service Unavailable</title></head>'
                . '<body><h1>503 Service Unavailable</h1><p>This library is temporarily offline for configuration maintenance.</p></body></html>',
                503
            )->send();
        }
        exit;
    }

    // Pre-verify Telegram webhook secret BEFORE touching the database so unauthenticated floods cannot hit TiDB
    $isTelegramWebhook = $request->method() === 'POST' && $request->path() === '/webhook/telegram';
    if ($isTelegramWebhook) {
        if (!$config->isTelegramConfigured()) {
            Response::json(['error' => 'Not found.'], 404)->send();
            exit;
        }
        $providedSecret = trim((string) ($request->header('x-telegram-bot-api-secret-token', '') ?? ''));
        if ($providedSecret === '' || !hash_equals($config->telegramWebhookSecret(), $providedSecret)) {
            Logger::warning('telegram.invalid_secret', 'Rejected webhook request with invalid secret header');
            Response::json(['error' => 'Forbidden.'], 403)->send();
            exit;
        }
    }

    $pdo = Database::connect($config);
    $rateLimiter = new RateLimiter($pdo, $config->appKey());
    $audit = new AuditLogger($pdo, $config->appKey());
    $auth = new Auth($config, $pdo, $rateLimiter, $audit);

    // Avoid creating stray browser session rows in DB for stateless Mobile API v1, Telegram webhook & readiness checks
    $isStateless = $isTelegramWebhook
        || str_starts_with($request->path(), '/api/v1/')
        || (in_array($request->method(), ['GET', 'HEAD'], true) && $request->path() === '/health/ready');
    if (!$isStateless) {
        $auth->startSession($request->isHttps());
    }

    $storage = StorageFactory::create($config);
    $app = App::boot($config, $pdo, $auth, $storage, $view, [
        'rateLimiter' => $rateLimiter,
        'auditLogger' => $audit,
    ]);

    $response = $app['router']->dispatch($request, $auth, $view);
    $response->send();
} catch (Throwable $e) {
    // Never log PINs, session IDs, or sensitive secrets — Logger::scrub() strips secrets automatically
    Logger::error('http.unhandled_exception', $e->getMessage(), [
        'class' => get_class($e),
        'file' => basename($e->getFile()),
        'line' => $e->getLine(),
        'method' => $request->method(),
        'path' => $request->path(),
    ]);

    if ($request->expectsJson()) {
        Response::json([
            'error' => 'An internal server error occurred.',
            'request_id' => Logger::requestId(),
        ], 500)->send();
        exit;
    }

    try {
        $html = $view->render('errors/500', [
            'pageTitle' => 'Something Went Wrong — Mythos Library',
            'debugMessage' => !$config->isProduction() ? Logger::scrub($e->getMessage()) : null,
            'requestId' => Logger::requestId(),
        ], 'layouts/auth');
        Response::html($html, 500)->send();
    } catch (Throwable) {
        Response::html('<h1>500 Internal Server Error</h1><p>Please try again shortly.</p>', 500)->send();
    }
}
