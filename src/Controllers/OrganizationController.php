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
use Mythos\Repositories\OrganizationRepository;
use Mythos\Repositories\ReadingRepository;
use Throwable;

final class OrganizationController
{
    private Config $config;
    private BookRepository $books;
    private OrganizationRepository $org;
    private View $view;
    private ?ReadingRepository $reading;

    public function __construct(
        Config $config,
        BookRepository $books,
        OrganizationRepository $org,
        View $view,
        ?ReadingRepository $reading = null
    ) {
        $this->config = $config;
        $this->books = $books;
        $this->org = $org;
        $this->view = $view;
        $this->reading = $reading;
    }

    // =========================================================================
    // Collections
    // =========================================================================

    public function collections(Request $request): Response
    {
        $q = trim((string) ($request->query('q') ?? ''));
        $items = $this->org->listCollections($q !== '' ? $q : null);

        return $this->renderHub('organization/collections', [
            'pageTitle' => 'Collections — Mythos Library',
            'appBarTitle' => 'Collections',
            'activeTab' => 'collections',
            'searchQuery' => $q,
            'collections' => $items,
        ]);
    }

    public function createCollection(Request $request): Response
    {
        if (!Csrf::verify($request->csrfToken())) {
            if ($request->expectsJson()) {
                return Response::json(['error' => 'Invalid CSRF token.'], 403);
            }
            Flash::set('error', 'Security token mismatch. Please try again.');
            return Response::redirect('/collections');
        }

        $body = $request->expectsJson() ? $request->jsonBody() : [];
        $name = (string) ($body['name'] ?? $request->post('name') ?? '');
        $description = isset($body['description'])
            ? (string) $body['description']
            : $request->post('description');

        $result = $this->org->createCollection($name, $description);
        if (!$result['ok']) {
            if ($request->expectsJson()) {
                return Response::json(['error' => $result['error'] ?? 'Could not create collection.'], 422);
            }
            Flash::set('error', (string) ($result['error'] ?? 'Could not create collection.'));
            return Response::redirect('/collections');
        }

        $collectionId = (int) $result['id'];

        // Optional immediate book attachment (when created from a Book Detail page)
        $attachBookId = $this->parseId((string) ($body['book_id'] ?? $request->post('book_id') ?? ''));
        if ($attachBookId !== null) {
            $this->org->addBookToCollection($collectionId, $attachBookId);
        }

        if ($request->expectsJson()) {
            return Response::json([
                'ok' => true,
                'collection' => $this->org->findCollectionById($collectionId),
            ], 201);
        }

        Flash::set('success', 'Collection "' . trim($name) . '" created.');
        if ($attachBookId !== null) {
            return Response::redirect('/books/' . $attachBookId);
        }
        return Response::redirect('/collections/' . $collectionId);
    }

    /**
     * @param array<string, string> $params
     */
    public function showCollection(Request $request, array $params): Response
    {
        $id = $this->parseId($params['id'] ?? null);
        $collection = $id !== null ? $this->org->findCollectionById($id) : null;
        if ($collection === null) {
            return $this->notFound();
        }

        $sort = BookRepository::normalizeSort($request->query('sort') ?? 'title_asc');
        $books = $this->books->queryBooks(['collection' => $id], $sort);
        $availableBooks = $this->org->listBooksAvailableForCollection($id);
        $progressByBook = $this->loadProgressMap();

        $html = $this->view->render('organization/collection_show', [
            'pageTitle' => $collection['name'] . ' — Mythos Library',
            'appBarTitle' => $collection['name'],
            'backHref' => '/collections',
            'activeNav' => 'collections',
            'csrfToken' => Csrf::token(),
            'sessionIdleMinutes' => $this->config->sessionIdleMinutes(),
            'flashes' => Flash::consume(),
            'extraScripts' => ['/assets/js/organization.js'],
            'collection' => $collection,
            'books' => $books,
            'availableBooks' => $availableBooks,
            'currentSort' => $sort,
            'progressByBook' => $progressByBook,
        ], 'layouts/base');

        return Response::html($html);
    }

