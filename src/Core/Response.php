<?php

declare(strict_types=1);

namespace Mythos\Core;

final class Response
{
    private static ?string $extraConnectSrc = null;

    private int $status;
    /** @var array<string, string> */
    private array $headers;
    private string $body;

    public static function setExtraConnectSrc(?string $origin): void
    {
        self::$extraConnectSrc = ($origin !== null && $origin !== '') ? $origin : null;
    }

    /**
     * @param array<string, string> $headers
     */
    public function __construct(int $status, string $body = '', array $headers = [])
    {
        $this->status = $status;
        $this->body = $body;
        $this->headers = array_merge(self::defaultSecurityHeaders(), $headers);
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($status, $html, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function json(array $data, int $status = 200): self
    {
        $encoded = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return new self($status, $encoded !== false ? $encoded : '{}', [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
        ]);
    }

    public static function redirect(string $location, int $status = 302): self
    {
        return new self($status, '', [
            'Location' => $location,
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
        ]);
    }

    public static function noContent(): self
    {
        return new self(204, '', [
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * @param array<string, string> $extraHeaders
     */
    public static function binary(string $bytes, string $contentType, array $extraHeaders = [], int $status = 200): self
    {
        $headers = array_merge([
            'Content-Type' => $contentType,
            'Content-Length' => (string) strlen($bytes),
            'Cache-Control' => 'private, no-store',
        ], $extraHeaders);
        return new self($status, $bytes, $headers);
    }

    /**
     * @param array<string, string> $extraHeaders
     */
    public static function notModified(array $extraHeaders = []): self
    {
        return new self(304, '', $extraHeaders);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        return $this->body;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    public function header(string $name): ?string
    {
        foreach ($this->headers as $k => $v) {
            if (strcasecmp($k, $name) === 0) {
                return $v;
            }
        }
        return null;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header("{$name}: {$value}");
            }
        }
        echo $this->body;
    }

    /**
     * @return array<string, string>
     */
    private static function defaultSecurityHeaders(): array
    {
        $connectSrc = "'self'";
        if (self::$extraConnectSrc !== null) {
            $connectSrc .= ' ' . self::$extraConnectSrc;
        }

        return [
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
            'Content-Security-Policy' =>
                "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data: blob:; font-src 'self'; connect-src {$connectSrc}; frame-ancestors 'none'; base-uri 'self'; form-action 'self'",
        ];
    }
}
