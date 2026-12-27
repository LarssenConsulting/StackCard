-- StackCard central : analyses IA de la configuration Apache (migration 2026_12_28_000000).
-- À appliquer après 2026-12-19_003.sql : mysql -u scanner -p scanner < 2026-12-28_001.sql
-- Voir docs/install-central.md (« Analyse IA de la configuration Apache ») : DISCOVER_AI_DRIVER, file d'attente.

SET NAMES utf8mb4;

create table `apache_config_reviews` (`id` bigint unsigned not null auto_increment primary key, `server_id` bigint unsigned not null, `user_id` bigint unsigned null, `status` varchar(16) not null, `driver` varchar(8) not null, `model` varchar(64) not null, `input_sha256` varchar(64) null, `summary` text null, `findings` json null, `proposed_files` json null, `usage` json null, `error` text null, `started_at` timestamp null, `finished_at` timestamp null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci';
alter table `apache_config_reviews` add constraint `apache_config_reviews_server_id_foreign` foreign key (`server_id`) references `servers` (`id`) on delete cascade;
alter table `apache_config_reviews` add constraint `apache_config_reviews_user_id_foreign` foreign key (`user_id`) references `users` (`id`) on delete set null;
alter table `apache_config_reviews` add index `apache_config_reviews_server_id_created_at_index`(`server_id`, `created_at`);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_28_000000_create_apache_config_reviews_table', COALESCE(MAX(`batch`), 0) + 1 FROM `migrations`;
