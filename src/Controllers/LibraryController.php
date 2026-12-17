<?php

declare(strict_types=1);

namespace Mythos\Controllers;

use Mythos\Config\Config;
use Mythos\Core\Csrf;
use Mythos\Core\Flash;
use Mythos\Core\Request;
use Mythos\Core\Response;
use Mythos\Core\View;
use Mythos\Repositories\BookRepository;
use Mythos\Repositories\ReadingRepository;
use Throwable;

final class LibraryController
{
    private Config $config;
    private BookRepository $books;
    private View $view;
    private ?ReadingRepository $reading;

    public function __construct(Config $config, BookRepository $books, View $view, ?ReadingRepository $reading = null)
    {
        $this->reading = $reading;
        $this->config = $config;
        $this->books = $books;
        $this->view = $view;
    }

    public function index(Request $request): Response
    {
        $viewMode = $request->query('view');
        if ($viewMode !== 'grid' && $viewMode !== 'list') {
            $viewMode = $this->books->getSetting('bookshelf_view', 'grid');
        }
        if ($viewMode !== 'grid' && $viewMode !== 'list') {
            $viewMode = 'grid';
        }

        $sort = $request->query('sort') ?? $this->books->getSetting('bookshelf_sort', 'date_added_desc');
        $allowedSorts = ['date_added_desc', 'date_added_asc', 'title_asc', 'title_desc', 'rating_desc', 'recently_opened'];
        if (!in_array($sort, $allowedSorts, true)) {
            $sort = 'date_added_desc';
        }

        $bookList = [];
        try {
            $bookList = $this->books->listBooks($sort);
        } catch (Throwable $e) {
            error_log('[Mythos Library Index] ' . $e->getMessage());
        }

        $progressByBook = [];
        $continueReading = [];
        if ($this->reading !== null) {
            try {
                $progressByBook = $this->reading->latestPercentByBook();
                $continueReading = $this->reading->continueReading(8);
            } catch (Throwable $e) {
                error_log('[Mythos Library Progress] ' . $e->getMessage());
            }
        }

        $html = $this->view->render('library/index', [
            'pageTitle' => 'Bookshelf — Mythos Library',
            'activeNav' => 'library',
            'csrfToken' => Csrf::token(),
            'sessionIdleMinutes' => $this->config->sessionIdleMinutes(),
            'flashes' => Flash::consume(),
            'books' => $bookList,
            'bookCount' => count($bookList),
            'viewMode' => $viewMode,
            'currentSort' => $sort,
            'progressByBook' => $progressByBook,
            'continueReading' => $continueReading,
        ], 'layouts/base');

        return Response::html($html);
    }

    /**
     * POST /library/preferences — Persist bookshelf grid/list view or default sort.
     */
    public function updatePreferences(Request $request): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            return Response::redirect('/library');
        }

        $view = $request->post('view');
        if ($view === 'grid' || $view === 'list') {
            $this->books->setSetting('bookshelf_view', $view);
        }

        $sort = $request->post('sort');
        $allowedSorts = ['date_added_desc', 'date_added_asc', 'title_asc', 'title_desc', 'rating_desc', 'recently_opened'];
        if ($sort !== null && in_array($sort, $allowedSorts, true)) {
            $this->books->setSetting('bookshelf_sort', $sort);
        }

        return Response::redirect('/library');
    }

    /**
     * Public minimal health check for Render zero-downtime deploys.
     * Exposes no internal state, version numbers, or secrets.
     */
    public function health(Request $request): Response
    {
        return Response::json(['status' => 'ok'], 200);
    }
}
