-- Aggiunge la configurazione per-form degli avvisi email anti-spam (honeypot):
-- attivo di default, 5 tentativi bloccati in 60 minuti, cooldown 60 minuti,
-- destinatari opzionali (se NULL invia a tutti i Super Admin attivi).
-- Esegui UNA VOLTA via phpMyAdmin sul DB di produzione già esistente.

ALTER TABLE `forms`
  ADD COLUMN `spam_alert_enabled` TINYINT(1) NOT NULL DEFAULT 1 AFTER `autoresponder_body`,
  ADD COLUMN `spam_alert_threshold` SMALLINT UNSIGNED NOT NULL DEFAULT 5 AFTER `spam_alert_enabled`,
  ADD COLUMN `spam_alert_window_minutes` SMALLINT UNSIGNED NOT NULL DEFAULT 60 AFTER `spam_alert_threshold`,
  ADD COLUMN `spam_alert_cooldown_minutes` SMALLINT UNSIGNED NOT NULL DEFAULT 60 AFTER `spam_alert_window_minutes`,
  ADD COLUMN `spam_alert_recipients` JSON NULL DEFAULT NULL AFTER `spam_alert_cooldown_minutes`;
