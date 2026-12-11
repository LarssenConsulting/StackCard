-- StackCard central : version complète du paquet apache2 (migration 2026_12_11_000000).
-- À appliquer après 2026-12-10_001.sql : mysql -u scanner -p scanner < 2026-12-11_001.sql
-- Se remplit au prochain inventaire de chaque serveur (≤ 1 h), d'après la section packages (agents ≥ 0.5).

SET NAMES utf8mb4;

ALTER TABLE `servers`
  ADD `apache_package_version` varchar(255) NULL AFTER `apache_version`;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_11_000000_add_apache_package_version_to_servers', COALESCE(MAX(`batch`), 0) + 1 FROM `migrations`;
