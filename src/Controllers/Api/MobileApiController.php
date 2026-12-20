<?php

declare(strict_types=1);

namespace Mythos\Controllers\Api;

use Mythos\Config\Config;
use Mythos\Controllers\BaseController;
use Mythos\Core\AuditLogger;
use Mythos\Core\MobileAuth;
use Mythos\Core\RateLimiter;
use Mythos\Core\Request;
use Mythos\Core\Response;
use Mythos\Repositories\AnnotationRepository;
use Mythos\Repositories\BookRepository;
use Mythos\Repositories\OrganizationRepository;
use Mythos\Repositories\ReadingRepository;
use Mythos\Repositories\SmartShelfRepository;
use Mythos\Repositories\StatsRepository;
use Mythos\Services\FileValidator;
use Mythos\Storage\LocalStorage;
use Mythos\Storage\StorageInterface;
use PDO;
use Throwable;

/**
 * Stateless JSON API v1 (/api/v1/*) for native mobile clients (Android / Material You).
 *
 * All routes except POST /api/v1/auth/login are protected by Router's Bearer token guard
 * (MobileAuth) and never read/write PHP sessions or CSRF tokens.
 */
final class MobileApiController extends BaseController
{
    public const API_VERSION = '1.0';

    private Config $config;
    private PDO $pdo;
    private MobileAuth $mobileAuth;
    private BookRepository $books;
    private ReadingRepository $reading;
    private OrganizationRepository $org;
    private SmartShelfRepository $smartShelves;
    private AnnotationRepository $annotations;
    private StatsRepository $stats;
    private StorageInterface $storage;
    private ?AuditLogger $audit;
    private ?RateLimiter $rateLimiter;

    public function __construct(
        Config $config,
        PDO $pdo,
        MobileAuth $mobileAuth,
        BookRepository $books,
        ReadingRepository $reading,
        OrganizationRepository $org,
        SmartShelfRepository $smartShelves,
        AnnotationRepository $annotations,
        StatsRepository $stats,
        StorageInterface $storage,
        ?AuditLogger $audit = null,
        ?RateLimiter $rateLimiter = null
    ) {
        $this->config = $config;
        $this->pdo = $pdo;
        $this->mobileAuth = $mobileAuth;
        $this->books = $books;
        $this->reading = $reading;
        $this->org = $org;
        $this->smartShelves = $smartShelves;
        $this->annotations = $annotations;
        $this->stats = $stats;
        $this->storage = $storage;
        $this->audit = $audit;
        $this->rateLimiter = $rateLimiter;
    }

    // =========================================================================
    // Authentication & Token Lifecycle
    // =========================================================================

    /**
     * POST /api/v1/auth/login — Verifies 6-digit PIN and issues a revocable Bearer token.
     */
    public function login(Request $request): Response
    {
        $body = $request->jsonBody();
        $pin = is_string($body['pin'] ?? null) ? $body['pin'] : '';
        $deviceName = is_string($body['device_name'] ?? null) ? $body['device_name'] : 'Android Device';
        $appVersion = is_string($body['app_version'] ?? null) ? $body['app_version'] : '';
        $platform = is_string($body['device_platform'] ?? null) ? $body['device_platform'] : 'android';

        $result = $this->mobileAuth->attemptLogin(
            $pin,
            $deviceName,
            $appVersion,
            $request->clientIp(),
            $platform
        );

        if (!$result['ok']) {
            $reason = (string) ($result['reason'] ?? 'invalid_pin');
            if ($reason === 'not_configured') {
                return Response::json(['ok' => false, 'error' => 'Library PIN is not configured on this server.'], 503);
            }
            if ($reason === 'locked') {
                $lockedSeconds = (int) ($result['locked_seconds'] ?? 60);
                return Response::json([
                    'ok' => false,
                    'error' => 'Too many failed attempts. Please wait before trying again.',
                    'reason' => 'locked',
                    'locked_seconds' => $lockedSeconds,
                ], 429)->withHeader('Retry-After', (string) $lockedSeconds);
            }

            return Response::json([
                'ok' => false,
                'error' => 'Incorrect 6-digit PIN.',
                'reason' => 'invalid_pin',
                'attempts_until_lock' => (int) ($result['attempts_until_lock'] ?? 0),
            ], 401);
        }

        return Response::json([
            'ok' => true,
            'token' => $result['token'],
            'token_id' => $result['token_id'],
            'device_name' => $result['device_name'],
            'expires_at' => $result['expires_at'],
            'api_version' => self::API_VERSION,
            'server_time_utc' => gmdate('Y-m-d\TH:i:s\Z'),
            'storage_backend' => $this->storage->backendName(),
            'max_upload_bytes' => $this->config->maxUploadBytes(),
            'storage_quota_bytes' => $this->config->r2MaxStorageBytes(),
        ], 200);
    }

    /**
     * GET /api/v1/auth/me — Validates the Bearer token and returns server/quota metadata.
     */
    public function me(Request $request): Response
    {
        $token = $this->mobileAuth->currentToken();
        return Response::json([
            'ok' => true,
            'api_version' => self::API_VERSION,
            'server_time_utc' => gmdate('Y-m-d\TH:i:s\Z'),
            'device' => $token,
            'book_count' => $this->books->countBooks(),
            'storage_used_bytes' => $this->books->totalStorageUsedBytes(),
            'storage_quota_bytes' => $this->config->r2MaxStorageBytes(),
            'max_upload_bytes' => $this->config->maxUploadBytes(),
            'storage_backend' => $this->storage->backendName(),
        ]);
    }

    /**
     * POST /api/v1/auth/logout — Revokes the calling device's Bearer token.
     */
    public function logout(Request $request): Response
    {
        $tokenId = $this->mobileAuth->currentTokenId();
        if ($tokenId !== null) {
            $this->mobileAuth->revokeToken($tokenId, $request->clientIp());
        }
        return Response::json(['ok' => true]);
    }

    /**
     * POST /api/v1/auth/revoke-all — Revokes every active mobile device token.
     */
    public function revokeAll(Request $request): Response
    {
        $count = $this->mobileAuth->revokeAllTokens($request->clientIp());
        return Response::json(['ok' => true, 'revoked_count' => $count]);
    }

    // =========================================================================
    // Offline-First Sync & Library Catalog
    // =========================================================================

