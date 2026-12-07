-- =====================================================================
-- ECF · Migrazione: Chiavi API personali per Admin + delega Registro attività
-- Data: 2026-12-07
--
-- Da importare una tantum via phpMyAdmin sul DB di produzione (Aruba).
--
-- 1) users.can_view_audit_logs:
--    Consente a un Super Admin di abilitare in modo granulare un singolo Admin
--    alla consultazione del Registro attività e all'assegnazione dello scope
--    API/MCP `audit:read` (default 0 = disattivato).
--
-- 2) api_keys.user_id:
--    Associa ogni chiave API all'utente proprietario. Le chiavi preesistenti
--    restano con user_id = NULL e risultano visibili solo ai Super Admin.
-- =====================================================================

ALTER TABLE `users`
  ADD COLUMN `can_view_audit_logs` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_active`;

ALTER TABLE `api_keys`
  ADD COLUMN `user_id` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `id`,
  ADD KEY `api_keys_user_id_index` (`user_id`),
  ADD CONSTRAINT `api_keys_user_id_foreign`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;
