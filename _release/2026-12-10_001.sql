-- StackCard central : tags de serveurs (migration 2026_12_10_000000).
-- À appliquer après 2026-12-05_001.sql : mysql -u scanner -p scanner < 2026-12-10_001.sql
-- Posés à la main par un admin, chacun devient le groupe Ansible tag_<slug> ; le slug est figé après la création.

SET NAMES utf8mb4;

CREATE TABLE `tags` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `name` varchar(64) NOT NULL,
  `slug` varchar(48) NOT NULL,
  `color` varchar(16) NULL,
  `created_at` timestamp NULL,
  `updated_at` timestamp NULL
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE 'utf8mb4_unicode_ci';
ALTER TABLE `tags` ADD UNIQUE `tags_name_unique`(`name`);
ALTER TABLE `tags` ADD UNIQUE `tags_slug_unique`(`slug`);

CREATE TABLE `server_tag` (
  `server_id` bigint unsigned NOT NULL,
  `tag_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`server_id`, `tag_id`)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE 'utf8mb4_unicode_ci';
ALTER TABLE `server_tag` ADD CONSTRAINT `server_tag_server_id_foreign` FOREIGN KEY (`server_id`) REFERENCES `servers` (`id`) ON DELETE CASCADE;
ALTER TABLE `server_tag` ADD CONSTRAINT `server_tag_tag_id_foreign` FOREIGN KEY (`tag_id`) REFERENCES `tags` (`id`) ON DELETE CASCADE;
ALTER TABLE `server_tag` ADD INDEX `server_tag_tag_id_index`(`tag_id`);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_10_000000_create_tags_tables', COALESCE(MAX(`batch`), 0) + 1 FROM `migrations`;
