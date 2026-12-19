<?php

declare(strict_types=1);

namespace Mythos\Controllers;

use Mythos\Config\Config;
use Mythos\Core\Auth;
use Mythos\Core\Csrf;
use Mythos\Core\Flash;
use Mythos\Core\Request;
use Mythos\Core\Response;
use Mythos\Core\View;
use Mythos\Repositories\AnnotationRepository;
use Mythos\Repositories\BookRepository;
use Mythos\Repositories\ReadingRepository;
use Mythos\Services\FileValidator;

/**
 * Phase 5 — Bookmarks, highlights, notes (in-reader JSON APIs, Book Details actions,
 * cross-library Notebook hub, and Markdown export).
 */
final class AnnotationController extends BaseController
{
    public const ITEMS_PER_PAGE = 50;

    private Config $config;
    private BookRepository $books;
    private AnnotationRepository $annotations;
    private View $view;

    public function __construct(
        Config $config,
        BookRepository $books,
        AnnotationRepository $annotations,
        View $view
    ) {
        $this->config = $config;
        $this->books = $books;
        $this->annotations = $annotations;
        $this->view = $view;
    }

    /**
     * GET /annotations — Cross-library Notebook (highlights, notes, bookmarks).
     */
    public function index(Request $request): Response
    {
        $type = (string) ($request->query('type') ?? 'all');
        if (!in_array($type, ['all', 'highlight', 'note', 'bookmark'], true)) {
            $type = 'all';
        }
        $color = (string) ($request->query('color') ?? '');
        if (!in_array($color, AnnotationRepository::HIGHLIGHT_COLORS, true)) {
            $color = '';
        }
        $bookId = $this->parseId($request->query('book'));
        $q = trim((string) ($request->query('q') ?? ''));

        $allItems = $this->annotations->listAllAnnotations([
            'type' => $type,
            'color' => $color !== '' ? $color : null,
            'book_id' => $bookId,
            'q' => $q,
        ]);

        $totalMatched = count($allItems);
        $perPage = self::ITEMS_PER_PAGE;
        $totalPages = max(1, (int) ceil($totalMatched / $perPage));
        $page = min($this->parsePage($request->query('page')), $totalPages);
        $items = array_slice($allItems, ($page - 1) * $perPage, $perPage);

        $counts = $this->annotations->totalCounts();
        $booksWithNotes = $this->annotations->booksWithAnnotations();

        $html = $this->view->render('annotations/index', [
            'pageTitle' => 'Notebook — Mythos Library',
            'appBarTitle' => 'Notebook',
            'activeNav' => 'annotations',
            'csrfToken' => Csrf::token(),
            'sessionIdleMinutes' => $this->config->sessionIdleMinutes(),
            'flashes' => Flash::consume(),
            'extraScripts' => ['/assets/js/annotations.js'],
            'items' => $items,
            'totalMatched' => $totalMatched,
            'page' => $page,
            'totalPages' => $totalPages,
            'counts' => $counts,
            'booksWithNotes' => $booksWithNotes,
            'filterType' => $type,
            'filterColor' => $color,
            'filterBookId' => $bookId,
            'searchQuery' => $q,
        ], 'layouts/base');

        return Response::html($html);
    }

