<?php

declare(strict_types=1);

namespace Mythos\Core;

use Mythos\Config\Config;
use PDO;

final class Auth
{
    private const COOKIE_NAME = 'mythos_session';
    private const HOST_COOKIE_NAME = '__Host-mythos_session';

    private Config $config;
    private PDO $pdo;
    private RateLimiter $rateLimiter;
    private ?AuditLogger $audit;

    public function __construct(Config $config, PDO $pdo, RateLimiter $rateLimiter, ?AuditLogger $audit = null)
    {
        $this->config = $config;
        $this->pdo = $pdo;
        $this->rateLimiter = $rateLimiter;
        $this->audit = $audit;
    }

    public function cookieName(bool $isHttps): string
    {
        return ($this->config->isProduction() && $isHttps) ? self::HOST_COOKIE_NAME : self::COOKIE_NAME;
    }

    public function startSession(bool $isHttps): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        // Enforce strict session mode and cookie-only IDs even on non-Docker PHP runtimes
        @ini_set('session.use_strict_mode', '1');
        @ini_set('session.use_only_cookies', '1');

        $handler = new DbSessionHandler($this->pdo, $this->config->sessionIdleSeconds());
        session_set_save_handler($handler, true);

        session_name($this->cookieName($isHttps));
        session_set_cookie_params([
            'lifetime' => 0, // Ephemeral session cookie (browser discards on close)
            'path' => '/',
            'domain' => '',
            'secure' => $this->config->isProduction() || $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();
    }

    public function isAuthenticated(?int $now = null): bool
    {
        if (($_SESSION['authenticated'] ?? false) !== true) {
            return false;
        }

        $now ??= time();
        $lastActivity = (int) ($_SESSION['last_activity'] ?? 0);
        if ($lastActivity <= 0 || ($now - $lastActivity) > $this->config->sessionIdleSeconds()) {
            $this->lock();
            return false;
        }

        // Enforce absolute maximum session lifetime even if kept alive by heartbeats
        $authenticatedAt = (int) ($_SESSION['authenticated_at'] ?? 0);
        if ($authenticatedAt > 0 && ($now - $authenticatedAt) > $this->config->sessionMaxSeconds()) {
            $this->lock();
            return false;
        }

        $_SESSION['last_activity'] = $now;
        return true;
    }

    public function touch(): void
    {
        if (($_SESSION['authenticated'] ?? false) === true) {
            $_SESSION['last_activity'] = time();
        }
    }

    public function remainingLockoutSeconds(): int
    {
        return $this->rateLimiter->remainingLockoutSeconds();
    }

    /**
     * Verifies a 6-digit PIN against PIN_HASH_B64 with DB-backed rate limiting.
     *
     * @return array{ok: bool, reason?: string, locked_seconds?: int, attempts_until_lock?: int}
     */
    public function attemptLogin(string $pin, string $clientIp): array
    {
        $pinHash = $this->config->pinHash();
        if ($pinHash === null) {
            return ['ok' => false, 'reason' => 'not_configured'];
        }

        // Per-IP burst filter before reserving a global attempt slot
        $ipBucket = $this->rateLimiter->consumeBucket('web_login', $clientIp, 20, 300);
        if (!$ipBucket['allowed']) {
            return [
                'ok' => false,
                'reason' => 'locked',
                'locked_seconds' => $ipBucket['retry_after'],
            ];
        }

        // Atomically reserve an attempt slot BEFORE running Argon2id to close concurrent brute-force races
        $attempt = $this->rateLimiter->reserveAttempt($clientIp);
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
                $attempt['locked_seconds'] > 0 ? 'auth.lockout' : 'auth.login_failed',
                'denied',
                $clientIp,
                null,
                [
                    'failed_count' => $attempt['failed_count'],
                    'locked_seconds' => $attempt['locked_seconds'],
                ]
            );
            // Small randomized delay slows automated guessing without harming UX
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

        // Reset lockout counter, opportunistically prune expired sessions, and regenerate session ID
        $this->rateLimiter->reset();
        try {
            $this->pruneExpiredSessions();
        } catch (\Throwable) {
            // Non-fatal maintenance sweep
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }

        $_SESSION = [
            'authenticated' => true,
            'authenticated_at' => time(),
            'last_activity' => time(),
        ];
        Csrf::regenerate();

        $this->audit?->record('auth.login', 'ok', $clientIp);

        return ['ok' => true];
    }

    /**
     * Immediately destroys the server-side DB session and expires the browser cookie.
     */
    public function lock(): void
    {
        $_SESSION = [];

        if (session_status() === PHP_SESSION_ACTIVE) {
            $params = session_get_cookie_params();
            if (!headers_sent()) {
                setcookie(
                    session_name(),
                    '',
                    [
                        'expires' => time() - 42000,
                        'path' => $params['path'] ?: '/',
                        'domain' => $params['domain'] ?: '',
                        'secure' => (bool) $params['secure'],
                        'httponly' => (bool) $params['httponly'],
                        'samesite' => $params['samesite'] ?: 'Lax',
                    ]
                );
            }
            session_destroy();
        }
    }

    /**
     * Restricts post-login redirect targets to safe internal paths only (blocks open redirects).
     */
    public static function sanitizeNextPath(?string $next): string
    {
        if ($next === null || $next === '') {
            return '/library';
        }

        $next = trim($next);
        if (
            !str_starts_with($next, '/') ||
            str_starts_with($next, '//') ||
            str_starts_with($next, '/\\') ||
            preg_match('/[\x00-\x1F\x7F\\\\]/', $next) === 1
        ) {
            return '/library';
        }

        $parsedScheme = parse_url($next, PHP_URL_SCHEME);
        $parsedHost = parse_url($next, PHP_URL_HOST);
        if ($parsedScheme !== null || $parsedHost !== null) {
            return '/library';
        }

        $pathOnly = (string) parse_url($next, PHP_URL_PATH);
        $blocked = ['/', '/login', '/logout', '/lock', '/heartbeat', '/health'];
        if ($pathOnly === '' || in_array($pathOnly, $blocked, true)) {
            return '/library';
        }

        return $next;
    }

    /**
     * Removes expired session rows from the database so ephemeral hosts don't accumulate stale rows.
     */
    public function pruneExpiredSessions(?int $now = null): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM `sessions` WHERE `expires_at` <= :now');
        $stmt->execute(['now' => $now ?? time()]);
        return $stmt->rowCount();
    }
}
