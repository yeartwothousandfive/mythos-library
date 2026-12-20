<?php

declare(strict_types=1);

namespace Mythos\Controllers\Api;

use Mythos\Config\Config;
use Mythos\Core\Logger;
use Mythos\Core\MobileAuth;
use Mythos\Core\RateLimiter;
use Mythos\Core\Request;
use Mythos\Core\Response;
use Mythos\Repositories\BookRepository;
use Mythos\Services\BookExtractor;
use Mythos\Services\FileValidator;
use Mythos\Storage\LocalStorage;
use Mythos\Storage\StorageInterface;
use PDO;
use Throwable;

/**
 * Stateless Direct-to-R2 Upload API for Mobile API v1 (/api/v1/uploads/*).
 *
 * Uses the DB-backed `pending_uploads` table (bound to the issuing mobile Bearer token)
 * instead of PHP `$_SESSION`, allowing mobile clients to upload reliably across restarts
 * without creating browser session rows.
 */
final class MobileUploadController
{
    private const MAX_EXTRACTION_BYTES = 83886080; // 80 MB safe cap for server-side ZIP extraction

    private Config $config;
    private PDO $pdo;
    private MobileAuth $mobileAuth;
    private BookRepository $books;
    private StorageInterface $storage;
    private ?RateLimiter $rateLimiter;

    public function __construct(
        Config $config,
        PDO $pdo,
        MobileAuth $mobileAuth,
        BookRepository $books,
        StorageInterface $storage,
        ?RateLimiter $rateLimiter = null
    ) {
        $this->config = $config;
        $this->pdo = $pdo;
        $this->mobileAuth = $mobileAuth;
        $this->books = $books;
        $this->storage = $storage;
        $this->rateLimiter = $rateLimiter;
    }

