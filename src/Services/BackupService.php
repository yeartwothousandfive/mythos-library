<?php

declare(strict_types=1);

namespace Mythos\Services;

use Mythos\Storage\StorageInterface;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Phase 6 — Portable Library Backup, Integrity Verification, Atomic Restore & Storage Audit.
 *
 * Exports all 17 user-data tables in deterministic foreign-key order with a SHA-256 integrity digest
 * and storage object manifest. Deliberately excludes ephemeral/security tables (`sessions`, `auth_attempts`)
 * and never includes secrets (`PIN_HASH_B64`, `APP_KEY`, `R2_*`, `DB_PASS`).
 */
final class BackupService
{
    public const FORMAT_VERSION = 'mythos-library-backup-v1';

    /**
     * Explicit table & column allowlist in parent-before-child foreign-key order.
     *
     * @var array<string, list<string>>
     */
    public const TABLE_COLUMNS = [
        'app_settings' => ['setting_key', 'setting_value', 'updated_at'],
        'series' => ['id', 'name', 'description', 'created_at'],
        'authors' => ['id', 'name', 'sort_name'],
        'genres' => ['id', 'name'],
        'tags' => ['id', 'name'],
        'collections' => ['id', 'name', 'description', 'created_at'],
        'smart_shelves' => ['id', 'name', 'description', 'rules_json', 'sort_order', 'created_at', 'updated_at'],
        'books' => [
            'id', 'title', 'subtitle', 'series_id', 'series_volume', 'description',
            'publisher', 'publication_date', 'language', 'isbn', 'cover_storage_key',
            'personal_rating', 'reading_status', 'is_favorite', 'favorited_at',
            'started_at', 'finished_at', 'last_opened_at', 'created_at', 'updated_at',
        ],
        'book_files' => [
            'id', 'book_id', 'format', 'storage_key', 'original_filename',
            'mime_type', 'file_size_bytes', 'sha256_checksum', 'is_primary', 'uploaded_at',
        ],
        'book_authors' => ['book_id', 'author_id', 'role', 'sort_order'],
        'book_genres' => ['book_id', 'genre_id'],
        'book_tags' => ['book_id', 'tag_id'],
        'collection_books' => ['collection_id', 'book_id', 'added_at'],
        'reading_progress' => [
            'id', 'book_id', 'book_file_id', 'format', 'position_json',
            'location_label', 'progress_percent', 'updated_at',
        ],
        'bookmarks' => [
            'id', 'book_id', 'book_file_id', 'format', 'label',
            'position_json', 'location_label', 'created_at',
        ],
        'notes' => [
            'id', 'book_id', 'book_file_id', 'format', 'title', 'body',
            'position_json', 'location_label', 'created_at', 'updated_at',
        ],
        'highlights' => [
            'id', 'book_id', 'book_file_id', 'format', 'selected_text', 'color',
            'note', 'position_json', 'location_label', 'created_at', 'updated_at',
        ],
        'reading_history' => [
            'id', 'book_id', 'book_file_id', 'format', 'opened_at', 'ended_at',
            'duration_seconds', 'progress_start', 'progress_end',
        ],
    ];

    /** Tables with an auto-increment numeric `id` column. */
    private const AUTO_INCREMENT_TABLES = [
        'series', 'authors', 'genres', 'tags', 'collections', 'smart_shelves', 'books',
        'book_files', 'reading_progress', 'bookmarks', 'notes', 'highlights', 'reading_history',
    ];

    /** Optional tables added in later migrations (allowed to be absent in older v1 snapshots). */
    private const OPTIONAL_TABLES = ['smart_shelves'];

    /**
     * Exports a complete, self-verifying snapshot of the library database.
     *
     * @param array<string, mixed> $meta Optional extra metadata (e.g. storage_backend)
     * @return array<string, mixed>
     */
    public function exportSnapshot(PDO $pdo, array $meta = []): array
    {
        $tables = [];
        $counts = [];

        foreach (self::TABLE_COLUMNS as $table => $columns) {
            $availableCols = $this->existingColumns($pdo, $table, $columns);
            if ($availableCols === []) {
                $tables[$table] = [];
                $counts[$table] = 0;
                continue;
            }

            $selectList = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $availableCols));
            $orderBy = in_array('id', $availableCols, true)
                ? ' ORDER BY `id` ASC'
                : (' ORDER BY `' . $availableCols[0] . '` ASC');

