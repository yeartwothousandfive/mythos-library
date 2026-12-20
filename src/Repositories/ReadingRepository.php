<?php

declare(strict_types=1);

namespace Mythos\Repositories;

use PDO;
use Throwable;

/**
 * Format-specific reading progress (one saved position per book + format) and reader preferences.
 */
final class ReadingRepository
{
    public const FORMATS = ['epub', 'pdf', 'cbz', 'cbr', 'mobi', 'txt'];
    public const MAX_POSITION_BYTES = 8192;

    private const PREFERENCES_KEY = 'reader_preferences';

    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Saved progress for one book, keyed by format.
     *
     * @return array<string, array<string, mixed>>
     */
    public function progressForBook(int $bookId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT book_file_id, format, position_json, location_label, progress_percent, updated_at
             FROM `reading_progress`
             WHERE book_id = :book_id
             ORDER BY updated_at DESC'
        );
        $stmt->execute([':book_id' => $bookId]);

        $byFormat = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $format = (string) $row['format'];
            if (isset($byFormat[$format])) {
                continue;
            }
            $byFormat[$format] = self::formatProgressRow($row);
        }

        return $byFormat;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function formatProgressRow(array $row): array
    {
        $position = json_decode((string) $row['position_json'], true);
        return [
            'book_file_id' => $row['book_file_id'] !== null ? (int) $row['book_file_id'] : null,
            'format' => (string) $row['format'],
            'position' => is_array($position) ? $position : null,
            'location_label' => $row['location_label'] !== null ? (string) $row['location_label'] : null,
            'progress_percent' => $row['progress_percent'] !== null ? (float) $row['progress_percent'] : null,
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    /**
     * Saved progress for a single book + format, or null if none yet.
     *
     * @return array<string, mixed>|null
     */
    public function progressForBookFormat(int $bookId, string $format): ?array
    {
        if (!in_array($format, self::FORMATS, true)) {
            return null;
        }
        $all = $this->progressForBook($bookId);
        return $all[$format] ?? null;
    }

    /**
     * Conflict-safe cross-device progress save.
     *
     * When $baseUpdatedAt is supplied and $force is false, checks whether another device saved
     * a strictly newer position since this client last synced. If so, does not overwrite and
     * returns `conflict => true` with the latest `server_progress` so the reader can prompt to jump.
     *
     * @param array<string, mixed> $position
     * @return array{ok: bool, conflict: bool, updated_at: ?string, server_progress: ?array<string, mixed>}
     */
    public function saveProgressWithSync(
        int $bookId,
        ?int $fileId,
        string $format,
        array $position,
        ?string $locationLabel,
        ?float $percent,
        ?string $baseUpdatedAt = null,
        bool $force = false
    ): array {
        if (!in_array($format, self::FORMATS, true)) {
            return ['ok' => false, 'conflict' => false, 'updated_at' => null, 'server_progress' => null];
        }

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            if (!$force && $baseUpdatedAt !== null && trim($baseUpdatedAt) !== '') {
                $current = $this->progressForBookFormatLocked($bookId, $format);
                if ($current !== null) {
                    $serverUpdated = (string) ($current['updated_at'] ?? '');
                    $serverTs = self::parseUtcTimestamp($serverUpdated);
                    $baseTs = self::parseUtcTimestamp($baseUpdatedAt);
                    if ($serverTs !== null && $baseTs !== null && $serverTs > $baseTs) {
                        if ($startedTx && $this->pdo->inTransaction()) {
                            $this->pdo->commit();
                        }
                        return [
                            'ok' => false,
                            'conflict' => true,
                            'updated_at' => $serverUpdated,
                            'server_progress' => $current,
                        ];
                    }
                }
            }

            $saved = $this->saveProgress($bookId, $fileId, $format, $position, $locationLabel, $percent);
            if (!$saved) {
                if ($startedTx && $this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                return ['ok' => false, 'conflict' => false, 'updated_at' => null, 'server_progress' => null];
            }

            $latest = $this->progressForBookFormat($bookId, $format);
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return [
                'ok' => true,
                'conflict' => false,
                'updated_at' => $latest !== null ? (string) ($latest['updated_at'] ?? gmdate('Y-m-d H:i:s')) : gmdate('Y-m-d H:i:s'),
                'server_progress' => $latest,
            ];
        } catch (Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Parses either `YYYY-MM-DD HH:MM:SS` (UTC) or ISO-8601 (`...Z` / `+00:00`) timestamps cleanly.
     */
    private static function parseUtcTimestamp(string $raw): ?int
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        try {
            $dt = new \DateTimeImmutable($trimmed, new \DateTimeZone('UTC'));
            return $dt->getTimestamp();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function progressForBookFormatLocked(int $bookId, string $format): ?array
    {
        $isMysql = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $sql = 'SELECT id, book_id, book_file_id, format, position_json, location_label, progress_percent, updated_at
                FROM `reading_progress`
                WHERE book_id = :book_id AND format = :format
                LIMIT 1' . ($isMysql ? ' FOR UPDATE' : '');
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':book_id' => $bookId, ':format' => $format]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $position = json_decode((string) $row['position_json'], true);
        return [
            'book_file_id' => $row['book_file_id'] !== null ? (int) $row['book_file_id'] : null,
            'format' => (string) $row['format'],
            'position' => is_array($position) ? $position : null,
            'location_label' => $row['location_label'] !== null ? (string) $row['location_label'] : null,
            'progress_percent' => $row['progress_percent'] !== null ? (float) $row['progress_percent'] : null,
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    /**
     * Saves (inserts or updates) the position for a book + format and bumps "last opened".
     *
     * @param array<string, mixed> $position
     */
    public function saveProgress(
        int $bookId,
        ?int $fileId,
        string $format,
        array $position,
        ?string $locationLabel,
        ?float $percent
    ): bool {
        if (!in_array($format, self::FORMATS, true)) {
            return false;
        }

        $positionJson = json_encode($position, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($positionJson === false || strlen($positionJson) > self::MAX_POSITION_BYTES) {
            return false;
        }

        $percent = $percent !== null ? round(max(0.0, min(100.0, $percent)), 2) : null;
        $locationLabel = $locationLabel !== null ? mb_substr($locationLabel, 0, 255) : null;
        $now = gmdate('Y-m-d H:i:s');

        $params = [
            ':file_id' => $fileId,
            ':position' => $positionJson,
            ':label' => $locationLabel,
            ':percent' => $percent,
            ':now' => $now,
            ':book_id' => $bookId,
            ':format' => $format,
        ];

        $existing = $this->pdo->prepare(
            'SELECT id FROM `reading_progress` WHERE book_id = :book_id AND format = :format LIMIT 1'
        );
        $existing->execute([':book_id' => $bookId, ':format' => $format]);
        $existingId = $existing->fetchColumn();

        $update = static function (PDO $pdo, int $id, array $p): void {
            $stmt = $pdo->prepare(
                'UPDATE `reading_progress`
                 SET book_file_id = :file_id, position_json = :position, location_label = :label,
                     progress_percent = :percent, updated_at = :now
                 WHERE id = :id'
            );
            $stmt->execute([
                ':file_id' => $p[':file_id'],
                ':position' => $p[':position'],
                ':label' => $p[':label'],
                ':percent' => $p[':percent'],
                ':now' => $p[':now'],
                ':id' => $id,
            ]);
        };

        if ($existingId !== false) {
            $update($this->pdo, (int) $existingId, $params);
        } else {
            try {
                $insert = $this->pdo->prepare(
                    'INSERT INTO `reading_progress`
                        (book_id, book_file_id, format, position_json, location_label, progress_percent, updated_at)
                     VALUES (:book_id, :file_id, :format, :position, :label, :percent, :now)'
                );
                $insert->execute($params);
            } catch (\PDOException $e) {
                if ((string) $e->getCode() !== '23000') {
                    throw $e;
                }
                // Two saves raced on the unique (book_id, format) key: the row exists now, so update it.
                $existing->execute([':book_id' => $bookId, ':format' => $format]);
                $racedId = $existing->fetchColumn();
                if ($racedId === false) {
                    throw $e;
                }
                $update($this->pdo, (int) $racedId, $params);
            }
        }

        $this->markOpened($bookId, $percent);

        return true;
    }

    /**
     * Records that the book was opened: updates last_opened_at and moves "not started" books to "reading".
     * Reaching the end (>= 99%) marks a book as finished unless the user already set another final state.
     */
    public function markOpened(int $bookId, ?float $percent = null): void
    {
        $stmt = $this->pdo->prepare('SELECT reading_status, started_at, finished_at FROM `books` WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $bookId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return;
        }

        $now = gmdate('Y-m-d H:i:s');
        $status = (string) $row['reading_status'];
        $startedAt = $row['started_at'];
        $finishedAt = $row['finished_at'];

        if ($status === 'not_started') {
            $status = 'reading';
            $startedAt = $startedAt ?? $now;
        }
        if ($percent !== null && $percent >= 99.0 && in_array($status, ['reading', 'paused'], true)) {
            $status = 'finished';
            $finishedAt = $finishedAt ?? $now;
        }

        $upd = $this->pdo->prepare(
            'UPDATE `books`
             SET last_opened_at = :now, reading_status = :status, started_at = :started_at, finished_at = :finished_at
             WHERE id = :id'
        );
        $upd->execute([
            ':now' => $now,
            ':status' => $status,
            ':started_at' => $startedAt,
            ':finished_at' => $finishedAt,
            ':id' => $bookId,
        ]);
    }

    /**
     * Batch-loads per-format reading progress across multiple books in a single query.
     * Passing null loads all rows (used for full /api/v1/sync).
     *
     * @param list<int>|null $bookIds
     * @return array<int, array<string, array<string, mixed>>>
     */
    public function progressForBooks(?array $bookIds = null): array
    {
        $map = [];
        if ($bookIds === null) {
            $stmt = $this->pdo->query(
                'SELECT * FROM `reading_progress` ORDER BY book_id ASC, updated_at DESC, id DESC'
            );
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } else {
            $cleanIds = array_values(array_unique(array_filter(array_map('intval', $bookIds), static fn (int $v): bool => $v > 0)));
            if ($cleanIds === []) {
                return [];
            }
            $rows = [];
            foreach (array_chunk($cleanIds, 500) as $chunk) {
                $ph = implode(',', array_fill(0, count($chunk), '?'));
                $stmt = $this->pdo->prepare(
                    "SELECT * FROM `reading_progress` WHERE book_id IN ({$ph}) ORDER BY book_id ASC, updated_at DESC, id DESC"
                );
                $stmt->execute($chunk);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $rows[] = $r;
                }
            }
        }

        foreach ($rows as $row) {
            $bid = (int) $row['book_id'];
            $fmt = (string) $row['format'];
            if (!isset($map[$bid][$fmt])) {
                $map[$bid][$fmt] = self::formatProgressRow($row);
            }
        }

        return $map;
    }

    /**
     * Latest known progress percentage per book (most recently saved format wins).
     * Optionally scoped to `$bookIds` to avoid full-table scans on paginated views.
     *
     * @param list<int>|null $bookIds
     * @return array<int, float>
     */
    public function latestPercentByBook(?array $bookIds = null): array
    {
        $map = [];
        if ($bookIds === null) {
            $stmt = $this->pdo->query(
                'SELECT book_id, progress_percent FROM `reading_progress` ORDER BY updated_at ASC, id ASC'
            );
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } else {
            $cleanIds = array_values(array_unique(array_filter(array_map('intval', $bookIds), static fn (int $v): bool => $v > 0)));
            if ($cleanIds === []) {
                return [];
            }
            $rows = [];
            foreach (array_chunk($cleanIds, 500) as $chunk) {
                $ph = implode(',', array_fill(0, count($chunk), '?'));
                $stmt = $this->pdo->prepare(
                    "SELECT book_id, progress_percent FROM `reading_progress` WHERE book_id IN ({$ph}) ORDER BY updated_at ASC, id ASC"
                );
                $stmt->execute($chunk);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $rows[] = $r;
                }
            }
        }

        foreach ($rows as $row) {
            if ($row['progress_percent'] !== null) {
                $map[(int) $row['book_id']] = (float) $row['progress_percent'];
            }
        }

        return $map;
    }

    /**
     * Most recently read, unfinished books for "Continue reading".
     *
     * @return list<array<string, mixed>>
     */
    public function continueReading(int $limit = 8): array
    {
        $limit = max(1, min(30, $limit));
        // Each book has at most 6 formats, so 6*limit bounds the SQL fetch safely
        $sqlLimit = $limit * 6;
        $stmt = $this->pdo->query(
            "SELECT b.id, b.title, b.cover_storage_key, rp.format, rp.progress_percent, rp.updated_at
             FROM `reading_progress` rp
             INNER JOIN `books` b ON b.id = rp.book_id
             WHERE b.reading_status IN ('reading', 'paused')
             ORDER BY rp.updated_at DESC, rp.id DESC
             LIMIT {$sqlLimit}"
        );
        if ($stmt === false) {
            return [];
        }

        $seen = [];
        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $bookId = (int) $row['id'];
            if (isset($seen[$bookId])) {
                continue;
            }
            $seen[$bookId] = true;
            $items[] = [
                'id' => $bookId,
                'title' => (string) $row['title'],
                'cover_storage_key' => $row['cover_storage_key'] !== null ? (string) $row['cover_storage_key'] : null,
                'format' => (string) $row['format'],
                'progress_percent' => $row['progress_percent'] !== null ? (float) $row['progress_percent'] : 0.0,
            ];
            if (count($items) >= $limit) {
                break;
            }
        }

        return $items;
    }

    /**
     * The single most recently read unfinished book (drives the "Reading" tab), or null.
     *
     * @return array<string, mixed>|null
     */
    public function lastReading(): ?array
    {
        $items = $this->continueReading(1);

        return $items[0] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public function preferences(): array
    {
        $stmt = $this->pdo->prepare('SELECT setting_value FROM `app_settings` WHERE setting_key = :k LIMIT 1');
        try {
            $stmt->execute([':k' => self::PREFERENCES_KEY]);
            $raw = $stmt->fetchColumn();
        } catch (Throwable) {
            return self::defaultPreferences();
        }
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return self::sanitizePreferences(is_array($decoded) ? $decoded : []);
    }

    /**
     * Merges a partial preference update into the stored preferences.
     *
     * @param array<string, mixed> $partial
     * @return array<string, mixed>
     */
    public function updatePreferences(array $partial): array
    {
        $merged = self::sanitizePreferences(array_merge($this->preferences(), $partial));
        $value = (string) json_encode($merged);
        $now = gmdate('Y-m-d H:i:s');

        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            $stmt = $this->pdo->prepare(
                'INSERT INTO `app_settings` (setting_key, setting_value, updated_at)
                 VALUES (:k, :val, :now)
                 ON DUPLICATE KEY UPDATE setting_value = :val2, updated_at = :now2'
            );
            $stmt->execute([
                ':k' => self::PREFERENCES_KEY,
                ':val' => $value,
                ':now' => $now,
                ':val2' => $value,
                ':now2' => $now,
            ]);
        } else {
            $stmt = $this->pdo->prepare(
                'INSERT INTO `app_settings` (setting_key, setting_value, updated_at)
                 VALUES (:k, :val, :now)
                 ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value, updated_at = excluded.updated_at'
            );
            $stmt->execute([
                ':k' => self::PREFERENCES_KEY,
                ':val' => $value,
                ':now' => $now,
            ]);
        }

        return $merged;
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaultPreferences(): array
    {
        return [
            'theme' => 'auto',
            'fontSize' => 100,
            'fontFamily' => 'publisher',
            'lineHeight' => 1.6,
            'flow' => 'paginated',
            'justify' => true,
            'comicFit' => 'page',
            'mangaMode' => false,
        ];
    }

    /**
     * Whitelists and clamps reader preference values.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function sanitizePreferences(array $input): array
    {
        $out = self::defaultPreferences();

        if (isset($input['theme']) && in_array($input['theme'], ['auto', 'dark', 'light', 'sepia'], true)) {
            $out['theme'] = $input['theme'];
        }
        if (isset($input['fontSize']) && is_numeric($input['fontSize'])) {
            $out['fontSize'] = (int) max(70, min(260, (int) $input['fontSize']));
        }
        if (isset($input['fontFamily']) && in_array($input['fontFamily'], ['publisher', 'serif', 'sans', 'mono'], true)) {
            $out['fontFamily'] = $input['fontFamily'];
        }
        if (isset($input['lineHeight']) && is_numeric($input['lineHeight'])) {
            $out['lineHeight'] = round(max(1.1, min(2.4, (float) $input['lineHeight'])), 2);
        }
        if (isset($input['flow']) && in_array($input['flow'], ['paginated', 'scrolled'], true)) {
            $out['flow'] = $input['flow'];
        }
        if (isset($input['justify'])) {
            $out['justify'] = filter_var($input['justify'], FILTER_VALIDATE_BOOLEAN);
        }
        if (isset($input['comicFit']) && in_array($input['comicFit'], ['page', 'width'], true)) {
            $out['comicFit'] = $input['comicFit'];
        }
        if (isset($input['mangaMode'])) {
            $out['mangaMode'] = filter_var($input['mangaMode'], FILTER_VALIDATE_BOOLEAN);
        }

        return $out;
    }
}
