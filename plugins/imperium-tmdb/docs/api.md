# API REST

Routes montées sous `/api/ext/imperium.tmdb`, pour tout membre connecté (pas de droit particulier),
120 appels par minute et par membre. Réponses : JSON de TMDB ; erreurs `{ "error": "message traduit" }`.

| Route | Réponse |
| --- | --- |
| `GET /status` | `{ configured, attribution }` (n'interroge pas TMDB) |
| `GET /search/{movie\|tv\|person}?q=&page=&year=` | page de résultats |
| `GET /trending/{all\|movie\|tv\|person}/{day\|week}?page=` | tendances |
| `GET /movies/{popular\|now_playing\|upcoming\|top_rated}?page=` | films (région des réglages) |
| `GET /tv-shows/{popular\|airing_today\|on_the_air\|top_rated}?page=` | séries |
| `GET /people/popular?page=` | personnalités populaires (1.2.0) |
| `GET /movie/{id}` · `GET /tv/{id}` · `GET /person/{id}` | fiches détaillées |
| `GET /tv/{id}/season/{n}` · `GET /tv/{id}/season/{n}/episode/{e}` | saisons, épisodes |
| `GET /genres/{movie\|tv}` · `GET /configuration` | référentiels |
| `GET /images/{taille}/{fichier}.jpg` | image (w45 … w1280, h632, original ; JPEG ou PNG) |

Codes d'erreur : `503` service non configuré, `404` introuvable, `429` quota, `502` TMDB injoignable ou jeton refusé.

## Service PHP pour les autres plugins

`Plugin\Imperium\Tmdb\Service\Tmdb` (autowiring) : mêmes données que les routes ci-dessus (`movie()`, `tv()`, `person()`,
`search()`, `trending()`…), plus, depuis la 1.3 :

- `credits('movie'|'tv', id)` : distribution et équipe complètes ; pour une série, `aggregate_credits` (toutes les
  saisons, `roles` et `jobs` avec leur nombre d'épisodes) ;
- `images('movie'|'tv', id)` : `posters`, `backdrops`, `logos` dans la langue du membre, en anglais et sans texte ;
- `videos('movie'|'tv', id)` : bandes-annonces et extraits dans la langue du membre et en anglais.

`Plugin\Imperium\Tmdb\Service\TmdbImages` : `get(size, file)` (copie mise en cache, servie par le proxy) et, depuis la
1.3, `content(size, file)` (téléchargement sans cache, pour un plugin qui copie l'image dans son propre stockage).
Les erreurs lèvent `TmdbException` (`kind` : `NOT_CONFIGURED`, `UNAUTHORIZED`, `NOT_FOUND`, `RATE_LIMITED`, `UNAVAILABLE`).