    /**
     * @param array<string, string> $params
     */
    public function updateCollection(Request $request, array $params): Response
    {
        $id = $this->parseId($params['id'] ?? null);
        if (!Csrf::verify($request->csrfToken()) || $id === null) {
            Flash::set('error', 'Security token mismatch. Collection was not updated.');
            return Response::redirect('/collections');
        }

        $name = (string) ($request->post('name') ?? '');
        $description = $request->post('description');
        $result = $this->org->updateCollection($id, $name, $description);

        if (!$result['ok']) {
            Flash::set('error', (string) ($result['error'] ?? 'Could not update collection.'));
        } else {
            Flash::set('success', 'Collection updated.');
        }

        $returnTo = $request->post('return_to') === '/collections' ? '/collections' : '/collections/' . $id;
        return Response::redirect($returnTo);
    }

    /**
     * @param array<string, string> $params
     */
    public function deleteCollection(Request $request, array $params): Response
    {
        $id = $this->parseId($params['id'] ?? null);
        if (!Csrf::verify($request->csrfToken()) || $id === null) {
            Flash::set('error', 'Security token mismatch. Collection was not deleted.');
            return Response::redirect('/collections');
        }

        $collection = $this->org->findCollectionById($id);
        if ($collection !== null && $this->org->deleteCollection($id)) {
            Flash::set('success', 'Deleted collection "' . $collection['name'] . '". Your books were kept safely in your library.');
        } else {
            Flash::set('warning', 'Collection not found.');
        }
        return Response::redirect('/collections');
    }

    /**
     * POST /collections/{id}/books — Add a book to a collection.
     *
     * @param array<string, string> $params
     */
    public function addBookToCollection(Request $request, array $params): Response
    {
        $collectionId = $this->parseId($params['id'] ?? null);
        if (!Csrf::verify($request->csrfToken()) || $collectionId === null) {
            return $request->expectsJson()
                ? Response::json(['error' => 'Invalid CSRF token.'], 403)
                : Response::redirect('/collections');
        }

        $body = $request->expectsJson() ? $request->jsonBody() : [];
        $bookId = $this->parseId((string) ($body['book_id'] ?? $request->post('book_id') ?? ''));
        if ($bookId === null || !$this->org->addBookToCollection($collectionId, $bookId)) {
            if ($request->expectsJson()) {
                return Response::json(['error' => 'Collection or book not found.'], 404);
            }
            Flash::set('error', 'Please select a valid book to add.');
            return Response::redirect('/collections/' . $collectionId);
        }

        if ($request->expectsJson()) {
            return Response::json(['ok' => true, 'collection_id' => $collectionId, 'book_id' => $bookId]);
        }

        Flash::set('success', 'Book added to collection.');
        return Response::redirect('/collections/' . $collectionId);
    }

    /**
     * POST /collections/{id}/books/{bookId}/remove — Remove a book from a collection.
     *
     * @param array<string, string> $params
     */
    public function removeBookFromCollection(Request $request, array $params): Response
    {
        $collectionId = $this->parseId($params['id'] ?? null);
        $bookId = $this->parseId($params['bookId'] ?? null);
        if (!Csrf::verify($request->csrfToken()) || $collectionId === null || $bookId === null) {
            return $request->expectsJson()
                ? Response::json(['error' => 'Invalid CSRF token.'], 403)
                : Response::redirect('/collections');
        }

        $this->org->removeBookFromCollection($collectionId, $bookId);

        if ($request->expectsJson()) {
            return Response::json(['ok' => true, 'collection_id' => $collectionId, 'book_id' => $bookId]);
        }

        Flash::set('success', 'Book removed from collection.');
        $returnTo = $request->post('return_to') === '/books/' . $bookId
            ? '/books/' . $bookId
            : '/collections/' . $collectionId;
        return Response::redirect($returnTo);
    }

