-- =====================================================================
-- ECF · Migrazione: Corpo email personalizzabile per la notifica
-- Data: 2026-12-12
--
-- Da importare una tantum via phpMyAdmin sul DB di produzione (Aruba),
-- DOPO 2026-12-11-add-form-user.sql.
--
-- Aggiunge forms.notify_body: testo personalizzato opzionale per l'email
-- di notifica ai destinatari (supporta gli stessi segnaposto dei campi
-- e {riepilogo} dell'autoresponder). Se NULL/vuoto resta il riepilogo standard.
-- =====================================================================

ALTER TABLE `forms`
  ADD COLUMN `notify_body` TEXT NULL DEFAULT NULL AFTER `notify_reply_to_field`;
