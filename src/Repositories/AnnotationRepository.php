<?php

declare(strict_types=1);

namespace Mythos\Repositories;

use PDO;

/**
 * Phase 5 — Bookmarks, highlights, and notes per book and across the personal notebook.
 */
final class AnnotationRepository
{
    public const HIGHLIGHT_COLORS = ['amber', 'sage', 'sky', 'rose', 'violet'];
    public const MAX_POSITION_BYTES = 8192;
    public const MAX_LABEL_CHARS = 255;
    public const MAX_TITLE_CHARS = 255;
    public const MAX_SELECTED_TEXT_CHARS = 4000;
    public const MAX_NOTE_CHARS = 12000;

    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public static function sanitizeColor(?string $color): string
    {
        $normalized = strtolower(trim((string) $color));
        return in_array($normalized, self::HIGHLIGHT_COLORS, true) ? $normalized : 'amber';
    }

    public static function colorLabel(string $color): string
    {
        return match ($color) {
            'sage' => 'Sage',
            'sky' => 'Sky',
            'rose' => 'Rose',
            'violet' => 'Violet',
            default => 'Amber',
        };
    }

    /**
     * @return array{bookmarks: list<array<string, mixed>>, highlights: list<array<string, mixed>>, notes: list<array<string, mixed>>}
     */
    public function annotationsForBook(int $bookId, ?string $format = null): array
    {
        return [
            'bookmarks' => $this->listBookmarksForBook($bookId, $format),
            'highlights' => $this->listHighlightsForBook($bookId, $format),
            'notes' => $this->listNotesForBook($bookId, $format),
        ];
    }

    /**
     * @return array{bookmarks: int, highlights: int, notes: int, total: int}
     */
    public function countsForBook(int $bookId): array
    {
        $b = $this->countRows('bookmarks', $bookId);
        $h = $this->countRows('highlights', $bookId);
        $n = $this->countRows('notes', $bookId);

        return [
            'bookmarks' => $b,
            'highlights' => $h,
            'notes' => $n,
            'total' => $b + $h + $n,
        ];
    }

    /**
     * @return array{bookmarks: int, highlights: int, notes: int, total: int}
     */
    public function totalCounts(): array
    {
        $b = (int) $this->pdo->query('SELECT COUNT(*) FROM `bookmarks`')->fetchColumn();
        $h = (int) $this->pdo->query('SELECT COUNT(*) FROM `highlights`')->fetchColumn();
        $n = (int) $this->pdo->query('SELECT COUNT(*) FROM `notes`')->fetchColumn();

        return [
            'bookmarks' => $b,
            'highlights' => $h,
            'notes' => $n,
            'total' => $b + $h + $n,
        ];
    }

    // =========================================================================
    // Bookmarks
    // =========================================================================

