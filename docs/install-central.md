# Installer le central StackCard

Le central est une application Laravel 13 + Filament 5. Il reçoit les inventaires des agents
(`POST /api/v1/inventory`) et les affiche dans une interface d'administration (`/admin`).

Cette procédure vise un serveur Ubuntu 24.04 avec Apache, PHP-FPM et MySQL/MariaDB. Le central
peut être hébergé sur l'un des serveurs inventoriés (qui aura alors aussi son agent).

## 1. Prérequis

Les dépendances (Symfony 8) exigent **PHP ≥ 8.4.1** ; Ubuntu 24.04 ne fournit que la 8.3, d'où le
dépôt `ppa:ondrej/php`.

```bash
sudo add-apt-repository ppa:ondrej/php && sudo apt update
sudo apt install apache2 mariadb-server git unzip composer \
  php8.4-fpm php8.4-cli php8.4-mysql php8.4-xml php8.4-mbstring php8.4-curl \
  php8.4-zip php8.4-intl php8.4-bcmath php8.4-sqlite3
```

## 2. Base de données

```sql
CREATE DATABASE discover CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'discover_app'@'localhost' IDENTIFIED BY '<mot de passe fort>';
GRANT ALL PRIVILEGES ON discover.* TO 'discover_app'@'localhost';
```

## 3. Code et configuration

```bash
sudo git clone https://github.com/LarssenConsulting/StackCard.git /var/www/discover
sudo chown -R $USER /var/www/discover
cd /var/www/discover/central
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
```

Dans `.env` :

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://discover.example.lan   # l'URL exacte que les agents utiliseront
APP_LOCALE=fr

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=discover
DB_USERNAME=discover_app
DB_PASSWORD=<mot de passe fort>
```

`APP_URL` sert aussi à construire l'adresse du central et la commande `discover-agent enroll`
affichées avec chaque jeton d'enrôlement. Le script d'installation de l'agent est pris par défaut dans la
dernière release GitHub (`https://github.com/LarssenConsulting/StackCard/releases/latest/download/install.sh`) ;
pour un autre emplacement, ajoutez `DISCOVER_AGENT_INSTALL_URL=https://…/install.sh` (voir `install-agent.md`).

La liste des serveurs affiche la version de chaque agent, suivie de « (x.y.z disponible) » quand une
version plus récente est publiée. Le central lit pour cela `version.txt` à côté de `install.sh`
(résultat gardé en cache 6 h) ; `DISCOVER_AGENT_VERSION_URL=` (vide) désactive cette vérification,
par exemple si le central ne peut pas sortir sur Internet.

```bash
php artisan migrate --force
php artisan filament:optimize
php artisan optimize
```

## 4. Premier administrateur

Sans compte, la page `/admin/login` ne laisse entrer personne : créez-le maintenant, dans le
dossier `central/`, avec le même utilisateur que pour les commandes précédentes.

```bash
php artisan make:filament-user
```

La commande demande le nom, l'adresse e-mail et le mot de passe (8 caractères minimum). Évitez
les options `--password=…` : le mot de passe resterait dans l'historique du shell.

Puis :

1. ouvrez `https://<APP_URL>/admin` et connectez-vous avec cette adresse et ce mot de passe ;
2. Filament impose alors la configuration d'une **application d'authentification** (TOTP :
   Google Authenticator, 1Password, Bitwarden…) : scannez le QR code et saisissez le code à
   6 chiffres ;
3. **conservez les codes de secours** affichés ensuite : ils sont le seul moyen d'entrer si le
   téléphone est perdu.

Ce premier compte est administrateur. Les comptes suivants, `admin` ou `user`, se créent dans
**Réglages › Utilisateurs** ; chacun configure son application d'authentification à sa première
connexion. Un `user` consulte l'inventaire mais n'a accès ni aux réglages, ni aux autres comptes,
ni aux clients API, ni aux jetons d'enrôlement.

Le fuseau horaire et le format de date se règlent dans **Réglages › Général**. Ils ne changent que
l'affichage : la base et l'API restent en UTC, donc ne modifiez pas `timezone` dans
`config/app.php`.

