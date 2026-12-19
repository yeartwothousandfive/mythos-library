<?php

declare(strict_types=1);

namespace Mythos\Controllers;

use Mythos\Config\Config;
use Mythos\Core\AuditLogger;
use Mythos\Core\Csrf;
use Mythos\Core\Flash;
use Mythos\Core\RateLimiter;
use Mythos\Core\Request;
use Mythos\Core\Response;
use Mythos\Core\View;
use Mythos\Repositories\AnnotationRepository;
use Mythos\Repositories\BookRepository;
use Mythos\Repositories\OrganizationRepository;
use Mythos\Repositories\ReadingRepository;
use Mythos\Repositories\StatsRepository;
use Mythos\Services\FileValidator;
use Mythos\Services\MetadataLookupService;
use Mythos\Storage\LocalStorage;
use Mythos\Storage\StorageInterface;
use Throwable;

final class BookController extends BaseController
{
    private Config $config;
    private BookRepository $books;
    private StorageInterface $storage;
    private View $view;
    private ?ReadingRepository $reading;
    private ?OrganizationRepository $org;
    private ?AnnotationRepository $annotations;
    private ?StatsRepository $stats;
    private MetadataLookupService $metadataLookup;
    private ?AuditLogger $audit;
    private ?RateLimiter $rateLimiter;

    public function __construct(
        Config $config,
        BookRepository $books,
        StorageInterface $storage,
        View $view,
        ?ReadingRepository $reading = null,
        ?OrganizationRepository $org = null,
        ?AnnotationRepository $annotations = null,
        ?StatsRepository $stats = null,
        ?MetadataLookupService $metadataLookup = null,
        ?AuditLogger $audit = null,
        ?RateLimiter $rateLimiter = null
    ) {
        $this->reading = $reading;
        $this->org = $org;
        $this->annotations = $annotations;
        $this->stats = $stats;
        $this->metadataLookup = $metadataLookup ?? new MetadataLookupService();
        $this->audit = $audit;
        $this->rateLimiter = $rateLimiter;
        $this->config = $config;
        $this->books = $books;
        $this->storage = $storage;
        $this->view = $view;
    }

    /**
     * GET /manage — Manage Books & Direct-to-R2 Upload Studio.
     */
    public function manage(Request $request): Response
    {
        $allBooks = $this->books->listBooks('date_added_desc');
        $usedBytes = $this->books->totalStorageUsedBytes();
        $maxBytes = $this->config->r2MaxStorageBytes();
        $percentUsed = $maxBytes > 0 ? min(100.0, round(($usedBytes / $maxBytes) * 100, 1)) : 0.0;

        $html = $this->view->render('books/manage', [
            'pageTitle' => 'Manage Books — Mythos Library',
            'activeNav' => 'manage',
            'csrfToken' => Csrf::token(),
            'sessionIdleMinutes' => $this->config->sessionIdleMinutes(),
            'flashes' => Flash::consume(),
            'extraScripts' => ['/assets/js/uploader.js', '/assets/js/book-detail.js'],
            'books' => $allBooks,
            'seriesNames' => $this->books->listSeriesNames(),
            'usedBytes' => $usedBytes,
            'maxBytes' => $maxBytes,
            'percentUsed' => $percentUsed,
            'maxUploadMb' => $this->config->maxUploadMb(),
            'maxUploadBytes' => $this->config->maxUploadBytes(),
            'storageBackend' => $this->storage->backendName(),
            'storageConfigured' => $this->storage->isConfigured(),
            'storageIsLocal' => $this->storage->isLocal(),
        ], 'layouts/base');

        return Response::html($html)
            ->withHeader('Content-Security-Policy', Response::manageContentSecurityPolicy());
    }

