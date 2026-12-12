-- StackCard central : réglages de liste par compte (nombre de lignes par page) (migration 2026_12_12_200000).
-- À appliquer après 2026-12-12_002.sql : mysql -u scanner -p scanner < 2026-12-12_003.sql
-- Écrit à la main d'après la migration (MAMP arrêté, pas de `migrate --pretend`) : même forme que 2026-12-05_001.sql.

SET NAMES utf8mb4;

ALTER TABLE `users`
  ADD `table_preferences` json NULL;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_12_200000_add_table_preferences_to_users', COALESCE(MAX(`batch`), 0) + 1 FROM `migrations`;