    /**
     * POST /books/{id}/collections — Sync all collection assignments for a book.
     *
     * @param array<string, string> $params
     */
    public function updateBookCollections(Request $request, array $params): Response
    {
        $bookId = $this->parseId($params['id'] ?? null);
        if (!Csrf::verify($request->csrfToken())) {
            return $request->expectsJson()
                ? Response::json(['error' => 'Invalid CSRF token.'], 403)
                : Response::redirect('/library');
        }

        $book = $bookId !== null ? $this->books->findBookById($bookId) : null;
        if ($book === null) {
            return $request->expectsJson()
                ? Response::json(['error' => 'Book not found.'], 404)
                : $this->notFound();
        }

        if ($request->expectsJson()) {
            $body = $request->jsonBody();
            $rawIds = is_array($body['collection_ids'] ?? null) ? $body['collection_ids'] : [];
        } else {
            $rawIds = $request->postArray('collection_ids');
        }

        $ids = array_values(array_filter(
            array_map(static fn (mixed $v): int => (int) $v, $rawIds),
            static fn (int $cid): bool => $cid > 0
        ));

        $this->org->syncBookCollections($bookId, $ids);

        if ($request->expectsJson()) {
            $updated = $this->books->findBookById($bookId);
            return Response::json([
                'ok' => true,
                'collections' => $updated['collections'] ?? [],
            ]);
        }

        Flash::set('success', 'Book collections updated.');
        return Response::redirect('/books/' . $bookId);
    }

    // =========================================================================
    // Series
    // =========================================================================

    public function series(Request $request): Response
    {
        $q = trim((string) ($request->query('q') ?? ''));
        $items = $this->org->listSeries($q !== '' ? $q : null);

        return $this->renderHub('organization/series', [
            'pageTitle' => 'Series — Mythos Library',
            'appBarTitle' => 'Series',
            'activeTab' => 'series',
            'searchQuery' => $q,
            'seriesList' => $items,
        ]);
    }

    /**
     * @param array<string, string> $params
     */
    public function showSeries(Request $request, array $params): Response
    {
        $id = $this->parseId($params['id'] ?? null);
        $series = $id !== null ? $this->org->findSeriesById($id) : null;
        if ($series === null) {
            return $this->notFound();
        }

        $books = $this->books->queryBooks(['series' => $id], 'series_order');
        $progressByBook = $this->loadProgressMap();

        $html = $this->view->render('organization/series_show', [
            'pageTitle' => $series['name'] . ' — Mythos Library',
            'appBarTitle' => $series['name'],
            'backHref' => '/series',
            'activeNav' => 'collections',
            'csrfToken' => Csrf::token(),
            'sessionIdleMinutes' => $this->config->sessionIdleMinutes(),
            'flashes' => Flash::consume(),
            'extraScripts' => ['/assets/js/organization.js'],
            'series' => $series,
            'books' => $books,
            'progressByBook' => $progressByBook,
        ], 'layouts/base');

        return Response::html($html);
    }

    /**
     * @param array<string, string> $params
     */
    public function updateSeries(Request $request, array $params): Response
    {
        $id = $this->parseId($params['id'] ?? null);
        if (!Csrf::verify($request->csrfToken()) || $id === null) {
            Flash::set('error', 'Security token mismatch.');
            return Response::redirect('/series');
        }

        $result = $this->org->updateSeries(
            $id,
            (string) ($request->post('name') ?? ''),
            $request->post('description')
        );
        if (!$result['ok']) {
            Flash::set('error', (string) ($result['error'] ?? 'Could not update series.'));
        } else {
            Flash::set('success', 'Series updated.');
        }

        $returnTo = $request->post('return_to') === '/series' ? '/series' : '/series/' . $id;
        return Response::redirect($returnTo);
    }

    /**
     * @param array<string, string> $params
     */
    public function deleteSeries(Request $request, array $params): Response
    {
        $id = $this->parseId($params['id'] ?? null);
        if (!Csrf::verify($request->csrfToken()) || $id === null) {
            Flash::set('error', 'Security token mismatch.');
            return Response::redirect('/series');
        }

        $series = $this->org->findSeriesById($id);
        if ($series !== null && $this->org->deleteSeries($id)) {
            Flash::set('success', 'Removed series "' . $series['name'] . '". All books remain in your library.');
        } else {
            Flash::set('warning', 'Series not found.');
        }
        return Response::redirect('/series');
    }

    // =========================================================================
    // Authors
    // =========================================================================

    public function authors(Request $request): Response
    {
        $q = trim((string) ($request->query('q') ?? ''));
        $items = $this->org->listAuthors($q !== '' ? $q : null);

        return $this->renderHub('organization/authors', [
            'pageTitle' => 'Authors — Mythos Library',
            'appBarTitle' => 'Authors',
            'activeTab' => 'authors',
            'searchQuery' => $q,
            'authors' => $items,
        ]);
    }