    /**
     * GET /books/{id} — Book Detail View.
     *
     * @param array<string, string> $params
     */
    public function show(Request $request, array $params): Response
    {
        $id = $this->parseId($params['id'] ?? null);
        $book = $id !== null ? $this->books->findBookById($id) : null;
        if ($book === null) {
            return $this->notFound();
        }

        $readingProgress = [];
        if ($this->reading !== null) {
            try {
                $readingProgress = $this->reading->progressForBook($id);
            } catch (Throwable $e) {
                error_log('[Mythos Book Detail] progress lookup failed: ' . $e->getMessage());
            }
        }

        $allCollections = [];
        if ($this->org !== null) {
            try {
                $allCollections = $this->org->listCollections();
            } catch (Throwable $e) {
                error_log('[Mythos Book Detail] collections lookup failed: ' . $e->getMessage());
            }
        }

        $bookAnnotations = ['bookmarks' => [], 'highlights' => [], 'notes' => []];
        if ($this->annotations !== null) {
            try {
                $bookAnnotations = $this->annotations->annotationsForBook($id);
            } catch (Throwable $e) {
                error_log('[Mythos Book Detail] annotations lookup failed: ' . $e->getMessage());
            }
        }

        $readingSummary = ['total_seconds' => 0, 'session_count' => 0, 'last_session_at' => null];
        $recentHistory = [];
        if ($this->stats !== null) {
            try {
                $readingSummary = $this->stats->bookReadingSummary($id);
                $recentHistory = $this->stats->listHistoryForBook($id, 5);
            } catch (Throwable $e) {
                error_log('[Mythos Book Detail] reading history lookup failed: ' . $e->getMessage());
            }
        }

        $html = $this->view->render('books/show', [
            'pageTitle' => $book['title'] . ' — Mythos Library',
            'activeNav' => 'library',
            'backHref' => '/library',
            'appBarTitle' => 'Book Details',
            'readingProgress' => $readingProgress,
            'allCollections' => $allCollections,
            'annotations' => $bookAnnotations,
            'readingSummary' => $readingSummary,
            'recentHistory' => $recentHistory,
            'csrfToken' => Csrf::token(),
            'sessionIdleMinutes' => $this->config->sessionIdleMinutes(),
            'flashes' => Flash::consume(),
            'extraScripts' => ['/assets/js/uploader.js', '/assets/js/book-detail.js', '/assets/js/organization.js', '/assets/js/annotations.js'],
            'book' => $book,
            'maxUploadMb' => $this->config->maxUploadMb(),
            'maxUploadBytes' => $this->config->maxUploadBytes(),
            'storageConfigured' => $this->storage->isConfigured(),
        ], 'layouts/base');

        return Response::html($html);
    }

    /**
     * GET /books/{id}/edit — Edit Metadata & Cover.
     *
     * @param array<string, string> $params
     */
    public function editForm(Request $request, array $params): Response
    {
        $id = $this->parseId($params['id'] ?? null);
        $book = $id !== null ? $this->books->findBookById($id) : null;
        if ($book === null) {
            return $this->notFound();
        }

        $allCollections = [];
        if ($this->org !== null) {
            try {
                $allCollections = $this->org->listCollections();
            } catch (Throwable) {
                $allCollections = [];
            }
        }

        $html = $this->view->render('books/edit', [
            'pageTitle' => 'Edit: ' . $book['title'] . ' — Mythos Library',
            'activeNav' => 'library',
            'backHref' => '/books/' . $id,
            'appBarTitle' => 'Edit Book',
            'csrfToken' => Csrf::token(),
            'sessionIdleMinutes' => $this->config->sessionIdleMinutes(),
            'flashes' => Flash::consume(),
            'extraScripts' => ['/assets/js/book-detail.js'],
            'book' => $book,
            'authorNames' => $this->books->listAuthorNames(),
            'seriesNames' => $this->books->listSeriesNames(),
            'genreNames' => $this->books->listGenreNames(),
            'tagNames' => $this->books->listTagNames(),
            'allCollections' => $allCollections,
            'storageConfigured' => $this->storage->isConfigured(),
        ], 'layouts/base');

        return Response::html($html);
    }