Si un administrateur a perdu à la fois son application et ses codes de secours, retirez-lui son
second facteur ; il devra le reconfigurer à la connexion suivante :

```bash
php artisan tinker --execute "App\Models\User::where('email', 'admin@example.fr')->sole()
  ->forceFill(['app_authentication_secret' => null, 'app_authentication_recovery_codes' => null])->save();"
```

Enfin, donnez au serveur web les droits d'écriture :

```bash
sudo chown -R www-data:www-data storage bootstrap/cache
```

> **Hébergement Virtualmin** : le site tourne sous l'utilisateur du domaine (suexec), pas
> `www-data`. Lancez toutes les commandes `git`, `composer` et `php artisan` (y compris
> `make:filament-user`) en tant que cet utilisateur, jamais en root, par exemple
> `sudo -u <utilisateur> php artisan make:filament-user`, et remplacez `www-data` par lui dans le
> `chown`. Sinon des fichiers de `storage/` ou `bootstrap/cache/` appartiennent à root et
> l'application répond en erreur 500.

## 5. Apache (HTTPS obligatoire)

Les agents refusent toute URL qui n'est pas en `https://` et vérifient toujours le certificat.
Utilisez Let's Encrypt (central joignable publiquement) ou une autorité de certification interne
(les agents recevront alors `--ca-file`).

```apache
<VirtualHost *:443>
    ServerName discover.example.lan
    DocumentRoot /var/www/discover/central/public

    SSLEngine on
    SSLProtocol -all +TLSv1.2 +TLSv1.3
    SSLCertificateFile    /etc/ssl/discover/fullchain.pem
    SSLCertificateKeyFile /etc/ssl/discover/privkey.pem

    <Directory /var/www/discover/central/public>
        AllowOverride All
        Require all granted
    </Directory>
    <FilesMatch \.php$>
        SetHandler "proxy:unix:/run/php/php8.4-fpm.sock|fcgi://localhost"
    </FilesMatch>

    # L'API refuse aussi les inventaires de plus de 20 Mo.
    <Location /api/v1/inventory>
        LimitRequestBody 20971520
    </Location>

    # Optionnel : n'accepter l'API que depuis le réseau des serveurs.
    # <Location /api/>
    #     Require ip 10.0.0.0/24
    # </Location>
</VirtualHost>

<VirtualHost *:80>
    ServerName discover.example.lan
    Redirect permanent / https://discover.example.lan/
</VirtualHost>
```

```bash
sudo a2enmod ssl proxy_fcgi setenvif rewrite
sudo a2ensite discover && sudo systemctl reload apache2
```

Les envois de l'agent peuvent atteindre 20 Mo (sections détaillées). Dans le `php.ini` de PHP-FPM
(`/etc/php/8.4/fpm/php.ini`), réglez `post_max_size = 20M` au minimum et `memory_limit = 512M` au
minimum (environ 24 Mo de mémoire de pointe par Mo de corps de requête), puis rechargez PHP-FPM.
Un reverse proxy devant le central doit accepter lui aussi 20 Mo.

**Avant de mettre à jour un agent en 0.5** : déployez d'abord le central (`deploy.sh`), car un central
ancien accepterait l'envoi en ignorant `sections` sans le signaler. Vérifiez aussi la limite du
corps dans l'Apache de production (`LimitRequestBody 20971520` ci-dessus, et toute valeur plus basse
d'un autre `VirtualHost` ou `.htaccess`) : si elle reste à 5 Mo, un agent 0.5 reçoit une erreur 413 et
**tout l'inventaire est refusé**, pas seulement les sections détaillées.

**Sensibilité de la base.** Les sections détaillées (agent 0.5) rassemblent une cartographie fine
des serveurs : crontabs et règles sudoers masquées, `ExecStart` des unités, clés SSH autorisées
(empreintes), ports en écoute, paramètres PHP, paquets et versions. Le masquage réduit le risque sans
le supprimer. Traitez la base du central comme sensible : accès restreint, sauvegardes chiffrées,
administrateurs limités et authentification à deux facteurs (déjà imposée).

