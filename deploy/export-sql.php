<?php

declare(strict_types=1);

/**
 * Genera lo script SQL (schema + seed) da importare nel DB di produzione via
 * phpMyAdmin, senza bisogno di shell sul server.
 *
 * Lo schema rispecchia backend/database/migrate.php; il seed rispecchia
 * backend/database/seed.php (1 admin + form "Contatti" attivo).
 *
 * Uso:  php deploy/export-sql.php > deploy/build/database.sql
 *       php deploy/export-sql.php --fresh > deploy/build/database.sql   (aggiunge DROP TABLE IF EXISTS)
 *
 * Legge ADMIN_EMAIL/ADMIN_PASSWORD da backend/.env.production se presente,
 * altrimenti da backend/.env, con fallback ai default.
 */

require __DIR__ . '/../backend/vendor/autoload.php';

use Dotenv\Dotenv;

$backend = dirname(__DIR__) . '/backend';
$envFile = file_exists($backend . '/.env.production') ? '.env.production' : '.env';
if (file_exists($backend . '/' . $envFile)) {
    Dotenv::createImmutable($backend, $envFile)->safeLoad();
}

$adminEmail = $_ENV['ADMIN_EMAIL'] ?? 'admin@edysma.com';
$adminPassword = $_ENV['ADMIN_PASSWORD'] ?? 'password';
// Se la password è ancora un placeholder, usa un default sensato.
if (str_contains($adminPassword, '__')) {
    $adminPassword = 'password';
}

$fresh = in_array('--fresh', $argv ?? [], true);

$hash = password_hash($adminPassword, PASSWORD_DEFAULT);
$uuid = uuid_v4();

$q = static fn (string $s): string => "'" . str_replace("'", "''", $s) . "'";

$dropBlock = $fresh
    ? "\n-- Modalità --fresh: elimina eventuali tabelle esistenti prima di ricrearle.\n"
        . "DROP TABLE IF EXISTS `audit_logs`, `password_tokens`, `api_idempotency_keys`, `api_keys`, `brevo_attributes`, `project_user`, `form_user`, `submission_files`, `submissions`, `form_fields`, `forms`, `projects`, `users`;\n"
    : '';

$sql = <<<SQL
-- =====================================================================
-- ECF — Edysma Centralized Forms · schema + seed per la produzione
-- Generato da deploy/export-sql.php — importare via phpMyAdmin.
-- =====================================================================
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;{$dropBlock}

-- --- users ---
CREATE TABLE IF NOT EXISTS `users` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `email` VARCHAR(190) NOT NULL,
  `name` VARCHAR(190) NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `role` ENUM('super_admin','admin','editor','viewer') NOT NULL DEFAULT 'viewer',
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `can_view_audit_logs` TINYINT(1) NOT NULL DEFAULT 0,
  `parent_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `token_version` INT UNSIGNED NOT NULL DEFAULT 1,
  `last_login_at` TIMESTAMP NULL DEFAULT NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `users_email_unique` (`email`),
  CONSTRAINT `users_parent_id_foreign` FOREIGN KEY (`parent_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --- password_tokens ---
