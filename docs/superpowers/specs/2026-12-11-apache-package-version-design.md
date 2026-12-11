# Version complète d'Apache — conception (courte)

## Intention
Apache vient des dépôts Ubuntu (LTS) : `2.4.58` seul ne dit pas si les correctifs sont appliqués. La révision Debian du paquet (`2.4.58-1ubuntu8.5`) le dit. L'afficher sur la fiche serveur, avec la mise à jour en attente s'il y en a une.

## Objectifs
- `servers.apache_package_version` : version du paquet `apache2` installé (état `ii`, ou `hi` s'il est bloqué par `apt-mark hold`), tirée de la dernière section `packages` valide, à chaque inventaire qui envoie cette section.
- Fiche serveur : « Apache » = `2.4.58 (paquet 2.4.58-1ubuntu8.5)` ; si `server_updates` a une ligne `apache2`, une mention « Mise à jour disponible : <candidate> (sécurité) ».
- API de lecture : champ `apache_package_version` (liste et détail), OpenAPI à jour.

## Non-objectifs
Pas de colonne dans la liste des serveurs, pas de hostvar Ansible, pas de changement d'agent.

## Approches
- **Retenue :** colonne stockée à l'ingestion (comme `ssh_version`), lue sans coût par la fiche et l'API.
- Écartée : relire la section `packages` (plusieurs centaines de Ko) à chaque affichage.
- Écartée : changer l'agent pour qu'`apache2 -v` remonte plus : il ne connaît pas la révision Debian.

## Décidé
- Section `packages` absente de l'envoi ou `skipped_not_due` → rien ne change ; section en erreur → la dernière valeur est gardée ; section valide sans `apache2` installé → `null`.
- Valeur gardée seulement si elle ressemble à une version Debian (`^[0-9A-Za-z.+~:-]{1,255}$`), sinon `null`.
- Migration + `_release/2026-12-11_001.sql` ; `CLAUDE.md` mis à jour.