    /**
     * GET /api/v1/sync[?since=<UTC>] — Full or delta catalog sync for Room SSOT.
     *
     * Always includes `existing_book_ids` so offline clients detect and prune books deleted on another device.
     */
    public function sync(Request $request): Response
    {
        if (($limited = $this->enforceRateLimit($request, 'mobile_sync', 60, 60)) !== null) {
            return $limited;
        }

        $sinceRaw = trim((string) ($request->query('since') ?? ''));
        $sinceTs = self::parseUtcTimestamp($sinceRaw);
        $fullSync = $sinceTs === null;
        $serverTimeUtc = gmdate('Y-m-d\TH:i:s\Z');

        // Batch-load book summaries and all reading progress in 2 queries (eliminating N per-book progress queries)
        $allBooks = $this->books->listBooks('date_added_desc');
        $allProgressByBook = $this->reading->progressForBooks(null);
        $existingBookIds = [];
        $changedBookIds = [];

        foreach ($allBooks as $summary) {
            $bookId = (int) $summary['id'];
            $existingBookIds[] = $bookId;

            $progressMap = $allProgressByBook[$bookId] ?? [];
            $latestTouchTs = self::parseUtcTimestamp((string) ($summary['updated_at'] ?? '')) ?? 0;
            foreach ($progressMap as $p) {
                $pTs = self::parseUtcTimestamp((string) ($p['updated_at'] ?? '')) ?? 0;
                if ($pTs > $latestTouchTs) {
                    $latestTouchTs = $pTs;
                }
            }

            if ($fullSync || $latestTouchTs >= $sinceTs) {
                $changedBookIds[] = $bookId;
            }
        }

        // Batch-load full book details in 6 fixed queries instead of 6N queries
        $bookDetailsMap = $changedBookIds !== [] ? $this->books->findBooksByIds($changedBookIds) : [];
        $syncedBooks = [];
        foreach ($changedBookIds as $bookId) {
            if (isset($bookDetailsMap[$bookId])) {
                $syncedBooks[] = $this->formatBookDetail($bookDetailsMap[$bookId], $allProgressByBook[$bookId] ?? []);
            }
        }

        $allAnnotations = $this->annotations->listAllAnnotations([]);
        $bookmarks = [];
        $highlights = [];
        $notes = [];
        $existingBookmarkIds = [];
        $existingHighlightIds = [];
        $existingNoteIds = [];
        foreach ($allAnnotations as $item) {
            $type = (string) ($item['type'] ?? '');
            $itemId = (int) ($item['id'] ?? 0);
            if ($itemId > 0) {
                if ($type === 'bookmark') {
                    $existingBookmarkIds[] = $itemId;
                } elseif ($type === 'highlight') {
                    $existingHighlightIds[] = $itemId;
                } elseif ($type === 'note') {
                    $existingNoteIds[] = $itemId;
                }
            }

            $itemTs = self::parseUtcTimestamp((string) ($item['updated_at'] ?? $item['created_at'] ?? '')) ?? 0;
            if (!$fullSync && $itemTs < $sinceTs) {
                continue;
            }
            if ($type === 'bookmark') {
                $bookmarks[] = $item;
            } elseif ($type === 'highlight') {
                $highlights[] = $item;
            } elseif ($type === 'note') {
                $notes[] = $item;
            }
        }

        return Response::json([
            'ok' => true,
            'full_sync' => $fullSync,
            'server_time_utc' => $serverTimeUtc,
            'existing_book_ids' => $existingBookIds,
            'existing_annotation_ids' => [
                'bookmarks' => $existingBookmarkIds,
                'highlights' => $existingHighlightIds,
                'notes' => $existingNoteIds,
            ],
            'books' => $syncedBooks,
            'annotations' => [
                'bookmarks' => $bookmarks,
                'highlights' => $highlights,
                'notes' => $notes,
            ],
            'collections' => $this->org->listCollections(),
            'series' => $this->org->listSeries(),
            'authors' => $this->org->listAuthors(),
            'smart_shelves' => $this->smartShelves->listQuickLinks(),
            'reader_preferences' => $this->reading->preferences(),
            'storage' => [
                'used_bytes' => $this->books->totalStorageUsedBytes(),
                'quota_bytes' => $this->config->r2MaxStorageBytes(),
                'max_upload_bytes' => $this->config->maxUploadBytes(),
            ],
        ]);
    }

