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
| `POST /celebrities/import` | `{tmdbId}` ou `{wikidataId}` → 201 (créée, avec `mediaQueued` : fiches Médias de la filmographie TMDB créées en tâche de fond si Médias est actif et que le membre a `imperium.media.edit`) ou 200 (existante) |
| `POST /celebrities` | fiche saisie à la main (champs de `PUT`) → 201 |
| `PUT /celebrities/{id}` | modification ; les champs changés sont verrouillés. 409 si un identifiant est déjà pris |
| `POST /celebrities/{id}/refresh?reset=1` | actualisation depuis les sources (`reset` : déverrouille tout d'abord) |
| `DELETE /celebrities/{id}` | suppression (galerie et filmographie comprises) → 204 |

Dates : `AAAA-MM-JJ`, ou `AAAA-MM` / `AAAA` quand Wikidata n'est pas plus précis.

## Import depuis les albums Immich (2.11)

Droits : édition des fiches + `imperium.immich.browse`.

| Route | Réponse |
| --- | --- |
| `GET /celebrities/immich-albums` | `{items: [{id, name, assetCount, thumbnailAssetId, personName, celebrity, existing}], tmdb, media}` : `personName` = nom de personne tiré du nom de l'album (null : « Vacances 2019 »…), `celebrity` = fiche déjà rattachée, `existing` = fiche sans album du même nom (casse, accents et ponctuation ignorés). Compte pour 5 appels |
| `GET /celebrities/immich-albums/match?name=` | `{match, ambiguous, candidates: [{id, name, profilePath, department, knownFor, exact, sheet}]}` : `match` = personne TMDB la plus populaire dont le nom correspond exactement, `ambiguous` s'il y a d'autres homonymes exacts |
| `POST /celebrities/immich-albums/import` | `{items: [{albumId, tmdbId} ou {albumId, celebrityId}]}` (100 au plus) → 202 `{queued, skipped}` : tâche `ImportCelebrityFromImmichAlbum` par album (fiche créée ou retrouvée, album rattaché, puis `SyncCelebrityImmichAlbum` et fiches Médias si le membre a `imperium.media.edit`). Albums inconnus ou déjà rattachés et fiches ayant déjà un album : `skipped`. Compte pour 20 appels |

## Filmographie

| Route | Réponse |
| --- | --- |
| `GET /celebrities/{id}/credits` | `[{id, source: tmdb\|manual, kind, title, tmdbId, date, roles, posterPath, vote, votes, media}]` ; `media` : fiche Médias liée (si Médias est actif et le droit `imperium.media.view` accordé) |
| `POST /celebrities/{id}/credits/{creditId}/media` | crée (ou renvoie) la fiche Médias de l’œuvre ; droit `imperium.media.edit` seul → 201 |
| `POST /celebrities/{id}/media` | crée en tâche de fond les fiches Médias manquantes de la filmographie TMDB ; droits `imperium.celebrities.edit` + `imperium.media.edit` → 202 `{mediaQueued}` (`false` : rien à créer) ; 409 sans Médias |
| `POST /celebrities/{id}/credits` | `{mediaId, roles}` : rattache à la main une fiche Médias |
| `DELETE /celebrities/{id}/credits/{creditId}` | retire un rattachement manuel |

## Galerie

| Route | Réponse |
| --- | --- |
| `GET /celebrities/{id}/images?page=` | `{items: [{id, status: pending\|ready\|failed, source, sourceUrl, author, license, licenseUrl, caption, width, height, size, error, portrait, thumbUrl, fileUrl}], total, page, pages}` |
| `POST /celebrities/{id}/images` | `{source: tmdb\|wikimedia\|immich\|downloader, refs: [...] (50 au plus), caption?}` → 202, copies en tâche de fond |
| `PUT /celebrities/{id}/immich-album` | `{albumId}` (UUID d'un album Immich existant, ou null) → `{immichAlbumId}` ; droits édition + `imperium.immich.browse` |
| `POST /celebrities/{id}/immich-album/import` | met en file l'import de tout l'album rattaché (tâche `SyncCelebrityImmichAlbum`, file plugin_jobs) → 202 `{queued: true}` ; 409 sans album rattaché. Le worker ajoute les photos absentes ajoutées, photos modifiées dans Immich (révision, Immich ≥ 1.1) ou en échec recopiées ; légende et portrait conservés |
| `GET /celebrities/{id}/duplicates` | doublons à confirmer `{groups: [{keep, remove: [...]}], failed: [...]}` : même photo (empreinte visuelle dHash à 5 bits au plus), image conservée = portrait, sinon la plus grande ; `failed` = copies refusées car déjà présentes ; `pending` = images pas encore analysées (empreintes calculées par tranches de 10 s, enregistrées au fur et à mesure) : rappeler la route jusqu'à 0. 409 sans l'extension GD |
| `POST /celebrities/{id}/duplicates/remove` | `{ids}` → `{removed, skipped}` : seuls les doublons désignés par l'analyse sont supprimés (légende reprise par l'image conservée) |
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
