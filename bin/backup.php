#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/autoload.php';

use Mythos\Config\Config;
use Mythos\Core\Database;
use Mythos\Core\Logger;
use Mythos\Services\BackupService;
use Mythos\Services\FileValidator;
use Mythos\Storage\StorageFactory;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

$options = getopt('', ['output:', 'plain', 'upload-r2', 'help']);
if (isset($options['help'])) {
    echo <<<'TXT'
Mythos Library — Database Backup Snapshot Exporter

Exports all 18 user-data tables (catalog, series, authors, collections, smart shelves, files manifest,
reading progress, bookmarks, highlights, notes, reading history) with a SHA-256 integrity
digest. Excludes ephemeral sessions, lockout counters, and environment secrets.

Usage:
  php bin/backup.php [--output=/path/to/backup.json.gz] [--plain] [--upload-r2]

Options:
  --output=PATH   Write backup snapshot to PATH (default: storage/backups/mythos-backup-UTC.json.gz)
  --plain         Write uncompressed JSON instead of .json.gz
  --upload-r2     Also upload a private copy to R2 under backups/mythos-backup-UTC.json(.gz)
  --help          Show this help message

TXT;
    exit(0);
}

$plain = isset($options['plain']);
$useGzip = !$plain && function_exists('gzencode');
$uploadR2 = isset($options['upload-r2']);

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
    $storage = StorageFactory::create($config);

    $backupService = new BackupService();
    $hmacKey = $config->appKey() !== '' ? $config->appKey() : null;
    $snapshot = $backupService->exportSnapshot($pdo, [
        'app_env' => $config->appEnv(),
        'storage_backend' => $storage->backendName(),
    ], $hmacKey);

    $verify = $backupService->verifySnapshot($snapshot, $hmacKey);
    if (!$verify['ok']) {
        fwrite(STDERR, "Self-verification failed on generated snapshot:\n");
        foreach ($verify['errors'] as $err) {
            fwrite(STDERR, "  - {$err}\n");
        }
        exit(1);
    }

    $bytes = BackupService::encodeSnapshot($snapshot, $useGzip);
    $stamp = gmdate('Ymd-His');
    $ext = $useGzip ? 'json.gz' : 'json';

    $explicitOutput = isset($options['output']) && is_string($options['output']) && trim($options['output']) !== ''
        ? trim($options['output'])
        : null;

    if ($explicitOutput !== null) {
        $outputPath = $explicitOutput;
    } else {
        $defaultDir = $rootDir . '/storage/backups';
        $canUseDefault = (is_dir($defaultDir) && is_writable($defaultDir))
            || (!is_dir($defaultDir) && @mkdir($defaultDir, 0770, true));
        $baseDir = $canUseDefault ? $defaultDir : rtrim(sys_get_temp_dir(), '/');
        $outputPath = "{$baseDir}/mythos-backup-{$stamp}.{$ext}";
    }

    $dir = dirname($outputPath);
    if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
        fwrite(STDERR, "Failed to create backup directory: {$dir}\n");
        exit(1);
    }

    if (file_put_contents($outputPath, $bytes, LOCK_EX) === false) {
        fwrite(STDERR, "Failed to write backup file: {$outputPath}\n");
        exit(1);
    }
    @chmod($outputPath, 0600);

    echo "Backup exported and self-verified.\n";
    echo "  File:       {$outputPath}\n";
    echo "  Size:       " . FileValidator::formatBytes(strlen($bytes)) . "\n";
    echo "  SHA-256:    {$snapshot['integrity_sha256']}\n";
    if (!empty($snapshot['integrity_hmac'])) {
        echo "  HMAC:       signed\n";
    }
    echo "  Books:      " . ($verify['counts']['books'] ?? 0) . "\n";
    echo "  Total rows: {$verify['total_rows']}\n";
    echo "  R2 objects: {$verify['storage_objects']} (" . FileValidator::formatBytes($verify['book_files_bytes']) . ")\n";

    if ($uploadR2) {
        if (!$storage->isConfigured() || $storage->isLocal()) {
            fwrite(STDERR, "\nError: --upload-r2 requested, but Cloudflare R2 is not configured.\n");
            exit(1);
        }
        $r2Key = "backups/mythos-backup-{$stamp}.{$ext}";
        $mime = $useGzip ? 'application/gzip' : 'application/json';
        $storage->putObject($r2Key, $bytes, $mime);
        echo "  R2 copy:    {$r2Key}\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Backup error: ' . Logger::scrub($e->getMessage()) . "\n");
    exit(1);
}

exit(0);
