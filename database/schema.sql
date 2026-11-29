-- Visitor Photo Slideshow Database Schema
-- Target: MySQL 8+ / MariaDB (XAMPP)

CREATE DATABASE IF NOT EXISTS `slideshow_cld`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `slideshow_cld`;

-- Users & role/status management
CREATE TABLE IF NOT EXISTS `users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(50) NOT NULL,
  `email` VARCHAR(190) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `role` ENUM('admin', 'user') NOT NULL DEFAULT 'user',
  `status` ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
  `last_login_at` DATETIME NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_username` (`username`),
  UNIQUE KEY `uq_users_email` (`email`),
  KEY `idx_users_role_status` (`role`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Password reset tokens (stores SHA-256 hash of single-use token)
CREATE TABLE IF NOT EXISTS `password_reset_tokens` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `token_hash` CHAR(64) NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `used_at` DATETIME NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_password_reset_token_hash` (`token_hash`),
  KEY `idx_password_reset_user` (`user_id`),
  KEY `idx_password_reset_expires` (`expires_at`),
  CONSTRAINT `fk_password_reset_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Returning visitors identified via hashed browser cookie token; display_name is unique (name + visitor id)
CREATE TABLE IF NOT EXISTS `visitors` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `visitor_token_hash` CHAR(64) NOT NULL,
  `display_name` VARCHAR(80) NOT NULL,
  `status` ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
  `first_seen_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_visitors_token_hash` (`visitor_token_hash`),
  -- Stored as "<typed name><visitor id>" (e.g. Maya203), so every visitor name is unique.
  UNIQUE KEY `uq_visitors_display_name` (`display_name`),
  KEY `idx_visitors_status_seen` (`status`, `last_seen_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-visitor upload and slideshow playback access control
CREATE TABLE IF NOT EXISTS `visitor_access` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `visitor_id` INT UNSIGNED NOT NULL,
  `upload_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `slideshow_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_visitor_access_visitor` (`visitor_id`),
  CONSTRAINT `fk_visitor_access_visitor`
    FOREIGN KEY (`visitor_id`) REFERENCES `visitors` (`id`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Active slideshow configuration and upload validation rules
CREATE TABLE IF NOT EXISTS `slideshow_settings` (
  `id` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `slideshow_title` VARCHAR(120) NOT NULL DEFAULT 'Live Visitor Showcase',
  `slideshow_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `slideshow_seconds` SMALLINT UNSIGNED NOT NULL DEFAULT 8,
  `transition_style` ENUM('fade', 'slide', 'zoom') NOT NULL DEFAULT 'fade',
  `allow_guest_uploads` TINYINT(1) NOT NULL DEFAULT 1,
  `min_photos_per_upload` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `max_photos_per_upload` TINYINT UNSIGNED NOT NULL DEFAULT 6,
  `min_file_size_mb` DECIMAL(5,2) NOT NULL DEFAULT 0.01,
  `max_file_size_mb` DECIMAL(5,2) NOT NULL DEFAULT 3.00,
  `allowed_extensions` VARCHAR(120) NOT NULL DEFAULT 'jpg,jpeg,png,webp',
  `max_caption_length` SMALLINT UNSIGNED NOT NULL DEFAULT 140,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `slideshow_settings` (
  `id`,
  `slideshow_title`,
  `slideshow_enabled`,
  `slideshow_seconds`,
  `transition_style`,
  `allow_guest_uploads`,
  `min_photos_per_upload`,
  `max_photos_per_upload`,
  `min_file_size_mb`,
  `max_file_size_mb`,
  `allowed_extensions`,
  `max_caption_length`
) VALUES (
  1,
  'Live Visitor Showcase',
  1,
  8,
  'fade',
  1,
  1,
  6,
  0.01,
  3.00,
  'jpg,jpeg,png,webp',
  140
);

-- Concurrent-safe upload batch records with explicit public consent timestamps
CREATE TABLE IF NOT EXISTS `upload_batches` (
  `id` CHAR(36) NOT NULL,
  `visitor_id` INT UNSIGNED NULL DEFAULT NULL,
  `user_id` INT UNSIGNED NULL DEFAULT NULL,
  `display_name` VARCHAR(80) NOT NULL,
  `photo_count` SMALLINT UNSIGNED NOT NULL,
  `public_consent` TINYINT(1) NOT NULL DEFAULT 1,
  `consented_at` DATETIME NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_upload_batches_visitor` (`visitor_id`),
  KEY `idx_upload_batches_user` (`user_id`),
  CONSTRAINT `fk_upload_batches_visitor`
    FOREIGN KEY (`visitor_id`) REFERENCES `visitors` (`id`)
    ON DELETE SET NULL,
  CONSTRAINT `fk_upload_batches_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Visitor & member photos (valid uploads go straight to 'active' for live slideshow)
CREATE TABLE IF NOT EXISTS `photos` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NULL DEFAULT NULL,
  `visitor_id` INT UNSIGNED NULL DEFAULT NULL,
  `upload_batch_id` CHAR(36) NOT NULL,
  `uploader_name` VARCHAR(80) NOT NULL DEFAULT 'Guest Visitor',
  `title` VARCHAR(120) NOT NULL,
  `caption` VARCHAR(240) NULL DEFAULT NULL,
  `original_filename` VARCHAR(255) NOT NULL,
  `stored_filename` VARCHAR(120) NOT NULL,
  `file_path` VARCHAR(255) NOT NULL,
  `mime_type` VARCHAR(64) NOT NULL,
  `file_size_bytes` INT UNSIGNED NOT NULL,
  `public_consent` TINYINT(1) NOT NULL DEFAULT 1,
  `consented_at` DATETIME NOT NULL,
  `status` ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_photos_stored_filename` (`stored_filename`),
  KEY `idx_photos_status_created` (`status`, `created_at`),
  KEY `idx_photos_batch` (`upload_batch_id`),
  KEY `idx_photos_visitor` (`visitor_id`),
  KEY `idx_photos_user` (`user_id`),
  CONSTRAINT `fk_photos_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE SET NULL,
  CONSTRAINT `fk_photos_visitor`
    FOREIGN KEY (`visitor_id`) REFERENCES `visitors` (`id`)
    ON DELETE SET NULL,
  CONSTRAINT `fk_photos_batch`
    FOREIGN KEY (`upload_batch_id`) REFERENCES `upload_batches` (`id`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



-- Migration: unique visitor names ("Maya" -> "Maya203")
-- Run ONCE in phpMyAdmin (SQL tab) on an EXISTING database that already contains visitors.
-- A fresh install does not need this: database/schema.sql already has the unique index.
--
-- BACK UP THE DATABASE FIRST (phpMyAdmin -> Export).
-- Needs MariaDB 10.0.5+ (XAMPP 8.x) or MySQL 8+ because it uses REGEXP_REPLACE.
-- Safe to run twice: the result is the same each time.

USE `slideshow_cld`;   -- change if your database has another name

-- 1. Every visitor becomes "<name without trailing digits/spaces><visitor id>".
--    A name that is empty after cleaning becomes "Guest<id>".
UPDATE `visitors`
SET `display_name` = CONCAT(
      LEFT(COALESCE(NULLIF(TRIM(REGEXP_REPLACE(`display_name`, '[[:space:][:digit:]]+$', '')), ''), 'Guest'), 70),
      `id`
    );

-- 2. Keep the denormalised names on photos and batches in sync.
UPDATE `photos` p
JOIN `visitors` v ON v.`id` = p.`visitor_id`
SET p.`uploader_name` = v.`display_name`;

UPDATE `upload_batches` b
JOIN `visitors` v ON v.`id` = b.`visitor_id`
SET b.`display_name` = v.`display_name`;

-- 3. Add the UNIQUE index (skipped automatically if it already exists).
SET @has_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'visitors'
    AND INDEX_NAME = 'uq_visitors_display_name'
);
SET @ddl := IF(@has_idx = 0,
  'ALTER TABLE `visitors` ADD UNIQUE KEY `uq_visitors_display_name` (`display_name`)',
  'SELECT ''uq_visitors_display_name already exists'' AS info');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
