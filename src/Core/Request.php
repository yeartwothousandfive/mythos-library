<?php

declare(strict_types=1);

namespace Mythos\Core;

use Mythos\Config\Config;

final class Request
{
    private string $method;
    private string $path;
    /** @var array<string, mixed> */
    private array $query;
    /** @var array<string, mixed> */
    private array $post;
    /** @var array<string, mixed> */
    private array $files;
    /** @var array<string, string> */
    private array $headers;
    private string $clientIp;
    private bool $isHttps;
    private ?string $rawBody;

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     * @param array<string, string> $headers
     * @param array<string, mixed> $files
     */
    public function __construct(
        string $method,
        string $path,
        array $query = [],
        array $post = [],
        array $headers = [],
        string $clientIp = '127.0.0.1',
        bool $isHttps = false,
        ?string $rawBody = null,
        array $files = []
    ) {
        $this->method = strtoupper($method);
        $this->path = $path === '' ? '/' : $path;
        $this->query = $query;
        $this->post = $post;
        $this->headers = array_change_key_case($headers, CASE_LOWER);
        $this->clientIp = $clientIp;
        $this->isHttps = $isHttps;
        $this->rawBody = $rawBody;
        $this->files = $files;
    }

    /**
     * @param list<string>|null $trustedProxies Optional list of trusted proxy IPs/CIDRs (defaults to RFC1918 + loopback)
     */
    public static function fromGlobals(?array $trustedProxies = null, bool $trustCloudflare = false): self
    {
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?: '/');
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_') && is_string($value)) {
                $headerName = str_replace('_', '-', strtolower(substr($key, 5)));
                $headers[$headerName] = $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE']) && is_string($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }
        if (isset($_SERVER['CONTENT_LENGTH']) && is_string($_SERVER['CONTENT_LENGTH'])) {
            $headers['content-length'] = $_SERVER['CONTENT_LENGTH'];
        }
        // Preserve Authorization across Apache mod_rewrite, CGI/FastCGI, and mod_php
        if (!isset($headers['authorization']) || trim($headers['authorization']) === '') {
            $redirectAuth = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
            if (is_string($redirectAuth) && trim($redirectAuth) !== '') {
                $headers['authorization'] = $redirectAuth;
            } elseif (function_exists('getallheaders')) {
                $allHeaders = @getallheaders();
                if (is_array($allHeaders)) {
                    foreach ($allHeaders as $hKey => $hVal) {
                        if (is_string($hKey) && is_string($hVal) && strcasecmp($hKey, 'Authorization') === 0 && trim($hVal) !== '') {
                            $headers['authorization'] = $hVal;
                            break;
                        }
                    }
                }
            }
        }

        $remoteAddr = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $proxies = $trustedProxies ?? Config::DEFAULT_TRUSTED_PROXIES;
        $fromTrustedProxy = self::isTrustedProxy($remoteAddr, $proxies);

        $forwardedProto = strtolower(trim(explode(',', $headers['x-forwarded-proto'] ?? '', 2)[0]));
        $isHttps = (
            (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
            ($fromTrustedProxy && $forwardedProto === 'https')
        );

        $clientIp = self::extractClientIp($remoteAddr, $headers, $proxies, $trustCloudflare);

        return new self($method, $path, $_GET, $_POST, $headers, $clientIp, $isHttps, null, $_FILES);
    }

    /**
     * Resolves the client IP safely behind Render / Cloudflare reverse proxies.
     * Forwarded headers are ONLY honored when `$remoteAddr` matches `$trustedProxies`
     * (blocking direct-connection IP spoofing). Cloudflare headers are only trusted when
     * explicitly enabled via `TRUST_CLOUDFLARE_HEADERS=true`.
     *
     * @param array<string, string> $headers Lowercased header map
     * @param list<string>|null $trustedProxies
     */
    public static function extractClientIp(
        string $remoteAddr,
        array $headers,
        ?array $trustedProxies = null,
        bool $trustCloudflare = false
    ): string {
        $remoteAddr = trim($remoteAddr) !== '' ? trim($remoteAddr) : '127.0.0.1';
        $validRemote = filter_var($remoteAddr, FILTER_VALIDATE_IP) !== false ? $remoteAddr : '127.0.0.1';

        $proxies = $trustedProxies ?? Config::DEFAULT_TRUSTED_PROXIES;
        if (!self::isTrustedProxy($validRemote, $proxies)) {
            return $validRemote;
        }

        if ($trustCloudflare) {
            foreach (['cf-connecting-ip', 'true-client-ip'] as $edgeHeader) {
                if (!empty($headers[$edgeHeader])) {
                    $candidate = trim($headers[$edgeHeader]);
                    if (filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                        return $candidate;
                    }
                }
            }
        }

        if (!empty($headers['x-forwarded-for'])) {
            $parts = array_reverse(array_map('trim', explode(',', $headers['x-forwarded-for'])));
            $fallbackValid = null;
            foreach ($parts as $candidate) {
                if (filter_var($candidate, FILTER_VALIDATE_IP) === false) {
                    continue;
                }
                if ($fallbackValid === null) {
                    $fallbackValid = $candidate;
                }
                if (!self::isTrustedProxy($candidate, $proxies)) {
                    return $candidate;
                }
            }
            if ($fallbackValid !== null) {
                return $fallbackValid;
            }
        }

        return $validRemote;
    }

