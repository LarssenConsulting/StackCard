-- StackCard central : collation binaire des références d'image Docker (migration 2026_12_19_100000).
-- À appliquer après 2026-12-19_001.sql : mysql -u scanner -p scanner < 2026-12-19_002.sql
-- Les tags Docker distinguent la casse (V2 n'est pas v2) : deux références ne doivent pas partager une vérification.

SET NAMES utf8mb4;

alter table `docker_containers` modify `image_reference` varchar(512) character set utf8mb4 collate utf8mb4_bin null;
alter table `docker_image_checks` modify `reference` varchar(512) character set utf8mb4 collate utf8mb4_bin not null;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_19_100000_binary_collation_on_docker_image_references', COALESCE(MAX(`batch`), 0) + 1 FROM `migrations`;