    /**
     * @param array<string, string> $params
     */
    public function showAuthor(Request $request, array $params): Response
    {
        $id = $this->parseId($params['id'] ?? null);
        $author = $id !== null ? $this->org->findAuthorById($id) : null;
        if ($author === null) {
            return $this->notFound();
        }

        $sort = BookRepository::normalizeSort($request->query('sort') ?? 'series_order');
        $books = $this->books->queryBooks(['author' => $id], $sort);
        $rolesByBook = $this->org->bookRolesForAuthor($id);
        $progressByBook = $this->loadProgressMap();

        $html = $this->view->render('organization/author_show', [
            'pageTitle' => $author['name'] . ' — Mythos Library',
            'appBarTitle' => $author['name'],
            'backHref' => '/authors',
            'activeNav' => 'collections',
            'csrfToken' => Csrf::token(),
            'sessionIdleMinutes' => $this->config->sessionIdleMinutes(),
            'flashes' => Flash::consume(),
            'extraScripts' => ['/assets/js/organization.js'],
            'author' => $author,
            'books' => $books,
            'rolesByBook' => $rolesByBook,
            'currentSort' => $sort,
            'progressByBook' => $progressByBook,
        ], 'layouts/base');

        return Response::html($html);
    }

    /**
     * @param array<string, string> $params
     */
    public function updateAuthor(Request $request, array $params): Response
    {
        $id = $this->parseId($params['id'] ?? null);
        if (!Csrf::verify($request->csrfToken()) || $id === null) {
            Flash::set('error', 'Security token mismatch.');
            return Response::redirect('/authors');
        }

        $result = $this->org->updateAuthor(
            $id,
            (string) ($request->post('name') ?? ''),
            $request->post('sort_name')
        );
        if (!$result['ok']) {
            Flash::set('error', (string) ($result['error'] ?? 'Could not update author.'));
        } else {
            Flash::set('success', 'Author updated.');
        }

        $returnTo = $request->post('return_to') === '/authors' ? '/authors' : '/authors/' . $id;
        return Response::redirect($returnTo);
    }

    /**
     * @param array<string, string> $params
     */
    public function deleteAuthor(Request $request, array $params): Response
    {
        $id = $this->parseId($params['id'] ?? null);
        if (!Csrf::verify($request->csrfToken()) || $id === null) {
            Flash::set('error', 'Security token mismatch.');
            return Response::redirect('/authors');
        }

        $author = $this->org->findAuthorById($id);
        if ($author !== null && $this->org->deleteAuthor($id)) {
            Flash::set('success', 'Removed author "' . $author['name'] . '". All books remain in your library.');
        } else {
            Flash::set('warning', 'Author not found.');
        }
        return Response::redirect('/authors');
    }

    // =========================================================================
    // Genres & Tags
    // =========================================================================

    public function genres(Request $request): Response
    {
        $q = trim((string) ($request->query('q') ?? ''));
        $items = $this->org->listGenres($q !== '' ? $q : null);

        return $this->renderHub('organization/genres', [
            'pageTitle' => 'Genres — Mythos Library',
            'appBarTitle' => 'Genres',
            'activeTab' => 'genres',
            'searchQuery' => $q,
            'genres' => $items,
        ]);
    }

    /**
     * @param array<string, string> $params
     */
    public function updateGenre(Request $request, array $params): Response
    {
        $id = $this->parseId($params['id'] ?? null);
        if (!Csrf::verify($request->csrfToken()) || $id === null) {
            Flash::set('error', 'Security token mismatch.');
            return Response::redirect('/genres');
        }

        $result = $this->org->updateGenre($id, (string) ($request->post('name') ?? ''));
        if (!$result['ok']) {
            Flash::set('error', (string) ($result['error'] ?? 'Could not rename genre.'));
        } else {
            Flash::set('success', 'Genre renamed.');
        }
        return Response::redirect('/genres');
    }

