-- =====================================================================
-- ECF · Migrazione: Archiviazione (soft-delete) delle submission di test
-- Data: 2026-12-07
--
-- Da importare una tantum via phpMyAdmin sul DB di produzione (Aruba).
--
-- Aggiunge `deleted_at` e `deleted_by` a `submissions` così i Super Admin
-- possono nascondere/archiviare le submission di test dalla vista principale,
-- dai conteggi e dagli export standard, conservandole nel database per
-- consultazione, export dedicato o ripristino.
-- =====================================================================

ALTER TABLE `submissions`
  ADD COLUMN `deleted_at` TIMESTAMP NULL DEFAULT NULL AFTER `created_at`,
  ADD COLUMN `deleted_by` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `deleted_at`,
  ADD KEY `submissions_form_deleted_index` (`form_id`, `deleted_at`),
  ADD CONSTRAINT `submissions_deleted_by_foreign`
    FOREIGN KEY (`deleted_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;
