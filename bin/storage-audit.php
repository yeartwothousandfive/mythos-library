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

$options = getopt('', ['prune-orphans', 'min-age:', 'json', 'help']);
if (isset($options['help'])) {
    echo <<<'TXT'
Mythos Library — Storage Integrity Audit & Orphan Cleanup

Compares every `book_files.storage_key` and `books.cover_storage_key` in the database
against live objects under `books/` and `covers/` in Cloudflare R2 (or local dev storage).

Usage:
  php bin/storage-audit.php [--prune-orphans] [--min-age=3600] [--json]

Options:
  --prune-orphans   Delete unreferenced objects older than --min-age seconds
  --min-age=SECS    Minimum age in seconds before pruning an orphan (default: 3600)
  --json            Output machine-readable JSON
  --help            Show this help message

Exit codes:
  0  All DB-referenced objects exist in storage
  1  One or more DB-referenced objects are missing from storage

TXT;
    exit(0);
}

$prune = isset($options['prune-orphans']);
$minAge = isset($options['min-age']) ? max(0, (int) $options['min-age']) : 3600;
$asJson = isset($options['json']);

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

    if (!$storage->isConfigured()) {
        fwrite(STDERR, "Error: Storage backend is not configured.\n");
        exit(1);
    }

    $backupService = new BackupService();
    $pruneResult = null;

    if ($prune) {
        // pruneOrphanedObjects() runs its own internal audit before deleting, so only audit once afterward
        $pruneResult = $backupService->pruneOrphanedObjects($pdo, $storage, $minAge);
    }
    $audit = $backupService->auditStorage($pdo, $storage);
} catch (Throwable $e) {
    fwrite(STDERR, 'Storage audit error: ' . Logger::scrub($e->getMessage()) . "\n");
    exit(1);
}

if ($asJson) {
    echo json_encode(['audit' => $audit, 'prune' => $pruneResult], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit($audit['ok'] ? 0 : 1);
}

echo "=== Mythos Library — Storage Integrity Audit ===\n";
echo "  Backend:            {$audit['backend']}\n";
echo "  DB references:      {$audit['db_referenced_count']}\n";
echo "  Matched in storage: {$audit['matched_count']}\n";
echo "  Missing in storage: " . count($audit['missing_in_storage']) . "\n";
echo "  Orphaned objects:   " . count($audit['orphaned_in_storage']) . ' (' . FileValidator::formatBytes($audit['orphaned_bytes']) . ")\n";
echo "  Total storage used: " . FileValidator::formatBytes($audit['storage_total_bytes']) . "\n";

if ($audit['missing_in_storage'] !== []) {
    echo "\nMissing objects (present in DB, absent in storage):\n";
    foreach ($audit['missing_in_storage'] as $m) {
        echo "  - [{$m['type']}] Book #{$m['book_id']} \"{$m['title']}\" -> {$m['key']}\n";
    }
}

if ($audit['orphaned_in_storage'] !== []) {
    echo "\nOrphaned objects (present in storage, unreferenced in DB):\n";
    foreach ($audit['orphaned_in_storage'] as $o) {
        echo "  - {$o['key']} (" . FileValidator::formatBytes($o['size']) . ")\n";
    }
}

if ($pruneResult !== null) {
    echo "\nOrphan Cleanup:\n";
    echo "  Deleted:        {$pruneResult['deleted_count']} (" . FileValidator::formatBytes($pruneResult['reclaimed_bytes']) . ")\n";
    echo "  Skipped recent: {$pruneResult['skipped_recent_count']} (< {$minAge}s old)\n";
}

exit($audit['ok'] ? 0 : 1);
