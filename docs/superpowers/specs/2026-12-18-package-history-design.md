# Historique des paquets — conception

## Besoin

Savoir quand quel paquet a été mis à jour sur quel serveur ; le voir depuis la fiche et la liste des serveurs dans une
fenêtre ; l'exporter en choisissant les serveurs et les informations.

## Source

Rien de neuf côté agent. La section horaire `packages` (agent ≥ 0.5) donne la liste dpkg (`ii`/`hi`) avec la version et
la date d'installation (`installed_at`, mtime du `.list` dpkg). `server_sections` en garde un nouvel état à chaque
changement, mais seulement 90 jours (30 jusqu'au 28/12/2026 ; `discover:prune-snapshots`) et sans différence calculée.

## Données

Table `package_changes` (modèle `PackageChange`), une ligne par paquet et architecture qui change :

- `change` : `installed`, `upgraded`, `downgraded`, `removed` (ordre des versions : algorithme de dpkg, `DebianVersion`).
- `from_version`, `to_version` (null pour une installation / une suppression).
- `security` : pour une mise à jour vers la version candidate du dernier rapport `apt_updates` valide reçu avant,
  son drapeau `security` ; sinon null (inconnu).
- `installed_at` : date dpkg ; `detected_at` : date à laquelle le central a reçu le nouvel état (au plus une heure après).
- `server_section_id` : l'état `packages` d'où vient la ligne (mis à null quand il est purgé), sert à ne pas rejouer.

Calcul à la réception (`RecordPackageChanges`, appelé par `IngestSnapshot::storeSections` quand un nouvel état valide de
`packages` est stocké) contre l'état valide précédent ; le premier état d'un serveur sert de base, rien n'est noté. Une
section en erreur ne crée rien ; l'état suivant est comparé au dernier valide. Noms, architectures et versions qui ne
ressemblent pas à ceux de dpkg sont écartés (texte venu d'un agent).

Conservé sans limite (quelques lignes par serveur et par semaine). `discover:backfill-package-changes` reconstruit
l'historique depuis les états encore conservés, sans doublon : à lancer une fois après le déploiement.

## Interface

- Action « Historique » (`PackageHistoryAction`) : en tête de fiche et en icône sur chaque ligne de la liste ; fenêtre
  avec un tableau Filament (`App\Livewire\PackageHistoryTable`) : date, paquet et architecture, type, avant, après,
  sécurité ; recherche par paquet, filtres type et sécurité, du plus récent au plus ancien.
- Historique d'un élément : icône d'horloge à droite des lignes Noyau, Apache, MySQL / MariaDB, Docker, OpenSSH, PHP et
  Pare-feu de la fiche, et clic sur les colonnes Apache, PHP et OpenSSH de la liste ; même fenêtre, limitée aux paquets
  de l'élément (`PackageHistory::COMPONENTS`, motifs sur le nom : `apache2`, `apache2-*`, `php-*`, `php*.*`…).
- Page « Export historique » (`Pages\PackageHistoryExport`, tous les rôles, comme les autres vues en lecture) : serveurs,
  tags, période (dates dans le fuseau d'affichage), éléments, types, nom de paquet contenu, sécurité seule, colonnes (serveur, slug,
  adresse, dates, paquet, architecture, type, versions, sécurité). CSV UTF-8 avec BOM, séparateur `;` ; une cellule qui
  commence par `=`, `+`, `-` ou `@` est préfixée d'une apostrophe (pas de formule dans un tableur).

## Hors périmètre

API de lecture et inventaire Ansible (à ajouter si un outil externe en a besoin), export XLSX.
