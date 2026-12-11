# Tags de serveurs — plan d'implémentation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** tags posés à la main sur les serveurs, gérés sur une page dédiée, exportés comme groupes `tag_<slug>` dans l'inventaire Ansible.

**Architecture:** modèle `Tag` + pivot `server_tag` (BelongsToMany sur `Server`). Ressource Filament `Tags` (admins). Champ, colonne, filtre et actions groupées sur la ressource `Servers`. `AnsibleInventoryController` et `ServerReadController` lisent la relation.

**Tech Stack:** Laravel 13, Filament 5, Pest (SQLite en mémoire).

**Spec:** `docs/superpowers/specs/2026-12-10-server-tags-design.md`

## Global Constraints

- Slug de tag : `^[a-z0-9]+(_[a-z0-9]+)*$`, ≤ 48 caractères, unique, figé après création. Libellé : ≤ 64, unique.
- Couleurs autorisées : `gray`, `primary`, `success`, `warning`, `danger`, `info` (null = gray).
- Créer, modifier, supprimer et assigner : admins seulement, contrôlé côté serveur (pas seulement masqué).
- Groupe Ansible = `tag_` + slug ; hostvar `stackcard_tags` = slugs triés.
- Textes de l'interface en français. Tests : `./vendor/bin/pest < /dev/null` depuis `central/`.
- `ServersTable.php` et `ServerInfolist.php` contiennent des modifications non commitées de l'utilisateur (pare-feu) : ajouter sans réécrire.
- Aucun commit sans demande de l'utilisateur : les étapes « Commit » sont remplacées par un passage complet des tests.

## Review Focus

- Un `user` qui envoie `tags` dans le formulaire d'édition (champ désactivé) → rien n'est enregistré. Test en tâche 2.
- Un `user` qui déclenche l'action groupée → refusée, aucun changement. Test en tâche 2.
- Supprimer un tag assigné → il disparaît des serveurs et de l'inventaire (cascade). Test en tâche 3.
- Un serveur exclu d'Ansible portant un tag → absent du groupe, et le groupe n'est pas émis s'il est vide. Test en tâche 3.
- Changer le slug d'un tag existant → refusé. Test en tâche 1.

---

### Task 1 : modèle, migration, script SQL, page « Tags »

**Files:**
- Create: `central/database/migrations/2026_12_10_000000_create_tags_tables.php`
- Create: `_release/2026-12-10_001.sql`
- Create: `central/app/Models/Tag.php`, `central/app/Policies/TagPolicy.php`
- Create: `central/app/Filament/Resources/Tags/TagResource.php` + `Pages/{ListTags,CreateTag,EditTag}.php`
- Modify: `central/app/Models/Server.php` (relation `tags()`)
- Test: `central/tests/Feature/Filament/TagsTest.php`

**Interfaces:**
- Produces : `Tag` (`name`, `slug`, `color` fillable ; `Tag::SLUG_PATTERN = '^[a-z0-9]+(_[a-z0-9]+)*$'`, `Tag::SLUG_MAX = 48`, `Tag::COLORS` ; `static Tag::slugFrom(string $name): string` (`Str::ascii`, minuscules, non-alphanumérique → `_`, `_` en tête/fin/doublés retirés, coupé à 48) ; `servers(): BelongsToMany` ; garde `updating` qui lève `LogicException` si `slug` change). `Server::tags(): BelongsToMany` (ordonnée par `tags.slug`).

- [ ] **Step 1 : tests** (`TagsTest.php`, `actingAs(adminUser(), 'web')`) :
  - `creates a tag with a slug proposed from its name` : « Client X — Prod » → `client_x_prod`.
  - `rejects an invalid or taken slug` : `Bad-Slug` et un slug déjà pris → erreurs.
  - `never changes the slug of an existing tag` : champ désactivé à l'édition ; `$tag->update(['slug' => 'other'])` lève `LogicException`.
  - `lets only admins reach the tags page` : `plainUser()` → 403 sur l'index et la création.
  - `deletes a tag and detaches it from its servers` : la ligne du pivot disparaît.
