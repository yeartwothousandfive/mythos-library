<?php

declare(strict_types=1);

namespace Mythos\Controllers;

use Mythos\Config\Config;
use Mythos\Core\Csrf;
use Mythos\Core\Flash;
use Mythos\Core\Request;
use Mythos\Core\Response;
use Mythos\Core\View;
use Mythos\Repositories\AnnotationRepository;
use Mythos\Repositories\BookRepository;
use Mythos\Repositories\ReadingRepository;
use Mythos\Services\FileValidator;
use Mythos\Storage\LocalStorage;
use Mythos\Storage\StorageInterface;
use Throwable;

/**
 * Phase 3 & 5 — built-in readers (EPUB/MOBI/CBZ via foliate-js, PDF via PDF.js, plain TXT),
 * format-specific progress saving, and in-reader bookmarks, highlights & notes.
 */
final class ReaderController extends BaseController
{
    private Config $config;
    private BookRepository $books;
    private ReadingRepository $reading;
    private StorageInterface $storage;
    private View $view;
    private ?AnnotationRepository $annotations;

    public function __construct(
        Config $config,
        BookRepository $books,
        ReadingRepository $reading,
        StorageInterface $storage,
        View $view,
        ?AnnotationRepository $annotations = null
    ) {
        $this->config = $config;
        $this->books = $books;
        $this->reading = $reading;
        $this->storage = $storage;
        $this->view = $view;
        $this->annotations = $annotations;
    }

    /**
     * Maps a stored format to the reader engine that renders it.
     */
    public static function engineForFormat(string $format): string
    {
        return match ($format) {
            'epub', 'mobi', 'cbz' => 'foliate',
            'pdf' => 'pdf',
            'txt' => 'txt',
            default => 'unsupported', // CBR (RAR) archives cannot be unpacked in the browser
        };
    }

    /**
     * GET /reading — the "Reading" tab: jump straight back into the last unfinished book.
     */
    public function resume(Request $request): Response
    {
        $last = null;
        try {
            $last = $this->reading->lastReading();
        } catch (Throwable $e) {
            error_log('[Mythos Reader] resume lookup failed: ' . $e->getMessage());
        }

        if ($last === null) {
            Flash::set('info', 'Nothing in progress yet. Open a book from your shelf to start reading.');
            return Response::redirect('/library');
        }

        return Response::redirect('/books/' . (int) $last['id'] . '/read');
    }

