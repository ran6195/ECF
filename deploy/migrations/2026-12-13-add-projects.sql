-- =====================================================================
-- ECF · Migrazione: Progetti (raggruppamento form, default cliente, RBAC)
-- Data: 2026-12-13
--
-- Da importare una tantum via phpMyAdmin sul DB di produzione (Aruba),
-- DOPO 2026-12-12-add-notify-body.sql.
--
-- Aggiunge:
-- - tabella `projects` (anagrafica + default CORS e destinatari notifica)
-- - colonna nullable `forms.project_id` (ON DELETE SET NULL: eliminare un
--   progetto sposta i form in "Senza progetto" senza cancellarli)
-- - tabella pivot `project_user` (assegnazione progetti a Viewer/Editor)
-- =====================================================================

CREATE TABLE IF NOT EXISTS `projects` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(190) NOT NULL,
  `description` TEXT NULL,
  `default_allowed_origins` JSON NULL,
  `default_notify_recipients` JSON NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `forms`
  ADD COLUMN `project_id` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `id`,
  ADD KEY `forms_project_id_index` (`project_id`),
  ADD CONSTRAINT `forms_project_id_foreign`
    FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE SET NULL;

CREATE TABLE IF NOT EXISTS `project_user` (
  `user_id` BIGINT UNSIGNED NOT NULL,
  `project_id` BIGINT UNSIGNED NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`, `project_id`),
  KEY `project_user_project_id_index` (`project_id`),
  CONSTRAINT `project_user_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `project_user_project_id_foreign` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
