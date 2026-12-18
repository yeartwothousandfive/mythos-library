<?php

declare(strict_types=1);

namespace Mythos\Storage;

use RuntimeException;

/**
 * Pure PHP AWS Signature Version 4 client for Cloudflare R2 (S3-compatible private bucket).
 * Zero external dependencies; uses PHP's built-in hash_hmac and cURL extensions.
 */
final class R2Storage implements StorageInterface
{
    private const REGION = 'auto';
    private const SERVICE = 's3';

    private string $endpoint;
    private string $bucket;
    private string $accessKeyId;
    private string $secretAccessKey;
    private string $hostHeader;

    public function __construct(
        string $endpoint,
        string $bucket,
        string $accessKeyId,
        string $secretAccessKey
    ) {
        $this->endpoint = rtrim(trim($endpoint), '/');
        $this->bucket = trim($bucket);
        $this->accessKeyId = trim($accessKeyId);
        $this->secretAccessKey = trim($secretAccessKey);
        $this->hostHeader = self::extractHostHeader($this->endpoint);
    }

    public function backendName(): string
    {
        return 'Cloudflare R2';
    }

    public function isConfigured(): bool
    {
        return $this->endpoint !== ''
            && $this->bucket !== ''
            && $this->accessKeyId !== ''
            && $this->secretAccessKey !== ''
            && $this->hostHeader !== '';
    }

    public function isLocal(): bool
    {
        return false;
    }

    /**
     * @return array{url: string, method: string, headers: array<string, string>, expires_at: int}
     */
    public function presignPut(
        string $key,
        string $contentType,
        int $contentLength,
        int $expiresSeconds = 900,
        ?int $now = null
    ): array {
        $this->assertConfigured();

        $timestamp = $now ?? time();
        $expiresSeconds = max(60, min(3600, $expiresSeconds));
        $signedHeadersMap = [
            'content-type' => $contentType,
            'host' => $this->hostHeader,
        ];

        $url = $this->presign('PUT', $key, $signedHeadersMap, [], $expiresSeconds, $timestamp);

        return [
            'url' => $url,
            'method' => 'PUT',
            'headers' => [
                'Content-Type' => $contentType,
            ],
            'expires_at' => $timestamp + $expiresSeconds,
        ];
    }

    public function presignGet(
        string $key,
        int $expiresSeconds = 300,
        ?string $downloadFilename = null,
        ?int $now = null
    ): string {
        $this->assertConfigured();

        $timestamp = $now ?? time();
        $expiresSeconds = max(30, min(3600, $expiresSeconds));
        $extraQuery = [];

        if ($downloadFilename !== null && $downloadFilename !== '') {
            $asciiFallback = preg_replace('/[^A-Za-z0-9._ -]/', '_', $downloadFilename) ?: 'book';
            $asciiFallback = str_replace('"', '', $asciiFallback);
            $encodedUtf8 = rawurlencode($downloadFilename);
            $extraQuery['response-content-disposition'] =
                'attachment; filename="' . $asciiFallback . '"; filename*=UTF-8\'\'' . $encodedUtf8;
        }

        return $this->presign('GET', $key, ['host' => $this->hostHeader], $extraQuery, $expiresSeconds, $timestamp);
    }

    /**
     * @return array{size: int, content_type: string, etag: string}|null
     */
    public function headObject(string $key): ?array
    {
        $this->assertConfigured();

        $result = $this->signedRequest('HEAD', $key);
        if ($result['status'] === 404) {
            return null;
        }
        if ($result['status'] < 200 || $result['status'] >= 300) {
            throw new RuntimeException('R2 HEAD failed with HTTP status ' . $result['status']);
        }

        return [
            'size' => (int) ($result['headers']['content-length'] ?? 0),
            'content_type' => (string) ($result['headers']['content-type'] ?? 'application/octet-stream'),
            'etag' => trim((string) ($result['headers']['etag'] ?? ''), '"'),
        ];
    }