    /**
     * Checks whether `$ip` matches any IP, CIDR block, or `*` wildcard in `$trustedProxies`.
     *
     * @param list<string> $trustedProxies
     */
    public static function isTrustedProxy(string $ip, array $trustedProxies): bool
    {
        if ($trustedProxies === [] || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        // Unwrap IPv4-mapped IPv6 addresses (e.g. ::ffff:10.0.0.1) so IPv4 CIDRs match reliably
        if (str_starts_with(strtolower($ip), '::ffff:')) {
            $mappedV4 = substr($ip, 7);
            if (filter_var($mappedV4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $ip = $mappedV4;
            }
        }

        $ipBin = @inet_pton($ip);
        if ($ipBin === false) {
            return false;
        }

        foreach ($trustedProxies as $rule) {
            $rule = trim($rule);
            if ($rule === '*') {
                return true;
            }
            if (!str_contains($rule, '/')) {
                $ruleBin = @inet_pton($rule);
                if ($ruleBin !== false && $ruleBin === $ipBin) {
                    return true;
                }
                continue;
            }

            [$subnet, $bitsRaw] = explode('/', $rule, 2);
            if (!ctype_digit($bitsRaw)) {
                continue;
            }
            $subnetBin = @inet_pton($subnet);
            if ($subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
                continue;
            }

            $bits = (int) $bitsRaw;
            $maxBits = strlen($ipBin) * 8;
            if ($bits < 0 || $bits > $maxBits) {
                continue;
            }

            $fullBytes = intdiv($bits, 8);
            $remBits = $bits % 8;
            if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
                continue;
            }
            if ($remBits > 0) {
                $mask = (0xFF << (8 - $remBits)) & 0xFF;
                if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($subnetBin[$fullBytes]) & $mask)) {
                    continue;
                }
            }
            return true;
        }

        return false;
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function fullPathWithQuery(): string
    {
        if ($this->query === []) {
            return $this->path;
        }
        return $this->path . '?' . http_build_query($this->query);
    }

    public function query(string $key, ?string $default = null): ?string
    {
        $val = $this->query[$key] ?? null;
        return is_string($val) ? $val : $default;
    }

    public function post(string $key, ?string $default = null): ?string
    {
        $val = $this->post[$key] ?? null;
        return is_string($val) ? $val : $default;
    }

    /**
     * Returns an array of scalar string values from a multi-value POST field (e.g. checkboxes).
     *
     * @return list<string>
     */
    public function postArray(string $key): array
    {
        $val = $this->post[$key] ?? null;
        if (!is_array($val)) {
            return [];
        }
        $out = [];
        foreach ($val as $item) {
            if (is_string($item) || is_int($item)) {
                $out[] = (string) $item;
            }
        }
        return $out;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    /**
     * Extracts the raw token from an `Authorization: Bearer <token>` header, if present.
     */
    public function bearerToken(): ?string
    {
        $auth = trim((string) ($this->header('authorization') ?? ''));
        if ($auth === '' || preg_match('/^Bearer\s+(\S+)$/i', $auth, $m) !== 1) {
            return null;
        }
        $token = trim($m[1]);
        return $token !== '' ? $token : null;
    }

    public function clientIp(): string
    {
        return $this->clientIp;
    }

    public function isHttps(): bool
    {
        return $this->isHttps;
    }

    public function expectsJson(): bool
    {
        $accept = strtolower($this->header('accept', '') ?? '');
        $xrw = strtolower($this->header('x-requested-with', '') ?? '');
        return str_contains($accept, 'application/json')
            || $xrw === 'fetch'
            || str_starts_with($this->path, '/api/');
    }

    public function rawBody(?int $maxBytes = null): string
    {
        if ($this->rawBody === null) {
            $raw = $maxBytes !== null
                ? file_get_contents('php://input', false, null, 0, $maxBytes + 1)
                : file_get_contents('php://input');
            $this->rawBody = is_string($raw) ? $raw : '';
        }
        return $this->rawBody;
    }

    /**
     * Streams the request body directly into a local file without loading large uploads into RAM.
     * Returns written byte count, or -1 if the body exceeded `$maxBytes` (or -2 on I/O error).
     */
    public function streamBodyToFile(string $destPath, int $maxBytes): int
    {
        if ($this->rawBody !== null) {
            $len = strlen($this->rawBody);
            if ($len > $maxBytes) {
                return -1;
            }
            return file_put_contents($destPath, $this->rawBody) === false ? -2 : $len;
        }

        $in = @fopen('php://input', 'rb');
        if ($in === false) {
            return -2;
        }
        $out = @fopen($destPath, 'wb');
        if ($out === false) {
            fclose($in);
            return -2;
        }

        $written = 0;
        $overflow = false;
        try {
            while (!feof($in)) {
                $chunk = fread($in, 65536);
                if ($chunk === false) {
                    return -2;
                }
                if ($chunk === '') {
                    continue;
                }
                $written += strlen($chunk);
                if ($written > $maxBytes) {
                    $overflow = true;
                    break;
                }
                if (fwrite($out, $chunk) === false) {
                    return -2;
                }
            }
        } finally {
            fclose($in);
            fclose($out);
        }

        if ($overflow) {
            @unlink($destPath);
            return -1;
        }

        return $written;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonBody(int $maxBytes = 8388608): array
    {
        $raw = $this->rawBody($maxBytes);
        if ($raw === '' || strlen($raw) > $maxBytes) {
            return [];
        }
        $decoded = json_decode($raw, true, 64);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function file(string $key): ?array
    {
        $f = $this->files[$key] ?? null;
        return is_array($f) ? $f : null;
    }

    public function csrfToken(): ?string
    {
        $headerToken = $this->header('x-csrf-token');
        if ($headerToken !== null && $headerToken !== '') {
            return $headerToken;
        }
        $postToken = $this->post('_csrf');
        if ($postToken !== null && $postToken !== '') {
            return $postToken;
        }
        $json = $this->jsonBody();
        return isset($json['_csrf']) && is_string($json['_csrf']) ? $json['_csrf'] : null;
    }
}