    /**
     * GET /api/v1/books — Filtered, sorted, paginated book catalog.
     */
    public function listBooks(Request $request): Response
    {
        if (($limited = $this->enforceRateLimit($request, 'mobile_read', 300, 60)) !== null) {
            return $limited;
        }

        $filters = [];
        $q = mb_substr(trim((string) ($request->query('q') ?? '')), 0, 200, 'UTF-8');
        if ($q !== '') {
            $filters['q'] = $q;
        }
        $status = trim((string) ($request->query('status') ?? ''));
        if ($status !== '' && in_array($status, FileValidator::READING_STATUSES, true)) {
            $filters['status'] = $status;
        }
        $format = strtolower(trim((string) ($request->query('format') ?? '')));
        if ($format !== '' && in_array($format, ReadingRepository::FORMATS, true)) {
            $filters['format'] = $format;
        }
        if (in_array(strtolower((string) ($request->query('favorite') ?? '')), ['1', 'true', 'yes'], true)) {
            $filters['favorite'] = true;
        }
        $ratingRaw = $request->query('rating');
        if (is_numeric($ratingRaw)) {
            $r = (int) $ratingRaw;
            if ($r >= 1 && $r <= 5) {
                $filters['rating'] = $r;
            }
        }
        $lang = trim((string) ($request->query('language') ?? ''));
        if ($lang !== '') {
            $filters['language'] = mb_substr($lang, 0, 32, 'UTF-8');
        }
        // Filter keys must match BookRepository::buildFilterWhere() ('collection', 'series', 'author', 'genre', 'tag')
        foreach (['collection', 'series', 'author', 'genre', 'tag'] as $fKey) {
            $val = $this->parseId($request->query($fKey));
            if ($val !== null) {
                $filters[$fKey] = $val;
            }
        }

        $sort = trim((string) ($request->query('sort') ?? 'date_added_desc'));
        $perPage = max(1, min(100, (int) ($request->query('per_page') ?? '40')));
        $total = $this->books->countQueryBooks($filters);
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($this->parsePage($request->query('page')), $totalPages);
        $offset = ($page - 1) * $perPage;

        $rows = $this->books->queryBooks($filters, $sort, $perPage, $offset);
        $pageBookIds = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $percentMap = $this->reading->latestPercentByBook($pageBookIds);

        $items = [];
        foreach ($rows as $row) {
            $bid = (int) $row['id'];
            $row['progress_percent'] = $percentMap[$bid] ?? null;
            $row['has_cover'] = !empty($row['cover_storage_key']);
            $row['cover_url'] = $row['has_cover'] ? "/api/v1/books/{$bid}/cover" : null;
            $items[] = $row;
        }

        return Response::json([
            'ok' => true,
            'books' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $totalPages,
            ],
        ]);
    }

    /**
     * GET /api/v1/books/{id} — Full book detail including files, progress, annotations, and summary.
     *
     * @param array<string, string> $params
     */
    public function showBook(Request $request, array $params): Response
    {
        $bookId = $this->parseId($params['id'] ?? null);
        $book = $bookId !== null ? $this->books->findBookById($bookId) : null;
        if ($book === null) {
            return Response::json(['error' => 'Book not found.'], 404);
        }

        $progressByFormat = $this->reading->progressForBook($bookId);
        return Response::json([
            'ok' => true,
            'book' => $this->formatBookDetail($book, $progressByFormat),
            'annotations' => $this->annotations->annotationsForBook($bookId),
            'reading_summary' => $this->stats->bookReadingSummary($bookId),
        ]);
    }

    /**
     * PATCH /api/v1/books/{id} — Updates book metadata and collection assignments.
     *
     * @param array<string, string> $params
     */
    public function updateBook(Request $request, array $params): Response
    {
        $bookId = $this->parseId($params['id'] ?? null);
        $existing = $bookId !== null ? $this->books->findBookById($bookId) : null;
        if ($existing === null) {
            return Response::json(['error' => 'Book not found.'], 404);
        }

        $body = $request->jsonBody();
        $title = array_key_exists('title', $body)
            ? trim((string) $body['title'])
            : (string) $existing['title'];
        if ($title === '') {
            return Response::json(['error' => 'Book title is required.'], 422);
        }

        $rating = $existing['personal_rating'];
        if (array_key_exists('personal_rating', $body)) {
            if ($body['personal_rating'] === null || $body['personal_rating'] === '') {
                $rating = null;
            } elseif (is_numeric($body['personal_rating'])) {
                $r = (int) $body['personal_rating'];
                if ($r < 1 || $r > 5) {
                    return Response::json(['error' => 'Rating must be between 1 and 5.'], 422);
                }
                $rating = $r;
            } else {
                return Response::json(['error' => 'Invalid rating value.'], 422);
            }
        }

        $seriesVolume = $existing['series_volume'];
        if (array_key_exists('series_volume', $body)) {
            if ($body['series_volume'] === null || $body['series_volume'] === '') {
                $seriesVolume = null;
            } elseif (is_numeric($body['series_volume'])) {
                $v = (float) $body['series_volume'];
                if ($v <= 0 || $v > 999999) {
                    return Response::json(['error' => 'Series volume must be greater than 0.'], 422);
                }
                $seriesVolume = round($v, 2);
            } else {
                return Response::json(['error' => 'Invalid series volume.'], 422);
            }
        }

        if (array_key_exists('reading_status', $body)) {
            $candidateStatus = trim((string) $body['reading_status']);
            if (!in_array($candidateStatus, FileValidator::READING_STATUSES, true)) {
                return Response::json(['error' => 'Invalid reading_status value.'], 422);
            }
            $status = $candidateStatus;
        } else {
            $status = (string) $existing['reading_status'];
        }

        $extractNames = static function (mixed $list): array {
            if (!is_array($list)) {
                return [];
            }
            $out = [];
            foreach ($list as $item) {
                $name = is_array($item) ? (string) ($item['name'] ?? '') : (is_string($item) ? $item : '');
                $name = trim($name);
                if ($name !== '') {
                    $out[] = $name;
                }
            }
            return $out;
        };
        $existingAuthors = $extractNames($existing['authors'] ?? []);
        $existingTranslators = $extractNames($existing['translators'] ?? []);
        $existingGenres = $extractNames($existing['genres'] ?? []);
        $existingTags = $extractNames($existing['tags'] ?? []);

        $bookData = [
            'title' => mb_substr($title, 0, 500, 'UTF-8'),
            'subtitle' => array_key_exists('subtitle', $body) ? self::nullableTrimmed($body['subtitle'], 500) : $existing['subtitle'],
            'series_name' => array_key_exists('series_name', $body) ? self::nullableTrimmed($body['series_name'], 255) : $existing['series_name'],
            'series_volume' => $seriesVolume,
            'description' => array_key_exists('description', $body) ? self::nullableTrimmed($body['description'], 10000) : $existing['description'],
            'publisher' => array_key_exists('publisher', $body) ? self::nullableTrimmed($body['publisher'], 255) : $existing['publisher'],
            'publication_date' => array_key_exists('publication_date', $body) ? self::nullableTrimmed($body['publication_date'], 32) : $existing['publication_date'],
            'language' => array_key_exists('language', $body) ? self::nullableTrimmed($body['language'], 32) : $existing['language'],
            'isbn' => array_key_exists('isbn', $body) ? self::nullableTrimmed($body['isbn'], 32) : $existing['isbn'],
            'authors' => array_key_exists('authors', $body) ? self::normalizeStringList($body['authors']) : $existingAuthors,
            'translators' => array_key_exists('translators', $body) ? self::normalizeStringList($body['translators']) : $existingTranslators,
            'genres' => array_key_exists('genres', $body) ? self::normalizeStringList($body['genres']) : $existingGenres,
            'tags' => array_key_exists('tags', $body) ? self::normalizeStringList($body['tags']) : $existingTags,
            'reading_status' => $status,
            'personal_rating' => $rating,
            'is_favorite' => array_key_exists('is_favorite', $body)
                ? (is_bool($body['is_favorite'])
                    ? $body['is_favorite']
                    : (filter_var($body['is_favorite'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false))
                : (bool) $existing['is_favorite'],
        ];

        $collectionIds = null;
        if (array_key_exists('collection_ids', $body) && is_array($body['collection_ids'])) {
            $collectionIds = [];
            foreach ($body['collection_ids'] as $cid) {
                if (is_numeric($cid) && (int) $cid > 0) {
                    $collectionIds[] = (int) $cid;
                }
            }
        }

        $this->books->updateBook($bookId, $bookData, $collectionIds);
        $updated = $this->books->findBookById($bookId);

        return Response::json([
            'ok' => true,
            'book' => $updated !== null ? $this->formatBookDetail($updated, $this->reading->progressForBook($bookId)) : null,
        ]);
    }

    /**
     * DELETE /api/v1/books/{id} — Deletes a book record and removes all associated storage objects.
     *
     * @param array<string, string> $params
     */
    public function deleteBook(Request $request, array $params): Response
    {
        if (($limited = $this->enforceRateLimit($request, 'mobile_write', 240, 60)) !== null) {
            return $limited;
        }

        $bookId = $this->parseId($params['id'] ?? null);
        if ($bookId === null) {
            return Response::json(['error' => 'Book not found.'], 404);
        }

        $deleted = $this->books->deleteBook($bookId);
        if ($deleted === null) {
            return Response::json(['error' => 'Book not found.'], 404);
        }

        $keys = is_array($deleted['file_keys'] ?? null) ? $deleted['file_keys'] : [];
        if (!empty($deleted['cover_storage_key']) && is_string($deleted['cover_storage_key'])) {
            $keys[] = $deleted['cover_storage_key'];
        }
        foreach ($keys as $key) {
            if (is_string($key) && $key !== '') {
                try {
                    $this->storage->deleteObject($key);
                } catch (Throwable) {
                    // Non-fatal orphan can be pruned via /system
                }
            }
        }

        $this->audit?->record('mobile.book_deleted', 'ok', $request->clientIp(), 'book:' . $bookId);
        return Response::json(['ok' => true, 'book_id' => $bookId]);
    }

    /**
     * POST /api/v1/books/{id}/favorite
     *
     * @param array<string, string> $params
     */
    public function toggleFavorite(Request $request, array $params): Response
    {
        $bookId = $this->parseId($params['id'] ?? null);
        if ($bookId === null) {
            return Response::json(['error' => 'Book not found.'], 404);
        }

        $next = $this->books->toggleFavorite($bookId);
        if ($next === null) {
            return Response::json(['error' => 'Book not found.'], 404);
        }

        return Response::json([
            'ok' => true,
            'book_id' => $bookId,
            'is_favorite' => $next,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /**
     * POST /api/v1/books/{id}/status
     *
     * @param array<string, string> $params
     */
    public function updateStatus(Request $request, array $params): Response
    {
        $bookId = $this->parseId($params['id'] ?? null);
        if ($bookId === null || $this->books->findBookById($bookId) === null) {
            return Response::json(['error' => 'Book not found.'], 404);
        }

        $body = $request->jsonBody();
        $raw = strtolower(trim((string) ($body['reading_status'] ?? $body['status'] ?? '')));
        if (!in_array($raw, FileValidator::READING_STATUSES, true)) {
            return Response::json(['error' => 'Invalid reading status.'], 422);
        }

        $this->books->updateReadingStatus($bookId, $raw);
        return Response::json([
            'ok' => true,
            'book_id' => $bookId,
            'reading_status' => $raw,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /**
     * POST /api/v1/books/{id}/rating
     *
     * @param array<string, string> $params
     */
    public function updateRating(Request $request, array $params): Response
    {
        $bookId = $this->parseId($params['id'] ?? null);
        if ($bookId === null || $this->books->findBookById($bookId) === null) {
            return Response::json(['error' => 'Book not found.'], 404);
        }

        $body = $request->jsonBody();
        // Accept Android's primary 'rating' key (and 'personal_rating' as alias); reject missing/malformed payloads
        $hasKey = array_key_exists('rating', $body) || array_key_exists('personal_rating', $body);
        if (!$hasKey) {
            return Response::json(['error' => 'Missing rating field.'], 422);
        }
        $rawRating = array_key_exists('rating', $body) ? $body['rating'] : $body['personal_rating'];
        $rating = null;
        if ($rawRating !== '' && $rawRating !== null) {
            if (!is_numeric($rawRating)) {
                return Response::json(['error' => 'Invalid rating value.'], 422);
            }
            $r = (int) $rawRating;
            if ($r < 1 || $r > 5) {
                return Response::json(['error' => 'Rating must be between 1 and 5.'], 422);
            }
            $rating = $r;
        }

        $this->books->updatePersonalRating($bookId, $rating);
        return Response::json([
            'ok' => true,
            'book_id' => $bookId,
            'personal_rating' => $rating,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /**
     * GET /api/v1/books/{id}/cover — Streams cover with ETag & 304 Not Modified support.
     *
     * @param array<string, string> $params
     */
    public function cover(Request $request, array $params): Response
    {
        $bookId = $this->parseId($params['id'] ?? null);
        $coverKey = $bookId !== null ? $this->books->findCoverKeyById($bookId) : null;
        if ($coverKey === null) {
            return Response::json(['error' => 'Cover not found.'], 404);
        }

        $etag = '"' . sha1($coverKey) . '"';
        $cacheControl = 'private, max-age=604800, must-revalidate';
        if (self::matchesIfNoneMatch($request->header('if-none-match'), $etag)) {
            return Response::notModified([
                'ETag' => $etag,
                'Cache-Control' => $cacheControl,
            ]);
        }

        try {
            $bytes = $this->storage->getObject($coverKey);
        } catch (Throwable) {
            return Response::json(['error' => 'Unable to load cover from storage.'], 502);
        }

        if ($bytes === null || $bytes === '') {
            return Response::json(['error' => 'Cover not found.'], 404);
        }

        $ext = strtolower(pathinfo($coverKey, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            default => 'image/jpeg',
        };

        return Response::binary($bytes, $mime, [
            'ETag' => $etag,
            'Cache-Control' => $cacheControl,
        ]);
    }

    // =========================================================================
    // Files, Reading Progress & Preferences
    // =========================================================================

    /**
     * GET /api/v1/books/{id}/files/{fileId}/source — Presigned R2 GET or local raw fallback.
     *
     * @param array<string, string> $params
     */
    public function fileSource(Request $request, array $params): Response
    {
        $file = $this->resolveFile($params);
        if ($file === null) {
            return Response::json(['error' => 'File not found.'], 404);
        }

        $bookId = (int) $file['book_id'];
        $fileId = (int) $file['id'];

        if ($this->storage->isLocal()) {
            $url = "/api/v1/books/{$bookId}/files/{$fileId}/raw";
            $requiresAuth = true;
        } else {
            try {
                $url = $this->storage->presignGet((string) $file['storage_key'], 300, null);
                $requiresAuth = false;
            } catch (Throwable) {
                return Response::json(['error' => 'Could not prepare download URL from storage.'], 502);
            }
        }

        return Response::json([
            'ok' => true,
            'url' => $url,
            'requires_auth' => $requiresAuth,
            'size' => (int) $file['file_size_bytes'],
            'format' => (string) $file['format'],
            'filename' => FileValidator::sanitizeFilename((string) $file['original_filename']),
            'mime' => (string) $file['mime_type'],
            'sha256' => (string) $file['sha256_checksum'],
        ]);
    }

    /**
     * GET /api/v1/books/{id}/files/{fileId}/raw — Local storage streaming fallback for dev/tests.
     *
     * @param array<string, string> $params
     */
    public function fileRaw(Request $request, array $params): Response
    {
        $file = $this->resolveFile($params);
        if ($file === null || !$this->storage->isLocal()) {
            return Response::json(['error' => 'File not found.'], 404);
        }

        if ($this->storage instanceof LocalStorage) {
            $localPath = $this->storage->localPathForKey((string) $file['storage_key']);
            if ($localPath === null) {
                return Response::json(['error' => 'File not found.'], 404);
            }
            return Response::file($localPath, (string) $file['mime_type'], [
                'Content-Disposition' => 'inline',
                'Cache-Control' => 'private, no-store',
            ]);
        }

        $bytes = $this->storage->getObject((string) $file['storage_key']);
        if ($bytes === null) {
            return Response::json(['error' => 'File not found.'], 404);
        }

        return Response::binary($bytes, (string) $file['mime_type'], [
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * GET /api/v1/books/{id}/progress[?format=epub]
     *
     * @param array<string, string> $params
     */
    public function getProgress(Request $request, array $params): Response
    {
        $bookId = $this->parseId($params['id'] ?? null);
        if ($bookId === null || $this->books->findBookById($bookId) === null) {
            return Response::json(['error' => 'Book not found.'], 404);
        }

        $format = strtolower(trim((string) ($request->query('format') ?? '')));
        if ($format !== '') {
            if (!in_array($format, ReadingRepository::FORMATS, true)) {
                return Response::json(['error' => 'Unknown format.'], 422);
            }
            return Response::json([
                'ok' => true,
                'progress' => $this->reading->progressForBookFormat($bookId, $format),
            ]);
        }

        return Response::json([
            'ok' => true,
            'progress_by_format' => $this->reading->progressForBook($bookId),
        ]);
    }

    /**
     * POST /api/v1/books/{id}/progress — Conflict-safe cross-device progress sync (returns 200 or 409).
     *
     * @param array<string, string> $params
     */
    public function saveProgress(Request $request, array $params): Response
    {
        $bookId = $this->parseId($params['id'] ?? null);
        $book = $bookId !== null ? $this->books->findBookById($bookId) : null;
        if ($book === null) {
            return Response::json(['error' => 'Book not found.'], 404);
        }

        $body = $request->jsonBody();
        $format = strtolower(trim((string) ($body['format'] ?? '')));
        if (!in_array($format, ReadingRepository::FORMATS, true)) {
            return Response::json(['error' => 'Unknown format.'], 422);
        }

        $position = $body['position'] ?? null;
        if (!is_array($position) || $position === []) {
            return Response::json(['error' => 'Missing reading position.'], 422);
        }

        $fileId = null;
        if (isset($body['file_id']) && is_numeric($body['file_id'])) {
            $candidate = (int) $body['file_id'];
            foreach ($book['files'] as $f) {
                if ((int) $f['id'] === $candidate && (string) $f['format'] === $format) {
                    $fileId = $candidate;
                    break;
                }
            }
        }

        $label = isset($body['label']) && is_string($body['label']) ? trim($body['label']) : null;
        $percent = isset($body['percent']) && is_numeric($body['percent']) ? (float) $body['percent'] : null;
        $baseUpdatedAt = isset($body['base_updated_at']) && is_string($body['base_updated_at'])
            ? trim($body['base_updated_at'])
            : null;
        $force = !empty($body['force']);

        $result = $this->reading->saveProgressWithSync(
            (int) $book['id'],
            $fileId,
            $format,
            $position,
            $label !== '' ? $label : null,
            $percent,
            $baseUpdatedAt !== '' ? $baseUpdatedAt : null,
            $force
        );

        if ($result['conflict']) {
            return Response::json([
                'ok' => false,
                'conflict' => true,
                'server_progress' => $result['server_progress'],
            ], 409);
        }

        if (!$result['ok']) {
            return Response::json(['error' => 'Reading position was rejected.'], 422);
        }

        return Response::json([
            'ok' => true,
            'updated_at' => $result['updated_at'],
        ]);
    }

    /**
     * GET /api/v1/reader/preferences
     */
    public function getReaderPreferences(Request $request): Response
    {
        return Response::json([
            'ok' => true,
            'preferences' => $this->reading->preferences(),
        ]);
    }

    /**
     * POST /api/v1/reader/preferences
     */
    public function saveReaderPreferences(Request $request): Response
    {
        $body = $request->jsonBody();
        $partial = isset($body['preferences']) && is_array($body['preferences']) ? $body['preferences'] : $body;
        $saved = $this->reading->updatePreferences(is_array($partial) ? $partial : []);

        return Response::json([
            'ok' => true,
            'preferences' => $saved,
        ]);
    }

    // =========================================================================
    // Bookmarks, Highlights & Notes
    // =========================================================================

    /**
     * GET /api/v1/annotations — Cross-library Notebook query.
     */
    public function listAllAnnotations(Request $request): Response
    {
        $type = (string) ($request->query('type') ?? 'all');
        if (!in_array($type, ['all', 'highlight', 'note', 'bookmark'], true)) {
            $type = 'all';
        }
        $color = (string) ($request->query('color') ?? '');
        if (!in_array($color, AnnotationRepository::HIGHLIGHT_COLORS, true)) {
            $color = '';
        }
        $bookId = $this->parseId($request->query('book_id') ?? $request->query('book'));
        $q = trim((string) ($request->query('q') ?? ''));

        $all = $this->annotations->listAllAnnotations([
            'type' => $type,
            'color' => $color !== '' ? $color : null,
            'book_id' => $bookId,
            'q' => $q,
        ]);

        $perPage = max(1, min(100, (int) ($request->query('per_page') ?? '50')));
        $total = count($all);
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($this->parsePage($request->query('page')), $totalPages);
        $items = array_slice($all, ($page - 1) * $perPage, $perPage);

        return Response::json([
            'ok' => true,
            'items' => $items,
            'counts' => $this->annotations->totalCounts(),
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $totalPages,
            ],
        ]);
    }

    /**
     * GET /api/v1/books/{id}/annotations[?format=epub]
     *
     * @param array<string, string> $params
     */
    public function listBookAnnotations(Request $request, array $params): Response
    {
        $bookId = $this->parseId($params['id'] ?? null);
        if ($bookId === null || $this->books->findBookById($bookId) === null) {
            return Response::json(['error' => 'Book not found.'], 404);
        }

        $format = strtolower(trim((string) ($request->query('format') ?? '')));
        if (!in_array($format, ReadingRepository::FORMATS, true)) {
            $format = null;
        }

        return Response::json([
            'ok' => true,
            'book_id' => $bookId,
            'annotations' => $this->annotations->annotationsForBook($bookId, $format),
        ]);
    }

    /**
     * POST /api/v1/books/{id}/bookmarks
     *
     * @param array<string, string> $params
     */
    public function createBookmark(Request $request, array $params): Response
    {
        $book = $this->resolveBook($params);
        if ($book === null) {
            return Response::json(['error' => 'Book not found.'], 404);
        }

        $body = $request->jsonBody();
        $position = $body['position'] ?? null;
        if (!is_array($position) || $position === []) {
            return Response::json(['error' => 'Missing bookmark position.'], 422);
        }

        [$fileId, $format] = $this->resolveFileAndFormat($book, $body);
        $label = trim((string) ($body['label'] ?? ''));
        $locationLabel = isset($body['location_label']) && is_string($body['location_label'])
            ? trim($body['location_label'])
            : null;

        $created = $this->annotations->createBookmark((int) $book['id'], $fileId, $format, $label, $position, $locationLabel);
        if ($created === null) {
            return Response::json(['error' => 'Could not save bookmark.'], 422);
        }

        return Response::json(['ok' => true, 'bookmark' => $created], 201);
    }

    /**
     * PATCH /api/v1/books/{id}/bookmarks/{itemId}
     *
     * @param array<string, string> $params
     */
    public function updateBookmark(Request $request, array $params): Response
    {
        $book = $this->resolveBook($params);
        $itemId = $this->parseId($params['itemId'] ?? null);
        if ($book === null || $itemId === null) {
            return Response::json(['error' => 'Bookmark not found.'], 404);
        }

        $body = $request->jsonBody();
        $label = trim((string) ($body['label'] ?? ''));
        if ($label === '') {
            return Response::json(['error' => 'Bookmark label cannot be empty.'], 422);
        }

        $updated = $this->annotations->updateBookmark((int) $book['id'], $itemId, $label);
        if ($updated === null) {
            return Response::json(['error' => 'Bookmark not found.'], 404);
        }

        return Response::json(['ok' => true, 'bookmark' => $updated]);
    }

    /**
     * DELETE /api/v1/books/{id}/bookmarks/{itemId}
     *
     * @param array<string, string> $params
     */
    public function deleteBookmark(Request $request, array $params): Response
    {
        $book = $this->resolveBook($params);
        $itemId = $this->parseId($params['itemId'] ?? null);
        if ($book === null || $itemId === null) {
            return Response::json(['error' => 'Bookmark not found.'], 404);
        }

        if (!$this->annotations->deleteBookmark((int) $book['id'], $itemId)) {
            return Response::json(['error' => 'Bookmark not found.'], 404);
        }

        return Response::json(['ok' => true, 'deleted_id' => $itemId]);
    }

    /**
     * POST /api/v1/books/{id}/highlights
     *
     * @param array<string, string> $params
     */
    public function createHighlight(Request $request, array $params): Response
    {
        $book = $this->resolveBook($params);
        if ($book === null) {
            return Response::json(['error' => 'Book not found.'], 404);
        }

        $body = $request->jsonBody();
        $selectedText = trim((string) ($body['selected_text'] ?? ''));
        $position = $body['position'] ?? null;
        if ($selectedText === '' || !is_array($position) || $position === []) {
            return Response::json(['error' => 'Highlight requires selected_text and position.'], 422);
        }

        [$fileId, $format] = $this->resolveFileAndFormat($book, $body);
        $color = (string) ($body['color'] ?? 'amber');
        $note = isset($body['note']) && is_string($body['note']) ? $body['note'] : null;
        $locationLabel = isset($body['location_label']) && is_string($body['location_label'])
            ? trim($body['location_label'])
            : null;

        $created = $this->annotations->createHighlight(
            (int) $book['id'],
            $fileId,
            $format,
            $selectedText,
            $color,
            $note,
            $position,
            $locationLabel
        );
        if ($created === null) {
            return Response::json(['error' => 'Could not save highlight.'], 422);
        }

        return Response::json(['ok' => true, 'highlight' => $created], 201);
    }

    /**
     * PATCH /api/v1/books/{id}/highlights/{itemId}
     *
     * @param array<string, string> $params
     */
    public function updateHighlight(Request $request, array $params): Response
    {
        $book = $this->resolveBook($params);
        $itemId = $this->parseId($params['itemId'] ?? null);
        if ($book === null || $itemId === null) {
            return Response::json(['error' => 'Highlight not found.'], 404);
        }

        $existing = $this->annotations->findHighlight((int) $book['id'], $itemId);
        if ($existing === null) {
            return Response::json(['error' => 'Highlight not found.'], 404);
        }

        $body = $request->jsonBody();
        $color = array_key_exists('color', $body) && is_string($body['color'])
            ? $body['color']
            : (string) $existing['color'];
        $note = array_key_exists('note', $body)
            ? (is_string($body['note']) ? $body['note'] : null)
            : (is_string($existing['note'] ?? null) ? $existing['note'] : null);

        $updated = $this->annotations->updateHighlight((int) $book['id'], $itemId, $color, $note);
        if ($updated === null) {
            return Response::json(['error' => 'Highlight not found.'], 404);
        }

        return Response::json(['ok' => true, 'highlight' => $updated]);
    }

    /**
     * DELETE /api/v1/books/{id}/highlights/{itemId}
     *
     * @param array<string, string> $params
     */
    public function deleteHighlight(Request $request, array $params): Response
    {
        $book = $this->resolveBook($params);
        $itemId = $this->parseId($params['itemId'] ?? null);
        if ($book === null || $itemId === null) {
            return Response::json(['error' => 'Highlight not found.'], 404);
        }

        if (!$this->annotations->deleteHighlight((int) $book['id'], $itemId)) {
            return Response::json(['error' => 'Highlight not found.'], 404);
        }

        return Response::json(['ok' => true, 'deleted_id' => $itemId]);
    }

    /**
     * POST /api/v1/books/{id}/notes
     *
     * @param array<string, string> $params
     */
    public function createNote(Request $request, array $params): Response
    {
        $book = $this->resolveBook($params);
        if ($book === null) {
            return Response::json(['error' => 'Book not found.'], 404);
        }

        $body = $request->jsonBody();
        $noteBody = trim((string) ($body['body'] ?? ''));
        if ($noteBody === '') {
            return Response::json(['error' => 'Note body cannot be empty.'], 422);
        }

        [$fileId, $format] = $this->resolveFileAndFormat($book, $body);
        $title = isset($body['title']) && is_string($body['title']) ? $body['title'] : null;
        $position = isset($body['position']) && is_array($body['position']) && $body['position'] !== []
            ? $body['position']
            : null;
        $locationLabel = isset($body['location_label']) && is_string($body['location_label'])
            ? trim($body['location_label'])
            : null;

        $created = $this->annotations->createNote((int) $book['id'], $fileId, $format, $title, $noteBody, $position, $locationLabel);
        if ($created === null) {
            return Response::json(['error' => 'Could not save note.'], 422);
        }

        return Response::json(['ok' => true, 'note' => $created], 201);
    }

    /**
     * PATCH /api/v1/books/{id}/notes/{itemId}
     *
     * @param array<string, string> $params
     */
    public function updateNote(Request $request, array $params): Response
    {
        $book = $this->resolveBook($params);
        $itemId = $this->parseId($params['itemId'] ?? null);
        if ($book === null || $itemId === null) {
            return Response::json(['error' => 'Note not found.'], 404);
        }

        $existing = $this->annotations->findNote((int) $book['id'], $itemId);
        if ($existing === null) {
            return Response::json(['error' => 'Note not found.'], 404);
        }

        $body = $request->jsonBody();
        $title = array_key_exists('title', $body)
            ? (is_string($body['title']) ? $body['title'] : null)
            : (is_string($existing['title'] ?? null) ? $existing['title'] : null);
        $noteBody = array_key_exists('body', $body) && is_string($body['body'])
            ? trim($body['body'])
            : (string) $existing['body'];
        if ($noteBody === '') {
            return Response::json(['error' => 'Note body cannot be empty.'], 422);
        }

        $updated = $this->annotations->updateNote((int) $book['id'], $itemId, $title, $noteBody);
        if ($updated === null) {
            return Response::json(['error' => 'Note not found.'], 404);
        }

        return Response::json(['ok' => true, 'note' => $updated]);
    }

    /**
     * DELETE /api/v1/books/{id}/notes/{itemId}
     *
     * @param array<string, string> $params
     */
    public function deleteNote(Request $request, array $params): Response
    {
        $book = $this->resolveBook($params);
        $itemId = $this->parseId($params['itemId'] ?? null);
        if ($book === null || $itemId === null) {
            return Response::json(['error' => 'Note not found.'], 404);
        }

        if (!$this->annotations->deleteNote((int) $book['id'], $itemId)) {
            return Response::json(['error' => 'Note not found.'], 404);
        }

        return Response::json(['ok' => true, 'deleted_id' => $itemId]);
    }

    // =========================================================================
    // Reading Sessions, Statistics & Organization
    // =========================================================================

    /**
     * POST /api/v1/books/{id}/sessions
     *
     * @param array<string, string> $params
     */
    public function startSession(Request $request, array $params): Response
    {
        $book = $this->resolveBook($params);
        if ($book === null) {
            return Response::json(['error' => 'Book not found.'], 404);
        }

        $body = $request->jsonBody();
        [$fileId, $format] = $this->resolveFileAndFormat($book, $body);
        $progressStart = isset($body['progress_start']) && is_numeric($body['progress_start'])
            ? (float) $body['progress_start']
            : null;

        $sessionId = $this->stats->startSession((int) $book['id'], $fileId, $format, $progressStart);
        return Response::json(['ok' => true, 'session_id' => $sessionId], 201);
    }

    /**
     * PATCH /api/v1/books/{id}/sessions/{sessionId}
     *
     * @param array<string, string> $params
     */
    public function updateSession(Request $request, array $params): Response
    {
        $bookId = $this->parseId($params['id'] ?? null);
        $sessionId = $this->parseId($params['sessionId'] ?? null);
        if ($bookId === null || $sessionId === null) {
            return Response::json(['error' => 'Session not found.'], 404);
        }

        $body = $request->jsonBody();
        $duration = max(0, (int) ($body['duration_seconds'] ?? 0));
        $progressEnd = isset($body['progress_end']) && is_numeric($body['progress_end'])
            ? (float) $body['progress_end']
            : null;

        $ok = $this->stats->updateSession($bookId, $sessionId, $duration, $progressEnd);
        if (!$ok) {
            return Response::json(['error' => 'Session not found.'], 404);
        }

        return Response::json(['ok' => true, 'session_id' => $sessionId]);
    }

    /**
     * GET /api/v1/stats
     */
    public function stats(Request $request): Response
    {
        if (($limited = $this->enforceRateLimit($request, 'mobile_stats', 60, 60)) !== null) {
            return $limited;
        }

        return Response::json([
            'ok' => true,
            'stats' => $this->stats->overview(),
            'recent_sessions' => $this->stats->listRecentHistory(10),
            'storage_quota_bytes' => $this->config->r2MaxStorageBytes(),
        ]);
    }

    /**
     * GET /api/v1/history
     */
    public function history(Request $request): Response
    {
        $bookId = $this->parseId($request->query('book_id') ?? $request->query('book'));
        $perPage = max(1, min(100, (int) ($request->query('per_page') ?? '50')));
        $summary = $this->stats->historySummary($bookId);
        $total = (int) ($summary['total_sessions'] ?? 0);
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($this->parsePage($request->query('page')), $totalPages);
        $offset = ($page - 1) * $perPage;

        return Response::json([
            'ok' => true,
            'summary' => $summary,
            'sessions' => $this->stats->listRecentHistory($perPage, $bookId, $offset),
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $totalPages,
            ],
        ]);
    }

    /**
     * GET /api/v1/collections
     */
    public function listCollections(Request $request): Response
    {
        $q = trim((string) ($request->query('q') ?? ''));
        return Response::json([
            'ok' => true,
            'collections' => $this->org->listCollections($q !== '' ? $q : null),
        ]);
    }

    /**
     * POST /api/v1/collections
     */
    public function createCollection(Request $request): Response
    {
        $body = $request->jsonBody();
        $name = trim((string) ($body['name'] ?? ''));
        $desc = isset($body['description']) && is_string($body['description']) ? trim($body['description']) : null;
        if ($name === '') {
            return Response::json(['error' => 'Collection name is required.'], 422);
        }

        $res = $this->org->createCollection($name, $desc !== '' ? $desc : null);
        if (!$res['ok']) {
            return Response::json(['error' => (string) ($res['error'] ?? 'Could not create collection.')], 422);
        }

        return Response::json(['ok' => true, 'id' => $res['id']], 201);
    }

    /**
     * GET /api/v1/series
     */
    public function listSeries(Request $request): Response
    {
        $q = trim((string) ($request->query('q') ?? ''));
        return Response::json([
            'ok' => true,
            'series' => $this->org->listSeries($q !== '' ? $q : null),
        ]);
    }

    /**
     * GET /api/v1/authors
     */
    public function listAuthors(Request $request): Response
    {
        $q = trim((string) ($request->query('q') ?? ''));
        return Response::json([
            'ok' => true,
            'authors' => $this->org->listAuthors($q !== '' ? $q : null),
        ]);
    }

    /**
     * GET /api/v1/smart-shelves
     */
    public function listSmartShelves(Request $request): Response
    {
        $q = trim((string) ($request->query('q') ?? ''));
        return Response::json([
            'ok' => true,
            'smart_shelves' => $this->smartShelves->listAll($this->books, $q !== '' ? $q : null),
        ]);
    }

    /**
     * GET /api/v1/search?q=...
     */
    public function quickSearch(Request $request): Response
    {
        if (($limited = $this->enforceRateLimit($request, 'mobile_search', 120, 60)) !== null) {
            return $limited;
        }

        $q = mb_substr(trim((string) ($request->query('q') ?? '')), 0, 200, 'UTF-8');
        $limit = max(1, min(20, (int) ($request->query('limit') ?? '10')));
        return Response::json([
            'ok' => true,
            'results' => $q === ''
                ? ['books' => [], 'authors' => [], 'series' => [], 'collections' => []]
                : $this->org->quickSearch($q, $limit),
        ]);
    }

    // =========================================================================
    // Internal Helpers
    // =========================================================================

    private function enforceRateLimit(Request $request, string $scope, int $maxHits, int $windowSeconds): ?Response
    {
        if ($this->rateLimiter === null) {
            return null;
        }
        $identifier = (string) ($this->mobileAuth->currentTokenId() ?? $request->clientIp());
        $rl = $this->rateLimiter->consumeBucket($scope, $identifier, $maxHits, $windowSeconds);
        if (!$rl['allowed']) {
            return Response::json([
                'ok' => false,
                'error' => 'Too many requests. Please wait a moment and retry.',
                'retry_after' => $rl['retry_after'],
            ], 429)->withHeader('Retry-After', (string) $rl['retry_after']);
        }
        return null;
    }

    /**
     * @param array<string, mixed> $book
     * @param array<string, array<string, mixed>> $progressByFormat
     * @return array<string, mixed>
     */
    private function formatBookDetail(array $book, array $progressByFormat): array
    {
        $bookId = (int) $book['id'];
        $hasCover = !empty($book['cover_storage_key']);
        $book['has_cover'] = $hasCover;
        $book['cover_url'] = $hasCover ? "/api/v1/books/{$bookId}/cover" : null;
        $book['progress_by_format'] = $progressByFormat;
        return $book;
    }

    /**
     * @param array<string, string> $params
     * @return array<string, mixed>|null
     */
    private function resolveBook(array $params): ?array
    {
        $bookId = $this->parseId($params['id'] ?? null);
        return $bookId !== null ? $this->books->findBookById($bookId) : null;
    }

    /**
     * @param array<string, string> $params
     * @return array<string, mixed>|null
     */
    private function resolveFile(array $params): ?array
    {
        $bookId = $this->parseId($params['id'] ?? null);
        $fileId = $this->parseId($params['fileId'] ?? null);
        if ($bookId === null || $fileId === null) {
            return null;
        }
        return $this->books->findFileById($bookId, $fileId);
    }

    /**
     * @param array<string, mixed> $book
     * @param array<string, mixed> $body
     * @return array{0: ?int, 1: ?string}
     */
    private function resolveFileAndFormat(array $book, array $body): array
    {
        $fileId = null;
        $format = isset($body['format']) && is_string($body['format'])
            ? strtolower(trim($body['format']))
            : null;
        if ($format !== null && !in_array($format, ReadingRepository::FORMATS, true)) {
            $format = null;
        }

        if (isset($body['file_id']) && is_numeric($body['file_id'])) {
            $candidate = (int) $body['file_id'];
            foreach ($book['files'] ?? [] as $f) {
                if ((int) $f['id'] === $candidate) {
                    $fileFormat = (string) $f['format'];
                    if ($format === null || $format === $fileFormat) {
                        $fileId = $candidate;
                        $format = $fileFormat;
                    }
                    break;
                }
            }
        }

        return [$fileId, $format];
    }

    private static function nullableTrimmed(mixed $value, int $maxLen): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        return $trimmed !== '' ? mb_substr($trimmed, 0, $maxLen, 'UTF-8') : null;
    }

    /**
     * @return list<string>
     */
    private static function normalizeStringList(mixed $value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if (count($out) >= 50) {
                break;
            }
            if (is_string($item)) {
                $clean = trim($item);
                if ($clean !== '') {
                    $out[] = mb_substr($clean, 0, 255, 'UTF-8');
                }
            }
        }
        return $out;
    }

    private static function parseUtcTimestamp(string $raw): ?int
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($trimmed, new \DateTimeZone('UTC')))->getTimestamp();
        } catch (Throwable) {
            return null;
        }
    }
}
