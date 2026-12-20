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

$options = getopt('', ['file:', 'verify-only', 'dry-run', 'apply', 'yes', 'verify-storage', 'help']);
if (isset($options['help']) || empty($options['file']) || !is_string($options['file'])) {
    echo <<<'TXT'
Mythos Library — Backup Verification & Atomic Restore Tool

Usage:
  Verify only (no DB connection required):
    php bin/restore.php --file=backup.json.gz --verify-only

  Dry-run against configured DB (non-destructive):
    php bin/restore.php --file=backup.json.gz --dry-run

  Apply atomic restore to configured DB:
    php bin/restore.php --file=backup.json.gz --apply --yes [--verify-storage]

Options:
  --file=PATH       Path to .json or .json.gz snapshot file (required)
  --verify-only     Check SHA-256 digest, schema & referential integrity without touching DB
  --dry-run         Validate snapshot and verify DB connection without writing
  --apply           Perform full atomic restore (replaces all 18 user-data tables)
  --yes             Required safety flag alongside --apply
  --verify-storage  After restore, audit R2/storage to confirm all book files & covers exist
  --help            Show this help message

TXT;
    exit(isset($options['help']) ? 0 : 1);
}

$filePath = trim($options['file']);
if (!is_file($filePath) || !is_readable($filePath)) {
    fwrite(STDERR, "Error: Backup file not found or unreadable: {$filePath}\n");
    exit(1);
}

$raw = file_get_contents($filePath);
if (!is_string($raw)) {
    fwrite(STDERR, "Error: Could not read backup file.\n");
    exit(1);
}

$backupService = new BackupService();

try {
    $snapshot = BackupService::decodeSnapshot($raw);
} catch (Throwable $e) {
    fwrite(STDERR, "Error decoding backup: {$e->getMessage()}\n");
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

$hmacKey = $config->appKey() !== '' ? $config->appKey() : null;
$verify = $backupService->verifySnapshot($snapshot, $hmacKey);
echo "=== Mythos Library — Backup Verification ===\n";
echo "  File:       {$filePath}\n";
echo "  Format:     {$verify['format']}\n";
echo "  Exported:   {$verify['exported_at']}\n";
echo "  SHA-256:    " . ($verify['digest_valid'] ? 'VALID' : 'INVALID') . "\n";
echo "  Books:      " . ($verify['counts']['books'] ?? 0) . "\n";
echo "  Total rows: {$verify['total_rows']}\n";
echo "  R2 objects: {$verify['storage_objects']} (" . FileValidator::formatBytes($verify['book_files_bytes']) . ")\n";

foreach ($verify['warnings'] as $warn) {
    echo "  [WARN] {$warn}\n";
}

if (!$verify['ok']) {
    echo "\nVerification FAILED:\n";
    foreach ($verify['errors'] as $err) {
        fwrite(STDERR, "  [FAIL] {$err}\n");
    }
    exit(1);
}

echo "\nVerification PASSED.\n";

$verifyOnly = isset($options['verify-only']);
$apply = isset($options['apply']);
$dryRun = isset($options['dry-run']) || (!$apply && !$verifyOnly);

if ($verifyOnly) {
    exit(0);
}

try {
    $pdo = Database::connect($config);

    if ($apply) {
        if (!isset($options['yes'])) {
            fwrite(STDERR, "\nRefusing to overwrite database without --yes confirmation flag.\n");
            fwrite(STDERR, "Run with --apply --yes to perform the atomic restore.\n");
            exit(1);
        }

        echo "\nRestoring snapshot atomically into {$config->dbName()}...\n";
        $result = $backupService->restoreSnapshot($pdo, $snapshot, false);
        if (!$result['ok']) {
            fwrite(STDERR, "Restore verification failed:\n");
            foreach ($result['errors'] as $err) {
                fwrite(STDERR, "  - {$err}\n");
            }
            exit(1);
        }

        echo "Restore COMPLETED and post-restore row counts verified ({$result['total_rows']} total rows).\n";

        if (isset($options['verify-storage'])) {
            $storage = StorageFactory::create($config);
            $audit = $backupService->auditStorage($pdo, $storage);
            echo "\nStorage Verification ({$audit['backend']}):\n";
            echo "  Referenced: {$audit['db_referenced_count']} | Matched: {$audit['matched_count']} | Missing: " . count($audit['missing_in_storage']) . "\n";
            if (!$audit['ok']) {
                fwrite(STDERR, "Warning: Some book files or covers are missing from storage. Restore your R2 backup via rclone.\n");
                exit(2);
            }
        }
        exit(0);
    }

    // Dry-run mode
    $dry = $backupService->restoreSnapshot($pdo, $snapshot, true);
    echo "\nDry-run OK (database connection verified, {$dry['total_rows']} rows ready to restore, no changes written).\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Restore error: ' . Logger::scrub($e->getMessage()) . "\n");
    exit(1);
}
