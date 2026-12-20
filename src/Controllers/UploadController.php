<?php

declare(strict_types=1);

namespace Mythos\Controllers;

use Mythos\Config\Config;
use Mythos\Core\Csrf;
use Mythos\Core\Logger;
use Mythos\Core\RateLimiter;
use Mythos\Core\Request;
use Mythos\Core\Response;
use Mythos\Repositories\BookRepository;
use Mythos\Services\BookExtractor;
use Mythos\Services\FileValidator;
use Mythos\Storage\LocalStorage;
use Mythos\Storage\StorageInterface;
use Throwable;

final class UploadController
{
    private const SESSION_TICKETS_KEY = '_mythos_pending_uploads';
    private const MAX_EXTRACTION_BYTES = 83886080; // 80 MB safe cap for server-side ZIP extraction

    private Config $config;
    private BookRepository $books;
    private StorageInterface $storage;
    private ?RateLimiter $rateLimiter;

    public function __construct(
        Config $config,
        BookRepository $books,
        StorageInterface $storage,
        ?RateLimiter $rateLimiter = null
    ) {
        $this->config = $config;
        $this->books = $books;
        $this->storage = $storage;
        $this->rateLimiter = $rateLimiter;
    }

    /**
     * Step 1 of direct-to-R2 upload: validate format, size, and storage quota, then issue a presigned PUT URL.
     */
    public function init(Request $request): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            return Response::json(['error' => 'Invalid security token. Please refresh and try again.'], 403);
        }

        if ($this->rateLimiter !== null) {
            $rl = $this->rateLimiter->consumeBucket('upload_complete', $request->clientIp(), 60, 60);
            if (!$rl['allowed']) {
                return Response::json(['error' => 'Too many upload requests. Please wait a moment and retry.'], 429)
                    ->withHeader('Retry-After', (string) $rl['retry_after']);
            }
        }

        if (!$this->storage->isConfigured()) {
            return Response::json([
                'error' => 'Cloudflare R2 storage is not configured. Please set R2_ENDPOINT, R2_BUCKET, R2_ACCESS_KEY_ID, and R2_SECRET_ACCESS_KEY.',
            ], 503);
        }

        $body = $request->jsonBody();
        $rawFilename = trim((string) ($body['filename'] ?? ''));
        $declaredSize = (int) ($body['size'] ?? 0);
        $sha256 = isset($body['sha256']) && is_string($body['sha256']) ? strtolower(trim($body['sha256'])) : null;
        $bookId = isset($body['book_id']) && is_numeric($body['book_id']) ? (int) $body['book_id'] : null;

        if ($rawFilename === '') {
            return Response::json(['error' => 'Filename is required.'], 422);
        }

        $format = FileValidator::detectFormatFromFilename($rawFilename);
        if ($format === null) {
            return Response::json([
                'error' => 'Unsupported file format. Allowed formats: EPUB, PDF, CBZ, CBR, MOBI, TXT.',
            ], 422);
        }

        if ($declaredSize <= 0) {
            return Response::json(['error' => 'File appears to be empty.'], 422);
        }

        $maxUploadBytes = $this->config->maxUploadBytes();
        if ($declaredSize > $maxUploadBytes) {
            return Response::json([
                'error' => sprintf(
                    'File exceeds the maximum single-file upload limit of %s.',
                    FileValidator::formatBytes($maxUploadBytes)
                ),
            ], 422);
        }

        $usedBytes = $this->books->totalStorageUsedBytes();
        $maxStorageBytes = $this->config->r2MaxStorageBytes();
        if (($usedBytes + $declaredSize) > $maxStorageBytes) {
            $remaining = max(0, $maxStorageBytes - $usedBytes);
            return Response::json([
                'error' => sprintf(
                    'Upload would exceed your library storage cap (%s remaining of %s).',
                    FileValidator::formatBytes($remaining),
                    FileValidator::formatBytes($maxStorageBytes)
                ),
            ], 422);
        }

        if ($bookId !== null) {
            if ($bookId <= 0 || $this->books->findBookById($bookId) === null) {
                return Response::json(['error' => 'Target book not found.'], 404);
            }
        }

        $duplicate = null;
        if (FileValidator::isValidSha256($sha256)) {
            $duplicate = $this->books->findDuplicateByChecksum((string) $sha256);
        }

        $safeFilename = FileValidator::sanitizeFilename($rawFilename);
        $canonicalMime = FileValidator::canonicalMimeForFormat($format);
        $storageKey = FileValidator::generateStorageKey('books', $format);

        try {
            $presigned = $this->storage->presignPut($storageKey, $canonicalMime, $declaredSize, 900);
        } catch (Throwable $e) {
            error_log('[Mythos Upload Init] ' . $e->getMessage());
            return Response::json(['error' => 'Could not prepare storage upload URL. Check R2 configuration.'], 500);
        }

        $uploadId = bin2hex(random_bytes(16));
        $this->storeTicket($uploadId, [
            'storage_key' => $storageKey,
            'format' => $format,
            'mime_type' => $canonicalMime,
            'original_filename' => $safeFilename,
            'declared_size' => $declaredSize,
            'book_id' => $bookId,
            'expires_at' => $presigned['expires_at'],
        ]);

        return Response::json([
            'ok' => true,
            'upload_id' => $uploadId,
            'upload_url' => $presigned['url'],
            'method' => $presigned['method'],
            'headers' => $presigned['headers'],
            'format' => $format,
            'duplicate' => $duplicate,
        ], 200);
    }

    /**
     * Step 2 of direct-to-R2 upload: verify object in R2, check magic bytes, extract metadata/cover, save DB record.
     */
    public function complete(Request $request): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            return Response::json(['error' => 'Invalid security token. Please refresh and try again.'], 403);
        }

        if ($this->rateLimiter !== null) {
            $rl = $this->rateLimiter->consumeBucket('upload_complete', $request->clientIp(), 60, 60);
            if (!$rl['allowed']) {
                return Response::json(['error' => 'Too many upload requests. Please wait a moment and retry.'], 429)
                    ->withHeader('Retry-After', (string) $rl['retry_after']);
            }
        }

        $body = $request->jsonBody();
        $uploadId = trim((string) ($body['upload_id'] ?? ''));
        // Peek first so transient storage HEAD errors (502) can be retried cleanly without orphaning objects
        $ticket = $this->peekTicket($uploadId);

        if ($ticket === null) {
            return Response::json(['error' => 'Upload session expired or invalid. Please try uploading again.'], 400);
        }

        $storageKey = (string) $ticket['storage_key'];
        $format = (string) $ticket['format'];
        $canonicalMime = (string) $ticket['mime_type'];
        $originalFilename = (string) $ticket['original_filename'];
        $targetBookId = $ticket['book_id'] !== null ? (int) $ticket['book_id'] : null;

        // Verify the file actually landed in storage
        try {
            $head = $this->storage->headObject($storageKey);
        } catch (Throwable $e) {
            error_log('[Mythos Upload HEAD] ' . $e->getMessage());
            return Response::json(['error' => 'Unable to verify uploaded file in storage.'], 502);
        }

        if ($head === null) {
            return Response::json(['error' => 'Uploaded file was not found in storage. Please retry.'], 400);
        }

        // Consume ticket now that the object is confirmed present in storage; abort if already claimed
        if ($this->consumeTicket($uploadId) === null) {
            return Response::json(['error' => 'Upload is already being finalized or has expired.'], 409);
        }

        $uploadedMime = strtolower(trim(explode(';', (string) ($head['content_type'] ?? ''), 2)[0]));
        if (in_array($uploadedMime, ['text/html', 'application/xhtml+xml', 'image/svg+xml', 'text/javascript', 'application/javascript'], true)) {
            $this->safeDeleteIfUnreferenced($storageKey);
            return Response::json(['error' => 'Unsupported active content type rejected.'], 422);
        }

        $actualSize = (int) $head['size'];
        if ($actualSize <= 0 || $actualSize > $this->config->maxUploadBytes()) {
            $this->safeDelete($storageKey);
            return Response::json(['error' => 'Uploaded file size is invalid or exceeds the allowed limit.'], 422);
        }

        $usedBytes = $this->books->totalStorageUsedBytes();
        if (($usedBytes + $actualSize) > $this->config->r2MaxStorageBytes()) {
            $this->safeDelete($storageKey);
            return Response::json(['error' => 'Upload exceeds your library storage cap and was removed.'], 422);
        }

        // Fetch header bytes via range request and strictly validate magic bytes
        try {
            $headerBytes = $this->storage->getObjectRange($storageKey, 0, 8191);
        } catch (Throwable $e) {
            error_log('[Mythos Upload Range] ' . $e->getMessage());
            $this->safeDelete($storageKey);
            return Response::json(['error' => 'Could not inspect uploaded file header.'], 502);
        }

        if (!FileValidator::validateMagicBytes($format, $headerBytes)) {
            $this->safeDelete($storageKey);
            return Response::json([
                'error' => sprintf(
                    'File validation failed: the file contents do not match a valid .%s file.',
                    strtoupper($format)
                ),
            ], 422);
        }

        $clientSha = isset($body['sha256']) && is_string($body['sha256']) ? strtolower(trim($body['sha256'])) : null;
        $sha256 = FileValidator::isValidSha256($clientSha)
            ? (string) $clientSha
            : hash('sha256', $storageKey . ':' . $actualSize . ':' . ($head['etag'] ?? ''));

        // Mode A: Attach additional format to an existing book
        if ($targetBookId !== null) {
            $makePrimary = !empty($body['make_primary']);
            try {
                $fileId = $this->books->attachFileToBook($targetBookId, [
                    'format' => $format,
                    'storage_key' => $storageKey,
                    'original_filename' => $originalFilename,
                    'mime_type' => $canonicalMime,
                    'file_size_bytes' => $actualSize,
                    'sha256_checksum' => $sha256,
                ], $makePrimary);

                return Response::json([
                    'ok' => true,
                    'book_id' => $targetBookId,
                    'file_id' => $fileId,
                    'redirect' => '/books/' . $targetBookId,
                ], 200);
            } catch (Throwable $e) {
                $this->safeDelete($storageKey);
                error_log('[Mythos Attach File] ' . $e->getMessage());
                return Response::json(['error' => 'Failed to attach file to book.'], 500);
            }
        }

        // Mode B: Create a new book — extract metadata and cover image when supported
        $extracted = [
            'title' => null,
            'subtitle' => null,
            'authors' => [],
            'series_name' => null,
            'series_volume' => null,
            'description' => null,
            'publisher' => null,
            'publication_date' => null,
            'language' => null,
            'isbn' => null,
            'genres' => [],
            'cover_bytes' => null,
            'cover_mime' => null,
            'cover_ext' => null,
        ];

        if ($format === 'mobi') {
            $extracted = BookExtractor::extractFromMobiHeader($headerBytes);
        } elseif (in_array($format, ['epub', 'cbz'], true) && $actualSize <= self::MAX_EXTRACTION_BYTES) {
            $tmpFile = tempnam(sys_get_temp_dir(), 'mythos_ext_');
            if ($tmpFile !== false) {
                try {
                    if ($this->storage->downloadToFile($storageKey, $tmpFile)) {
                        $serverSha = hash_file('sha256', $tmpFile);
                        if (is_string($serverSha) && FileValidator::isValidSha256($serverSha)) {
                            $sha256 = $serverSha;
                        }
                        $extracted = BookExtractor::extractFromFile($format, $tmpFile);
                    }
                } catch (Throwable $e) {
                    error_log('[Mythos Metadata Extract] ' . $e->getMessage());
                } finally {
                    @unlink($tmpFile);
                }
            }
        }

        // Upload extracted cover image to storage if present and valid
        $coverStorageKey = null;
        if (!empty($extracted['cover_bytes']) && !empty($extracted['cover_mime']) && !empty($extracted['cover_ext'])) {
            $candidateCoverKey = FileValidator::generateStorageKey('covers', (string) $extracted['cover_ext']);
            try {
                $this->storage->putObject(
                    $candidateCoverKey,
                    (string) $extracted['cover_bytes'],
                    (string) $extracted['cover_mime']
                );
                $coverStorageKey = $candidateCoverKey;
            } catch (Throwable $e) {
                error_log('[Mythos Cover Store] ' . $e->getMessage());
            }
        } elseif (!empty($body['cover_data_base64']) && is_string($body['cover_data_base64'])) {
            // Optional client-side rendered cover (e.g. PDF page 1 rendered via PDF.js in the browser)
            $rawB64 = trim($body['cover_data_base64']);
            if (str_contains($rawB64, ',')) {
                $rawB64 = substr($rawB64, strpos($rawB64, ',') + 1);
            }
            $maxCoverBytes = $this->config->maxCoverBytes();
            if ($rawB64 !== '' && strlen($rawB64) <= (int) ceil($maxCoverBytes * 1.4)) {
                $decodedCover = base64_decode($rawB64, true);
                if (is_string($decodedCover) && $decodedCover !== '') {
                    $coverCheck = FileValidator::validateCoverImage($decodedCover, $maxCoverBytes);
                    if ($coverCheck['ok'] && isset($coverCheck['mime'], $coverCheck['ext'])) {
                        $candidateCoverKey = FileValidator::generateStorageKey('covers', (string) $coverCheck['ext']);
                        try {
                            $this->storage->putObject($candidateCoverKey, $decodedCover, (string) $coverCheck['mime']);
                            $coverStorageKey = $candidateCoverKey;
                        } catch (Throwable $e) {
                            error_log('[Mythos Client Cover Store] ' . $e->getMessage());
                        }
                    }
                }
            }
        }

        // Merge user overrides (if supplied in single-book upload form) with extracted metadata
        $userTitle = trim((string) ($body['title'] ?? ''));
        $userAuthorsRaw = trim((string) ($body['authors'] ?? ''));
        $userSeries = trim((string) ($body['series_name'] ?? ''));
        $userStatus = FileValidator::normalizeReadingStatus((string) ($body['reading_status'] ?? 'not_started'));

        $title = $userTitle !== ''
            ? mb_substr($userTitle, 0, 500, 'UTF-8')
            : ($extracted['title'] ?? FileValidator::titleFromFilename($originalFilename));

        $authors = $userAuthorsRaw !== ''
            ? self::splitCommaList($userAuthorsRaw)
            : $extracted['authors'];

        $seriesName = $userSeries !== ''
            ? mb_substr($userSeries, 0, 255, 'UTF-8')
            : $extracted['series_name'];

        $bookData = [
            'title' => $title,
            'subtitle' => $extracted['subtitle'],
            'authors' => $authors,
            'translators' => [],
            'series_name' => $seriesName,
            'series_volume' => $extracted['series_volume'],
            'description' => $extracted['description'],
            'publisher' => $extracted['publisher'],
            'publication_date' => $extracted['publication_date'],
            'language' => $extracted['language'],
            'isbn' => $extracted['isbn'],
            'genres' => $extracted['genres'],
            'tags' => [],
            'cover_storage_key' => $coverStorageKey,
            'reading_status' => $userStatus,
            'personal_rating' => null,
            'is_favorite' => false,
        ];

        $fileData = [
            'format' => $format,
            'storage_key' => $storageKey,
            'original_filename' => $originalFilename,
            'mime_type' => $canonicalMime,
            'file_size_bytes' => $actualSize,
            'sha256_checksum' => $sha256,
        ];

        try {
            $bookId = $this->books->createBookWithFile($bookData, $fileData);
        } catch (Throwable $e) {
            $this->safeDeleteIfUnreferenced($storageKey);
            if ($coverStorageKey !== null) {
                $this->safeDelete($coverStorageKey);
            }
            Logger::error('upload.create_book_failed', $e->getMessage());
            return Response::json(['error' => 'Failed to save book metadata to database.'], 500);
        }

        return Response::json([
            'ok' => true,
            'book_id' => $bookId,
            'title' => $title,
            'format' => $format,
            'has_cover' => $coverStorageKey !== null,
            'redirect' => '/books/' . $bookId,
        ], 200);
    }

    /**
     * Cleans up a cancelled or failed upload from storage and session.
     */
    public function abort(Request $request): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            return Response::json(['error' => 'Invalid security token.'], 403);
        }

        $body = $request->jsonBody();
        $uploadId = trim((string) ($body['upload_id'] ?? ''));
        $ticket = $this->consumeTicket($uploadId);

        if ($ticket !== null && !empty($ticket['storage_key'])) {
            $this->safeDelete((string) $ticket['storage_key']);
        }

        return Response::json(['ok' => true], 200);
    }

    /**
     * Local development-only signed PUT handler (disabled in production or whenever R2 is configured).
     */
    public function localUpload(Request $request): Response
    {
        if ($this->config->isProduction() || !$this->storage instanceof LocalStorage) {
            return Response::json(['error' => 'Local upload endpoint is disabled.'], 404);
        }

        $key = (string) ($request->query('key') ?? '');
        $expires = (int) ($request->query('expires') ?? 0);
        $contentType = (string) ($request->query('ct') ?? 'application/octet-stream');
        $lenRaw = $request->query('len');
        $expectedLen = ($lenRaw !== null && ctype_digit($lenRaw)) ? (int) $lenRaw : null;
        $sig = (string) ($request->query('sig') ?? '');

        if (!$this->storage->verifySignedPut($key, $expires, $contentType, $sig, $expectedLen)) {
            return Response::json(['error' => 'Invalid or expired upload signature.'], 403);
        }

        $maxBytes = $this->config->maxUploadBytes();
        if ($expectedLen !== null && $expectedLen > 0) {
            $maxBytes = min($maxBytes, $expectedLen);
        }

        // Stream directly to a temp file so large local uploads never spike PHP RAM
        $tmpFile = tempnam(sys_get_temp_dir(), 'mythos_local_');
        if ($tmpFile === false) {
            return Response::json(['error' => 'Failed to allocate temporary upload file.'], 500);
        }

        try {
            $written = $request->streamBodyToFile($tmpFile, $maxBytes);
            if ($written === -1) {
                return Response::json(['error' => 'Uploaded payload exceeds maximum file size.'], 413);
            }
            if ($written === -2) {
                return Response::json(['error' => 'Failed to read uploaded payload.'], 500);
            }

            $this->storage->putObjectFromFile($key, $tmpFile, $contentType);
            return Response::noContent();
        } catch (Throwable $e) {
            Logger::error('upload.local_put_failed', $e->getMessage());
            return Response::json(['error' => 'Failed to store uploaded file.'], 500);
        } finally {
            @unlink($tmpFile);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function peekTicket(string $uploadId): ?array
    {
        if ($uploadId === '') {
            return null;
        }
        $tickets = $_SESSION[self::SESSION_TICKETS_KEY] ?? [];
        if (!is_array($tickets) || !isset($tickets[$uploadId]) || !is_array($tickets[$uploadId])) {
            return null;
        }
        $ticket = $tickets[$uploadId];
        if ((int) ($ticket['expires_at'] ?? 0) < (time() - 300)) {
            unset($tickets[$uploadId]);
            $_SESSION[self::SESSION_TICKETS_KEY] = $tickets;
            return null;
        }
        return $ticket;
    }

    /**
     * @param array<string, mixed> $ticket
     */
    private function storeTicket(string $uploadId, array $ticket): void
    {
        $tickets = $_SESSION[self::SESSION_TICKETS_KEY] ?? [];
        if (!is_array($tickets)) {
            $tickets = [];
        }

        // Prune expired tickets
        $now = time();
        foreach ($tickets as $id => $t) {
            if (!is_array($t) || (int) ($t['expires_at'] ?? 0) < ($now - 300)) {
                unset($tickets[$id]);
            }
        }

        $tickets[$uploadId] = $ticket;
        $_SESSION[self::SESSION_TICKETS_KEY] = $tickets;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function consumeTicket(string $uploadId): ?array
    {
        if ($uploadId === '' || !isset($_SESSION[self::SESSION_TICKETS_KEY]) || !is_array($_SESSION[self::SESSION_TICKETS_KEY])) {
            return null;
        }

        $ticket = $_SESSION[self::SESSION_TICKETS_KEY][$uploadId] ?? null;
        unset($_SESSION[self::SESSION_TICKETS_KEY][$uploadId]);

        if (!is_array($ticket)) {
            return null;
        }

        if ((int) ($ticket['expires_at'] ?? 0) < (time() - 300)) {
            return null;
        }

        return $ticket;
    }

    private function safeDeleteIfUnreferenced(string $key): void
    {
        try {
            if ($this->books->hasFileWithStorageKey($key)) {
                return;
            }
        } catch (Throwable) {
            return;
        }
        $this->safeDelete($key);
    }

    private function safeDelete(string $key): void
    {
        try {
            $this->storage->deleteObject($key);
        } catch (Throwable $e) {
            Logger::warning('upload.storage_cleanup_failed', $e->getMessage());
        }
    }

    /**
     * @return list<string>
     */
    private static function splitCommaList(string $raw): array
    {
        $items = [];
        foreach (explode(',', $raw) as $part) {
            $clean = trim($part);
            if ($clean !== '') {
                $items[] = $clean;
            }
        }
        return $items;
    }
}