    public function getObjectRange(string $key, int $start, int $end): string
    {
        $this->assertConfigured();

        $start = max(0, $start);
        $end = max($start, $end);
        $result = $this->signedRequest('GET', $key, '', [
            'range' => "bytes={$start}-{$end}",
        ]);

        if ($result['status'] === 416) {
            // Range Not Satisfiable (e.g., file smaller than requested range) -> fallback full get for small files
            $full = $this->getObject($key);
            return $full !== null ? substr($full, $start, $end - $start + 1) : '';
        }

        if ($result['status'] !== 200 && $result['status'] !== 206) {
            throw new RuntimeException('R2 range GET failed with HTTP status ' . $result['status']);
        }

        return $result['body'];
    }

    public function getObject(string $key): ?string
    {
        $this->assertConfigured();

        $result = $this->signedRequest('GET', $key);
        if ($result['status'] === 404) {
            return null;
        }
        if ($result['status'] < 200 || $result['status'] >= 300) {
            throw new RuntimeException('R2 GET failed with HTTP status ' . $result['status']);
        }

        return $result['body'];
    }

    public function downloadToFile(string $key, string $localPath): bool
    {
        $this->assertConfigured();

        $fp = fopen($localPath, 'wb');
        if ($fp === false) {
            return false;
        }

        try {
            $result = $this->signedRequest('GET', $key, '', [], $fp);
            return $result['status'] >= 200 && $result['status'] < 300;
        } finally {
            fclose($fp);
        }
    }

    public function putObject(string $key, string $bytes, string $contentType): void
    {
        $this->assertConfigured();

        $result = $this->signedRequest('PUT', $key, $bytes, [
            'content-type' => $contentType,
        ]);

        if ($result['status'] < 200 || $result['status'] >= 300) {
            throw new RuntimeException('R2 PUT failed with HTTP status ' . $result['status']);
        }
    }

    public function deleteObject(string $key): bool
    {
        $this->assertConfigured();

        $result = $this->signedRequest('DELETE', $key);
        return $result['status'] === 204 || $result['status'] === 200 || $result['status'] === 404;
    }

    /**
     * Lists objects in the private R2 bucket using S3 ListObjectsV2 (automatically paginates).
     *
     * @return list<array{key: string, size: int, last_modified: ?int}>
     */
    public function listObjects(string $prefix = ''): array
    {
        $this->assertConfigured();

        $objects = [];
        $continuationToken = null;
        $maxPages = 200;

        for ($page = 0; $page < $maxPages; $page++) {
            $query = [
                'list-type' => '2',
                'max-keys' => '1000',
            ];
            $cleanPrefix = ltrim($prefix, '/');
            if ($cleanPrefix !== '') {
                $query['prefix'] = $cleanPrefix;
            }
            if ($continuationToken !== null && $continuationToken !== '') {
                $query['continuation-token'] = $continuationToken;
            }

            $result = $this->signedRequest('GET', '', '', [], null, $query);
            if ($result['status'] < 200 || $result['status'] >= 300) {
                throw new RuntimeException('R2 ListObjectsV2 failed with HTTP status ' . $result['status']);
            }

            $parsed = self::parseListObjectsV2Xml($result['body']);
            foreach ($parsed['objects'] as $obj) {
                $objects[] = $obj;
            }

            if (!$parsed['is_truncated'] || $parsed['next_token'] === null) {
                break;
            }
            $continuationToken = $parsed['next_token'];
        }

        return $objects;
    }

