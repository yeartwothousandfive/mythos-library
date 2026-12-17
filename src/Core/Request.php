<?php

declare(strict_types=1);

namespace Mythos\Core;

final class Request
{
    private string $method;
    private string $path;
    /** @var array<string, mixed> */
    private array $query;
    /** @var array<string, mixed> */
    private array $post;
    /** @var array<string, string> */
    private array $headers;
    private string $clientIp;
    private bool $isHttps;

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     * @param array<string, string> $headers
     */
    public function __construct(
        string $method,
        string $path,
        array $query = [],
        array $post = [],
        array $headers = [],
        string $clientIp = '127.0.0.1',
        bool $isHttps = false
    ) {
        $this->method = strtoupper($method);
        $this->path = $path === '' ? '/' : $path;
        $this->query = $query;
        $this->post = $post;
        $this->headers = array_change_key_case($headers, CASE_LOWER);
        $this->clientIp = $clientIp;
        $this->isHttps = $isHttps;
    }

    public static function fromGlobals(): self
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

        $isHttps = (
            (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
            (strtolower($headers['x-forwarded-proto'] ?? '') === 'https')
        );

        $clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        if (!empty($headers['x-forwarded-for'])) {
            $parts = explode(',', $headers['x-forwarded-for']);
            $candidate = trim($parts[0]);
            if (filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                $clientIp = $candidate;
            }
        }

        return new self($method, $path, $_GET, $_POST, $headers, $clientIp, $isHttps);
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

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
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
}
