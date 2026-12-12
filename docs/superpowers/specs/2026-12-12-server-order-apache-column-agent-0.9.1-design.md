# Ordre des serveurs, colonne Apache, agent 0.9.1 — conception (courte)

## Intention
- Ranger la liste des serveurs dans un ordre choisi (production en haut…), commun à tous, tout en gardant le tri par colonne pour une recherche ponctuelle.
- Voir la version d'Apache (et sa mise à jour en attente) dans la liste, pas seulement sur la fiche.
- Ne plus perdre une semaine sur un agent qui ne joint plus le central : un serveur attendait 300 s sur l'IPv4 du central, filtrée par une règle de VLAN, et n'affichait que « Network is unreachable », l'erreur de la dernière adresse IPv6.

## Décidé avec l'utilisateur
- Ordre manuel par glisser-déposer **et** tri par colonne ; ordre **commun à tous**.
- Réordonner : admins seulement (comme les tags).
- Agent : connexion bornée par adresse, erreur qui liste chaque adresse, mode verbeux `-v`.

## Central
- `servers.sort_order` (entier non signé, défaut 0, index). Migration : numérotation 1..n par nom (l'ordre actuel). Un nouveau serveur prend `max + 1` (hook `creating`).
- Liste : `defaultSort('sort_order')`, `reorderable('sort_order')` visible pour les admins seulement. Tri par en-tête (temporaire, l'ordre enregistré ne change pas) sur : Nom, Slug, Adresse (`primary_ip`), Système, Apache, Mises à jour (`updates_count`), PHP (plus petite branche installée), Agent, Dernier envoi, État (`status`), Sites, Bases.
- Colonne « Apache » (masquable) : `apache_package_version`, sinon `apache_version`, sinon « — » ; orange si une ligne `apache2` est dans `server_updates` (et que son candidat n'est pas la version installée), rouge si elle est de sécurité ; infobulle « Mise à jour disponible : X (sécurité) ». Chargement groupé (pas de N+1).
- Migration + `_release/2026-12-12_001.sql` ; `CLAUDE.md`.

## Agent 0.9.1
- `transport` : résolution DNS puis connexion à chaque adresse avec `CONNECT_TIMEOUT = 15` s ; une fois connecté, le délai de la socket redevient celui de l'appel (300 s pour l'inventaire). Toutes les adresses en échec → `CentralUnreachable` (sous-classe d'`OSError`) au message « Central injoignable : 192.0.2.10:443 délai dépassé (15 s) ; [2001:db8::10]:443 réseau injoignable ». DNS en échec → « Central injoignable : résolution DNS de <hôte> impossible (<raison>) ». Vaut pour l'enrôlement aussi. La vérification du certificat et l'épinglage ne changent pas.
- `-v` / `--verbose` sur `run`, `collect` et `enroll` : lignes `[HH:MM:SS] …` sur la sortie d'erreur pour chaque collecteur et chaque section (durée, erreur éventuelle), la résolution DNS, chaque tentative de connexion, l'envoi (taille, statut HTTP, durée), et toute commande système de plus de 2 s. Sans `-v`, rien ne change (le timer systemd reste silencieux). Rien ne change dans ce qui est envoyé.
- `__version__ = "0.9.1"` ; `docs/install-agent.md`, page « Commandes », wiki.

## Non-objectifs
Ordre par utilisateur ; réordonnancement par les non-admins ; alerte e-mail des serveurs muets (le widget « Serveurs silencieux » existe déjà).
