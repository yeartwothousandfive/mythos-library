<?php

declare(strict_types=1);

namespace Mythos\Core;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Idempotent SQL migration runner with a quote- and comment-aware statement splitter.
 * Shared by bin/migrate.php (production/local CLI) and CI/MySQL integration tests.
 */
final class Migrator
{
    /**
     * Splits a SQL script into executable statements, respecting single/double/backtick
     * quoted literals, backslash escapes, `--` / `#` line comments, and `/* ... * /` block comments.
     *
     * @return list<string>
     */
    public static function splitStatements(string $sql): array
    {
        // Strip UTF-8 BOM if present and normalize CRLF / CR to LF
        $sql = preg_replace('/^\xEF\xBB\xBF/', '', $sql) ?? $sql;
        $sql = str_replace(["\r\n", "\r"], "\n", $sql);

        $statements = [];
        $current = '';
        $len = strlen($sql);
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $inLineComment = false;
        $inBlockComment = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            $next = $i + 1 < $len ? $sql[$i + 1] : '';

            if ($inLineComment) {
                if ($ch === "\n") {
                    $inLineComment = false;
                    $current .= "\n";
                }
                continue;
            }

            if ($inBlockComment) {
                if ($ch === '*' && $next === '/') {
                    $inBlockComment = false;
                    $i++;
                }
                continue;
            }

            if ($inSingle) {
                $current .= $ch;
                if ($ch === '\\' && $next !== '') {
                    $current .= $next;
                    $i++;
                } elseif ($ch === "'" && $next === "'") {
                    $current .= $next;
                    $i++;
                } elseif ($ch === "'") {
                    $inSingle = false;
                }
                continue;
            }

            if ($inDouble) {
                $current .= $ch;
                if ($ch === '\\' && $next !== '') {
                    $current .= $next;
                    $i++;
                } elseif ($ch === '"' && $next === '"') {
                    $current .= $next;
                    $i++;
                } elseif ($ch === '"') {
                    $inDouble = false;
                }
                continue;
            }

            if ($inBacktick) {
                $current .= $ch;
                if ($ch === '`' && $next === '`') {
                    $current .= $next;
                    $i++;
                } elseif ($ch === '`') {
                    $inBacktick = false;
                }
                continue;
            }

            // Detect comment starts outside quotes
            if ($ch === '-' && $next === '-') {
                $after = $i + 2 < $len ? $sql[$i + 2] : '';
                if ($after === '' || $after === ' ' || $after === "\t" || $after === "\n") {
                    $inLineComment = true;
                    $i++;
                    continue;
                }
            }
            if ($ch === '#') {
                $inLineComment = true;
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $inBlockComment = true;
                $i++;
                continue;
            }

            // Detect quote starts
            if ($ch === "'") {
                $inSingle = true;
                $current .= $ch;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                $current .= $ch;
                continue;
            }
            if ($ch === '`') {
                $inBacktick = true;
                $current .= $ch;
                continue;
            }

            // Statement terminator
            if ($ch === ';') {
                $trimmed = trim($current);
                if ($trimmed !== '') {
                    $statements[] = $trimmed;
                }
                $current = '';
                continue;
            }

            $current .= $ch;
        }

        $trimmed = trim($current);
        if ($trimmed !== '') {
            $statements[] = $trimmed;
        }

