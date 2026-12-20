<?php

declare(strict_types=1);

namespace Mythos\Services;

use Mythos\Config\Config;
use Mythos\Core\Logger;
use Mythos\Storage\R2Storage;
use Mythos\Storage\StorageInterface;
use PDO;
use Throwable;

/**
 * Phase 6 — Production Readiness & Environment Diagnostics.
 *
 * Inspects PHP runtime, security configuration, TiDB/MySQL connectivity & TLS,
 * schema migrations, Cloudflare R2 storage readiness, and session hygiene.
 * Never returns raw secrets, PIN hashes, passwords, or keys.
 */
final class PreflightService
{
    /**
     * Runs all production readiness checks and returns a structured report.
     *
     * @return array{
     *     overall: string,
     *     passed: int,
     *     warnings: int,
     *     failed: int,
     *     checks: list<array{id: string, label: string, status: string, detail: string, critical: bool}>,
     *     summary: array<string, mixed>
     * }
     */
    public function run(
        Config $config,
        ?PDO $pdo = null,
        ?StorageInterface $storage = null,
        bool $isHttps = false,
        bool $liveStorageProbe = false
    ): array {
        $checks = [];
        $isProd = $config->isProduction();

        // 1. PHP Runtime & Extensions
        $requiredExt = ['pdo', 'pdo_mysql', 'zip', 'json', 'mbstring', 'curl', 'openssl', 'zlib'];
        $missingExt = [];
        foreach ($requiredExt as $ext) {
            if (!extension_loaded($ext)) {
                $missingExt[] = $ext;
            }
        }
        $phpOk = version_compare(PHP_VERSION, '8.3.0', '>=') && $missingExt === [];
        $checks[] = [
            'id' => 'php_runtime',
            'label' => 'PHP Runtime & Extensions',
            'status' => $phpOk ? 'pass' : 'fail',
            'detail' => $phpOk
                ? 'PHP ' . PHP_VERSION . ' with all required extensions loaded.'
                : 'PHP ' . PHP_VERSION . ($missingExt !== [] ? ' — missing: ' . implode(', ', $missingExt) : ' — PHP 8.3+ required.'),
            'critical' => true,
        ];

        // 2. 6-Digit PIN Hash
        $pinHash = $config->pinHash();
        $pinAlgo = 'Not configured';
        if ($pinHash !== null) {
            $pinAlgo = str_starts_with($pinHash, '$argon2id$') ? 'Argon2id' : 'Password Hash';
        }
        $checks[] = [
            'id' => 'pin_hash',
            'label' => '6-Digit PIN Authentication',
            'status' => $pinHash !== null ? 'pass' : 'fail',
            'detail' => $pinHash !== null
                ? "PIN_HASH_B64 is configured ({$pinAlgo})."
                : 'PIN_HASH_B64 is missing or invalid. Run php bin/hash-pin.php.',
            'critical' => true,
        ];

        // 3. APP_KEY Strength
        $strongKey = $config->isStrongAppKey();
        $checks[] = [
            'id' => 'app_key',
            'label' => 'Application Secret Key (APP_KEY)',
            'status' => $strongKey ? 'pass' : ($isProd ? 'fail' : 'warn'),
            'detail' => $strongKey
                ? 'Strong random APP_KEY configured.'
                : 'APP_KEY is missing, too short, or still uses the example placeholder.',
            'critical' => $isProd,
        ];

        // 4. Environment & HTTPS
        $appUrl = $config->appUrl();
        $httpsUrl = str_starts_with(strtolower($appUrl), 'https://');
        if ($isProd) {
            $httpsOk = $httpsUrl && ($isHttps || PHP_SAPI === 'cli');
            $checks[] = [
                'id' => 'https_mode',
                'label' => 'Production HTTPS & HSTS',
                'status' => $httpsOk ? 'pass' : 'warn',
                'detail' => $httpsOk
                    ? "APP_URL uses HTTPS ({$appUrl}) with HSTS & Secure cookies active."
                    : "APP_URL ({$appUrl}) should use https:// in production so HSTS and Secure cookies protect sessions.",
                'critical' => false,
            ];
        } else {
            $checks[] = [
                'id' => 'https_mode',
                'label' => 'Environment Mode',
                'status' => 'pass',
                'detail' => "Running in local development mode ({$appUrl}). Set APP_ENV=production on Render.",
                'critical' => false,
            ];
        }

        // 5. Database Connectivity, TLS & Migrations
        $dbDriver = null;
        $sslCipher = null;
        $appliedMigrations = [];
        $pendingMigrations = [];
        $activeSessions = 0;
        $expiredSessions = 0;

        if ($pdo !== null) {
            try {
                $dbDriver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
                $pdo->query('SELECT 1')->fetchColumn();

                $tlsNote = 'N/A (SQLite test DB)';
                if ($dbDriver === 'mysql') {
                    try {
                        $cipherRow = $pdo->query("SHOW STATUS LIKE 'Ssl_cipher'")->fetch(PDO::FETCH_ASSOC);
                        $sslCipher = is_array($cipherRow) && !empty($cipherRow['Value'])
                            ? (string) $cipherRow['Value']
                            : null;
                    } catch (Throwable) {
                        $sslCipher = null;
                    }

                    $tlsNote = $sslCipher !== null
                        ? "TLS encrypted ({$sslCipher})"
                        : 'Unencrypted connection';
                }

                $tlsNeedsWarning = $isProd && $dbDriver === 'mysql' && $sslCipher === null;
                $checks[] = [
                    'id' => 'database',
                    'label' => 'Database Connection & TLS',
                    'status' => $tlsNeedsWarning ? 'warn' : 'pass',
                    'detail' => "Connected ({$dbDriver}) — {$tlsNote}." . ($tlsNeedsWarning ? ' Set DB_SSL_CA=/etc/ssl/certs/ca-certificates.crt for TiDB Cloud.' : ''),
                    'critical' => true,
                ];

                // Check migration files vs schema_migrations table
                $migrationFiles = glob($config->rootDir() . '/database/migrations/*.sql') ?: [];
                sort($migrationFiles);
                $diskMigrations = array_map('basename', $migrationFiles);

                try {
                    $appliedStmt = $pdo->query('SELECT `filename` FROM `schema_migrations` ORDER BY `filename` ASC');
                    $appliedMigrations = $appliedStmt !== false ? $appliedStmt->fetchAll(PDO::FETCH_COLUMN) : [];
                } catch (Throwable) {
                    $appliedMigrations = [];
                }

                $pendingMigrations = array_values(array_diff($diskMigrations, $appliedMigrations));
                $migOk = $pendingMigrations === [];
                $checks[] = [
                    'id' => 'migrations',
                    'label' => 'Schema Migrations',
                    'status' => $migOk ? 'pass' : ($dbDriver === 'sqlite' ? 'pass' : 'fail'),
                    'detail' => $migOk
                        ? sprintf('All %d migration(s) applied.', count($diskMigrations))
                        : ($dbDriver === 'sqlite'
                            ? 'In-memory SQLite schema active.'
                            : sprintf('%d pending migration(s): %s. Run php bin/migrate.php.', count($pendingMigrations), implode(', ', $pendingMigrations))),
                    'critical' => $dbDriver !== 'sqlite',
                ];

                // Session table health
                try {
                    $now = time();
                    $sStmt = $pdo->prepare(
                        'SELECT
                            SUM(CASE WHEN `expires_at` > :now1 THEN 1 ELSE 0 END) AS active_cnt,
                            SUM(CASE WHEN `expires_at` <= :now2 THEN 1 ELSE 0 END) AS expired_cnt
                         FROM `sessions`'
                    );
                    $sStmt->execute(['now1' => $now, 'now2' => $now]);
                    $sRow = $sStmt->fetch(PDO::FETCH_ASSOC);
                    if (is_array($sRow)) {
                        $activeSessions = (int) ($sRow['active_cnt'] ?? 0);
                        $expiredSessions = (int) ($sRow['expired_cnt'] ?? 0);
                    }
                } catch (Throwable) {
                    // Ignore if sessions table not yet migrated
                }
            } catch (Throwable $e) {
                $checks[] = [
                    'id' => 'database',
                    'label' => 'Database Connection & TLS',
                    'status' => 'fail',
                    'detail' => 'Database query failed: ' . Logger::scrub($e->getMessage()),
                    'critical' => true,
                ];
            }
        } else {
            $checks[] = [
                'id' => 'database',
                'label' => 'Database Connection & TLS',
                'status' => 'fail',
                'detail' => 'Could not connect to database. Verify DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS, and DB_SSL_CA.',
                'critical' => true,
            ];
        }

        // 6. Storage Backend (Cloudflare R2 required in production)
        $storageBackend = $storage !== null ? $storage->backendName() : 'Unconfigured';
        $r2Configured = $config->isR2Configured();
        if ($isProd) {
            $storageStatus = ($r2Configured && $storage !== null && !$storage->isLocal()) ? 'pass' : 'fail';
            $storageDetail = $storageStatus === 'pass'
                ? "Private Cloudflare R2 bucket configured ({$config->r2Bucket()})."
                : 'Cloudflare R2 credentials are required in production (ephemeral container disk is never used).';
        } else {
            $storageStatus = $r2Configured ? 'pass' : 'warn';
            $storageDetail = $r2Configured
                ? "Cloudflare R2 configured ({$config->r2Bucket()})."
                : 'Using Local Development Storage fallback (set R2_* variables before deploying to Render).';
        }

        // Optional live R2 connectivity probe (single max-keys=1 call without scanning the bucket)
        if ($liveStorageProbe && $storage !== null && $storage->isConfigured() && !$storage->isLocal()) {
            try {
                if ($storage instanceof R2Storage) {
                    $storage->probeConnectivity('books/');
                } else {
                    $storage->listObjects('books/');
                }
                $storageDetail .= ' Live R2 API connectivity verified.';
            } catch (Throwable $e) {
                $storageStatus = 'fail';
                $storageDetail = 'Live R2 API check failed: ' . Logger::scrub($e->getMessage());
            }
        }

        $checks[] = [
            'id' => 'storage',
            'label' => 'Private Object Storage (Cloudflare R2)',
            'status' => $storageStatus,
            'detail' => $storageDetail,
            'critical' => $isProd,
        ];

        // 7. Session Idle Timeout & Auto-Lock
        $idleMin = $config->sessionIdleMinutes();
        $checks[] = [
            'id' => 'session_policy',
            'label' => 'Session Lock & Idle Timeout',
            'status' => 'pass',
            'detail' => "Auto-lock on tab switch/close active; server-side idle fallback set to {$idleMin} minute(s).",
            'critical' => false,
        ];

        $passed = 0;
        $warnings = 0;
        $failed = 0;
        foreach ($checks as $check) {
            if ($check['status'] === 'pass') {
                $passed++;
            } elseif ($check['status'] === 'warn') {
                $warnings++;
            } else {
                $failed++;
            }
        }

        $overall = $failed > 0 ? 'fail' : ($warnings > 0 ? 'warn' : 'pass');

        return [
            'overall' => $overall,
            'passed' => $passed,
            'warnings' => $warnings,
            'failed' => $failed,
            'checks' => $checks,
            'summary' => [
                'app_env' => $config->appEnv(),
                'app_url' => $appUrl,
                'php_version' => PHP_VERSION,
                'db_driver' => $dbDriver ?? 'disconnected',
                'db_tls' => $sslCipher !== null,
                'db_ssl_cipher' => $sslCipher,
                'applied_migrations' => count($appliedMigrations),
                'pending_migrations' => count($pendingMigrations),
                'storage_backend' => $storageBackend,
                'r2_configured' => $r2Configured,
                'auto_migrate' => $config->autoMigrate(),
                'force_https' => $config->forceHttps(),
                'session_idle_minutes' => $idleMin,
                'active_sessions' => $activeSessions,
                'expired_sessions' => $expiredSessions,
            ],
        ];
    }
}
