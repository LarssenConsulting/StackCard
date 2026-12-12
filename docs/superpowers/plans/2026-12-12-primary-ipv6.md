# IPv6 principale — plan

> superpowers:executing-plans. Spec : `docs/superpowers/specs/2026-12-12-primary-ipv6-design.md`.

### Tâche 1 — agent 0.10.0
`collectors/server.py` : `parse_route_get_v6(json_str) -> str | None` (prefsrc, refusé si `fe80::`/zone/non IPv6) ;
`collect_server` ajoute `primary_ipv6` (`ip -j -6 route get 2001:4860:4860::8888`, échec → None). Version 0.10.0, CLAUDE.md.
Tests `tests/test_server.py` : prefsrc global, sans route (CommandError) → None, link-local → None, JSON vide → None.

### Tâche 2 — central : stockage, API, fiche
Migration `primary_ipv6` + `agent_version_rank` ; `InventoryRequest` (`nullable`, `ipv6`) ; `IngestSnapshot` (absent → null) ;
`Server` hook `saving` (rang) ; fixture ; API + OpenAPI ; fiche.
Tests : stockée, absente → null, invalide → 422 ; API ; rang 0.10.0 > 0.9.1.

### Tâche 3 — central : liste
Colonne « Adresse » IPv4 + IPv6 ; recherche ; tri « Agent » par rang.
Tests : les deux adresses visibles, recherche par IPv6, tri agent 0.10.0 après 0.9.1.
