<?php

declare(strict_types=1);

namespace Mythos\Config;

final class Config
{
    /** @var list<string> */
    public const DEFAULT_TRUSTED_PROXIES = [
        '127.0.0.1',
        '::1',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '172.16.0.0/12',
        '192.168.0.0/16',
        'fc00::/7',
    ];

    /** @var array<string, string> */
    private array $values;
    private string $rootDir;
    private bool $useAmbientEnv;

    /**
     * @param array<string, string> $values
     */
    private function __construct(string $rootDir, array $values, bool $useAmbientEnv = true)
    {
        $this->rootDir = $rootDir;
        $this->values = $values;
        $this->useAmbientEnv = $useAmbientEnv;
    }

    public static function load(string $rootDir): self
    {
        $fileValues = self::parseDotEnv($rootDir . '/.env');
        $merged = $fileValues;

        // Real process/hosting environment variables always take precedence over .env
        foreach ($_ENV as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $merged[$k] = $v;
            }
        }
        foreach ($_SERVER as $k => $v) {
            if (is_string($k) && is_string($v) && !str_starts_with($k, 'HTTP_') && !isset($merged[$k])) {
                $merged[$k] = $v;
            }
        }

        return new self($rootDir, $merged, true);
    }

    /**
     * @param array<string, string> $overrides
     */
    public static function fromArray(string $rootDir, array $overrides): self
    {
        return new self($rootDir, $overrides, false);
    }

    public function get(string $key, string $default = ''): string
    {
        if ($this->useAmbientEnv) {
            $envVal = getenv($key);
            if (is_string($envVal) && $envVal !== '') {
                return $envVal;
            }
        }
        return $this->values[$key] ?? $default;
    }

    public function rootDir(): string
    {
        return $this->rootDir;
    }

    public function appEnv(): string
    {
        return strtolower($this->get('APP_ENV', 'production'));
    }

    public function isProduction(): bool
    {
        return $this->appEnv() === 'production';
    }

    public function appUrl(): string
    {
        return rtrim($this->get('APP_URL', 'http://localhost:8080'), '/');
    }

    public function appKey(): string
    {
        return $this->get('APP_KEY', '');
    }

    public function isStrongAppKey(): bool
    {
        $key = trim($this->appKey());
        if (strlen($key) < 32) {
            return false;
        }
        $lower = strtolower($key);
        if (
            str_contains($lower, 'replace_with') ||
            str_contains($lower, 'changeme') ||
            str_contains($lower, 'example') ||
            str_contains($lower, 'default')
        ) {
            return false;
        }
        return true;
    }

    public function autoMigrate(): bool
    {
        $raw = trim($this->get('AUTO_MIGRATE', ''));
        if ($raw === '') {
            return $this->isProduction();
        }
        return in_array(strtolower($raw), ['1', 'true', 'yes', 'on'], true);
    }

    public function forceHttps(): bool
    {
        $raw = $this->get('FORCE_HTTPS', '');
        if ($raw === '') {
            return $this->isProduction();
        }
        return in_array(strtolower(trim($raw)), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Returns the decoded password hash from PIN_HASH_B64, or null if not configured/invalid.
     */
    public function pinHash(): ?string
    {
        $b64 = trim($this->get('PIN_HASH_B64', ''));
        if ($b64 === '') {
            return null;
        }

        $decoded = base64_decode($b64, true);
        if ($decoded === false || !str_starts_with($decoded, '$')) {
            return null;
        }

        return $decoded;
    }

    public function sessionIdleMinutes(): int
    {
        $minutes = (int) $this->get('SESSION_IDLE_MINUTES', '15');
        return max(1, min(240, $minutes));
    }

    public function sessionIdleSeconds(): int
    {
        return $this->sessionIdleMinutes() * 60;
    }

    public function sessionMaxHours(): int
    {
        $hours = (int) $this->get('SESSION_MAX_HOURS', '24');
        return max(1, min(168, $hours));
    }

    public function sessionMaxSeconds(): int
    {
        return $this->sessionMaxHours() * 3600;
    }

    public function mobileTokenTtlDays(): int
    {
        $days = (int) $this->get('MOBILE_TOKEN_TTL_DAYS', '90');
        return max(1, min(365, $days));
    }

    public function mobileTokenTtlSeconds(): int
    {
        return $this->mobileTokenTtlDays() * 86400;
    }

    /**
     * Trusted reverse-proxy IPs/CIDRs allowed to supply X-Forwarded-* headers.
     * Defaults to RFC 1918 + RFC 6598 CGNAT (Render/cloud load balancers) + loopback
     * while preventing direct public-internet clients from spoofing forwarded headers.
     *
     * @return list<string>
     */
    public function trustedProxies(): array
    {
        $raw = trim($this->get('TRUSTED_PROXIES', ''));
        if ($raw === '') {
            return self::DEFAULT_TRUSTED_PROXIES;
        }
        if (strtolower($raw) === 'none') {
            return [];
        }
        $list = [];
        foreach (preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $entry) {
            $clean = trim($entry, " \t\n\r\0\x0B\"'");
            if ($clean !== '') {
                $list[] = $clean;
            }
        }
        return $list;
    }

    /**
     * Only trust CF-Connecting-IP / True-Client-IP when explicitly fronted by Cloudflare.
     */
    public function trustCloudflareHeaders(): bool
    {
        $val = strtolower(trim($this->get('TRUST_CLOUDFLARE_HEADERS', 'false')));
        return in_array($val, ['1', 'true', 'yes', 'on'], true);
    }

    public function isConfiguredPublicAppUrl(): bool
    {
        $url = strtolower($this->appUrl());
        if (!str_starts_with($url, 'http://') && !str_starts_with($url, 'https://')) {
            return false;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        return $host !== '' && !in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    }

    public function dbHost(): string
    {
        $raw = trim($this->get('DB_HOST', '127.0.0.1'));
        // Gracefully handle accidental "host:port" values pasted into DB_HOST
        if (str_contains($raw, ':') && !str_starts_with($raw, '[')) {
            $parts = explode(':', $raw, 2);
            if (ctype_digit($parts[1])) {
                return $parts[0];
            }
        }
        return $raw;
    }

    public function dbPort(): int
    {
        $explicit = trim($this->get('DB_PORT', ''));
        if ($explicit !== '' && ctype_digit($explicit)) {
            return (int) $explicit;
        }
        $rawHost = trim($this->get('DB_HOST', ''));
        if (str_contains($rawHost, ':') && !str_starts_with($rawHost, '[')) {
            $parts = explode(':', $rawHost, 2);
            if (ctype_digit($parts[1])) {
                return (int) $parts[1];
            }
        }
        return 3306;
    }

    public function dbName(): string
    {
        return $this->get('DB_NAME', 'mythos_library');
    }

    public function dbUser(): string
    {
        return $this->get('DB_USER', 'mythos');
    }

    public function dbPass(): string
    {
        return $this->get('DB_PASS', '');
    }

    public function dbSslCa(): string
    {
        return trim($this->get('DB_SSL_CA', ''), " \t\n\r\0\x0B\"'");
    }

    public function requiresDbTls(): bool
    {
        $configured = strtolower($this->dbSslCa());
        if (in_array($configured, ['0', 'false', 'off', 'disable', 'disabled'], true)) {
            return false;
        }
        return $configured !== ''
            || $this->dbPort() === 4000
            || str_contains(strtolower($this->dbHost()), 'tidbcloud.com');
    }

    /**
     * Resolves the TLS CA bundle path for TiDB Cloud Starter / MySQL TLS connections.
     * Auto-detects the system CA bundle when DB_SSL_CA is "system"/"auto"/"true",
     * when connecting on TiDB port 4000, or when DB_HOST targets tidbcloud.com.
     */
    public function resolveDbSslCa(): string
    {
        $configured = $this->dbSslCa();
        $lower = strtolower($configured);

        if (in_array($lower, ['0', 'false', 'off', 'disable', 'disabled'], true)) {
            return '';
        }

        if (
            $configured !== ''
            && !in_array($lower, ['system', 'auto', 'true', '1', 'require', 'required'], true)
            && is_file($configured)
            && is_readable($configured)
        ) {
            return $configured;
        }

        if (!$this->requiresDbTls()) {
            return '';
        }

        $candidates = [
            '/etc/ssl/certs/ca-certificates.crt',
            '/etc/pki/tls/certs/ca-bundle.crt',
            '/etc/ssl/cert.pem',
            '/etc/ssl/ca-bundle.pem',
        ];
        foreach ($candidates as $path) {
            if (is_file($path) && is_readable($path)) {
                return $path;
            }
        }

        return $configured !== '' && !in_array($lower, ['system', 'auto', 'true', '1', 'require', 'required'], true)
            ? $configured
            : '';
    }

    public function r2Endpoint(): string
    {
        return \Mythos\Storage\R2Storage::normalizeEndpoint(
            $this->get('R2_ENDPOINT', ''),
            $this->r2Bucket()
        );
    }

    public function r2Bucket(): string
    {
        return trim($this->get('R2_BUCKET', ''), " \t\n\r\0\x0B\"'/");
    }

    public function r2AccessKeyId(): string
    {
        return trim($this->get('R2_ACCESS_KEY_ID', ''), " \t\n\r\0\x0B\"'");
    }

    public function r2SecretAccessKey(): string
    {
        return trim($this->get('R2_SECRET_ACCESS_KEY', ''), " \t\n\r\0\x0B\"'");
    }

    public function isR2Configured(): bool
    {
        return $this->r2Endpoint() !== ''
            && $this->r2Bucket() !== ''
            && $this->r2AccessKeyId() !== ''
            && $this->r2SecretAccessKey() !== '';
    }

    public function r2Origin(): ?string
    {
        $endpoint = $this->r2Endpoint();
        if ($endpoint === '') {
            return null;
        }
        $parts = parse_url($endpoint);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        $origin = strtolower((string) $parts['scheme']) . '://' . strtolower((string) $parts['host']);
        if (!empty($parts['port'])) {
            $origin .= ':' . (int) $parts['port'];
        }
        return $origin;
    }

    public function r2MaxStorageBytes(): int
    {
        $bytes = (int) $this->get('R2_MAX_STORAGE_BYTES', '10200547328');
        return max(1048576, $bytes); // At least 1 MB (allows smaller caps in tests/dev)
    }

    public function maxUploadMb(): int
    {
        $mb = (int) $this->get('MAX_UPLOAD_MB', '200');
        return max(1, min(1024, $mb));
    }

    public function maxUploadBytes(): int
    {
        return $this->maxUploadMb() * 1024 * 1024;
    }

    public function maxCoverBytes(): int
    {
        return 5 * 1024 * 1024; // 5 MB max for cover images
    }

    public function telegramBotToken(): string
    {
        return trim($this->get('TELEGRAM_BOT_TOKEN', ''), " \t\n\r\0\x0B\"'");
    }

    /**
     * Parses TELEGRAM_ALLOWED_USER_ID (or TELEGRAM_ALLOWED_USER_IDS) into positive integer Telegram user IDs.
     *
     * @return list<int>
     */
    public function telegramAllowedUserIds(): array
    {
        $raw = trim($this->get('TELEGRAM_ALLOWED_USER_ID', ''));
        if ($raw === '') {
            $raw = trim($this->get('TELEGRAM_ALLOWED_USER_IDS', ''));
        }
        if ($raw === '') {
            return [];
        }

        $ids = [];
        foreach (preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            $clean = trim($part, " \t\n\r\0\x0B\"'");
            if ($clean !== '' && ctype_digit($clean)) {
                $id = (int) $clean;
                if ($id > 0 && !in_array($id, $ids, true)) {
                    $ids[] = $id;
                }
            }
        }
        return $ids;
    }

    public function isTelegramAllowedUser(int $userId): bool
    {
        return $userId > 0 && in_array($userId, $this->telegramAllowedUserIds(), true);
    }

    public function hasCustomTelegramWebhookSecret(): bool
    {
        $raw = trim($this->get('TELEGRAM_WEBHOOK_SECRET', ''), " \t\n\r\0\x0B\"'");
        return $raw !== '';
    }

    /**
     * Returns the Telegram webhook secret token (1-256 chars, [A-Za-z0-9_-]).
     * Uses TELEGRAM_WEBHOOK_SECRET when set, or deterministically derives a strong 64-char hex secret from APP_KEY.
     */
    public function telegramWebhookSecret(): string
    {
        $raw = trim($this->get('TELEGRAM_WEBHOOK_SECRET', ''), " \t\n\r\0\x0B\"'");
        if ($raw !== '') {
            return preg_match('/^[A-Za-z0-9_-]{1,256}$/', $raw) === 1 ? $raw : '';
        }

        if ($this->isStrongAppKey()) {
            return hash_hmac('sha256', 'mythos-telegram-webhook-v1', $this->appKey());
        }

        return '';
    }

    public function isTelegramConfigured(): bool
    {
        return $this->telegramBotToken() !== ''
            && $this->telegramAllowedUserIds() !== []
            && $this->telegramWebhookSecret() !== '';
    }

    public function telegramWebhookUrl(): string
    {
        return $this->appUrl() . '/webhook/telegram';
    }

    /**
     * @return array<string, string>
     */
    private static function parseDotEnv(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            return [];
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return [];
        }

        $result = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            $pos = strpos($trimmed, '=');
            if ($pos === false) {
                continue;
            }

            $key = trim(substr($trimmed, 0, $pos));
            $val = trim(substr($trimmed, $pos + 1));

            if (
                strlen($val) >= 2 &&
                (($val[0] === '"' && $val[-1] === '"') || ($val[0] === "'" && $val[-1] === "'"))
            ) {
                $val = substr($val, 1, -1);
            }

            if ($key !== '') {
                $result[$key] = $val;
            }
        }

        return $result;
    }
}
