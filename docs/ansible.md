# Inventaire Ansible (Semaphore UI)

StackCard est la **source de vérité** des serveurs : dans Ansible, le nom d'un hôte est le **slug StackCard**
du serveur. Le slug est figé au premier inventaire reçu et ne change plus ensuite : renommer le serveur
(son `name`) ne touche jamais le nom d'hôte Ansible. Avant de brancher Semaphore sur l'inventaire, cliquez sur
« Figer les slugs » (liste des serveurs, réservé aux administrateurs) pour verrouiller ceux qui ne le sont pas encore.

Le central expose un inventaire dynamique, `GET /api/v1/inventory/ansible`, et le script
`docs/ansible/stackcard_inventory.py` (bibliothèque standard Python ≥ 3.10, sans pip) le transmet à Ansible.

## Ce que contient l'inventaire

- Les serveurs **actifs** qui ont une adresse sûre : celle saisie à la main (« adresse de connexion »), sinon
  l'IP principale remontée par l'agent **tant qu'elle est l'IP validée**. Les serveurs en attente, révoqués ou
  sans adresse sont absents.
- Un admin peut **exclure** un serveur de l'inventaire (fiche du serveur > Modifier > « Exclure de l'inventaire
  Ansible ») : par exemple un bastion joignable seulement par VPN, qui ne doit pas porter la clé de Semaphore.
  Il reste visible partout ailleurs dans StackCard et dans l'API.
- L'IP validée est fixée au premier inventaire. Si l'agent signale ensuite une autre IP, le serveur **sort de
  l'inventaire** jusqu'à ce qu'un admin clique « Valider la nouvelle IP » (liste ou fiche du serveur, adresse
  en orange). Un serveur compromis ne peut donc pas diriger Semaphore, et ses identifiants SSH, vers une autre
  machine.
- Variables d'hôte : `ansible_host`, `ansible_port` (seulement si un port est défini), `stackcard_id`,
  `stackcard_name`, `stackcard_hostname`, `stackcard_fqdn`, `stackcard_os`, `stackcard_stale`,
  `stackcard_last_seen_at` (ISO 8601, UTC), `stackcard_updates_state` (`ok`, `stale` ou `unknown`),
  `stackcard_updates_pending`, `stackcard_security_updates_pending` (nombres de mises à jour APT en attente),
  `stackcard_phased_updates` (mises à jour en diffusion progressive d'Ubuntu, qu'APT retient pour l'instant : pas en
  attente, donc ni dans `stackcard_updates_pending` ni dans le groupe `updates_pending` ; agent 0.9) et
  `stackcard_reboot_required` (booléen, issu de la section `kernel`, indépendant de l'état des mises à jour). Les
  compteurs valent `null` quand l'état est `unknown` ; `stackcard_reboot_required` vaut `null` seulement si
  l'agent ne l'a jamais communiqué. `stackcard_ssh_version` (ex. `9.6p1`), `stackcard_ssh_pq_kex` et
  `stackcard_ssh_rsa` (booléens) viennent de la dernière section `ssh` valide (agent 0.8) et valent `null` sinon.
  `stackcard_php_versions` (branches de PHP installées, ex. `['8.1', '8.3']`, vide si aucune ou paquets jamais lus) et
  `stackcard_php_eol` (booléen : une branche n'est plus corrigée) viennent des sections `packages`, `php` et
  `apt_sources` (agent 0.5). `stackcard_tags` liste les identifiants des tags posés sur le serveur (triés).
- Groupes, émis seulement s'ils ne sont pas vides : `ubuntu_22_04`, `ubuntu_24_04`, `ubuntu_26_04` (selon l'OS),
  `apache`, `mysql`, `docker` (service détecté) et `stale` (serveur muet depuis plus de 3 h : ses données et son
  adresse peuvent être périmées). Le groupe `all` liste tous les hôtes et ces groupes.
- Groupes de mises à jour APT, émis seulement s'ils ne sont pas vides : `updates_pending` (au moins une mise à
  jour en attente), `security_updates` (au moins une mise à jour de sécurité) et `reboot_required` (redémarrage
  requis ; ce groupe ne dépend pas de l'état des mises à jour : un agent plus ancien l'alimente aussi). Ils reposent sur les **dernières données connues**, que l'état soit `ok` ou `stale` (cache APT de plus
  de 24 h ou dernier envoi en erreur) : mieux vaut viser un serveur de trop qu'en oublier un. Un serveur `unknown`
  (agent antérieur à la 0.6, aucune donnée valide reçue) n'est dans ni `updates_pending` ni `security_updates`.
