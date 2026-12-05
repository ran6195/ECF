-- Aggiunge la gestione utenti con gerarchia a 4 ruoli (Opzione A: team interno)
-- e la tabella password_tokens per inviti e reset password via SMTP.
-- Esegui UNA VOLTA via phpMyAdmin sul DB di produzione già esistente.
-- (Le nuove installazioni le creano già da database.sql.)

ALTER TABLE `users`
  ADD COLUMN `name` VARCHAR(190) NULL AFTER `email`,
  ADD COLUMN `role` ENUM('super_admin','admin','editor','viewer') NOT NULL DEFAULT 'viewer' AFTER `password_hash`,
  ADD COLUMN `is_active` TINYINT(1) NOT NULL DEFAULT 1 AFTER `role`,
  ADD COLUMN `parent_id` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `is_active`,
  ADD COLUMN `token_version` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `parent_id`,
  ADD COLUMN `last_login_at` TIMESTAMP NULL DEFAULT NULL AFTER `token_version`,
  ADD CONSTRAINT `users_parent_id_foreign` FOREIGN KEY (`parent_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;

-- Promuove automaticamente tutti gli account amministratori preesistenti a super_admin.
UPDATE `users` SET `role` = 'super_admin', `is_active` = 1, `token_version` = 1;

CREATE TABLE IF NOT EXISTS `password_tokens` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `token_hash` CHAR(64) NOT NULL,
  `purpose` ENUM('invite','reset') NOT NULL DEFAULT 'reset',
  `expires_at` TIMESTAMP NOT NULL,
  `used_at` TIMESTAMP NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `password_tokens_token_hash_unique` (`token_hash`),
  CONSTRAINT `password_tokens_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