    /**
     * POST /api/v1/uploads/init — Validates format/size/quota and issues a presigned PUT URL.
     */
    public function init(Request $request): Response
    {
        if ($this->rateLimiter !== null) {
            $rl = $this->rateLimiter->consumeBucket('mobile_upload_init', $request->clientIp(), 60, 60);
            if (!$rl['allowed']) {
                return Response::json(['error' => 'Too many upload requests. Please wait a moment and retry.'], 429)
                    ->withHeader('Retry-After', (string) $rl['retry_after']);
            }
        }

        if (!$this->storage->isConfigured()) {
            return Response::json(['error' => 'Object storage is not configured on this server.'], 503);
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

        if ($bookId !== null && ($bookId <= 0 || $this->books->findBookById($bookId) === null)) {
            return Response::json(['error' => 'Target book not found.'], 404);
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
        } catch (Throwable) {
            return Response::json(['error' => 'Could not prepare storage upload URL.'], 500);
        }

        $uploadUrl = (string) $presigned['url'];
        $requiresAuth = false;
        if ($this->storage->isLocal()) {
            $uploadUrl = preg_replace('#^/api/local-storage/upload\?#', '/api/v1/local-storage/upload?', $uploadUrl) ?? $uploadUrl;
            $requiresAuth = true;
        }

        $uploadId = bin2hex(random_bytes(16));
        $this->pruneExpiredTickets();

        $stmt = $this->pdo->prepare(
            'INSERT INTO `pending_uploads`
                (upload_id, token_id, storage_key, format, mime_type, original_filename, declared_size, book_id, expires_at, created_at)
             VALUES
                (:upload_id, :token_id, :storage_key, :format, :mime_type, :original_filename, :declared_size, :book_id, :expires_at, :created_at)'
        );
        $stmt->execute([
            ':upload_id' => $uploadId,
            ':token_id' => $this->mobileAuth->currentTokenId(),
            ':storage_key' => $storageKey,
            ':format' => $format,
            ':mime_type' => $canonicalMime,
            ':original_filename' => $safeFilename,
            ':declared_size' => $declaredSize,
            ':book_id' => $bookId,
            ':expires_at' => (int) $presigned['expires_at'],
            ':created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        return Response::json([
            'ok' => true,
            'upload_id' => $uploadId,
            'upload_url' => $uploadUrl,
            'requires_auth' => $requiresAuth,
            'method' => $presigned['method'],
            'headers' => $presigned['headers'],
            'format' => $format,
            'duplicate' => $duplicate,
        ], 200);
    }

    /**
     * POST /api/v1/uploads/complete — Verifies object in storage, checks magic bytes, extracts metadata/cover, saves DB row.
     */
    public function complete(Request $request): Response
    {
        if ($this->rateLimiter !== null) {
            $rl = $this->rateLimiter->consumeBucket('mobile_upload_complete', $request->clientIp(), 60, 60);
            if (!$rl['allowed']) {
                return Response::json(['error' => 'Too many upload requests. Please wait a moment and retry.'], 429)
                    ->withHeader('Retry-After', (string) $rl['retry_after']);
            }
        }

        $body = $request->jsonBody();
        $uploadId = trim((string) ($body['upload_id'] ?? ''));
        $ticket = $this->peekTicket($uploadId);
        if ($ticket === null) {
            return Response::json(['error' => 'Upload ticket expired or invalid. Please try uploading again.'], 400);
        }

        $storageKey = (string) $ticket['storage_key'];
        $format = (string) $ticket['format'];
        $canonicalMime = (string) $ticket['mime_type'];
        $originalFilename = (string) $ticket['original_filename'];
        $targetBookId = $ticket['book_id'] !== null ? (int) $ticket['book_id'] : null;

        try {
            $head = $this->storage->headObject($storageKey);
        } catch (Throwable $e) {
            Logger::warning('mobile.upload_head_failed', $e->getMessage());
            return Response::json(['error' => 'Unable to verify uploaded file in storage.'], 502);
        }

        if ($head === null) {
            return Response::json(['error' => 'Uploaded file was not found in storage. Please retry.'], 400);
        }

        // Atomically claim the ticket so concurrent retries cannot race or delete a committed book file
        if (!$this->consumeTicket($uploadId)) {
            return Response::json(['error' => 'Upload is already being finalized or has completed.'], 409);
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

        try {
            $headerBytes = $this->storage->getObjectRange($storageKey, 0, 8191);
        } catch (Throwable) {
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
                ], 200);
            } catch (Throwable $e) {
                Logger::error('mobile.upload_attach_failed', $e->getMessage());
                $this->safeDeleteIfUnreferenced($storageKey);
                return Response::json(['error' => 'Failed to attach file to book.'], 500);
            }
        }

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
            $tmpFile = tempnam(sys_get_temp_dir(), 'mythos_mext_');
            if ($tmpFile !== false) {
                try {
                    if ($this->storage->downloadToFile($storageKey, $tmpFile)) {
                        $serverSha = hash_file('sha256', $tmpFile);
                        if (is_string($serverSha) && FileValidator::isValidSha256($serverSha)) {
                            $sha256 = $serverSha;
                        }
                        $extracted = BookExtractor::extractFromFile($format, $tmpFile);
                    }
                } catch (Throwable) {
                    // Best-effort metadata extraction
                } finally {
                    @unlink($tmpFile);
                }
            }
        }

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
            } catch (Throwable) {
                // Non-fatal cover storage error
            }
        }

        $userTitle = trim((string) ($body['title'] ?? ''));
        $userStatus = FileValidator::normalizeReadingStatus((string) ($body['reading_status'] ?? 'not_started'));
        $title = $userTitle !== ''
            ? mb_substr($userTitle, 0, 500, 'UTF-8')
            : ($extracted['title'] ?? FileValidator::titleFromFilename($originalFilename));

        $bookData = [
            'title' => $title,
            'subtitle' => $extracted['subtitle'],
            'authors' => $extracted['authors'],
            'translators' => [],
            'series_name' => $extracted['series_name'],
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
            Logger::error('mobile.upload_create_failed', $e->getMessage());
            $this->safeDeleteIfUnreferenced($storageKey);
            if ($coverStorageKey !== null) {
                $this->safeDelete($coverStorageKey);
            }
            return Response::json(['error' => 'Failed to save book metadata to database.'], 500);
        }

        $createdBook = $this->books->findBookById($bookId);
        if (is_array($createdBook)) {
            $createdBook['has_cover'] = !empty($createdBook['cover_storage_key']);
            $createdBook['cover_url'] = $createdBook['has_cover'] ? "/api/v1/books/{$bookId}/cover" : null;
            $createdBook['progress_by_format'] = [];
        }
        return Response::json([
            'ok' => true,
            'book_id' => $bookId,
            'title' => $title,
            'format' => $format,
            'has_cover' => $coverStorageKey !== null,
            'book' => $createdBook,
        ], 201);
    }

    /**
     * POST /api/v1/uploads/abort — Cleans up an aborted mobile upload.
     */
    public function abort(Request $request): Response
    {
        if ($this->rateLimiter !== null) {
            $rl = $this->rateLimiter->consumeBucket('mobile_upload_abort', $request->clientIp(), 60, 60);
            if (!$rl['allowed']) {
                return Response::json(['error' => 'Too many requests. Please wait a moment and retry.'], 429)
                    ->withHeader('Retry-After', (string) $rl['retry_after']);
            }
        }

        $body = $request->jsonBody();
        $uploadId = trim((string) ($body['upload_id'] ?? ''));
        $ticket = $this->peekTicket($uploadId);
        if ($ticket !== null && $this->consumeTicket($uploadId)) {
            if (!empty($ticket['storage_key'])) {
                $this->safeDeleteIfUnreferenced((string) $ticket['storage_key']);
            }
        }
        return Response::json(['ok' => true]);
    }

    /**
     * PUT /api/v1/local-storage/upload — Local development PUT target mirroring R2 presigned PUT.
     */
    public function localUpload(Request $request): Response
    {
        if ($this->config->isProduction() || !$this->storage instanceof LocalStorage) {
            return Response::json(['error' => 'Local upload endpoint is disabled in R2 mode.'], 404);
        }

        $key = (string) ($request->query('key') ?? '');
        $expires = (int) ($request->query('expires') ?? '0');
        $ct = (string) ($request->query('ct') ?? 'application/octet-stream');
        $lenRaw = $request->query('len');
        $expectedLen = ($lenRaw !== null && ctype_digit($lenRaw)) ? (int) $lenRaw : null;
        $sig = (string) ($request->query('sig') ?? '');

        if ($key === '' || $sig === '' || !$this->storage->verifySignedPut($key, $expires, $ct, $sig, $expectedLen)) {
            return Response::json(['error' => 'Invalid or expired upload signature.'], 403);
        }

        $maxBytes = $this->config->maxUploadBytes();
        if ($expectedLen !== null && $expectedLen > 0) {
            $maxBytes = min($maxBytes, $expectedLen);
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'mythos_mlocal_');
        if ($tmpFile === false) {
            return Response::json(['error' => 'Failed to allocate temporary upload file.'], 500);
        }

        try {
            $written = $request->streamBodyToFile($tmpFile, $maxBytes);
            if ($written === -1) {
                return Response::json(['error' => 'Uploaded body exceeds maximum size.'], 413);
            }
            if ($written === -2) {
                return Response::json(['error' => 'Failed to read uploaded body.'], 500);
            }
            if ($written === 0) {
                return Response::json(['error' => 'Empty upload body.'], 400);
            }

            $this->storage->putObjectFromFile($key, $tmpFile, $ct);
            return Response::json(['ok' => true, 'size' => $written], 200);
        } catch (Throwable $e) {
            Logger::error('mobile.local_upload_failed', $e->getMessage());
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
        if ($uploadId === '' || !ctype_xdigit($uploadId) || strlen($uploadId) !== 32) {
            return null;
        }

        $stmt = $this->pdo->prepare(
            'SELECT upload_id, token_id, storage_key, format, mime_type, original_filename, declared_size, book_id, expires_at
             FROM `pending_uploads`
             WHERE upload_id = :upload_id
             LIMIT 1'
        );
        $stmt->execute([':upload_id' => $uploadId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        $currentTokenId = $this->mobileAuth->currentTokenId();
        // Fail closed when ticket is bound to a token or caller lacks matching token ownership
        if ($row['token_id'] === null || $currentTokenId === null || (int) $row['token_id'] !== $currentTokenId) {
            return null;
        }

        if ((int) $row['expires_at'] < time()) {
            if ($this->consumeTicket($uploadId) && !empty($row['storage_key'])) {
                $this->safeDeleteIfUnreferenced((string) $row['storage_key']);
            }
            return null;
        }

        return $row;
    }

    private function consumeTicket(string $uploadId): bool
    {
        if ($uploadId === '') {
            return false;
        }
        $currentTokenId = $this->mobileAuth->currentTokenId();
        if ($currentTokenId !== null) {
            $stmt = $this->pdo->prepare('DELETE FROM `pending_uploads` WHERE upload_id = :upload_id AND token_id = :tid');
            $stmt->execute([':upload_id' => $uploadId, ':tid' => $currentTokenId]);
        } else {
            $stmt = $this->pdo->prepare('DELETE FROM `pending_uploads` WHERE upload_id = :upload_id');
            $stmt->execute([':upload_id' => $uploadId]);
        }
        return $stmt->rowCount() === 1;
    }

    private function pruneExpiredTickets(): void
    {
        try {
            $now = time();
            $sel = $this->pdo->prepare('SELECT upload_id, storage_key FROM `pending_uploads` WHERE expires_at < :now LIMIT 50');
            $sel->execute([':now' => $now]);
            $expired = $sel->fetchAll(PDO::FETCH_ASSOC);
            foreach ($expired as $row) {
                $del = $this->pdo->prepare('DELETE FROM `pending_uploads` WHERE upload_id = :id');
                $del->execute([':id' => (string) $row['upload_id']]);
                if ($del->rowCount() === 1 && !empty($row['storage_key'])) {
                    $this->safeDeleteIfUnreferenced((string) $row['storage_key']);
                }
            }
        } catch (Throwable) {
            // Non-fatal cleanup
        }
    }

    private function safeDeleteIfUnreferenced(string $storageKey): void
    {
        try {
            if ($this->books->hasFileWithStorageKey($storageKey)) {
                return;
            }
        } catch (Throwable) {
            // Fail safe: do not delete if we cannot verify DB ownership
            return;
        }
        $this->safeDelete($storageKey);
    }

    private function safeDelete(string $storageKey): void
    {
        try {
            $this->storage->deleteObject($storageKey);
        } catch (Throwable) {
            // Non-fatal cleanup
        }
    }
}
