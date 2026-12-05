-- Crea la tabella audit_logs per il registro attività interno (visibile solo ai Super Admin).
-- Nessuna chiave esterna: le voci devono sopravvivere all'eliminazione di utenti e form.
-- Esegui UNA VOLTA via phpMyAdmin sul DB di produzione già esistente.
-- (Le nuove installazioni la creano già da database.sql.)

CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `created_at` DATETIME(3) NOT NULL,
  `request_id` VARCHAR(36) NOT NULL,
  `channel` VARCHAR(10) NOT NULL,
  `category` VARCHAR(16) NOT NULL,
  `action` VARCHAR(100) NOT NULL,
  `user_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `user_name` VARCHAR(190) NULL DEFAULT NULL,
  `user_email` VARCHAR(190) NULL DEFAULT NULL,
  `user_role` VARCHAR(32) NULL DEFAULT NULL,
  `form_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `subject_type` VARCHAR(40) NULL DEFAULT NULL,
  `subject_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `subject_label` VARCHAR(190) NULL DEFAULT NULL,
  `method` VARCHAR(10) NULL DEFAULT NULL,
  `url` VARCHAR(500) NULL DEFAULT NULL,
  `status` SMALLINT UNSIGNED NULL DEFAULT NULL,
  `outcome` VARCHAR(12) NOT NULL DEFAULT 'ok',
  `duration_ms` INT UNSIGNED NULL DEFAULT NULL,
  `ip` VARCHAR(45) NULL DEFAULT NULL,
  `user_agent` VARCHAR(255) NULL DEFAULT NULL,
  `properties` JSON NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `audit_logs_created_at_index` (`created_at`),
  KEY `audit_logs_user_created_index` (`user_id`, `created_at`),
  KEY `audit_logs_form_created_index` (`form_id`, `created_at`),
  KEY `audit_logs_category_created_index` (`category`, `created_at`),
  KEY `audit_logs_request_id_index` (`request_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