    /**
     * @param array<string, string> $params
     */
    public function deleteGenre(Request $request, array $params): Response
    {
        $id = $this->parseId($params['id'] ?? null);
        if (!Csrf::verify($request->csrfToken()) || $id === null) {
            Flash::set('error', 'Security token mismatch.');
            return Response::redirect('/genres');
        }

        $genre = $this->org->findGenreById($id);
        if ($genre !== null && $this->org->deleteGenre($id)) {
            Flash::set('success', 'Removed genre "' . $genre['name'] . '".');
        } else {
            Flash::set('warning', 'Genre not found.');
        }
        return Response::redirect('/genres');
    }

    public function tags(Request $request): Response
    {
        $q = trim((string) ($request->query('q') ?? ''));
        $items = $this->org->listTags($q !== '' ? $q : null);

        return $this->renderHub('organization/tags', [
            'pageTitle' => 'Tags — Mythos Library',
            'appBarTitle' => 'Tags',
            'activeTab' => 'tags',
            'searchQuery' => $q,
            'tags' => $items,
        ]);
    }

    /**
     * @param array<string, string> $params
     */
    public function updateTag(Request $request, array $params): Response
    {
        $id = $this->parseId($params['id'] ?? null);
        if (!Csrf::verify($request->csrfToken()) || $id === null) {
            Flash::set('error', 'Security token mismatch.');
            return Response::redirect('/tags');
        }

        $result = $this->org->updateTag($id, (string) ($request->post('name') ?? ''));
        if (!$result['ok']) {
            Flash::set('error', (string) ($result['error'] ?? 'Could not rename tag.'));
        } else {
            Flash::set('success', 'Tag renamed.');
        }
        return Response::redirect('/tags');
    }

    /**
     * @param array<string, string> $params
     */
    public function deleteTag(Request $request, array $params): Response
    {
        $id = $this->parseId($params['id'] ?? null);
        if (!Csrf::verify($request->csrfToken()) || $id === null) {
            Flash::set('error', 'Security token mismatch.');
            return Response::redirect('/tags');
        }

        $tag = $this->org->findTagById($id);
        if ($tag !== null && $this->org->deleteTag($id)) {
            Flash::set('success', 'Removed tag "#' . $tag['name'] . '".');
        } else {
            Flash::set('warning', 'Tag not found.');
        }
        return Response::redirect('/tags');
    }

    // =========================================================================
    // Live Quick Search JSON API
    // =========================================================================

    public function quickSearch(Request $request): Response
    {
        $q = trim((string) ($request->query('q') ?? ''));
        if (mb_strlen($q, 'UTF-8') < 1) {
            return Response::json([
                'q' => '',
                'results' => ['books' => [], 'authors' => [], 'series' => [], 'collections' => [], 'genres' => [], 'tags' => []],
            ]);
        }

        $results = $this->org->quickSearch($q, 5);
        return Response::json([
            'q' => $q,
            'results' => $results,
        ]);
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * @param array<string, mixed> $data
     */
    private function renderHub(string $template, array $data): Response
    {
        $html = $this->view->render($template, array_merge([
            'activeNav' => 'collections',
            'csrfToken' => Csrf::token(),
            'sessionIdleMinutes' => $this->config->sessionIdleMinutes(),
            'flashes' => Flash::consume(),
            'extraScripts' => ['/assets/js/organization.js'],
            'hubCounts' => $this->org->hubCounts(),
        ], $data), 'layouts/base');

        return Response::html($html);
    }

    /**
     * @return array<int, float>
     */
    private function loadProgressMap(): array
    {
        if ($this->reading === null) {
            return [];
        }
        try {
            return $this->reading->latestPercentByBook();
        } catch (Throwable) {
            return [];
        }
    }

    private function notFound(): Response
    {
        $html = $this->view->render('errors/404', [
            'pageTitle' => 'Not Found — Mythos Library',
            'csrfToken' => Csrf::token(),
            'sessionIdleMinutes' => $this->config->sessionIdleMinutes(),
        ], 'layouts/base');
        return Response::html($html, 404);
    }

    private function parseId(?string $raw): ?int
    {
        if ($raw === null || preg_match('/^\d+$/', $raw) !== 1) {
            return null;
        }
        $val = (int) $raw;
        return $val > 0 ? $val : null;
    }
}
