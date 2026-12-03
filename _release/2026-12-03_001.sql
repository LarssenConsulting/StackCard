-- Résumé OpenSSH de la section ssh (agent 0.8) : version de sshd, échange de clés hybride
-- post-quantique proposé, RSA encore utilisé ; NULL = inconnu jusqu'au prochain inventaire.
ALTER TABLE `servers`
  ADD `ssh_version` varchar(16) NULL AFTER `firewall_engines`,
  ADD `ssh_pq_kex` tinyint(1) NULL AFTER `ssh_version`,
  ADD `ssh_rsa` tinyint(1) NULL AFTER `ssh_pq_kex`;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_03_000000_add_ssh_summary_to_servers', COALESCE(MAX(`batch`), 0) + 1 FROM `migrations`;
