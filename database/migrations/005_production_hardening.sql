-- ==============================================================================
-- Mythos Library — Migration 005: Production Hardening
-- Adds security audit logging, generic endpoint rate-limit buckets, and
-- composite indexes for large-library query performance.
-- Compatible with TiDB Cloud Starter (MySQL 8.0) and MariaDB 11+.
-- ==============================================================================

CREATE TABLE IF NOT EXISTS `audit_logs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `event_type` VARCHAR(64) NOT NULL,
    `outcome` VARCHAR(24) NOT NULL DEFAULT 'ok',
    `ip_hash` CHAR(64) NULL DEFAULT NULL,
    `request_id` VARCHAR(64) NULL DEFAULT NULL,
    `target` VARCHAR(255) NULL DEFAULT NULL,
    `details_json` TEXT NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_audit_logs_created` (`created_at`),
    INDEX `idx_audit_logs_event_created` (`event_type`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rate_limits` (
    `bucket_key` VARCHAR(128) NOT NULL,
    `window_started_at` INT UNSIGNED NOT NULL,
    `hit_count` INT UNSIGNED NOT NULL DEFAULT 1,
    `expires_at` INT UNSIGNED NOT NULL,
    PRIMARY KEY (`bucket_key`),
    INDEX `idx_rate_limits_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Performance indexes for sorting, filtering, cover previews, and annotations
CREATE INDEX `idx_books_series_vol` ON `books` (`series_id`, `series_volume`);

CREATE INDEX `idx_books_rating` ON `books` (`personal_rating`);

CREATE INDEX `idx_books_language` ON `books` (`language`);

CREATE INDEX `idx_books_isbn` ON `books` (`isbn`);

CREATE INDEX `idx_books_finished` ON `books` (`finished_at`);

CREATE INDEX `idx_reading_progress_updated` ON `reading_progress` (`updated_at`);

CREATE INDEX `idx_book_authors_book_role_order` ON `book_authors` (`book_id`, `role`, `sort_order`);

CREATE INDEX `idx_bookmarks_book_file` ON `bookmarks` (`book_file_id`);

CREATE INDEX `idx_bookmarks_book_created` ON `bookmarks` (`book_id`, `created_at`);

CREATE INDEX `idx_notes_book_file` ON `notes` (`book_file_id`);

CREATE INDEX `idx_notes_book_updated` ON `notes` (`book_id`, `updated_at`);

CREATE INDEX `idx_highlights_book_file` ON `highlights` (`book_file_id`);

CREATE INDEX `idx_highlights_book_updated` ON `highlights` (`book_id`, `updated_at`);

CREATE INDEX `idx_highlights_color` ON `highlights` (`color`);

CREATE INDEX `idx_reading_history_book_file` ON `reading_history` (`book_file_id`);

CREATE INDEX `idx_reading_history_book_opened` ON `reading_history` (`book_id`, `opened_at`);

CREATE INDEX `idx_collection_books_added` ON `collection_books` (`collection_id`, `added_at`);
