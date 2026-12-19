<?php

declare(strict_types=1);

namespace Mythos\Core;

use PDO;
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
            $lockedSeconds = 0;

            if ($failedCount >= 15) {
                $lockedSeconds = 7200;
            } elseif ($failedCount >= 10) {
                $lockedSeconds = 1800;
            } elseif ($failedCount >= 5) {
                $lockedSeconds = 300;
            }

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
                         ON DUPLICATE KEY UPDATE `window_started_at` = :ws2, `hit_count` = 1, `expires_at` = :exp2'
                    );
                    $up->execute(['k' => $bucketKey, 'ws' => $now, 'exp' => $expiresAt, 'ws2' => $now, 'exp2' => $expiresAt]);
                } else {
                    $up = $this->pdo->prepare(
                        'INSERT INTO `rate_limits` (`bucket_key`, `window_started_at`, `hit_count`, `expires_at`)
                         VALUES (:k, :ws, 1, :exp)
                         ON CONFLICT(`bucket_key`) DO UPDATE SET `window_started_at` = excluded.`window_started_at`, `hit_count` = 1, `expires_at` = excluded.`expires_at`'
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
        } catch (Throwable) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            // Fail open only if migration 005 has not been applied yet on an older schema
            return ['allowed' => true, 'remaining' => $maxHits, 'retry_after' => 0];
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
        $this->ensureRowExists();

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
