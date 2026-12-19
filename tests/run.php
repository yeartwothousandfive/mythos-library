#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use Mythos\Config\Config;

$rootDir = dirname(__DIR__);
$filter = $argv[1] ?? null;

$rawHash = password_hash('482913', PASSWORD_DEFAULT);
$config = Config::fromArray($rootDir, [
    'APP_ENV' => 'local',
    'APP_KEY' => str_repeat('a', 64),
    'PIN_HASH_B64' => base64_encode($rawHash),
    'SESSION_IDLE_MINUTES' => '15',
    'R2_MAX_STORAGE_BYTES' => '2097152', // 2 MB cap for quota test
    'MAX_UPLOAD_MB' => '5',
]);

$tmpDir = sys_get_temp_dir() . '/mythos_test_' . bin2hex(random_bytes(6));
mkdir($tmpDir, 0775, true);

echo "=== Mythos Library — Automated Test Suite ===\n\n";

try {
    $state = [
        'rootDir' => $rootDir,
        'tmpDir' => $tmpDir,
        'rawHash' => $rawHash,
        'config' => $config,
    ];

    $unitSuite = __DIR__ . '/suites/01_unit_core.php';
    if ($filter === null || str_contains(basename($unitSuite), $filter)) {
        $fn = require $unitSuite;
        $fn($state);
    }

    $dbSuites = glob(__DIR__ . '/suites/0[2-9]_*.php') ?: [];
    sort($dbSuites);
    $selectedDbSuites = array_values(array_filter(
        $dbSuites,
        static fn (string $file): bool => $filter === null || str_contains(basename($file), $filter)
    ));

    if ($selectedDbSuites !== []) {
        $pdo = createTestPdo($rootDir);
        if ($pdo === null) {
            echo "  [SKIP] Neither TEST_DB_DSN nor pdo_sqlite is available; skipping DB integration suites.\n";
        } else {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            echo "\n[DB Driver: {$driver}]\n";
            $state = array_merge($state, createTestContext($rootDir, $tmpDir, $config, $pdo));

            foreach ($selectedDbSuites as $suiteFile) {
                $fn = require $suiteFile;
                $fn($state);
            }
        }
    }
} finally {
    removeDirRecursive($tmpDir);
}

echo "\nResults: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
