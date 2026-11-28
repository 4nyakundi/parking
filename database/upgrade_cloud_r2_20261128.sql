-- ====================================================================
-- Mombasa Mall Basement Parking - Managed Cloud MySQL & Cloudflare R2 Upgrade
-- Safe idempotent migration for both local Edge DB and Remote Managed MySQL
-- ====================================================================

-- Local Edge media upload tracker (prevents duplicate uploads to Cloudflare R2)
CREATE TABLE IF NOT EXISTS `cloud_sync_media` (
    `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `local_path` VARCHAR(255) NOT NULL,
    `object_key` VARCHAR(255) NOT NULL,
    `public_url` VARCHAR(512) NULL,
    `content_type` VARCHAR(80) NOT NULL DEFAULT 'image/jpeg',
    `size_bytes` INT UNSIGNED NOT NULL DEFAULT 0,
    `sha256` CHAR(64) NULL,
    `etag` VARCHAR(128) NULL,
    `status` ENUM('UPLOADED','FAILED') NOT NULL DEFAULT 'UPLOADED',
    `last_error` VARCHAR(255) NULL,
    `uploaded_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uniq_sync_media_local_path` (`local_path`),
    INDEX `idx_sync_media_status_uploaded` (`status`, `uploaded_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Remote Cloud media asset catalog (linked to sessions, ALPR detections, vehicles, incidents)
CREATE TABLE IF NOT EXISTS `cloud_media_assets` (
    `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `entity_type` VARCHAR(40) NOT NULL,
    `entity_ref` VARCHAR(64) NOT NULL,
    `media_role` VARCHAR(40) NOT NULL,
    `storage_provider` VARCHAR(20) NOT NULL DEFAULT 'r2',
    `object_key` VARCHAR(255) NOT NULL,
    `public_url` VARCHAR(512) NULL,
    `content_type` VARCHAR(80) NOT NULL DEFAULT 'image/jpeg',
    `size_bytes` INT UNSIGNED NOT NULL DEFAULT 0,
    `sha256` CHAR(64) NULL,
    `captured_at` DATETIME NULL,
    `uploaded_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uniq_cloud_media_object` (`object_key`),
    INDEX `idx_cloud_media_entity` (`entity_type`, `entity_ref`),
    INDEX `idx_cloud_media_uploaded` (`uploaded_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
