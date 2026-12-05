-- Aggiunge notifiche email per-form (destinatari + oggetto + Reply-To),
-- email di conferma automatica (autoresponder) e tracciamento dell'esito
-- invio su ciascuna submission.
-- Esegui UNA VOLTA via phpMyAdmin sul DB di produzione già esistente.
-- (Le nuove installazioni lo creano già da database.sql.)

ALTER TABLE `forms`
  ADD COLUMN `notify_enabled` TINYINT(1) NOT NULL DEFAULT 0 AFTER `brevo_field_mapping`,
  ADD COLUMN `notify_recipients` JSON NULL AFTER `notify_enabled`,
  ADD COLUMN `notify_subject` VARCHAR(190) NULL AFTER `notify_recipients`,
  ADD COLUMN `notify_reply_to_field` VARCHAR(100) NULL AFTER `notify_subject`,
  ADD COLUMN `autoresponder_enabled` TINYINT(1) NOT NULL DEFAULT 0 AFTER `notify_reply_to_field`,
  ADD COLUMN `autoresponder_email_field` VARCHAR(100) NULL AFTER `autoresponder_enabled`,
  ADD COLUMN `autoresponder_subject` VARCHAR(190) NULL AFTER `autoresponder_email_field`,
  ADD COLUMN `autoresponder_body` TEXT NULL AFTER `autoresponder_subject`;

ALTER TABLE `submissions`
  ADD COLUMN `notify_sent_at` TIMESTAMP NULL DEFAULT NULL AFTER `brevo_sync_error`,
  ADD COLUMN `notify_error` VARCHAR(500) NULL AFTER `notify_sent_at`,
  ADD COLUMN `autoresponder_sent_at` TIMESTAMP NULL DEFAULT NULL AFTER `notify_error`,
  ADD COLUMN `autoresponder_error` VARCHAR(500) NULL AFTER `autoresponder_sent_at`;
