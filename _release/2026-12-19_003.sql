-- StackCard central : version et date des images Docker en cours et disponibles (migration 2026_12_19_200000).
-- À appliquer après 2026-12-19_002.sql : mysql -u scanner -p scanner < 2026-12-19_003.sql

SET NAMES utf8mb4;

alter table `docker_containers` add `image_created_at` timestamp null after `image_pulled_digest`;
alter table `docker_image_checks` add `remote_version` varchar(128) null after `remote_digest`;
alter table `docker_image_checks` add `remote_created_at` timestamp null after `remote_version`;
alter table `docker_image_checks` add `details_digest` varchar(71) null after `remote_created_at`;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_19_200000_add_docker_image_details', COALESCE(MAX(`batch`), 0) + 1 FROM `migrations`;
