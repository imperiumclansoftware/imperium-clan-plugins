# Immich

Service partagé : il relie l'instance à **votre** serveur Immich pour que d'autres plugins (Célébrités) y
choisissent des photos. Il n'ajoute pas de page.

## Configuration

1. Dans Immich : **Paramètres du compte › Clés d'API › Nouvelle clé**, avec les droits `album.read`,
   `asset.read`, `asset.view`, `asset.download`, `person.read` et `server.about`.
2. Dans l'instance : **Administration › Plugins › Immich › Réglages** : adresse du serveur (ex.
   `https://photos.example.org` ou `http://192.168.1.20:2283`) et clé.
3. Donnez le rôle **Lecteur Immich** aux membres qui peuvent parcourir la photothèque.

La clé est chiffrée sur le serveur et jamais envoyée aux navigateurs ; préférez une adresse en https, la clé
accompagne chaque appel. La photothèque visible est celle du compte Immich qui a créé la clé : une clé dédiée,
limitée aux albums à partager, est conseillée.

## Limites

600 appels par minute et par membre (une grille charge des dizaines de vignettes) ; photos importées de 25 Mo au
plus, JPEG / PNG / WebP (les formats HEIC ou RAW sont importés via l'aperçu JPEG d'Immich).
