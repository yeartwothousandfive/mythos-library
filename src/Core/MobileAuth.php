<?php

declare(strict_types=1);

namespace Mythos\Core;

use Mythos\Config\Config;
use PDO;
use Throwable;

/**
 * Stateless Bearer token authentication for Mobile API v1 (/api/v1/*).
 *
 * Shares the exact same 6-digit PIN hash, DB-backed brute-force RateLimiter, and
 * AuditLogger as browser authentication while issuing revocable HMAC-SHA256-hashed
 * device tokens so mobile clients never depend on ephemeral browser cookies or CSRF.
 */
final class MobileAuth
{
    private const TOKEN_PREFIX = 'mythos_m1_';
    private const LAST_USED_TOUCH_INTERVAL_SECONDS = 300;

    private Config $config;
    private PDO $pdo;
    private RateLimiter $rateLimiter;
    private ?AuditLogger $audit;

    /** @var array<string, mixed>|null */
    private ?array $currentToken = null;

    public function __construct(
        Config $config,
        PDO $pdo,
        RateLimiter $rateLimiter,
        ?AuditLogger $audit = null
    ) {
        $this->config = $config;
        $this->pdo = $pdo;
        $this->rateLimiter = $rateLimiter;
        $this->audit = $audit;
    }

    /**
     * Verifies the 6-digit PIN (sharing web lockout protection) and mints a revocable Bearer token.
     *
     * @return array{
     *     ok: bool,
     *     reason?: string,
     *     locked_seconds?: int,
     *     attempts_until_lock?: int,
     *     token?: string,
     *     token_id?: int,
     *     device_name?: string,
     *     expires_at?: string
     * }
     */
    public function attemptLogin(
        string $pin,
        string $deviceName,
        string $appVersion,
        string $clientIp,
        string $platform = 'android',
        ?int $now = null
    ): array {
        $pinHash = $this->config->pinHash();
        if ($pinHash === null) {
            return ['ok' => false, 'reason' => 'not_configured'];
        }

        $now ??= time();

        // Per-IP burst filter before reserving a global attempt slot
        $ipBucket = $this->rateLimiter->consumeBucket('mobile_login', $clientIp, 20, 300, $now);
        if (!$ipBucket['allowed']) {
            return [
                'ok' => false,
                'reason' => 'locked',
                'locked_seconds' => $ipBucket['retry_after'],
            ];
        }

        // Atomically reserve an attempt slot BEFORE Argon2id to prevent concurrent brute-force races
        $attempt = $this->rateLimiter->reserveAttempt($clientIp, $now);
        if (!$attempt['allowed']) {
            return [
                'ok' => false,
                'reason' => 'locked',
                'locked_seconds' => $attempt['locked_seconds'],
            ];
        }

        $pin = trim($pin);
        $validFormat = preg_match('/^\d{6}$/', $pin) === 1;
        // Always run password_verify() to avoid format-based timing side-channels
        $hashMatch = password_verify($validFormat ? $pin : '000000', $pinHash);
        $verified = $validFormat && $hashMatch;

        if (!$verified) {
            $this->audit?->record(
                $attempt['locked_seconds'] > 0 ? 'mobile.lockout' : 'mobile.login_failed',
                'denied',
                $clientIp,
                null,
                [
                    'failed_count' => $attempt['failed_count'],
                    'locked_seconds' => $attempt['locked_seconds'],
                ]
            );
            usleep(random_int(150000, 350000));

            if ($attempt['locked_seconds'] > 0) {
                return [
                    'ok' => false,
                    'reason' => 'locked',
                    'locked_seconds' => $attempt['locked_seconds'],
                ];
            }

            return [
                'ok' => false,
                'reason' => 'invalid_pin',
                'attempts_until_lock' => $attempt['attempts_until_lock'],
            ];
        }

        $this->rateLimiter->reset();
        try {
            $this->pruneStaleTokens($now);
        } catch (Throwable) {
            // Non-fatal maintenance sweep
        }

        $cleanDevice = self::sanitizeText($deviceName, 120, 'Android Device');
        $cleanPlatform = self::sanitizePlatform($platform);
        $cleanVersion = self::sanitizeNullableText($appVersion, 32);

        $rawToken = self::TOKEN_PREFIX . bin2hex(random_bytes(32));
        $tokenHash = $this->hashToken($rawToken);
        $createdAt = gmdate('Y-m-d H:i:s', $now);
        $expiresAtTs = $now + $this->config->mobileTokenTtlSeconds();
        $expiresAt = gmdate('Y-m-d H:i:s', $expiresAtTs);

        $stmt = $this->pdo->prepare(
            'INSERT INTO `api_tokens`
                (token_hash, device_name, device_platform, app_version, last_used_at, expires_at, created_at)
             VALUES
                (:hash, :device, :platform, :version, :last_used, :expires, :created)'
        );
        $stmt->execute([
            ':hash' => $tokenHash,
            ':device' => $cleanDevice,
            ':platform' => $cleanPlatform,
            ':version' => $cleanVersion,
            ':last_used' => $createdAt,
            ':expires' => $expiresAt,
            ':created' => $createdAt,
        ]);

        $tokenId = (int) $this->pdo->lastInsertId();
        $this->audit?->record('mobile.login', 'ok', $clientIp, 'token:' . $tokenId, [
            'device_name' => $cleanDevice,
            'platform' => $cleanPlatform,
            'app_version' => $cleanVersion,
        ]);

        return [
            'ok' => true,
            'token' => $rawToken,
            'token_id' => $tokenId,
            'device_name' => $cleanDevice,
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $expiresAtTs),
        ];
    }

    /**
     * Authenticates a request carrying `Authorization: Bearer <token>`.
     *
     * @return array<string, mixed>|null Authenticated token record (never includes token_hash)
     */
    public function authenticate(Request $request, ?int $now = null): ?array
    {
        $this->currentToken = null;
        $rawToken = $request->bearerToken();
        if ($rawToken === null || strlen($rawToken) < 24 || strlen($rawToken) > 256) {
            return null;
        }

        $hash = $this->hashToken($rawToken);
        $stmt = $this->pdo->prepare(
            'SELECT id, device_name, device_platform, app_version, last_used_at, expires_at, revoked_at, created_at
             FROM `api_tokens`
             WHERE token_hash = :hash
             LIMIT 1'
        );
        $stmt->execute([':hash' => $hash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        if ($row['revoked_at'] !== null && (string) $row['revoked_at'] !== '') {
            return null;
        }

        $now ??= time();
        $expiresTs = self::parseUtcTimestamp((string) $row['expires_at']);
        if ($expiresTs === null || $expiresTs <= $now) {
            return null;
        }

        // Throttle last_used_at writes so reading/sync bursts do not hammer TiDB
        $lastUsedTs = self::parseUtcTimestamp((string) ($row['last_used_at'] ?? ''));
        if ($lastUsedTs === null || ($now - $lastUsedTs) >= self::LAST_USED_TOUCH_INTERVAL_SECONDS) {
            $nowUtc = gmdate('Y-m-d H:i:s', $now);
            try {
                $touch = $this->pdo->prepare('UPDATE `api_tokens` SET last_used_at = :now WHERE id = :id');
                $touch->execute([':now' => $nowUtc, ':id' => (int) $row['id']]);
                $row['last_used_at'] = $nowUtc;
            } catch (Throwable) {
                // Non-fatal touch failure
            }
        }

        $token = [
            'id' => (int) $row['id'],
            'device_name' => (string) $row['device_name'],
            'device_platform' => (string) $row['device_platform'],
            'app_version' => $row['app_version'] !== null ? (string) $row['app_version'] : null,
            'last_used_at' => $row['last_used_at'] !== null ? (string) $row['last_used_at'] : null,
            'expires_at' => (string) $row['expires_at'],
            'created_at' => (string) $row['created_at'],
        ];
        $this->currentToken = $token;
        return $token;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function currentToken(): ?array
    {
        return $this->currentToken;
    }

    public function currentTokenId(): ?int
    {
        return $this->currentToken !== null ? (int) $this->currentToken['id'] : null;
    }

    /**
     * Lists active (non-revoked, non-expired) mobile tokens for the /system UI.
     *
     * @return list<array<string, mixed>>
     */
    public function listActiveTokens(?int $now = null): array
    {
        $nowUtc = gmdate('Y-m-d H:i:s', $now ?? time());
        try {
            $stmt = $this->pdo->prepare(
                'SELECT id, device_name, device_platform, app_version, last_used_at, expires_at, created_at
                 FROM `api_tokens`
                 WHERE revoked_at IS NULL AND expires_at > :now
                 ORDER BY COALESCE(last_used_at, created_at) DESC, id DESC'
            );
            $stmt->execute([':now' => $nowUtc]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'device_name' => (string) $row['device_name'],
                'device_platform' => (string) $row['device_platform'],
                'app_version' => $row['app_version'] !== null ? (string) $row['app_version'] : null,
                'last_used_at' => $row['last_used_at'] !== null ? (string) $row['last_used_at'] : null,
                'expires_at' => (string) $row['expires_at'],
                'created_at' => (string) $row['created_at'],
            ];
        }
        return $out;
    }

    public function revokeToken(int $tokenId, string $clientIp = '127.0.0.1'): bool
    {
        if ($tokenId <= 0) {
            return false;
        }
        $nowUtc = gmdate('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'UPDATE `api_tokens` SET revoked_at = :now WHERE id = :id AND revoked_at IS NULL'
        );
        $stmt->execute([':now' => $nowUtc, ':id' => $tokenId]);
        $revoked = $stmt->rowCount() > 0;
        if ($revoked) {
            if ($this->currentToken !== null && (int) $this->currentToken['id'] === $tokenId) {
                $this->currentToken = null;
            }
            $this->audit?->record('mobile.token_revoked', 'ok', $clientIp, 'token:' . $tokenId);
        }
        return $revoked;
    }

    public function revokeAllTokens(string $clientIp = '127.0.0.1'): int
    {
        $nowUtc = gmdate('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare('UPDATE `api_tokens` SET revoked_at = :now WHERE revoked_at IS NULL');
        $stmt->execute([':now' => $nowUtc]);
        $count = $stmt->rowCount();
        $this->currentToken = null;
        $this->audit?->record('mobile.tokens_revoked_all', 'ok', $clientIp, 'api_tokens', ['count' => $count]);
        return $count;
    }

    public function pruneStaleTokens(?int $now = null): int
    {
        $cutoff = gmdate('Y-m-d H:i:s', ($now ?? time()) - (30 * 86400));
        $stmt = $this->pdo->prepare(
            'DELETE FROM `api_tokens`
             WHERE (revoked_at IS NOT NULL AND revoked_at <= :cutoff_revoked)
                OR expires_at <= :cutoff_expired'
        );
        $stmt->execute([
            ':cutoff_revoked' => $cutoff,
            ':cutoff_expired' => $cutoff,
        ]);
        return $stmt->rowCount();
    }

    public function hashToken(string $rawToken): string
    {
        $key = $this->config->appKey();
        if ($key === '') {
            $key = 'mythos-mobile-token-v1';
        }
        return hash_hmac('sha256', $rawToken, $key);
    }

    private static function sanitizeText(string $value, int $maxLen, string $fallback): string
    {
        $clean = preg_replace('/[\x00-\x1F\x7F]+/', ' ', trim($value)) ?? '';
        $clean = trim($clean);
        if ($clean === '') {
            return $fallback;
        }
        return mb_substr($clean, 0, $maxLen, 'UTF-8');
    }

    private static function sanitizeNullableText(string $value, int $maxLen): ?string
    {
        $clean = preg_replace('/[\x00-\x1F\x7F]+/', ' ', trim($value)) ?? '';
        $clean = trim($clean);
        return $clean !== '' ? mb_substr($clean, 0, $maxLen, 'UTF-8') : null;
    }

    private static function sanitizePlatform(string $platform): string
    {
        $lower = strtolower(trim($platform));
        return in_array($lower, ['android', 'ios', 'desktop', 'cli'], true) ? $lower : 'android';
    }

    private static function parseUtcTimestamp(string $raw): ?int
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($trimmed, new \DateTimeZone('UTC')))->getTimestamp();
        } catch (Throwable) {
            return null;
        }
    }
}
