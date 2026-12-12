-- StackCard central : ordre manuel de la liste des serveurs (migration 2026_12_12_000000).
-- À appliquer après 2026-12-11_001.sql : mysql -u scanner -p scanner < 2026-12-12_001.sql
-- Écrit à la main d'après la migration (MAMP arrêté, pas de `migrate --pretend`) : même forme que 2026-12-05_001.sql.
-- Les serveurs existants sont numérotés par nom, l'ordre que la liste avait jusqu'ici (MySQL ≥ 8.0, MariaDB ≥ 10.2).

SET NAMES utf8mb4;

ALTER TABLE `servers`
  ADD `sort_order` int unsigned NOT NULL DEFAULT 0 AFTER `ansible_excluded`,
  ADD INDEX `servers_sort_order_index`(`sort_order`);

UPDATE `servers` s
  JOIN (SELECT `id`, ROW_NUMBER() OVER (ORDER BY `name`, `id`) AS `position` FROM `servers`) o ON o.`id` = s.`id`
  SET s.`sort_order` = o.`position`;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_12_000000_add_sort_order_to_servers', COALESCE(MAX(`batch`), 0) + 1 FROM `migrations`;
