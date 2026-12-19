# Images Docker obsolètes — conception

## Besoin

Voir, comme Portainer, si un conteneur tourne encore sur la dernière image de son tag (`latest`, `1.27`…),
ou si le registre en propose une plus récente.

## Source

Rien de neuf côté agent. La section horaire `docker` (agent ≥ 0.5) donne déjà, pour chaque conteneur,
`image_digest` (l'empreinte registre, `RepoDigests`, de l'image qu'il exécute) et, pour chaque image locale,
`repository`, `tag` et `digest`. Le central enregistre ces empreintes avec les conteneurs, puis demande
lui-même au registre l'empreinte actuelle de chaque tag.

## Données

- `docker_containers` : `image_reference` (normalisée comme Docker : `nginx` = `docker.io/library/nginx:latest`),
  `image_digest` (ce que le conteneur exécute), `image_pulled_digest` (l'image qui porte maintenant ce tag sur
  le serveur). Prises dans la section `docker` de l'envoi si elle est valide, sinon dans la dernière valide.
- `docker_image_checks` : une ligne par référence utilisée (`remote_digest`, `checked_at`, `error`).

## Vérification

`discover:check-docker-images`, planifiée toutes les heures ; un tag n'est redemandé qu'après
`DISCOVER_IMAGE_CHECK_HOURS` (6 par défaut, 0 = jamais). Requête `HEAD /v2/<dépôt>/manifests/<tag>` avec les
types OCI et Docker (index multi-architecture compris), jeton anonyme obtenu auprès du `realm` que le registre
annonce (HTTPS sur le port 443, sans identifiants dans l'adresse, et dont l'hôte ne résout que vers des
adresses publiques : jamais une adresse privée, de boucle locale ou link-local), sans suivre de redirection.
Les références sont comparées octet par octet (collation binaire sur MySQL) : les tags distinguent la casse. Une erreur garde la dernière empreinte connue et
s'affiche à côté. Les références qui ne servent plus sont supprimées.

Sécurité : les noms d'image viennent des agents. Seuls les registres publics de `DISCOVER_IMAGE_REGISTRIES`
sont interrogés (docker.io, ghcr.io, quay.io, lscr.io, registry.gitlab.com, gcr.io, mcr.microsoft.com,
public.ecr.aws, docker.elastic.co, codeberg.org) : un agent compromis ne peut pas faire appeler au central une
adresse interne. Un nom que Docker refuserait est écarté avant toute requête.

## Versions lisibles

Une empreinte ne dit rien à un humain. Pour l'image en cours, la version vient du libellé
`org.opencontainers.image.version` que l'agent envoie déjà, et la date de construction de la section `docker`
(`images[].created`). Pour l'image disponible, le central lit sa configuration sur le registre (index, manifeste
linux/amd64, configuration) : version et date. Docker Hub compte ces lectures comme des téléchargements, avec une
limite basse en anonyme : elles ne sont faites que pour un tag sur lequel un conteneur est en retard, et une seule
fois par nouvelle empreinte (`details_digest`), même en cas d'échec. Les redirections vers le CDN des blobs sont
suivies à la main (3 au plus), chacune vers une adresse publique en HTTPS, sans le jeton du registre.

## Affichage

- Onglet « Conteneurs Docker » : colonne « En cours » et colonne « Disponible », lues de la même façon : la
  version, sinon « Image du JJ/MM/AAAA », sinon le début de l'empreinte ; sous une version, « Image du … ».
  « Disponible » vaut « À jour » (vert) quand c'est la même image ; une image plus récente est en orange, sans
  autre mention ; « déjà téléchargée, conteneur à recréer » quand elle est sur le serveur mais que le conteneur
  tourne encore sur l'ancienne ; « Inconnue » avec la raison (en attente du prochain inventaire, registre non
  interrogé, image sans empreinte de registre, épinglée par empreinte, pas encore vérifiée). Le survol donne
  l'explication complète et la date de vérification.
- Fiche : sous la ligne Docker, « N conteneur(s) sur une image dépassée ».
- Liste des serveurs : filtre « Conteneurs Docker pas à jour ».

## Hors périmètre

Registres privés avec identifiants, API de lecture, inventaire Ansible.
