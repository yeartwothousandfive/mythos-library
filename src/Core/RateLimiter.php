<?php

declare(strict_types=1);

namespace Mythos\Core;

use PDO;

/**
 * Global database-backed rate limiter for the single-user 6-digit PIN.
 * State persists in TiDB/MySQL across Render container restarts and sleeps.
 */
final class RateLimiter
{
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
        $row = $this->fetchState();

        $lockedUntil = isset($row['locked_until']) ? (int) $row['locked_until'] : 0;
        if ($lockedUntil > $now) {
            return $lockedUntil - $now;
        }

        return 0;
    }

    /**
     * Records a failed PIN attempt and applies progressive lockout thresholds:
     * - 5 to 9 failed attempts  -> 5 minutes (300s)
     * - 10 to 14 failed attempts -> 30 minutes (1800s)
     * - 15+ failed attempts     -> 2 hours (7200s)
     *
     * @return array{failed_count: int, locked_seconds: int, attempts_until_lock: int}
     */
    public function recordFailure(string $clientIp, ?int $now = null): array
    {
        $now ??= time();
        $row = $this->fetchState();

        $failedCount = (int) $row['failed_count'] + 1;
        $lockedSeconds = 0;

        if ($failedCount >= 15) {
            $lockedSeconds = 7200;
        } elseif ($failedCount >= 10) {
            $lockedSeconds = 1800;
        } elseif ($failedCount >= 5) {
            $lockedSeconds = 300;
        }

        $lockedUntil = $lockedSeconds > 0 ? $now + $lockedSeconds : null;
        $ipHash = hash_hmac('sha256', $clientIp, $this->appKey !== '' ? $this->appKey : 'mythos-fallback-key');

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

        $attemptsUntilLock = $failedCount < 5 ? (5 - $failedCount) : 0;

        return [
            'failed_count' => $failedCount,
            'locked_seconds' => $lockedSeconds,
            'attempts_until_lock' => $attemptsUntilLock,
        ];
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
     * @return array<string, mixed>
     */
    private function fetchState(): array
    {
        $this->ensureRowExists();

        $stmt = $this->pdo->prepare(
            'SELECT `failed_count`, `locked_until`, `last_attempt_at` FROM `auth_attempts` WHERE `id` = 1 LIMIT 1'
        );
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : ['failed_count' => 0, 'locked_until' => null, 'last_attempt_at' => null];
    }

    private function ensureRowExists(): void
    {
        $check = $this->pdo->query('SELECT `id` FROM `auth_attempts` WHERE `id` = 1 LIMIT 1');
        if ($check !== false && $check->fetch(PDO::FETCH_ASSOC) !== false) {
            return;
        }

        $insert = $this->pdo->prepare(
            'INSERT INTO `auth_attempts` (`id`, `failed_count`, `locked_until`, `last_attempt_at`, `last_ip_hash`)
             VALUES (1, 0, NULL, NULL, NULL)'
        );
        $insert->execute();
    }
}
