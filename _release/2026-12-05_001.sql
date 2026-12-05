-- StackCard central : versions PHP installées par serveur (migration 2026_12_05_000000).
-- À appliquer après 2026-12-04_001.sql : mysql -u scanner -p scanner < 2026-12-05_001.sql
-- Écrit à la main d'après la migration (MAMP arrêté, pas de `migrate --pretend`) : même forme que 2026-11-14_001.sql.
-- Aucun remplissage : la table se remplit au prochain inventaire de chaque serveur (≤ 1 h), à partir des sections
-- packages, php et apt_sources déjà envoyées par les agents ≥ 0.5.

SET NAMES utf8mb4;

CREATE TABLE `server_php_versions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `server_id` bigint unsigned NOT NULL,
  `branch` varchar(16) NOT NULL,
  `php_version` varchar(64) NULL DEFAULT NULL,
  `package_version` varchar(255) NULL DEFAULT NULL,
  `sapis` json NOT NULL,
  `origin` varchar(16) NOT NULL,
  `origin_detail` varchar(255) NULL DEFAULT NULL,
  `support_basis` varchar(16) NOT NULL,
  `supported_until` date NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `server_php_versions_server_id_branch_unique` (`server_id`, `branch`),
  KEY `server_php_versions_branch_index` (`branch`),
  KEY `server_php_versions_supported_until_index` (`supported_until`),
  CONSTRAINT `server_php_versions_server_id_foreign` FOREIGN KEY (`server_id`) REFERENCES `servers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_05_000000_create_server_php_versions_table', COALESCE(MAX(`batch`), 0) + 1 FROM `migrations`;
