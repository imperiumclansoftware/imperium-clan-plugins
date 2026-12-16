# API d'Openverse (`/api/ext/imperium.openverse`)

Réservée aux membres connectés, 120 appels par minute et par membre.

| Route | Réponse |
| --- | --- |
| `GET /status` | `{attribution}` : mention à afficher avec les résultats |
| `GET /search?q=…&page=1` | `{items, page, pageCount, total}` ; `items[]` : `{id, title, creator, creatorUrl, license, licenseCode, licenseUrl, pageUrl, provider, source, width, height, mature, attribution}` ; 20 par page, 12 pages au plus |
| `GET /images/{id}/thumb` | vignette servie par l'instance (JPEG / PNG / WebP) |

## Service PHP

```php
public function __construct(private ?\Plugin\Imperium\Openverse\Service\Openverse $openverse = null) {}

$page = $this->openverse->search('Nom Prénom', 1);
$image = $this->openverse->download($id);   // ['content', 'mime', 'info' => auteur, licence…]
```

Erreurs : `OpenverseException` (`NOT_FOUND`, `RATE_LIMITED`, `UNAVAILABLE`, `INVALID`).