    /**
     * GET /books/{id}/annotations/export — Download a book's highlights, notes & bookmarks as Markdown.
     *
     * @param array<string, string> $params
     */
    public function exportMarkdown(Request $request, array $params): Response
    {
        $bookId = $this->parseId($params['id'] ?? null);
        $book = $bookId !== null ? $this->books->findBookById($bookId) : null;
        if ($book === null) {
            return $this->notFound();
        }

        $markdown = $this->annotations->exportBookMarkdown($book);
        $slug = preg_replace('/[^a-zA-Z0-9._-]+/', '-', (string) $book['title']) ?? 'book';
        $slug = trim($slug, '-');
        if ($slug === '') {
            $slug = 'book-' . $bookId;
        }
        $filename = FileValidator::sanitizeFilename(substr($slug, 0, 80) . '-notes.md');

        return Response::binary($markdown, 'text/markdown; charset=UTF-8', [
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }

    /**
     * GET /api/books/{id}/annotations[?format=epub]
     *
     * @param array<string, string> $params
     */
    public function listForBook(Request $request, array $params): Response
    {
        $book = $this->resolveBook($params);
        if ($book === null) {
            return Response::json(['error' => 'Book not found.'], 404);
        }

        $format = strtolower(trim((string) ($request->query('format') ?? '')));
        if (!in_array($format, ReadingRepository::FORMATS, true)) {
            $format = null;
        }

        return Response::json([
            'ok' => true,
            'book_id' => (int) $book['id'],
            'annotations' => $this->annotations->annotationsForBook((int) $book['id'], $format),
        ]);
    }

    // =========================================================================
    // Bookmarks CRUD
    // =========================================================================

    /**
     * POST /api/books/{id}/bookmarks
     *
     * @param array<string, string> $params
     */
    public function createBookmark(Request $request, array $params): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            return $this->csrfError($request, $params);
        }

        $book = $this->resolveBook($params);
        if ($book === null) {
            return $this->missingBook($request);
        }

        $wantsJson = $this->wantsJson($request);
        $body = $wantsJson ? $request->jsonBody() : [];
        $position = $body['position'] ?? null;
        if (!$wantsJson && (!is_array($position) || $position === [])) {
            $posRaw = $request->post('position_json');
            if (is_string($posRaw) && trim($posRaw) !== '') {
                $decoded = json_decode($posRaw, true);
                if (is_array($decoded) && $decoded !== []) {
                    $position = $decoded;
                }
            }
        }
        if (!is_array($position) || $position === []) {
            if ($wantsJson) {
                return Response::json(['error' => 'Missing bookmark position.'], 422);
            }
            Flash::set('error', 'Missing bookmark position.');
            return Response::redirect($this->returnTo($request, '/books/' . (int) $book['id']));
        }

        [$fileId, $format] = $this->resolveFileAndFormat($book, $body);
        $label = trim((string) ($body['label'] ?? $request->post('label') ?? ''));
        $locationLabel = isset($body['location_label']) && is_string($body['location_label'])
            ? trim($body['location_label'])
            : ($request->post('location_label') !== null ? trim((string) $request->post('location_label')) : null);

        $created = $this->annotations->createBookmark(
            (int) $book['id'],
            $fileId,
            $format,
            $label,
            $position,
            $locationLabel
        );
        if ($created === null) {
            if ($wantsJson) {
                return Response::json(['error' => 'Could not save bookmark.'], 422);
            }
            Flash::set('error', 'Could not save bookmark.');
            return Response::redirect($this->returnTo($request, '/books/' . (int) $book['id']));
        }

        if ($wantsJson) {
            return Response::json(['ok' => true, 'bookmark' => $created], 201);
        }

        Flash::set('success', 'Bookmark saved.');
        return Response::redirect($this->returnTo($request, '/books/' . (int) $book['id'] . '#annotations'));
    }