Si le central est derrière un reverse proxy (Traefik…), déclarez-le dans `.env`, sinon l'« IP source » de
chaque envoi sera celle du proxy et l'API de lecture (§8) refusera tout le monde :

```dotenv
DISCOVER_TRUSTED_PROXIES=10.0.20.5
```

Une ou plusieurs adresses ou plages séparées par des virgules : **uniquement celles du proxy**. `*` et les plages
trop larges sont ignorés. Puis `php artisan optimize`, car la configuration est en cache. Le proxy doit transmettre
`X-Forwarded-For` en y **ajoutant** l'adresse réelle, et ne doit pas croire cet en-tête venant d'Internet (dans
Traefik, ne pas activer `forwardedHeaders.insecure`). Le central ne doit pas être joignable sans passer par lui.

## 6. Tâches planifiées

La purge des snapshots (30 jours, le dernier de chaque serveur est toujours gardé) tourne chaque
nuit à 3 h, la vérification des images Docker toutes les heures, et la file d'attente (analyses IA) est
vidée chaque minute, via le planificateur Laravel (pas de démon `queue:work` à installer) :

```bash
echo '* * * * * www-data cd /var/www/discover/central && php artisan schedule:run >> /dev/null 2>&1' \
  | sudo tee /etc/cron.d/discover
```

### Images Docker obsolètes

Pour dire si un conteneur tourne sur la dernière image de son tag (comme Portainer), le central demande
aux registres publics l'empreinte actuelle de chaque tag utilisé (`HEAD /v2/<image>/manifests/<tag>`,
anonyme, sans compter dans la limite de téléchargements de Docker Hub). Il lui faut donc un accès HTTPS
sortant vers ces registres. Réglages du `.env` :

- `DISCOVER_IMAGE_CHECK_HOURS` (6 par défaut) : délai entre deux vérifications d'un même tag ; `0`
  coupe toute requête vers un registre.
- `DISCOVER_IMAGE_REGISTRIES` : registres que le central peut interroger, séparés par des virgules (par
  défaut docker.io, ghcr.io, quay.io, lscr.io, registry.gitlab.com, gcr.io, mcr.microsoft.com,
  public.ecr.aws, docker.elastic.co, codeberg.org). Les noms d'image viennent des agents : aucun autre
  hôte n'est jamais contacté, un registre privé reste « Inconnue ».

À la main : `php artisan discover:check-docker-images` (`--force` pour tout revérifier).

### Analyse IA de la configuration Apache

« Check configuration », sur l'onglet Apache d'un serveur (admins), envoie ses fichiers de configuration (agent
0.11, valeurs sensibles masquées sur le serveur) à un modèle Claude, qui rend constats et fichiers corrigés. Réglages
du `.env` :

- `DISCOVER_AI_DRIVER` : `off` (défaut, bouton grisé), `api` en production (API Anthropic, clé
  `ANTHROPIC_API_KEY`, créée dans la Console Anthropic et facturée à son organisation), ou `cli` sur un poste de
  développement ou un staging (`claude -p`, avec la connexion Claude Code de la machine : le compte qui exécute la
  file d'attente, `www-data` par exemple, doit s'être connecté avec `claude` ; plafond par analyse
  `DISCOVER_AI_MAX_BUDGET_USD`, 2 $ par défaut).
- `DISCOVER_AI_MODEL` (`claude-sonnet-5-5` par défaut, choisi par banc d'essai : voir
  `docs/superpowers/specs/2026-12-28-apache-config-review-design.md`) et `DISCOVER_AI_EFFORT` (`medium`).
- Une analyse prend une à deux minutes et coûte de l'ordre de 0,10 $ avec Sonnet 5.5 pour un serveur de quelques
  vhosts ; le coût de chacune est affiché. Elle tourne dans la file d'attente `database` : la tâche planifiée
  ci-dessus suffit. `DB_QUEUE_RETRY_AFTER` doit rester au-dessus de 840 s (900 par défaut).

La configuration quitte le central vers Anthropic : ne l'activez que si c'est acceptable pour vos serveurs.

## 7. Épinglage de clé (optionnel)

