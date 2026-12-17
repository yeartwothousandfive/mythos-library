<?php

declare(strict_types=1);

/**
 * Local PHP built-in server router:
 *   php -S 127.0.0.1:8080 -t public bin/dev-router.php
 *
 * Ensures .webmanifest, .wasm, and .mjs files are served with exact MIME types
 * matching docker/apache.conf, and routes all other paths through public/index.php.
 */

$publicDir = dirname(__DIR__) . '/public';
$uriPath = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
$candidate = realpath($publicDir . $uriPath);

if (
    $uriPath !== '/'
    && $candidate !== false
    && str_starts_with($candidate, $publicDir . DIRECTORY_SEPARATOR)
    && is_file($candidate)
) {
    // Block dotfiles just like .htaccess
    if (str_contains($uriPath, '/.')) {
        http_response_code(403);
        exit;
    }

    $ext = strtolower(pathinfo($candidate, PATHINFO_EXTENSION));
    $customMime = match ($ext) {
        'webmanifest' => 'application/manifest+json; charset=UTF-8',
        'wasm' => 'application/wasm',
        'mjs', 'js' => 'text/javascript; charset=UTF-8',
        default => null,
    };

    if ($customMime !== null) {
        header('Content-Type: ' . $customMime);
        header('Content-Length: ' . (string) filesize($candidate));
        if ($uriPath === '/sw.js') {
            header('Cache-Control: no-cache');
        }
        readfile($candidate);
        exit;
    }

    return false;
}

require $publicDir . '/index.php';
