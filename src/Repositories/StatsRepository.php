<?php

declare(strict_types=1);

namespace Mythos\Repositories;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Phase 5 — Reading history session tracking and personal library & reading statistics.
 */
final class StatsRepository
{
    public const MAX_SESSION_SECONDS = 86400; // 24 hours cap per single session

    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public static function formatDuration(int $seconds): string
    {
        if ($seconds <= 0) {
            return '0m';
        }
        if ($seconds < 60) {
            return $seconds . 's';
        }
        $totalMinutes = (int) round($seconds / 60);
        if ($totalMinutes < 60) {
            return $totalMinutes . 'm';
        }
        $hours = intdiv($totalMinutes, 60);
        $mins = $totalMinutes % 60;
        if ($mins === 0) {
            return $hours . 'h';
        }

        return $hours . 'h ' . $mins . 'm';
    }

    // =========================================================================
    // Reading History Sessions
    // =========================================================================

    public function startSession(
        int $bookId,
        ?int $fileId,
        ?string $format,
        ?float $progressStart = null,
        ?string $openedAt = null
    ): int {
        $cleanFormat = ($format !== null && in_array($format, ReadingRepository::FORMATS, true)) ? $format : null;
        $startPct = $progressStart !== null ? round(max(0.0, min(100.0, $progressStart)), 2) : null;
        $now = $openedAt ?? gmdate('Y-m-d H:i:s');

        $stmt = $this->pdo->prepare(
            'INSERT INTO `reading_history`
                (book_id, book_file_id, format, opened_at, ended_at, duration_seconds, progress_start, progress_end)
             VALUES (:book_id, :file_id, :format, :opened_at, :ended_at, 0, :p_start, :p_end)'
        );
        $stmt->execute([
            ':book_id' => $bookId,
            ':file_id' => $fileId,
            ':format' => $cleanFormat,
            ':opened_at' => $now,
            ':ended_at' => $now,
            ':p_start' => $startPct,
            ':p_end' => $startPct,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function updateSession(
        int $bookId,
        int $sessionId,
        int $durationSeconds,
        ?float $progressEnd = null,
        ?string $endedAt = null
    ): bool {
        $check = $this->pdo->prepare(
            'SELECT id, duration_seconds, progress_start, progress_end, ended_at FROM `reading_history` WHERE id = :id AND book_id = :book_id LIMIT 1'
        );
        $check->execute([':id' => $sessionId, ':book_id' => $bookId]);
        $row = $check->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return false;
        }

        $clamped = max(0, min(self::MAX_SESSION_SECONDS, $durationSeconds));
        $storedDuration = (int) $row['duration_seconds'];
        $isStaleBeacon = $clamped < $storedDuration;
        // Never shrink stored duration if an older beacon arrives late
        $finalDuration = max($storedDuration, $clamped);
        $endPct = $progressEnd !== null ? round(max(0.0, min(100.0, $progressEnd)), 2) : null;
        $storedEndPct = $row['progress_end'] !== null ? (float) $row['progress_end'] : null;
        $now = $endedAt ?? gmdate('Y-m-d H:i:s');
        $finalEnded = ($isStaleBeacon && !empty($row['ended_at'])) ? (string) $row['ended_at'] : $now;

        $sql = 'UPDATE `reading_history`
                SET duration_seconds = :dur, ended_at = :ended';
        $params = [
            ':dur' => $finalDuration,
            ':ended' => $finalEnded,
            ':id' => $sessionId,
            ':book_id' => $bookId,
        ];
        if ($endPct !== null && (!$isStaleBeacon || $storedEndPct === null || $endPct > $storedEndPct)) {
            $sql .= ', progress_end = :p_end';
            $params[':p_end'] = $endPct;
            if ($row['progress_start'] === null) {
                $sql .= ', progress_start = :p_start';
                $params[':p_start'] = $endPct;
            }
        }
        $sql .= ' WHERE id = :id AND book_id = :book_id';

        $upd = $this->pdo->prepare($sql);
        $upd->execute($params);

        return true;
    }

    public function deleteHistoryEntry(int $historyId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM `reading_history` WHERE id = :id');
        $stmt->execute([':id' => $historyId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * @return array{total_seconds: int, session_count: int, last_session_at: ?string}
     */
    public function bookReadingSummary(int $bookId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS cnt, COALESCE(SUM(duration_seconds), 0) AS total_sec, MAX(opened_at) AS last_at
             FROM `reading_history`
             WHERE book_id = :book_id'
        );
        $stmt->execute([':book_id' => $bookId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'total_seconds' => (int) ($row['total_sec'] ?? 0),
            'session_count' => (int) ($row['cnt'] ?? 0),
            'last_session_at' => isset($row['last_at']) && $row['last_at'] !== null ? (string) $row['last_at'] : null,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listHistoryForBook(int $bookId, int $limit = 20): array
    {
        return $this->listRecentHistory($limit, $bookId);
    }

    public function countHistory(?int $bookId = null): int
    {
        if ($bookId !== null) {
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM `reading_history` WHERE book_id = :book_id');
            $stmt->execute([':book_id' => $bookId]);
            return (int) $stmt->fetchColumn();
        }
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM `reading_history`');
        return $stmt !== false ? (int) $stmt->fetchColumn() : 0;
    }

    /**
     * Lightweight scoped summary for /history KPIs (avoids hydrating full overview() on every page load).
     *
     * @return array{total_sessions: int, total_seconds: int}
     */
    public function historySummary(?int $bookId = null): array
    {
        if ($bookId !== null) {
            $stmt = $this->pdo->prepare(
                'SELECT COUNT(*) AS cnt, COALESCE(SUM(duration_seconds), 0) AS total_sec FROM `reading_history` WHERE book_id = :book_id'
            );
            $stmt->execute([':book_id' => $bookId]);
        } else {
            $stmt = $this->pdo->query(
                'SELECT COUNT(*) AS cnt, COALESCE(SUM(duration_seconds), 0) AS total_sec FROM `reading_history`'
            );
        }
        $row = $stmt !== false ? ($stmt->fetch(PDO::FETCH_ASSOC) ?: []) : [];
        return [
            'total_sessions' => (int) ($row['cnt'] ?? 0),
            'total_seconds' => (int) ($row['total_sec'] ?? 0),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listRecentHistory(int $limit = 60, ?int $bookId = null, int $offset = 0): array
    {
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);
        $sql = 'SELECT rh.id, rh.book_id, rh.book_file_id, rh.format, rh.opened_at, rh.ended_at,
                       rh.duration_seconds, rh.progress_start, rh.progress_end,
                       b.title AS book_title, b.cover_storage_key, b.reading_status
                FROM `reading_history` rh
                INNER JOIN `books` b ON b.id = rh.book_id';
        $params = [];
        if ($bookId !== null) {
            $sql .= ' WHERE rh.book_id = :book_id';
            $params[':book_id'] = $bookId;
        }
        $sql .= " ORDER BY rh.opened_at DESC, rh.id DESC LIMIT {$limit} OFFSET {$offset}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if ($rows === []) {
            return [];
        }

        // Attach author names in a single query
        $bookIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['book_id'], $rows)));
        $authorsByBook = $this->authorsForBooks($bookIds);

        return array_map(static function (array $row) use ($authorsByBook): array {
            $bid = (int) $row['book_id'];
            $pStart = $row['progress_start'] !== null ? (float) $row['progress_start'] : null;
            $pEnd = $row['progress_end'] !== null ? (float) $row['progress_end'] : null;
            $delta = ($pStart !== null && $pEnd !== null) ? round($pEnd - $pStart, 1) : null;

            return [
                'id' => (int) $row['id'],
                'book_id' => $bid,
                'book_file_id' => $row['book_file_id'] !== null ? (int) $row['book_file_id'] : null,
                'format' => $row['format'] !== null ? (string) $row['format'] : null,
                'opened_at' => (string) $row['opened_at'],
                'ended_at' => $row['ended_at'] !== null ? (string) $row['ended_at'] : null,
                'duration_seconds' => (int) $row['duration_seconds'],
                'progress_start' => $pStart,
                'progress_end' => $pEnd,
                'progress_delta' => $delta,
                'book_title' => (string) $row['book_title'],
                'cover_storage_key' => $row['cover_storage_key'] !== null ? (string) $row['cover_storage_key'] : null,
                'reading_status' => (string) $row['reading_status'],
                'authors' => $authorsByBook[$bid] ?? [],
            ];
        }, $rows);
    }

    // =========================================================================
    // Personal Library & Reading Statistics
    // =========================================================================

    /**
     * Computes full personal reading & library statistics.
     * Accepts optional $nowUtc timestamp for deterministic testing.
     *
     * @return array<string, mixed>
     */
    public function overview(?DateTimeImmutable $nowUtc = null): array
    {
        $now = $nowUtc ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $todayStr = $now->format('Y-m-d');
        $currentYear = $now->format('Y');
        $currentMonth = $now->format('Y-m');
        $cut7d = $now->modify('-6 days')->format('Y-m-d');
        $cut30d = $now->modify('-29 days')->format('Y-m-d');

        // 1. Books snapshot
        $booksStmt = $this->pdo->query(
            'SELECT id, title, cover_storage_key, reading_status, is_favorite, personal_rating,
                    started_at, finished_at, last_opened_at, created_at
             FROM `books`'
        );
        $allBooks = $booksStmt !== false ? $booksStmt->fetchAll(PDO::FETCH_ASSOC) : [];

        $statusCounts = [
            'not_started' => 0,
            'reading' => 0,
            'paused' => 0,
            'finished' => 0,
            'abandoned' => 0,
        ];
        $ratingDist = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
        $ratingSum = 0;
        $ratedCount = 0;
        $favoritesCount = 0;
        $finishedThisYear = 0;
        $finishedThisMonth = 0;
        $addedThisYear = 0;
        $finishedByMonth = [];
        $recentlyFinished = [];
        $booksById = [];

        foreach ($allBooks as $b) {
            $bid = (int) $b['id'];
            $booksById[$bid] = $b;
            $st = (string) $b['reading_status'];
            if (isset($statusCounts[$st])) {
                $statusCounts[$st]++;
            }
            if (!empty($b['is_favorite'])) {
                $favoritesCount++;
            }
            if ($b['personal_rating'] !== null) {
                $r = (int) $b['personal_rating'];
                if ($r >= 1 && $r <= 5) {
                    $ratingDist[$r]++;
                    $ratingSum += $r;
                    $ratedCount++;
                }
            }
            $createdAt = (string) ($b['created_at'] ?? '');
            if (str_starts_with($createdAt, $currentYear)) {
                $addedThisYear++;
            }
            $finishedAt = $b['finished_at'] !== null ? (string) $b['finished_at'] : '';
            if ($st === 'finished' && $finishedAt !== '') {
                if (str_starts_with($finishedAt, $currentYear)) {
                    $finishedThisYear++;
                }
                if (str_starts_with($finishedAt, $currentMonth)) {
                    $finishedThisMonth++;
                }
                $mKey = substr($finishedAt, 0, 7);
                $finishedByMonth[$mKey] = ($finishedByMonth[$mKey] ?? 0) + 1;
                $recentlyFinished[] = [
                    'id' => $bid,
                    'title' => (string) $b['title'],
                    'cover_storage_key' => $b['cover_storage_key'] !== null ? (string) $b['cover_storage_key'] : null,
                    'finished_at' => $finishedAt,
                    'personal_rating' => $b['personal_rating'] !== null ? (int) $b['personal_rating'] : null,
                ];
            }
        }

        usort($recentlyFinished, static fn (array $a, array $b): int => strcmp((string) $b['finished_at'], (string) $a['finished_at']));
        $recentlyFinished = array_slice($recentlyFinished, 0, 6);

        // 2. Files & Formats
        $filesStmt = $this->pdo->query(
            'SELECT format, COUNT(*) AS cnt, COALESCE(SUM(file_size_bytes), 0) AS bytes
             FROM `book_files`
             GROUP BY format'
        );
        $formatBreakdown = [];
        $totalFiles = 0;
        $totalBytes = 0;
        if ($filesStmt !== false) {
            foreach ($filesStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $cnt = (int) $row['cnt'];
                $bytes = (int) $row['bytes'];
                $totalFiles += $cnt;
                $totalBytes += $bytes;
                $formatBreakdown[] = [
                    'format' => (string) $row['format'],
                    'count' => $cnt,
                    'bytes' => $bytes,
                ];
            }
        }
        usort($formatBreakdown, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        // 3. Organization & Annotation counts
        $collectionsCount = (int) $this->pdo->query('SELECT COUNT(*) FROM `collections`')->fetchColumn();
        $seriesCount = (int) $this->pdo->query('SELECT COUNT(*) FROM `series`')->fetchColumn();
        $authorsCount = (int) $this->pdo->query('SELECT COUNT(*) FROM `authors`')->fetchColumn();
        $bookmarksCount = (int) $this->pdo->query('SELECT COUNT(*) FROM `bookmarks`')->fetchColumn();
        $highlightsCount = (int) $this->pdo->query('SELECT COUNT(*) FROM `highlights`')->fetchColumn();
        $notesCount = (int) $this->pdo->query('SELECT COUNT(*) FROM `notes`')->fetchColumn();

        // 4. Reading history aggregation
        $histStmt = $this->pdo->query(
            'SELECT id, book_id, opened_at, duration_seconds, progress_start, progress_end
             FROM `reading_history`
             ORDER BY opened_at ASC'
        );
        $allSessions = $histStmt !== false ? $histStmt->fetchAll(PDO::FETCH_ASSOC) : [];

        $totalSeconds = 0;
        $seconds7d = 0;
        $seconds30d = 0;
        $secondsYear = 0;
        $totalSessions = count($allSessions);
        $secondsByDay = [];
        $sessionsByDay = [];
        $secondsByMonth = [];
        $sessionsByMonth = [];
        $secondsByBook = [];
        $sessionsByBook = [];
        $activeDates = [];

        foreach ($allSessions as $s) {
            $dur = max(0, (int) $s['duration_seconds']);
            $opened = (string) $s['opened_at'];
            $dayKey = substr($opened, 0, 10);
            $monthKey = substr($opened, 0, 7);
            $bid = (int) $s['book_id'];

            $totalSeconds += $dur;
            if ($dayKey >= $cut7d && $dayKey <= $todayStr) {
                $seconds7d += $dur;
            }
            if ($dayKey >= $cut30d && $dayKey <= $todayStr) {
                $seconds30d += $dur;
            }
            if (str_starts_with($dayKey, $currentYear)) {
                $secondsYear += $dur;
            }

            if (strlen($dayKey) === 10) {
                $secondsByDay[$dayKey] = ($secondsByDay[$dayKey] ?? 0) + $dur;
                $sessionsByDay[$dayKey] = ($sessionsByDay[$dayKey] ?? 0) + 1;
                $activeDates[$dayKey] = true;
            }
            if (strlen($monthKey) === 7) {
                $secondsByMonth[$monthKey] = ($secondsByMonth[$monthKey] ?? 0) + $dur;
                $sessionsByMonth[$monthKey] = ($sessionsByMonth[$monthKey] ?? 0) + 1;
            }

            $secondsByBook[$bid] = ($secondsByBook[$bid] ?? 0) + $dur;
            $sessionsByBook[$bid] = ($sessionsByBook[$bid] ?? 0) + 1;
        }

        // Compute streaks from distinct active UTC days
        [$currentStreak, $longestStreak] = $this->computeStreaks(array_keys($activeDates), $now);

        // Last 30 days daily activity series
        $dailyActivity = [];
        for ($i = 29; $i >= 0; $i--) {
            $d = $now->modify("-{$i} days");
            $key = $d->format('Y-m-d');
            $dailyActivity[] = [
                'date' => $key,
                'label' => $d->format('M j'),
                'short' => $d->format('j'),
                'seconds' => $secondsByDay[$key] ?? 0,
                'minutes' => (int) round(($secondsByDay[$key] ?? 0) / 60),
                'sessions' => $sessionsByDay[$key] ?? 0,
            ];
        }

        // Last 12 months monthly activity series
        $monthlyActivity = [];
        $firstOfCurrentMonth = new DateTimeImmutable($now->format('Y-m-01'), new DateTimeZone('UTC'));
        for ($i = 11; $i >= 0; $i--) {
            $m = $firstOfCurrentMonth->modify("-{$i} months");
            $key = $m->format('Y-m');
            $monthlyActivity[] = [
                'month' => $key,
                'label' => $m->format('M'),
                'full_label' => $m->format('M Y'),
                'finished_count' => $finishedByMonth[$key] ?? 0,
                'seconds' => $secondsByMonth[$key] ?? 0,
                'minutes' => (int) round(($secondsByMonth[$key] ?? 0) / 60),
                'sessions' => $sessionsByMonth[$key] ?? 0,
            ];
        }

        // Most read books (top 6 by reading time, falling back to session count)
        $mostRead = [];
        foreach ($secondsByBook as $bid => $sec) {
            if (!isset($booksById[$bid])) {
                continue;
            }
            $b = $booksById[$bid];
            $mostRead[] = [
                'id' => $bid,
                'title' => (string) $b['title'],
                'cover_storage_key' => $b['cover_storage_key'] !== null ? (string) $b['cover_storage_key'] : null,
                'reading_status' => (string) $b['reading_status'],
                'total_seconds' => $sec,
                'session_count' => $sessionsByBook[$bid] ?? 0,
            ];
        }
        usort($mostRead, static function (array $a, array $b): int {
            $cmp = $b['total_seconds'] <=> $a['total_seconds'];
            return $cmp !== 0 ? $cmp : ($b['session_count'] <=> $a['session_count']);
        });
        $mostRead = array_slice($mostRead, 0, 6);

        // Top genres
        $topGenres = $this->topGenres(8);

        // Top authors
        $topAuthors = $this->topAuthors($secondsByBook, 8);

        return [
            'catalog' => [
                'total_books' => count($allBooks),
                'total_files' => $totalFiles,
                'total_size_bytes' => $totalBytes,
                'favorites_count' => $favoritesCount,
                'rated_count' => $ratedCount,
                'average_rating' => $ratedCount > 0 ? round($ratingSum / $ratedCount, 2) : null,
                'collections_count' => $collectionsCount,
                'series_count' => $seriesCount,
                'authors_count' => $authorsCount,
                'books_added_this_year' => $addedThisYear,
            ],
            'status_counts' => $statusCounts,
            'format_breakdown' => $formatBreakdown,
            'rating_distribution' => $ratingDist,
            'annotations' => [
                'bookmarks' => $bookmarksCount,
                'highlights' => $highlightsCount,
                'notes' => $notesCount,
                'total' => $bookmarksCount + $highlightsCount + $notesCount,
            ],
            'reading' => [
                'total_seconds' => $totalSeconds,
                'seconds_7d' => $seconds7d,
                'seconds_30d' => $seconds30d,
                'seconds_year' => $secondsYear,
                'total_sessions' => $totalSessions,
                'average_session_seconds' => $totalSessions > 0 ? (int) round($totalSeconds / $totalSessions) : 0,
                'books_finished_total' => $statusCounts['finished'],
                'books_finished_year' => $finishedThisYear,
                'books_finished_month' => $finishedThisMonth,
                'current_streak_days' => $currentStreak,
                'longest_streak_days' => $longestStreak,
                'active_days_total' => count($activeDates),
            ],
            'daily_activity' => $dailyActivity,
            'monthly_activity' => $monthlyActivity,
            'most_read' => $mostRead,
            'recently_finished' => $recentlyFinished,
            'top_genres' => $topGenres,
            'top_authors' => $topAuthors,
            'current_year' => $currentYear,
        ];
    }

    /**
     * @param list<string> $dateStrings YYYY-MM-DD UTC dates
     * @return array{0: int, 1: int} [currentStreak, longestStreak]
     */
    private function computeStreaks(array $dateStrings, DateTimeImmutable $nowUtc): array
    {
        if ($dateStrings === []) {
            return [0, 0];
        }

        $unique = array_values(array_unique($dateStrings));
        sort($unique);
        $dateSet = array_flip($unique);

        // Longest streak across all sorted dates
        $longest = 0;
        $run = 0;
        $prevTs = null;
        foreach ($unique as $dStr) {
            $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $dStr, new DateTimeZone('UTC'));
            if ($dt === false) {
                continue;
            }
            $dayNum = (int) floor($dt->getTimestamp() / 86400);
            if ($prevTs !== null && $dayNum === $prevTs + 1) {
                $run++;
            } else {
                $run = 1;
            }
            if ($run > $longest) {
                $longest = $run;
            }
            $prevTs = $dayNum;
        }

        // Current streak: counts consecutive days ending today (or yesterday if not read yet today)
        $today = $nowUtc->format('Y-m-d');
        $yesterday = $nowUtc->modify('-1 day')->format('Y-m-d');
        $cursor = null;
        if (isset($dateSet[$today])) {
            $cursor = $nowUtc;
        } elseif (isset($dateSet[$yesterday])) {
            $cursor = $nowUtc->modify('-1 day');
        }

        $current = 0;
        while ($cursor !== null && isset($dateSet[$cursor->format('Y-m-d')])) {
            $current++;
            $cursor = $cursor->modify('-1 day');
        }

        return [$current, $longest];
    }

    /**
     * @return list<array{id: int, name: string, book_count: int, finished_count: int}>
     */
    private function topGenres(int $limit): array
    {
        $stmt = $this->pdo->query(
            "SELECT g.id, g.name,
                    COUNT(bg.book_id) AS book_count,
                    SUM(CASE WHEN b.reading_status = 'finished' THEN 1 ELSE 0 END) AS finished_count
             FROM `genres` g
             INNER JOIN `book_genres` bg ON bg.genre_id = g.id
             INNER JOIN `books` b ON b.id = bg.book_id
             GROUP BY g.id, g.name
             ORDER BY book_count DESC, LOWER(g.name) ASC
             LIMIT " . max(1, min(20, $limit))
        );
        if ($stmt === false) {
            return [];
        }

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'book_count' => (int) $r['book_count'],
            'finished_count' => (int) ($r['finished_count'] ?? 0),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @param array<int, int> $secondsByBook
     * @return list<array{id: int, name: string, book_count: int, finished_count: int, total_seconds: int}>
     */
    private function topAuthors(array $secondsByBook, int $limit): array
    {
        $stmt = $this->pdo->query(
            "SELECT a.id, a.name, ba.book_id, b.reading_status
             FROM `authors` a
             INNER JOIN `book_authors` ba ON ba.author_id = a.id AND ba.role = 'author'
             INNER JOIN `books` b ON b.id = ba.book_id"
        );
        if ($stmt === false) {
            return [];
        }

        $byAuthor = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $aid = (int) $row['id'];
            $bid = (int) $row['book_id'];
            if (!isset($byAuthor[$aid])) {
                $byAuthor[$aid] = [
                    'id' => $aid,
                    'name' => (string) $row['name'],
                    'books' => [],
                    'finished_count' => 0,
                    'total_seconds' => 0,
                ];
            }
            if (!isset($byAuthor[$aid]['books'][$bid])) {
                $byAuthor[$aid]['books'][$bid] = true;
                if ((string) $row['reading_status'] === 'finished') {
                    $byAuthor[$aid]['finished_count']++;
                }
                $byAuthor[$aid]['total_seconds'] += $secondsByBook[$bid] ?? 0;
            }
        }

        $list = array_map(static fn (array $a): array => [
            'id' => $a['id'],
            'name' => $a['name'],
            'book_count' => count($a['books']),
            'finished_count' => $a['finished_count'],
            'total_seconds' => $a['total_seconds'],
        ], array_values($byAuthor));

        usort($list, static function (array $a, array $b): int {
            $cmp = $b['book_count'] <=> $a['book_count'];
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmpSec = $b['total_seconds'] <=> $a['total_seconds'];
            return $cmpSec !== 0 ? $cmpSec : strcasecmp($a['name'], $b['name']);
        });

        return array_slice($list, 0, max(1, min(20, $limit)));
    }

    /**
     * @param list<int> $bookIds
     * @return array<int, list<string>>
     */
    private function authorsForBooks(array $bookIds): array
    {
        if ($bookIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($bookIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT ba.book_id, a.name
             FROM `book_authors` ba
             INNER JOIN `authors` a ON a.id = ba.author_id
             WHERE ba.role = 'author' AND ba.book_id IN ({$placeholders})
             ORDER BY ba.sort_order ASC, a.name ASC"
        );
        $stmt->execute($bookIds);

        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['book_id']][] = (string) $row['name'];
        }

        return $map;
    }
}
