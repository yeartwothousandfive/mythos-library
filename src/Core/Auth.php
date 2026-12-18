<?php

declare(strict_types=1);

namespace Mythos\Core;

use Mythos\Config\Config;
use PDO;

final class Auth
{
    private const COOKIE_NAME = 'mythos_session';

    private Config $config;
    private PDO $pdo;
    private RateLimiter $rateLimiter;

    public function __construct(Config $config, PDO $pdo, RateLimiter $rateLimiter)
    {
        $this->config = $config;
        $this->pdo = $pdo;
        $this->rateLimiter = $rateLimiter;
    }

    public function startSession(bool $isHttps): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $handler = new DbSessionHandler($this->pdo, $this->config->sessionIdleSeconds());
        session_set_save_handler($handler, true);

        session_name(self::COOKIE_NAME);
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

    public function isAuthenticated(): bool
    {
        if (($_SESSION['authenticated'] ?? false) !== true) {
            return false;
        }

        $lastActivity = (int) ($_SESSION['last_activity'] ?? 0);
        if ($lastActivity <= 0 || (time() - $lastActivity) > $this->config->sessionIdleSeconds()) {
            $this->lock();
            return false;
        }

        $_SESSION['last_activity'] = time();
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

        $lockedSeconds = $this->rateLimiter->remainingLockoutSeconds();
        if ($lockedSeconds > 0) {
            return [
                'ok' => false,
                'reason' => 'locked',
                'locked_seconds' => $lockedSeconds,
            ];
        }

        $pin = trim($pin);
        $validFormat = preg_match('/^\d{6}$/', $pin) === 1;
        $verified = $validFormat && password_verify($pin, $pinHash);

        if (!$verified) {
            $failure = $this->rateLimiter->recordFailure($clientIp);
            // Small randomized delay slows automated guessing without harming UX
            usleep(random_int(150000, 350000));

            if ($failure['locked_seconds'] > 0) {
                return [
                    'ok' => false,
                    'reason' => 'locked',
                    'locked_seconds' => $failure['locked_seconds'],
                ];
            }

            return [
                'ok' => false,
                'reason' => 'invalid_pin',
                'attempts_until_lock' => $failure['attempts_until_lock'],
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
            preg_match('/[\r\n\x00]/', $next) === 1
        ) {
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