    /**
     * Safely parses an S3/R2 ListObjectsV2 XML response without external entity resolution.
     *
     * @return array{objects: list<array{key: string, size: int, last_modified: ?int}>, is_truncated: bool, next_token: ?string}
     */
    public static function parseListObjectsV2Xml(string $xml): array
    {
        $prevUseErrors = libxml_use_internal_errors(true);
        try {
            $doc = new \DOMDocument();
            if ($xml === '' || !$doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                return ['objects' => [], 'is_truncated' => false, 'next_token' => null];
            }

            $objects = [];
            $contentsNodes = $doc->getElementsByTagName('Contents');
            foreach ($contentsNodes as $node) {
                if (!$node instanceof \DOMElement) {
                    continue;
                }
                $keyNode = $node->getElementsByTagName('Key')->item(0);
                if ($keyNode === null) {
                    continue;
                }
                $key = (string) $keyNode->textContent;
                if ($key === '') {
                    continue;
                }
                $sizeNode = $node->getElementsByTagName('Size')->item(0);
                $modNode = $node->getElementsByTagName('LastModified')->item(0);
                $lastModTs = null;
                if ($modNode !== null && trim((string) $modNode->textContent) !== '') {
                    $parsedTs = strtotime(trim((string) $modNode->textContent));
                    if ($parsedTs !== false) {
                        $lastModTs = $parsedTs;
                    }
                }
                $objects[] = [
                    'key' => $key,
                    'size' => $sizeNode !== null ? max(0, (int) $sizeNode->textContent) : 0,
                    'last_modified' => $lastModTs,
                ];
            }

            $truncNode = $doc->getElementsByTagName('IsTruncated')->item(0);
            $isTruncated = $truncNode !== null && strtolower(trim((string) $truncNode->textContent)) === 'true';

            $tokenNode = $doc->getElementsByTagName('NextContinuationToken')->item(0);
            $nextToken = $tokenNode !== null && trim((string) $tokenNode->textContent) !== ''
                ? trim((string) $tokenNode->textContent)
                : null;

            return [
                'objects' => $objects,
                'is_truncated' => $isTruncated,
                'next_token' => $nextToken,
            ];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prevUseErrors);
        }
    }

    /**
     * @param array<string, string> $headersToSign
     * @param array<string, string> $extraQuery
     */
    private function presign(
        string $method,
        string $key,
        array $headersToSign,
        array $extraQuery,
        int $expiresSeconds,
        int $timestamp
    ): string {
        $amzDate = gmdate('Ymd\THis\Z', $timestamp);
        $dateStamp = gmdate('Ymd', $timestamp);
        $credentialScope = "{$dateStamp}/" . self::REGION . '/' . self::SERVICE . '/aws4_request';

        $canonicalUri = $this->canonicalUri($key);

        $normalizedHeaders = [];
        foreach ($headersToSign as $name => $value) {
            $normalizedHeaders[strtolower($name)] = trim($value);
        }
        ksort($normalizedHeaders, SORT_STRING);

        $canonicalHeaders = '';
        foreach ($normalizedHeaders as $name => $value) {
            $canonicalHeaders .= "{$name}:{$value}\n";
        }
        $signedHeaders = implode(';', array_keys($normalizedHeaders));

        $query = array_merge($extraQuery, [
            'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential' => "{$this->accessKeyId}/{$credentialScope}",
            'X-Amz-Date' => $amzDate,
            'X-Amz-Expires' => (string) $expiresSeconds,
            'X-Amz-SignedHeaders' => $signedHeaders,
        ]);
        $canonicalQuery = self::buildCanonicalQuery($query);

        $canonicalRequest = implode("\n", [
            strtoupper($method),
            $canonicalUri,
            $canonicalQuery,
            $canonicalHeaders,
            $signedHeaders,
            'UNSIGNED-PAYLOAD',
        ]);

        $signature = $this->signCanonicalRequest($canonicalRequest, $amzDate, $dateStamp, $credentialScope);

        return "{$this->endpoint}{$canonicalUri}?{$canonicalQuery}&X-Amz-Signature={$signature}";
    }

    /**
     * @param array<string, string> $extraHeaders
     * @param resource|null $outputFileHandle
     * @param array<string, string> $queryParams
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function signedRequest(
        string $method,
        string $key,
        string $body = '',
        array $extraHeaders = [],
        $outputFileHandle = null,
        array $queryParams = []
    ): array {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL extension is required for Cloudflare R2 storage.');
        }

        $timestamp = time();
        $amzDate = gmdate('Ymd\THis\Z', $timestamp);
        $dateStamp = gmdate('Ymd', $timestamp);
        $credentialScope = "{$dateStamp}/" . self::REGION . '/' . self::SERVICE . '/aws4_request';
        $payloadHash = hash('sha256', $body);

        $canonicalUri = $this->canonicalUri($key);
        $canonicalQuery = $queryParams !== [] ? self::buildCanonicalQuery($queryParams) : '';
        $url = $this->endpoint . $canonicalUri . ($canonicalQuery !== '' ? '?' . $canonicalQuery : '');

        $headers = [
            'host' => $this->hostHeader,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
        ];
        foreach ($extraHeaders as $name => $value) {
            $headers[strtolower($name)] = trim($value);
        }
        ksort($headers, SORT_STRING);

        $canonicalHeaders = '';
        foreach ($headers as $name => $value) {
            $canonicalHeaders .= "{$name}:{$value}\n";
        }
        $signedHeaders = implode(';', array_keys($headers));

        $canonicalRequest = implode("\n", [
            strtoupper($method),
            $canonicalUri,
            $canonicalQuery,
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash,
        ]);

        $signature = $this->signCanonicalRequest($canonicalRequest, $amzDate, $dateStamp, $credentialScope);
        $authHeader = "AWS4-HMAC-SHA256 Credential={$this->accessKeyId}/{$credentialScope}, SignedHeaders={$signedHeaders}, Signature={$signature}";

        $curlHeaders = ['Authorization: ' . $authHeader];
        foreach ($headers as $name => $value) {
            if ($name === 'host') {
                continue; // cURL sends Host automatically from URL
            }
            $curlHeaders[] = "{$name}: {$value}";
        }

        $responseHeaders = [];
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL session.');
        }

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $curlHeaders,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($chHandle, string $line) use (&$responseHeaders): int {
                $len = strlen($line);
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $len;
            },
        ]);

        if (strtoupper($method) === 'HEAD') {
            curl_setopt($ch, CURLOPT_NOBODY, true);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        } elseif ($outputFileHandle !== null) {
            curl_setopt($ch, CURLOPT_FILE, $outputFileHandle);
        } else {
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        }

        if ($body !== '' || strtoupper($method) === 'PUT') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $result = curl_exec($ch);
        if ($result === false) {
            $err = curl_error($ch);
            if (PHP_VERSION_ID < 80500) {
                curl_close($ch);
            }
            throw new RuntimeException('Cloudflare R2 network error: ' . $err);
        }

        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (PHP_VERSION_ID < 80500) {
            curl_close($ch);
        }

        return [
            'status' => $status,
            'headers' => $responseHeaders,
            'body' => is_string($result) ? $result : '',
        ];
    }

    private function signCanonicalRequest(
        string $canonicalRequest,
        string $amzDate,
        string $dateStamp,
        string $credentialScope
    ): string {
        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $amzDate,
            $credentialScope,
            hash('sha256', $canonicalRequest),
        ]);

        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $this->secretAccessKey, true);
        $kRegion = hash_hmac('sha256', self::REGION, $kDate, true);
        $kService = hash_hmac('sha256', self::SERVICE, $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);

        return hash_hmac('sha256', $stringToSign, $kSigning);
    }

    private function canonicalUri(string $key): string
    {
        $trimmed = ltrim($key, '/');
        if ($trimmed === '') {
            return '/' . rawurlencode($this->bucket);
        }
        $segments = array_map('rawurlencode', explode('/', $trimmed));
        return '/' . rawurlencode($this->bucket) . '/' . implode('/', $segments);
    }

    /**
     * @param array<string, string> $params
     */
    private static function buildCanonicalQuery(array $params): string
    {
        ksort($params, SORT_STRING);
        $pairs = [];
        foreach ($params as $k => $v) {
            $pairs[] = rawurlencode((string) $k) . '=' . rawurlencode((string) $v);
        }
        return implode('&', $pairs);
    }

    private static function extractHostHeader(string $endpoint): string
    {
        if ($endpoint === '') {
            return '';
        }
        $parts = parse_url($endpoint);
        if (!is_array($parts) || empty($parts['host'])) {
            return '';
        }
        $host = strtolower((string) $parts['host']);
        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $port = isset($parts['port']) ? (int) $parts['port'] : null;

        if ($port !== null && !(($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80))) {
            return "{$host}:{$port}";
        }
        return $host;
    }

    private function assertConfigured(): void
    {
        if (!$this->isConfigured()) {
            throw new RuntimeException('Cloudflare R2 storage is not configured. Set R2_ENDPOINT, R2_BUCKET, R2_ACCESS_KEY_ID, and R2_SECRET_ACCESS_KEY.');
        }
    }
}