- Groupes SSH (agent 0.8), émis seulement s'ils ne sont pas vides : `ssh_without_pq_kex` (sshd ne propose aucun
  échange de clés hybride post-quantique : `mlkem768x25519-sha256`, `mlkem768nistp256-sha256`, `sntrup761x25519-sha512`, ou toute variante `mlkem*` / `sntrup*`) et `ssh_rsa` (clé
  hôte RSA chargée ou clés utilisateur RSA acceptées par `PubkeyAcceptedAlgorithms`). Un serveur dont la section
  `ssh` n'a jamais été reçue n'est dans aucun des deux.
- Groupes PHP, émis seulement s'ils ne sont pas vides : `php_8_1`, `php_8_3`… (branche installée) et `php_eol` (au
  moins une branche plus corrigée : un paquet des dépôts Ubuntu suit la fin de sa version d'Ubuntu, ou de l'ESM avec
  Ubuntu Pro ; tout autre paquet suit php.net ; dates dans `central/config/php_support.php`).
- Groupes de tags, émis seulement s'ils ne sont pas vides : `tag_<identifiant>` pour chaque tag (voir « Tags »
  ci-dessous). Le préfixe `tag_` évite toute collision avec les groupes calculés.

## Tags : cibler des serveurs choisis à la main

Un admin crée les tags dans « Réglages » → « Tags » (libellé, identifiant, couleur), puis les pose sur les
serveurs : champ « Tags » de la fiche, ou actions groupées « Ajouter des tags » / « Retirer des tags » dans la
liste des serveurs. Chaque tag devient le groupe `tag_<identifiant>` de l'inventaire.

L'identifiant (lettres minuscules, chiffres et `_`) est proposé depuis le libellé et **figé après la création** :
on peut renommer le libellé sans casser les playbooks. Supprimer un tag fait disparaître son groupe. Seuls les
admins créent, modifient, suppriment et posent des tags ; les autres comptes les voient et filtrent dessus.

```yaml
# Ne viser que les serveurs tagués « Production » (identifiant prod)
- hosts: tag_prod
  tasks:
    - ansible.builtin.ping:
```

Dans Semaphore, le champ « Limit » d'un modèle de tâche accepte aussi `tag_prod` ou `tag_prod:&security_updates`
(serveurs à la fois tagués `prod` et en attente de correctifs de sécurité).

## Mises à jour APT : cibler les serveurs et régler l'agent

Depuis l'agent 0.6, chaque serveur remonte ses mises à jour APT en attente (voir `install-agent.md`,
« Mises à jour APT »). StackCard n'applique rien : c'est Ansible qui le fait, en ciblant les groupes ci-dessus.

```yaml
# Mettre à jour les serveurs qui ont des correctifs de sécurité (upgrade: dist applique toutes les mises à jour)
- hosts: security_updates
  become: true
  tasks:
    - name: Mettre à jour les paquets
      ansible.builtin.apt:
        upgrade: dist
        update_cache: true
        # L'agent peut rafraîchir le cache pendant 120 s au plus : attendre le verrou plutôt qu'échouer.
        update_cache_retries: 13
        update_cache_retry_max_delay: 10
        lock_timeout: 120
```