    /**
     * POST /api/books/{id}/bookmarks/{itemId}/update
     *
     * @param array<string, string> $params
     */
    public function updateBookmark(Request $request, array $params): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            return $this->csrfError($request, $params);
        }

        $book = $this->resolveBook($params);
        $itemId = $this->parseId($params['itemId'] ?? null);
        if ($book === null || $itemId === null) {
            return $this->missingItem($request, $book);
        }

        $body = $this->wantsJson($request) ? $request->jsonBody() : [];
        $label = trim((string) ($body['label'] ?? $request->post('label') ?? ''));
        if ($label === '') {
            if ($this->wantsJson($request)) {
                return Response::json(['error' => 'Bookmark label cannot be empty.'], 422);
            }
            Flash::set('error', 'Bookmark label cannot be empty.');
            return Response::redirect($this->returnTo($request, '/books/' . (int) $book['id']));
        }

        $updated = $this->annotations->updateBookmark((int) $book['id'], $itemId, $label);
        if ($updated === null) {
            return $this->missingItem($request, $book);
        }

        if ($this->wantsJson($request)) {
            return Response::json(['ok' => true, 'bookmark' => $updated]);
        }

        Flash::set('success', 'Bookmark updated.');
        return Response::redirect($this->returnTo($request, '/books/' . (int) $book['id'] . '#annotations'));
    }

    /**
     * POST /api/books/{id}/bookmarks/{itemId}/delete
     *
     * @param array<string, string> $params
     */
    public function deleteBookmark(Request $request, array $params): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            return $this->csrfError($request, $params);
        }

        $book = $this->resolveBook($params);
        $itemId = $this->parseId($params['itemId'] ?? null);
        if ($book === null || $itemId === null) {
            return $this->missingItem($request, $book);
        }

        $deleted = $this->annotations->deleteBookmark((int) $book['id'], $itemId);
        if ($this->wantsJson($request)) {
            return $deleted
                ? Response::json(['ok' => true])
                : Response::json(['error' => 'Bookmark not found.'], 404);
        }

        Flash::set($deleted ? 'success' : 'warning', $deleted ? 'Bookmark removed.' : 'Bookmark not found.');
        return Response::redirect($this->returnTo($request, '/books/' . (int) $book['id'] . '#annotations'));
    }

    // =========================================================================
    // Highlights CRUD
    // =========================================================================

    /**
     * POST /api/books/{id}/highlights
     *
     * @param array<string, string> $params
     */
    public function createHighlight(Request $request, array $params): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            return $this->csrfError($request, $params);
        }

        $book = $this->resolveBook($params);
        if ($book === null) {
            return $this->missingBook($request);
        }

        $body = $this->wantsJson($request) ? $request->jsonBody() : [];
        $selectedText = trim((string) ($body['selected_text'] ?? $request->post('selected_text') ?? ''));
        if ($selectedText === '') {
            if ($this->wantsJson($request)) {
                return Response::json(['error' => 'Highlighted passage cannot be empty.'], 422);
            }
            Flash::set('error', 'Highlighted passage cannot be empty.');
            return Response::redirect($this->returnTo($request, '/books/' . (int) $book['id']));
        }

        $position = $body['position'] ?? null;
        if (!is_array($position) || $position === []) {
            // Allow manual quote highlights with a fallback book-level marker if added from non-selection flow
            $position = ['manual' => true];
        }

        [$fileId, $format] = $this->resolveFileAndFormat($book, $body);
        $color = (string) ($body['color'] ?? $request->post('color') ?? 'amber');
        $note = isset($body['note']) && is_string($body['note'])
            ? $body['note']
            : $request->post('note');
        $locationLabel = isset($body['location_label']) && is_string($body['location_label'])
            ? trim($body['location_label'])
            : ($request->post('location_label') !== null ? trim((string) $request->post('location_label')) : null);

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
            if ($this->wantsJson($request)) {
                return Response::json(['error' => 'Could not save highlight.'], 422);
            }
            Flash::set('error', 'Could not save highlight.');
            return Response::redirect($this->returnTo($request, '/books/' . (int) $book['id']));
        }

        if ($this->wantsJson($request)) {
            return Response::json(['ok' => true, 'highlight' => $created], 201);
        }

        Flash::set('success', 'Highlight saved.');
        return Response::redirect($this->returnTo($request, '/books/' . (int) $book['id'] . '#annotations'));
    }

    /**
     * POST /api/books/{id}/highlights/{itemId}/update
     *
     * @param array<string, string> $params
     */
    public function updateHighlight(Request $request, array $params): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            return $this->csrfError($request, $params);
        }

        $book = $this->resolveBook($params);
        $itemId = $this->parseId($params['itemId'] ?? null);
        if ($book === null || $itemId === null) {
            return $this->missingItem($request, $book);
        }

        $wantsJson = $this->wantsJson($request);
        $body = $wantsJson ? $request->jsonBody() : [];
        $color = isset($body['color']) ? (string) $body['color'] : $request->post('color');

        // Preserve existing note on partial JSON updates (e.g. changing only highlight color)
        $hasNoteField = $wantsJson
            ? array_key_exists('note', $body)
            : ($request->post('note') !== null);
        $note = $wantsJson
            ? (isset($body['note']) && is_string($body['note']) ? $body['note'] : null)
            : $request->post('note');

        $updated = $this->annotations->updateHighlight((int) $book['id'], $itemId, $color, $note, $hasNoteField);
        if ($updated === null) {
            return $this->missingItem($request, $book);
        }

        if ($this->wantsJson($request)) {
            return Response::json(['ok' => true, 'highlight' => $updated]);
        }

        Flash::set('success', 'Highlight updated.');
        return Response::redirect($this->returnTo($request, '/books/' . (int) $book['id'] . '#annotations'));
    }

    /**
     * POST /api/books/{id}/highlights/{itemId}/delete
     *
     * @param array<string, string> $params
     */
    public function deleteHighlight(Request $request, array $params): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            return $this->csrfError($request, $params);
        }

        $book = $this->resolveBook($params);
        $itemId = $this->parseId($params['itemId'] ?? null);
        if ($book === null || $itemId === null) {
            return $this->missingItem($request, $book);
        }

        $deleted = $this->annotations->deleteHighlight((int) $book['id'], $itemId);
        if ($this->wantsJson($request)) {
            return $deleted
                ? Response::json(['ok' => true])
                : Response::json(['error' => 'Highlight not found.'], 404);
        }

        Flash::set($deleted ? 'success' : 'warning', $deleted ? 'Highlight removed.' : 'Highlight not found.');
        return Response::redirect($this->returnTo($request, '/books/' . (int) $book['id'] . '#annotations'));
    }

    // =========================================================================
    // Notes CRUD
    // =========================================================================

    /**
     * POST /api/books/{id}/notes
     *
     * @param array<string, string> $params
     */
    public function createNote(Request $request, array $params): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            return $this->csrfError($request, $params);
        }

        $book = $this->resolveBook($params);
        if ($book === null) {
            return $this->missingBook($request);
        }

        $body = $this->wantsJson($request) ? $request->jsonBody() : [];
        $title = isset($body['title']) && is_string($body['title'])
            ? $body['title']
            : $request->post('title');
        $noteBody = trim((string) ($body['body'] ?? $request->post('body') ?? ''));

        if ($noteBody === '') {
            if ($this->wantsJson($request)) {
                return Response::json(['error' => 'Note text cannot be empty.'], 422);
            }
            Flash::set('error', 'Note text cannot be empty.');
            return Response::redirect($this->returnTo($request, '/books/' . (int) $book['id'] . '#annotations'));
        }

        $position = isset($body['position']) && is_array($body['position']) && $body['position'] !== []
            ? $body['position']
            : null;
        [$fileId, $format] = $this->resolveFileAndFormat($book, $body);
        $locationLabel = isset($body['location_label']) && is_string($body['location_label'])
            ? trim($body['location_label'])
            : ($request->post('location_label') !== null ? trim((string) $request->post('location_label')) : null);

        $created = $this->annotations->createNote(
            (int) $book['id'],
            $fileId,
            $format,
            $title,
            $noteBody,
            $position,
            $locationLabel
        );
        if ($created === null) {
            if ($this->wantsJson($request)) {
                return Response::json(['error' => 'Could not save note.'], 422);
            }
            Flash::set('error', 'Could not save note.');
            return Response::redirect($this->returnTo($request, '/books/' . (int) $book['id'] . '#annotations'));
        }

        if ($this->wantsJson($request)) {
            return Response::json(['ok' => true, 'note' => $created], 201);
        }

        Flash::set('success', 'Note saved.');
        return Response::redirect($this->returnTo($request, '/books/' . (int) $book['id'] . '#annotations'));
    }

    /**
     * POST /api/books/{id}/notes/{itemId}/update
     *
     * @param array<string, string> $params
     */
    public function updateNote(Request $request, array $params): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            return $this->csrfError($request, $params);
        }

        $book = $this->resolveBook($params);
        $itemId = $this->parseId($params['itemId'] ?? null);
        if ($book === null || $itemId === null) {
            return $this->missingItem($request, $book);
        }

        $body = $this->wantsJson($request) ? $request->jsonBody() : [];
        $title = array_key_exists('title', $body)
            ? (is_string($body['title']) ? $body['title'] : null)
            : $request->post('title');
        $noteBody = trim((string) ($body['body'] ?? $request->post('body') ?? ''));

        if ($noteBody === '') {
            if ($this->wantsJson($request)) {
                return Response::json(['error' => 'Note text cannot be empty.'], 422);
            }
            Flash::set('error', 'Note text cannot be empty.');
            return Response::redirect($this->returnTo($request, '/books/' . (int) $book['id'] . '#annotations'));
        }

        $updated = $this->annotations->updateNote((int) $book['id'], $itemId, $title, $noteBody);
        if ($updated === null) {
            return $this->missingItem($request, $book);
        }

        if ($this->wantsJson($request)) {
            return Response::json(['ok' => true, 'note' => $updated]);
        }

        Flash::set('success', 'Note updated.');
        return Response::redirect($this->returnTo($request, '/books/' . (int) $book['id'] . '#annotations'));
    }

    /**
     * POST /api/books/{id}/notes/{itemId}/delete
     *
     * @param array<string, string> $params
     */
    public function deleteNote(Request $request, array $params): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            return $this->csrfError($request, $params);
        }

        $book = $this->resolveBook($params);
        $itemId = $this->parseId($params['itemId'] ?? null);
        if ($book === null || $itemId === null) {
            return $this->missingItem($request, $book);
        }

        $deleted = $this->annotations->deleteNote((int) $book['id'], $itemId);
        if ($this->wantsJson($request)) {
            return $deleted
                ? Response::json(['ok' => true])
                : Response::json(['error' => 'Note not found.'], 404);
        }

        Flash::set($deleted ? 'success' : 'warning', $deleted ? 'Note deleted.' : 'Note not found.');
        return Response::redirect($this->returnTo($request, '/books/' . (int) $book['id'] . '#annotations'));
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * @param array<string, string> $params
     * @return array<string, mixed>|null
     */
    private function resolveBook(array $params): ?array
    {
        $id = $this->parseId($params['id'] ?? null);
        return $id !== null ? $this->books->findBookById($id) : null;
    }

    /**
     * Validates an optional file_id & format against the book's attached files.
     *
     * @param array<string, mixed> $book
     * @param array<string, mixed> $body
     * @return array{0: ?int, 1: ?string}
     */
    private function resolveFileAndFormat(array $book, array $body): array
    {
        $format = isset($body['format']) && is_string($body['format'])
            ? strtolower(trim($body['format']))
            : null;
        if ($format !== null && !in_array($format, ReadingRepository::FORMATS, true)) {
            $format = null;
        }

        $fileId = null;
        if (isset($body['file_id']) && is_numeric($body['file_id'])) {
            $candidate = (int) $body['file_id'];
            foreach (($book['files'] ?? []) as $f) {
                if ((int) $f['id'] === $candidate) {
                    $fileId = $candidate;
                    $format ??= (string) $f['format'];
                    break;
                }
            }
        }

        return [$fileId, $format];
    }

    /**
     * @param array<string, string> $params
     */
    private function csrfError(Request $request, array $params): Response
    {
        if ($this->wantsJson($request)) {
            return Response::json(['error' => 'Invalid CSRF token.'], 403);
        }
        Flash::set('error', 'Security token mismatch. Please try again.');
        $fallback = isset($params['id']) && ctype_digit($params['id']) ? '/books/' . $params['id'] : '/annotations';
        return Response::redirect($this->returnTo($request, $fallback));
    }

    private function missingBook(Request $request): Response
    {
        if ($this->wantsJson($request)) {
            return Response::json(['error' => 'Book not found.'], 404);
        }
        return $this->notFound();
    }

    /**
     * @param array<string, mixed>|null $book
     */
    private function missingItem(Request $request, ?array $book): Response
    {
        if ($this->wantsJson($request)) {
            return Response::json(['error' => 'Annotation not found.'], 404);
        }
        if ($book === null) {
            return $this->notFound();
        }
        Flash::set('warning', 'Annotation not found.');
        return Response::redirect($this->returnTo($request, '/books/' . (int) $book['id'] . '#annotations'));
    }

    private function returnTo(Request $request, string $fallback): string
    {
        $raw = $request->post('return_to');
        if ($raw === null || trim($raw) === '') {
            return $fallback;
        }
        $trimmed = trim($raw);
        $safe = Auth::sanitizeNextPath($trimmed);
        return $safe === '/library' && $trimmed !== '/library' ? $fallback : $safe;
    }

    /**
     * Distinguishes real JSON/fetch API calls from standard HTML <form method="post"> submissions.
     */
    private function wantsJson(Request $request): bool
    {
        $accept = strtolower($request->header('accept', '') ?? '');
        $xrw = strtolower($request->header('x-requested-with', '') ?? '');
        $contentType = strtolower($request->header('content-type', '') ?? '');

        return str_contains($accept, 'application/json')
            || $xrw === 'fetch'
            || str_contains($contentType, 'application/json');
    }

    private function notFound(): Response
    {
        return $this->renderNotFound($this->view, $this->config);
    }
}
