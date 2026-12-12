-- StackCard central : IPv6 principale des serveurs et rang numérique de la version d'agent (migration 2026_12_12_100000).
-- À appliquer après 2026-12-12_001.sql : mysql -u scanner -p scanner < 2026-12-12_002.sql
-- Écrit à la main d'après la migration (MAMP arrêté, pas de `migrate --pretend`) : même forme que 2026-12-05_001.sql.
-- primary_ipv6 se remplit au prochain inventaire des agents ≥ 0.10 ; le rang est calculé ici pour les versions x.y.z.

SET NAMES utf8mb4;

ALTER TABLE `servers`
  ADD `primary_ipv6` varchar(45) NULL AFTER `primary_ip`,
  ADD `agent_version_rank` bigint unsigned NULL AFTER `agent_version`;

UPDATE `servers`
  SET `agent_version_rank` =
        CAST(SUBSTRING_INDEX(`agent_version`, '.', 1) AS UNSIGNED) * 1000000
      + CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(`agent_version`, '.', 2), '.', -1) AS UNSIGNED) * 1000
      + CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(`agent_version`, '.', 3), '.', -1) AS UNSIGNED)
  WHERE `agent_version` REGEXP '^[0-9]{1,3}\\.[0-9]{1,3}\\.[0-9]{1,3}$';

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_12_100000_add_primary_ipv6_and_agent_version_rank_to_servers', COALESCE(MAX(`batch`), 0) + 1 FROM `migrations`;
