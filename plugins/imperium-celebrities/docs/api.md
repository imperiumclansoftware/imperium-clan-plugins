# API du plugin Célébrités

Routes sous `/api/ext/imperium.celebrities`, réservées aux membres connectés, 120 appels par minute et par membre
(un import compte pour 10). Écriture : droit `imperium.celebrities.edit`.

## Fiches

| Route | Réponse |
| --- | --- |
| `GET /celebrities/status` | `{canEdit, sources: {tmdb, wikipedia, ninjas}, gallery: {wikimedia, immich, downloader}, media, mediaEdit}` |
| `GET /celebrities?q=&page=` | `{items: [{id, name, portraitUrl, department, occupations, birthDate, deathDate, tmdbId, url}], total, page, pages}` (48 par page) |
| `GET /celebrities/widget?mode=recent\|birthdays` | widget (2.3) : `{items: [fiche résumée + birthday: {date, age, days}]}`, 20 fiches ; anniversaires des personnes en vie, date de naissance complète |
| `GET /celebrities/widget/week` | widget (2.4) : `{from, to, today, items: [fiche résumée + birthday: {date, age, days}]}` — semaine en cours (lundi → dimanche), `days` négatif pour un jour passé, 100 fiches au plus |
| `GET /celebrities/by-tmdb?ids=287,1245` | `{"287": {id, name, url}}` : fiches des personnes TMDB (200 identifiants au plus) |
| `GET /celebrities/{id}` | fiche complète : identité, `biography` + `biographySource`, `socials`, identifiants (`tmdbId`, `wikidataId`, `imdbId`), `lockedFields`, `sources` (état par source), `imageCount`… |
| `POST /celebrities/import` | `{tmdbId}` ou `{wikidataId}` → 201 (créée) ou 200 (existante) |
| `POST /celebrities` | fiche saisie à la main (champs de `PUT`) → 201 |
| `PUT /celebrities/{id}` | modification ; les champs changés sont verrouillés. 409 si un identifiant est déjà pris |
| `POST /celebrities/{id}/refresh?reset=1` | actualisation depuis les sources (`reset` : déverrouille tout d'abord) |
| `DELETE /celebrities/{id}` | suppression (galerie et filmographie comprises) → 204 |

Dates : `AAAA-MM-JJ`, ou `AAAA-MM` / `AAAA` quand Wikidata n'est pas plus précis.

## Filmographie

| Route | Réponse |
| --- | --- |
| `GET /celebrities/{id}/credits` | `[{id, source: tmdb\|manual, kind, title, tmdbId, date, roles, posterPath, vote, votes, media}]` ; `media` : fiche Médias liée (si Médias est actif et le droit `imperium.media.view` accordé) |
| `POST /celebrities/{id}/credits/{creditId}/media` | crée (ou renvoie) la fiche Médias de l’œuvre ; droit `imperium.media.edit` seul → 201 |
| `POST /celebrities/{id}/credits` | `{mediaId, roles}` : rattache à la main une fiche Médias |
| `DELETE /celebrities/{id}/credits/{creditId}` | retire un rattachement manuel |

## Galerie

| Route | Réponse |
| --- | --- |
| `GET /celebrities/{id}/images?page=` | `{items: [{id, status: pending\|ready\|failed, source, sourceUrl, author, license, licenseUrl, caption, width, height, size, error, portrait, thumbUrl, fileUrl}], total, page, pages}` |
| `POST /celebrities/{id}/images` | `{source: tmdb\|wikimedia\|immich\|downloader, refs: [...] (50 au plus), caption?}` → 202, copies en tâche de fond |
| `POST /celebrities/{id}/images/upload` | multipart `file` (+ `caption`) : JPEG / PNG / WebP, 25 Mo au plus → 201 |
| `PATCH /images/{id}` | `{caption}` |
| `POST /images/{id}/retry` | relance une copie en échec |
| `PUT /celebrities/{id}/portrait` | `{imageId}` |
| `DELETE /images/{id}` | 204 |
| `GET /images/{id}/thumb` · `/file?download=1` | fichier (type vérifié, `nosniff`, CSP `sandbox`) |
| `GET /celebrities/{id}/sources/tmdb` | photos TMDB proposées `{items: [{ref, width, height}], imported}` |
| `GET /celebrities/{id}/sources/downloads?platform=&author=&offset=` | médias téléchargés du membre (droit `imperium.downloader.download`) |

Références : TMDB = chemin (`/abc.jpg`), Wikimedia = nom de fichier Commons, Immich = identifiant d'asset,
téléchargements = `idTéléchargement/idFichier`.

## Découverte et suivis (TMDB, inchangés)

`GET /people/popular`, `GET /people/search?q=`, `GET /people/{id}`, `GET /follows`, `PUT|DELETE /follows/{id}`.

## Pour les autres plugins

`GET /celebrities/by-tmdb` est utilisé par Médias pour relier sa distribution aux fiches.
