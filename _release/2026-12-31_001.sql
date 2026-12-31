-- StackCard central : clients et rapports PDF de serveur (migration 2026_12_31_000000).
-- À appliquer après 2026-12-28_001.sql : mysql -u scanner -p scanner < 2026-12-31_001.sql

SET NAMES utf8mb4;

create table `clients` (`id` bigint unsigned not null auto_increment primary key, `name` varchar(120) not null, `logo_path` varchar(255) null, `rssi_name` varchar(120) null, `rssi_email` varchar(190) null, `notes` text null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci';
alter table `clients` add unique `clients_name_unique`(`name`);
alter table `servers` add `client_id` bigint unsigned null after `notes`;
alter table `servers` add constraint `servers_client_id_foreign` foreign key (`client_id`) references `clients` (`id`) on delete set null;
create table `server_reports` (`id` bigint unsigned not null auto_increment primary key, `server_id` bigint unsigned not null, `user_id` bigint unsigned null, `audience` varchar(8) not null, `period_from` date not null, `period_to` date not null, `path` varchar(255) not null, `size` int unsigned not null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci';
alter table `server_reports` add constraint `server_reports_server_id_foreign` foreign key (`server_id`) references `servers` (`id`) on delete cascade;
alter table `server_reports` add constraint `server_reports_user_id_foreign` foreign key (`user_id`) references `users` (`id`) on delete set null;
alter table `server_reports` add index `server_reports_server_id_created_at_index`(`server_id`, `created_at`);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_31_000000_create_clients_and_server_reports', COALESCE(MAX(`batch`), 0) + 1 FROM `migrations`;