Pour que les agents n'acceptent que la clé publique de ce central, calculez son empreinte :

```bash
openssl x509 -in /etc/ssl/discover/fullchain.pem -pubkey -noout \
  | openssl pkey -pubin -outform der | openssl dgst -sha256 -binary | base64
```

et passez-la aux agents avec `--pin-sha256`. Attention : un renouvellement de certificat avec une
**nouvelle clé** bloquera les agents épinglés jusqu'à leur réenrôlement (certbot réutilise la clé
avec `--reuse-key`).

## 8. API de lecture (optionnel)

Une application externe, par exemple un site qui évalue l'exposition des serveurs à une CVE, peut lire
l'inventaire. Rien n'est ouvert tant qu'aucun client n'est créé.

**Mise en place.** Dans l'admin, **Clients API > Nouveau** : un nom et l'IP sortante du serveur qui
appellera l'API (une plage au plus large en `/24` en IPv4, `/48` en IPv6). Puis **Générer le jeton** : il
n'est affiché qu'une fois et reste valable 365 jours. Le régénérer ou supprimer le client coupe
immédiatement l'ancien jeton.

```bash
curl -H 'Authorization: Bearer <jeton>' https://<central>/api/v1/servers
```

| Route | Contenu |
|---|---|
| `GET /api/v1/servers` | Les serveurs : identité, versions, `last_seen_at`, `stale` (muet depuis plus de 3 h) |
| `GET /api/v1/servers/{id}` | Un serveur : IP, sites, applications Node, conteneurs, UFW, bases, comptes MySQL, état de chaque section sans son contenu |
| `GET /api/v1/servers/{id}/sections/{nom}` | Dernier état d'une section, avec `data` (schémas : `docs/superpowers/specs/2026-10-14-discover-design.md` §4.7) |

**Fichiers à importer** (`docs/api/`) : `stackcard-read-api.openapi.yaml`, la spécification Swagger à transmettre au
site consommateur, et `stackcard-read-api.postman_collection.json`, pour tester. Dans Postman, renseignez les
variables de collection `baseUrl` et `token`, et lancez la collection depuis une adresse autorisée.

**Lire les réponses.** `null` veut dire « non lu », jamais « non exposé » : regardez `error`, `source_errors`,
`collected_at` et `stale` avant de conclure. Pour une CVE, comparez la version complète du paquet
(`3.0.13-0ubuntu3.5`) à l'avis de sécurité Ubuntu : Ubuntu corrige des failles sans changer la version amont.

**Sécurité.**
- Appelez l'API **depuis le serveur du site**, jamais depuis le navigateur : le jeton et l'IP seraient ceux du visiteur.
- Ces données sont la carte de vos serveurs (versions, comptes, ports, chemins), et leur masquage reste au mieux de ses moyens. Traitez le jeton comme un mot de passe d'administration.
- Le contrôle porte sur l'adresse de la connexion. **Derrière un reverse proxy ou un CDN**, tout client paraît venir du proxy : déclarez ce proxy dans `DISCOVER_TRUSTED_PROXIES` (§5). N'autorisez jamais l'adresse du proxy dans un client API : tout ce qui passe par lui franchirait le filtre.
- Un refus écrit un `warning` dans `storage/logs/laravel.log` et chaque lecture un `info`, si `LOG_LEVEL` les laisse passer.
- Défense supplémentaire, facultative, dans le VirtualHost :

```apache
<Location /api/v1/servers>
    Require ip 203.0.113.10
</Location>
```

Les jetons des agents n'ont pas ce droit : un serveur compromis ne peut pas lire le reste de la flotte.

## Mise à jour

```bash
sudo -u <propriétaire du dépôt> /var/www/discover/central/deploy.sh
```

Le script fait `git pull`, lance `composer install` seulement si `composer.lock` a changé, applique
les migrations (« Nothing to migrate » s'il n'y en a pas) et reconstruit les caches avec
`php artisan optimize` (qui inclut `filament:optimize`). Lancez-le en tant que propriétaire des
fichiers, **jamais en root** : des caches appartenant à root provoquent une erreur 500 (le script
refuse de tourner en root).
