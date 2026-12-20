<?php

declare(strict_types=1);

namespace Mythos\Repositories;

use Mythos\Services\FileValidator;
use PDO;
use Throwable;

/**
 * Phase 7 — Dynamic Smart Shelves (rule-based saved filters that auto-update as your library grows).
 */
final class SmartShelfRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function count(): int
    {
        try {
            $stmt = $this->pdo->query('SELECT COUNT(*) FROM `smart_shelves`');
            return $stmt !== false ? (int) $stmt->fetchColumn() : 0;
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Lists all smart shelves with live matching book counts and up to 4 cover previews.
     *
     * @return list<array<string, mixed>>
     */
    public function listAll(BookRepository $books, ?string $search = null): array
    {
        $sql = 'SELECT id, name, description, rules_json, sort_order, created_at, updated_at
                FROM `smart_shelves`';
        $params = [];
        if ($search !== null && trim($search) !== '') {
            $like = '%' . BookRepository::escapeLike(mb_strtolower(trim($search), 'UTF-8')) . '%';
            $sql .= " WHERE LOWER(name) LIKE ? ESCAPE '!' OR LOWER(COALESCE(description, '')) LIKE ? ESCAPE '!'";
            $params[] = $like;
            $params[] = $like;
        }
        $sql .= ' ORDER BY LOWER(name) ASC';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $item = $this->hydrateRow($row);
            $summary = $books->queryBookPreviewSummary($item['rules'], $item['sort_order'], 4);
            $item['book_count'] = $summary['count'];
            $item['cover_books'] = $summary['covers'];
            $out[] = $item;
        }

        return $out;
    }

    /**
     * Lightweight list for bookshelf quick-access pills (no book-count queries per pill).
     *
     * @return list<array{id: int, name: string}>
     */
    public function listQuickLinks(): array
    {
        try {
            $stmt = $this->pdo->query('SELECT id, name FROM `smart_shelves` ORDER BY LOWER(name) ASC LIMIT 12');
            if ($stmt === false) {
                return [];
            }
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $out[] = [
                    'id' => (int) $row['id'],
                    'name' => (string) $row['name'],
                ];
            }
            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        try {
            $stmt = $this->pdo->prepare(
                'SELECT id, name, description, rules_json, sort_order, created_at, updated_at
                 FROM `smart_shelves`
                 WHERE id = ?
                 LIMIT 1'
            );
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $this->hydrateRow($row) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $rawRules
     * @return array{ok: bool, id?: int, error?: string}
     */
    public function create(string $name, ?string $description, array $rawRules, string $sortOrder = 'date_added_desc'): array
    {
        $cleanName = mb_substr(trim($name), 0, 180, 'UTF-8');
        if ($cleanName === '') {
            return ['ok' => false, 'error' => 'Smart shelf name is required.'];
        }

        if ($this->nameExists($cleanName)) {
            return ['ok' => false, 'error' => 'A smart shelf with that name already exists.'];
        }

        $rules = self::sanitizeRules($rawRules);
        if (!self::hasAnyRule($rules)) {
            return ['ok' => false, 'error' => 'Please choose at least one filter rule for your smart shelf.'];
        }

        $cleanDesc = $description !== null && trim($description) !== ''
            ? mb_substr(trim($description), 0, 2000, 'UTF-8')
            : null;
        $sort = BookRepository::normalizeSort($sortOrder);
        $rulesJson = (string) json_encode($rules, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $now = gmdate('Y-m-d H:i:s');

        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO `smart_shelves` (name, description, rules_json, sort_order, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([$cleanName, $cleanDesc, $rulesJson, $sort, $now, $now]);
        } catch (\PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                return ['ok' => false, 'error' => 'A smart shelf with that name already exists.'];
            }
            throw $e;
        }

        return ['ok' => true, 'id' => (int) $this->pdo->lastInsertId()];
    }

    /**
     * @param array<string, mixed> $rawRules
     * @return array{ok: bool, error?: string}
     */
    public function update(int $id, string $name, ?string $description, array $rawRules, string $sortOrder = 'date_added_desc'): array
    {
        if ($this->findById($id) === null) {
            return ['ok' => false, 'error' => 'Smart shelf not found.'];
        }

        $cleanName = mb_substr(trim($name), 0, 180, 'UTF-8');
        if ($cleanName === '') {
            return ['ok' => false, 'error' => 'Smart shelf name is required.'];
        }

        if ($this->nameExists($cleanName, $id)) {
            return ['ok' => false, 'error' => 'Another smart shelf already uses that name.'];
        }

        $rules = self::sanitizeRules($rawRules);
        if (!self::hasAnyRule($rules)) {
            return ['ok' => false, 'error' => 'Please choose at least one filter rule for your smart shelf.'];
        }

        $cleanDesc = $description !== null && trim($description) !== ''
            ? mb_substr(trim($description), 0, 2000, 'UTF-8')
            : null;
        $sort = BookRepository::normalizeSort($sortOrder);
        $rulesJson = (string) json_encode($rules, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $now = gmdate('Y-m-d H:i:s');

        try {
            $stmt = $this->pdo->prepare(
                'UPDATE `smart_shelves`
                 SET name = ?, description = ?, rules_json = ?, sort_order = ?, updated_at = ?
                 WHERE id = ?'
            );
            $stmt->execute([$cleanName, $cleanDesc, $rulesJson, $sort, $now, $id]);
        } catch (\PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                return ['ok' => false, 'error' => 'Another smart shelf already uses that name.'];
            }
            throw $e;
        }

        return ['ok' => true];
    }

    public function delete(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM `smart_shelves` WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Sanitizes a smart shelf rule map to the exact filter contract supported by BookRepository::queryBooks().
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public static function sanitizeRules(array $raw): array
    {
        $q = trim((string) ($raw['q'] ?? ''));
        $status = trim((string) ($raw['status'] ?? ''));
        if (!in_array($status, FileValidator::READING_STATUSES, true)) {
            $status = '';
        }

        $format = strtolower(trim((string) ($raw['format'] ?? '')));
        if (!isset(FileValidator::FORMAT_MIME_MAP[$format])) {
            $format = '';
        }

        $favorite = !empty($raw['favorite']) && $raw['favorite'] !== '0' && $raw['favorite'] !== false;

        $ratingRaw = trim((string) ($raw['rating'] ?? ''));
        $rating = '';
        if ($ratingRaw === 'unrated') {
            $rating = 'unrated';
        } elseif (preg_match('/^[1-5]$/', $ratingRaw) === 1) {
            $rating = $ratingRaw;
        }

        $parseId = static function (mixed $val): ?int {
            if ($val === null || $val === '') {
                return null;
            }
            if (is_int($val)) {
                return $val > 0 ? $val : null;
            }
            $s = trim((string) $val);
            if (preg_match('/^\d+$/', $s) !== 1) {
                return null;
            }
            $i = (int) $s;
            return $i > 0 ? $i : null;
        };

        $language = trim((string) ($raw['language'] ?? ''));

        return [
            'q' => mb_substr($q, 0, 200, 'UTF-8'),
            'status' => $status,
            'format' => $format,
            'favorite' => $favorite,
            'rating' => $rating,
            'author' => $parseId($raw['author'] ?? null),
            'series' => $parseId($raw['series'] ?? null),
            'genre' => $parseId($raw['genre'] ?? null),
            'tag' => $parseId($raw['tag'] ?? null),
            'collection' => $parseId($raw['collection'] ?? null),
            'language' => mb_substr($language, 0, 32, 'UTF-8'),
        ];
    }

    /**
     * @param array<string, mixed> $rules
     */
    public static function hasAnyRule(array $rules): bool
    {
        return ($rules['q'] ?? '') !== ''
            || ($rules['status'] ?? '') !== ''
            || ($rules['format'] ?? '') !== ''
            || !empty($rules['favorite'])
            || ($rules['rating'] ?? '') !== ''
            || ($rules['author'] ?? null) !== null
            || ($rules['series'] ?? null) !== null
            || ($rules['genre'] ?? null) !== null
            || ($rules['tag'] ?? null) !== null
            || ($rules['collection'] ?? null) !== null
            || ($rules['language'] ?? '') !== '';
    }

    /**
     * Human-readable labels summarizing a smart shelf's active rules.
     *
     * @param array<string, mixed> $rules
     * @param array<string, list<array<string, mixed>>> $facets
     * @return list<string>
     */
    public static function describeRules(array $rules, array $facets = []): array
    {
        $lookup = static function (string $key, int $id) use ($facets): string {
            foreach ($facets[$key] ?? [] as $item) {
                if ((int) ($item['id'] ?? 0) === $id) {
                    return (string) ($item['name'] ?? ('#' . $id));
                }
            }
            return '#' . $id;
        };

        $pills = [];
        if (($rules['q'] ?? '') !== '') {
            $pills[] = 'Search: "' . $rules['q'] . '"';
        }
        if (!empty($rules['favorite'])) {
            $pills[] = 'Favorites';
        }
        if (($rules['status'] ?? '') !== '') {
            $pills[] = 'Status: ' . FileValidator::readingStatusLabel((string) $rules['status']);
        }
        if (($rules['format'] ?? '') !== '') {
            $pills[] = 'Format: ' . strtoupper((string) $rules['format']);
        }
        if (($rules['rating'] ?? '') !== '') {
            $pills[] = $rules['rating'] === 'unrated'
                ? 'Unrated'
                : ($rules['rating'] === '5' ? '5 Stars' : $rules['rating'] . '+ Stars');
        }
        if (($rules['collection'] ?? null) !== null) {
            $pills[] = 'Collection: ' . $lookup('collections', (int) $rules['collection']);
        }
        if (($rules['series'] ?? null) !== null) {
            $pills[] = 'Series: ' . $lookup('series', (int) $rules['series']);
        }
        if (($rules['author'] ?? null) !== null) {
            $pills[] = 'Author: ' . $lookup('authors', (int) $rules['author']);
        }
        if (($rules['genre'] ?? null) !== null) {
            $pills[] = 'Genre: ' . $lookup('genres', (int) $rules['genre']);
        }
        if (($rules['tag'] ?? null) !== null) {
            $pills[] = 'Tag: #' . $lookup('tags', (int) $rules['tag']);
        }
        if (($rules['language'] ?? '') !== '') {
            $pills[] = 'Language: ' . $rules['language'];
        }
        return $pills;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrateRow(array $row): array
    {
        $decoded = json_decode((string) ($row['rules_json'] ?? '{}'), true);
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'description' => $row['description'] !== null ? (string) $row['description'] : null,
            'rules' => self::sanitizeRules(is_array($decoded) ? $decoded : []),
            'sort_order' => BookRepository::normalizeSort((string) ($row['sort_order'] ?? 'date_added_desc')),
            'created_at' => (string) ($row['created_at'] ?? ''),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ];
    }

    private function nameExists(string $name, ?int $excludeId = null): bool
    {
        $sql = 'SELECT id FROM `smart_shelves` WHERE LOWER(name) = LOWER(?)';
        $params = [$name];
        if ($excludeId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeId;
        }
        $sql .= ' LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn() !== false;
    }
}
