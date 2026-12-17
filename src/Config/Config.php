<?php

declare(strict_types=1);

namespace Mythos\Config;

final class Config
{
    /** @var array<string, string> */
    private array $values;
    private string $rootDir;

    /**
     * @param array<string, string> $values
     */
    private function __construct(string $rootDir, array $values)
    {
        $this->rootDir = $rootDir;
        $this->values = $values;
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
            if (is_string($k) && is_string($v) && !isset($merged[$k])) {
                $merged[$k] = $v;
            }
        }

        return new self($rootDir, $merged);
    }

    /**
     * @param array<string, string> $overrides
     */
    public static function fromArray(string $rootDir, array $overrides): self
    {
        return new self($rootDir, $overrides);
    }

    public function get(string $key, string $default = ''): string
    {
        $envVal = getenv($key);
        if (is_string($envVal) && $envVal !== '') {
            return $envVal;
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

    public function dbHost(): string
    {
        return $this->get('DB_HOST', '127.0.0.1');
    }

    public function dbPort(): int
    {
        return (int) $this->get('DB_PORT', '3306');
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
        return trim($this->get('DB_SSL_CA', ''));
    }

    public function r2MaxStorageBytes(): int
    {
        $bytes = (int) $this->get('R2_MAX_STORAGE_BYTES', '10200547328');
        return max(104857600, $bytes); // At least 100 MB
    }

    public function maxUploadMb(): int
    {
        $mb = (int) $this->get('MAX_UPLOAD_MB', '200');
        return max(1, min(1024, $mb));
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
