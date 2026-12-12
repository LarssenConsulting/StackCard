# Ordre des serveurs, colonne Apache, agent 0.9.1 — plan

> Exécuté avec superpowers:executing-plans. Spec : `docs/superpowers/specs/2026-12-12-server-order-apache-column-agent-0.9.1-design.md`.

## Contraintes
- Agent : bibliothèque standard seulement, Python ≥ 3.10, tests `python3 -m unittest` depuis `agent/`, jamais le vrai système.
- Central : `./vendor/bin/pest < /dev/null` ; pas de commit sans demande ; « commit & push » pousse aussi `agent-v0.9.1`.

## Review Focus
- Toutes les adresses en échec → un message qui les liste toutes, sans attendre 300 s chacune (tâche 1).
- Échec DNS → message clair, pas une trace Python (tâche 1).
- `-v` absent → aucune sortie supplémentaire (tâche 2).
- Un non-admin ne peut pas réordonner (tâche 3).
- Tri par en-tête puis retour : l'ordre manuel n'est pas modifié (tâche 3).

### Tâche 1 — agent : connexion bornée et erreur détaillée
`transport.py` : `CONNECT_TIMEOUT = 15`, `class CentralUnreachable(OSError)`, `def connect_any(host, port, timeout, resolver=socket.getaddrinfo, connector=socket.create_connection) -> socket` (essaie chaque adresse, `CONNECT_TIMEOUT` chacune, remet `timeout` sur la socket obtenue) ; `post_json` l'utilise via `connection._create_connection`. `cli._describe` affiche le message seul pour `CentralUnreachable`.
Tests (`tests/test_transport.py`) : `test_tries_every_address_with_the_connect_timeout`, `test_lists_every_failed_address`, `test_dns_failure_is_reported`, `test_connected_socket_gets_the_call_timeout` ; CLI : le message apparaît tel quel.

### Tâche 2 — agent : `-v`
`trace.py` : `enabled = False`, `emit(msg)`, `step(label)` (gestionnaire de contexte : durée, erreur). Branché dans `snapshot.build_snapshot` (collecteurs), `sections.core.run_all` (sections), `transport` (DNS, connexions, envoi), `util._execute` (commandes > 2 s). Option `-v/--verbose` sur `run`, `collect`, `enroll`. Version 0.9.1, docs, page « Commandes », wiki.
Tests : `test_verbose_off_prints_nothing`, `test_verbose_reports_each_collector_and_section`, `test_parser_accepts_verbose`.

### Tâche 3 — central : ordre manuel et tri
Migration `2026_12_12_000000_add_sort_order_to_servers.php` (+ remplissage par nom), `Server` `creating` → `max + 1`, `ServersTable` (`defaultSort`, `reorderable` admins, colonnes triables), `_release/2026-12-12_001.sql`.
Tests (`tests/Feature/Filament/ServerOrderTest.php`) : numérotation initiale par nom, nouveau serveur en fin, réordonnancement admin enregistré, caché pour un `user`, tri par colonne sans écrire `sort_order`.

### Tâche 4 — central : colonne Apache
`ServersTable` : colonne `apache` (état, couleur, infobulle, tri), chargement groupé des lignes `apache2`.
Tests (`tests/Feature/ApachePackageVersionTest.php`) : valeur affichée, orange/rouge, pas d'alerte si déjà installé.
