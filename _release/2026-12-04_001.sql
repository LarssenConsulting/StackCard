-- Mises à jour en diffusion progressive d'Ubuntu (section apt_updates, agent 0.9) : retenues par APT
-- pour ce serveur, donc pas en attente, mais comptées à part ; NULL = inconnu (agent < 0.9).
ALTER TABLE `servers`
  ADD `phased_updates_count` int unsigned NULL AFTER `security_updates_count`;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_04_000000_add_phased_updates_count_to_servers', COALESCE(MAX(`batch`), 0) + 1 FROM `migrations`;
