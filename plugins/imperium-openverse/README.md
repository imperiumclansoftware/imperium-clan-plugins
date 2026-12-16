# Openverse (`imperium.openverse`) — 1.0

Plugin de service (sans interface) : recherche de photos sous licence libre avec [Openverse](https://openverse.org)
(fondation WordPress) pour les autres plugins.

- **Recherche** : photos (catégorie `photograph`) de Flickr, Wikimedia Commons, musées et autres sources, filtrées
  selon les licences acceptées (réglage) ; 20 résultats par page, 240 au plus par recherche (accès anonyme).
- **Auteur, licence, page d'origine** renvoyés avec chaque image (libellés « CC BY-SA 2.0 », « CC0 1.0 », « Domaine public »).
- **Images servies par Openverse** : vignettes et images en taille réelle passent par le proxy d'Openverse
  (`api.openverse.org`) ; le serveur ne contacte jamais l'hébergeur d'origine, aucune redirection n'est suivie, le
  type réel est vérifié (JPEG / PNG / WebP), la taille plafonnée. Vignettes gardées sur disque et servies par
  l'instance (CSP `img-src 'self'`).
- Réponses en cache (24 h par défaut), débit sortant sous les quotas anonymes d'Openverse (100 requêtes par minute,
  1 000 par jour).

Utilisé par Célébrités 2.10 (dépendance facultative : source « Openverse » de la galerie).

## Réglages

`licenses` (`all`, `commercial`, `modification`), `mature` (contenus sensibles, désactivé), `cacheHours`.

## Publication

```bash
tools/build.sh imperium.openverse
```
