# Tags de serveurs — conception (courte)

## Intention
Poser à la main des tags sur les serveurs pour **cibler des serveurs précis dans Semaphore** : chaque tag devient un groupe de l'inventaire Ansible dynamique.

## Objectifs
- Page dédiée « Tags » : créer, modifier, supprimer.
- Assigner des tags à un serveur (formulaire) et à plusieurs serveurs d'un coup (actions groupées dans la liste).
- Inventaire `/api/v1/inventory/ansible` : groupe `tag_<identifiant>` par tag, hostvar `stackcard_tags`.

## Non-objectifs
- Pas de tags venant de l'agent, pas de tags sur les sites ou les bases.
- Pas de hiérarchie de tags ni de variables Ansible par tag.

## Anti-objectifs
- Un tag ne doit jamais entrer en collision avec un groupe calculé (`stale`, `php_eol`, …) : préfixe `tag_` obligatoire.
- Renommer le libellé d'un tag ne doit pas casser un playbook : l'identifiant de groupe est figé après création.

## Approches
- **Retenue :** table `tags` + pivot `server_tag`, ressource Filament `Tags`. Vrai objet à renommer et supprimer, pas de fautes de frappe d'un serveur à l'autre.
- Écartée : colonne JSON `tags` sur `servers` (aucun objet à gérer, risque de fautes de frappe).
- Écartée : `spatie/laravel-tags` (dépendance de trop, ne gère pas l'identifiant figé).

## Ce qui a été décidé
- `tags` : `id`, `name` (libellé libre, unique, ≤ 64), `slug` (unique, `^[a-z0-9]+(_[a-z0-9]+)*$`, ≤ 48, proposé depuis le libellé à la création, **non modifiable ensuite**), `color` (facultative, couleur Filament : gray, primary, success, warning, danger, info), timestamps. Pivot `server_tag` (`server_id`, `tag_id`, clé primaire composée, cascade des deux côtés).
- **Droits :** créer, modifier, supprimer et assigner réservés aux admins (`TagPolicy` ; champ désactivé pour `user` ; actions groupées visibles et vérifiées côté serveur pour les admins seulement). Les `user` voient les tags (colonne, fiche) et filtrent dessus.
- Page « Tags » dans le groupe « Réglages », avec le nombre de serveurs par tag ; la suppression prévient que le groupe Ansible disparaît.
- Liste des serveurs : colonne « Tags » (badges), filtre « Tag » (multiple), actions groupées « Ajouter des tags » / « Retirer des tags ». Fiche serveur : tags affichés. Formulaire : multi-sélection `tags`.
- Ansible : groupes `tag_<slug>` (y compris les serveurs exclus ? non : seuls les hôtes déjà listés), hostvar `stackcard_tags` (slugs triés). Les slugs ne peuvent pas contenir de Jinja (regex).
- API de lecture : `tags` (slugs triés) sur le détail et la liste des serveurs. `docs/api/`, `docs/ansible.md`, le wiki et `CLAUDE.md` suivent.
- Migration + `_release/2026-12-10_001.sql`.

## Laissé au développeur
- Rendu exact des badges et couleurs.
