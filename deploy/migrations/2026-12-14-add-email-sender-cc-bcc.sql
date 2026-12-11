-- =====================================================================
-- ECF · Migrazione: Mittente (From), CC/BCC notifiche e Reply-To autoresponder
-- Data: 2026-12-14
--
-- Da importare una tantum via phpMyAdmin sul DB di produzione (Aruba),
-- DOPO 2026-12-13-add-projects.sql.
--
-- Aggiunge:
-- - su `forms`:
--     notify_cc, notify_bcc (JSON: elenchi indirizzi email)
--     notify_from_name, notify_from_email (mittente personalizzato notifiche)
--     autoresponder_from_name, autoresponder_from_email, autoresponder_reply_to
-- - su `projects`:
--     default_notify_cc, default_notify_bcc,
--     default_notify_from_name, default_notify_from_email,
--     default_autoresponder_from_name, default_autoresponder_from_email,
--     default_autoresponder_reply_to
-- =====================================================================

ALTER TABLE `forms`
  ADD COLUMN `notify_cc` JSON NULL DEFAULT NULL AFTER `notify_recipients`,
  ADD COLUMN `notify_bcc` JSON NULL DEFAULT NULL AFTER `notify_cc`,
  ADD COLUMN `notify_from_name` VARCHAR(190) NULL DEFAULT NULL AFTER `notify_bcc`,
  ADD COLUMN `notify_from_email` VARCHAR(190) NULL DEFAULT NULL AFTER `notify_from_name`,
  ADD COLUMN `autoresponder_from_name` VARCHAR(190) NULL DEFAULT NULL AFTER `autoresponder_email_field`,
  ADD COLUMN `autoresponder_from_email` VARCHAR(190) NULL DEFAULT NULL AFTER `autoresponder_from_name`,
  ADD COLUMN `autoresponder_reply_to` VARCHAR(190) NULL DEFAULT NULL AFTER `autoresponder_from_email`;

ALTER TABLE `projects`
  ADD COLUMN `default_notify_cc` JSON NULL DEFAULT NULL AFTER `default_notify_recipients`,
  ADD COLUMN `default_notify_bcc` JSON NULL DEFAULT NULL AFTER `default_notify_cc`,
  ADD COLUMN `default_notify_from_name` VARCHAR(190) NULL DEFAULT NULL AFTER `default_notify_bcc`,
  ADD COLUMN `default_notify_from_email` VARCHAR(190) NULL DEFAULT NULL AFTER `default_notify_from_name`,
  ADD COLUMN `default_autoresponder_from_name` VARCHAR(190) NULL DEFAULT NULL AFTER `default_notify_from_email`,
  ADD COLUMN `default_autoresponder_from_email` VARCHAR(190) NULL DEFAULT NULL AFTER `default_autoresponder_from_name`,
  ADD COLUMN `default_autoresponder_reply_to` VARCHAR(190) NULL DEFAULT NULL AFTER `default_autoresponder_from_email`;