CREATE TABLE IF NOT EXISTS `password_tokens` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `token_hash` CHAR(64) NOT NULL,
  `purpose` ENUM('invite','reset') NOT NULL DEFAULT 'reset',
  `expires_at` TIMESTAMP NOT NULL,
  `used_at` TIMESTAMP NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `password_tokens_token_hash_unique` (`token_hash`),
  CONSTRAINT `password_tokens_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --- projects ---
CREATE TABLE IF NOT EXISTS `projects` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(190) NOT NULL,
  `description` TEXT NULL,
  `default_allowed_origins` JSON NULL,
  `default_notify_recipients` JSON NULL,
  `default_notify_cc` JSON NULL,
  `default_notify_bcc` JSON NULL,
  `default_notify_from_name` VARCHAR(190) NULL,
  `default_notify_from_email` VARCHAR(190) NULL,
  `default_autoresponder_from_name` VARCHAR(190) NULL,
  `default_autoresponder_from_email` VARCHAR(190) NULL,
  `default_autoresponder_reply_to` VARCHAR(190) NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --- forms ---
CREATE TABLE IF NOT EXISTS `forms` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `project_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `uuid` CHAR(36) NOT NULL,
  `name` VARCHAR(190) NOT NULL,
  `description` TEXT NULL,
  `success_message` VARCHAR(255) NULL,
  `redirect_url` VARCHAR(500) NULL,
  `allowed_origins` JSON NULL,
  `style` JSON NULL,
  `recaptcha_enabled` TINYINT(1) NOT NULL DEFAULT 0,
  `recaptcha_site_key` VARCHAR(190) NULL,
  `recaptcha_secret_key` VARCHAR(190) NULL,
  `brevo_enabled` TINYINT(1) NOT NULL DEFAULT 0,
  `brevo_api_key` VARCHAR(190) NULL,
  `brevo_list_id` INT UNSIGNED NULL,
  `brevo_field_mapping` JSON NULL,
  `notify_enabled` TINYINT(1) NOT NULL DEFAULT 0,
  `notify_recipients` JSON NULL,
  `notify_cc` JSON NULL,
  `notify_bcc` JSON NULL,
  `notify_from_name` VARCHAR(190) NULL,
  `notify_from_email` VARCHAR(190) NULL,
  `notify_subject` VARCHAR(190) NULL,
  `notify_reply_to_field` VARCHAR(100) NULL,
  `notify_body` TEXT NULL,
  `autoresponder_enabled` TINYINT(1) NOT NULL DEFAULT 0,
  `autoresponder_email_field` VARCHAR(100) NULL,
  `autoresponder_from_name` VARCHAR(190) NULL,
  `autoresponder_from_email` VARCHAR(190) NULL,
  `autoresponder_reply_to` VARCHAR(190) NULL,
  `autoresponder_subject` VARCHAR(190) NULL,
  `autoresponder_body` TEXT NULL,
  `spam_alert_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `spam_alert_threshold` SMALLINT UNSIGNED NOT NULL DEFAULT 5,
  `spam_alert_window_minutes` SMALLINT UNSIGNED NOT NULL DEFAULT 60,
  `spam_alert_cooldown_minutes` SMALLINT UNSIGNED NOT NULL DEFAULT 60,
  `spam_alert_recipients` JSON NULL,
  `file_retention_months` SMALLINT UNSIGNED NULL DEFAULT NULL,
  `status` ENUM('draft','active','disabled') NOT NULL DEFAULT 'draft',
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `forms_uuid_unique` (`uuid`),
  KEY `forms_project_id_index` (`project_id`),
  CONSTRAINT `forms_project_id_foreign` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --- form_fields ---
CREATE TABLE IF NOT EXISTS `form_fields` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `form_id` BIGINT UNSIGNED NOT NULL,
  `key` VARCHAR(100) NOT NULL,
  `label` VARCHAR(190) NOT NULL,
  `type` ENUM('text','email','textarea','number','select','radio','checkbox','date','hidden','privacy_consent','time_slot','file','section','tel') NOT NULL,
  `required` TINYINT(1) NOT NULL DEFAULT 0,
  `placeholder` VARCHAR(190) NULL,
  `options` JSON NULL,
  `validation` JSON NULL,
  `content` TEXT NULL,
  `help` VARCHAR(500) NULL,
  `sort_order` INT NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `form_fields_form_id_key_unique` (`form_id`,`key`),
  CONSTRAINT `form_fields_form_id_foreign` FOREIGN KEY (`form_id`) REFERENCES `forms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --- submissions ---
CREATE TABLE IF NOT EXISTS `submissions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `form_id` BIGINT UNSIGNED NOT NULL,
  `payload` JSON NOT NULL,
  `source_url` VARCHAR(500) NULL,
  `ip` VARCHAR(45) NULL,
  `user_agent` VARCHAR(255) NULL,
  `brevo_synced_at` TIMESTAMP NULL DEFAULT NULL,
  `brevo_sync_error` VARCHAR(500) NULL,
  `notify_sent_at` TIMESTAMP NULL DEFAULT NULL,
  `notify_error` VARCHAR(500) NULL,
  `autoresponder_sent_at` TIMESTAMP NULL DEFAULT NULL,
  `autoresponder_error` VARCHAR(500) NULL,
  `is_imported` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `deleted_at` TIMESTAMP NULL DEFAULT NULL,
  `deleted_by` BIGINT UNSIGNED NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `submissions_form_imported_index` (`form_id`,`is_imported`),
  KEY `submissions_form_deleted_index` (`form_id`,`deleted_at`),
  CONSTRAINT `submissions_form_id_foreign` FOREIGN KEY (`form_id`) REFERENCES `forms` (`id`) ON DELETE CASCADE,
  CONSTRAINT `submissions_deleted_by_foreign` FOREIGN KEY (`deleted_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --- submission_files ---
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

