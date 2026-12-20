#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/autoload.php';

use Mythos\Config\Config;
use Mythos\Core\Database;
use Mythos\Core\Logger;
use Mythos\Core\Migrator;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

$rootDir = dirname(__DIR__);
$config = Config::load($rootDir);
Logger::registerSecrets([
    $config->appKey(),
    $config->dbPass(),
    $config->r2SecretAccessKey(),
    $config->telegramBotToken(),
    $config->telegramWebhookSecret(),
    $config->pinHash() ?? '',
]);

try {
    $pdo = Database::connect($config);
    $result = Migrator::migrate($pdo, $rootDir . '/database/migrations', static function (string $event, string $filename): void {
        match ($event) {
            'skip' => print("[skip] {$filename}\n"),
            'run' => print("[run]  {$filename} ... "),
            'ok' => print("OK\n"),
            'fail' => print("FAILED\n"),
            default => null,
        };
    });
} catch (Throwable $e) {
    fwrite(STDERR, Logger::scrub($e->getMessage()) . "\n");
    exit(1);
}

$ranCount = count($result['applied']);
echo $ranCount === 0
    ? "Database is already up to date.\n"
    : "Applied {$ranCount} migration(s) successfully.\n";