L'agent rafraîchit lui-même le cache APT (`apt-get update`), seulement quand le cache **et** sa dernière
tentative datent de plus de `apt_refresh_hours` heures. Ce réglage local est dans `/etc/discover-agent/agent.conf`,
section `[collect]` : défaut **6**, minimum **1** (une valeur absente, non entière ou inférieure à 1 vaut 6). Il est
relu à chaque passage, sans redémarrage. Ce n'est pas un ordre du central : par exemple, pendant une crise, passez
à 1 puis revenez à 6.

```yaml
- hosts: all
  become: true
  tasks:
    - name: Rafraîchir le cache APT toutes les heures
      community.general.ini_file:
        path: /etc/discover-agent/agent.conf
        section: collect
        option: apt_refresh_hours
        value: "1"
        mode: "0600"
```

## 1. Créer le client API

Dans l'administration (réservée aux admins) : **Réglages > Clients API**, créer un client avec l'adresse IP
**de Semaphore** dans la liste des adresses autorisées (une liste vide refuse tout le monde), puis copier le
jeton affiché une seule fois. Il porte la capacité `inventory:read`.

Si Semaphore passe par un reverse proxy, celui-ci doit figurer dans `DISCOVER_TRUSTED_PROXIES` du central,
sinon l'adresse vue est celle du proxy.

## Garder la vérification des clés d'hôte

Ne désactivez pas la vérification des clés SSH (`ANSIBLE_HOST_KEY_CHECKING=False`, `host_key_checking = False`) :
c'est la seconde barrière si une adresse pointe vers la mauvaise machine. Enregistrez les clés d'hôte de vos
serveurs dans le `known_hosts` de Semaphore (par exemple `ssh-keyscan <adresse> >> ~/.ssh/known_hosts` après
vérification de l'empreinte).

Les variables `stackcard_hostname`, `stackcard_fqdn` et `stackcard_os` viennent de l'agent : une valeur qui
contient `{{`, `{%` ou `{#` est envoyée vide, pour qu'Ansible ne l'interprète jamais comme un modèle Jinja.

## 2. Déclarer l'environnement dans Semaphore

Dans **Environment**, section *Environment variables* :

```json
{
  "STACKCARD_URL": "https://stackcard.example.com",
  "STACKCARD_TOKEN": "<jeton>"
}
```

Mettre `STACKCARD_TOKEN` dans les *secrets* de l'environnement. `STACKCARD_URL` est la base du central et doit
être en **HTTPS** (le script refuse le reste ; le certificat est toujours vérifié). Pour une autorité de
certification interne, ajouter `STACKCARD_CA_FILE` (chemin d'un fichier PEM lisible par Semaphore).

## 3. Déposer le script et choisir l'inventaire

1. Copier `stackcard_inventory.py` à la racine du dépôt de playbooks, exécutable (`chmod +x`).
2. Dans Semaphore, **Inventory** : type **File**, chemin `stackcard_inventory.py`, dépôt de playbooks.
3. Associer cet inventaire et l'environnement du point 2 aux modèles de tâches.

## Essai en ligne de commande

```bash
export STACKCARD_URL=https://stackcard.example.com
export STACKCARD_TOKEN='<jeton>'   # apostrophes obligatoires : le jeton contient un « | »
# ou, sans le laisser dans l'historique : read -rs STACKCARD_TOKEN && export STACKCARD_TOKEN

./stackcard_inventory.py --list                       # le JSON de l'API
ansible -i stackcard_inventory.py ubuntu_22_04 -m ping
ansible -i stackcard_inventory.py all --limit web01 -m setup
```

`--host <slug>` affiche `{}` : les variables de tous les hôtes sont déjà dans `_meta` de `--list`.
En cas de variable manquante, d'URL non HTTPS ou de réponse autre que 200, le script écrit un message sur
stderr et sort avec le code 1.

## Tests du script

```bash
cd docs/ansible && python3 -m unittest
```
