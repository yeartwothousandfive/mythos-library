-- ==============================================================================
-- Mythos Library — Migration 004: Phase 7 Smart Shelves (Dynamic Rule Collections)
-- Compatible with TiDB Cloud Starter (MySQL 8.0 protocol) and MariaDB 11+
-- ==============================================================================

CREATE TABLE IF NOT EXISTS `smart_shelves` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(180) NOT NULL,
    `description` TEXT NULL,
    `rules_json` TEXT NOT NULL,
    `sort_order` VARCHAR(32) NOT NULL DEFAULT 'date_added_desc',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_smart_shelves_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
