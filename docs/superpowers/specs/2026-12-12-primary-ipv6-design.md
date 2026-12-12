# IPv6 principale — conception (courte)

## Intention
Voir l'IPv6 de chaque serveur dans la liste, dans la colonne « Adresse » avec l'IPv4. Les IPv6 globales sont déjà
remontées (interfaces, `ip -j addr`) mais aucune n'est désignée comme principale.

## Décidé avec l'utilisateur
- Agent 0.10.0 : `server.primary_ipv6` = adresse source choisie par le noyau pour sortir en IPv6
  (`ip -j -6 route get 2001:4860:4860::8888` → `prefsrc`) ; pas de route IPv6 → `null`.
- Agent antérieur : **rien** n'est affiché (pas d'IPv6 devinée parmi les interfaces).
- Ansible inchangé : connexion par l'IPv4 validée.

## Contrat
Champ facultatif `server.primary_ipv6` (schema_version 1 inchangé) : `null` ou une IPv6 ; le central refuse autre
chose (règle `ipv6`) et accepte son absence (anciens agents → `null`). Fixture `tests/Fixtures/snapshot.json` à jour.
L'agent ne garde qu'une adresse globale (pas `fe80::`, pas de zone `%`).

## Central
- `servers.primary_ipv6` (varchar 45, nullable, après `primary_ip`), migration + `_release/2026-12-12_002.sql`.
- Liste : « Adresse » affiche l'IPv4 (ou l'adresse manuelle) puis l'IPv6, chacune copiable ; recherche aussi sur l'IPv6.
- Fiche : « IPv6 principale ». API de lecture : `primary_ipv6`, OpenAPI.
- Tri « Agent » numérique (0.10.0 après 0.9.1) : `servers.agent_version_rank` (entier, majeur·10⁶ + mineur·10³ +
  correctif), calculé à chaque enregistrement de `agent_version`, rempli par la migration.
