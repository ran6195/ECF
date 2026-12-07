-- =====================================================================
-- ECF · Migrazione: Caricamento file (tipo campo "file")
-- Data: 2026-12-07
--
-- Da importare una tantum via phpMyAdmin sul DB di produzione (Aruba).
--
-- 1. Aggiunge il tipo "file" all'ENUM di form_fields.type.
-- 2. Aggiunge forms.file_retention_months (NULL = nessuna scadenza dei file).
-- 3. Crea submission_files (metadati dei file; i binari stanno su disco in
--    app/storage/uploads/, fuori dalla webroot e non toccati dal deploy).
-- =====================================================================

ALTER TABLE `form_fields`
  MODIFY COLUMN `type` ENUM('text','email','textarea','number','select','radio','checkbox','date','hidden','privacy_consent','time_slot','file') NOT NULL;

ALTER TABLE `forms`
  ADD COLUMN `file_retention_months` SMALLINT UNSIGNED NULL DEFAULT NULL AFTER `spam_alert_recipients`;

CREATE TABLE IF NOT EXISTS `submission_files` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `submission_id` BIGINT UNSIGNED NOT NULL,
  `form_id` BIGINT UNSIGNED NOT NULL,
  `field_key` VARCHAR(100) NOT NULL,
  `original_name` VARCHAR(190) NOT NULL,
  `stored_path` VARCHAR(255) NOT NULL,
  `mime` VARCHAR(100) NOT NULL,
  `size` INT UNSIGNED NOT NULL,
  `sha256` CHAR(64) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `submission_files_form_created_index` (`form_id`,`created_at`),
  CONSTRAINT `submission_files_submission_id_foreign` FOREIGN KEY (`submission_id`) REFERENCES `submissions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `submission_files_form_id_foreign` FOREIGN KEY (`form_id`) REFERENCES `forms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
