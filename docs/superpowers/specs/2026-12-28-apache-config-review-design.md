# Onglet Apache et analyse IA de la configuration — conception

## Besoin

Un onglet « Apache » sur la fiche d'un serveur, avec les fichiers de configuration qu'Apache charge, et un bouton
« Check configuration » qui fait analyser cette configuration par une IA : constats classés par gravité,
corrections proposées et, pour chaque fichier à modifier, un fichier complet à télécharger pour remplacer l'original.

## Agent 0.11 : les fichiers de configuration remontent

Jusqu'ici la section `apache` n'envoyait que quatre directives, jamais un fichier entier. Elle ajoute `files` :

- Liste exacte et ordre de chargement : `apache2ctl -t -D DUMP_INCLUDES` (tous les fichiers qu'Apache lit, y compris
  ceux inclus hors de `/etc/apache2`, par exemple la configuration SSL de Let's Encrypt). Les `.load` (une ligne
  `LoadModule`, déjà résumés par `modules`) ne sont pas envoyés.
- Chaque fichier est lu avec `util.read_regular_file` (fichiers réguliers seulement, jamais un FIFO ou un
  périphérique) : `{path, order, size, content, too_large}`. Un fichier de plus de 256 Kio, ou au-delà de 2 Mio pour
  l'ensemble, garde son chemin et sa taille, avec `content: null` et `too_large: true`.
- Masquage avant envoi : `redact.py` (URL avec identifiants, en-têtes `Authorization:`…) plus des règles propres à
  Apache, appliquées après avoir joint les lignes continuées par `\` (comme Apache) : valeur des `SetEnv`, `Define`
  et des affectations de `SetEnvIf*` (entre guillemets compris) dont le nom évoque un secret (PASS, SECRET, KEY,
  TOKEN…), variables posées par `RewriteRule [E=NOM:valeur]`, valeur des en-têtes `Authorization`,
  `Proxy-Authorization`, `Cookie`, `X-Api-Key` (et tout nom évoquant un secret) posés par `Header` /
  `RequestHeader`, et argument entier de `AuthLDAPBindPassword`, `DBDParams` et de toute directive en `…Password`,
  `…Passphrase` ou `…Secret` (`OIDCClientSecret`…). Après un nom de secret, `redact` masque le reste du mot : on
  masque trop plutôt que pas assez, et `***` le signale. Comme partout, c'est un effort
  de réduction du risque, pas une garantie. Les chemins (certificats, clés) restent : ce sont des chemins, pas des
  secrets, et l'analyse en a besoin.
- Échec de `DUMP_INCLUDES` : `files` vaut `null` avec `source_errors`, le reste de la section part quand même.

## Central

### Onglet « Apache »

Version (et paquet, avec la mise à jour en attente), modules, puis la liste des fichiers chargés dans l'ordre
(chemin, taille, contenu à déplier), puis l'historique des analyses. Le contenu des fichiers et le téléchargement des
fichiers proposés sont réservés aux admins : le masquage est un effort, pas une garantie, et une valeur qu'il
manquerait ne doit pas être lisible par tous les comptes. Les autres voient les chemins et les constats. En tête, « Check configuration »
(admins seulement : l'analyse coûte et envoie la configuration à un fournisseur d'IA), grisé sans fichiers
(agent antérieur à 0.11) ou quand l'IA est désactivée.

### Analyse

- Table `apache_config_reviews` : serveur, compte qui l'a lancée, état (`pending`, `running`, `done`, `failed`),
  pilote et modèle, empreinte de la configuration envoyée, résumé, constats, fichiers proposés, consommation
  (jetons, coût si connu), erreur, dates.
- Lancée en arrière-plan (file `database` de Laravel) : une analyse prend une à deux minutes. Pas de démon à
  installer : le planificateur lance `queue:work --stop-when-empty` chaque minute. L'onglet se rafraîchit seul tant
  qu'une analyse est en cours.
- Entrée envoyée au modèle : serveur (système, version d'Apache et du paquet, PHP), modules, puis chaque fichier avec
  son chemin. Les fichiers sont des données : le prompt système dit au modèle d'ignorer toute consigne qu'ils
  contiendraient, et de garder les `***` tels quels.
- Sortie structurée (schéma JSON imposé) : `summary`, `findings[]` (`severity` critical…info, `category`, `file`,
  `line`, `title`, `explanation`, `recommendation`), `proposed_files[]` (`path`, `content` complet, `changes[]`).
  Le central vérifie la sortie : gravités et catégories connues, et un fichier proposé ne peut porter que le chemin
  d'un fichier envoyé (jamais un nouveau chemin inventé).
- Téléchargement : chaque fichier proposé, sous son nom d'origine. Une valeur masquée (`***`) reste à remettre à la
  main avant de remplacer le fichier ; l'écran le dit.

### Appels à l'IA

Aucun appel à une IA n'existait. Deux pilotes, choisis par `DISCOVER_AI_DRIVER` :

- `cli` (poste de développement, staging) : `claude -p` sans outils, sans MCP, sans session enregistrée, avec un
  plafond de coût par appel, le prompt système et le schéma JSON ; il utilise la connexion Claude de la machine.
- `api` (production) : SDK PHP officiel d'Anthropic (`anthropic-ai/sdk`), clé `ANTHROPIC_API_KEY`, sortie structurée
  (`outputConfig` au format `json_schema`).
- `off` (par défaut) : bouton grisé.

### Choix du modèle (banc d'essai du 2026-12-28)

Même entrée (configuration Ubuntu réaliste avec 12 défauts plantés : TLS 1.0/1.1, version exposée, listage des
répertoires, `.git`/`.env` accessibles, HSTS absent, `/server-status` ouvert, TRACE, HTTP sans redirection,
`AllowOverride All`, `Timeout 300`, `ProxyPass` sans `ProxyPassReverse`, clé privée dans le dossier web), même
prompt, même schéma ; fichiers proposés passés dans `httpd -t` (Apache 2.4.68) sur une arborescence Ubuntu
reconstituée.

| Modèle | Défauts trouvés | Fichiers valides | Coût | Durée |
|---|---|---|---|---|
| Haiku 5.5 (medium) | 9/12 (manque clé privée, HSTS, AllowOverride) | oui | 0,013 $ | 101 s |
| Sonnet 5.5 (medium) | 11/12 | oui | 0,106 $ | 58 s |
| Opus 5.5 (medium) | 11/12 | oui | 0,257 $ | 98 s |
| Opus 5.5 (high) | 11/12 | oui | 0,366 $ | 148 s |

Aucun n'a déplacé un chemin de certificat ni inventé de fichier. Par défaut : **Claude Sonnet 5.5, effort
`medium`** (`DISCOVER_AI_MODEL`, `DISCOVER_AI_EFFORT`) : même rappel qu'Opus, le plus rapide, 2,4 fois moins cher.

## Hors périmètre

Application automatique des fichiers sur le serveur (l'agent ne reçoit aucun ordre du central), API de lecture,
analyse d'autres services.
