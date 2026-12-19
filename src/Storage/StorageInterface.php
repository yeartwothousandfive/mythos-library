<?php

declare(strict_types=1);

namespace Mythos\Storage;

interface StorageInterface
{
    public function backendName(): string;

    public function isConfigured(): bool;

    public function isLocal(): bool;

    /**
     * Generates a short-lived direct upload URL (direct-to-R2 PUT or local signed PUT).
     *
     * @return array{url: string, method: string, headers: array<string, string>, expires_at: int}
     */
    public function presignPut(string $key, string $contentType, int $contentLength, int $expiresSeconds = 900): array;

    /**
     * Generates a short-lived private download URL.
     */
    public function presignGet(string $key, int $expiresSeconds = 300, ?string $downloadFilename = null): string;

    /**
     * Checks object existence and returns metadata, or null if not found.
     *
     * @return array{size: int, content_type: string, etag: string}|null
     */
    public function headObject(string $key): ?array;

    /**
     * Reads a byte range [start, end] inclusive (used for magic-byte header validation).
     */
    public function getObjectRange(string $key, int $start, int $end): string;

    /**
     * Downloads full object contents into memory (intended for small objects like cover images).
     */
    public function getObject(string $key): ?string;

    /**
     * Streams an object directly to a local file path (keeps PHP memory low for large books).
     */
    public function downloadToFile(string $key, string $localPath): bool;

    /**
     * Uploads bytes directly from PHP to storage (used for validated cover images).
     */
    public function putObject(string $key, string $bytes, string $contentType): void;

    /**
     * Streams a local file directly to storage without loading its full contents into RAM.
     */
    public function putObjectFromFile(string $key, string $localPath, string $contentType): void;

    /**
     * Deletes an object from storage. Returns true if deleted or already absent.
     */
    public function deleteObject(string $key): bool;

    /**
     * Lists stored objects under an optional key prefix (used for storage integrity audits & backups).
     *
     * @return list<array{key: string, size: int, last_modified: ?int}>
     */
    public function listObjects(string $prefix = ''): array;
}
