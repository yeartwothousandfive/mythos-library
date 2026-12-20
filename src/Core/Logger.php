<?php

declare(strict_types=1);

namespace Mythos\Core;

/**
 * Lightweight structured JSON logger (stderr via error_log) with request correlation IDs
 * and automatic secret redaction so PINs, tokens, and API keys never reach logs.
 */
final class Logger
{
    private static string $requestId = '';

    /** @var list<string> */
    private static array $registeredSecrets = [];

    public static function initRequestId(?string $incoming = null): string
    {
        $clean = is_string($incoming) ? trim($incoming) : '';
        if ($clean !== '' && preg_match('/^[A-Za-z0-9._-]{8,64}$/', $clean) === 1) {
            self::$requestId = $clean;
            return self::$requestId;
        }

        try {
            self::$requestId = bin2hex(random_bytes(12));
        } catch (\Throwable) {
            self::$requestId = substr(hash('sha256', uniqid('req', true)), 0, 24);
        }

        return self::$requestId;
    }

    public static function requestId(): string
    {
        if (self::$requestId === '') {
            return self::initRequestId(null);
        }
        return self::$requestId;
    }

    /**
     * Registers runtime secret values to scrub automatically from any emitted log message.
     *
     * @param list<string> $secrets
     */
    public static function registerSecrets(array $secrets): void
    {
        $list = [];
        foreach ($secrets as $secret) {
            $trimmed = trim($secret);
            if (strlen($trimmed) >= 6) {
                $list[] = $trimmed;
                $encoded = rawurlencode($trimmed);
                if ($encoded !== $trimmed) {
                    $list[] = $encoded;
                }
            }
        }
        self::$registeredSecrets = array_values(array_unique($list));
    }

    public static function scrub(string $text): string
    {
        $clean = $text;
        foreach (self::$registeredSecrets as $secret) {
            if ($secret !== '' && str_contains($clean, $secret)) {
                $clean = str_replace($secret, '[REDACTED]', $clean);
            }
        }
        // Scrub Telegram bot URL patterns, Bearer/mobile tokens, SigV4 signatures, and session cookies
        $clean = preg_replace('/bot\d{5,}:[A-Za-z0-9_-]{20,}/', 'bot[REDACTED]', $clean) ?? $clean;
        $clean = preg_replace('/bot\d{5,}%3A[A-Za-z0-9_%-]{20,}/i', 'bot[REDACTED]', $clean) ?? $clean;
        $clean = preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/-]{16,}=*/i', 'Bearer [REDACTED]', $clean) ?? $clean;
        $clean = preg_replace('/\bmythos_m1_[a-f0-9]{16,}\b/i', 'mythos_m1_[REDACTED]', $clean) ?? $clean;
        $clean = preg_replace('/(X-Amz-Signature=)[^&\s"\']+/i', '$1[REDACTED]', $clean) ?? $clean;
        $clean = preg_replace('/(X-Amz-Credential=)[^&\s"\']+/i', '$1[REDACTED]', $clean) ?? $clean;
        $clean = preg_replace('/((?:__Host-)?mythos_session=)[^;\s"\']+/i', '$1[REDACTED]', $clean) ?? $clean;
        return $clean;
    }

    /**
     * Emits a single-line JSON log record to stderr (captured by Docker / Render / systemd).
     *
     * @param array<string, mixed> $context
     */
    public static function log(string $level, string $event, string $message = '', array $context = []): void
    {
        $record = [
            'ts' => gmdate('Y-m-d\TH:i:s\Z'),
            'level' => strtolower($level),
            'event' => $event,
            'request_id' => self::requestId(),
        ];

        if ($message !== '') {
            $record['message'] = self::scrub($message);
        }

        if ($context !== []) {
            $safeContext = [];
            foreach ($context as $key => $val) {
                if (is_string($val)) {
                    $safeContext[$key] = self::scrub($val);
                } elseif (is_int($val) || is_float($val) || is_bool($val) || $val === null) {
                    $safeContext[$key] = $val;
                } else {
                    $scrubbedVal = self::scrubRecursive($val);
                    $encoded = json_encode($scrubbedVal, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    $safeContext[$key] = $encoded !== false ? self::scrub($encoded) : '[unserializable]';
                }
            }
            $record['context'] = $safeContext;
        }

        $json = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json !== false) {
            error_log('[Mythos] ' . $json);
        }
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function scrubRecursive(mixed $value): mixed
    {
        if (is_string($value)) {
            return self::scrub($value);
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::scrubRecursive($v);
            }
            return $out;
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function info(string $event, string $message = '', array $context = []): void
    {
        self::log('info', $event, $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function warning(string $event, string $message = '', array $context = []): void
    {
        self::log('warning', $event, $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function error(string $event, string $message = '', array $context = []): void
    {
        self::log('error', $event, $message, $context);
    }
}
