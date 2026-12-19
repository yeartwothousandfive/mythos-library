<?php

declare(strict_types=1);

namespace Mythos\Storage;

use RuntimeException;

/**
 * Local filesystem fallback storage strictly for APP_ENV=local development & tests
 * when Cloudflare R2 credentials are not yet configured.
 * Uses HMAC-signed PUT URLs so the frontend direct-upload pipeline behaves identically to R2.
 */
final class LocalStorage implements StorageInterface
{
    private string $baseDir;
    private string $signingSecret;

    public function __construct(string $baseDir, string $signingSecret)
    {
        $this->baseDir = rtrim($baseDir, '/');
        $this->signingSecret = $signingSecret !== '' ? $signingSecret : 'mythos-local-dev-secret';
    }

    public function backendName(): string
    {
        return 'Local Development Storage';
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function isLocal(): bool
    {
        return true;
    }

    /**
     * @return array{url: string, method: string, headers: array<string, string>, expires_at: int}
     */
    public function presignPut(string $key, string $contentType, int $contentLength, int $expiresSeconds = 900): array
    {
        $expiresAt = time() + max(60, min(3600, $expiresSeconds));
        $maxBytes = max(1, $contentLength);
        $sig = $this->signToken('PUT', $key, $expiresAt, $contentType, $maxBytes);

        $query = http_build_query([
            'key' => $key,
            'expires' => (string) $expiresAt,
            'ct' => $contentType,
            'len' => (string) $maxBytes,
            'sig' => $sig,
        ]);

        return [
            'url' => '/api/local-storage/upload?' . $query,
            'method' => 'PUT',
            'headers' => [
                'Content-Type' => $contentType,
            ],
            'expires_at' => $expiresAt,
        ];
    }

    public function verifySignedPut(
        string $key,
        int $expiresAt,
        string $contentType,
        string $signature,
        ?int $expectedLength = null
    ): bool {
        if ($expiresAt < time()) {
            return false;
        }
        $expected = $this->signToken('PUT', $key, $expiresAt, $contentType, $expectedLength);
        return hash_equals($expected, $signature);
    }

    public function presignGet(string $key, int $expiresSeconds = 300, ?string $downloadFilename = null): string
    {
        // Local downloads are streamed directly by BookController via getObject() / downloadToFile()
        return '';
    }

    /**
     * @return array{size: int, content_type: string, etag: string}|null
     */
    public function headObject(string $key): ?array
    {
        $path = $this->resolvePath($key);
        if (!is_file($path)) {
            return null;
        }
        $size = filesize($path);
        $etag = md5_file($path);
        return [
            'size' => $size !== false ? (int) $size : 0,
            'content_type' => 'application/octet-stream',
            'etag' => is_string($etag) ? $etag : '',
        ];
    }

    public function getObjectRange(string $key, int $start, int $end): string
    {
        $path = $this->resolvePath($key);
        if (!is_file($path)) {
            throw new RuntimeException('Object not found in local storage.');
        }

        $fp = fopen($path, 'rb');
        if ($fp === false) {
            throw new RuntimeException('Unable to read object from local storage.');
        }

        try {
            $start = max(0, $start);
            $length = max(0, $end - $start + 1);
            if ($length === 0) {
                return '';
            }
            fseek($fp, $start);
            $data = fread($fp, $length);
            return is_string($data) ? $data : '';
        } finally {
            fclose($fp);
        }
    }

    public function getObject(string $key): ?string
    {
        $path = $this->resolvePath($key);
        if (!is_file($path)) {
            return null;
        }
        $data = file_get_contents($path);
        return is_string($data) ? $data : null;
    }

    public function downloadToFile(string $key, string $localPath): bool
    {
        $path = $this->resolvePath($key);
        if (!is_file($path)) {
            return false;
        }
        return copy($path, $localPath);
    }

    public function putObject(string $key, string $bytes, string $contentType): void
    {
        $path = $this->resolvePath($key);
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Failed to create local storage directory.');
        }

        if (file_put_contents($path, $bytes, LOCK_EX) === false) {
            throw new RuntimeException('Failed to write object to local storage.');
        }
    }

    public function putObjectFromFile(string $key, string $localPath, string $contentType): void
    {
        if (!is_file($localPath) || !is_readable($localPath)) {
            throw new RuntimeException('Source file for local storage upload is missing or unreadable.');
        }
        $path = $this->resolvePath($key);
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Failed to create local storage directory.');
        }
        if (!copy($localPath, $path)) {
            throw new RuntimeException('Failed to copy file into local storage.');
        }
    }

    /**
     * Returns the safe absolute filesystem path for a stored object if it exists.
     */
    public function localPathForKey(string $key): ?string
    {
        $path = $this->resolvePath($key);
        return is_file($path) ? $path : null;
    }

    public function deleteObject(string $key): bool
    {
        $path = $this->resolvePath($key);
        if (!is_file($path)) {
            return true;
        }
        return @unlink($path);
    }

    /**
     * @return list<array{key: string, size: int, last_modified: ?int}>
     */
    public function listObjects(string $prefix = ''): array
    {
        if (!is_dir($this->baseDir)) {
            return [];
        }

        $cleanPrefix = ltrim(str_replace('\\', '/', $prefix), '/');
        $objects = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->baseDir, \FilesystemIterator::SKIP_DOTS)
        );

        $basePrefix = rtrim($this->baseDir, '/') . '/';
        foreach ($iterator as $fileInfo) {
            if (!$fileInfo instanceof \SplFileInfo || !$fileInfo->isFile()) {
                continue;
            }

            $fullPath = str_replace('\\', '/', $fileInfo->getPathname());
            if (!str_starts_with($fullPath, $basePrefix)) {
                continue;
            }
            $key = substr($fullPath, strlen($basePrefix));
            if ($cleanPrefix !== '' && !str_starts_with($key, $cleanPrefix)) {
                continue;
            }

            $size = $fileInfo->getSize();
            $mtime = $fileInfo->getMTime();
            $objects[] = [
                'key' => $key,
                'size' => is_int($size) ? $size : 0,
                'last_modified' => is_int($mtime) ? $mtime : null,
            ];
        }

        usort($objects, static fn (array $a, array $b): int => strcmp($a['key'], $b['key']));
        return $objects;
    }

    private function signToken(
        string $method,
        string $key,
        int $expiresAt,
        string $contentType,
        ?int $contentLength = null
    ): string {
        $payload = "{$method}\n{$key}\n{$expiresAt}\n{$contentType}";
        if ($contentLength !== null) {
            $payload .= "\n{$contentLength}";
        }
        return hash_hmac('sha256', $payload, $this->signingSecret);
    }

    private function resolvePath(string $key): string
    {
        $clean = ltrim(str_replace('\\', '/', $key), '/');
        if ($clean === '' || str_contains($clean, '..') || str_contains($clean, "\0")) {
            throw new RuntimeException('Invalid storage key.');
        }
        $candidate = $this->baseDir . '/' . $clean;
        $realBase = realpath($this->baseDir);
        if ($realBase !== false) {
            $realTarget = realpath($candidate);
            if ($realTarget !== false) {
                $prefix = rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
                if (!str_starts_with($realTarget, $prefix) && $realTarget !== $realBase) {
                    throw new RuntimeException('Storage key escapes base directory.');
                }
            }
        }
        return $candidate;
    }
}
