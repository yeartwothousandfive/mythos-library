<?php

declare(strict_types=1);

namespace Mythos\Repositories;

use Mythos\Services\FileValidator;
use PDO;
use Throwable;

final class BookRepository
{
    /** @var array<string, string> */
    public const SORT_OPTIONS = [
        'date_added_desc' => 'Newest Added',
        'date_added_asc' => 'Oldest Added',
        'title_asc' => 'Title (A–Z)',
        'title_desc' => 'Title (Z–A)',
        'author_asc' => 'Author (A–Z)',
        'series_order' => 'Series & Volume',
        'recently_opened' => 'Recently Opened',
        'rating_desc' => 'Highest Rated',
    ];

    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public static function normalizeSort(?string $sort): string
    {
        if ($sort !== null && isset(self::SORT_OPTIONS[$sort])) {
            return $sort;
        }
        return 'date_added_desc';
    }

    /**
     * Lists all books with attached authors, series, primary format, and total file size.
     *
     * @return list<array<string, mixed>>
     */
    public function listBooks(string $sort = 'date_added_desc'): array
    {
        return $this->queryBooks([], $sort);
    }

    /**
     * Queries books with optional search, multi-facet filters, and sorting.
     * Uses positional SQL parameters for strict PDO native-prepare compatibility (MySQL/TiDB & SQLite).
     *
     * Supported filters:
     *  - q: string (multi-word search across title, subtitle, description, publisher, ISBN, series, authors, genres, tags, collections)
     *  - status: string (reading_status enum)
     *  - format: string (book_files.format enum)
     *  - favorite: bool
     *  - rating: int (1..5 minimum rating) or 'unrated'
     *  - author: int (author_id, matches author or translator)
     *  - series: int (series_id)
     *  - genre: int (genre_id)
     *  - tag: int (tag_id)
     *  - collection: int (collection_id)
     *  - language: string (exact case-insensitive match)
     *
     * @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    public function queryBooks(array $filters = [], string $sort = 'date_added_desc', ?int $limit = null, int $offset = 0): array
    {
        $sort = self::normalizeSort($sort);
        [$where, $params] = $this->buildFilterWhere($filters);
        $orderBy = self::orderByClause($sort);

        $sql = 'SELECT b.*, s.name AS series_name
                FROM `books` b
                LEFT JOIN `series` s ON s.id = b.series_id';
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= " ORDER BY {$orderBy}";

        if ($limit !== null) {
            $safeLimit = max(1, min(500, $limit));
            $safeOffset = max(0, $offset);
            $sql .= " LIMIT {$safeLimit} OFFSET {$safeOffset}";
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $books = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($books === []) {
            return [];
        }

        $bookIds = array_map(static fn (array $row): int => (int) $row['id'], $books);
        $placeholders = implode(',', array_fill(0, count($bookIds), '?'));

        // Batch-load authors (with IDs for clickable links)
        $authorsByBook = [];
        $authorItemsByBook = [];
        $authorStmt = $this->pdo->prepare(
            "SELECT ba.book_id, a.id, a.name, ba.role
             FROM `book_authors` ba
             INNER JOIN `authors` a ON a.id = ba.author_id
             WHERE ba.book_id IN ({$placeholders})
             ORDER BY ba.sort_order ASC, a.name ASC"
        );
        $authorStmt->execute($bookIds);
        foreach ($authorStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $bid = (int) $row['book_id'];
            if ($row['role'] === 'author') {
                $authorsByBook[$bid][] = (string) $row['name'];
                $authorItemsByBook[$bid][] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
            }
        }

        // Batch-load files summary
        $filesByBook = [];
        $fileStmt = $this->pdo->prepare(
            "SELECT id, book_id, format, file_size_bytes, is_primary
             FROM `book_files`
             WHERE book_id IN ({$placeholders})
             ORDER BY is_primary DESC, id ASC"
        );
        $fileStmt->execute($bookIds);
        foreach ($fileStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $bid = (int) $row['book_id'];
            $filesByBook[$bid][] = $row;
        }

        foreach ($books as &$book) {
            $bid = (int) $book['id'];
            $book['id'] = $bid;
            $book['series_id'] = $book['series_id'] !== null ? (int) $book['series_id'] : null;
            $book['is_favorite'] = (int) $book['is_favorite'] === 1;
            $book['personal_rating'] = $book['personal_rating'] !== null ? (int) $book['personal_rating'] : null;
            $book['series_volume'] = $book['series_volume'] !== null ? (float) $book['series_volume'] : null;
            $book['authors'] = $authorsByBook[$bid] ?? [];
            $book['author_items'] = $authorItemsByBook[$bid] ?? [];

            $files = $filesByBook[$bid] ?? [];
            $formats = [];
            $totalSize = 0;
            foreach ($files as $f) {
                $fmt = (string) $f['format'];
                if (!in_array($fmt, $formats, true)) {
                    $formats[] = $fmt;
                }
                $totalSize += (int) $f['file_size_bytes'];
            }
            $book['primary_format'] = $files !== [] ? (string) $files[0]['format'] : null;
            $book['formats'] = $formats;
            $book['file_count'] = count($files);
            $book['total_size_bytes'] = $totalSize;
        }
        unset($book);

        return $books;
    }

    /**
     * Counts books matching the given filters (for pagination without hydrating full rows).
     *
     * @param array<string, mixed> $filters
     */
    public function countQueryBooks(array $filters = []): int
    {
        [$where, $params] = $this->buildFilterWhere($filters);
        $sql = 'SELECT COUNT(*) FROM `books` b LEFT JOIN `series` s ON s.id = b.series_id';
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Lightweight summary for Smart Shelf cards: returns exact matching count + up to $previewLimit cover rows
     * without hydrating the full library in PHP memory.
     *
     * @param array<string, mixed> $filters
     * @return array{count: int, covers: list<array{id: int, title: string, has_cover: bool}>}
     */
    public function queryBookPreviewSummary(array $filters, string $sort = 'date_added_desc', int $previewLimit = 4): array
    {
        $count = $this->countQueryBooks($filters);
        if ($count === 0) {
            return ['count' => 0, 'covers' => []];
        }

        [$where, $params] = $this->buildFilterWhere($filters);
        $orderBy = self::orderByClause(self::normalizeSort($sort));
        $limit = max(1, min(12, $previewLimit));

        $sql = 'SELECT b.id, b.title, b.cover_storage_key
                FROM `books` b
                LEFT JOIN `series` s ON s.id = b.series_id';
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= " ORDER BY {$orderBy} LIMIT {$limit}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $covers = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $covers[] = [
                'id' => (int) $row['id'],
                'title' => (string) $row['title'],
                'has_cover' => !empty($row['cover_storage_key']),
            ];
        }

