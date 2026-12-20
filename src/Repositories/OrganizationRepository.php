<?php

declare(strict_types=1);

namespace Mythos\Repositories;

use PDO;
use Throwable;

final class OrganizationRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Summary counts for the Organization hub navigation tabs.
     *
     * @return array{collections: int, smart_shelves: int, series: int, authors: int, genres: int, tags: int}
     */
    public function hubCounts(): array
    {
        return [
            'collections' => $this->countTable('collections'),
            'smart_shelves' => $this->countTable('smart_shelves'),
            'series' => $this->countTable('series'),
            'authors' => $this->countTable('authors'),
            'genres' => $this->countTable('genres'),
            'tags' => $this->countTable('tags'),
        ];
    }

    // =========================================================================
    // Custom Collections
    // =========================================================================

    /**
     * Lists all collections with book counts and up to 4 cover previews.
     *
     * @return list<array<string, mixed>>
     */
    public function listCollections(?string $search = null): array
    {
        $sql = 'SELECT c.id, c.name, c.description, c.created_at, COUNT(cb.book_id) AS book_count
                FROM `collections` c
                LEFT JOIN `collection_books` cb ON cb.collection_id = c.id';
        $params = [];
        if ($search !== null && trim($search) !== '') {
            $like = '%' . BookRepository::escapeLike(mb_strtolower(trim($search), 'UTF-8')) . '%';
            $sql .= " WHERE LOWER(c.name) LIKE ? ESCAPE '!' OR LOWER(COALESCE(c.description, '')) LIKE ? ESCAPE '!'";
            $params[] = $like;
            $params[] = $like;
        }
        $sql .= ' GROUP BY c.id, c.name, c.description, c.created_at ORDER BY LOWER(c.name) ASC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }

        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $coversByCol = $this->loadCollectionCoverPreviews($ids);

        $out = [];
        foreach ($rows as $row) {
            $cid = (int) $row['id'];
            $out[] = [
                'id' => $cid,
                'name' => (string) $row['name'],
                'description' => $row['description'] !== null ? (string) $row['description'] : null,
                'created_at' => (string) $row['created_at'],
                'book_count' => (int) $row['book_count'],
                'cover_books' => $coversByCol[$cid] ?? [],
            ];
        }
        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findCollectionById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.id, c.name, c.description, c.created_at, COUNT(cb.book_id) AS book_count
             FROM `collections` c
             LEFT JOIN `collection_books` cb ON cb.collection_id = c.id
             WHERE c.id = ?
             GROUP BY c.id, c.name, c.description, c.created_at
             LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'description' => $row['description'] !== null ? (string) $row['description'] : null,
            'created_at' => (string) $row['created_at'],
            'book_count' => (int) $row['book_count'],
        ];
    }

    /**
     * @return array{ok: bool, id?: int, error?: string}
     */
    public function createCollection(string $name, ?string $description = null): array
    {
        $cleanName = mb_substr(trim($name), 0, 180, 'UTF-8');
        if ($cleanName === '') {
            return ['ok' => false, 'error' => 'Collection name is required.'];
        }

        if ($this->nameExistsInTable('collections', $cleanName)) {
            return ['ok' => false, 'error' => 'A collection with that name already exists.'];
        }

        $cleanDesc = $description !== null && trim($description) !== ''
            ? mb_substr(trim($description), 0, 2000, 'UTF-8')
            : null;

        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO `collections` (name, description, created_at) VALUES (?, ?, ?)'
            );
            $stmt->execute([$cleanName, $cleanDesc, gmdate('Y-m-d H:i:s')]);
            return ['ok' => true, 'id' => (int) $this->pdo->lastInsertId()];
        } catch (\PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                return ['ok' => false, 'error' => 'A collection with that name already exists.'];
            }
            throw $e;
        }
    }

    /**
     * @return array{ok: bool, error?: string}
     */
    public function updateCollection(int $id, string $name, ?string $description = null): array
    {
        if ($this->findCollectionById($id) === null) {
            return ['ok' => false, 'error' => 'Collection not found.'];
        }

        $cleanName = mb_substr(trim($name), 0, 180, 'UTF-8');
        if ($cleanName === '') {
            return ['ok' => false, 'error' => 'Collection name is required.'];
        }

        if ($this->nameExistsInTable('collections', $cleanName, $id)) {
            return ['ok' => false, 'error' => 'Another collection already uses that name.'];
        }

        $cleanDesc = $description !== null && trim($description) !== ''
            ? mb_substr(trim($description), 0, 2000, 'UTF-8')
            : null;

        try {
            $stmt = $this->pdo->prepare('UPDATE `collections` SET name = ?, description = ? WHERE id = ?');
            $stmt->execute([$cleanName, $cleanDesc, $id]);
            return ['ok' => true];
        } catch (\PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                return ['ok' => false, 'error' => 'Another collection already uses that name.'];
            }
            throw $e;
        }
    }

    public function deleteCollection(int $id): bool
    {
        if ($this->findCollectionById($id) === null) {
            return false;
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('DELETE FROM `collection_books` WHERE collection_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM `collections` WHERE id = ?')->execute([$id]);
            $this->pdo->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function addBookToCollection(int $collectionId, int $bookId): bool
    {
        if ($this->findCollectionById($collectionId) === null || !$this->bookExists($bookId)) {
            return false;
        }

        $existsStmt = $this->pdo->prepare(
            'SELECT 1 FROM `collection_books` WHERE collection_id = ? AND book_id = ? LIMIT 1'
        );
        $existsStmt->execute([$collectionId, $bookId]);
        if ($existsStmt->fetchColumn() !== false) {
            return true;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO `collection_books` (collection_id, book_id, added_at) VALUES (?, ?, ?)'
        );
        $stmt->execute([$collectionId, $bookId, gmdate('Y-m-d H:i:s')]);
        return true;
    }

    public function removeBookFromCollection(int $collectionId, int $bookId): bool
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM `collection_books` WHERE collection_id = ? AND book_id = ?'
        );
        $stmt->execute([$collectionId, $bookId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Replaces all collection memberships for a single book.
     *
     * @param list<int> $collectionIds
     */
    public function syncBookCollections(int $bookId, array $collectionIds): void
    {
        if (!$this->bookExists($bookId)) {
            return;
        }

        $validIds = [];
        $unique = array_values(array_unique(array_filter(
            array_map(static fn (mixed $v): int => (int) $v, $collectionIds),
            static fn (int $id): bool => $id > 0
        )));

        if ($unique !== []) {
            $ph = implode(',', array_fill(0, count($unique), '?'));
            $stmt = $this->pdo->prepare("SELECT id FROM `collections` WHERE id IN ({$ph})");
            $stmt->execute($unique);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $validIds[] = (int) $row['id'];
            }
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('DELETE FROM `collection_books` WHERE book_id = ?')->execute([$bookId]);
            if ($validIds !== []) {
                $now = gmdate('Y-m-d H:i:s');
                $ins = $this->pdo->prepare(
                    'INSERT INTO `collection_books` (collection_id, book_id, added_at) VALUES (?, ?, ?)'
                );
                foreach ($validIds as $cid) {
                    $ins->execute([$cid, $bookId, $now]);
                }
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Lists books not currently in a given collection (for the "Add Book" picker).
     *
     * @return list<array{id: int, title: string}>
     */
    public function listBooksAvailableForCollection(int $collectionId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT b.id, b.title
             FROM `books` b
             WHERE NOT EXISTS (
                 SELECT 1 FROM `collection_books` cb
                 WHERE cb.collection_id = ? AND cb.book_id = b.id
             )
             ORDER BY LOWER(b.title) ASC'
        );
        $stmt->execute([$collectionId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = ['id' => (int) $row['id'], 'title' => (string) $row['title']];
        }
        return $out;
    }

    // =========================================================================
    // Authors
    // =========================================================================

    /**
     * @return list<array<string, mixed>>
     */
    public function listAuthors(?string $search = null): array
    {
        $sql = "SELECT a.id, a.name, a.sort_name,
                       COUNT(DISTINCT ba.book_id) AS book_count,
                       COUNT(DISTINCT CASE WHEN ba.role = 'author' THEN ba.book_id END) AS author_count,
                       COUNT(DISTINCT CASE WHEN ba.role = 'translator' THEN ba.book_id END) AS translator_count
                FROM `authors` a
                LEFT JOIN `book_authors` ba ON ba.author_id = a.id";
        $params = [];
        if ($search !== null && trim($search) !== '') {
            $like = '%' . BookRepository::escapeLike(mb_strtolower(trim($search), 'UTF-8')) . '%';
            $sql .= " WHERE LOWER(a.name) LIKE ? ESCAPE '!' OR LOWER(COALESCE(a.sort_name, '')) LIKE ? ESCAPE '!'";
            $params[] = $like;
            $params[] = $like;
        }
        $sql .= " GROUP BY a.id, a.name, a.sort_name
                  ORDER BY LOWER(COALESCE(NULLIF(a.sort_name, ''), a.name)) ASC, LOWER(a.name) ASC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }

        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $coversByAuthor = $this->loadAuthorCoverPreviews($ids);

        $out = [];
        foreach ($rows as $row) {
            $aid = (int) $row['id'];
            $out[] = [
                'id' => $aid,
                'name' => (string) $row['name'],
                'sort_name' => $row['sort_name'] !== null && $row['sort_name'] !== '' ? (string) $row['sort_name'] : null,
                'book_count' => (int) $row['book_count'],
                'author_count' => (int) $row['author_count'],
                'translator_count' => (int) $row['translator_count'],
                'cover_books' => $coversByAuthor[$aid] ?? [],
            ];
        }
        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findAuthorById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT a.id, a.name, a.sort_name, COUNT(DISTINCT ba.book_id) AS book_count
             FROM `authors` a
             LEFT JOIN `book_authors` ba ON ba.author_id = a.id
             WHERE a.id = ?
             GROUP BY a.id, a.name, a.sort_name
             LIMIT 1"
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'sort_name' => $row['sort_name'] !== null && $row['sort_name'] !== '' ? (string) $row['sort_name'] : null,
            'book_count' => (int) $row['book_count'],
        ];
    }

    /**
     * @return array<int, list<string>>
     */
    public function bookRolesForAuthor(int $authorId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT book_id, role FROM `book_authors` WHERE author_id = ? ORDER BY role ASC'
        );
        $stmt->execute([$authorId]);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['book_id']][] = (string) $row['role'];
        }
        return $map;
    }

    /**
     * @return array{ok: bool, error?: string}
     */
    public function updateAuthor(int $id, string $name, ?string $sortName = null): array
    {
        if ($this->findAuthorById($id) === null) {
            return ['ok' => false, 'error' => 'Author not found.'];
        }

        $cleanName = mb_substr(trim($name), 0, 255, 'UTF-8');
        if ($cleanName === '') {
            return ['ok' => false, 'error' => 'Author name is required.'];
        }

        if ($this->nameExistsInTable('authors', $cleanName, $id)) {
            return ['ok' => false, 'error' => 'Another author already uses that name.'];
        }

        $cleanSort = $sortName !== null && trim($sortName) !== ''
            ? mb_substr(trim($sortName), 0, 255, 'UTF-8')
            : null;

        $stmt = $this->pdo->prepare('UPDATE `authors` SET name = ?, sort_name = ? WHERE id = ?');
        $stmt->execute([$cleanName, $cleanSort, $id]);
        return ['ok' => true];
    }

    public function deleteAuthor(int $id): bool
    {
        if ($this->findAuthorById($id) === null) {
            return false;
        }
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('DELETE FROM `book_authors` WHERE author_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM `authors` WHERE id = ?')->execute([$id]);
            $this->pdo->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    // =========================================================================
    // Series
    // =========================================================================

    /**
     * @return list<array<string, mixed>>
     */
    public function listSeries(?string $search = null): array
    {
        $sql = "SELECT s.id, s.name, s.description, s.created_at,
                       COUNT(b.id) AS book_count,
                       SUM(CASE WHEN b.reading_status = 'finished' THEN 1 ELSE 0 END) AS finished_count,
                       SUM(CASE WHEN b.reading_status = 'reading' THEN 1 ELSE 0 END) AS reading_count
                FROM `series` s
                LEFT JOIN `books` b ON b.series_id = s.id";
        $params = [];
        if ($search !== null && trim($search) !== '') {
            $like = '%' . BookRepository::escapeLike(mb_strtolower(trim($search), 'UTF-8')) . '%';
            $sql .= " WHERE LOWER(s.name) LIKE ? ESCAPE '!' OR LOWER(COALESCE(s.description, '')) LIKE ? ESCAPE '!'";
            $params[] = $like;
            $params[] = $like;
        }
        $sql .= ' GROUP BY s.id, s.name, s.description, s.created_at ORDER BY LOWER(s.name) ASC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }

        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $coversBySeries = $this->loadSeriesCoverPreviews($ids);

        $out = [];
        foreach ($rows as $row) {
            $sid = (int) $row['id'];
            $out[] = [
                'id' => $sid,
                'name' => (string) $row['name'],
                'description' => $row['description'] !== null ? (string) $row['description'] : null,
                'created_at' => (string) $row['created_at'],
                'book_count' => (int) $row['book_count'],
                'finished_count' => (int) ($row['finished_count'] ?? 0),
                'reading_count' => (int) ($row['reading_count'] ?? 0),
                'cover_books' => $coversBySeries[$sid] ?? [],
            ];
        }
        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findSeriesById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT s.id, s.name, s.description, s.created_at,
                    COUNT(b.id) AS book_count,
                    SUM(CASE WHEN b.reading_status = 'finished' THEN 1 ELSE 0 END) AS finished_count
             FROM `series` s
             LEFT JOIN `books` b ON b.series_id = s.id
             WHERE s.id = ?
             GROUP BY s.id, s.name, s.description, s.created_at
             LIMIT 1"
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'description' => $row['description'] !== null ? (string) $row['description'] : null,
            'created_at' => (string) $row['created_at'],
            'book_count' => (int) $row['book_count'],
            'finished_count' => (int) ($row['finished_count'] ?? 0),
        ];
    }

    /**
     * @return array{ok: bool, error?: string}
     */
    public function updateSeries(int $id, string $name, ?string $description = null): array
    {
        if ($this->findSeriesById($id) === null) {
            return ['ok' => false, 'error' => 'Series not found.'];
        }

        $cleanName = mb_substr(trim($name), 0, 255, 'UTF-8');
        if ($cleanName === '') {
            return ['ok' => false, 'error' => 'Series name is required.'];
        }

        if ($this->nameExistsInTable('series', $cleanName, $id)) {
            return ['ok' => false, 'error' => 'Another series already uses that name.'];
        }

        $cleanDesc = $description !== null && trim($description) !== ''
            ? mb_substr(trim($description), 0, 2000, 'UTF-8')
            : null;

        $stmt = $this->pdo->prepare('UPDATE `series` SET name = ?, description = ? WHERE id = ?');
        $stmt->execute([$cleanName, $cleanDesc, $id]);
        return ['ok' => true];
    }

    public function deleteSeries(int $id): bool
    {
        if ($this->findSeriesById($id) === null) {
            return false;
        }
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('UPDATE `books` SET series_id = NULL, series_volume = NULL WHERE series_id = ?')
                ->execute([$id]);
            $this->pdo->prepare('DELETE FROM `series` WHERE id = ?')->execute([$id]);
            $this->pdo->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    // =========================================================================
    // Genres & Tags
    // =========================================================================

    /**
     * @return list<array{id: int, name: string, book_count: int}>
     */
    public function listGenres(?string $search = null): array
    {
        return $this->listSimpleTaxonomy('genres', 'book_genres', 'genre_id', $search);
    }

    /**
     * @return array{id: int, name: string, book_count: int}|null
     */
    public function findGenreById(int $id): ?array
    {
        return $this->findSimpleTaxonomyById('genres', 'book_genres', 'genre_id', $id);
    }

    /**
     * @return array{ok: bool, error?: string}
     */
    public function updateGenre(int $id, string $name): array
    {
        return $this->renameSimpleTaxonomy('genres', $id, $name, 'Genre');
    }

    public function deleteGenre(int $id): bool
    {
        return $this->deleteSimpleTaxonomy('genres', 'book_genres', 'genre_id', $id);
    }

    /**
     * @return list<array{id: int, name: string, book_count: int}>
     */
    public function listTags(?string $search = null): array
    {
        return $this->listSimpleTaxonomy('tags', 'book_tags', 'tag_id', $search);
    }

    /**
     * @return array{id: int, name: string, book_count: int}|null
     */
    public function findTagById(int $id): ?array
    {
        return $this->findSimpleTaxonomyById('tags', 'book_tags', 'tag_id', $id);
    }

    /**
     * @return array{ok: bool, error?: string}
     */
    public function updateTag(int $id, string $name): array
    {
        return $this->renameSimpleTaxonomy('tags', $id, $name, 'Tag');
    }

    public function deleteTag(int $id): bool
    {
        return $this->deleteSimpleTaxonomy('tags', 'book_tags', 'tag_id', $id);
    }

    // =========================================================================
    // Filter Facets & Live Quick Search
    // =========================================================================

    /**
     * Returns compact facet lists for Bookshelf filtering.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function filterFacets(): array
    {
        $authorsStmt = $this->pdo->query(
            "SELECT a.id, a.name, COUNT(DISTINCT ba.book_id) AS book_count
             FROM `authors` a
             INNER JOIN `book_authors` ba ON ba.author_id = a.id
             GROUP BY a.id, a.name, a.sort_name
             ORDER BY LOWER(COALESCE(NULLIF(a.sort_name, ''), a.name)) ASC"
        );
        $authors = $authorsStmt !== false ? $authorsStmt->fetchAll(PDO::FETCH_ASSOC) : [];

        $seriesStmt = $this->pdo->query(
            'SELECT s.id, s.name, COUNT(b.id) AS book_count
             FROM `series` s
             INNER JOIN `books` b ON b.series_id = s.id
             GROUP BY s.id, s.name
             ORDER BY LOWER(s.name) ASC'
        );
        $series = $seriesStmt !== false ? $seriesStmt->fetchAll(PDO::FETCH_ASSOC) : [];

        $genresStmt = $this->pdo->query(
            'SELECT g.id, g.name, COUNT(bg.book_id) AS book_count
             FROM `genres` g
             INNER JOIN `book_genres` bg ON bg.genre_id = g.id
             GROUP BY g.id, g.name
             ORDER BY LOWER(g.name) ASC'
        );
        $genres = $genresStmt !== false ? $genresStmt->fetchAll(PDO::FETCH_ASSOC) : [];

        $tagsStmt = $this->pdo->query(
            'SELECT t.id, t.name, COUNT(bt.book_id) AS book_count
             FROM `tags` t
             INNER JOIN `book_tags` bt ON bt.tag_id = t.id
             GROUP BY t.id, t.name
             ORDER BY LOWER(t.name) ASC'
        );
        $tags = $tagsStmt !== false ? $tagsStmt->fetchAll(PDO::FETCH_ASSOC) : [];

        $collections = [];
        try {
            $colStmt = $this->pdo->query(
                'SELECT c.id, c.name, COUNT(cb.book_id) AS book_count
                 FROM `collections` c
                 LEFT JOIN `collection_books` cb ON cb.collection_id = c.id
                 GROUP BY c.id, c.name
                 ORDER BY LOWER(c.name) ASC'
            );
            $collections = $colStmt !== false ? $colStmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (Throwable) {
            $collections = [];
        }

        $formatStmt = $this->pdo->query(
            'SELECT format, COUNT(DISTINCT book_id) AS book_count
             FROM `book_files`
             GROUP BY format
             ORDER BY format ASC'
        );
        $formats = $formatStmt !== false ? $formatStmt->fetchAll(PDO::FETCH_ASSOC) : [];

        $langStmt = $this->pdo->query(
            "SELECT language, COUNT(*) AS book_count
             FROM `books`
             WHERE language IS NOT NULL AND TRIM(language) != ''
             GROUP BY language
             ORDER BY LOWER(language) ASC"
        );
        $languages = $langStmt !== false ? $langStmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return [
            'authors' => array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'book_count' => (int) $r['book_count']], $authors),
            'series' => array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'book_count' => (int) $r['book_count']], $series),
            'genres' => array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'book_count' => (int) $r['book_count']], $genres),
            'tags' => array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'book_count' => (int) $r['book_count']], $tags),
            'collections' => array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'book_count' => (int) $r['book_count']], $collections),
            'formats' => array_map(static fn (array $r): array => ['format' => (string) $r['format'], 'book_count' => (int) $r['book_count']], $formats),
            'languages' => array_map(static fn (array $r): array => ['language' => (string) $r['language'], 'book_count' => (int) $r['book_count']], $languages),
        ];
    }

    /**
     * Categorized quick search for instant search suggestions (/api/search).
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function quickSearch(string $query, int $limit = 5): array
    {
        $clean = trim($query);
        if ($clean === '') {
            return ['books' => [], 'authors' => [], 'series' => [], 'collections' => [], 'genres' => [], 'tags' => []];
        }

        $limit = max(1, min(12, $limit));
        $like = '%' . BookRepository::escapeLike(mb_strtolower($clean, 'UTF-8')) . '%';

        // Matching books
        $bookStmt = $this->pdo->prepare(
            "SELECT b.id, b.title, b.cover_storage_key, s.name AS series_name
             FROM `books` b
             LEFT JOIN `series` s ON s.id = b.series_id
             WHERE LOWER(b.title) LIKE ? ESCAPE '!'
                OR LOWER(COALESCE(b.subtitle, '')) LIKE ? ESCAPE '!'
                OR LOWER(COALESCE(b.isbn, '')) LIKE ? ESCAPE '!'
                OR LOWER(COALESCE(s.name, '')) LIKE ? ESCAPE '!'
                OR EXISTS (
                    SELECT 1 FROM `book_authors` ba
                    INNER JOIN `authors` a ON a.id = ba.author_id
                    WHERE ba.book_id = b.id AND LOWER(a.name) LIKE ? ESCAPE '!'
                )
             ORDER BY CASE WHEN LOWER(b.title) LIKE ? ESCAPE '!' THEN 0 ELSE 1 END ASC, LOWER(b.title) ASC
             LIMIT {$limit}"
        );
        $bookStmt->execute([$like, $like, $like, $like, $like, $like]);
        $books = [];
        foreach ($bookStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $books[] = [
                'id' => (int) $r['id'],
                'title' => (string) $r['title'],
                'has_cover' => !empty($r['cover_storage_key']),
                'series_name' => $r['series_name'] !== null ? (string) $r['series_name'] : null,
                'url' => '/books/' . (int) $r['id'],
            ];
        }

        $authors = $this->quickSearchNamed('authors', $like, '/authors/', $limit);
        $series = $this->quickSearchNamed('series', $like, '/series/', $limit);
        $collections = $this->quickSearchNamed('collections', $like, '/collections/', $limit);
        $genres = $this->quickSearchNamed('genres', $like, '/library?genre=', $limit);
        $tags = $this->quickSearchNamed('tags', $like, '/library?tag=', $limit);

        return [
            'books' => $books,
            'authors' => $authors,
            'series' => $series,
            'collections' => $collections,
            'genres' => $genres,
            'tags' => $tags,
        ];
    }

    // =========================================================================
    // Internal Helpers
    // =========================================================================

    private function countTable(string $table): int
    {
        $allowed = ['collections', 'smart_shelves', 'series', 'authors', 'genres', 'tags'];
        if (!in_array($table, $allowed, true)) {
            return 0;
        }
        try {
            $stmt = $this->pdo->query("SELECT COUNT(*) FROM `{$table}`");
            return $stmt !== false ? (int) $stmt->fetchColumn() : 0;
        } catch (Throwable) {
            return 0;
        }
    }

    private function bookExists(int $bookId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM `books` WHERE id = ? LIMIT 1');
        $stmt->execute([$bookId]);
        return $stmt->fetchColumn() !== false;
    }

    private function nameExistsInTable(string $table, string $name, ?int $excludeId = null): bool
    {
        $allowed = ['collections', 'series', 'authors', 'genres', 'tags'];
        if (!in_array($table, $allowed, true)) {
            return false;
        }
        $lower = mb_strtolower($name, 'UTF-8');
        if ($excludeId !== null) {
            $stmt = $this->pdo->prepare("SELECT 1 FROM `{$table}` WHERE LOWER(name) = ? AND id != ? LIMIT 1");
            $stmt->execute([$lower, $excludeId]);
        } else {
            $stmt = $this->pdo->prepare("SELECT 1 FROM `{$table}` WHERE LOWER(name) = ? LIMIT 1");
            $stmt->execute([$lower]);
        }
        return $stmt->fetchColumn() !== false;
    }

    /**
     * @return list<array{id: int, name: string, book_count: int}>
     */
    private function listSimpleTaxonomy(string $table, string $joinTable, string $fkCol, ?string $search): array
    {
        $sql = "SELECT t.id, t.name, COUNT(jt.book_id) AS book_count
                FROM `{$table}` t
                LEFT JOIN `{$joinTable}` jt ON jt.`{$fkCol}` = t.id";
        $params = [];
        if ($search !== null && trim($search) !== '') {
            $like = '%' . BookRepository::escapeLike(mb_strtolower(trim($search), 'UTF-8')) . '%';
            $sql .= " WHERE LOWER(t.name) LIKE ? ESCAPE '!'";
            $params[] = $like;
        }
        $sql .= ' GROUP BY t.id, t.name ORDER BY LOWER(t.name) ASC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'book_count' => (int) $row['book_count'],
            ];
        }
        return $out;
    }

    /**
     * @return array{id: int, name: string, book_count: int}|null
     */
    private function findSimpleTaxonomyById(string $table, string $joinTable, string $fkCol, int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT t.id, t.name, COUNT(jt.book_id) AS book_count
             FROM `{$table}` t
             LEFT JOIN `{$joinTable}` jt ON jt.`{$fkCol}` = t.id
             WHERE t.id = ?
             GROUP BY t.id, t.name
             LIMIT 1"
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'book_count' => (int) $row['book_count'],
        ];
    }

    /**
     * @return array{ok: bool, error?: string}
     */
    private function renameSimpleTaxonomy(string $table, int $id, string $name, string $label): array
    {
        $check = $this->pdo->prepare("SELECT 1 FROM `{$table}` WHERE id = ? LIMIT 1");
        $check->execute([$id]);
        if ($check->fetchColumn() === false) {
            return ['ok' => false, 'error' => "{$label} not found."];
        }

        $cleanName = mb_substr(trim($name), 0, 120, 'UTF-8');
        if ($cleanName === '') {
            return ['ok' => false, 'error' => "{$label} name is required."];
        }

        if ($this->nameExistsInTable($table, $cleanName, $id)) {
            return ['ok' => false, 'error' => "Another {$label} already uses that name."];
        }

        $stmt = $this->pdo->prepare("UPDATE `{$table}` SET name = ? WHERE id = ?");
        $stmt->execute([$cleanName, $id]);
        return ['ok' => true];
    }

    private function deleteSimpleTaxonomy(string $table, string $joinTable, string $fkCol, int $id): bool
    {
        $check = $this->pdo->prepare("SELECT 1 FROM `{$table}` WHERE id = ? LIMIT 1");
        $check->execute([$id]);
        if ($check->fetchColumn() === false) {
            return false;
        }
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare("DELETE FROM `{$joinTable}` WHERE `{$fkCol}` = ?")->execute([$id]);
            $this->pdo->prepare("DELETE FROM `{$table}` WHERE id = ?")->execute([$id]);
            $this->pdo->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param list<int> $collectionIds
     * @return array<int, list<array{id: int, title: string, has_cover: bool}>>
     */
    private function loadCollectionCoverPreviews(array $collectionIds): array
    {
        if ($collectionIds === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($collectionIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT cb.collection_id, b.id, b.title, b.cover_storage_key
             FROM `collection_books` cb
             INNER JOIN `books` b ON b.id = cb.book_id
             WHERE cb.collection_id IN ({$ph})
             ORDER BY cb.added_at DESC, b.id DESC"
        );
        $stmt->execute($collectionIds);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cid = (int) $row['collection_id'];
            if (!isset($map[$cid])) {
                $map[$cid] = [];
            }
            if (count($map[$cid]) < 4) {
                $map[$cid][] = [
                    'id' => (int) $row['id'],
                    'title' => (string) $row['title'],
                    'has_cover' => !empty($row['cover_storage_key']),
                ];
            }
        }
        return $map;
    }

    /**
     * @param list<int> $authorIds
     * @return array<int, list<array{id: int, title: string, has_cover: bool}>>
     */
    private function loadAuthorCoverPreviews(array $authorIds): array
    {
        if ($authorIds === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($authorIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT ba.author_id, b.id, b.title, b.cover_storage_key, b.created_at
             FROM `book_authors` ba
             INNER JOIN `books` b ON b.id = ba.book_id
             WHERE ba.author_id IN ({$ph})
             ORDER BY b.created_at DESC, b.id DESC"
        );
        $stmt->execute($authorIds);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $aid = (int) $row['author_id'];
            if (!isset($map[$aid])) {
                $map[$aid] = [];
            }
            if (count($map[$aid]) < 3) {
                $map[$aid][] = [
                    'id' => (int) $row['id'],
                    'title' => (string) $row['title'],
                    'has_cover' => !empty($row['cover_storage_key']),
                ];
            }
        }
        return $map;
    }

    /**
     * @param list<int> $seriesIds
     * @return array<int, list<array{id: int, title: string, has_cover: bool}>>
     */
    private function loadSeriesCoverPreviews(array $seriesIds): array
    {
        if ($seriesIds === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($seriesIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT b.series_id, b.id, b.title, b.cover_storage_key
             FROM `books` b
             WHERE b.series_id IN ({$ph})
             ORDER BY CASE WHEN b.series_volume IS NULL THEN 1 ELSE 0 END ASC, b.series_volume ASC, b.id ASC"
        );
        $stmt->execute($seriesIds);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $sid = (int) $row['series_id'];
            if (!isset($map[$sid])) {
                $map[$sid] = [];
            }
            if (count($map[$sid]) < 4) {
                $map[$sid][] = [
                    'id' => (int) $row['id'],
                    'title' => (string) $row['title'],
                    'has_cover' => !empty($row['cover_storage_key']),
                ];
            }
        }
        return $map;
    }

    /**
     * @return list<array{id: int, name: string, url: string}>
     */
    private function quickSearchNamed(string $table, string $like, string $urlPrefix, int $limit): array
    {
        try {
            $stmt = $this->pdo->prepare(
                "SELECT id, name FROM `{$table}` WHERE LOWER(name) LIKE ? ESCAPE '!' ORDER BY LOWER(name) ASC LIMIT {$limit}"
            );
            $stmt->execute([$like]);
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $id = (int) $r['id'];
                $out[] = [
                    'id' => $id,
                    'name' => (string) $r['name'],
                    'url' => $urlPrefix . $id,
                ];
            }
            return $out;
        } catch (Throwable) {
            return [];
        }
    }
}