    /**
     * @return list<array<string, mixed>>
     */
    public function listBookmarksForBook(int $bookId, ?string $format = null): array
    {
        $sql = 'SELECT id, book_id, book_file_id, format, label, position_json, location_label, created_at
                FROM `bookmarks`
                WHERE book_id = :book_id';
        $params = [':book_id' => $bookId];
        if ($format !== null && in_array($format, ReadingRepository::FORMATS, true)) {
            $sql .= ' AND (format = :format OR format IS NULL)';
            $params[':format'] = $format;
        }
        $sql .= ' ORDER BY created_at DESC, id DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return array_map([$this, 'hydrateBookmark'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findBookmark(int $bookId, int $bookmarkId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, book_id, book_file_id, format, label, position_json, location_label, created_at
             FROM `bookmarks`
             WHERE id = :id AND book_id = :book_id
             LIMIT 1'
        );
        $stmt->execute([':id' => $bookmarkId, ':book_id' => $bookId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrateBookmark($row) : null;
    }

    /**
     * @param array<string, mixed> $position
     * @return array<string, mixed>|null
     */
    public function createBookmark(
        int $bookId,
        ?int $fileId,
        ?string $format,
        string $label,
        array $position,
        ?string $locationLabel
    ): ?array {
        $positionJson = $this->encodePosition($position);
        if ($positionJson === null) {
            return null;
        }

        $cleanLabel = mb_substr(trim($label), 0, self::MAX_LABEL_CHARS);
        if ($cleanLabel === '') {
            $cleanLabel = $locationLabel !== null && trim($locationLabel) !== ''
                ? mb_substr(trim($locationLabel), 0, self::MAX_LABEL_CHARS)
                : 'Bookmark';
        }
        $cleanLoc = $locationLabel !== null && trim($locationLabel) !== ''
            ? mb_substr(trim($locationLabel), 0, self::MAX_LABEL_CHARS)
            : null;
        $cleanFormat = ($format !== null && in_array($format, ReadingRepository::FORMATS, true)) ? $format : null;
        $now = gmdate('Y-m-d H:i:s');

        $stmt = $this->pdo->prepare(
            'INSERT INTO `bookmarks` (book_id, book_file_id, format, label, position_json, location_label, created_at)
             VALUES (:book_id, :file_id, :format, :label, :position, :loc, :now)'
        );
        $stmt->execute([
            ':book_id' => $bookId,
            ':file_id' => $fileId,
            ':format' => $cleanFormat,
            ':label' => $cleanLabel,
            ':position' => $positionJson,
            ':loc' => $cleanLoc,
            ':now' => $now,
        ]);

        return $this->findBookmark($bookId, (int) $this->pdo->lastInsertId());
    }

    /**
     * @return array<string, mixed>|null
     */
    public function updateBookmark(int $bookId, int $bookmarkId, string $label): ?array
    {
        $cleanLabel = mb_substr(trim($label), 0, self::MAX_LABEL_CHARS);
        if ($cleanLabel === '') {
            return null;
        }

        $stmt = $this->pdo->prepare(
            'UPDATE `bookmarks` SET label = :label WHERE id = :id AND book_id = :book_id'
        );
        $stmt->execute([':label' => $cleanLabel, ':id' => $bookmarkId, ':book_id' => $bookId]);

        return $this->findBookmark($bookId, $bookmarkId);
    }

    public function deleteBookmark(int $bookId, int $bookmarkId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM `bookmarks` WHERE id = :id AND book_id = :book_id');
        $stmt->execute([':id' => $bookmarkId, ':book_id' => $bookId]);

        return $stmt->rowCount() > 0;
    }

    // =========================================================================
    // Highlights
    // =========================================================================

    /**
     * @return list<array<string, mixed>>
     */
    public function listHighlightsForBook(int $bookId, ?string $format = null): array
    {
        $sql = 'SELECT id, book_id, book_file_id, format, selected_text, color, note, position_json, location_label, created_at, updated_at
                FROM `highlights`
                WHERE book_id = :book_id';
        $params = [':book_id' => $bookId];
        if ($format !== null && in_array($format, ReadingRepository::FORMATS, true)) {
            $sql .= ' AND (format = :format OR format IS NULL)';
            $params[':format'] = $format;
        }
        $sql .= ' ORDER BY created_at DESC, id DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return array_map([$this, 'hydrateHighlight'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findHighlight(int $bookId, int $highlightId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, book_id, book_file_id, format, selected_text, color, note, position_json, location_label, created_at, updated_at
             FROM `highlights`
             WHERE id = :id AND book_id = :book_id
             LIMIT 1'
        );
        $stmt->execute([':id' => $highlightId, ':book_id' => $bookId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrateHighlight($row) : null;
    }

    /**
     * @param array<string, mixed> $position
     * @return array<string, mixed>|null
     */
    public function createHighlight(
        int $bookId,
        ?int $fileId,
        ?string $format,
        string $selectedText,
        string $color,
        ?string $note,
        array $position,
        ?string $locationLabel
    ): ?array {
        $cleanText = mb_substr(trim($selectedText), 0, self::MAX_SELECTED_TEXT_CHARS);
        if ($cleanText === '') {
            return null;
        }

        $positionJson = $this->encodePosition($position);
        if ($positionJson === null) {
            return null;
        }

        $cleanColor = self::sanitizeColor($color);
        $cleanNote = ($note !== null && trim($note) !== '')
            ? mb_substr(trim($note), 0, self::MAX_NOTE_CHARS)
            : null;
        $cleanLoc = ($locationLabel !== null && trim($locationLabel) !== '')
            ? mb_substr(trim($locationLabel), 0, self::MAX_LABEL_CHARS)
            : null;
        $cleanFormat = ($format !== null && in_array($format, ReadingRepository::FORMATS, true)) ? $format : null;
        $now = gmdate('Y-m-d H:i:s');

        $stmt = $this->pdo->prepare(
            'INSERT INTO `highlights`
                (book_id, book_file_id, format, selected_text, color, note, position_json, location_label, created_at, updated_at)
             VALUES (:book_id, :file_id, :format, :text, :color, :note, :position, :loc, :now, :now2)'
        );
        $stmt->execute([
            ':book_id' => $bookId,
            ':file_id' => $fileId,
            ':format' => $cleanFormat,
            ':text' => $cleanText,
            ':color' => $cleanColor,
            ':note' => $cleanNote,
            ':position' => $positionJson,
            ':loc' => $cleanLoc,
            ':now' => $now,
            ':now2' => $now,
        ]);

        return $this->findHighlight($bookId, (int) $this->pdo->lastInsertId());
    }

    /**
     * @return array<string, mixed>|null
     */
    public function updateHighlight(
        int $bookId,
        int $highlightId,
        ?string $color,
        ?string $note,
        bool $updateNote = true
    ): ?array {
        $existing = $this->findHighlight($bookId, $highlightId);
        if ($existing === null) {
            return null;
        }

        $cleanColor = $color !== null ? self::sanitizeColor($color) : (string) $existing['color'];
        $cleanNote = $updateNote
            ? (($note !== null && trim($note) !== '') ? mb_substr(trim($note), 0, self::MAX_NOTE_CHARS) : null)
            : ($existing['note'] !== null ? (string) $existing['note'] : null);
        $now = gmdate('Y-m-d H:i:s');

        $stmt = $this->pdo->prepare(
            'UPDATE `highlights`
             SET color = :color, note = :note, updated_at = :now
             WHERE id = :id AND book_id = :book_id'
        );
        $stmt->execute([
            ':color' => $cleanColor,
            ':note' => $cleanNote,
            ':now' => $now,
            ':id' => $highlightId,
            ':book_id' => $bookId,
        ]);

        return $this->findHighlight($bookId, $highlightId);
    }

    public function deleteHighlight(int $bookId, int $highlightId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM `highlights` WHERE id = :id AND book_id = :book_id');
        $stmt->execute([':id' => $highlightId, ':book_id' => $bookId]);

        return $stmt->rowCount() > 0;
    }

    // =========================================================================
    // Notes
    // =========================================================================

    /**
     * @return list<array<string, mixed>>
     */
    public function listNotesForBook(int $bookId, ?string $format = null): array
    {
        $sql = 'SELECT id, book_id, book_file_id, format, title, body, position_json, location_label, created_at, updated_at
                FROM `notes`
                WHERE book_id = :book_id';
        $params = [':book_id' => $bookId];
        if ($format !== null && in_array($format, ReadingRepository::FORMATS, true)) {
            $sql .= ' AND (format = :format OR format IS NULL)';
            $params[':format'] = $format;
        }
        $sql .= ' ORDER BY updated_at DESC, id DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return array_map([$this, 'hydrateNote'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findNote(int $bookId, int $noteId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, book_id, book_file_id, format, title, body, position_json, location_label, created_at, updated_at
             FROM `notes`
             WHERE id = :id AND book_id = :book_id
             LIMIT 1'
        );
        $stmt->execute([':id' => $noteId, ':book_id' => $bookId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrateNote($row) : null;
    }

    /**
     * @param array<string, mixed>|null $position
     * @return array<string, mixed>|null
     */
    public function createNote(
        int $bookId,
        ?int $fileId,
        ?string $format,
        ?string $title,
        string $body,
        ?array $position,
        ?string $locationLabel
    ): ?array {
        $cleanBody = mb_substr(trim($body), 0, self::MAX_NOTE_CHARS);
        if ($cleanBody === '') {
            return null;
        }

        $positionJson = null;
        if ($position !== null && $position !== []) {
            $positionJson = $this->encodePosition($position);
            if ($positionJson === null) {
                return null;
            }
        }

        $cleanTitle = ($title !== null && trim($title) !== '')
            ? mb_substr(trim($title), 0, self::MAX_TITLE_CHARS)
            : null;
        $cleanLoc = ($locationLabel !== null && trim($locationLabel) !== '')
            ? mb_substr(trim($locationLabel), 0, self::MAX_LABEL_CHARS)
            : null;
        $cleanFormat = ($format !== null && in_array($format, ReadingRepository::FORMATS, true)) ? $format : null;
        $now = gmdate('Y-m-d H:i:s');

        $stmt = $this->pdo->prepare(
            'INSERT INTO `notes`
                (book_id, book_file_id, format, title, body, position_json, location_label, created_at, updated_at)
             VALUES (:book_id, :file_id, :format, :title, :body, :position, :loc, :now, :now2)'
        );
        $stmt->execute([
            ':book_id' => $bookId,
            ':file_id' => $fileId,
            ':format' => $cleanFormat,
            ':title' => $cleanTitle,
            ':body' => $cleanBody,
            ':position' => $positionJson,
            ':loc' => $cleanLoc,
            ':now' => $now,
            ':now2' => $now,
        ]);

        return $this->findNote($bookId, (int) $this->pdo->lastInsertId());
    }

    /**
     * @return array<string, mixed>|null
     */
    public function updateNote(int $bookId, int $noteId, ?string $title, string $body): ?array
    {
        $cleanBody = mb_substr(trim($body), 0, self::MAX_NOTE_CHARS);
        if ($cleanBody === '') {
            return null;
        }
        $cleanTitle = ($title !== null && trim($title) !== '')
            ? mb_substr(trim($title), 0, self::MAX_TITLE_CHARS)
            : null;
        $now = gmdate('Y-m-d H:i:s');

        $stmt = $this->pdo->prepare(
            'UPDATE `notes`
             SET title = :title, body = :body, updated_at = :now
             WHERE id = :id AND book_id = :book_id'
        );
        $stmt->execute([
            ':title' => $cleanTitle,
            ':body' => $cleanBody,
            ':now' => $now,
            ':id' => $noteId,
            ':book_id' => $bookId,
        ]);

        return $this->findNote($bookId, $noteId);
    }

    public function deleteNote(int $bookId, int $noteId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM `notes` WHERE id = :id AND book_id = :book_id');
        $stmt->execute([':id' => $noteId, ':book_id' => $bookId]);

        return $stmt->rowCount() > 0;
    }

    // =========================================================================
    // Cross-Library Notebook & Markdown Export
    // =========================================================================

    /**
     * Lists annotations across the entire library with optional filters:
     * type: 'all' | 'highlight' | 'note' | 'bookmark'
     * color: highlight color filter
     * book_id: integer filter
     * q: multi-word search query across text, note, title, label, location, and book title
     *
     * @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    public function listAllAnnotations(array $filters = []): array
    {
        $rawType = (string) ($filters['type'] ?? 'all');
        $type = in_array($rawType, ['all', 'highlight', 'note', 'bookmark'], true)
            ? $rawType
            : 'all';
        $color = isset($filters['color']) && in_array($filters['color'], self::HIGHLIGHT_COLORS, true)
            ? (string) $filters['color']
            : null;
        $bookId = isset($filters['book_id']) && is_numeric($filters['book_id']) && (int) $filters['book_id'] > 0
            ? (int) $filters['book_id']
            : null;
        $query = trim((string) ($filters['q'] ?? ''));
        $terms = $query !== '' ? (preg_split('/\s+/u', mb_strtolower($query)) ?: []) : [];
        $terms = array_values(array_filter($terms, static fn (string $t): bool => $t !== ''));

        $items = [];

        if ($type === 'all' || $type === 'highlight') {
            $sql = 'SELECT h.id, h.book_id, h.book_file_id, h.format, h.selected_text, h.color, h.note,
                           h.position_json, h.location_label, h.created_at, h.updated_at,
                           b.title AS book_title, b.cover_storage_key
                    FROM `highlights` h
                    INNER JOIN `books` b ON b.id = h.book_id
                    WHERE 1=1';
            $params = [];
            if ($bookId !== null) {
                $sql .= ' AND h.book_id = :book_id';
                $params[':book_id'] = $bookId;
            }
            if ($color !== null) {
                $sql .= ' AND h.color = :color';
                $params[':color'] = $color;
            }
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $h = $this->hydrateHighlight($row);
                $h['type'] = 'highlight';
                $h['book_title'] = (string) $row['book_title'];
                $h['cover_storage_key'] = $row['cover_storage_key'] !== null ? (string) $row['cover_storage_key'] : null;
                $h['sort_time'] = (string) ($row['updated_at'] ?? $row['created_at']);
                if ($this->matchesTerms($terms, [
                    (string) $h['book_title'],
                    (string) $h['selected_text'],
                    (string) ($h['note'] ?? ''),
                    (string) ($h['location_label'] ?? ''),
                ])) {
                    $items[] = $h;
                }
            }
        }

        if (($type === 'all' || $type === 'note') && $color === null) {
            $sql = 'SELECT n.id, n.book_id, n.book_file_id, n.format, n.title, n.body,
                           n.position_json, n.location_label, n.created_at, n.updated_at,
                           b.title AS book_title, b.cover_storage_key
                    FROM `notes` n
                    INNER JOIN `books` b ON b.id = n.book_id
                    WHERE 1=1';
            $params = [];
            if ($bookId !== null) {
                $sql .= ' AND n.book_id = :book_id';
                $params[':book_id'] = $bookId;
            }
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $n = $this->hydrateNote($row);
                $n['type'] = 'note';
                $n['book_title'] = (string) $row['book_title'];
                $n['cover_storage_key'] = $row['cover_storage_key'] !== null ? (string) $row['cover_storage_key'] : null;
                $n['sort_time'] = (string) ($row['updated_at'] ?? $row['created_at']);
                if ($this->matchesTerms($terms, [
                    (string) $n['book_title'],
                    (string) ($n['title'] ?? ''),
                    (string) $n['body'],
                    (string) ($n['location_label'] ?? ''),
                ])) {
                    $items[] = $n;
                }
            }
        }

        if (($type === 'all' || $type === 'bookmark') && $color === null) {
            $sql = 'SELECT bm.id, bm.book_id, bm.book_file_id, bm.format, bm.label,
                           bm.position_json, bm.location_label, bm.created_at,
                           b.title AS book_title, b.cover_storage_key
                    FROM `bookmarks` bm
                    INNER JOIN `books` b ON b.id = bm.book_id
                    WHERE 1=1';
            $params = [];
            if ($bookId !== null) {
                $sql .= ' AND bm.book_id = :book_id';
                $params[':book_id'] = $bookId;
            }
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $bm = $this->hydrateBookmark($row);
                $bm['type'] = 'bookmark';
                $bm['book_title'] = (string) $row['book_title'];
                $bm['cover_storage_key'] = $row['cover_storage_key'] !== null ? (string) $row['cover_storage_key'] : null;
                $bm['sort_time'] = (string) $row['created_at'];
                if ($this->matchesTerms($terms, [
                    (string) $bm['book_title'],
                    (string) $bm['label'],
                    (string) ($bm['location_label'] ?? ''),
                ])) {
                    $items[] = $bm;
                }
            }
        }

        usort($items, static function (array $a, array $b): int {
            $cmp = strcmp((string) $b['sort_time'], (string) $a['sort_time']);
            return $cmp !== 0 ? $cmp : ((int) $b['id'] <=> (int) $a['id']);
        });

        return $items;
    }

    /**
     * List of books that have at least one bookmark, highlight, or note (for notebook filter dropdown).
     *
     * @return list<array{id: int, title: string, count: int}>
     */
    public function booksWithAnnotations(): array
    {
        $counts = [];
        foreach (['bookmarks', 'highlights', 'notes'] as $table) {
            $stmt = $this->pdo->query("SELECT book_id, COUNT(*) AS cnt FROM `{$table}` GROUP BY book_id");
            if ($stmt === false) {
                continue;
            }
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $bid = (int) $row['book_id'];
                $counts[$bid] = ($counts[$bid] ?? 0) + (int) $row['cnt'];
            }
        }
        if ($counts === []) {
            return [];
        }

        $ids = array_keys($counts);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare("SELECT id, title FROM `books` WHERE id IN ({$placeholders}) ORDER BY LOWER(title) ASC");
        $stmt->execute($ids);

        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $bid = (int) $row['id'];
            $result[] = [
                'id' => $bid,
                'title' => (string) $row['title'],
                'count' => $counts[$bid] ?? 0,
            ];
        }

        return $result;
    }

    /**
     * Generates a clean Markdown document of all highlights, notes, and bookmarks for a book.
     *
     * @param array<string, mixed> $book
     */
    public function exportBookMarkdown(array $book): string
    {
        $bookId = (int) $book['id'];
        $annotations = $this->annotationsForBook($bookId);
        $authors = $book['authors'] ?? [];

        $lines = [];
        $lines[] = '# ' . (string) $book['title'];
        if ($authors !== []) {
            $lines[] = '_By ' . implode(', ', $authors) . '_';
        }
        $lines[] = '';
        $lines[] = 'Exported from Mythos Library on ' . gmdate('Y-m-d H:i') . ' UTC.';
        $lines[] = '';

        if ($annotations['highlights'] !== []) {
            $lines[] = '## Highlights (' . count($annotations['highlights']) . ')';
            $lines[] = '';
            foreach ($annotations['highlights'] as $h) {
                $meta = array_filter([
                    self::colorLabel((string) $h['color']),
                    $h['location_label'] ?? null,
                    substr((string) $h['created_at'], 0, 10),
                ]);
                $quoteLines = preg_split('/\R/', (string) $h['selected_text']) ?: [(string) $h['selected_text']];
                foreach ($quoteLines as $ql) {
                    $lines[] = '> ' . $ql;
                }
                $lines[] = '';
                if (!empty($h['note'])) {
                    $lines[] = (string) $h['note'];
                    $lines[] = '';
                }
                if ($meta !== []) {
                    $lines[] = '— _' . implode(' · ', $meta) . '_';
                    $lines[] = '';
                }
            }
        }

        if ($annotations['notes'] !== []) {
            $lines[] = '## Notes (' . count($annotations['notes']) . ')';
            $lines[] = '';
            foreach ($annotations['notes'] as $n) {
                $heading = !empty($n['title']) ? (string) $n['title'] : 'Note';
                $lines[] = '### ' . $heading;
                $meta = array_filter([
                    $n['location_label'] ?? null,
                    substr((string) ($n['updated_at'] ?? $n['created_at']), 0, 10),
                ]);
                if ($meta !== []) {
                    $lines[] = '_' . implode(' · ', $meta) . '_';
                }
                $lines[] = '';
                $lines[] = (string) $n['body'];
                $lines[] = '';
            }
        }

        if ($annotations['bookmarks'] !== []) {
            $lines[] = '## Bookmarks (' . count($annotations['bookmarks']) . ')';
            $lines[] = '';
            foreach ($annotations['bookmarks'] as $bm) {
                $loc = !empty($bm['location_label']) && $bm['location_label'] !== $bm['label']
                    ? ' (' . (string) $bm['location_label'] . ')'
                    : '';
                $lines[] = '- **' . (string) $bm['label'] . '**' . $loc . ' — ' . substr((string) $bm['created_at'], 0, 10);
            }
            $lines[] = '';
        }

        if ($annotations['highlights'] === [] && $annotations['notes'] === [] && $annotations['bookmarks'] === []) {
            $lines[] = '_No bookmarks, highlights, or notes saved for this book yet._';
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    private function countRows(string $table, int $bookId): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE book_id = :book_id");
        $stmt->execute([':book_id' => $bookId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * @param array<string, mixed> $position
     */
    private function encodePosition(array $position): ?string
    {
        if ($position === []) {
            return null;
        }
        $encoded = json_encode($position, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false || strlen($encoded) > self::MAX_POSITION_BYTES) {
            return null;
        }

        return $encoded;
    }

    /**
     * @param list<string> $terms
     * @param list<string> $haystacks
     */
    private function matchesTerms(array $terms, array $haystacks): bool
    {
        if ($terms === []) {
            return true;
        }
        $joined = mb_strtolower(implode(' ', $haystacks));
        foreach ($terms as $term) {
            if (!str_contains($joined, $term)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrateBookmark(array $row): array
    {
        $pos = json_decode((string) $row['position_json'], true);

        return [
            'id' => (int) $row['id'],
            'book_id' => (int) $row['book_id'],
            'book_file_id' => $row['book_file_id'] !== null ? (int) $row['book_file_id'] : null,
            'format' => $row['format'] !== null ? (string) $row['format'] : null,
            'label' => (string) $row['label'],
            'position' => is_array($pos) ? $pos : null,
            'location_label' => $row['location_label'] !== null ? (string) $row['location_label'] : null,
            'created_at' => (string) $row['created_at'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrateHighlight(array $row): array
    {
        $pos = json_decode((string) $row['position_json'], true);

        return [
            'id' => (int) $row['id'],
            'book_id' => (int) $row['book_id'],
            'book_file_id' => $row['book_file_id'] !== null ? (int) $row['book_file_id'] : null,
            'format' => $row['format'] !== null ? (string) $row['format'] : null,
            'selected_text' => (string) $row['selected_text'],
            'color' => self::sanitizeColor((string) ($row['color'] ?? 'amber')),
            'note' => $row['note'] !== null ? (string) $row['note'] : null,
            'position' => is_array($pos) ? $pos : null,
            'location_label' => $row['location_label'] !== null ? (string) $row['location_label'] : null,
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) ($row['updated_at'] ?? $row['created_at']),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrateNote(array $row): array
    {
        $pos = ($row['position_json'] !== null && $row['position_json'] !== '')
            ? json_decode((string) $row['position_json'], true)
            : null;

        return [
            'id' => (int) $row['id'],
            'book_id' => (int) $row['book_id'],
            'book_file_id' => $row['book_file_id'] !== null ? (int) $row['book_file_id'] : null,
            'format' => $row['format'] !== null ? (string) $row['format'] : null,
            'title' => $row['title'] !== null ? (string) $row['title'] : null,
            'body' => (string) $row['body'],
            'position' => is_array($pos) ? $pos : null,
            'location_label' => $row['location_label'] !== null ? (string) $row['location_label'] : null,
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) ($row['updated_at'] ?? $row['created_at']),
        ];
    }
}
