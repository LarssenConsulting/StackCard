# Clients et rapports PDF de serveur — conception

## Besoin

Générer à la demande, pour un serveur, un rapport PDF à partager avec le client et son RSSI, et retrouver les
rapports générés. Deux rapports pour deux publics ; à la génération, on choisit l'un, l'autre ou les deux, et la
période couverte. En-tête : la société qui exploite StackCard, et le logo du client du serveur.

## Clients

- Table `clients` (modèle `Client`) : nom (unique), logo, nom et adresse e-mail du RSSI (facultatifs), notes.
  Gérés par les admins seuls (`ClientResource` dans « Réglages », `ClientPolicy`), comme les tags.
- `servers.client_id` (facultatif, vidé si le client est supprimé) : choisi par un admin sur la fiche serveur ;
  colonne et filtre « Client » dans la liste des serveurs.
- Logo : PNG ou JPEG de 1 Mio au plus, sur le disque privé (`client-logos/`), effacé avec le client.

## Société

Dans « Réglages généraux » : nom, coordonnées (texte libre sur plusieurs lignes) et logo (PNG ou JPEG, disque
privé `branding/`), en table `settings` (`App\Support\CompanySettings`). Rien de réel dans le dépôt public : tout
se saisit dans l'interface.

## Rapports

- Table `server_reports` (modèle `ServerReport`) : serveur, compte qui l'a généré, public (`client` ou `rssi`),
  période (du, au), chemin sur le disque privé (`reports/<serveur>/<uuid>.pdf`), taille. Le fichier est effacé avec
  la ligne, et avec le serveur.
- Génération synchrone (quelques secondes) avec dompdf : PHP pur, sans navigateur à installer sur le serveur.
  Ressources distantes et PHP dans le gabarit désactivés ; les logos sont lus sur le disque et incorporés.
  Tout texte venu d'un agent passe par l'échappement de Blade.
- Admins seulement : génération (« Générer un rapport » sur la fiche), onglet « Rapports » de la fiche et page
  « Rapports » (tous les serveurs), téléchargement et suppression. Les rapports décrivent les faiblesses d'un serveur.
- Fenêtre de génération : cases « Rapport client » et « Rapport RSSI » (au moins une), période : 30 derniers jours
  (défaut), 90 derniers jours, ou dates libres. Une fois générés, une notification avec un bouton mène à l'onglet.

### Synthèse (calculée, sans IA)

Un état par point, vert, orange ou rouge, et l'état général est le pire d'entre eux :

| Point | Rouge | Orange | Vert |
|---|---|---|---|
| Inventaire | dernier envoi il y a plus de 3 h | — | envoi récent |
| Mises à jour | correctif de sécurité en attente | mise à jour en attente, ou données périmées / inconnues | à jour |
| Redémarrage | — | requis | non requis |
| PHP | une branche n'est plus corrigée | fin de support dans moins de 6 mois | corrigées |
| Pare-feu | aucun pare-feu ne filtre l'entrée | Fail2Ban seul | actif |
| SSH | — | pas d'échange de clés post-quantique | post-quantique |
| Certificats | certificat expiré (sites nommés) | expiration dans moins de 21 jours | valides |
| Images Docker | — | conteneurs sur une image dépassée | à jour |

Un point sans donnée (PHP absent, pas de Docker, agent ancien) n'apparaît pas.

### Rapport client (dirigeant, non technique)

Page de garde (logos, serveur, client, période, date), état général avec une phrase par point en langage clair,
sites hébergés (domaines, HTTPS, expiration du certificat), maintenance sur la période (nombre de mises à jour
installées, dont correctifs de sécurité), versions de PHP et fin de support, et ce qui reste à faire.

### Rapport RSSI (technique)

Mêmes en-tête et synthèse, puis : système (version, noyau, virtualisation, redémarrage requis, agent), mises à jour
en attente paquet par paquet (sécurité en tête), paquets changés sur la période (avec le drapeau sécurité), PHP
(versions exactes, provenance, fin de support), OpenSSH (version, échange de clés post-quantique, RSA), pare-feu
(moteurs actifs, politiques UFW), ports publiés et exposés au réseau (conteneurs Docker, applications Node), images
Docker (en cours / disponible), sites (TLS, certificats), et les constats de la dernière analyse IA de la
configuration Apache.