-- --- form_user (form assegnati a Viewer/Editor) ---
CREATE TABLE IF NOT EXISTS `form_user` (
  `user_id` BIGINT UNSIGNED NOT NULL,
  `form_id` BIGINT UNSIGNED NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`,`form_id`),
  KEY `form_user_form_id_index` (`form_id`),
  CONSTRAINT `form_user_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `form_user_form_id_foreign` FOREIGN KEY (`form_id`) REFERENCES `forms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --- project_user (progetti assegnati a Viewer/Editor) ---
CREATE TABLE IF NOT EXISTS `project_user` (
  `user_id` BIGINT UNSIGNED NOT NULL,
  `project_id` BIGINT UNSIGNED NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`,`project_id`),
  KEY `project_user_project_id_index` (`project_id`),
  CONSTRAINT `project_user_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `project_user_project_id_foreign` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --- brevo_attributes ---
CREATE TABLE IF NOT EXISTS `brevo_attributes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `form_id` BIGINT UNSIGNED NOT NULL,
  `name` VARCHAR(190) NOT NULL,
  `type` VARCHAR(50) NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `brevo_attributes_form_id_name_unique` (`form_id`,`name`),
  CONSTRAINT `brevo_attributes_form_id_foreign` FOREIGN KEY (`form_id`) REFERENCES `forms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --- api_keys ---
CREATE TABLE IF NOT EXISTS `api_keys` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `name` VARCHAR(190) NOT NULL,
  `key_prefix` VARCHAR(20) NOT NULL,
  `key_hash` CHAR(64) NOT NULL,
  `scopes` JSON NOT NULL,
  `expires_at` TIMESTAMP NULL DEFAULT NULL,
  `last_used_at` TIMESTAMP NULL DEFAULT NULL,
  `revoked_at` TIMESTAMP NULL DEFAULT NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `api_keys_key_hash_unique` (`key_hash`),
  KEY `api_keys_user_id_index` (`user_id`),
  CONSTRAINT `api_keys_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --- api_idempotency_keys ---
CREATE TABLE IF NOT EXISTS `api_idempotency_keys` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `api_key_id` BIGINT UNSIGNED NOT NULL,
  `idempotency_key` VARCHAR(128) NOT NULL,
  `request_hash` CHAR(64) NOT NULL,
  `form_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `api_idempotency_keys_api_key_id_idempotency_key_unique` (`api_key_id`,`idempotency_key`),
  CONSTRAINT `api_idempotency_keys_api_key_id_foreign` FOREIGN KEY (`api_key_id`) REFERENCES `api_keys` (`id`) ON DELETE CASCADE,
  CONSTRAINT `api_idempotency_keys_form_id_foreign` FOREIGN KEY (`form_id`) REFERENCES `forms` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --- audit_logs ---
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

-- =====================================================================
-- Seed
-- =====================================================================

INSERT INTO `users` (`email`, `name`, `password_hash`, `role`, `is_active`, `token_version`, `created_at`, `updated_at`)
VALUES ({$q($adminEmail)}, 'Amministratore', {$q($hash)}, 'super_admin', 1, 1, NOW(), NOW());

INSERT INTO `forms` (`uuid`, `name`, `description`, `success_message`, `allowed_origins`, `status`, `created_at`, `updated_at`)
VALUES ({$q($uuid)}, 'Contatti', 'Modulo di contatto di esempio.', 'Grazie! Ti risponderemo al più presto.', NULL, 'active', NOW(), NOW());

SET @form_id = LAST_INSERT_ID();

INSERT INTO `form_fields` (`form_id`, `key`, `label`, `type`, `required`, `placeholder`, `options`, `validation`, `sort_order`, `created_at`, `updated_at`) VALUES
(@form_id, 'nome', 'Nome', 'text', 1, 'Il tuo nome', NULL, NULL, 0, NOW(), NOW()),
(@form_id, 'email', 'Email', 'email', 1, 'tu@esempio.it', NULL, NULL, 1, NOW(), NOW()),
(@form_id, 'messaggio', 'Messaggio', 'textarea', 1, 'Scrivi qui...', NULL, NULL, 2, NOW(), NOW());

SET FOREIGN_KEY_CHECKS = 1;

-- Admin: {$adminEmail}
-- Form "Contatti" UUID pubblico: {$uuid}

SQL;

echo $sql;

function uuid_v4(): string
{
    $data = random_bytes(16);
    $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
    $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}
