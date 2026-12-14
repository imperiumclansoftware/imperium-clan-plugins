# Immich (`imperium.immich`) — 1.0

Plugin de service (sans page) : accès à un serveur [Immich](https://immich.app) pour les autres plugins.

- Albums, personnes reconnues et photos (filtrées par album ou par personne, pagination).
- Vignettes servies par l'instance (la clé d'API ne quitte jamais le serveur, CSP `img-src 'self'`).
- Téléchargement d'une photo (25 Mo au plus, type réel vérifié) pour l'import dans un autre plugin.

Utilisé par Célébrités 2.0 (galerie, dépendance facultative).

## Réglages

`url` (adresse du serveur Immich, https recommandé) et `apiKey` (secret chiffré). Droits de la clé :
`album.read`, `asset.read`, `asset.view`, `asset.download`, `person.read`, `server.about`.

## Droits

`imperium.immich.browse` (rôle « Lecteur Immich ») : parcourir la photothèque et en importer des photos.

## Publication

```bash
php ../imperium-clan-market/tools/pack-plugin.php plugins/imperium-immich
```