    /**
     * GET /books/{id}/read[?file={fileId}] — full-screen reader.
     *
     * @param array<string, string> $params
     */
    public function read(Request $request, array $params): Response
    {
        $bookId = $this->parseId($params['id'] ?? null);
        $book = $bookId !== null ? $this->books->findBookById($bookId) : null;
        if ($book === null) {
            return $this->notFound();
        }

        $files = $book['files'] ?? [];
        if ($files === []) {
            Flash::set('warning', 'This book has no readable file attached yet.');
            return Response::redirect('/books/' . $bookId);
        }

        // Optional deep-link jump target (?bookmark=ID, ?highlight=ID, or ?note=ID)
        $initialTarget = null;
        $targetFileId = null;
        $targetFormat = null;
        if ($this->annotations !== null) {
            try {
                $bmId = $this->parseId($request->query('bookmark'));
                $hlId = $this->parseId($request->query('highlight'));
                $noteId = $this->parseId($request->query('note'));
                if ($bmId !== null) {
                    $bm = $this->annotations->findBookmark($bookId, $bmId);
                    if ($bm !== null && is_array($bm['position'])) {
                        $initialTarget = ['type' => 'bookmark', 'id' => $bmId, 'position' => $bm['position']];
                        $targetFileId = $bm['book_file_id'];
                        $targetFormat = $bm['format'];
                    }
                } elseif ($hlId !== null) {
                    $hl = $this->annotations->findHighlight($bookId, $hlId);
                    if ($hl !== null && is_array($hl['position'])) {
                        $initialTarget = ['type' => 'highlight', 'id' => $hlId, 'position' => $hl['position']];
                        $targetFileId = $hl['book_file_id'];
                        $targetFormat = $hl['format'];
                    }
                } elseif ($noteId !== null) {
                    $nt = $this->annotations->findNote($bookId, $noteId);
                    if ($nt !== null && is_array($nt['position'])) {
                        $initialTarget = ['type' => 'note', 'id' => $noteId, 'position' => $nt['position']];
                        $targetFileId = $nt['book_file_id'];
                        $targetFormat = $nt['format'];
                    }
                }
            } catch (Throwable $e) {
                error_log('[Mythos Reader] annotation target lookup failed: ' . $e->getMessage());
            }
        }

        $file = null;
        $requestedFileId = $this->parseId($request->query('file')) ?? $targetFileId;
        if ($requestedFileId !== null) {
            foreach ($files as $candidate) {
                if ((int) $candidate['id'] === $requestedFileId) {
                    $file = $candidate;
                    break;
                }
            }
        }
        if ($file === null && $targetFormat !== null) {
            foreach ($files as $candidate) {
                if ((string) $candidate['format'] === $targetFormat) {
                    $file = $candidate;
                    break;
                }
            }
        }
        $bookProgressMap = $this->reading->progressForBook($bookId);
        if ($file === null) {
            $file = $this->pickDefaultFile($files, $bookProgressMap);
        }

        $format = (string) $file['format'];
        $engine = self::engineForFormat($format);
        $progress = $bookProgressMap[$format] ?? null;

        // If deep-link belongs to a different format than the explicitly chosen file, ignore its position
        if ($initialTarget !== null && $targetFormat !== null && $targetFormat !== $format) {
            $initialTarget = null;
        }

        $bookAnnotations = ['bookmarks' => [], 'highlights' => [], 'notes' => []];
        if ($this->annotations !== null) {
            try {
                $bookAnnotations = $this->annotations->annotationsForBook($bookId, $format);
            } catch (Throwable $e) {
                error_log('[Mythos Reader] annotations lookup failed: ' . $e->getMessage());
            }
        }

        // Opening a book counts as "reading" (updates last opened + status) even before the first page turn.
        try {
            $this->reading->markOpened($bookId);
        } catch (Throwable $e) {
            error_log('[Mythos Reader] markOpened failed: ' . $e->getMessage());
        }

        $readableFiles = array_map(static fn (array $f): array => [
            'id' => (int) $f['id'],
            'format' => (string) $f['format'],
            'name' => (string) $f['original_filename'],
            'active' => (int) $f['id'] === (int) $file['id'],
        ], $files);

        $html = $this->view->render('reader/show', [
            'pageTitle' => $book['title'] . ' — Mythos Library',
            'csrfToken' => Csrf::token(),
            'sessionIdleMinutes' => $this->config->sessionIdleMinutes(),
            'book' => $book,
            'file' => $file,
            'engine' => $engine,
            'format' => $format,
            'progress' => $progress,
            'preferences' => $this->reading->preferences(),
            'annotations' => $bookAnnotations,
            'initialTarget' => $initialTarget,
            'readableFiles' => $readableFiles,
            'extraScripts' => [],
        ], 'layouts/reader');

        return Response::html($html)
            ->withHeader('X-Frame-Options', 'SAMEORIGIN')
            ->withHeader('Content-Security-Policy', Response::readerContentSecurityPolicy());
    }

    /**
     * GET /api/books/{id}/files/{fileId}/source — where the browser should fetch the book bytes from.
     *
     * @param array<string, string> $params
     */
    public function source(Request $request, array $params): Response
    {
        $file = $this->resolveFile($params);
        if ($file === null) {
            return Response::json(['error' => 'File not found.'], 404);
        }

        $bookId = (int) $file['book_id'];
        $fileId = (int) $file['id'];

        if ($this->storage->isLocal()) {
            $url = "/books/{$bookId}/files/{$fileId}/raw";
        } else {
            try {
                // Not a "download": no attachment disposition, so the browser can read it with fetch().
                $url = $this->storage->presignGet((string) $file['storage_key'], 180, null);
            } catch (Throwable $e) {
                error_log('[Mythos Reader] presign failed: ' . $e->getMessage());
                return Response::json(['error' => 'Could not prepare this file for reading.'], 502);
            }
        }

        return Response::json([
            'url' => $url,
            'size' => (int) $file['file_size_bytes'],
            'format' => (string) $file['format'],
            'filename' => FileValidator::sanitizeFilename((string) $file['original_filename']),
            'mime' => (string) $file['mime_type'],
        ]);
    }

