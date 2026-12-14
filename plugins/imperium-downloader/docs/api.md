# API REST

Préfixe `/api/ext/imperium.downloader`, membre connecté. Droit `imperium.downloader.download` sauf mention.

| Méthode | Chemin | Rôle |
| --- | --- | --- |
| GET | `/status` | Plateformes ouvertes, limites, espace utilisé ; `tools` (versions) pour `manage` |
| GET | `/downloads?scope=mine\|all&platform=&author=&unknownAuthor=&status=&page=&size=` | Liste paginée (50 au plus), filtrable par réseau social et par compte ; `counts` : nombre par réseau (même portée) ; `accounts` : comptes du réseau affiché avec leur nombre (100 au plus, `author` null = inconnu) ; `all` exige `manage` |
| POST | `/downloads` `{url, mode: media\|audio}` | Ajoute un lien (201) ; 422 lien refusé, 409 / 429 quotas |
| GET | `/downloads/{id}` | Détail (propriétaire ou `manage`, sinon 404) |
| POST | `/downloads/{id}/cancel` | Annule un téléchargement en attente ou en cours |
| POST | `/downloads/{id}/retry` | Relance un téléchargement échoué ou annulé |
| DELETE | `/downloads/{id}` | Supprime l'entrée et ses fichiers (204) ; 409 s'il est en cours |
| DELETE | `/downloads/{id}/files/{file}` | Retire un média d'une publication à plusieurs médias ; renvoie le téléchargement ; 409 pour le dernier média |
| GET | `/downloads/{id}/files/{file}?inline=1` | Fichier (pièce jointe, ou affichage pour l'aperçu) ; Range pris en charge |
| GET | `/widget/latest-accounts?scope=mine\|all&platform=` | Widget : les 10 comptes (auteurs connus) les plus récemment téléchargés, chacun avec `count` et `download` (son dernier téléchargement terminé) ; `all` exige `manage` |
| GET | `/accounts?account=&platform=&page=` | Publications d'un compte public, 12 par page (20 pages au plus) : lien du profil ou `@nom` + `platform` ; 422 compte refusé, 429 trop de parcours, 502 plateforme injoignable ou connexion requise |
| GET | `/thumbnail?t=` | Vignette d'une publication parcourue, relayée depuis le CDN de la plateforme ; jeton signé (HMAC, 6 h) fourni par `/accounts`, sinon 404 |

Le parcours ne télécharge rien : `yt-dlp --flat-playlist` (YouTube, TikTok) ou `gallery-dl --dump-json` (Instagram,
photos d'une page Facebook) en simulation, résultat mis en cache 15 minutes. Chaque publication renvoie son lien
normalisé (`url`), à poster sur `/downloads` pour l'ajouter à la bibliothèque. Diagnostic côté serveur :
`bin/console imperium-downloader:browse <lien du profil>`.

## Service PHP pour les autres plugins (1.5)

`Plugin\Imperium\Downloader\Api\MediaLibrary` (en dépendance facultative : `?MediaLibrary $library = null`, et vérifier
le droit `imperium.downloader.download`). Ne donne accès qu'aux médias **du membre** passé en paramètre :

- `images(owner, platform, author, limit, offset)` → `{items: [{downloadId, fileId, name, mime, size, platform,
  author, title, sourceUrl, createdAt, url}], nextOffset}` : images (JPEG, PNG, WebP) des téléchargements terminés,
  filtrables par réseau et par compte ;
- `open(owner, downloadId, fileId)` → chemin, type et métadonnées du fichier, ou `null` (autre membre, absent, pas une
  image) ;
- `MediaLibrary::platforms()` : réseaux pris en charge.

Utilisé par Célébrités 2.0 pour importer dans une galerie les photos téléchargées depuis les réseaux sociaux.
