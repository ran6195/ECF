-- Aggiunge il flag `is_imported` su `submissions` per distinguere i dati
-- storici importati da CSV/JSON (1) dai nuovi invii raccolti da ECF (0).
-- Esegui UNA VOLTA via phpMyAdmin sul DB di produzione già esistente.

ALTER TABLE `submissions`
  ADD COLUMN `is_imported` TINYINT(1) NOT NULL DEFAULT 0 AFTER `autoresponder_error`,
  ADD INDEX `submissions_form_imported_index` (`form_id`, `is_imported`);
