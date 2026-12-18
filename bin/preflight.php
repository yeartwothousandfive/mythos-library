#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/autoload.php';

use Mythos\Config\Config;
use Mythos\Core\Database;
use Mythos\Services\PreflightService;
use Mythos\Storage\StorageFactory;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

$options = getopt('', ['live-r2', 'json', 'help']);
if (isset($options['help'])) {
    echo <<<'TXT'
Mythos Library — Production Readiness Preflight Check

Usage:
  php bin/preflight.php [--live-r2] [--json]

Options:
  --live-r2   Also verify live Cloudflare R2 API connectivity (ListObjectsV2)
  --json      Output machine-readable JSON report
  --help      Show this help message

Exit codes:
  0  All critical checks passed (warnings allowed)
  1  One or more critical production checks failed

TXT;
    exit(0);
}

$liveR2 = isset($options['live-r2']);
$asJson = isset($options['json']);

$rootDir = dirname(__DIR__);
$config = Config::load($rootDir);

$pdo = null;
$dbError = null;
try {
    $pdo = Database::connect($config);
} catch (Throwable $e) {
    $dbError = $e->getMessage();
}

$storage = StorageFactory::create($config);
$preflight = new PreflightService();
$report = $preflight->run($config, $pdo, $storage, false, $liveR2);

if ($dbError !== null) {
    foreach ($report['checks'] as &$chk) {
        if ($chk['id'] === 'database') {
            $chk['detail'] .= ' (' . $dbError . ')';
        }
    }
    unset($chk);
}

if ($asJson) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit($report['failed'] > 0 ? 1 : 0);
}

echo "=== Mythos Library — Production Preflight Check ===\n";
echo "Environment: {$report['summary']['app_env']} | URL: {$report['summary']['app_url']}\n\n";

foreach ($report['checks'] as $check) {
    $tag = match ($check['status']) {
        'pass' => '[PASS]',
        'warn' => '[WARN]',
        default => '[FAIL]',
    };
    echo sprintf("  %-6s %s\n         %s\n", $tag, $check['label'], $check['detail']);
}

echo "\nSummary: {$report['passed']} passed, {$report['warnings']} warning(s), {$report['failed']} failed.\n";

if ($report['failed'] > 0) {
    echo "Status: NOT READY — resolve the [FAIL] items above before serving production traffic.\n";
    exit(1);
}

echo $report['warnings'] > 0
    ? "Status: READY WITH NOTICES — review warnings above.\n"
    : "Status: PRODUCTION READY.\n";
exit(0);