    /**
     * GET /books/{id}/files/{fileId}/raw — inline stream for the local dev storage backend only.
     * (With R2 the reader fetches a short-lived presigned URL instead.)
     *
     * @param array<string, string> $params
     */
    public function raw(Request $request, array $params): Response
    {
        $file = $this->resolveFile($params);
        if ($file === null || !$this->storage->isLocal()) {
            return $this->notFound();
        }

        if ($this->storage instanceof LocalStorage) {
            $localPath = $this->storage->localPathForKey((string) $file['storage_key']);
            if ($localPath === null) {
                return $this->notFound();
            }
            return Response::file($localPath, (string) $file['mime_type'], [
                'Content-Disposition' => 'inline',
                'Cache-Control' => 'private, no-store',
            ]);
        }

        $bytes = $this->storage->getObject((string) $file['storage_key']);
        if ($bytes === null) {
            return $this->notFound();
        }

        return Response::binary($bytes, (string) $file['mime_type'], [
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * GET /api/books/{id}/progress[?format={format}] — returns the latest saved position for cross-device resume.
     *
     * @param array<string, string> $params
     */
    public function getProgress(Request $request, array $params): Response
    {
        $bookId = $this->parseId($params['id'] ?? null);
        $book = $bookId !== null ? $this->books->findBookById($bookId) : null;
        if ($book === null) {
            return Response::json(['error' => 'Book not found.'], 404);
        }

        $format = strtolower(trim((string) ($request->query('format') ?? '')));
        if ($format !== '') {
            if (!in_array($format, ReadingRepository::FORMATS, true)) {
                return Response::json(['error' => 'Unknown format.'], 422);
            }
            $progress = $this->reading->progressForBookFormat($bookId, $format);
            return Response::json(['ok' => true, 'progress' => $progress]);
        }

        return Response::json(['ok' => true, 'progress_by_format' => $this->reading->progressForBook($bookId)]);
    }

    /**
     * POST /api/books/{id}/progress — saves the reading position for one format with cross-device conflict protection.
     *
     * @param array<string, string> $params
     */
    public function saveProgress(Request $request, array $params): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            return Response::json(['error' => 'Invalid CSRF token.'], 403);
        }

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
     * POST /api/reader/preferences — saves font size, theme, flow, etc. for every device.
     */
    public function savePreferences(Request $request): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            return Response::json(['error' => 'Invalid CSRF token.'], 403);
        }

        $body = $request->jsonBody();
        $partial = isset($body['preferences']) && is_array($body['preferences']) ? $body['preferences'] : [];
        $saved = $this->reading->updatePreferences($partial);

        return Response::json(['ok' => true, 'preferences' => $saved]);
    }

    /**
     * Prefers the format the user read most recently; otherwise the primary file.
     *
     * @param list<array<string, mixed>> $files
     * @param array<string, array<string, mixed>> $progressByFormat
     * @return array<string, mixed>
     */
    private function pickDefaultFile(array $files, array $progressByFormat): array
    {
        if ($progressByFormat !== []) {
            $latestFormat = (string) array_key_first($progressByFormat); // already ordered newest first
            foreach ($files as $f) {
                if ((string) $f['format'] === $latestFormat) {
                    return $f;
                }
            }
        }

        // Prefer a format we can actually render over e.g. a primary CBR.
        foreach ($files as $f) {
            if (self::engineForFormat((string) $f['format']) !== 'unsupported') {
                return $f;
            }
        }

        return $files[0];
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

    private function notFound(): Response
    {
        return $this->renderNotFound($this->view, $this->config);
    }
}