            $stmt = $pdo->query("SELECT {$selectList} FROM `{$table}`{$orderBy}");
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

            // Normalize every row to contain all canonical columns (null if absent in older schema)
            $normalized = [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $item = [];
                foreach ($columns as $col) {
                    $item[$col] = array_key_exists($col, $row) ? $row[$col] : null;
                }
                $normalized[] = $item;
            }

            $tables[$table] = $normalized;
            $counts[$table] = count($normalized);
        }

        // Build storage object manifest so operators can cross-check R2 backups easily
        $storageObjects = [];
        $totalFileBytes = 0;
        foreach ($tables['book_files'] as $bf) {
            $size = (int) ($bf['file_size_bytes'] ?? 0);
            $totalFileBytes += $size;
            $storageObjects[] = [
                'type' => 'book_file',
                'book_id' => (int) ($bf['book_id'] ?? 0),
                'format' => (string) ($bf['format'] ?? ''),
                'storage_key' => (string) ($bf['storage_key'] ?? ''),
                'size_bytes' => $size,
                'sha256' => (string) ($bf['sha256_checksum'] ?? ''),
            ];
        }
        foreach ($tables['books'] as $b) {
            $coverKey = trim((string) ($b['cover_storage_key'] ?? ''));
            if ($coverKey !== '') {
                $storageObjects[] = [
                    'type' => 'cover',
                    'book_id' => (int) ($b['id'] ?? 0),
                    'storage_key' => $coverKey,
                ];
            }
        }

        $integrityHash = self::computeTablesDigest($tables);

        return [
            'format' => self::FORMAT_VERSION,
            'exported_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'db_driver' => (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME),
            'meta' => $meta,
            'counts' => $counts,
            'storage_manifest' => [
                'object_count' => count($storageObjects),
                'book_files_bytes' => $totalFileBytes,
                'objects' => $storageObjects,
            ],
            'integrity_sha256' => $integrityHash,
            'tables' => $tables,
        ];
    }

    /**
     * Encodes a snapshot array to JSON or gzipped JSON bytes.
     *
     * @param array<string, mixed> $snapshot
     */
    public static function encodeSnapshot(array $snapshot, bool $gzip = false): string
    {
        $json = json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            throw new RuntimeException('Failed to encode library backup snapshot to JSON.');
        }

        if (!$gzip) {
            return $json;
        }

        if (!function_exists('gzencode')) {
            throw new RuntimeException('PHP zlib extension is required to gzip backup snapshots.');
        }

        $gz = gzencode($json, 6);
        if (!is_string($gz)) {
            throw new RuntimeException('Failed to compress library backup snapshot.');
        }

        return $gz;
    }

    /**
     * Decodes raw JSON or gzipped JSON (.json.gz) snapshot bytes.
     *
     * @return array<string, mixed>
     */
    public static function decodeSnapshot(string $rawBytes): array
    {
        if ($rawBytes === '') {
            throw new RuntimeException('Backup payload is empty.');
        }

        $payload = $rawBytes;
        // Detect gzip magic bytes (0x1f 0x8b)
        if (strlen($rawBytes) >= 2 && ord($rawBytes[0]) === 0x1F && ord($rawBytes[1]) === 0x8B) {
            if (!function_exists('gzdecode')) {
                throw new RuntimeException('PHP zlib extension is required to read .json.gz backups.');
            }
            $decodedGz = @gzdecode($rawBytes);
            if (!is_string($decodedGz)) {
                throw new RuntimeException('Corrupt gzip archive: unable to decompress backup file.');
            }
            $payload = $decodedGz;
        }

        $decoded = json_decode($payload, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Invalid JSON backup file: ' . json_last_error_msg());
        }

        return $decoded;
    }

    /**
     * Verifies backup format, SHA-256 integrity digest, schema completeness, and foreign-key integrity.
     *
     * @param array<string, mixed> $snapshot
     * @return array{
     *     ok: bool,
     *     format: string,
     *     exported_at: string,
     *     digest_valid: bool,
     *     counts: array<string, int>,
     *     total_rows: int,
     *     storage_objects: int,
     *     book_files_bytes: int,
     *     errors: list<string>,
     *     warnings: list<string>
     * }
     */
    public function verifySnapshot(array $snapshot): array
    {
        $errors = [];
        $warnings = [];

        $format = (string) ($snapshot['format'] ?? '');
        if ($format !== self::FORMAT_VERSION) {
            $errors[] = sprintf(
                'Unsupported backup format "%s" (expected "%s").',
                $format !== '' ? $format : 'missing',
                self::FORMAT_VERSION
            );
        }

        $exportedAt = (string) ($snapshot['exported_at'] ?? '');
        $tables = $snapshot['tables'] ?? null;
        if (!is_array($tables)) {
            $errors[] = 'Backup is missing the "tables" payload.';
            return [
                'ok' => false,
                'format' => $format,
                'exported_at' => $exportedAt,
                'digest_valid' => false,
                'counts' => [],
                'total_rows' => 0,
                'storage_objects' => 0,
                'book_files_bytes' => 0,
                'errors' => $errors,
                'warnings' => $warnings,
            ];
        }

        // Verify SHA-256 digest over tables payload
        $expectedDigest = (string) ($snapshot['integrity_sha256'] ?? '');
        $actualDigest = self::computeTablesDigest($tables);
        $digestValid = $expectedDigest !== '' && hash_equals($expectedDigest, $actualDigest);
        if (!$digestValid) {
            $errors[] = 'SHA-256 integrity check failed: the backup file appears modified or corrupted.';
        }

        // Ensure no unexpected sensitive tables were sneaked into the backup
        foreach (array_keys($tables) as $tName) {
            if (!isset(self::TABLE_COLUMNS[$tName])) {
                $warnings[] = "Unknown table \"{$tName}\" will be ignored during restore.";
            }
        }

        // Validate every required table is present and well-formed
        $counts = [];
        $totalRows = 0;
        foreach (self::TABLE_COLUMNS as $table => $columns) {
            if (!array_key_exists($table, $tables)) {
                if (in_array($table, self::OPTIONAL_TABLES, true)) {
                    $counts[$table] = 0;
                    continue;
                }
                $errors[] = "Missing required table \"{$table}\" in backup.";
                $counts[$table] = 0;
                continue;
            }
            if (!is_array($tables[$table])) {
                $errors[] = "Table \"{$table}\" is not a valid row list.";
                $counts[$table] = 0;
                continue;
            }
            foreach ($tables[$table] as $idx => $row) {
                if (!is_array($row)) {
                    $errors[] = "Table \"{$table}\" row #{$idx} is not an object.";
                    break;
                }
            }
            $counts[$table] = count($tables[$table]);
            $totalRows += $counts[$table];
        }

        // Verify referential integrity across foreign keys
        $idSets = [];
        foreach (['series', 'authors', 'genres', 'tags', 'collections', 'books', 'book_files'] as $parent) {
            $idSets[$parent] = [];
            foreach (($tables[$parent] ?? []) as $row) {
                if (is_array($row) && isset($row['id'])) {
                    $idSets[$parent][(string) $row['id']] = true;
                }
            }
        }

        $fkChecks = [
            ['books', 'series_id', 'series', true],
            ['book_files', 'book_id', 'books', false],
            ['book_authors', 'book_id', 'books', false],
            ['book_authors', 'author_id', 'authors', false],
            ['book_genres', 'book_id', 'books', false],
            ['book_genres', 'genre_id', 'genres', false],
            ['book_tags', 'book_id', 'books', false],
            ['book_tags', 'tag_id', 'tags', false],
            ['collection_books', 'collection_id', 'collections', false],
            ['collection_books', 'book_id', 'books', false],
            ['reading_progress', 'book_id', 'books', false],
            ['reading_progress', 'book_file_id', 'book_files', true],
            ['bookmarks', 'book_id', 'books', false],
            ['notes', 'book_id', 'books', false],
            ['highlights', 'book_id', 'books', false],
            ['reading_history', 'book_id', 'books', false],
        ];

        foreach ($fkChecks as [$childTable, $fkCol, $parentTable, $nullable]) {
            foreach (($tables[$childTable] ?? []) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $val = $row[$fkCol] ?? null;
                if ($val === null || $val === '') {
                    if (!$nullable) {
                        $errors[] = "Referential integrity error: {$childTable}.{$fkCol} is null.";
                        break;
                    }
                    continue;
                }
                if (!isset($idSets[$parentTable][(string) $val])) {
                    $errors[] = "Referential integrity error: {$childTable}.{$fkCol}={$val} references missing {$parentTable}.id.";
                    break;
                }
            }
        }

        $manifest = is_array($snapshot['storage_manifest'] ?? null) ? $snapshot['storage_manifest'] : [];
        $storageObjectCount = (int) ($manifest['object_count'] ?? 0);
        $bookFilesBytes = (int) ($manifest['book_files_bytes'] ?? 0);

        if ($storageObjectCount === 0 && ($counts['book_files'] ?? 0) > 0) {
            $storageObjectCount = $counts['book_files'];
            foreach (($tables['book_files'] ?? []) as $bf) {
                if (is_array($bf)) {
                    $bookFilesBytes += (int) ($bf['file_size_bytes'] ?? 0);
                }
            }
        }

        return [
            'ok' => $errors === [],
            'format' => $format,
            'exported_at' => $exportedAt,
            'digest_valid' => $digestValid,
            'counts' => $counts,
            'total_rows' => $totalRows,
            'storage_objects' => $storageObjectCount,
            'book_files_bytes' => $bookFilesBytes,
            'errors' => $errors,
            'warnings' => $warnings,
        ];
    }

    /**
     * Atomically restores a verified snapshot into the database (or simulates with $dryRun = true).
     * Verifies post-restore row counts match the snapshot 1-for-1.
     *
     * @param array<string, mixed> $snapshot
     * @return array{
     *     ok: bool,
     *     dry_run: bool,
     *     restored_counts: array<string, int>,
     *     verified_counts: array<string, int>,
     *     total_rows: int,
     *     errors: list<string>
     * }
     */
    public function restoreSnapshot(PDO $pdo, array $snapshot, bool $dryRun = false): array
    {
        $verification = $this->verifySnapshot($snapshot);
        if (!$verification['ok']) {
            return [
                'ok' => false,
                'dry_run' => $dryRun,
                'restored_counts' => [],
                'verified_counts' => [],
                'total_rows' => 0,
                'errors' => $verification['errors'],
            ];
        }

        if ($dryRun) {
            return [
                'ok' => true,
                'dry_run' => true,
                'restored_counts' => $verification['counts'],
                'verified_counts' => $verification['counts'],
                'total_rows' => $verification['total_rows'],
                'errors' => [],
            ];
        }

        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $tables = $snapshot['tables'];
        $restoredCounts = [];
        $verifiedCounts = [];

        $this->setForeignKeyChecks($pdo, $driver, false);
        try {
            $pdo->beginTransaction();

            // Clear existing user data in reverse foreign-key order (preserves sessions & auth_attempts)
            $deleteOrder = array_reverse(array_keys(self::TABLE_COLUMNS));
            foreach ($deleteOrder as $table) {
                if ($this->existingColumns($pdo, $table, self::TABLE_COLUMNS[$table]) === []) {
                    continue;
                }
                $pdo->exec("DELETE FROM `{$table}`");
            }

            // Re-insert rows in parent-before-child order preserving exact primary keys
            foreach (self::TABLE_COLUMNS as $table => $allowedColumns) {
                $rows = $tables[$table] ?? [];
                $availableCols = $this->existingColumns($pdo, $table, $allowedColumns);
                $restoredCounts[$table] = 0;

                if ($rows === [] || $availableCols === []) {
                    continue;
                }

                $colList = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $availableCols));
                $placeholders = implode(', ', array_fill(0, count($availableCols), '?'));
                $insertSql = "INSERT INTO `{$table}` ({$colList}) VALUES ({$placeholders})";
                $stmt = $pdo->prepare($insertSql);

                foreach ($rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $values = [];
                    foreach ($availableCols as $col) {
                        $values[] = array_key_exists($col, $row) ? $row[$col] : null;
                    }
                    $stmt->execute($values);
                    $restoredCounts[$table]++;
                }
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->setForeignKeyChecks($pdo, $driver, true);
            throw new RuntimeException('Database restore failed and was rolled back: ' . $e->getMessage(), 0, $e);
        }

        $this->setForeignKeyChecks($pdo, $driver, true);

        // Reset auto-increment counters outside the transaction (DDL auto-commits in MySQL/TiDB)
        $this->syncAutoIncrements($pdo, $driver);

        // Post-restore row count verification
        $errors = [];
        $totalVerified = 0;
        foreach (array_keys(self::TABLE_COLUMNS) as $table) {
            if ($this->existingColumns($pdo, $table, self::TABLE_COLUMNS[$table]) === []) {
                $verifiedCounts[$table] = 0;
                continue;
            }
            $stmt = $pdo->query("SELECT COUNT(*) FROM `{$table}`");
            $actual = $stmt !== false ? (int) $stmt->fetchColumn() : 0;
            $verifiedCounts[$table] = $actual;
            $totalVerified += $actual;

            $expected = (int) ($verification['counts'][$table] ?? 0);
            if ($actual !== $expected) {
                $errors[] = "Post-restore count mismatch on {$table}: expected {$expected}, found {$actual}.";
            }
        }

        return [
            'ok' => $errors === [],
            'dry_run' => false,
            'restored_counts' => $restoredCounts,
            'verified_counts' => $verifiedCounts,
            'total_rows' => $totalVerified,
            'errors' => $errors,
        ];
    }

    /**
     * Cross-checks database storage keys (`book_files.storage_key` & `books.cover_storage_key`)
     * against live objects stored in Cloudflare R2 (or local dev storage).
     *
     * @return array{
     *     ok: bool,
     *     backend: string,
     *     db_referenced_count: int,
     *     storage_object_count: int,
     *     matched_count: int,
     *     missing_in_storage: list<array{type: string, book_id: int, title: string, key: string}>,
     *     orphaned_in_storage: list<array{key: string, size: int, last_modified: ?int}>,
     *     orphaned_bytes: int,
     *     storage_total_bytes: int
     * }
     */
    public function auditStorage(PDO $pdo, StorageInterface $storage): array
    {
        $expected = [];

        $fileStmt = $pdo->query(
            'SELECT bf.`storage_key`, bf.`book_id`, b.`title`
             FROM `book_files` bf
             INNER JOIN `books` b ON b.`id` = bf.`book_id`'
        );
        foreach (($fileStmt !== false ? $fileStmt->fetchAll(PDO::FETCH_ASSOC) : []) as $row) {
            $key = (string) ($row['storage_key'] ?? '');
            if ($key !== '') {
                $expected[$key] = [
                    'type' => 'book_file',
                    'book_id' => (int) ($row['book_id'] ?? 0),
                    'title' => (string) ($row['title'] ?? ''),
                    'key' => $key,
                ];
            }
        }

        $coverStmt = $pdo->query(
            'SELECT `id`, `title`, `cover_storage_key`
             FROM `books`
             WHERE `cover_storage_key` IS NOT NULL AND `cover_storage_key` <> \'\''
        );
        foreach (($coverStmt !== false ? $coverStmt->fetchAll(PDO::FETCH_ASSOC) : []) as $row) {
            $key = (string) ($row['cover_storage_key'] ?? '');
            if ($key !== '') {
                $expected[$key] = [
                    'type' => 'cover',
                    'book_id' => (int) ($row['id'] ?? 0),
                    'title' => (string) ($row['title'] ?? ''),
                    'key' => $key,
                ];
            }
        }

        // Only inspect books/ and covers/ prefixes so backup archives under backups/ are never flagged
        $actualObjects = array_merge(
            $storage->listObjects('books/'),
            $storage->listObjects('covers/')
        );

        $actualByKey = [];
        $storageTotalBytes = 0;
        foreach ($actualObjects as $obj) {
            $actualByKey[$obj['key']] = $obj;
            $storageTotalBytes += (int) $obj['size'];
        }

        $missing = [];
        $matchedCount = 0;
        foreach ($expected as $key => $info) {
            if (isset($actualByKey[$key])) {
                $matchedCount++;
            } else {
                $missing[] = $info;
            }
        }

        $orphaned = [];
        $orphanedBytes = 0;
        foreach ($actualByKey as $key => $obj) {
            if (!isset($expected[$key])) {
                $orphaned[] = $obj;
                $orphanedBytes += (int) $obj['size'];
            }
        }

        return [
            'ok' => $missing === [],
            'backend' => $storage->backendName(),
            'db_referenced_count' => count($expected),
            'storage_object_count' => count($actualByKey),
            'matched_count' => $matchedCount,
            'missing_in_storage' => $missing,
            'orphaned_in_storage' => $orphaned,
            'orphaned_bytes' => $orphanedBytes,
            'storage_total_bytes' => $storageTotalBytes,
        ];
    }

    /**
     * Safely deletes unreferenced objects under books/ or covers/ that are older than $minAgeSeconds
     * (prevents ever deleting an in-flight direct-to-R2 browser upload).
     *
     * @return array{deleted_count: int, skipped_recent_count: int, reclaimed_bytes: int, deleted_keys: list<string>}
     */
    public function pruneOrphanedObjects(
        PDO $pdo,
        StorageInterface $storage,
        int $minAgeSeconds = 3600,
        ?int $now = null
    ): array {
        $now ??= time();
        $audit = $this->auditStorage($pdo, $storage);

        $deletedCount = 0;
        $skippedRecent = 0;
        $reclaimedBytes = 0;
        $deletedKeys = [];

        foreach ($audit['orphaned_in_storage'] as $obj) {
            $key = $obj['key'];
            if (!str_starts_with($key, 'books/') && !str_starts_with($key, 'covers/')) {
                continue;
            }

            $lastMod = $obj['last_modified'];
            if ($minAgeSeconds > 0 && $lastMod !== null && ($now - $lastMod) < $minAgeSeconds) {
                $skippedRecent++;
                continue;
            }

            if ($storage->deleteObject($key)) {
                $deletedCount++;
                $reclaimedBytes += (int) $obj['size'];
                $deletedKeys[] = $key;
            }
        }

        return [
            'deleted_count' => $deletedCount,
            'skipped_recent_count' => $skippedRecent,
            'reclaimed_bytes' => $reclaimedBytes,
            'deleted_keys' => $deletedKeys,
        ];
    }

    /**
     * Computes a deterministic SHA-256 digest over the exported tables payload.
     *
     * @param array<string, mixed> $tables
     */
    public static function computeTablesDigest(array $tables): string
    {
        $canonical = [];
        foreach (array_keys(self::TABLE_COLUMNS) as $table) {
            if (in_array($table, self::OPTIONAL_TABLES, true) && !array_key_exists($table, $tables)) {
                continue;
            }
            $canonical[$table] = $tables[$table] ?? [];
        }
        $encoded = json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return hash('sha256', is_string($encoded) ? $encoded : '');
    }

    /**
     * Returns the subset of $allowedColumns that physically exist on $table.
     *
     * @param list<string> $allowedColumns
     * @return list<string>
     */
    private function existingColumns(PDO $pdo, string $table, array $allowedColumns): array
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $found = [];

        try {
            if ($driver === 'sqlite') {
                $stmt = $pdo->query("PRAGMA table_info(`{$table}`)");
                foreach (($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : []) as $col) {
                    if (isset($col['name'])) {
                        $found[(string) $col['name']] = true;
                    }
                }
            } else {
                $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
                foreach (($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : []) as $col) {
                    if (isset($col['Field'])) {
                        $found[(string) $col['Field']] = true;
                    }
                }
            }
        } catch (Throwable) {
            return [];
        }

        return array_values(array_filter(
            $allowedColumns,
            static fn (string $c): bool => isset($found[$c])
        ));
    }

    private function setForeignKeyChecks(PDO $pdo, string $driver, bool $enabled): void
    {
        if ($driver === 'sqlite') {
            $pdo->exec($enabled ? 'PRAGMA foreign_keys = ON' : 'PRAGMA foreign_keys = OFF');
        } else {
            $pdo->exec($enabled ? 'SET FOREIGN_KEY_CHECKS = 1' : 'SET FOREIGN_KEY_CHECKS = 0');
        }
    }

    private function syncAutoIncrements(PDO $pdo, string $driver): void
    {
        foreach (self::AUTO_INCREMENT_TABLES as $table) {
            try {
                $maxStmt = $pdo->query("SELECT MAX(`id`) FROM `{$table}`");
                $maxId = $maxStmt !== false ? (int) $maxStmt->fetchColumn() : 0;
                $nextId = $maxId + 1;

                if ($driver !== 'sqlite') {
                    $pdo->exec("ALTER TABLE `{$table}` AUTO_INCREMENT = {$nextId}");
                }
            } catch (Throwable) {
                // Non-fatal: DB engine handles sequence advancement automatically if ALTER is restricted
            }
        }
    }
}
