-- =====================================================================
-- ECF · Migrazione: accesso limitato per form (Viewer / Editor)
-- Data: 2026-12-11
--
-- Da importare una tantum via phpMyAdmin sul DB di produzione (Aruba),
-- DOPO 2026-12-10-add-tel-field.sql. Idempotente (IF NOT EXISTS).
-- Senza righe in questa tabella nessun utente cambia comportamento.
-- =====================================================================

CREATE TABLE IF NOT EXISTS `form_user` (
  `user_id` BIGINT UNSIGNED NOT NULL,
  `form_id` BIGINT UNSIGNED NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`,`form_id`),
  KEY `form_user_form_id_index` (`form_id`),
  CONSTRAINT `form_user_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `form_user_form_id_foreign` FOREIGN KEY (`form_id`) REFERENCES `forms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