    /**
     * POST /books/{id}/edit — Persist Metadata & Optional Custom Cover.
     *
     * @param array<string, string> $params
     */
    public function update(Request $request, array $params): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            Flash::set('error', 'Security token mismatch. Please try submitting again.');
            return Response::redirect('/books/' . ($params['id'] ?? ''));
        }

        $id = $this->parseId($params['id'] ?? null);
        $existing = $id !== null ? $this->books->findBookById($id) : null;
        if ($existing === null) {
            return $this->notFound();
        }

        $title = trim((string) ($request->post('title') ?? ''));
        if ($title === '') {
            Flash::set('error', 'Book title is required.');
            return Response::redirect('/books/' . $id . '/edit');
        }

        $seriesName = trim((string) ($request->post('series_name') ?? ''));
        $seriesVolumeRaw = trim((string) ($request->post('series_volume') ?? ''));
        $seriesVolume = null;
        if ($seriesVolumeRaw !== '') {
            if (!is_numeric($seriesVolumeRaw) || (float) $seriesVolumeRaw <= 0 || (float) $seriesVolumeRaw > 99999) {
                Flash::set('error', 'Series volume must be a valid positive number (e.g. 1 or 2.5).');
                return Response::redirect('/books/' . $id . '/edit');
            }
            $seriesVolume = round((float) $seriesVolumeRaw, 2);
        }

        $ratingRaw = trim((string) ($request->post('personal_rating') ?? ''));
        $personalRating = null;
        if ($ratingRaw !== '') {
            if (preg_match('/^[1-5]$/', $ratingRaw) !== 1) {
                Flash::set('error', 'Personal rating must be between 1 and 5 stars.');
                return Response::redirect('/books/' . $id . '/edit');
            }
            $personalRating = (int) $ratingRaw;
        }

        $rawStatus = $request->post('reading_status');
        if ($rawStatus !== null && trim($rawStatus) !== '' && !in_array(trim($rawStatus), FileValidator::READING_STATUSES, true)) {
            Flash::set('error', 'Invalid reading status selected.');
            return Response::redirect('/books/' . $id . '/edit');
        }
        $validatedStatus = ($rawStatus !== null && trim($rawStatus) !== '')
            ? trim($rawStatus)
            : (string) $existing['reading_status'];

        $isbnRaw = self::nullableTrim($request->post('isbn'), 32);
        if ($isbnRaw !== null && preg_match('/^[0-9Xx\-\s]{6,32}$/', $isbnRaw) !== 1) {
            Flash::set('error', 'ISBN may only contain digits, hyphens, spaces, and X.');
            return Response::redirect('/books/' . $id . '/edit');
        }

        $languageRaw = self::nullableTrim($request->post('language'), 32);
        if ($languageRaw !== null && preg_match('/^[A-Za-z0-9_\-\s]{1,32}$/', $languageRaw) !== 1) {
            Flash::set('error', 'Language code contains invalid characters.');
            return Response::redirect('/books/' . $id . '/edit');
        }

        $oldCoverKey = $existing['cover_storage_key'] !== null ? (string) $existing['cover_storage_key'] : null;
        $newCoverKey = $oldCoverKey;
        $uploadedNewCover = false;
        $remoteCoverWarning = null;
        $removeCover = $request->post('remove_cover') === '1';

        // Handle optional custom cover upload
        $coverFile = $request->file('cover_image');
        if ($coverFile !== null && (int) ($coverFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if ((int) ($coverFile['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
                Flash::set('error', 'Cover image upload failed. Please ensure the image is under 5 MB.');
                return Response::redirect('/books/' . $id . '/edit');
            }

            if (!$this->storage->isConfigured()) {
                Flash::set('error', 'Storage is not configured; cannot upload custom cover.');
                return Response::redirect('/books/' . $id . '/edit');
            }

            $tmpPath = (string) ($coverFile['tmp_name'] ?? '');
            $bytes = ($tmpPath !== '' && is_file($tmpPath)) ? file_get_contents($tmpPath) : false;
            if (!is_string($bytes)) {
                Flash::set('error', 'Unable to read uploaded cover image.');
                return Response::redirect('/books/' . $id . '/edit');
            }

            $validation = FileValidator::validateCoverImage($bytes, $this->config->maxCoverBytes());
            if (!$validation['ok']) {
                Flash::set('error', (string) ($validation['error'] ?? 'Invalid cover image.'));
                return Response::redirect('/books/' . $id . '/edit');
            }

            $candidateKey = FileValidator::generateStorageKey('covers', (string) $validation['ext']);
            try {
                $this->storage->putObject($candidateKey, $bytes, (string) $validation['mime']);
                $newCoverKey = $candidateKey;
                $uploadedNewCover = true;
            } catch (Throwable $e) {
                error_log('[Mythos Cover Upload] ' . $e->getMessage());
                Flash::set('error', 'Could not store custom cover image. Please check storage configuration.');
                return Response::redirect('/books/' . $id . '/edit');
            }
        } elseif ($removeCover) {
            $newCoverKey = null;
        } else {
            // Optional online metadata cover URL (strictly allowlisted & validated server-side)
            $remoteCoverUrl = trim((string) ($request->post('remote_cover_url') ?? ''));
            if ($remoteCoverUrl !== '' && $this->storage->isConfigured()) {
                $fetched = $this->metadataLookup->fetchCoverImage($remoteCoverUrl, $this->config->maxCoverBytes());
                if ($fetched['ok'] && isset($fetched['bytes'], $fetched['mime'], $fetched['ext'])) {
                    $candidateKey = FileValidator::generateStorageKey('covers', (string) $fetched['ext']);
                    try {
                        $this->storage->putObject($candidateKey, (string) $fetched['bytes'], (string) $fetched['mime']);
                        $newCoverKey = $candidateKey;
                        $uploadedNewCover = true;
                    } catch (Throwable $e) {
                        error_log('[Mythos Remote Cover Store] ' . $e->getMessage());
                        $remoteCoverWarning = 'Book details saved, but the remote cover could not be stored.';
                    }
                } else {
                    $remoteCoverWarning = 'Book details saved, but the selected remote cover could not be fetched.';
                }
            }
        }

        $bookData = [
            'title' => mb_substr($title, 0, 500, 'UTF-8'),
            'subtitle' => self::nullableTrim($request->post('subtitle'), 500),
            'series_name' => $seriesName !== '' ? mb_substr($seriesName, 0, 255, 'UTF-8') : null,
            'series_volume' => $seriesName !== '' ? $seriesVolume : null,
            'description' => self::nullableTrim($request->post('description'), 20000),
            'publisher' => self::nullableTrim($request->post('publisher'), 255),
            'publication_date' => self::nullableTrim($request->post('publication_date'), 32),
            'language' => $languageRaw,
            'isbn' => $isbnRaw,
            'cover_storage_key' => $newCoverKey,
            'personal_rating' => $personalRating,
            'reading_status' => $validatedStatus,
            'is_favorite' => $request->post('is_favorite') === '1',
            'authors' => self::splitCommaList((string) ($request->post('authors') ?? '')),
            'translators' => self::splitCommaList((string) ($request->post('translators') ?? '')),
            'genres' => self::splitCommaList((string) ($request->post('genres') ?? '')),
            'tags' => self::splitCommaList((string) ($request->post('tags') ?? '')),
        ];

        $collectionIds = null;
        if ($request->post('collections_submitted') === '1') {
            $collectionIds = array_values(array_filter(
                array_map(static fn (string $v): int => (int) $v, $request->postArray('collection_ids')),
                static fn (int $cid): bool => $cid > 0
            ));
        }

        try {
            // Single atomic transaction updates metadata, taxonomies, cover key, and collections together
            $this->books->updateBook($id, $bookData, $collectionIds);
        } catch (Throwable $e) {
            if ($uploadedNewCover && $newCoverKey !== null) {
                $this->safeDelete($newCoverKey);
            }
            error_log('[Mythos Update Book] ' . $e->getMessage());
            Flash::set('error', 'Failed to update book details.');
            return Response::redirect('/books/' . $id . '/edit');
        }

        // Delete superseded cover from R2 after DB commit succeeds
        if ($oldCoverKey !== null && $oldCoverKey !== $newCoverKey) {
            $this->safeDelete($oldCoverKey);
        }

        if ($remoteCoverWarning !== null) {
            Flash::set('warning', $remoteCoverWarning);
        } else {
            Flash::set('success', 'Book details saved.');
        }
        return Response::redirect('/books/' . $id);
    }

    /**
     * POST /books/{id}/delete — Safe book deletion (DB + all attached files & cover from R2).
     *
     * @param array<string, string> $params
     */
    public function delete(Request $request, array $params): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            Flash::set('error', 'Invalid security token. Book was not deleted.');
            return Response::redirect('/library');
        }

        $id = $this->parseId($params['id'] ?? null);
        $deleted = $id !== null ? $this->books->deleteBook($id) : null;
        if ($deleted === null) {
            Flash::set('warning', 'Book was not found or already deleted.');
            return Response::redirect('/library');
        }

        $deletedObjects = 0;
        foreach ($deleted['file_keys'] as $key) {
            if ($this->safeDelete($key)) {
                $deletedObjects++;
            }
        }
        if ($deleted['cover_storage_key'] !== null) {
            $this->safeDelete($deleted['cover_storage_key']);
        }

        $this->audit?->record('book.delete', 'ok', $request->clientIp(), 'book:' . $id, [
            'title' => $deleted['title'],
            'deleted_files' => $deletedObjects,
        ]);

        $returnTo = $request->post('return_to') === '/manage' ? '/manage' : '/library';
        Flash::set(
            'success',
            sprintf(
                'Deleted "%s" and cleaned up %d stored file%s.',
                $deleted['title'],
                $deletedObjects,
                $deletedObjects === 1 ? '' : 's'
            )
        );
        return Response::redirect($returnTo);
    }

    /**
     * POST /books/{id}/favorite — Toggle favorite status.
     *
     * @param array<string, string> $params
     */
    public function toggleFavorite(Request $request, array $params): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            return $request->expectsJson()
                ? Response::json(['error' => 'Invalid CSRF token.'], 403)
                : Response::redirect('/library');
        }

        $id = $this->parseId($params['id'] ?? null);
        $newState = $id !== null ? $this->books->toggleFavorite($id) : null;
        if ($newState === null) {
            return $request->expectsJson()
                ? Response::json(['error' => 'Book not found.'], 404)
                : $this->notFound();
        }

        if ($request->expectsJson()) {
            return Response::json(['ok' => true, 'is_favorite' => $newState]);
        }

        return Response::redirect('/books/' . $id);
    }

    /**
     * POST /books/{id}/status — Quick update reading status.
     *
     * @param array<string, string> $params
     */
    public function updateStatus(Request $request, array $params): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            return $request->expectsJson()
                ? Response::json(['error' => 'Invalid CSRF token.'], 403)
                : Response::redirect('/library');
        }

        $id = $this->parseId($params['id'] ?? null);
        $rawStatus = trim((string) ($request->post('reading_status') ?? ''));
        if (!in_array($rawStatus, FileValidator::READING_STATUSES, true)) {
            if ($request->expectsJson()) {
                return Response::json(['error' => 'Invalid reading status.'], 422);
            }
            Flash::set('error', 'Invalid reading status.');
            return Response::redirect($id !== null ? '/books/' . $id : '/library');
        }
        $status = $rawStatus;
        if ($id === null || !$this->books->updateReadingStatus($id, $status)) {
            return $request->expectsJson()
                ? Response::json(['error' => 'Book not found.'], 404)
                : $this->notFound();
        }

        if ($request->expectsJson()) {
            return Response::json([
                'ok' => true,
                'reading_status' => $status,
                'label' => FileValidator::readingStatusLabel($status),
            ]);
        }

        Flash::set('success', 'Reading status updated to ' . FileValidator::readingStatusLabel($status) . '.');
        return Response::redirect('/books/' . $id);
    }

    /**
     * POST /books/{id}/rating — Quick update personal star rating (1..5 or null to clear).
     *
     * @param array<string, string> $params
     */
    public function updateRating(Request $request, array $params): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            return $request->expectsJson()
                ? Response::json(['error' => 'Invalid CSRF token.'], 403)
                : Response::redirect('/library');
        }

        $id = $this->parseId($params['id'] ?? null);
        if ($id === null) {
            return $request->expectsJson()
                ? Response::json(['error' => 'Book not found.'], 404)
                : $this->notFound();
        }

        $raw = $request->post('personal_rating');
        if ($raw === null) {
            $json = $request->jsonBody();
            if (array_key_exists('personal_rating', $json)) {
                $raw = $json['personal_rating'];
            }
        }

        $rating = null;
        if ($raw !== null && $raw !== '' && $raw !== 0 && $raw !== '0') {
            $rawStr = is_int($raw) ? (string) $raw : (is_string($raw) ? trim($raw) : '');
            if (preg_match('/^[1-5]$/', $rawStr) !== 1) {
                if ($request->expectsJson()) {
                    return Response::json(['error' => 'Rating must be between 1 and 5 stars.'], 422);
                }
                Flash::set('error', 'Rating must be between 1 and 5 stars.');
                return Response::redirect('/books/' . $id);
            }
            $rating = (int) $rawStr;
        }

        if (!$this->books->updatePersonalRating($id, $rating)) {
            return $request->expectsJson()
                ? Response::json(['error' => 'Book not found.'], 404)
                : $this->notFound();
        }

        if ($request->expectsJson()) {
            return Response::json([
                'ok' => true,
                'personal_rating' => $rating,
            ]);
        }

        Flash::set('success', $rating !== null ? "Rated {$rating} / 5 stars." : 'Rating cleared.');
        return Response::redirect('/books/' . $id);
    }

    /**
     * GET /books/{id}/cover — Authenticated private cover proxy with ETag caching.
     *
     * @param array<string, string> $params
     */
    public function cover(Request $request, array $params): Response
    {
        $id = $this->parseId($params['id'] ?? null);
        $coverKey = $id !== null ? $this->books->findCoverKeyById($id) : null;
        if ($coverKey === null) {
            return new Response(404, '');
        }

        $etag = '"' . sha1($coverKey) . '"';
        $cacheControl = 'private, max-age=3600, must-revalidate';
        if (self::matchesIfNoneMatch($request->header('if-none-match'), $etag)) {
            return Response::notModified([
                'ETag' => $etag,
                'Cache-Control' => $cacheControl,
            ]);
        }

        try {
            $bytes = $this->storage->getObject($coverKey);
        } catch (Throwable $e) {
            error_log('[Mythos Cover Proxy] ' . $e->getMessage());
            return new Response(502, '');
        }

        if ($bytes === null || $bytes === '') {
            return new Response(404, '');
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

    /**
     * GET /books/{id}/files/{fileId}/download — Private file download (short-lived presigned R2 GET or local stream).
     *
     * @param array<string, string> $params
     */
    public function downloadFile(Request $request, array $params): Response
    {
        $bookId = $this->parseId($params['id'] ?? null);
        $fileId = $this->parseId($params['fileId'] ?? null);
        if ($bookId === null || $fileId === null) {
            return $this->notFound();
        }

        $file = $this->books->findFileById($bookId, $fileId);
        if ($file === null) {
            return $this->notFound();
        }

        $storageKey = (string) $file['storage_key'];
        $filename = FileValidator::sanitizeFilename((string) $file['original_filename']);

        if (!$this->storage->isLocal()) {
            $signedUrl = $this->storage->presignGet($storageKey, 120, $filename);
            return Response::redirect($signedUrl, 302);
        }

        $asciiFallback = preg_replace('/[^A-Za-z0-9._ -]/', '_', $filename) ?: 'book';
        $asciiFallback = str_replace('"', '', $asciiFallback);
        $disposition = 'attachment; filename="' . $asciiFallback . '"; filename*=UTF-8\'\'' . rawurlencode($filename);

        if ($this->storage instanceof LocalStorage) {
            $localPath = $this->storage->localPathForKey($storageKey);
            if ($localPath === null) {
                return $this->notFound();
            }
            return Response::file($localPath, (string) $file['mime_type'], [
                'Content-Disposition' => $disposition,
                'Cache-Control' => 'private, no-store',
            ]);
        }

        $bytes = $this->storage->getObject($storageKey);
        if ($bytes === null) {
            return $this->notFound();
        }

        return Response::binary($bytes, (string) $file['mime_type'], [
            'Content-Disposition' => $disposition,
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * POST /books/{id}/files/{fileId}/primary — Marks a specific format as the primary book file.
     *
     * @param array<string, string> $params
     */
    public function setPrimaryFile(Request $request, array $params): Response
    {
        $bookId = $this->parseId($params['id'] ?? null);
        $fileId = $this->parseId($params['fileId'] ?? null);
        if (!Csrf::verify($request->csrfToken()) || $bookId === null || $fileId === null) {
            Flash::set('error', 'Unable to update primary format.');
            return Response::redirect('/library');
        }

        if ($this->books->setPrimaryFile($bookId, $fileId)) {
            Flash::set('success', 'Primary format updated.');
        } else {
            Flash::set('warning', 'Requested file was not found on this book.');
        }

        return Response::redirect('/books/' . $bookId);
    }

    /**
     * POST /books/{id}/files/{fileId}/delete — Removes a single attached file from DB and storage.
     *
     * @param array<string, string> $params
     */
    public function deleteFile(Request $request, array $params): Response
    {
        $bookId = $this->parseId($params['id'] ?? null);
        $fileId = $this->parseId($params['fileId'] ?? null);
        if (!Csrf::verify($request->csrfToken()) || $bookId === null || $fileId === null) {
            Flash::set('error', 'Invalid security token.');
            return Response::redirect('/library');
        }

        $deleted = $this->books->deleteFile($bookId, $fileId);
        if ($deleted !== null) {
            $this->safeDelete((string) $deleted['storage_key']);
            $this->audit?->record('book.file_delete', 'ok', $request->clientIp(), "book:{$bookId}/file:{$fileId}", [
                'filename' => (string) ($deleted['original_filename'] ?? ''),
            ]);
            Flash::set('success', 'Removed file "' . $deleted['original_filename'] . '" from storage.');
        } else {
            Flash::set('warning', 'Requested file was not found or already removed.');
        }

        return Response::redirect('/books/' . $bookId);
    }

    /**
     * GET /api/metadata/search?q=...&provider=all|google|openlibrary — Online metadata lookup.
     */
    public function metadataSearch(Request $request): Response
    {
        if ($this->rateLimiter !== null) {
            $rl = $this->rateLimiter->consumeBucket('metadata_search', $request->clientIp(), 30, 60);
            if (!$rl['allowed']) {
                return Response::json(['error' => 'Too many metadata lookups. Please wait a moment.'], 429)
                    ->withHeader('Retry-After', (string) $rl['retry_after']);
            }
        }

        $q = trim((string) ($request->query('q') ?? ''));
        $provider = trim((string) ($request->query('provider') ?? 'all'));
        if (mb_strlen($q, 'UTF-8') < 2) {
            return Response::json(['error' => 'Please enter at least 2 characters (title, author, or ISBN).'], 422);
        }

        $res = $this->metadataLookup->search($q, $provider, 6);
        $items = [];
        foreach ($res['results'] as $item) {
            $coverUrl = isset($item['cover_url']) && is_string($item['cover_url']) ? $item['cover_url'] : null;
            $item['cover_preview_url'] = ($coverUrl !== null && MetadataLookupService::isAllowedCoverUrl($coverUrl))
                ? '/api/metadata/cover-preview?url=' . rawurlencode($coverUrl)
                : null;
            $items[] = $item;
        }

        return Response::json([
            'ok' => true,
            'query' => $q,
            'results' => $items,
            'warnings' => $res['errors'] !== [] ? ['One or more metadata providers did not respond.'] : [],
        ]);
    }

    /**
     * GET /api/metadata/cover-preview?url=... — Authenticated SSRF-safe cover preview proxy.
     */
    public function metadataCoverPreview(Request $request): Response
    {
        if ($this->rateLimiter !== null) {
            $rl = $this->rateLimiter->consumeBucket('metadata_cover', $request->clientIp(), 60, 60);
            if (!$rl['allowed']) {
                return (new Response(429, ''))->withHeader('Retry-After', (string) $rl['retry_after']);
            }
        }
        $url = trim((string) ($request->query('url') ?? ''));
        if (!MetadataLookupService::isAllowedCoverUrl($url)) {
            return new Response(400, '');
        }

        $fetched = $this->metadataLookup->fetchCoverImage($url, $this->config->maxCoverBytes());
        if (!$fetched['ok'] || !isset($fetched['bytes'], $fetched['mime'])) {
            return new Response(404, '');
        }

        return Response::binary((string) $fetched['bytes'], (string) $fetched['mime'], [
            'Cache-Control' => 'private, max-age=600',
        ]);
    }

    /**
     * POST /books/bulk — Batch-update status, favorite, collection, series, tags, genres, or delete books.
     */
    public function bulkAction(Request $request): Response
    {
        $returnTo = \Mythos\Core\Auth::sanitizeNextPath($request->post('return_to') ?? '/library');
        if (!Csrf::verify($request->csrfToken())) {
            return $request->expectsJson()
                ? Response::json(['error' => 'Invalid CSRF token.'], 403)
                : $this->bulkFail('Security token expired. Please try again.', $returnTo);
        }

        $body = $request->expectsJson() ? $request->jsonBody() : [];
        $rawIds = $request->expectsJson()
            ? (is_array($body['book_ids'] ?? null) ? $body['book_ids'] : [])
            : $request->postArray('book_ids');

        $bookIds = [];
        foreach ($rawIds as $v) {
            $id = (int) $v;
            if ($id > 0) {
                $bookIds[$id] = $id;
            }
            if (count($bookIds) >= 500) {
                break;
            }
        }
        $bookIds = array_values($bookIds);

        if ($bookIds === []) {
            return $request->expectsJson()
                ? Response::json(['error' => 'Please select at least one book.'], 422)
                : $this->bulkFail('Please select at least one book.', $returnTo);
        }

        $action = trim((string) ($body['action'] ?? $request->post('action') ?? ''));
        $count = 0;
        $message = '';

        switch ($action) {
            case 'status':
                $rawStatus = trim((string) ($body['status'] ?? $request->post('status') ?? ''));
                if (!in_array($rawStatus, FileValidator::READING_STATUSES, true)) {
                    return $request->expectsJson()
                        ? Response::json(['error' => 'Please choose a valid reading status.'], 422)
                        : $this->bulkFail('Please choose a valid reading status.', $returnTo);
                }
                $count = $this->books->bulkUpdateStatus($bookIds, $rawStatus);
                $message = sprintf('Updated reading status to %s for %d book(s).', FileValidator::readingStatusLabel($rawStatus), $count);
                break;

            case 'favorite':
                $count = $this->books->bulkSetFavorite($bookIds, true);
                $message = sprintf('Marked %d book(s) as favorite.', $count);
                break;

            case 'unfavorite':
                $count = $this->books->bulkSetFavorite($bookIds, false);
                $message = sprintf('Removed favorite mark from %d book(s).', $count);
                break;

            case 'collection_add':
                $collectionId = $this->parseId((string) ($body['collection_id'] ?? $request->post('collection_id') ?? ''));
                if ($this->org === null || $collectionId === null || $this->org->findCollectionById($collectionId) === null) {
                    return $request->expectsJson()
                        ? Response::json(['error' => 'Please choose a valid collection.'], 422)
                        : $this->bulkFail('Please choose a valid collection.', $returnTo);
                }
                foreach ($bookIds as $bid) {
                    if ($this->org->addBookToCollection($collectionId, $bid)) {
                        $count++;
                    }
                }
                $message = sprintf('Added %d book(s) to collection.', $count);
                break;

            case 'collection_remove':
                $collectionId = $this->parseId((string) ($body['collection_id'] ?? $request->post('collection_id') ?? ''));
                if ($this->org === null || $collectionId === null) {
                    return $request->expectsJson()
                        ? Response::json(['error' => 'Please choose a valid collection.'], 422)
                        : $this->bulkFail('Please choose a valid collection.', $returnTo);
                }
                foreach ($bookIds as $bid) {
                    if ($this->org->removeBookFromCollection($collectionId, $bid)) {
                        $count++;
                    }
                }
                $message = sprintf('Removed %d book(s) from collection.', $count);
                break;

            case 'series_set':
                $seriesName = trim((string) ($body['series_name'] ?? $request->post('series_name') ?? ''));
                $count = $this->books->bulkSetSeries($bookIds, $seriesName !== '' ? $seriesName : null);
                $message = $seriesName !== ''
                    ? sprintf('Assigned %d book(s) to series "%s".', $count, $seriesName)
                    : sprintf('Cleared series from %d book(s).', $count);
                break;

            case 'tag_add':
                $tags = self::splitCommaList((string) ($body['tags'] ?? $request->post('tags') ?? ''));
                if ($tags === []) {
                    return $request->expectsJson()
                        ? Response::json(['error' => 'Please enter at least one tag.'], 422)
                        : $this->bulkFail('Please enter at least one tag.', $returnTo);
                }
                $count = $this->books->bulkAddTags($bookIds, $tags);
                $message = sprintf('Added tag(s) to %d book(s).', $count);
                break;

            case 'genre_add':
                $genres = self::splitCommaList((string) ($body['genres'] ?? $request->post('genres') ?? ''));
                if ($genres === []) {
                    return $request->expectsJson()
                        ? Response::json(['error' => 'Please enter at least one genre.'], 422)
                        : $this->bulkFail('Please enter at least one genre.', $returnTo);
                }
                $count = $this->books->bulkAddGenres($bookIds, $genres);
                $message = sprintf('Added genre(s) to %d book(s).', $count);
                break;

            case 'delete':
                $deletedObjects = 0;
                foreach ($bookIds as $bid) {
                    $deleted = $this->books->deleteBook($bid);
                    if ($deleted !== null) {
                        $count++;
                        foreach ($deleted['file_keys'] as $key) {
                            if ($this->safeDelete($key)) {
                                $deletedObjects++;
                            }
                        }
                        if ($deleted['cover_storage_key'] !== null) {
                            $this->safeDelete($deleted['cover_storage_key']);
                        }
                    }
                }
                $this->audit?->record('book.bulk_delete', 'ok', $request->clientIp(), 'books:bulk', [
                    'deleted_books' => $count,
                    'deleted_files' => $deletedObjects,
                ]);
                $message = sprintf('Deleted %d book(s) and cleaned up %d stored file(s).', $count, $deletedObjects);
                break;

            default:
                return $request->expectsJson()
                    ? Response::json(['error' => 'Unsupported bulk action.'], 422)
                    : $this->bulkFail('Please choose a bulk action to apply.', $returnTo);
        }

        if ($request->expectsJson()) {
            return Response::json(['ok' => true, 'affected' => $count, 'message' => $message]);
        }

        Flash::set('success', $message);
        return Response::redirect($returnTo);
    }

    /**
     * POST /share-target — Server-side fallback when the PWA Web Share Target isn't intercepted by sw.js.
     */
    public function shareTargetFallback(Request $request): Response
    {
        return Response::redirect('/manage?shared=1');
    }

    private function bulkFail(string $msg, string $returnTo): Response
    {
        Flash::set('error', $msg);
        return Response::redirect($returnTo);
    }

    private function notFound(): Response
    {
        return $this->renderNotFound($this->view, $this->config);
    }

    private function safeDelete(string $key): bool
    {
        try {
            return $this->storage->deleteObject($key);
        } catch (Throwable $e) {
            error_log('[Mythos Storage Delete] ' . $e->getMessage());
            return false;
        }
    }

    private static function nullableTrim(?string $value, int $maxLength): ?string
    {
        if ($value === null) {
            return null;
        }
        $clean = trim($value);
        if ($clean === '') {
            return null;
        }
        return mb_substr($clean, 0, $maxLength, 'UTF-8');
    }

    /**
     * @return list<string>
     */
    private static function splitCommaList(string $raw, int $maxItems = 50): array
    {
        $items = [];
        foreach (explode(',', $raw) as $part) {
            $clean = trim($part);
            if ($clean !== '') {
                $items[] = $clean;
                if (count($items) >= $maxItems) {
                    break;
                }
            }
        }
        return $items;
    }
}
