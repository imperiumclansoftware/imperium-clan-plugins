# Utiliser le service TMDB

Ce plugin n'a pas d'interface : il met TMDB à disposition des **autres plugins**, côté Symfony et côté Angular.
Il peut être désactivé ou absent : un plugin qui l'utilise doit le tolérer.

## Côté Symfony (backend d'un plugin)

Injectez le service `Plugin\Imperium\Tmdb\Service\Tmdb` :

```php
use Plugin\Imperium\Tmdb\Service\Tmdb;
use Plugin\Imperium\Tmdb\Service\TmdbException;

final class MovieNightController extends AbstractController
{
    public function __construct(private readonly ?Tmdb $tmdb = null) {}   // null si TMDB n'est pas activé

    public function suggest(): JsonResponse
    {
        try {
            $page = $this->tmdb?->movies('now_playing') ?? ['results' => []];
        } catch (TmdbException $e) {
            // $translator->exception($e, 'imperium.tmdb') pour un message traduit
        }
    }
}
```

Méthodes (JSON de TMDB décodé, dans la langue de la requête) :

- `search('movie'|'tv'|'person', $query, $page = 1, $year = null)`
- `trending('all'|'movie'|'tv'|'person', 'day'|'week', $page)`
- `movies('popular'|'now_playing'|'upcoming'|'top_rated', $page)`, `tvShows('popular'|'airing_today'|'on_the_air'|'top_rated', $page)`
- `movie($id)`, `tv($id)` (avec credits, videos, recommendations…), `season($tvId, $n)`, `episode($tvId, $n, $e)`
- `popularPeople($page = 1)` (1.2.0) : personnalités populaires, avec `known_for`
- `credits('movie'|'tv', $id)`, `images('movie'|'tv', $id)`, `videos('movie'|'tv', $id)` (1.3.0) : distribution et
  équipe complètes (`aggregate_credits` pour une série), images (langue du membre, anglais, sans texte), vidéos ;
  `TmdbImages::content($size, $file)` télécharge une image sans la mettre en cache
- `person($id)` (avec combined_credits, external_ids et images), `genres('movie'|'tv')`, `configuration()`, `isConfigured()`

Erreurs : `TmdbException` avec `$e->kind` : `NOT_CONFIGURED`, `UNAUTHORIZED`, `NOT_FOUND`, `RATE_LIMITED`, `UNAVAILABLE`.

## Côté Angular (interface d'un plugin)

Le SDK `icc-sdk` fournit `TmdbClient` (appels à l'API REST de l'instance) :

```ts
import { TmdbClient } from 'icc-sdk';

export class MoviePicker {
  private readonly tmdb = inject(TmdbClient);
  protected readonly results = rxResource({ params: () => this.query(), stream: ({ params }) => this.tmdb.search('movie', params) });
}
```

```html
@for (movie of results.value()?.results; track movie.id) {
  <img [src]="tmdb.imageUrl(movie.poster_path, 'w185')" [alt]="movie.title" />
}
```

`imageUrl()` renvoie l'adresse de l'image servie par l'instance (la CSP n'autorise pas les images externes, et
l'adresse IP des membres n'est pas transmise à TMDB). Commencez par `status()` pour savoir si le service est
configuré et afficher la mention d'attribution.

Voir la page « API » pour les routes REST.
