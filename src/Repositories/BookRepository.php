<?php

declare(strict_types=1);

namespace Mythos\Repositories;

use Mythos\Services\FileValidator;
use PDO;
use Throwable;

final class BookRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Lists all books with attached authors, series, primary format, and total file size.
     *
     * @return list<array<string, mixed>>
     */
    public function listBooks(string $sort = 'date_added_desc'): array
    {
        $orderBy = match ($sort) {
            'title_asc' => 'b.title ASC, b.id DESC',
            'title_desc' => 'b.title DESC, b.id DESC',
            'date_added_asc' => 'b.created_at ASC, b.id ASC',
            'recently_opened' => 'b.last_opened_at DESC, b.created_at DESC',
            'rating_desc' => 'b.personal_rating DESC, b.created_at DESC',
            default => 'b.created_at DESC, b.id DESC',
        };

        $sql = "SELECT b.*, s.name AS series_name
                FROM `books` b
                LEFT JOIN `series` s ON s.id = b.series_id
                ORDER BY {$orderBy}";

        $stmt = $this->pdo->query($sql);
        $books = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        if ($books === []) {
            return [];
        }

        $bookIds = array_map(static fn (array $row): int => (int) $row['id'], $books);
        $placeholders = implode(',', array_fill(0, count($bookIds), '?'));

        // Batch-load authors
        $authorsByBook = [];
        $authorStmt = $this->pdo->prepare(
            "SELECT ba.book_id, a.name, ba.role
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
            $book['is_favorite'] = (int) $book['is_favorite'] === 1;
            $book['personal_rating'] = $book['personal_rating'] !== null ? (int) $book['personal_rating'] : null;
            $book['series_volume'] = $book['series_volume'] !== null ? (float) $book['series_volume'] : null;
            $book['authors'] = $authorsByBook[$bid] ?? [];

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
        $translators = [];
        foreach ($authorStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['role'] === 'translator') {
                $translators[] = (string) $row['name'];
            } else {
                $authors[] = (string) $row['name'];
            }
        }
        $book['authors'] = $authors;
        $book['translators'] = $translators;

        // Genres
        $genreStmt = $this->pdo->prepare(
            'SELECT g.name
             FROM `book_genres` bg
             INNER JOIN `genres` g ON g.id = bg.genre_id
             WHERE bg.book_id = :book_id
             ORDER BY g.name ASC'
        );
        $genreStmt->execute([':book_id' => $id]);
        $book['genres'] = array_map(static fn (array $r): string => (string) $r['name'], $genreStmt->fetchAll(PDO::FETCH_ASSOC));

        // Tags
        $tagStmt = $this->pdo->prepare(
            'SELECT t.name
             FROM `book_tags` bt
             INNER JOIN `tags` t ON t.id = bt.tag_id
             WHERE bt.book_id = :book_id
             ORDER BY t.name ASC'
        );
        $tagStmt->execute([':book_id' => $id]);
        $book['tags'] = array_map(static fn (array $r): string => (string) $r['name'], $tagStmt->fetchAll(PDO::FETCH_ASSOC));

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
     * Updates book metadata, relations, and optionally cover key.
     *
     * @param array<string, mixed> $bookData
     */
    public function updateBook(int $id, array $bookData): bool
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
            // Explicit child cleanup ensures safe deletion even if SQLite foreign_keys pragma is off
            foreach (['book_files', 'book_authors', 'book_genres', 'book_tags'] as $childTable) {
                $this->pdo->prepare("DELETE FROM `{$childTable}` WHERE book_id = :id")
                    ->execute([':id' => $id]);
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
        $upd = $this->pdo->prepare(
            'UPDATE `app_settings` SET setting_value = :val, updated_at = :now WHERE setting_key = :k'
        );
        $upd->execute([':val' => $value, ':now' => $now, ':k' => $key]);
        if ($upd->rowCount() === 0) {
            $ins = $this->pdo->prepare(
                'INSERT INTO `app_settings` (setting_key, setting_value, updated_at) VALUES (:k, :val, :now)'
            );
            $ins->execute([':k' => $key, ':val' => $value, ':now' => $now]);
        }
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

        $ins = $this->pdo->prepare("INSERT INTO `{$table}` (name) VALUES (:name)");
        $ins->execute([':name' => $name]);
        return (int) $this->pdo->lastInsertId();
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
        $order = 0;
        foreach ($authors as $name) {
            $clean = trim((string) $name);
            if ($clean === '' || isset($seenAuthor[strtolower($clean)])) {
                continue;
            }
            $seenAuthor[strtolower($clean)] = true;
            $authorId = $this->findOrCreateNamed('authors', mb_substr($clean, 0, 255, 'UTF-8'));
            $ins->execute([
                ':book_id' => $bookId,
                ':author_id' => $authorId,
                ':role' => 'author',
                ':sort_order' => $order++,
            ]);
        }

        $seenTrans = [];
        $order = 0;
        foreach ($translators as $name) {
            $clean = trim((string) $name);
            if ($clean === '' || isset($seenTrans[strtolower($clean)])) {
                continue;
            }
            $seenTrans[strtolower($clean)] = true;
            $authorId = $this->findOrCreateNamed('authors', mb_substr($clean, 0, 255, 'UTF-8'));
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
        foreach ($genres as $name) {
            $clean = trim((string) $name);
            if ($clean === '' || isset($seen[strtolower($clean)])) {
                continue;
            }
            $seen[strtolower($clean)] = true;
            $genreId = $this->findOrCreateNamed('genres', mb_substr($clean, 0, 120, 'UTF-8'));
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
        foreach ($tags as $name) {
            $clean = trim((string) $name);
            if ($clean === '' || isset($seen[strtolower($clean)])) {
                continue;
            }
            $seen[strtolower($clean)] = true;
            $tagId = $this->findOrCreateNamed('tags', mb_substr($clean, 0, 120, 'UTF-8'));
            $ins->execute([':book_id' => $bookId, ':tag_id' => $tagId]);
        }
    }
}
