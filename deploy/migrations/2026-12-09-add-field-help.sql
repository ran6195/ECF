-- =====================================================================
-- ECF · Migrazione: Testo di aiuto dei campi
-- Data: 2026-12-09
--
-- Da importare una tantum via phpMyAdmin sul DB di produzione (Aruba),
-- DOPO 2026-12-08-add-section-blocks.sql.
--
-- Aggiunge form_fields.help: testo semplice (max 500 caratteri) mostrato
-- sotto il controllo con classe .ecf-field-help e collegato via aria-describedby.
-- =====================================================================

ALTER TABLE `form_fields`
  ADD COLUMN `help` VARCHAR(500) NULL DEFAULT NULL AFTER `content`;
