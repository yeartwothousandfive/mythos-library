-- ==============================================================================
-- Mythos Library — Migration 003: Phase 5 Annotations & Reading History Metadata
-- Adds format/file references to bookmarks, notes, highlights, and reading_history
-- so multi-format books jump back to the exact file/format where an annotation
-- or reading session was recorded.
-- Single-statement ALTERs for TiDB Cloud Starter & MySQL 8.0 compatibility.
-- ==============================================================================

ALTER TABLE `bookmarks` ADD COLUMN `book_file_id` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `book_id`;

ALTER TABLE `bookmarks` ADD COLUMN `format` VARCHAR(16) NULL DEFAULT NULL AFTER `book_file_id`;

ALTER TABLE `notes` ADD COLUMN `book_file_id` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `book_id`;

ALTER TABLE `notes` ADD COLUMN `format` VARCHAR(16) NULL DEFAULT NULL AFTER `book_file_id`;

ALTER TABLE `highlights` ADD COLUMN `book_file_id` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `book_id`;

ALTER TABLE `highlights` ADD COLUMN `format` VARCHAR(16) NULL DEFAULT NULL AFTER `book_file_id`;

ALTER TABLE `highlights` ADD COLUMN `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `created_at`;

ALTER TABLE `reading_history` ADD COLUMN `book_file_id` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `book_id`;

ALTER TABLE `reading_history` ADD COLUMN `format` VARCHAR(16) NULL DEFAULT NULL AFTER `book_file_id`;

ALTER TABLE `reading_history` ADD COLUMN `ended_at` DATETIME NULL DEFAULT NULL AFTER `opened_at`;
