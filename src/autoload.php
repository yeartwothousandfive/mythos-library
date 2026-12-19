<?php

declare(strict_types=1);

// Enforce consistent UTC across Docker, local PHP dev server, and CLI tools
date_default_timezone_set('UTC');

$composerAutoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($composerAutoload)) {
    require_once $composerAutoload;
    return;
}

// Lightweight zero-dependency PSR-4 autoloader for the Mythos\ namespace
spl_autoload_register(static function (string $class): void {
    $prefix = 'Mythos\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
