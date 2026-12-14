# API du plugin Médias

## HTTP

Routes sous `/api/ext/imperium.media`, membres connectés, 240 appels par minute et par membre (import et
actualisation comptent pour 10). Lecture : `imperium.media.view` ; écriture : `imperium.media.edit`.

| Route | Réponse |
| --- | --- |
| `GET /status` | `{tmdbConfigured, canEdit}` |
| `GET /items?kind=movie\|tv&q=&page=` | `{items: [{id, kind, title, year, originalTitle, tmdbId, posterUrl, url, genres, vote}], total, page, pages}` (tri par titre) |
| `GET /widget?kind=all\|movie\|tv&order=added\|release\|vote` | widget (1.3) : `{items: [résumé + vote, releaseDate]}`, 20 fiches (sorties : jusqu'à aujourd'hui) |
| `GET /items/{id}` | fiche complète : champs ci-dessous + `lockedFields`, `posterUrl`, `backdropUrl`, dates de synchronisation |
| `GET /lookup?works=movie:603,tv:1399` | `{"movie:603": {id, kind, title, year, originalTitle, tmdbId, posterUrl, url}}` : fiches existantes (200 œuvres au plus) |
| `POST /items/import` | `{kind, tmdbId}` → 201 (créée) ou 200 (existante) |
| `POST /items` | fiche manuelle → 201 |
| `PUT /items/{id}` | modification ; les champs changés sont verrouillés |
| `POST /items/{id}/refresh?reset=1` | actualisation TMDB (409 pour une fiche manuelle) |
| `DELETE /items/{id}` | 204 |
| `GET /items/{id}/poster` · `/backdrop` | image locale (`nosniff`, cache privé 1 jour) |
| `GET /items/{id}/media` | onglet Médias (1.1) : `{images: [{id, type: poster\|backdrop\|logo, status: pending\|ready\|failed, language, width, height, thumbUrl, fileUrl}], pending, videos}` |
| `GET /images/{id}/file` · `/thumb` | image copiée de TMDB (`?download=1` pour la télécharger) |

Champs modifiables : `title`, `originalTitle`, `tagline`, `overview`, `releaseDate`, `endDate` (séries), `runtime`,
`seasons`, `episodes`, `status`, `genres`, `countries`, `companies`, `crew` (`[{name, tmdbId, job, department, profilePath, episodes}]`, `job` = intitulé TMDB), `cast`
(`[{name, tmdbId, character, profilePath, episodes}]`) ; `videos` (`[{key, site, name, type, official, language, publishedAt}]`) n'est pas modifiable, `vote`, `imdbId`.

## Service PHP

`Plugin\Imperium\Media\Api\MediaCatalog` (en dépendance facultative : `?MediaCatalog $media = null`, et vérifier les
droits `imperium.media.view` / `imperium.media.edit`) :

- `lookup([[kind, tmdbId], …])` → fiches existantes indexées par `kind:tmdbId` ;
- `get(id)` → résumé ou `null` ;
- `import(kind, tmdbId, user)` → résumé de la fiche, créée si besoin (`TmdbException` si TMDB échoue).
