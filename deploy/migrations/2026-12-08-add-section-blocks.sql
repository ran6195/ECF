-- =====================================================================
-- ECF · Migrazione: Blocchi di sezione (tipo campo "section")
-- Data: 2026-12-08
--
-- Da importare una tantum via phpMyAdmin sul DB di produzione (Aruba),
-- DOPO 2026-12-07-add-file-uploads.sql.
--
-- 1. Aggiunge il tipo "section" all'ENUM di form_fields.type: blocco non-input
--    con titolo (label) e testo (content), che raggruppa i campi successivi.
-- 2. Aggiunge form_fields.content (testo in mini-markdown, max 5000 caratteri).
-- =====================================================================

ALTER TABLE `form_fields`
  MODIFY COLUMN `type` ENUM('text','email','textarea','number','select','radio','checkbox','date','hidden','privacy_consent','time_slot','file','section') NOT NULL;

ALTER TABLE `form_fields`
  ADD COLUMN `content` TEXT NULL DEFAULT NULL AFTER `validation`;
