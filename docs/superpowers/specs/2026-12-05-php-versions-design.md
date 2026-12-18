# Versions PHP installées et fin de support

## Pourquoi

Repérer les serveurs qui font tourner une version de PHP qui n'est plus corrigée, la voir sur la fiche du serveur, et
fournir au site de suivi des CVE, par l'API de lecture, de quoi rapprocher une CVE d'une installation PHP sans faux
positif (Ubuntu corrige sans changer la version amont : `8.3.6-0ubuntu0.24.04.3` peut contenir le correctif d'une CVE
annoncée pour 8.3.8, d'où la version du paquet et sa provenance à côté de la version PHP).

## Ce qui est construit

Tout est côté central : l'agent ≥ 0.5 envoie déjà ce qu'il faut. Aucune nouvelle version de l'agent.

- **Sources** (dernières sections valides de chaque nom) :
  - `packages` : ce qui est installé. Une branche `X.Y` est installée si l'un de ces paquets l'est : `phpX.Y-common`,
    `phpX.Y-cli`, `phpX.Y-fpm`, `phpX.Y-cgi`, `phpX.Y-phpdbg`, `libapache2-mod-phpX.Y`, `libphpX.Y-embed`. Chaque
    paquet de SAPI donne un type : `cli`, `fpm`, `cgi`, `phpdbg`, `apache2`, `embed`.
  - `php` : `active` des SAPI `cli`, `fpm`, `apache2` et la version exacte (`php -i` du CLI, sinon du FPM). Les autres
    types restent à `active = null` (non déterminé).
  - `apt_sources` : provenance du paquet (`origins` des paquets `php*`) et Ubuntu Pro (`pro.services`, `esm-infra`).
  - `server.os` : version d'Ubuntu (`Ubuntu 24.04.1 LTS` → `24.04`).
- **Provenance** (`origin`) : `ubuntu` (URI `*.ubuntu.com`, ou à défaut version contenant `ubuntu` sans
  `deb.sury.org`), `ppa` (`ppa.launchpad*.net`, `*.sury.org`, ou version `deb.sury.org`), `other` (autre dépôt),
  `unknown`.
- **Fin de support** (`supported_until`) :
  - paquet Ubuntu → fin du support standard de la version d'Ubuntu, ou fin de l'ESM si `esm-infra` est activé
    (`support_basis` = `ubuntu` ou `ubuntu_esm`) ;
  - sinon → fin des correctifs de sécurité annoncée par php.net pour la branche (`support_basis` = `php`).
  - Dates dans `config/php_support.php` (mises à jour avec le code ; une branche ou une version d'Ubuntu absente donne
    `null`, statut `unknown`). Prises en compte au prochain inventaire de chaque serveur.
- **Statut**, calculé à la lecture (le temps passe) : `eol` (date passée), `ending` (moins de 6 mois),
  `supported`, `unknown`.
- **Stockage** : table `server_php_versions`, une ligne par branche et par serveur, remplacée à chaque inventaire qui
  contient `packages`, `php` ou `apt_sources`. Sans section `packages` valide reçue : aucune ligne (inconnu).

## Écrans

- Liste des serveurs : colonne « PHP » (un badge par branche avec la version complète du paquet, couleur du statut ou de la mise à jour en attente), filtres « PHP obsolète » et
  « PHP : fin de support < 6 mois ».
- Fiche : « PHP » dans le bloc « Système », onglet « PHP » (branche, version exacte, version du paquet, types et état,
  provenance, fin de support et sa base).

## API de lecture et Ansible

- `GET /api/v1/servers/{server}/php` et `GET /api/v1/php?status=&branch=` (vue flotte) ; `php_versions` dans
  `GET /api/v1/servers/{server}`. Champs listés un par un.
- Ansible : groupes `php_eol` et `php_X_Y`, hostvar `stackcard_php_versions` (branches, chiffres et points seulement).

## Hors champ

- Retard de version de correctif (8.3.6 contre la dernière 8.3.x) : demanderait une source externe ; l'onglet
  « Mises à jour » couvre les paquets en attente.
- PHP compilé à la main ou hors paquets dpkg.
