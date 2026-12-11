# Version complète d'Apache — plan d'implémentation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans. Steps use checkbox (`- [ ]`) syntax.

**Goal:** stocker et afficher la version du paquet `apache2` (`2.4.58-1ubuntu8.5`) et la mise à jour Apache en attente.

**Architecture:** colonne `servers.apache_package_version` remplie par `IngestSnapshot::storeApachePackage` depuis la section `packages`, lue par la fiche (`ServerInfolist`) et l'API (`ServerReadController::summary`).

**Tech Stack:** Laravel 13, Filament 5, Pest.

**Spec:** `docs/superpowers/specs/2026-12-11-apache-package-version-design.md`

## Global Constraints
- Version acceptée : `^[0-9A-Za-z.+~:-]{1,255}$`, sinon `null`. Paquet `apache2`, `status` = `ii`.
- Pas de commit sans demande. Tests : `./vendor/bin/pest < /dev/null` depuis `central/`.

## Review Focus
- Section `packages` en erreur → valeur gardée (tâche 1).
- `skipped_not_due` ou section absente → valeur gardée (tâche 1).
- `apache2` en état `rc` (désinstallé, config restante) → `null` (tâche 1).
- Version avec caractères inattendus (`{{`) → `null` (tâche 1).
- Serveur sans `apache_package_version` mais avec `apache_version` → la fiche montre `2.4.58` seul (tâche 2).

---

### Task 1 : colonne et ingestion
**Files:** Create `central/database/migrations/2026_12_11_000000_add_apache_package_version_to_servers.php`, `_release/2026-12-11_001.sql`, test `central/tests/Feature/ApachePackageVersionTest.php`. Modify `central/app/Actions/IngestSnapshot.php`, `central/app/Http/Controllers/Api/ServerReadController.php`, `docs/api/stackcard-read-api.openapi.yaml`, `CLAUDE.md`.
**Produces:** `servers.apache_package_version` (string 255, nullable, après `apache_version`) ; API `apache_package_version`.

- [ ] Tests : `stores the apache2 package version, keeps it when the section fails or is not due, clears it when apache2 is gone` (fixture → `2.4.58-1ubuntu8.5` ; `error: timeout` → inchangé ; `skipped_not_due` → inchangé ; section sans `apache2` ou avec `status: rc` → `null`) ; `drops a version that does not look like a Debian version` (`{{ x }}` → `null`) ; ReadApi : `apache_package_version` dans `servers` et `servers/{slug}`.
- [ ] Lancer → échec.
- [ ] Migration, `storeApachePackage(Server $server, array $sections): void` appelée avant `storeUpdates` (qui sauvegarde), champ API.
- [ ] Lancer → PASS ; SQL de release depuis `migrate --pretend` ; OpenAPI (`ServerSummary`) ; `CLAUDE.md`.

### Task 2 : fiche serveur
**Files:** Modify `central/app/Filament/Resources/Servers/Schemas/ServerInfolist.php`; test dans `ApachePackageVersionTest.php`.
**Consumes:** `apache_package_version`, `Server::updates()` (lignes `ServerUpdate` : `package`, `candidate_version`, `security`).

- [ ] Tests : `shows the full Apache version and its pending update on the server sheet` (`2.4.58 (paquet 2.4.58-1ubuntu8.5)` et « Mise à jour disponible : 2.4.58-1ubuntu8.6 (sécurité) ») ; sans version de paquet → `2.4.58` seul, pas de « paquet ».
- [ ] Lancer → échec.
- [ ] `TextEntry::make('apache_version')->formatStateUsing(...)->helperText(...)` (mise à jour lue dans `$record->updates` où `package = apache2`).
- [ ] Lancer → PASS ; suite complète.
