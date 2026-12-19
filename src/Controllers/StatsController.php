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
use Mythos\Repositories\BookRepository;
use Mythos\Repositories\ReadingRepository;
use Mythos\Repositories\StatsRepository;

/**
 * Phase 5 — Reading history session APIs, Reading History log, and Personal Statistics dashboard.
 */
final class StatsController extends BaseController
{
    private Config $config;
    private BookRepository $books;
    private StatsRepository $stats;
    private View $view;

    public function __construct(
        Config $config,
        BookRepository $books,
        StatsRepository $stats,
        View $view
    ) {
        $this->config = $config;
        $this->books = $books;
        $this->stats = $stats;
        $this->view = $view;
    }

    /**
     * GET /stats — Personal Reading Statistics & Insights Dashboard.
     */
    public function stats(Request $request): Response
    {
        $overview = $this->stats->overview();
        $recentSessions = $this->stats->listRecentHistory(8);

        $html = $this->view->render('stats/index', [
            'pageTitle' => 'Statistics — Mythos Library',
            'appBarTitle' => 'Statistics',
            'activeNav' => 'stats',
            'csrfToken' => Csrf::token(),
            'sessionIdleMinutes' => $this->config->sessionIdleMinutes(),
            'flashes' => Flash::consume(),
            'stats' => $overview,
            'recentSessions' => $recentSessions,
            'maxStorageBytes' => $this->config->r2MaxStorageBytes(),
        ], 'layouts/base');

        return Response::html($html);
    }

    /**
     * GET /history — Full Reading History Timeline (paginated).
     */
    public function history(Request $request): Response
    {
        $bookId = $this->parseId($request->query('book'));
        $filterBook = $bookId !== null ? $this->books->findBookById($bookId) : null;
        if ($bookId !== null && $filterBook === null) {
            $bookId = null;
        }

        $perPage = 50;
        $summary = $this->stats->historySummary($bookId);
        $totalSessions = $summary['total_sessions'];
        $totalPages = max(1, (int) ceil($totalSessions / $perPage));
        $page = min($this->parsePage($request->query('page')), $totalPages);
        $offset = ($page - 1) * $perPage;

        $sessions = $this->stats->listRecentHistory($perPage, $bookId, $offset);

        $html = $this->view->render('stats/history', [
            'pageTitle' => ($filterBook !== null ? $filterBook['title'] . ' — ' : '') . 'Reading History — Mythos Library',
            'appBarTitle' => 'Reading History',
            'activeNav' => 'stats',
            'backHref' => $filterBook !== null ? '/books/' . (int) $filterBook['id'] : '/stats',
            'csrfToken' => Csrf::token(),
            'sessionIdleMinutes' => $this->config->sessionIdleMinutes(),
            'flashes' => Flash::consume(),
            'sessions' => $sessions,
            'page' => $page,
            'totalPages' => $totalPages,
            'totalSessions' => $totalSessions,
            'filterBook' => $filterBook,
            'readingSummary' => [
                'total_sessions' => $summary['total_sessions'],
                'total_seconds' => $summary['total_seconds'],
            ],
        ], 'layouts/base');

        return Response::html($html);
    }

    /**
     * POST /history/{id}/delete — Delete a single reading history entry.
     *
     * @param array<string, string> $params
     */
    public function deleteHistory(Request $request, array $params): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            if ($request->expectsJson()) {
                return Response::json(['error' => 'Invalid CSRF token.'], 403);
            }
            Flash::set('error', 'Security token mismatch. Please try again.');
            return Response::redirect('/history');
        }

        $id = $this->parseId($params['id'] ?? null);
        $deleted = $id !== null && $this->stats->deleteHistoryEntry($id);

        if ($request->expectsJson()) {
            return $deleted
                ? Response::json(['ok' => true])
                : Response::json(['error' => 'History entry not found.'], 404);
        }

        Flash::set($deleted ? 'success' : 'warning', $deleted ? 'Reading session removed from history.' : 'Reading session not found.');
        $returnTo = $request->post('return_to');
        $target = ($returnTo !== null && trim($returnTo) !== '') ? Auth::sanitizeNextPath($returnTo) : '/history';
        return Response::redirect($target);
    }

    /**
     * POST /api/books/{id}/sessions — Start a reading history session.
     *
     * @param array<string, string> $params
     */
    public function startSession(Request $request, array $params): Response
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

        $progressStart = isset($body['progress_start']) && is_numeric($body['progress_start'])
            ? (float) $body['progress_start']
            : null;

        $sessionId = $this->stats->startSession((int) $book['id'], $fileId, $format, $progressStart);

        return Response::json([
            'ok' => true,
            'session_id' => $sessionId,
        ], 201);
    }

    /**
     * POST /api/books/{id}/sessions/{sessionId} — Update duration & ending progress for a session.
     * Supports fetch and navigator.sendBeacon (with _csrf in JSON body).
     *
     * @param array<string, string> $params
     */
    public function updateSession(Request $request, array $params): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            return Response::json(['error' => 'Invalid CSRF token.'], 403);
        }

        $bookId = $this->parseId($params['id'] ?? null);
        $sessionId = $this->parseId($params['sessionId'] ?? null);
        if ($bookId === null || $sessionId === null) {
            return Response::json(['error' => 'Invalid session identifier.'], 404);
        }

        $body = $request->jsonBody();
        $duration = isset($body['duration_seconds']) && is_numeric($body['duration_seconds'])
            ? (int) $body['duration_seconds']
            : 0;
        $progressEnd = isset($body['progress_end']) && is_numeric($body['progress_end'])
            ? (float) $body['progress_end']
            : null;

        $ok = $this->stats->updateSession($bookId, $sessionId, $duration, $progressEnd);
        if (!$ok) {
            return Response::json(['error' => 'Reading session not found.'], 404);
        }

        return Response::json(['ok' => true]);
    }
}
