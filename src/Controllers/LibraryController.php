<?php

declare(strict_types=1);

namespace Mythos\Controllers;

use Mythos\Config\Config;
use Mythos\Core\Auth;
use Mythos\Core\Csrf;
use Mythos\Core\Flash;
use Mythos\Core\Migrator;
use Mythos\Core\Request;
use Mythos\Core\Response;
use Mythos\Core\View;
use Mythos\Repositories\BookRepository;
use Mythos\Repositories\OrganizationRepository;
use Mythos\Repositories\ReadingRepository;
use Mythos\Repositories\SmartShelfRepository;
use Mythos\Services\FileValidator;
use PDO;
use Throwable;

final class LibraryController extends BaseController
{
    public const BOOKS_PER_PAGE = 48;

    private Config $config;
    private BookRepository $books;
    private View $view;
    private ?ReadingRepository $reading;
    private ?OrganizationRepository $org;
    private ?SmartShelfRepository $smartShelves;
    private ?PDO $pdo;

    public function __construct(
        Config $config,
        BookRepository $books,
        View $view,
        ?ReadingRepository $reading = null,
        ?OrganizationRepository $org = null,
        ?SmartShelfRepository $smartShelves = null,
        ?PDO $pdo = null
    ) {
        $this->reading = $reading;
        $this->org = $org;
        $this->smartShelves = $smartShelves;
        $this->pdo = $pdo;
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

        $querySort = $request->query('sort');
        $sort = ($querySort !== null && $querySort !== '')
            ? BookRepository::normalizeSort($querySort)
            : BookRepository::normalizeSort($this->books->getSetting('bookshelf_sort', 'date_added_desc'));

        // Parse & sanitize all Phase 4 search/filter query parameters + pagination
        $filters = $this->parseFilters($request);
        $hasActiveFilters = $this->hasAnyFilter($filters);
        $requestedPage = $this->parsePage($request->query('page'));
        $perPage = self::BOOKS_PER_PAGE;

        $bookList = [];
        $totalBookCount = 0;
        $matchedBookCount = 0;
        $totalPages = 1;
        $page = 1;
        try {
            $totalBookCount = $this->books->countBooks();
            $matchedBookCount = $hasActiveFilters ? $this->books->countQueryBooks($filters) : $totalBookCount;
            $totalPages = max(1, (int) ceil($matchedBookCount / $perPage));
            $page = min($requestedPage, $totalPages);
            $offset = ($page - 1) * $perPage;
            $bookList = $this->books->queryBooks($filters, $sort, $perPage, $offset);
        } catch (Throwable $e) {
            error_log('[Mythos Library Index] ' . $e->getMessage());
        }

        $facets = [
            'authors' => [],
            'series' => [],
            'genres' => [],
            'tags' => [],
            'collections' => [],
            'formats' => [],
            'languages' => [],
        ];
        if ($this->org !== null) {
            try {
                $facets = $this->org->filterFacets();
            } catch (Throwable $e) {
                error_log('[Mythos Library Facets] ' . $e->getMessage());
            }
        }

        $activeFilterChips = $this->buildActiveFilterChips($filters, $sort, $facets);
        $advancedFilterCount = $this->countAdvancedFilters($filters);

        $progressByBook = [];
        $continueReading = [];
        if ($this->reading !== null) {
            try {
                $pageBookIds = array_map(static fn (array $b): int => (int) $b['id'], $bookList);
                $progressByBook = $this->reading->latestPercentByBook($pageBookIds);
                if (!$hasActiveFilters && $page === 1) {
                    $continueReading = $this->reading->continueReading(8);
                }
            } catch (Throwable $e) {
                error_log('[Mythos Library Progress] ' . $e->getMessage());
            }
        }

        $smartShelfLinks = [];
        if ($this->smartShelves !== null) {
            try {
                $smartShelfLinks = $this->smartShelves->listQuickLinks();
            } catch (Throwable) {
                $smartShelfLinks = [];
            }
        }

        // Reuse series names already fetched by filterFacets() to avoid a duplicate DB query
        $seriesNames = [];
        if (!empty($facets['series'])) {
            foreach ($facets['series'] as $s) {
                if (isset($s['name'])) {
                    $seriesNames[] = (string) $s['name'];
                }
            }
        } else {
            try {
                $seriesNames = $this->books->listSeriesNames();
            } catch (Throwable) {
                $seriesNames = [];
            }
        }

        $currentQueryString = $this->buildQueryString($filters, $querySort !== null && $querySort !== '' ? $sort : null);

        $html = $this->view->render('library/index', [
            'pageTitle' => 'Bookshelf — Mythos Library',
            'activeNav' => 'library',
            'csrfToken' => Csrf::token(),
            'sessionIdleMinutes' => $this->config->sessionIdleMinutes(),
            'flashes' => Flash::consume(),
            'extraScripts' => ['/assets/js/library.js'],
            'books' => $bookList,
            'bookCount' => $matchedBookCount,
            'totalBookCount' => $totalBookCount,
            'page' => $page,
            'totalPages' => $totalPages,
            'perPage' => $perPage,
            'viewMode' => $viewMode,
            'currentSort' => $sort,
            'sortOptions' => BookRepository::SORT_OPTIONS,
            'filters' => $filters,
            'hasActiveFilters' => $hasActiveFilters,
            'activeFilterChips' => $activeFilterChips,
            'advancedFilterCount' => $advancedFilterCount,
            'facets' => $facets,
            'smartShelves' => $smartShelfLinks,
            'seriesNames' => $seriesNames,
            'currentQueryString' => $currentQueryString,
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
        if ($sort !== null && isset(BookRepository::SORT_OPTIONS[$sort])) {
            $this->books->setSetting('bookshelf_sort', $sort);
        }

        $returnTo = Auth::sanitizeNextPath($request->post('return_to'));
        return Response::redirect($returnTo);
    }

    /**
     * Public minimal liveness check for Render / Docker zero-downtime deploys.
     * Exposes no internal state, version numbers, or secrets.
     */
    public function health(Request $request): Response
    {
        return Response::json(['status' => 'ok'], 200);
    }

    /**
     * Public readiness probe (`GET /health/ready`): verifies DB connectivity,
     * migration parity, and required production configuration without exposing secrets.
     */
    public function ready(Request $request): Response
    {
        $dbOk = false;
        $migrationsOk = true;

        if ($this->pdo !== null) {
            try {
                $stmt = $this->pdo->query('SELECT 1');
                $dbOk = $stmt !== false && (int) $stmt->fetchColumn() === 1;
                if ($dbOk && (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                    $pending = Migrator::pendingMigrations($this->pdo, $this->config->rootDir() . '/database/migrations');
                    $migrationsOk = $pending === [];
                }
            } catch (Throwable) {
                $dbOk = false;
            }
        }

        $configOk = !$this->config->isProduction()
            || ($this->config->isStrongAppKey() && $this->config->pinHash() !== null);

        $ready = $dbOk && $migrationsOk && $configOk;

        return Response::json([
            'status' => $ready ? 'ready' : 'degraded',
            'checks' => [
                'database' => $dbOk ? 'ok' : 'fail',
                'migrations' => $migrationsOk ? 'ok' : 'pending',
                'config' => $configOk ? 'ok' : 'fail',
            ],
        ], $ready ? 200 : 503);
    }

    /**
     * @return array<string, mixed>
     */
    private function parseFilters(Request $request): array
    {
        $q = trim((string) ($request->query('q') ?? ''));
        $status = trim((string) ($request->query('status') ?? ''));
        if (!in_array($status, FileValidator::READING_STATUSES, true)) {
            $status = '';
        }

        $format = strtolower(trim((string) ($request->query('format') ?? '')));
        if (!isset(FileValidator::FORMAT_MIME_MAP[$format])) {
            $format = '';
        }

        $favorite = $request->query('favorite') === '1';

        $ratingRaw = trim((string) ($request->query('rating') ?? ''));
        $rating = '';
        if ($ratingRaw === 'unrated') {
            $rating = 'unrated';
        } elseif (preg_match('/^[1-5]$/', $ratingRaw) === 1) {
            $rating = $ratingRaw;
        }

        $author = $this->parsePositiveInt($request->query('author'));
        $series = $this->parsePositiveInt($request->query('series'));
        $genre = $this->parsePositiveInt($request->query('genre'));
        $tag = $this->parsePositiveInt($request->query('tag'));
        $collection = $this->parsePositiveInt($request->query('collection'));
        $language = trim((string) ($request->query('language') ?? ''));

        return [
            'q' => mb_substr($q, 0, 200, 'UTF-8'),
            'status' => $status,
            'format' => $format,
            'favorite' => $favorite,
            'rating' => $rating,
            'author' => $author,
            'series' => $series,
            'genre' => $genre,
            'tag' => $tag,
            'collection' => $collection,
            'language' => mb_substr($language, 0, 32, 'UTF-8'),
        ];
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function hasAnyFilter(array $filters): bool
    {
        return $filters['q'] !== ''
            || $filters['status'] !== ''
            || $filters['format'] !== ''
            || $filters['favorite'] === true
            || $filters['rating'] !== ''
            || $filters['author'] !== null
            || $filters['series'] !== null
            || $filters['genre'] !== null
            || $filters['tag'] !== null
            || $filters['collection'] !== null
            || $filters['language'] !== '';
    }

    /**
     * Counts filters living inside the expandable filter panel/sheet (excluding top-level q).
     *
     * @param array<string, mixed> $filters
     */
    private function countAdvancedFilters(array $filters): int
    {
        $count = 0;
        foreach (['status', 'format', 'rating', 'language'] as $key) {
            if (($filters[$key] ?? '') !== '') {
                $count++;
            }
        }
        if (!empty($filters['favorite'])) {
            $count++;
        }
        foreach (['author', 'series', 'genre', 'tag', 'collection'] as $key) {
            if (($filters[$key] ?? null) !== null) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Builds removable chip metadata for every currently active filter.
     *
     * @param array<string, mixed> $filters
     * @param array<string, list<array<string, mixed>>> $facets
     * @return list<array{label: string, removeUrl: string}>
     */
    private function buildActiveFilterChips(array $filters, string $sort, array $facets): array
    {
        $chips = [];

        $addChip = function (string $key, string $label) use (&$chips, $filters, $sort): void {
            $without = $filters;
            $without[$key] = is_bool($filters[$key]) ? false : (is_int($filters[$key]) ? null : '');
            $qs = $this->buildQueryString($without, $sort !== 'date_added_desc' ? $sort : null);
            $chips[] = [
                'label' => $label,
                'removeUrl' => '/library' . ($qs !== '' ? '?' . $qs : ''),
            ];
        };

        if ($filters['q'] !== '') {
            $addChip('q', 'Search: "' . $filters['q'] . '"');
        }
        if ($filters['favorite']) {
            $addChip('favorite', 'Favorites');
        }
        if ($filters['status'] !== '') {
            $addChip('status', 'Status: ' . FileValidator::readingStatusLabel((string) $filters['status']));
        }
        if ($filters['format'] !== '') {
            $addChip('format', 'Format: ' . strtoupper((string) $filters['format']));
        }
        if ($filters['rating'] !== '') {
            $ratingLabel = $filters['rating'] === 'unrated'
                ? 'Unrated'
                : ($filters['rating'] === '5' ? '5 Stars' : $filters['rating'] . '+ Stars');
            $addChip('rating', 'Rating: ' . $ratingLabel);
        }
        if ($filters['collection'] !== null) {
            $name = $this->lookupFacetName($facets['collections'], (int) $filters['collection']) ?? ('#' . $filters['collection']);
            $addChip('collection', 'Collection: ' . $name);
        }
        if ($filters['series'] !== null) {
            $name = $this->lookupFacetName($facets['series'], (int) $filters['series']) ?? ('#' . $filters['series']);
            $addChip('series', 'Series: ' . $name);
        }
        if ($filters['author'] !== null) {
            $name = $this->lookupFacetName($facets['authors'], (int) $filters['author']) ?? ('#' . $filters['author']);
            $addChip('author', 'Author: ' . $name);
        }
        if ($filters['genre'] !== null) {
            $name = $this->lookupFacetName($facets['genres'], (int) $filters['genre']) ?? ('#' . $filters['genre']);
            $addChip('genre', 'Genre: ' . $name);
        }
        if ($filters['tag'] !== null) {
            $name = $this->lookupFacetName($facets['tags'], (int) $filters['tag']) ?? ('#' . $filters['tag']);
            $addChip('tag', 'Tag: #' . $name);
        }
        if ($filters['language'] !== '') {
            $addChip('language', 'Language: ' . $filters['language']);
        }

        return $chips;
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private function lookupFacetName(array $items, int $id): ?string
    {
        foreach ($items as $item) {
            if ((int) ($item['id'] ?? 0) === $id) {
                return (string) ($item['name'] ?? '');
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function buildQueryString(array $filters, ?string $sort = null): string
    {
        $params = [];
        if ($filters['q'] !== '') {
            $params['q'] = $filters['q'];
        }
        if ($filters['status'] !== '') {
            $params['status'] = $filters['status'];
        }
        if ($filters['format'] !== '') {
            $params['format'] = $filters['format'];
        }
        if (!empty($filters['favorite'])) {
            $params['favorite'] = '1';
        }
        if ($filters['rating'] !== '') {
            $params['rating'] = $filters['rating'];
        }
        foreach (['author', 'series', 'genre', 'tag', 'collection'] as $idKey) {
            if ($filters[$idKey] !== null) {
                $params[$idKey] = (string) $filters[$idKey];
            }
        }
        if ($filters['language'] !== '') {
            $params['language'] = $filters['language'];
        }
        if ($sort !== null && $sort !== '') {
            $params['sort'] = $sort;
        }
        return http_build_query($params);
    }

    private function parsePositiveInt(?string $raw): ?int
    {
        if ($raw === null || preg_match('/^\d+$/', $raw) !== 1) {
            return null;
        }
        $val = (int) $raw;
        return $val > 0 ? $val : null;
    }
}
