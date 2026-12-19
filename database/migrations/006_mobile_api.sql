-- ==============================================================================
-- Mythos Library — Migration 006: Mobile API v1 (Bearer Tokens & Stateless Uploads)
-- Adds revocable hashed device tokens for native mobile clients and DB-backed
-- single-use upload tickets so mobile uploads work statelessly without PHP sessions.
-- Compatible with TiDB Cloud Starter (MySQL 8.0) and MariaDB 11+.
-- ==============================================================================

CREATE TABLE IF NOT EXISTS `api_tokens` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `token_hash` CHAR(64) NOT NULL,
    `device_name` VARCHAR(120) NOT NULL,
    `device_platform` VARCHAR(32) NOT NULL DEFAULT 'android',
    `app_version` VARCHAR(32) NULL DEFAULT NULL,
    `last_used_at` DATETIME NULL DEFAULT NULL,
    `expires_at` DATETIME NOT NULL,
    `revoked_at` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_api_tokens_hash` (`token_hash`),
    INDEX `idx_api_tokens_active` (`revoked_at`, `expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pending_uploads` (
    `upload_id` CHAR(32) NOT NULL,
    `token_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `storage_key` VARCHAR(255) NOT NULL,
    `format` VARCHAR(16) NOT NULL,
    `mime_type` VARCHAR(127) NOT NULL,
    `original_filename` VARCHAR(255) NOT NULL,
    `declared_size` BIGINT UNSIGNED NOT NULL,
    `book_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `expires_at` INT UNSIGNED NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`upload_id`),
    INDEX `idx_pending_uploads_expires` (`expires_at`),
    INDEX `idx_pending_uploads_token` (`token_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