        return $statements;
    }

    /**
     * Applies all unapplied `.sql` migrations in lexical order and records them in `schema_migrations`.
     *
     * @param callable(string, string): void|null $onEvent Optional callback(event: 'skip'|'run'|'ok'|'fail', filename)
     * @return array{applied: list<string>, skipped: list<string>}
     */
    public static function migrate(PDO $pdo, string $migrationsDir, ?callable $onEvent = null): array
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $lockAcquired = false;

        // Serialize concurrent container startups during rolling deploys on MySQL/TiDB
        if ($driver === 'mysql') {
            $lockResult = null;
            try {
                $lockStmt = $pdo->query("SELECT GET_LOCK('mythos_schema_migrate', 30)");
                $lockResult = $lockStmt !== false ? $lockStmt->fetchColumn() : null;
            } catch (Throwable) {
                // Continue gracefully if a proxy restricts GET_LOCK
                $lockResult = null;
            }
            if ($lockResult !== null && $lockResult !== false) {
                if ((int) $lockResult === 0) {
                    throw new RuntimeException('Timed out waiting for schema migration lock (another instance is migrating).');
                }
                $lockAcquired = (int) $lockResult === 1;
            }
        }

        try {
            if ($driver === 'sqlite') {
                $pdo->exec(
                    'CREATE TABLE IF NOT EXISTS `schema_migrations` (
                        `filename` TEXT NOT NULL PRIMARY KEY,
                        `applied_at` TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                    )'
                );
            } else {
                $pdo->exec(
                    'CREATE TABLE IF NOT EXISTS `schema_migrations` (
                        `filename` VARCHAR(255) NOT NULL,
                        `applied_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        PRIMARY KEY (`filename`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                );
            }

            $appliedStmt = $pdo->query('SELECT `filename` FROM `schema_migrations`');
            $alreadyApplied = array_flip($appliedStmt !== false ? $appliedStmt->fetchAll(PDO::FETCH_COLUMN) : []);

            $migrationFiles = glob(rtrim($migrationsDir, '/') . '/*.sql');
            if ($migrationFiles === false) {
                throw new RuntimeException("Could not scan migrations directory: {$migrationsDir}");
            }
            sort($migrationFiles);

            $applied = [];
            $skipped = [];

            foreach ($migrationFiles as $filePath) {
                $filename = basename($filePath);
                if (isset($alreadyApplied[$filename])) {
                    $skipped[] = $filename;
                    if ($onEvent !== null) {
                        $onEvent('skip', $filename);
                    }
                    continue;
                }

                $sql = file_get_contents($filePath);
                if ($sql === false) {
                    throw new RuntimeException("Failed to read migration: {$filename}");
                }

                if ($onEvent !== null) {
                    $onEvent('run', $filename);
                }

                $statements = self::splitStatements($sql);

                try {
                    foreach ($statements as $statement) {
                        $pdo->exec($statement);
                    }

                    $record = $pdo->prepare('INSERT INTO `schema_migrations` (`filename`) VALUES (:filename)');
                    $record->execute(['filename' => $filename]);
                    $applied[] = $filename;

                    if ($onEvent !== null) {
                        $onEvent('ok', $filename);
                    }
                } catch (Throwable $e) {
                    if ($onEvent !== null) {
                        $onEvent('fail', $filename);
                    }
                    throw new RuntimeException("Error in {$filename}: {$e->getMessage()}", 0, $e);
                }
            }

            return ['applied' => $applied, 'skipped' => $skipped];
        } finally {
            if ($lockAcquired) {
                try {
                    $pdo->query("SELECT RELEASE_LOCK('mythos_schema_migrate')");
                } catch (Throwable) {
                    // Best-effort release
                }
            }
        }
    }

    /**
     * Returns filenames of `.sql` migrations in `$migrationsDir` not yet recorded in `schema_migrations`.
     *
     * @return list<string>
     */
    public static function pendingMigrations(PDO $pdo, string $migrationsDir): array
    {
        $migrationFiles = glob(rtrim($migrationsDir, '/') . '/*.sql');
        if ($migrationFiles === false) {
            return [];
        }
        sort($migrationFiles);

        try {
            $stmt = $pdo->query('SELECT `filename` FROM `schema_migrations`');
            $applied = array_flip($stmt !== false ? $stmt->fetchAll(PDO::FETCH_COLUMN) : []);
        } catch (Throwable) {
            $applied = [];
        }

        $pending = [];
        foreach ($migrationFiles as $file) {
            $name = basename($file);
            if (!isset($applied[$name])) {
                $pending[] = $name;
            }
        }
        return $pending;
    }
}
