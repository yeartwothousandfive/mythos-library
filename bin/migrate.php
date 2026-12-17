#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/autoload.php';

use Mythos\Config\Config;
use Mythos\Core\Database;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

$rootDir = dirname(__DIR__);
$config = Config::load($rootDir);
$pdo = Database::connect($config);

$pdo->exec(
    'CREATE TABLE IF NOT EXISTS `schema_migrations` (
        `filename` VARCHAR(255) NOT NULL,
        `applied_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`filename`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
);

$appliedStmt = $pdo->query('SELECT `filename` FROM `schema_migrations`');
$applied = array_flip($appliedStmt->fetchAll(PDO::FETCH_COLUMN));

$migrationFiles = glob($rootDir . '/database/migrations/*.sql');
if ($migrationFiles === false) {
    fwrite(STDERR, "Could not scan database/migrations directory.\n");
    exit(1);
}
sort($migrationFiles);

$ranCount = 0;

foreach ($migrationFiles as $filePath) {
    $filename = basename($filePath);
    if (isset($applied[$filename])) {
        echo "[skip] {$filename}\n";
        continue;
    }

    $sql = file_get_contents($filePath);
    if ($sql === false) {
        fwrite(STDERR, "Failed to read migration: {$filename}\n");
        exit(1);
    }

    echo "[run]  {$filename} ... ";

    // Strip full-line SQL comments and split statements cleanly on semicolons
    $lines = preg_split('/\R/', $sql) ?: [];
    $cleanLines = [];
    foreach ($lines as $line) {
        if (preg_match('/^\s*--/', $line)) {
            continue;
        }
        $cleanLines[] = $line;
    }
    $cleanSql = implode("\n", $cleanLines);
    $statements = array_filter(
        array_map('trim', explode(";\n", $cleanSql)),
        static fn (string $stmt): bool => $stmt !== ''
    );

    try {
        foreach ($statements as $statement) {
            $statement = rtrim($statement, "; \t\n\r");
            if ($statement !== '') {
                $pdo->exec($statement);
            }
        }

        $record = $pdo->prepare('INSERT INTO `schema_migrations` (`filename`) VALUES (:filename)');
        $record->execute(['filename' => $filename]);
        echo "OK\n";
        $ranCount++;
    } catch (Throwable $e) {
        echo "FAILED\n";
        fwrite(STDERR, "Error in {$filename}: {$e->getMessage()}\n");
        exit(1);
    }
}

echo $ranCount === 0
    ? "Database is already up to date.\n"
    : "Applied {$ranCount} migration(s) successfully.\n";
