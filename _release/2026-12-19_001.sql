-- StackCard central : images Docker obsolètes (migration 2026_12_19_000000).
-- À appliquer après 2026-12-18_001.sql : mysql -u scanner -p scanner < 2026-12-19_001.sql
-- Les empreintes se remplissent au prochain inventaire de chaque serveur ; les registres sont interrogés
-- par la tâche planifiée discover:check-docker-images (toutes les heures, chaque image au plus toutes les 6 h).

SET NAMES utf8mb4;

alter table `docker_containers` add `image_reference` varchar(512) null after `image`;
alter table `docker_containers` add `image_digest` varchar(71) null after `image_reference`;
alter table `docker_containers` add `image_pulled_digest` varchar(71) null after `image_digest`;
alter table `docker_containers` add index `docker_containers_image_reference_index`(`image_reference`);
create table `docker_image_checks` (`id` bigint unsigned not null auto_increment primary key, `reference` varchar(512) not null, `remote_digest` varchar(71) null, `checked_at` timestamp null, `error` varchar(255) null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci';
alter table `docker_image_checks` add unique `docker_image_checks_reference_unique`(`reference`);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_19_000000_add_docker_image_checks', COALESCE(MAX(`batch`), 0) + 1 FROM `migrations`;