- [ ] **Step 2 :** `./vendor/bin/pest --filter=TagsTest < /dev/null` → échec.
- [ ] **Step 3 :** migration : `tags` (`id`, `name` string(64) unique, `slug` string(48) unique, `color` string(16) nullable, timestamps) ; `server_tag` (`server_id`, `tag_id` foreignId cascadeOnDelete, primaire composée). Modèle, policy (toutes méthodes = `isAdmin()`), relation sur `Server`.
- [ ] **Step 4 :** `TagResource` dans « Réglages », `navigationSort` 80, icône `Heroicon::OutlinedTag`. Formulaire : `name` (live onBlur, propose `slug` à la création comme `ServerForm`), `slug` (regex, unique, désactivé à l'édition, aide « Groupe Ansible : tag_<slug>. Figé après la création. »), `color` (Select). Table : libellé en badge coloré, `tag_<slug>` copiable, nombre de serveurs, Edit, Delete avec avertissement « Le groupe Ansible tag_<slug> disparaîtra de l'inventaire : les playbooks qui le ciblent ne trouveront plus ces serveurs. ».
- [ ] **Step 5 :** `_release/2026-12-10_001.sql` depuis `php artisan migrate --pretend` (MySQL local) + `INSERT INTO migrations` au format de `2026-12-04_001.sql`.
- [ ] **Step 6 :** tests du filtre → PASS, puis suite complète.

### Task 2 : assigner les tags (formulaire, liste, fiche)

**Files:**
- Modify: `central/app/Filament/Resources/Servers/Schemas/ServerForm.php`, `Tables/ServersTable.php`, `Schemas/ServerInfolist.php`
- Create: `central/app/Filament/Resources/Servers/Actions/TagServersBulkAction.php`
- Test: `central/tests/Feature/Filament/ServerTagsTest.php`

**Interfaces:**
- Consumes : `Server::tags()`, `Tag`.
- Produces : `TagServersBulkAction::attach(): BulkAction` (nom `attachTags`) et `::detach(): BulkAction` (nom `detachTags`).

- [ ] **Step 1 : tests :**
  - `lets an admin set tags on a server` : EditServer, `tags => [a, b]` → liés.
  - `ignores tags sent by a plain user` : aucune liaison.
  - `adds and removes tags on several servers at once` : `attachTags` sur deux serveurs, sans doublon au second appel (`syncWithoutDetaching`) ; `detachTags` retire.
  - `hides and refuses the bulk actions for a plain user`.
  - `filters the server list by tag`.
- [ ] **Step 2 :** lancer → échec.
- [ ] **Step 3 :** formulaire : `Select::make('tags')->relationship('tags', 'name')->multiple()->preload()->disabled(! admin)`. Liste : colonne `tags.name` en badges, `SelectFilter::make('tags')->relationship('tags', 'name')->multiple()`, deux actions groupées (visibles pour les admins, `isAdmin()` vérifié de nouveau dans `action`), eager-load `tags`. Fiche : `TextEntry::make('tags.name')->badge()` dans « Identité ».
- [ ] **Step 4 :** lancer → PASS, puis suite complète.

### Task 3 : inventaire Ansible, API de lecture, documentation

**Files:**
- Modify: `central/app/Http/Controllers/Api/AnsibleInventoryController.php`, `ServerReadController.php`
- Modify: `docs/api/stackcard-read-api.openapi.yaml`, `docs/ansible.md`, `central/resources/views/wiki/pages/ansible-semaphore.blade.php`, `CLAUDE.md`
- Test: `central/tests/Feature/AnsibleInventoryTest.php`, `central/tests/Feature/ReadApiTest.php`

- [ ] **Step 1 : tests :**
  - `groups servers by tag` : web01 (prod, web), web02 (prod) → `tag_prod.hosts` = [web01, web02], `tag_web.hosts` = [web01], `stackcard_tags` web01 = ['prod', 'web'] ; serveur sans tag → [].
  - `leaves excluded servers out of tag groups` : seul porteur exclu → pas de clé `tag_ops`.
  - `drops the group of a deleted tag`.
  - ReadApiTest : `tags` = ['prod', 'web'] dans `servers` et `servers/{slug}`.
- [ ] **Step 2 :** lancer → échec.
- [ ] **Step 3 :** inventaire : `->with(['phpVersions', 'tags'])`, hostvar `stackcard_tags`, `$groups['tag_'.$tag->slug][] = $slug`. API : `'tags' => $server->tags->pluck('slug')->all()` dans `summary()`, eager-load dans `index`.
- [ ] **Step 4 :** documentation : OpenAPI (hostvar, groupes, champ `tags`), `docs/ansible.md` (section Tags, exemple `hosts: tag_prod`), wiki (ligne `tag_<slug>`, texte générique), `CLAUDE.md` (une puce). `ReadApiDocsTest` et `WikiTest` restent verts.
- [ ] **Step 5 :** suite complète → PASS.
