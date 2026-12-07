-- =====================================================================
-- ECF · Migrazione: Tipo campo "tel" (telefono)
-- Data: 2026-12-10
--
-- Da importare una tantum via phpMyAdmin sul DB di produzione (Aruba),
-- DOPO 2026-12-09-add-field-help.sql.
-- =====================================================================

ALTER TABLE `form_fields`
  MODIFY COLUMN `type` ENUM('text','email','textarea','number','select','radio','checkbox','date','hidden','privacy_consent','time_slot','file','section','tel') NOT NULL;
