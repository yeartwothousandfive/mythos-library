<?php

declare(strict_types=1);

namespace Mythos\Core;

use PDO;
use PDOException;
use Throwable;

/**
 * Database-backed rate limiter for:
 *  1. Global progressive lockout on the single-user 6-digit PIN (`auth_attempts`)
 *  2. Per-endpoint sliding/fixed-window buckets (`rate_limits`) for API & webhook protection
 *
 * State persists in TiDB/MySQL across Render container restarts and sleeps.
 */
final class RateLimiter
{
    /** Reset accumulated failure count after 24h of quiet (prevents permanent self-DoS). */
    private const QUIET_DECAY_SECONDS = 86400;

    private PDO $pdo;
    private string $appKey;

    public function __construct(PDO $pdo, string $appKey)
    {
        $this->pdo = $pdo;
        $this->appKey = $appKey;
    }

    /**
     * Returns remaining lockout seconds, or 0 if not currently locked.
     */
    public function remainingLockoutSeconds(?int $now = null): int
    {
        $now ??= time();
        $row = $this->fetchState(false);

        $lockedUntil = isset($row['locked_until']) ? (int) $row['locked_until'] : 0;
        if ($lockedUntil > $now) {
            return $lockedUntil - $now;
        }

        return 0;
    }

    /**
     * Atomically checks lockout state and reserves one PIN verification attempt inside a DB transaction.
     * Prevents concurrent brute-force TOCTOU races across parallel workers before Argon2id runs.
     * Callers MUST call `reset()` immediately upon successful PIN verification.
     *
     * @return array{allowed: bool, failed_count: int, locked_seconds: int, attempts_until_lock: int}
     */
    public function reserveAttempt(string $clientIp, ?int $now = null): array
    {
        $now ??= time();
        $this->ensureRowExists();

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $row = $this->fetchState(true);
            $prevCount = (int) ($row['failed_count'] ?? 0);
            $lastAttempt = isset($row['last_attempt_at']) ? (int) $row['last_attempt_at'] : 0;
            $prevLockedUntil = isset($row['locked_until']) ? (int) $row['locked_until'] : 0;

            if ($prevLockedUntil > $now) {
                if ($startedTx) {
                    $this->pdo->commit();
                }
                return [
                    'allowed' => false,
                    'failed_count' => $prevCount,
                    'locked_seconds' => $prevLockedUntil - $now,
                    'attempts_until_lock' => 0,
                ];
            }

            if ($lastAttempt > 0 && ($now - $lastAttempt) >= self::QUIET_DECAY_SECONDS) {
                $prevCount = 0;
            }

            $failedCount = $prevCount + 1;
            $lockedSeconds = $this->lockoutSecondsForCount($failedCount);
            $lockedUntil = $lockedSeconds > 0 ? $now + $lockedSeconds : null;

            $stmt = $this->pdo->prepare(
                'UPDATE `auth_attempts`
                 SET `failed_count` = :failed_count,
                     `locked_until` = :locked_until,
                     `last_attempt_at` = :last_attempt_at,
                     `last_ip_hash` = :last_ip_hash
                 WHERE `id` = 1'
            );
            $stmt->execute([
                'failed_count' => $failedCount,
                'locked_until' => $lockedUntil,
                'last_attempt_at' => $now,
                'last_ip_hash' => $this->hashIdentifier($clientIp),
            ]);

            if ($startedTx) {
                $this->pdo->commit();
            }

            return [
                'allowed' => true,
                'failed_count' => $failedCount,
                'locked_seconds' => $lockedSeconds,
                'attempts_until_lock' => $failedCount < 5 ? (5 - $failedCount) : 0,
            ];
        } catch (Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Atomically records a failed PIN attempt inside a DB transaction and applies
     * progressive lockout thresholds:
     * - 5 to 9 failed attempts  -> 5 minutes (300s)
     * - 10 to 14 failed attempts -> 30 minutes (1800s)
     * - 15+ failed attempts     -> 2 hours (7200s)
     *
     * @return array{failed_count: int, locked_seconds: int, attempts_until_lock: int}
     */
    public function recordFailure(string $clientIp, ?int $now = null): array
    {
        $now ??= time();
        $this->ensureRowExists();

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $row = $this->fetchState(true);

            $prevCount = (int) ($row['failed_count'] ?? 0);
            $lastAttempt = isset($row['last_attempt_at']) ? (int) $row['last_attempt_at'] : 0;
            $prevLockedUntil = isset($row['locked_until']) ? (int) $row['locked_until'] : 0;

            // Decay stale failure count after 24h of quiet once any prior lockout has elapsed
            if (
                $lastAttempt > 0
                && ($now - $lastAttempt) >= self::QUIET_DECAY_SECONDS
                && $prevLockedUntil <= $now
            ) {
                $prevCount = 0;
            }

            $failedCount = $prevCount + 1;
            $lockedSeconds = $this->lockoutSecondsForCount($failedCount);

            $lockedUntil = $lockedSeconds > 0 ? $now + $lockedSeconds : null;
            $ipHash = $this->hashIdentifier($clientIp);

            $stmt = $this->pdo->prepare(
                'UPDATE `auth_attempts`
                 SET `failed_count` = :failed_count,
                     `locked_until` = :locked_until,
                     `last_attempt_at` = :last_attempt_at,
                     `last_ip_hash` = :last_ip_hash
                 WHERE `id` = 1'
            );
            $stmt->execute([
                'failed_count' => $failedCount,
                'locked_until' => $lockedUntil,
                'last_attempt_at' => $now,
                'last_ip_hash' => $ipHash,
            ]);

            if ($startedTx) {
                $this->pdo->commit();
            }

            $attemptsUntilLock = $failedCount < 5 ? (5 - $failedCount) : 0;

            return [
                'failed_count' => $failedCount,
                'locked_seconds' => $lockedSeconds,
                'attempts_until_lock' => $attemptsUntilLock,
            ];
        } catch (Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function lockoutSecondsForCount(int $failedCount): int
    {
        if ($failedCount >= 15) {
            return 7200;
        }
        if ($failedCount >= 10) {
            return 1800;
        }
        if ($failedCount >= 5) {
            return 300;
        }
        return 0;
    }

    public function reset(): void
    {
        $this->ensureRowExists();
        $stmt = $this->pdo->prepare(
            'UPDATE `auth_attempts`
             SET `failed_count` = 0,
                 `locked_until` = NULL
             WHERE `id` = 1'
        );
        $stmt->execute();
    }

    /**
     * Consumes one hit from a database-backed rate-limit bucket (e.g., API/webhook/upload).
     *
     * @return array{allowed: bool, remaining: int, retry_after: int}
     */
    public function consumeBucket(
        string $scope,
        string $identifier,
        int $maxHits,
        int $windowSeconds,
        ?int $now = null
    ): array {
        $now ??= time();
        $maxHits = max(1, $maxHits);
        $windowSeconds = max(1, $windowSeconds);
        $bucketKey = substr($scope, 0, 40) . ':' . substr($this->hashIdentifier($identifier), 0, 40);

        $startedTx = false;
        try {
            $startedTx = !$this->pdo->inTransaction();
            if ($startedTx) {
                $this->pdo->beginTransaction();
            }

            $isMysql = $this->isMysql();
            $selectSql = 'SELECT `window_started_at`, `hit_count`, `expires_at` FROM `rate_limits` WHERE `bucket_key` = :k LIMIT 1'
                . ($isMysql ? ' FOR UPDATE' : '');
            $stmt = $this->pdo->prepare($selectSql);
            $stmt->execute(['k' => $bucketKey]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($row) || (int) $row['expires_at'] <= $now) {
                $expiresAt = $now + $windowSeconds;
                if ($isMysql) {
                    $up = $this->pdo->prepare(
                        'INSERT INTO `rate_limits` (`bucket_key`, `window_started_at`, `hit_count`, `expires_at`)
                         VALUES (:k, :ws, 1, :exp)
                         ON DUPLICATE KEY UPDATE
                            `hit_count` = IF(`expires_at` <= :ws_chk1, 1, `hit_count` + 1),
                            `window_started_at` = IF(`expires_at` <= :ws_chk2, :ws2, `window_started_at`),
                            `expires_at` = IF(`expires_at` <= :ws_chk3, :exp2, `expires_at`)'
                    );
                    $up->execute([
                        'k' => $bucketKey,
                        'ws' => $now,
                        'exp' => $expiresAt,
                        'ws_chk1' => $now,
                        'ws_chk2' => $now,
                        'ws2' => $now,
                        'ws_chk3' => $now,
                        'exp2' => $expiresAt,
                    ]);
                } else {
                    $up = $this->pdo->prepare(
                        'INSERT INTO `rate_limits` (`bucket_key`, `window_started_at`, `hit_count`, `expires_at`)
                         VALUES (:k, :ws, 1, :exp)
                         ON CONFLICT(`bucket_key`) DO UPDATE SET
                            `hit_count` = CASE WHEN `rate_limits`.`expires_at` <= excluded.`window_started_at` THEN 1 ELSE `rate_limits`.`hit_count` + 1 END,
                            `window_started_at` = CASE WHEN `rate_limits`.`expires_at` <= excluded.`window_started_at` THEN excluded.`window_started_at` ELSE `rate_limits`.`window_started_at` END,
                            `expires_at` = CASE WHEN `rate_limits`.`expires_at` <= excluded.`window_started_at` THEN excluded.`expires_at` ELSE `rate_limits`.`expires_at` END'
                    );
                    $up->execute(['k' => $bucketKey, 'ws' => $now, 'exp' => $expiresAt]);
                }

                if ($startedTx) {
                    $this->pdo->commit();
                }

                if (random_int(1, 50) === 1) {
                    $this->pruneExpiredBuckets($now);
                }

                return [
                    'allowed' => true,
                    'remaining' => max(0, $maxHits - 1),
                    'retry_after' => 0,
                ];
            }

            $currentHits = (int) $row['hit_count'];
            $expiresAt = (int) $row['expires_at'];

            if ($currentHits >= $maxHits) {
                if ($startedTx) {
                    $this->pdo->commit();
                }
                return [
                    'allowed' => false,
                    'remaining' => 0,
                    'retry_after' => max(1, $expiresAt - $now),
                ];
            }

            $newHits = $currentHits + 1;
            $upd = $this->pdo->prepare(
                'UPDATE `rate_limits` SET `hit_count` = :hits WHERE `bucket_key` = :k'
            );
            $upd->execute(['hits' => $newHits, 'k' => $bucketKey]);

            if ($startedTx) {
                $this->pdo->commit();
            }

            return [
                'allowed' => true,
                'remaining' => max(0, $maxHits - $newHits),
                'retry_after' => 0,
            ];
        } catch (Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            // Fail open ONLY if migration 005 has not created `rate_limits` yet; fail closed on lock/DB errors
            $sqlState = $e instanceof PDOException ? (string) $e->getCode() : '';
            $msg = strtolower($e->getMessage());
            if ($sqlState === '42S02' || str_contains($msg, 'no such table')) {
                return ['allowed' => true, 'remaining' => $maxHits, 'retry_after' => 0];
            }
            Logger::warning('rate_limit.db_error', $e->getMessage(), ['scope' => $scope, 'sqlstate' => $sqlState]);
            return ['allowed' => false, 'remaining' => 0, 'retry_after' => 5];
        }
    }

    public function pruneExpiredBuckets(?int $now = null): int
    {
        try {
            $stmt = $this->pdo->prepare('DELETE FROM `rate_limits` WHERE `expires_at` <= :now');
            $stmt->execute(['now' => $now ?? time()]);
            return $stmt->rowCount();
        } catch (Throwable) {
            return 0;
        }
    }

    private function hashIdentifier(string $value): string
    {
        return hash_hmac('sha256', $value, $this->appKey !== '' ? $this->appKey : 'mythos-fallback-key');
    }

    private function isMysql(): bool
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchState(bool $forUpdate): array
    {
        if ($forUpdate) {
            $this->ensureRowExists();
        }

        $sql = 'SELECT `failed_count`, `locked_until`, `last_attempt_at` FROM `auth_attempts` WHERE `id` = 1 LIMIT 1';
        if ($forUpdate && $this->isMysql()) {
            $sql .= ' FOR UPDATE';
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : ['failed_count' => 0, 'locked_until' => null, 'last_attempt_at' => null];
    }

    private function ensureRowExists(): void
    {
        if ($this->isMysql()) {
            $this->pdo->exec(
                'INSERT IGNORE INTO `auth_attempts` (`id`, `failed_count`, `locked_until`, `last_attempt_at`, `last_ip_hash`)
                 VALUES (1, 0, NULL, NULL, NULL)'
            );
            return;
        }

        $this->pdo->exec(
            'INSERT OR IGNORE INTO `auth_attempts` (`id`, `failed_count`, `locked_until`, `last_attempt_at`, `last_ip_hash`)
             VALUES (1, 0, NULL, NULL, NULL)'
        );
    }
}
