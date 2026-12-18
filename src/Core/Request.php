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
        if (isset($_SERVER['CONTENT_LENGTH']) && is_string($_SERVER['CONTENT_LENGTH'])) {
            $headers['content-length'] = $_SERVER['CONTENT_LENGTH'];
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

        return new self($method, $path, $_GET, $_POST, $headers, $clientIp, $isHttps, null, $_FILES);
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

    public function rawBody(): string
    {
        if ($this->rawBody === null) {
            $raw = file_get_contents('php://input');
            $this->rawBody = is_string($raw) ? $raw : '';
        }
        return $this->rawBody;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonBody(): array
    {
        $raw = $this->rawBody();
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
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
