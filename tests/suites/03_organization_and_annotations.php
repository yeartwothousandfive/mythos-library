<?php

declare(strict_types=1);

use Mythos\Core\Auth;
use Mythos\Core\Csrf;
use Mythos\Core\Request;
use Mythos\Core\Router;
use Mythos\Core\View;
use Mythos\Repositories\AnnotationRepository;
use Mythos\Repositories\BookRepository;
use Mythos\Repositories\OrganizationRepository;
use Mythos\Repositories\StatsRepository;

/**
 * Suite 03: Phase 4 Organization/Filtering/Search & Phase 5 Annotations/History/Statistics.
 *
 * @param array<string, mixed> $state
 */
return static function (array &$state): void {
    /** @var Auth $auth */
    $auth = $state['auth'];
    /** @var View $view */
    $view = $state['view'];
    /** @var Router $router */
    $router = $state['router'];
    /** @var BookRepository $repo */
    $repo = $state['repo'];
    /** @var OrganizationRepository $orgRepo */
    $orgRepo = $state['orgRepo'];
    /** @var AnnotationRepository $annRepo */
    $annRepo = $state['annRepo'];
    /** @var StatsRepository $statsRepo */
    $statsRepo = $state['statsRepo'];

    if (!$auth->isAuthenticated()) {
        $auth->attemptLogin('482913', '203.0.113.5');
    }
    $csrf = Csrf::token();
    $state['csrf'] = $csrf;

    echo "\n9. Phase 4 Organization, Collections, Multi-Facet Filtering, Sorting & Search\n";

    $b1 = $repo->createBookWithFile([
        'title' => 'The Tombs of Atuan',
        'series_name' => 'Earthsea Cycle',
        'series_volume' => 2.0,
        'description' => 'Tenar serves the Nameless Ones in the labyrinth.',
        'publisher' => 'Atheneum',
        'language' => 'en',
        'isbn' => '9780547773759',
        'personal_rating' => 5,
        'reading_status' => 'finished',
        'is_favorite' => true,
        'authors' => ['Ursula K. Le Guin'],
        'genres' => ['Fantasy', 'Classic'],
        'tags' => ['archipelago', 'reread'],
    ], [
        'format' => 'epub',
        'storage_key' => 'books/test/atuan.epub',
        'original_filename' => 'atuan.epub',
        'mime_type' => 'application/epub+zip',
        'file_size_bytes' => 1024,
        'sha256_checksum' => hash('sha256', 'atuan'),
    ]);

    $b2 = $repo->createBookWithFile([
        'title' => 'A Wizard of Earthsea',
        'series_name' => 'Earthsea Cycle',
        'series_volume' => 1.0,
        'description' => 'Young Ged awakens a shadow on Roke Island.',
        'publisher' => 'Parnassus Press',
        'language' => 'en',
        'isbn' => '9780547773742',
        'personal_rating' => 4,
        'reading_status' => 'reading',
        'is_favorite' => false,
        'authors' => ['Ursula K. Le Guin'],
        'genres' => ['Fantasy'],
        'tags' => ['archipelago'],
    ], [
        'format' => 'pdf',
        'storage_key' => 'books/test/wizard.pdf',
        'original_filename' => 'wizard.pdf',
        'mime_type' => 'application/pdf',
        'file_size_bytes' => 2048,
        'sha256_checksum' => hash('sha256', 'wizard'),
    ]);

    $b3 = $repo->createBookWithFile([
        'title' => 'Nausicaa Vol. 1',
        'series_name' => 'Nausicaa of the Valley of the Wind',
        'series_volume' => 1.0,
        'description' => 'A princess navigates the toxic jungle.',
        'publisher' => 'VIZ Media',
        'language' => 'ja',
        'personal_rating' => null,
        'reading_status' => 'not_started',
        'is_favorite' => true,
        'authors' => ['Hayao Miyazaki'],
        'translators' => ['Matt Thorn'],
        'genres' => ['Sci-Fi', 'Adventure'],
        'tags' => ['manga', 'post-apocalyptic'],
    ], [
        'format' => 'cbz',
        'storage_key' => 'books/test/nausicaa.cbz',
        'original_filename' => 'nausicaa.cbz',
        'mime_type' => 'application/vnd.comicbook+zip',
        'file_size_bytes' => 4096,
        'sha256_checksum' => hash('sha256', 'nausicaa'),
    ]);

    $state['b1'] = $b1;
    $state['b2'] = $b2;
    $state['b3'] = $b3;

    // Custom collections CRUD & membership
    $colCreateBadCsrf = $router->dispatch(new Request('POST', '/collections', [], ['_csrf' => 'bad', 'name' => 'Blocked'], ['accept' => 'application/json']), $auth, $view);
    assertTrue($colCreateBadCsrf->status() === 403, 'Create collection rejects invalid CSRF token');

    $colCreateRes = $router->dispatch(new Request('POST', '/collections', [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
        'name' => 'All-Time Classics',
        'description' => 'Essential personal canon.',
    ])), $auth, $view);
    $colData = json_decode($colCreateRes->body(), true);
    assertTrue($colCreateRes->status() === 201 && !empty($colData['collection']['id']), 'Creates custom collection via JSON API');
    $colId = (int) $colData['collection']['id'];

    $colDupRes = $router->dispatch(new Request('POST', '/collections', [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
        'name' => 'all-time classics',
    ])), $auth, $view);
    assertTrue($colDupRes->status() === 422, 'Rejects case-insensitive duplicate collection name');

    $addColRes = $router->dispatch(new Request('POST', "/collections/{$colId}/books", [], ['_csrf' => $csrf, 'book_id' => (string) $b1]), $auth, $view);
    assertTrue($addColRes->status() === 302, 'Adds book to collection via form POST');
    $syncColRes = $router->dispatch(new Request('POST', "/books/{$b3}/collections", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
        'collection_ids' => [$colId],
    ])), $auth, $view);
    assertTrue($syncColRes->status() === 200 && count(json_decode($syncColRes->body(), true)['collections'] ?? []) === 1, 'Syncs collections for a book via JSON API');

    $colsPage = $router->dispatch(new Request('GET', '/collections'), $auth, $view);
    assertTrue($colsPage->status() === 200 && str_contains($colsPage->body(), 'All-Time Classics'), 'GET /collections renders custom collection card');
    $colShow = $router->dispatch(new Request('GET', "/collections/{$colId}"), $auth, $view);
    assertTrue($colShow->status() === 200 && str_contains($colShow->body(), 'The Tombs of Atuan') && str_contains($colShow->body(), 'Nausicaa Vol. 1'), 'GET /collections/{id} renders assigned books');

    // Multi-word search across title, author, series, genre, tag, collection, ISBN
    $searchMulti = $repo->queryBooks(['q' => 'Ursula labyrinth']);
    assertTrue(count($searchMulti) === 1 && $searchMulti[0]['id'] === $b1, 'Multi-word search combines author + description');
    $searchCol = $repo->queryBooks(['q' => 'All-Time Classics']);
    assertTrue(count($searchCol) === 2, 'Search matches custom collection name');
    $searchWildcard = $repo->queryBooks(['q' => '100%']);
    assertTrue(count($searchWildcard) === 0, 'Escapes LIKE wildcard % cleanly');

    // Quick search API (/api/search)
    $quickRes = $router->dispatch(new Request('GET', '/api/search', ['q' => 'Earthsea'], [], ['accept' => 'application/json']), $auth, $view);
    $quickJson = json_decode($quickRes->body(), true);
    assertTrue($quickRes->status() === 200 && count($quickJson['results']['books'] ?? []) >= 1 && count($quickJson['results']['series'] ?? []) >= 1, 'GET /api/search returns categorized books and series');

    // Multi-facet filtering
    $favSciFi = $repo->queryBooks(['favorite' => true, 'format' => 'cbz', 'language' => 'ja']);
    assertTrue(count($favSciFi) === 1 && $favSciFi[0]['id'] === $b3, 'Combines favorite + format + language filters');
    $highRated = $repo->queryBooks(['rating' => '5']);
    assertTrue(count($highRated) === 1 && $highRated[0]['id'] === $b1, 'Filters by minimum 5-star rating');
    $unrated = $repo->queryBooks(['rating' => 'unrated']);
    assertTrue(count($unrated) === 1 && $unrated[0]['id'] === $b3, 'Filters for unrated books');
    $byCollection = $repo->queryBooks(['collection' => $colId]);
    assertTrue(count($byCollection) === 2, 'Filters bookshelf by collection ID');

    // Bookshelf HTML renders active filter chips and distinct empty filter state
    $filteredHtml = $router->dispatch(new Request('GET', '/library', ['collection' => (string) $colId, 'favorite' => '1']), $auth, $view);
    assertTrue($filteredHtml->status() === 200 && str_contains($filteredHtml->body(), 'Collection: All-Time Classics') && str_contains($filteredHtml->body(), 'Clear all'), 'GET /library renders active filter chips');
    $emptyMatchHtml = $router->dispatch(new Request('GET', '/library', ['q' => 'zzznomatch999']), $auth, $view);
    assertTrue($emptyMatchHtml->status() === 200 && str_contains($emptyMatchHtml->body(), 'No books match your filters'), 'GET /library renders distinct empty filter state');

    // Sorting
    $bySeries = $repo->queryBooks([], 'series_order');
    assertTrue($bySeries[0]['id'] === $b2 && $bySeries[1]['id'] === $b1 && $bySeries[2]['id'] === $b3, 'Sort series_order orders Earthsea #1 before #2 then Nausicaa');
    $byRating = $repo->queryBooks([], 'rating_desc');
    assertTrue($byRating[0]['id'] === $b1 && $byRating[1]['id'] === $b2 && $byRating[2]['id'] === $b3, 'Sort rating_desc puts highest rated first and unrated last');

    // Author sort_name management + Author detail page
    $authorsList = $orgRepo->listAuthors();
    $ursula = null;
    $hayao = null;
    foreach ($authorsList as $aRow) {
        if ($aRow['name'] === 'Ursula K. Le Guin') {
            $ursula = $aRow;
        }
        if ($aRow['name'] === 'Hayao Miyazaki') {
            $hayao = $aRow;
        }
    }
    assertTrue($ursula !== null && $hayao !== null, 'Lists authors with counts');
    $router->dispatch(new Request('POST', "/authors/{$ursula['id']}/edit", [], ['_csrf' => $csrf, 'name' => 'Ursula K. Le Guin', 'sort_name' => 'Le Guin, Ursula K.']), $auth, $view);
    $router->dispatch(new Request('POST', "/authors/{$hayao['id']}/edit", [], ['_csrf' => $csrf, 'name' => 'Hayao Miyazaki', 'sort_name' => 'Miyazaki, Hayao']), $auth, $view);
    $byAuthor = $repo->queryBooks([], 'author_asc');
    assertTrue($byAuthor[0]['authors'][0] === 'Ursula K. Le Guin' && $byAuthor[2]['authors'][0] === 'Hayao Miyazaki', 'Sort author_asc respects custom author sort_name');

    $authorShowRes = $router->dispatch(new Request('GET', "/authors/{$ursula['id']}"), $auth, $view);
    assertTrue($authorShowRes->status() === 200 && str_contains($authorShowRes->body(), 'The Tombs of Atuan') && str_contains($authorShowRes->body(), 'A Wizard of Earthsea'), 'GET /authors/{id} renders all works by author');

    // Series browse, detail, edit
    $seriesList = $orgRepo->listSeries();
    $earthseaSeries = null;
    foreach ($seriesList as $sRow) {
        if ($sRow['name'] === 'Earthsea Cycle') {
            $earthseaSeries = $sRow;
        }
    }
    assertTrue($earthseaSeries !== null && $earthseaSeries['book_count'] === 2 && $earthseaSeries['finished_count'] === 1, 'Lists series with volume count and completion stats');
    $seriesEditRes = $router->dispatch(new Request('POST', "/series/{$earthseaSeries['id']}/edit", [], ['_csrf' => $csrf, 'name' => 'Earthsea Cycle', 'description' => 'Classic archipelago fantasy.']), $auth, $view);
    assertTrue($seriesEditRes->status() === 302, 'Updates series description');
    $seriesShowRes = $router->dispatch(new Request('GET', "/series/{$earthseaSeries['id']}"), $auth, $view);
    assertTrue($seriesShowRes->status() === 200 && str_contains($seriesShowRes->body(), 'Classic archipelago fantasy.') && str_contains($seriesShowRes->body(), 'Book 1') && str_contains($seriesShowRes->body(), 'Book 2'), 'GET /series/{id} renders description and ordered volumes');

    // Book Detail clickable cross-links
    $b1Detail = $router->dispatch(new Request('GET', "/books/{$b1}"), $auth, $view);
    assertTrue(
        str_contains($b1Detail->body(), "/series/{$earthseaSeries['id']}")
        && str_contains($b1Detail->body(), "/authors/{$ursula['id']}")
        && str_contains($b1Detail->body(), "/collections/{$colId}")
        && str_contains($b1Detail->body(), '/library?genre=')
        && str_contains($b1Detail->body(), '/library?tag='),
        'Book detail page renders clickable links to series, author, collection, genre, and tag'
    );

    // Genres & Tags browse, rename, delete
    $genresList = $orgRepo->listGenres();
    $fantasyGenre = null;
    foreach ($genresList as $gRow) {
        if ($gRow['name'] === 'Fantasy') {
            $fantasyGenre = $gRow;
        }
    }
    assertTrue($fantasyGenre !== null && $fantasyGenre['book_count'] === 2, 'Lists genres with book counts');
    $router->dispatch(new Request('POST', "/genres/{$fantasyGenre['id']}/edit", [], ['_csrf' => $csrf, 'name' => 'High Fantasy']), $auth, $view);
    assertTrue($orgRepo->findGenreById((int) $fantasyGenre['id'])['name'] === 'High Fantasy', 'Renames genre cleanly');
    $genresHtml = $router->dispatch(new Request('GET', '/genres'), $auth, $view);
    assertTrue($genresHtml->status() === 200 && str_contains($genresHtml->body(), 'High Fantasy'), 'GET /genres renders renamed genre');

    $tagsList = $orgRepo->listTags();
    $rereadTag = null;
    foreach ($tagsList as $tRow) {
        if ($tRow['name'] === 'reread') {
            $rereadTag = $tRow;
        }
    }
    assertTrue($rereadTag !== null, 'Lists tags with counts');
    $router->dispatch(new Request('POST', "/tags/{$rereadTag['id']}/edit", [], ['_csrf' => $csrf, 'name' => 'comfort-reread']), $auth, $view);
    assertTrue($orgRepo->findTagById((int) $rereadTag['id'])['name'] === 'comfort-reread', 'Renames tag cleanly');
    $router->dispatch(new Request('POST', "/tags/{$rereadTag['id']}/delete", [], ['_csrf' => $csrf]), $auth, $view);
    assertTrue($orgRepo->findTagById((int) $rereadTag['id']) === null && $repo->findBookById($b1) !== null, 'Deleting tag removes tag while keeping books intact');

    // Remove book from collection & delete collection
    $router->dispatch(new Request('POST', "/collections/{$colId}/books/{$b1}/remove", [], ['_csrf' => $csrf]), $auth, $view);
    assertTrue(count($repo->queryBooks(['collection' => $colId])) === 1, 'Removes single book from collection');
    $router->dispatch(new Request('POST', "/collections/{$colId}/delete", [], ['_csrf' => $csrf]), $auth, $view);
    assertTrue($orgRepo->findCollectionById($colId) === null && $repo->findBookById($b3) !== null, 'Deleting collection removes collection while preserving books');

    // =========================================================================
    // Phase 5: Bookmarks, Notes, Highlights, Reading History & Statistics
    // =========================================================================
    echo "\n10. Phase 5 Bookmarks, Highlights, Notes, Reading History & Statistics\n";

    $b1Data = $repo->findBookById($b1);
    $b1FileId = (int) $b1Data['files'][0]['id'];
    $b2Data = $repo->findBookById($b2);
    $b2FileId = (int) $b2Data['files'][0]['id'];

    $bmBadCsrf = $router->dispatch(new Request('POST', "/api/books/{$b1}/bookmarks", [], [], ['accept' => 'application/json', 'x-csrf-token' => 'invalid'], '127.0.0.1', false, json_encode([
        'label' => 'The Undertomb',
        'position' => ['cfi' => 'epubcfi(/6/6!/4/2/1:0)', 'fraction' => 0.35],
    ])), $auth, $view);
    assertTrue($bmBadCsrf->status() === 403, 'Create bookmark rejects invalid CSRF token with 403');

    $bmCreate = $router->dispatch(new Request('POST', "/api/books/{$b1}/bookmarks", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
        'format' => 'epub',
        'file_id' => $b1FileId,
        'label' => 'The Undertomb',
        'location_label' => 'Chapter 3',
        'position' => ['cfi' => 'epubcfi(/6/6!/4/2/1:0)', 'fraction' => 0.35],
    ])), $auth, $view);
    $bmData = json_decode($bmCreate->body(), true);
    assertTrue($bmCreate->status() === 201 && !empty($bmData['bookmark']['id']), 'Creates bookmark via JSON API');
    $bmId = (int) $bmData['bookmark']['id'];

    $bmUpdate = $router->dispatch(new Request('POST', "/api/books/{$b1}/bookmarks/{$bmId}/update", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
        'label' => 'The Undertomb Entrance',
    ])), $auth, $view);
    $bmUpdated = json_decode($bmUpdate->body(), true);
    assertTrue($bmUpdate->status() === 200 && ($bmUpdated['bookmark']['label'] ?? '') === 'The Undertomb Entrance', 'Renames bookmark cleanly');

    $hlEmpty = $router->dispatch(new Request('POST', "/api/books/{$b1}/highlights", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
        'selected_text' => '   ',
        'position' => ['cfi' => 'epubcfi(/6/6!/4/4/1:0)'],
    ])), $auth, $view);
    assertTrue($hlEmpty->status() === 422, 'Rejects empty highlight text');

    $hlCreate = $router->dispatch(new Request('POST', "/api/books/{$b1}/highlights", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
        'format' => 'epub',
        'file_id' => $b1FileId,
        'selected_text' => 'Freedom is a heavy load, a great and strange burden for the spirit to undertake.',
        'color' => 'neon-invalid-color',
        'note' => 'Core theme of Tenar choosing her own path.',
        'location_label' => 'Chapter 10',
        'position' => ['cfi' => 'epubcfi(/6/12!/4/8/1:0)', 'fraction' => 0.78],
    ])), $auth, $view);
    $hlData = json_decode($hlCreate->body(), true);
    assertTrue($hlCreate->status() === 201 && ($hlData['highlight']['color'] ?? '') === 'amber', 'Creates highlight and sanitizes unknown color to amber');
    $hlId = (int) $hlData['highlight']['id'];

    $hlUpdate = $router->dispatch(new Request('POST', "/api/books/{$b1}/highlights/{$hlId}/update", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
        'color' => 'sage',
        'note' => 'Updated reflection on freedom and identity.',
    ])), $auth, $view);
    $hlUpdated = json_decode($hlUpdate->body(), true);
    assertTrue($hlUpdate->status() === 200 && ($hlUpdated['highlight']['color'] ?? '') === 'sage' && str_contains((string) ($hlUpdated['highlight']['note'] ?? ''), 'Updated reflection'), 'Updates highlight color and commentary');

    $noteCreate = $router->dispatch(new Request('POST', "/api/books/{$b1}/notes", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
        'format' => 'epub',
        'file_id' => $b1FileId,
        'title' => 'Labyrinth Symbolism',
        'body' => 'The darkness of the labyrinth mirrors Arha losing her true name.',
        'location_label' => 'Chapter 5',
        'position' => ['cfi' => 'epubcfi(/6/8!/4/2/1:0)', 'fraction' => 0.45],
    ])), $auth, $view);
    $noteData = json_decode($noteCreate->body(), true);
    assertTrue($noteCreate->status() === 201 && ($noteData['note']['title'] ?? '') === 'Labyrinth Symbolism', 'Creates anchored reading note');
    $noteId = (int) $noteData['note']['id'];

    $noteCreate2 = $router->dispatch(new Request('POST', "/api/books/{$b2}/notes", [], [
        '_csrf' => $csrf,
        'title' => 'Worldbuilding',
        'body' => 'Every island in the Archipelago has distinct customs.',
    ]), $auth, $view);
    assertTrue($noteCreate2->status() === 302, 'Creates book-level note via standard form POST');

    $noteUpdate = $router->dispatch(new Request('POST', "/api/books/{$b1}/notes/{$noteId}/update", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
        'title' => 'Labyrinth & True Names',
        'body' => 'Updated note on Tenar reclaiming her true name.',
    ])), $auth, $view);
    $noteUpdated = json_decode($noteUpdate->body(), true);
    assertTrue($noteUpdate->status() === 200 && ($noteUpdated['note']['title'] ?? '') === 'Labyrinth & True Names', 'Updates note title and body');

    $listAnnRes = $router->dispatch(new Request('GET', "/api/books/{$b1}/annotations", ['format' => 'epub'], [], ['accept' => 'application/json']), $auth, $view);
    $listAnnData = json_decode($listAnnRes->body(), true);
    assertTrue(
        $listAnnRes->status() === 200
        && count($listAnnData['annotations']['bookmarks'] ?? []) === 1
        && count($listAnnData['annotations']['highlights'] ?? []) === 1
        && count($listAnnData['annotations']['notes'] ?? []) === 1,
        'GET /api/books/{id}/annotations returns bookmarks, highlights, and notes'
    );

    $deepReadRes = $router->dispatch(new Request('GET', "/books/{$b1}/read", ['highlight' => (string) $hlId]), $auth, $view);
    assertTrue(
        $deepReadRes->status() === 200
        && str_contains($deepReadRes->body(), 'epubcfi(/6/12!/4/8/1:0)')
        && str_contains($deepReadRes->body(), 'id="annotations-sheet"')
        && str_contains($deepReadRes->body(), 'id="selection-bar"'),
        'Reader deep-link resolves highlight target and renders Notebook & selection bar'
    );

    $bookDetailP5 = $router->dispatch(new Request('GET', "/books/{$b1}"), $auth, $view);
    assertTrue(
        $bookDetailP5->status() === 200
        && str_contains($bookDetailP5->body(), 'Notebook (3)')
        && str_contains($bookDetailP5->body(), 'Freedom is a heavy load')
        && str_contains($bookDetailP5->body(), 'Labyrinth &amp; True Names')
        && str_contains($bookDetailP5->body(), "/books/{$b1}/annotations/export"),
        'Book detail page renders highlights, notes, bookmarks, and Export Markdown link'
    );

    $exportRes = $router->dispatch(new Request('GET', "/books/{$b1}/annotations/export"), $auth, $view);
    assertTrue(
        $exportRes->status() === 200
        && str_contains((string) $exportRes->header('Content-Type'), 'text/markdown')
        && str_contains((string) $exportRes->header('Content-Disposition'), 'attachment')
        && str_contains($exportRes->body(), '# The Tombs of Atuan')
        && str_contains($exportRes->body(), 'Freedom is a heavy load')
        && str_contains($exportRes->body(), 'Labyrinth & True Names')
        && str_contains($exportRes->body(), 'The Undertomb Entrance'),
        'GET /books/{id}/annotations/export streams Markdown with highlights, notes, and bookmarks'
    );

    $nbAll = $router->dispatch(new Request('GET', '/annotations'), $auth, $view);
    assertTrue($nbAll->status() === 200 && str_contains($nbAll->body(), 'Personal Notebook') && str_contains($nbAll->body(), 'Worldbuilding'), 'GET /annotations renders cross-book notebook');
    $nbSage = $annRepo->listAllAnnotations(['type' => 'highlight', 'color' => 'sage']);
    assertTrue(count($nbSage) === 1 && $nbSage[0]['id'] === $hlId, 'Notebook filters highlights by color');
    $nbRose = $annRepo->listAllAnnotations(['type' => 'highlight', 'color' => 'rose']);
    assertTrue(count($nbRose) === 0, 'Notebook excludes non-matching highlight colors');
    $nbSearch = $annRepo->listAllAnnotations(['q' => 'archipelago customs']);
    assertTrue(count($nbSearch) === 1 && $nbSearch[0]['type'] === 'note', 'Notebook multi-word search matches note content');

    $bmDel = $router->dispatch(new Request('POST', "/api/books/{$b1}/bookmarks/{$bmId}/delete", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf]), $auth, $view);
    assertTrue($bmDel->status() === 200 && $annRepo->findBookmark($b1, $bmId) === null, 'Deletes bookmark via JSON API');

    // Reading history sessions API
    $sessStartRes = $router->dispatch(new Request('POST', "/api/books/{$b1}/sessions", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
        'format' => 'epub',
        'file_id' => $b1FileId,
        'progress_start' => 20.0,
    ])), $auth, $view);
    $sessStartData = json_decode($sessStartRes->body(), true);
    assertTrue($sessStartRes->status() === 201 && !empty($sessStartData['session_id']), 'POST /api/books/{id}/sessions starts reading session');
    $sessionId = (int) $sessStartData['session_id'];

    $sessUpdRes = $router->dispatch(new Request('POST', "/api/books/{$b1}/sessions/{$sessionId}", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
        'duration_seconds' => 1800,
        'progress_end' => 45.5,
    ])), $auth, $view);
    assertTrue($sessUpdRes->status() === 200, 'Updates reading session duration and ending progress');

    $router->dispatch(new Request('POST', "/api/books/{$b1}/sessions/{$sessionId}", [], [], ['accept' => 'application/json', 'x-csrf-token' => $csrf], '127.0.0.1', false, json_encode([
        'duration_seconds' => 600,
        'progress_end' => 46.0,
    ])), $auth, $view);
    $histForB1 = $statsRepo->listHistoryForBook($b1);
    assertTrue(count($histForB1) === 1 && $histForB1[0]['duration_seconds'] === 1800 && $histForB1[0]['progress_delta'] === 26.0, 'Preserves monotonic session duration and computes progress delta');

    $refNow = new DateTimeImmutable('2026-12-18 12:00:00', new DateTimeZone('UTC'));
    $state['refNow'] = $refNow;

    $sDay0 = $statsRepo->startSession($b2, $b2FileId, 'epub', 10.0, '2026-12-18 09:00:00');
    $statsRepo->updateSession($b2, $sDay0, 1200, 25.0, '2026-12-18 09:20:00');
    $sDay1 = $statsRepo->startSession($b2, $b2FileId, 'epub', 0.0, '2026-12-17 20:00:00');
    $statsRepo->updateSession($b2, $sDay1, 900, 10.0, '2026-12-17 20:15:00');
    $sDay2 = $statsRepo->startSession($b1, $b1FileId, 'epub', 50.0, '2026-12-16 21:00:00');
    $statsRepo->updateSession($b1, $sDay2, 2400, 100.0, '2026-12-16 21:40:00');
    foreach (['2026-11-10', '2026-11-11', '2026-11-12', '2026-11-13'] as $oldDay) {
        $oldS = $statsRepo->startSession($b1, $b1FileId, 'epub', 0.0, $oldDay . ' 19:00:00');
        $statsRepo->updateSession($b1, $oldS, 600, 10.0, $oldDay . ' 19:10:00');
    }

    $overview = $statsRepo->overview($refNow);
    assertTrue($overview['reading']['current_streak_days'] === 3, 'Computes current consecutive 3-day reading streak');
    assertTrue($overview['reading']['longest_streak_days'] === 4, 'Computes longest historical 4-day reading streak');
    assertTrue($overview['reading']['total_seconds'] >= 8700 && $overview['reading']['total_sessions'] === 8, 'Aggregates total reading time and session count');
    assertTrue(count($overview['daily_activity']) === 30 && count($overview['monthly_activity']) === 12, 'Produces 30-day daily and 12-month monthly chart series');
    assertTrue($overview['annotations']['highlights'] === 1 && $overview['annotations']['notes'] === 2, 'Reports accurate notebook annotation counts');
    assertTrue(StatsRepository::formatDuration(3900) === '1h 5m' && StatsRepository::formatDuration(45) === '45s', 'Formats reading durations cleanly');

    $statsPage = $router->dispatch(new Request('GET', '/stats'), $auth, $view);
    assertTrue(
        $statsPage->status() === 200
        && str_contains($statsPage->body(), 'Personal Statistics')
        && str_contains($statsPage->body(), 'Last 30 Days')
        && str_contains($statsPage->body(), '12-Month Activity')
        && !str_contains($statsPage->body(), 'style="'),
        'GET /stats renders charts & KPIs cleanly without CSP-violating inline styles'
    );

    $historyPage = $router->dispatch(new Request('GET', '/history'), $auth, $view);
    assertTrue(
        $historyPage->status() === 200
        && str_contains($historyPage->body(), 'Reading History')
        && str_contains($historyPage->body(), 'The Tombs of Atuan')
        && !str_contains($historyPage->body(), 'style="'),
        'GET /history renders chronological reading sessions without inline styles'
    );

    $delHistRes = $router->dispatch(new Request('POST', "/history/{$sDay0}/delete", [], ['_csrf' => $csrf, 'return_to' => '/history']), $auth, $view);
    assertTrue($delHistRes->status() === 302 && $statsRepo->overview($refNow)['reading']['total_sessions'] === 7, 'Removes a single reading history entry cleanly');
};