        return ['count' => $count, 'covers' => $covers];
    }

    /**
     * Lightweight single-query cover lookup (avoids 6-query findBookById on every bookshelf cover tile).
     */
    public function findCoverKeyById(int $id): ?string
    {
        $stmt = $this->pdo->prepare('SELECT cover_storage_key FROM `books` WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $val = $stmt->fetchColumn();
        if (!is_string($val) || trim($val) === '') {
            return null;
        }
        return trim($val);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{0: list<string>, 1: list<mixed>}
     */
    private function buildFilterWhere(array $filters): array
    {
        $where = [];
        $params = [];

        if (!empty($filters['q']) && is_string($filters['q'])) {
            $rawQuery = trim($filters['q']);
            if ($rawQuery !== '') {
                $tokens = preg_split('/\s+/u', $rawQuery, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $tokens = array_slice($tokens, 0, 6);
                foreach ($tokens as $token) {
                    $like = '%' . self::escapeLike(mb_strtolower($token, 'UTF-8')) . '%';
                    $where[] = "(
                        LOWER(COALESCE(b.title, '')) LIKE ? ESCAPE '!'
                        OR LOWER(COALESCE(b.subtitle, '')) LIKE ? ESCAPE '!'
                        OR LOWER(COALESCE(b.description, '')) LIKE ? ESCAPE '!'
                        OR LOWER(COALESCE(b.publisher, '')) LIKE ? ESCAPE '!'
                        OR LOWER(COALESCE(b.isbn, '')) LIKE ? ESCAPE '!'
                        OR LOWER(COALESCE(s.name, '')) LIKE ? ESCAPE '!'
                        OR EXISTS (
                            SELECT 1 FROM `book_authors` ba_q
                            INNER JOIN `authors` a_q ON a_q.id = ba_q.author_id
                            WHERE ba_q.book_id = b.id AND LOWER(a_q.name) LIKE ? ESCAPE '!'
                        )
                        OR EXISTS (
                            SELECT 1 FROM `book_genres` bg_q
                            INNER JOIN `genres` g_q ON g_q.id = bg_q.genre_id
                            WHERE bg_q.book_id = b.id AND LOWER(g_q.name) LIKE ? ESCAPE '!'
                        )
                        OR EXISTS (
                            SELECT 1 FROM `book_tags` bt_q
                            INNER JOIN `tags` t_q ON t_q.id = bt_q.tag_id
                            WHERE bt_q.book_id = b.id AND LOWER(t_q.name) LIKE ? ESCAPE '!'
                        )
                        OR EXISTS (
                            SELECT 1 FROM `collection_books` cb_q
                            INNER JOIN `collections` c_q ON c_q.id = cb_q.collection_id
                            WHERE cb_q.book_id = b.id AND LOWER(c_q.name) LIKE ? ESCAPE '!'
                        )
                    )";
                    for ($i = 0; $i < 10; $i++) {
                        $params[] = $like;
                    }
                }
            }
        }

        if (!empty($filters['status']) && is_string($filters['status']) && in_array($filters['status'], FileValidator::READING_STATUSES, true)) {
            $where[] = 'b.reading_status = ?';
            $params[] = $filters['status'];
        }

        if (!empty($filters['format']) && is_string($filters['format']) && isset(FileValidator::FORMAT_MIME_MAP[$filters['format']])) {
            $where[] = 'EXISTS (SELECT 1 FROM `book_files` bf_f WHERE bf_f.book_id = b.id AND bf_f.format = ?)';
            $params[] = $filters['format'];
        }

        if (!empty($filters['favorite'])) {
            $where[] = 'b.is_favorite = 1';
        }

        if (isset($filters['rating']) && $filters['rating'] !== '' && $filters['rating'] !== null) {
            if ($filters['rating'] === 'unrated') {
                $where[] = 'b.personal_rating IS NULL';
            } elseif (is_numeric($filters['rating'])) {
                $minRating = max(1, min(5, (int) $filters['rating']));
                $where[] = 'b.personal_rating >= ?';
                $params[] = $minRating;
            }
        }

        if (!empty($filters['author']) && is_numeric($filters['author'])) {
            $where[] = 'EXISTS (SELECT 1 FROM `book_authors` ba_f WHERE ba_f.book_id = b.id AND ba_f.author_id = ?)';
            $params[] = (int) $filters['author'];
        }

        if (!empty($filters['series']) && is_numeric($filters['series'])) {
            $where[] = 'b.series_id = ?';
            $params[] = (int) $filters['series'];
        }

        if (!empty($filters['genre']) && is_numeric($filters['genre'])) {
            $where[] = 'EXISTS (SELECT 1 FROM `book_genres` bg_f WHERE bg_f.book_id = b.id AND bg_f.genre_id = ?)';
            $params[] = (int) $filters['genre'];
        }

        if (!empty($filters['tag']) && is_numeric($filters['tag'])) {
            $where[] = 'EXISTS (SELECT 1 FROM `book_tags` bt_f WHERE bt_f.book_id = b.id AND bt_f.tag_id = ?)';
            $params[] = (int) $filters['tag'];
        }

        if (!empty($filters['collection']) && is_numeric($filters['collection'])) {
            $where[] = 'EXISTS (SELECT 1 FROM `collection_books` cb_f WHERE cb_f.book_id = b.id AND cb_f.collection_id = ?)';
            $params[] = (int) $filters['collection'];
        }

        if (!empty($filters['language']) && is_string($filters['language'])) {
            $lang = trim($filters['language']);
            if ($lang !== '') {
                $where[] = 'LOWER(COALESCE(b.language, \'\')) = ?';
                $params[] = mb_strtolower($lang, 'UTF-8');
            }
        }

        return [$where, $params];
    }

    private static function orderByClause(string $sort): string
    {
        return match ($sort) {
            'title_asc' => 'LOWER(b.title) ASC, b.id DESC',
            'title_desc' => 'LOWER(b.title) DESC, b.id DESC',
            'date_added_asc' => 'b.created_at ASC, b.id ASC',
            'author_asc' => "CASE WHEN (SELECT 1 FROM `book_authors` ba_s WHERE ba_s.book_id = b.id AND ba_s.role = 'author' LIMIT 1) IS NULL THEN 1 ELSE 0 END ASC,
                LOWER(COALESCE((SELECT COALESCE(NULLIF(a_s.sort_name, ''), a_s.name) FROM `book_authors` ba_s INNER JOIN `authors` a_s ON a_s.id = ba_s.author_id WHERE ba_s.book_id = b.id AND ba_s.role = 'author' ORDER BY ba_s.sort_order ASC, a_s.name ASC LIMIT 1), '')) ASC,
                LOWER(b.title) ASC, b.id DESC",
            'series_order' => "CASE WHEN b.series_id IS NULL THEN 1 ELSE 0 END ASC,
                LOWER(COALESCE(s.name, '')) ASC,
                CASE WHEN b.series_volume IS NULL THEN 1 ELSE 0 END ASC,
                b.series_volume ASC,
                LOWER(b.title) ASC, b.id DESC",
            'recently_opened' => 'CASE WHEN b.last_opened_at IS NULL THEN 1 ELSE 0 END ASC, b.last_opened_at DESC, b.created_at DESC, b.id DESC',
            'rating_desc' => 'CASE WHEN b.personal_rating IS NULL THEN 1 ELSE 0 END ASC, b.personal_rating DESC, LOWER(b.title) ASC, b.id DESC',
            default => 'b.created_at DESC, b.id DESC',
        };
    }

    /**
     * Fetches complete details for a single book including authors, translators, genres, tags, and files.
     *
     * @return array<string, mixed>|null
     */
    public function findBookById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT b.*, s.name AS series_name
             FROM `books` b
             LEFT JOIN `series` s ON s.id = b.series_id
             WHERE b.id = :id
             LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $book = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($book)) {
            return null;
        }

        $book['id'] = (int) $book['id'];
        $book['series_id'] = $book['series_id'] !== null ? (int) $book['series_id'] : null;
        $book['is_favorite'] = (int) $book['is_favorite'] === 1;
        $book['personal_rating'] = $book['personal_rating'] !== null ? (int) $book['personal_rating'] : null;
        $book['series_volume'] = $book['series_volume'] !== null ? (float) $book['series_volume'] : null;

        // Authors & translators
        $authorStmt = $this->pdo->prepare(
            'SELECT a.id, a.name, ba.role
             FROM `book_authors` ba
             INNER JOIN `authors` a ON a.id = ba.author_id
             WHERE ba.book_id = :book_id
             ORDER BY ba.sort_order ASC, a.name ASC'
        );
        $authorStmt->execute([':book_id' => $id]);
        $authors = [];
        $authorItems = [];
        $translators = [];
        $translatorItems = [];
        foreach ($authorStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $item = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
            if ($row['role'] === 'translator') {
                $translators[] = $item['name'];
                $translatorItems[] = $item;
            } else {
                $authors[] = $item['name'];
                $authorItems[] = $item;
            }
        }
        $book['authors'] = $authors;
        $book['author_items'] = $authorItems;
        $book['translators'] = $translators;
        $book['translator_items'] = $translatorItems;

        // Genres
        $genreStmt = $this->pdo->prepare(
            'SELECT g.id, g.name
             FROM `book_genres` bg
             INNER JOIN `genres` g ON g.id = bg.genre_id
             WHERE bg.book_id = :book_id
             ORDER BY g.name ASC'
        );
        $genreStmt->execute([':book_id' => $id]);
        $genreRows = $genreStmt->fetchAll(PDO::FETCH_ASSOC);
        $book['genres'] = array_map(static fn (array $r): string => (string) $r['name'], $genreRows);
        $book['genre_items'] = array_map(
            static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name']],
            $genreRows
        );

        // Tags
        $tagStmt = $this->pdo->prepare(
            'SELECT t.id, t.name
             FROM `book_tags` bt
             INNER JOIN `tags` t ON t.id = bt.tag_id
             WHERE bt.book_id = :book_id
             ORDER BY t.name ASC'
        );
        $tagStmt->execute([':book_id' => $id]);
        $tagRows = $tagStmt->fetchAll(PDO::FETCH_ASSOC);
        $book['tags'] = array_map(static fn (array $r): string => (string) $r['name'], $tagRows);
        $book['tag_items'] = array_map(
            static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name']],
            $tagRows
        );

        // Collections
        $collections = [];
        try {
            $colStmt = $this->pdo->prepare(
                'SELECT c.id, c.name
                 FROM `collection_books` cb
                 INNER JOIN `collections` c ON c.id = cb.collection_id
                 WHERE cb.book_id = :book_id
                 ORDER BY c.name ASC'
            );
            $colStmt->execute([':book_id' => $id]);
            foreach ($colStmt->fetchAll(PDO::FETCH_ASSOC) as $cRow) {
                $collections[] = ['id' => (int) $cRow['id'], 'name' => (string) $cRow['name']];
            }
        } catch (Throwable) {
            // Tolerate pre-collection SQLite fixtures gracefully
        }
        $book['collections'] = $collections;

        // Attached files
        $fileStmt = $this->pdo->prepare(
            'SELECT *
             FROM `book_files`
             WHERE book_id = :book_id
             ORDER BY is_primary DESC, id ASC'
        );
        $fileStmt->execute([':book_id' => $id]);
        $files = $fileStmt->fetchAll(PDO::FETCH_ASSOC);
        $totalBytes = 0;
        foreach ($files as &$f) {
            $f['id'] = (int) $f['id'];
            $f['book_id'] = (int) $f['book_id'];
            $f['file_size_bytes'] = (int) $f['file_size_bytes'];
            $f['is_primary'] = (int) $f['is_primary'] === 1;
            $totalBytes += $f['file_size_bytes'];
        }
        unset($f);

        $book['files'] = $files;
        $book['total_size_bytes'] = $totalBytes;

        return $book;
    }

    /**
     * Batch-loads full book details for a list of book IDs in a constant number of queries
     * (eliminates 6N N+1 queries during Mobile API /api/v1/sync).
     *
     * @param list<int> $ids
     * @return array<int, array<string, mixed>> Keyed by book ID
     */
    public function findBooksByIds(array $ids): array
    {
        $cleanIds = [];
        foreach ($ids as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $cleanIds[$intId] = $intId;
            }
        }
        $idList = array_values($cleanIds);
        if ($idList === []) {
            return [];
        }

        $result = [];
        foreach (array_chunk($idList, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));

            $stmt = $this->pdo->prepare(
                "SELECT b.*, s.name AS series_name
                 FROM `books` b
                 LEFT JOIN `series` s ON s.id = b.series_id
                 WHERE b.id IN ({$ph})"
            );
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $book) {
                $bid = (int) $book['id'];
                $book['id'] = $bid;
                $book['series_id'] = $book['series_id'] !== null ? (int) $book['series_id'] : null;
                $book['is_favorite'] = (int) $book['is_favorite'] === 1;
                $book['personal_rating'] = $book['personal_rating'] !== null ? (int) $book['personal_rating'] : null;
                $book['series_volume'] = $book['series_volume'] !== null ? (float) $book['series_volume'] : null;
                $book['authors'] = [];
                $book['author_items'] = [];
                $book['translators'] = [];
                $book['translator_items'] = [];
                $book['genres'] = [];
                $book['genre_items'] = [];
                $book['tags'] = [];
                $book['tag_items'] = [];
                $book['collections'] = [];
                $book['files'] = [];
                $book['total_size_bytes'] = 0;
                $result[$bid] = $book;
            }

            $authorStmt = $this->pdo->prepare(
                "SELECT ba.book_id, a.id, a.name, ba.role
                 FROM `book_authors` ba
                 INNER JOIN `authors` a ON a.id = ba.author_id
                 WHERE ba.book_id IN ({$ph})
                 ORDER BY ba.book_id ASC, ba.sort_order ASC, a.name ASC"
            );
            $authorStmt->execute($chunk);
            foreach ($authorStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $bid = (int) $row['book_id'];
                if (!isset($result[$bid])) {
                    continue;
                }
                $item = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
                if ($row['role'] === 'translator') {
                    $result[$bid]['translators'][] = $item['name'];
                    $result[$bid]['translator_items'][] = $item;
                } else {
                    $result[$bid]['authors'][] = $item['name'];
                    $result[$bid]['author_items'][] = $item;
                }
            }

            $genreStmt = $this->pdo->prepare(
                "SELECT bg.book_id, g.id, g.name
                 FROM `book_genres` bg
                 INNER JOIN `genres` g ON g.id = bg.genre_id
                 WHERE bg.book_id IN ({$ph})
                 ORDER BY bg.book_id ASC, g.name ASC"
            );
            $genreStmt->execute($chunk);
            foreach ($genreStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $bid = (int) $row['book_id'];
                if (!isset($result[$bid])) {
                    continue;
                }
                $result[$bid]['genres'][] = (string) $row['name'];
                $result[$bid]['genre_items'][] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
            }

            $tagStmt = $this->pdo->prepare(
                "SELECT bt.book_id, t.id, t.name
                 FROM `book_tags` bt
                 INNER JOIN `tags` t ON t.id = bt.tag_id
                 WHERE bt.book_id IN ({$ph})
                 ORDER BY bt.book_id ASC, t.name ASC"
            );
            $tagStmt->execute($chunk);
            foreach ($tagStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $bid = (int) $row['book_id'];
                if (!isset($result[$bid])) {
                    continue;
                }
                $result[$bid]['tags'][] = (string) $row['name'];
                $result[$bid]['tag_items'][] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
            }

            try {
                $colStmt = $this->pdo->prepare(
                    "SELECT cb.book_id, c.id, c.name
                     FROM `collection_books` cb
                     INNER JOIN `collections` c ON c.id = cb.collection_id
                     WHERE cb.book_id IN ({$ph})
                     ORDER BY cb.book_id ASC, c.name ASC"
                );
                $colStmt->execute($chunk);
                foreach ($colStmt->fetchAll(PDO::FETCH_ASSOC) as $cRow) {
                    $bid = (int) $cRow['book_id'];
                    if (!isset($result[$bid])) {
                        continue;
                    }
                    $result[$bid]['collections'][] = ['id' => (int) $cRow['id'], 'name' => (string) $cRow['name']];
                }
            } catch (Throwable) {
                // Tolerate pre-collection SQLite fixtures gracefully
            }

            $fileStmt = $this->pdo->prepare(
                "SELECT *
                 FROM `book_files`
                 WHERE book_id IN ({$ph})
                 ORDER BY book_id ASC, is_primary DESC, id ASC"
            );
            $fileStmt->execute($chunk);
            foreach ($fileStmt->fetchAll(PDO::FETCH_ASSOC) as $f) {
                $bid = (int) $f['book_id'];
                if (!isset($result[$bid])) {
                    continue;
                }
                $f['id'] = (int) $f['id'];
                $f['book_id'] = $bid;
                $f['file_size_bytes'] = (int) $f['file_size_bytes'];
                $f['is_primary'] = (int) $f['is_primary'] === 1;
                $result[$bid]['files'][] = $f;
                $result[$bid]['total_size_bytes'] += $f['file_size_bytes'];
            }
        }

        return $result;
    }

    public function hasFileWithStorageKey(string $storageKey): bool
    {
        if ($storageKey === '') {
            return false;
        }
        $stmt = $this->pdo->prepare('SELECT 1 FROM `book_files` WHERE storage_key = :key LIMIT 1');
        $stmt->execute([':key' => $storageKey]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Creates a new book along with its primary file, optional series, authors, and genres.
     *
     * @param array<string, mixed> $bookData
     * @param array<string, mixed> $fileData
     */
    public function createBookWithFile(array $bookData, array $fileData): int
    {
        $this->pdo->beginTransaction();
        try {
            $seriesId = null;
            if (!empty($bookData['series_name'])) {
                $seriesId = $this->findOrCreateNamed('series', (string) $bookData['series_name']);
            }

            $status = FileValidator::normalizeReadingStatus((string) ($bookData['reading_status'] ?? 'not_started'));
            $now = gmdate('Y-m-d H:i:s');
            $startedAt = in_array($status, ['reading', 'finished', 'paused'], true) ? $now : null;
            $finishedAt = $status === 'finished' ? $now : null;
            $isFavorite = !empty($bookData['is_favorite']) ? 1 : 0;
            $favoritedAt = $isFavorite === 1 ? $now : null;

            $stmt = $this->pdo->prepare(
                'INSERT INTO `books` (
                    title, subtitle, series_id, series_volume, description, publisher,
                    publication_date, language, isbn, cover_storage_key, personal_rating,
                    reading_status, is_favorite, favorited_at, started_at, finished_at, created_at, updated_at
                 ) VALUES (
                    :title, :subtitle, :series_id, :series_volume, :description, :publisher,
                    :publication_date, :language, :isbn, :cover_storage_key, :personal_rating,
                    :reading_status, :is_favorite, :favorited_at, :started_at, :finished_at, :created_at, :updated_at
                 )'
            );
            $stmt->execute([
                ':title' => (string) $bookData['title'],
                ':subtitle' => $bookData['subtitle'] ?? null,
                ':series_id' => $seriesId,
                ':series_volume' => $bookData['series_volume'] ?? null,
                ':description' => $bookData['description'] ?? null,
                ':publisher' => $bookData['publisher'] ?? null,
                ':publication_date' => $bookData['publication_date'] ?? null,
                ':language' => $bookData['language'] ?? null,
                ':isbn' => $bookData['isbn'] ?? null,
                ':cover_storage_key' => $bookData['cover_storage_key'] ?? null,
                ':personal_rating' => $bookData['personal_rating'] ?? null,
                ':reading_status' => $status,
                ':is_favorite' => $isFavorite,
                ':favorited_at' => $favoritedAt,
                ':started_at' => $startedAt,
                ':finished_at' => $finishedAt,
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);

            $bookId = (int) $this->pdo->lastInsertId();

            // Insert primary file
            $fileStmt = $this->pdo->prepare(
                'INSERT INTO `book_files` (
                    book_id, format, storage_key, original_filename, mime_type,
                    file_size_bytes, sha256_checksum, is_primary, uploaded_at
                 ) VALUES (
                    :book_id, :format, :storage_key, :original_filename, :mime_type,
                    :file_size_bytes, :sha256_checksum, 1, :uploaded_at
                 )'
            );
            $fileStmt->execute([
                ':book_id' => $bookId,
                ':format' => (string) $fileData['format'],
                ':storage_key' => (string) $fileData['storage_key'],
                ':original_filename' => (string) $fileData['original_filename'],
                ':mime_type' => (string) $fileData['mime_type'],
                ':file_size_bytes' => (int) $fileData['file_size_bytes'],
                ':sha256_checksum' => (string) $fileData['sha256_checksum'],
                ':uploaded_at' => $now,
            ]);

            $this->syncBookAuthors($bookId, $bookData['authors'] ?? [], $bookData['translators'] ?? []);
            $this->syncBookGenres($bookId, $bookData['genres'] ?? []);
            $this->syncBookTags($bookId, $bookData['tags'] ?? []);

            $this->pdo->commit();
            return $bookId;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Attaches an additional file format to an existing book.
     *
     * @param array<string, mixed> $fileData
     */
    public function attachFileToBook(int $bookId, array $fileData, bool $makePrimary = false): int
    {
        $this->pdo->beginTransaction();
        try {
            $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM `book_files` WHERE book_id = :book_id');
            $countStmt->execute([':book_id' => $bookId]);
            $existingCount = (int) $countStmt->fetchColumn();

            $isPrimary = ($existingCount === 0 || $makePrimary) ? 1 : 0;
            if ($isPrimary === 1 && $existingCount > 0) {
                $resetStmt = $this->pdo->prepare('UPDATE `book_files` SET is_primary = 0 WHERE book_id = :book_id');
                $resetStmt->execute([':book_id' => $bookId]);
            }

            $now = gmdate('Y-m-d H:i:s');
            $stmt = $this->pdo->prepare(
                'INSERT INTO `book_files` (
                    book_id, format, storage_key, original_filename, mime_type,
                    file_size_bytes, sha256_checksum, is_primary, uploaded_at
                 ) VALUES (
                    :book_id, :format, :storage_key, :original_filename, :mime_type,
                    :file_size_bytes, :sha256_checksum, :is_primary, :uploaded_at
                 )'
            );
            $stmt->execute([
                ':book_id' => $bookId,
                ':format' => (string) $fileData['format'],
                ':storage_key' => (string) $fileData['storage_key'],
                ':original_filename' => (string) $fileData['original_filename'],
                ':mime_type' => (string) $fileData['mime_type'],
                ':file_size_bytes' => (int) $fileData['file_size_bytes'],
                ':sha256_checksum' => (string) $fileData['sha256_checksum'],
                ':is_primary' => $isPrimary,
                ':uploaded_at' => $now,
            ]);

            $fileId = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare('UPDATE `books` SET updated_at = :now WHERE id = :id')
                ->execute([':now' => $now, ':id' => $bookId]);

            $this->pdo->commit();
            return $fileId;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Updates book metadata, relations, optional cover key, and optional collection memberships
     * inside a single atomic transaction.
     *
     * @param array<string, mixed> $bookData
     * @param list<int>|null $collectionIds When non-null, replaces collection_books atomically in the same transaction
     */
    public function updateBook(int $id, array $bookData, ?array $collectionIds = null): bool
    {
        $existing = $this->findBookById($id);
        if ($existing === null) {
            return false;
        }

        $this->pdo->beginTransaction();
        try {
            $seriesId = null;
            if (!empty($bookData['series_name'])) {
                $seriesId = $this->findOrCreateNamed('series', (string) $bookData['series_name']);
            }

            $status = FileValidator::normalizeReadingStatus((string) ($bookData['reading_status'] ?? $existing['reading_status']));
            $now = gmdate('Y-m-d H:i:s');

            $startedAt = $existing['started_at'];
            $finishedAt = $existing['finished_at'];
            if (in_array($status, ['reading', 'paused', 'finished'], true) && $startedAt === null) {
                $startedAt = $now;
            }
            if ($status === 'finished' && $finishedAt === null) {
                $finishedAt = $now;
            } elseif ($status !== 'finished') {
                $finishedAt = null;
            }

            $isFavorite = !empty($bookData['is_favorite']) ? 1 : 0;
            $favoritedAt = $existing['favorited_at'];
            if ($isFavorite === 1 && $favoritedAt === null) {
                $favoritedAt = $now;
            } elseif ($isFavorite === 0) {
                $favoritedAt = null;
            }

            $coverKey = array_key_exists('cover_storage_key', $bookData)
                ? $bookData['cover_storage_key']
                : $existing['cover_storage_key'];

            $stmt = $this->pdo->prepare(
                'UPDATE `books`
                 SET title = :title,
                     subtitle = :subtitle,
                     series_id = :series_id,
                     series_volume = :series_volume,
                     description = :description,
                     publisher = :publisher,
                     publication_date = :publication_date,
                     language = :language,
                     isbn = :isbn,
                     cover_storage_key = :cover_storage_key,
                     personal_rating = :personal_rating,
                     reading_status = :reading_status,
                     is_favorite = :is_favorite,
                     favorited_at = :favorited_at,
                     started_at = :started_at,
                     finished_at = :finished_at,
                     updated_at = :updated_at
                 WHERE id = :id'
            );
            $stmt->execute([
                ':title' => (string) $bookData['title'],
                ':subtitle' => $bookData['subtitle'] ?? null,
                ':series_id' => $seriesId,
                ':series_volume' => $bookData['series_volume'] ?? null,
                ':description' => $bookData['description'] ?? null,
                ':publisher' => $bookData['publisher'] ?? null,
                ':publication_date' => $bookData['publication_date'] ?? null,
                ':language' => $bookData['language'] ?? null,
                ':isbn' => $bookData['isbn'] ?? null,
                ':cover_storage_key' => $coverKey,
                ':personal_rating' => $bookData['personal_rating'] ?? null,
                ':reading_status' => $status,
                ':is_favorite' => $isFavorite,
                ':favorited_at' => $favoritedAt,
                ':started_at' => $startedAt,
                ':finished_at' => $finishedAt,
                ':updated_at' => $now,
                ':id' => $id,
            ]);

            $this->syncBookAuthors($id, $bookData['authors'] ?? [], $bookData['translators'] ?? []);
            $this->syncBookGenres($id, $bookData['genres'] ?? []);
            $this->syncBookTags($id, $bookData['tags'] ?? []);

            if ($collectionIds !== null) {
                $this->pdo->prepare('DELETE FROM `collection_books` WHERE book_id = :book_id')
                    ->execute([':book_id' => $id]);
                $cleanIds = self::normalizeIdList($collectionIds);
                if ($cleanIds !== []) {
                    $ph = implode(',', array_fill(0, count($cleanIds), '?'));
                    $validStmt = $this->pdo->prepare("SELECT id FROM `collections` WHERE id IN ({$ph})");
                    $validStmt->execute($cleanIds);
                    $validColIds = array_map(static fn (mixed $v): int => (int) $v, $validStmt->fetchAll(PDO::FETCH_COLUMN));
                    $insCol = $this->pdo->prepare(
                        'INSERT INTO `collection_books` (collection_id, book_id, added_at) VALUES (:cid, :bid, :now)'
                    );
                    foreach ($validColIds as $cid) {
                        $insCol->execute([':cid' => $cid, ':bid' => $id, ':now' => $now]);
                    }
                }
            }

            $this->pdo->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function updateCoverKey(int $id, ?string $coverKey): void
    {
        $stmt = $this->pdo->prepare('UPDATE `books` SET cover_storage_key = :key, updated_at = :now WHERE id = :id');
        $stmt->execute([
            ':key' => $coverKey,
            ':now' => gmdate('Y-m-d H:i:s'),
            ':id' => $id,
        ]);
    }

    public function toggleFavorite(int $id): ?bool
    {
        $stmt = $this->pdo->prepare('SELECT is_favorite FROM `books` WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $current = $stmt->fetchColumn();
        if ($current === false) {
            return null;
        }

        $next = ((int) $current === 1) ? 0 : 1;
        $now = gmdate('Y-m-d H:i:s');
        $upd = $this->pdo->prepare(
            'UPDATE `books` SET is_favorite = :fav, favorited_at = :fav_at, updated_at = :now WHERE id = :id'
        );
        $upd->execute([
            ':fav' => $next,
            ':fav_at' => $next === 1 ? $now : null,
            ':now' => $now,
            ':id' => $id,
        ]);

        return $next === 1;
    }

    public function updateReadingStatus(int $id, string $status): bool
    {
        $stmt = $this->pdo->prepare('SELECT started_at, finished_at FROM `books` WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return false;
        }

        $status = FileValidator::normalizeReadingStatus($status);
        $now = gmdate('Y-m-d H:i:s');
        $startedAt = $row['started_at'];
        $finishedAt = $row['finished_at'];

        if (in_array($status, ['reading', 'paused', 'finished'], true) && $startedAt === null) {
            $startedAt = $now;
        }
        if ($status === 'finished' && $finishedAt === null) {
            $finishedAt = $now;
        } elseif ($status !== 'finished') {
            $finishedAt = null;
        }

        $upd = $this->pdo->prepare(
            'UPDATE `books`
             SET reading_status = :status, started_at = :started_at, finished_at = :finished_at, updated_at = :now
             WHERE id = :id'
        );
        $upd->execute([
            ':status' => $status,
            ':started_at' => $startedAt,
            ':finished_at' => $finishedAt,
            ':now' => $now,
            ':id' => $id,
        ]);

        return true;
    }

    public function updatePersonalRating(int $id, ?int $rating): bool
    {
        $stmt = $this->pdo->prepare('SELECT id FROM `books` WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        if ($stmt->fetchColumn() === false) {
            return false;
        }

        $normalized = ($rating !== null && $rating >= 1 && $rating <= 5) ? $rating : null;
        $upd = $this->pdo->prepare(
            'UPDATE `books`
             SET personal_rating = :rating, updated_at = :now
             WHERE id = :id'
        );
        $upd->execute([
            ':rating' => $normalized,
            ':now' => gmdate('Y-m-d H:i:s'),
            ':id' => $id,
        ]);

        return true;
    }

    public function setPrimaryFile(int $bookId, int $fileId): bool
    {
        $file = $this->findFileById($bookId, $fileId);
        if ($file === null) {
            return false;
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('UPDATE `book_files` SET is_primary = 0 WHERE book_id = :book_id')
                ->execute([':book_id' => $bookId]);
            $this->pdo->prepare('UPDATE `book_files` SET is_primary = 1 WHERE id = :id AND book_id = :book_id')
                ->execute([':id' => $fileId, ':book_id' => $bookId]);
            $this->pdo->prepare('UPDATE `books` SET updated_at = :now WHERE id = :book_id')
                ->execute([':now' => gmdate('Y-m-d H:i:s'), ':book_id' => $bookId]);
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
     * Deletes a single attached file record and promotes another file to primary if needed.
     *
     * @return array<string, mixed>|null Deleted file row (for R2 cleanup)
     */
    public function deleteFile(int $bookId, int $fileId): ?array
    {
        $file = $this->findFileById($bookId, $fileId);
        if ($file === null) {
            return null;
        }

        $this->pdo->beginTransaction();
        try {
            // Clear optional book_file_id references so annotations/history never point at deleted files
            foreach (['reading_progress', 'bookmarks', 'notes', 'highlights', 'reading_history'] as $refTable) {
                try {
                    $this->pdo->prepare("UPDATE `{$refTable}` SET book_file_id = NULL WHERE book_file_id = :fid")
                        ->execute([':fid' => $fileId]);
                } catch (\PDOException $refEx) {
                    $msg = strtolower($refEx->getMessage());
                    if ((string) $refEx->getCode() !== '42S02' && !str_contains($msg, 'no such table') && !str_contains($msg, 'unknown column')) {
                        throw $refEx;
                    }
                }
            }

            $this->pdo->prepare('DELETE FROM `book_files` WHERE id = :id AND book_id = :book_id')
                ->execute([':id' => $fileId, ':book_id' => $bookId]);

            if ((int) $file['is_primary'] === 1) {
                $nextStmt = $this->pdo->prepare(
                    'SELECT id FROM `book_files` WHERE book_id = :book_id ORDER BY id ASC LIMIT 1'
                );
                $nextStmt->execute([':book_id' => $bookId]);
                $nextId = $nextStmt->fetchColumn();
                if ($nextId !== false) {
                    $this->pdo->prepare('UPDATE `book_files` SET is_primary = 1 WHERE id = :id')
                        ->execute([':id' => (int) $nextId]);
                }
            }

            $this->pdo->prepare('UPDATE `books` SET updated_at = :now WHERE id = :book_id')
                ->execute([':now' => gmdate('Y-m-d H:i:s'), ':book_id' => $bookId]);

            $this->pdo->commit();
            return $file;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Deletes a book and its related rows, returning the removed storage keys for R2 cleanup.
     *
     * @return array{title: string, cover_storage_key: ?string, file_keys: list<string>}|null
     */
    public function deleteBook(int $id): ?array
    {
        $book = $this->findBookById($id);
        if ($book === null) {
            return null;
        }

        $fileKeys = [];
        foreach ($book['files'] as $f) {
            if (!empty($f['storage_key'])) {
                $fileKeys[] = (string) $f['storage_key'];
            }
        }

        $this->pdo->beginTransaction();
        try {
            // Explicit child cleanup across all 10 child tables ensures zero orphans even on SQLite without FK cascades
            $childTables = [
                'book_files', 'book_authors', 'book_genres', 'book_tags', 'collection_books',
                'reading_progress', 'bookmarks', 'notes', 'highlights', 'reading_history',
            ];
            foreach ($childTables as $childTable) {
                try {
                    $this->pdo->prepare("DELETE FROM `{$childTable}` WHERE book_id = :id")
                        ->execute([':id' => $id]);
                } catch (\PDOException $childEx) {
                    $msg = strtolower($childEx->getMessage());
                    if ((string) $childEx->getCode() !== '42S02' && !str_contains($msg, 'no such table') && !str_contains($msg, "doesn't exist")) {
                        throw $childEx;
                    }
                }
            }
            $this->pdo->prepare('DELETE FROM `books` WHERE id = :id')
                ->execute([':id' => $id]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return [
            'title' => (string) $book['title'],
            'cover_storage_key' => $book['cover_storage_key'] !== null ? (string) $book['cover_storage_key'] : null,
            'file_keys' => $fileKeys,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findFileById(int $bookId, int $fileId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM `book_files` WHERE id = :id AND book_id = :book_id LIMIT 1'
        );
        $stmt->execute([':id' => $fileId, ':book_id' => $bookId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * @return array{book_id: int, title: string, format: string}|null
     */
    public function findDuplicateByChecksum(string $sha256): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT bf.book_id, b.title, bf.format
             FROM `book_files` bf
             INNER JOIN `books` b ON b.id = bf.book_id
             WHERE bf.sha256_checksum = :sha
             LIMIT 1'
        );
        $stmt->execute([':sha' => strtolower($sha256)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        return [
            'book_id' => (int) $row['book_id'],
            'title' => (string) $row['title'],
            'format' => (string) $row['format'],
        ];
    }

    public function totalStorageUsedBytes(): int
    {
        $stmt = $this->pdo->query('SELECT COALESCE(SUM(file_size_bytes), 0) FROM `book_files`');
        return $stmt !== false ? (int) $stmt->fetchColumn() : 0;
    }

    public function countBooks(): int
    {
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM `books`');
        return $stmt !== false ? (int) $stmt->fetchColumn() : 0;
    }

    /**
     * Bulk-updates reading status for multiple books (preserves started_at / finished_at semantics).
     *
     * @param list<int> $bookIds
     */
    public function bulkUpdateStatus(array $bookIds, string $status): int
    {
        $ids = self::normalizeIdList($bookIds);
        if ($ids === []) {
            return 0;
        }
        $normalized = FileValidator::normalizeReadingStatus($status);
        $now = gmdate('Y-m-d H:i:s');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $this->pdo->beginTransaction();
        try {
            if ($normalized === 'finished') {
                $sql = "UPDATE `books`
                        SET reading_status = ?,
                            started_at = COALESCE(started_at, ?),
                            finished_at = COALESCE(finished_at, ?),
                            updated_at = ?
                        WHERE id IN ({$placeholders})";
                $params = [$normalized, $now, $now, $now, ...$ids];
            } elseif (in_array($normalized, ['reading', 'paused'], true)) {
                $sql = "UPDATE `books`
                        SET reading_status = ?,
                            started_at = COALESCE(started_at, ?),
                            finished_at = NULL,
                            updated_at = ?
                        WHERE id IN ({$placeholders})";
                $params = [$normalized, $now, $now, ...$ids];
            } else {
                $sql = "UPDATE `books`
                        SET reading_status = ?,
                            finished_at = NULL,
                            updated_at = ?
                        WHERE id IN ({$placeholders})";
                $params = [$normalized, $now, ...$ids];
            }

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $affected = $stmt->rowCount();
            $this->pdo->commit();
            return $affected;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Bulk-sets or clears favorite status on multiple books.
     *
     * @param list<int> $bookIds
     */
    public function bulkSetFavorite(array $bookIds, bool $favorite): int
    {
        $ids = self::normalizeIdList($bookIds);
        if ($ids === []) {
            return 0;
        }
        $now = gmdate('Y-m-d H:i:s');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "UPDATE `books`
             SET is_favorite = ?, favorited_at = ?, updated_at = ?
             WHERE id IN ({$placeholders})"
        );
        $params = [$favorite ? 1 : 0, $favorite ? $now : null, $now, ...$ids];
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    /**
     * Bulk-assigns (or clears when empty) a series on multiple books.
     *
     * @param list<int> $bookIds
     */
    public function bulkSetSeries(array $bookIds, ?string $seriesName): int
    {
        $ids = self::normalizeIdList($bookIds);
        if ($ids === []) {
            return 0;
        }
        $cleanName = $seriesName !== null ? mb_substr(trim($seriesName), 0, 255, 'UTF-8') : '';
        $seriesId = $cleanName !== '' ? $this->findOrCreateNamed('series', $cleanName) : null;
        $now = gmdate('Y-m-d H:i:s');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        if ($seriesId === null) {
            // Clearing a series also clears orphaned volume numbers
            $stmt = $this->pdo->prepare(
                "UPDATE `books`
                 SET series_id = NULL, series_volume = NULL, updated_at = ?
                 WHERE id IN ({$placeholders})"
            );
            $stmt->execute([$now, ...$ids]);
        } else {
            $stmt = $this->pdo->prepare(
                "UPDATE `books`
                 SET series_id = ?, updated_at = ?
                 WHERE id IN ({$placeholders})"
            );
            $stmt->execute([$seriesId, $now, ...$ids]);
        }
        return $stmt->rowCount();
    }

    /**
     * Bulk-adds tags to multiple books (idempotent, never removes existing tags).
     *
     * @param list<int> $bookIds
     * @param list<string> $tagNames
     */
    public function bulkAddTags(array $bookIds, array $tagNames): int
    {
        return $this->bulkAttachNamedRelation($bookIds, $tagNames, 'tags', 'book_tags', 'tag_id');
    }

    /**
     * Bulk-adds genres to multiple books (idempotent, never removes existing genres).
     *
     * @param list<int> $bookIds
     * @param list<string> $genreNames
     */
    public function bulkAddGenres(array $bookIds, array $genreNames): int
    {
        return $this->bulkAttachNamedRelation($bookIds, $genreNames, 'genres', 'book_genres', 'genre_id');
    }

    /**
     * @param list<int> $bookIds
     * @param list<string> $names
     */
    private function bulkAttachNamedRelation(
        array $bookIds,
        array $names,
        string $entityTable,
        string $pivotTable,
        string $fkColumn
    ): int {
        $ids = self::normalizeIdList($bookIds);
        if ($ids === []) {
            return 0;
        }

        $entityIds = [];
        $seen = [];
        foreach ($names as $raw) {
            $clean = mb_substr(trim($raw), 0, 120, 'UTF-8');
            if ($clean === '' || isset($seen[mb_strtolower($clean, 'UTF-8')])) {
                continue;
            }
            $seen[mb_strtolower($clean, 'UTF-8')] = true;
            $entityIds[] = $this->findOrCreateNamed($entityTable, $clean);
        }
        if ($entityIds === []) {
            return 0;
        }

        // Verify existing book IDs
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $checkBooks = $this->pdo->prepare("SELECT id FROM `books` WHERE id IN ({$placeholders})");
        $checkBooks->execute($ids);
        $validBookIds = array_map(static fn (mixed $v): int => (int) $v, $checkBooks->fetchAll(PDO::FETCH_COLUMN));
        if ($validBookIds === []) {
            return 0;
        }

        $isMysql = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $insertVerb = $isMysql ? 'INSERT IGNORE INTO' : 'INSERT OR IGNORE INTO';

        $this->pdo->beginTransaction();
        try {
            $insertStmt = $this->pdo->prepare(
                "{$insertVerb} `{$pivotTable}` (book_id, `{$fkColumn}`) VALUES (?, ?)"
            );
            foreach ($validBookIds as $bid) {
                foreach ($entityIds as $eid) {
                    $insertStmt->execute([$bid, $eid]);
                }
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return count($validBookIds);
    }

    /**
     * @param list<int> $bookIds
     * @return list<int>
     */
    private static function normalizeIdList(array $bookIds): array
    {
        $unique = [];
        foreach ($bookIds as $id) {
            $val = (int) $id;
            if ($val > 0) {
                $unique[$val] = $val;
            }
            if (count($unique) >= 500) {
                break;
            }
        }
        return array_values($unique);
    }

    public function getSetting(string $key, string $default = ''): string
    {
        try {
            $stmt = $this->pdo->prepare('SELECT setting_value FROM `app_settings` WHERE setting_key = :k LIMIT 1');
            $stmt->execute([':k' => $key]);
            $val = $stmt->fetchColumn();
            return is_string($val) && $val !== '' ? $val : $default;
        } catch (Throwable) {
            return $default;
        }
    }

    public function setSetting(string $key, string $value): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            $stmt = $this->pdo->prepare(
                'INSERT INTO `app_settings` (setting_key, setting_value, updated_at)
                 VALUES (:k, :val, :now)
                 ON DUPLICATE KEY UPDATE setting_value = :val_u, updated_at = :now_u'
            );
            $stmt->execute([':k' => $key, ':val' => $value, ':now' => $now, ':val_u' => $value, ':now_u' => $now]);
            return;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO `app_settings` (setting_key, setting_value, updated_at)
             VALUES (:k, :val, :now)
             ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value, updated_at = excluded.updated_at'
        );
        $stmt->execute([':k' => $key, ':val' => $value, ':now' => $now]);
    }

    /**
     * @return list<string>
     */
    public function listSeriesNames(): array
    {
        $stmt = $this->pdo->query('SELECT name FROM `series` ORDER BY name ASC');
        return $stmt !== false
            ? array_map(static fn (array $r): string => (string) $r['name'], $stmt->fetchAll(PDO::FETCH_ASSOC))
            : [];
    }

    /**
     * @return list<string>
     */
    public function listGenreNames(): array
    {
        $stmt = $this->pdo->query('SELECT name FROM `genres` ORDER BY name ASC');
        return $stmt !== false
            ? array_map(static fn (array $r): string => (string) $r['name'], $stmt->fetchAll(PDO::FETCH_ASSOC))
            : [];
    }

    /**
     * @return list<string>
     */
    public function listTagNames(): array
    {
        $stmt = $this->pdo->query('SELECT name FROM `tags` ORDER BY name ASC');
        return $stmt !== false
            ? array_map(static fn (array $r): string => (string) $r['name'], $stmt->fetchAll(PDO::FETCH_ASSOC))
            : [];
    }

    /**
     * @return list<string>
     */
    public function listAuthorNames(): array
    {
        $stmt = $this->pdo->query('SELECT name FROM `authors` ORDER BY name ASC');
        return $stmt !== false
            ? array_map(static fn (array $r): string => (string) $r['name'], $stmt->fetchAll(PDO::FETCH_ASSOC))
            : [];
    }

    /**
     * @return list<string>
     */
    public function listLanguages(): array
    {
        $stmt = $this->pdo->query("SELECT language FROM `books` WHERE language IS NOT NULL AND TRIM(language) != '' GROUP BY language ORDER BY LOWER(language) ASC");
        return $stmt !== false
            ? array_map(static fn (array $r): string => (string) $r['language'], $stmt->fetchAll(PDO::FETCH_ASSOC))
            : [];
    }

    public static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    private function findOrCreateNamed(string $table, string $name): int
    {
        $allowed = ['series', 'authors', 'genres', 'tags'];
        if (!in_array($table, $allowed, true)) {
            throw new \InvalidArgumentException("Unsupported table: {$table}");
        }

        $name = trim($name);
        $stmt = $this->pdo->prepare("SELECT id FROM `{$table}` WHERE name = :name LIMIT 1");
        $stmt->execute([':name' => $name]);
        $existing = $stmt->fetchColumn();
        if ($existing !== false) {
            return (int) $existing;
        }

        try {
            $ins = $this->pdo->prepare("INSERT INTO `{$table}` (name) VALUES (:name)");
            $ins->execute([':name' => $name]);
            return (int) $this->pdo->lastInsertId();
        } catch (\PDOException $e) {
            // Handle concurrent insert or MySQL utf8mb4_unicode_ci accent/case collision cleanly
            if ((string) $e->getCode() === '23000') {
                $stmt->execute([':name' => $name]);
                $raced = $stmt->fetchColumn();
                if ($raced !== false) {
                    return (int) $raced;
                }
            }
            throw $e;
        }
    }

    /**
     * @param list<string> $authors
     * @param list<string> $translators
     */
    private function syncBookAuthors(int $bookId, array $authors, array $translators): void
    {
        $this->pdo->prepare('DELETE FROM `book_authors` WHERE book_id = :book_id')
            ->execute([':book_id' => $bookId]);

        $ins = $this->pdo->prepare(
            'INSERT INTO `book_authors` (book_id, author_id, role, sort_order) VALUES (:book_id, :author_id, :role, :sort_order)'
        );

        $seenAuthor = [];
        $seenAuthorIds = [];
        $order = 0;
        foreach ($authors as $name) {
            $clean = trim((string) $name);
            $key = mb_strtolower($clean, 'UTF-8');
            if ($clean === '' || isset($seenAuthor[$key])) {
                continue;
            }
            $seenAuthor[$key] = true;
            $authorId = $this->findOrCreateNamed('authors', mb_substr($clean, 0, 255, 'UTF-8'));
            if (isset($seenAuthorIds[$authorId])) {
                continue;
            }
            $seenAuthorIds[$authorId] = true;
            $ins->execute([
                ':book_id' => $bookId,
                ':author_id' => $authorId,
                ':role' => 'author',
                ':sort_order' => $order++,
            ]);
        }

        $seenTrans = [];
        $seenTransIds = [];
        $order = 0;
        foreach ($translators as $name) {
            $clean = trim((string) $name);
            $key = mb_strtolower($clean, 'UTF-8');
            if ($clean === '' || isset($seenTrans[$key])) {
                continue;
            }
            $seenTrans[$key] = true;
            $authorId = $this->findOrCreateNamed('authors', mb_substr($clean, 0, 255, 'UTF-8'));
            if (isset($seenTransIds[$authorId])) {
                continue;
            }
            $seenTransIds[$authorId] = true;
            $ins->execute([
                ':book_id' => $bookId,
                ':author_id' => $authorId,
                ':role' => 'translator',
                ':sort_order' => $order++,
            ]);
        }
    }

    /**
     * @param list<string> $genres
     */
    private function syncBookGenres(int $bookId, array $genres): void
    {
        $this->pdo->prepare('DELETE FROM `book_genres` WHERE book_id = :book_id')
            ->execute([':book_id' => $bookId]);

        $ins = $this->pdo->prepare(
            'INSERT INTO `book_genres` (book_id, genre_id) VALUES (:book_id, :genre_id)'
        );

        $seen = [];
        $seenIds = [];
        foreach ($genres as $name) {
            $clean = trim((string) $name);
            $key = mb_strtolower($clean, 'UTF-8');
            if ($clean === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $genreId = $this->findOrCreateNamed('genres', mb_substr($clean, 0, 120, 'UTF-8'));
            if (isset($seenIds[$genreId])) {
                continue;
            }
            $seenIds[$genreId] = true;
            $ins->execute([':book_id' => $bookId, ':genre_id' => $genreId]);
        }
    }

    /**
     * @param list<string> $tags
     */
    private function syncBookTags(int $bookId, array $tags): void
    {
        $this->pdo->prepare('DELETE FROM `book_tags` WHERE book_id = :book_id')
            ->execute([':book_id' => $bookId]);

        $ins = $this->pdo->prepare(
            'INSERT INTO `book_tags` (book_id, tag_id) VALUES (:book_id, :tag_id)'
        );

        $seen = [];
        $seenIds = [];
        foreach ($tags as $name) {
            $clean = trim((string) $name);
            $key = mb_strtolower($clean, 'UTF-8');
            if ($clean === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $tagId = $this->findOrCreateNamed('tags', mb_substr($clean, 0, 120, 'UTF-8'));
            if (isset($seenIds[$tagId])) {
                continue;
            }
            $seenIds[$tagId] = true;
            $ins->execute([':book_id' => $bookId, ':tag_id' => $tagId]);
        }
    }
}
