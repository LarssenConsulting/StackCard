-- StackCard central : historique des paquets (migration 2026_12_18_000000).
-- À appliquer après 2026-12-12_003.sql : mysql -u scanner -p scanner < 2026-12-18_001.sql
-- Puis, une fois : php artisan discover:backfill-package-changes (reprend les 30 jours d'inventaires conservés).

SET NAMES utf8mb4;

create table `package_changes` (`id` bigint unsigned not null auto_increment primary key, `server_id` bigint unsigned not null, `server_section_id` bigint unsigned null, `package` varchar(255) not null, `arch` varchar(32) not null, `change` varchar(16) not null, `from_version` varchar(255) null, `to_version` varchar(255) null, `security` tinyint(1) null, `installed_at` timestamp null, `detected_at` timestamp not null) default character set utf8mb4 collate 'utf8mb4_unicode_ci';
alter table `package_changes` add constraint `package_changes_server_id_foreign` foreign key (`server_id`) references `servers` (`id`) on delete cascade;
alter table `package_changes` add constraint `package_changes_server_section_id_foreign` foreign key (`server_section_id`) references `server_sections` (`id`) on delete set null;
alter table `package_changes` add index `package_changes_server_id_detected_at_index`(`server_id`, `detected_at`);
alter table `package_changes` add index `package_changes_detected_at_index`(`detected_at`);
alter table `package_changes` add index `package_changes_package_index`(`package`);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_18_000000_create_package_changes_table', COALESCE(MAX(`batch`), 0) + 1 FROM `migrations`;
