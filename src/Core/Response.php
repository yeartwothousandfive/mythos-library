<?php

declare(strict_types=1);

namespace Mythos\Core;

final class Response
{
    private static ?string $extraConnectSrc = null;
    private static bool $productionHttps = false;

    private int $status;
    /** @var array<string, string> */
    private array $headers;
    private string $body;
    private ?string $filePath = null;

    public static function setExtraConnectSrc(?string $origin): void
    {
        self::$extraConnectSrc = ($origin !== null && $origin !== '') ? $origin : null;
    }

    public static function setProductionHttps(bool $enabled): void
    {
        self::$productionHttps = $enabled;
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
     * Streams a file from disk without loading its full bytes into PHP memory.
     *
     * @param array<string, string> $extraHeaders
     */
    public static function file(string $filePath, string $contentType, array $extraHeaders = [], int $status = 200): self
    {
        $size = is_file($filePath) ? @filesize($filePath) : false;
        $headers = array_merge([
            'Content-Type' => $contentType,
            'Cache-Control' => 'private, no-store',
        ], $extraHeaders);
        if (is_int($size) && $size >= 0 && !isset($headers['Content-Length'])) {
            $headers['Content-Length'] = (string) $size;
        }
        $resp = new self($status, '', $headers);
        $resp->filePath = $filePath;
        return $resp;
    }

    /**
     * @param array<string, string> $extraHeaders
     */
    public static function notModified(array $extraHeaders = []): self
    {
        return new self(304, '', $extraHeaders);
    }

    /**
     * Returns this response with a header replaced or added (used for per-page CSP overrides).
     */
    public function withHeader(string $name, string $value): self
    {
        foreach (array_keys($this->headers) as $existing) {
            if (strcasecmp($existing, $name) === 0) {
                unset($this->headers[$existing]);
            }
        }
        $this->headers[$name] = $value;
        return $this;
    }

    /**
     * Content-Security-Policy for the built-in reader.
     *
     * Scripts remain restricted to same-origin files, which blocks any script embedded in an EPUB.
     * The reader additionally needs blob: frames/images/fonts for book sections, inline <style>
     * for foliate-js pagination, a PDF.js worker, and WebAssembly for PDF image decoders.
     */
    public static function readerContentSecurityPolicy(): string
    {
        $connectSrc = "'self' blob: data:";
        if (self::$extraConnectSrc !== null) {
            $connectSrc .= ' ' . self::$extraConnectSrc;
        }

        // frame-ancestors must be 'self' (not 'none') because Chromium/Android inherit the parent
        // document's CSP into blob: iframes created by foliate-js; 'none' blocks the reader from
        // embedding its own same-origin chapter blobs. External sites still cannot frame the reader.
        $csp = "default-src 'self'; script-src 'self' 'wasm-unsafe-eval'; style-src 'self' 'unsafe-inline' blob:; "
            . "img-src 'self' data: blob:; font-src 'self' data: blob:; media-src 'self' data: blob:; "
            . "frame-src 'self' blob:; worker-src 'self' blob:; object-src 'none'; connect-src {$connectSrc}; "
            . "frame-ancestors 'self'; base-uri 'self'; form-action 'self'";
        if (self::$productionHttps) {
            $csp .= '; upgrade-insecure-requests';
        }
        return $csp;
    }

    /**
     * Content-Security-Policy for /manage Upload Studio:
     * Keeps style-src strict ('self') while allowing same-origin PDF.js Web Worker + WASM
     * so the browser can render page 1 of uploaded PDFs into cover thumbnails client-side.
     */
    public static function manageContentSecurityPolicy(): string
    {
        $connectSrc = "'self' blob: data:";
        if (self::$extraConnectSrc !== null) {
            $connectSrc .= ' ' . self::$extraConnectSrc;
        }

        $csp = "default-src 'self'; script-src 'self' 'wasm-unsafe-eval'; style-src 'self'; "
            . "img-src 'self' data: blob:; font-src 'self'; worker-src 'self' blob:; object-src 'none'; "
            . "connect-src {$connectSrc}; frame-ancestors 'none'; base-uri 'self'; form-action 'self'";
        if (self::$productionHttps) {
            $csp .= '; upgrade-insecure-requests';
        }
        return $csp;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        if ($this->filePath !== null && $this->body === '' && is_file($this->filePath)) {
            $bytes = @file_get_contents($this->filePath);
            return is_string($bytes) ? $bytes : '';
        }
        return $this->body;
    }

    public function filePath(): ?string
    {
        return $this->filePath;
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
        if ($this->filePath !== null && is_file($this->filePath)) {
            $fp = @fopen($this->filePath, 'rb');
            if ($fp !== false) {
                while (!feof($fp)) {
                    $chunk = fread($fp, 65536);
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    echo $chunk;
                }
                fclose($fp);
            }
            return;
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

        $csp = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data: blob:; "
            . "font-src 'self'; object-src 'none'; connect-src {$connectSrc}; "
            . "frame-ancestors 'none'; base-uri 'self'; form-action 'self'";
        if (self::$productionHttps) {
            $csp .= '; upgrade-insecure-requests';
        }

        $headers = [
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=(), display-capture=(), browsing-topics=()',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive, nosnippet, noimageindex, notranslate, noai, noimageai',
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'X-Request-Id' => Logger::requestId(),
            'Content-Security-Policy' => $csp,
        ];

        if (self::$productionHttps) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }

        return $headers;
    }
}
