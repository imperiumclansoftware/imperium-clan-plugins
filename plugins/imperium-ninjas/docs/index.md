# Utiliser le service API Ninjas

Ce plugin met API Ninjas à disposition des **autres plugins**, côté Symfony et côté Angular. Il peut être désactivé
ou absent : un plugin qui l'utilise doit le tolérer.

## Côté Symfony (backend d'un plugin)

Injectez `Plugin\Imperium\Ninjas\Service\ApiNinjas` :

```php
use Plugin\Imperium\Ninjas\Service\ApiNinjas;
use Plugin\Imperium\Ninjas\Service\NinjasException;

final class WelcomeController extends AbstractController
{
    public function __construct(private readonly ?ApiNinjas $ninjas = null) {}   // null si le plugin n'est pas activé

    public function show(): JsonResponse
    {
        try {
            $quote = $this->ninjas?->quoteOfTheDay();        // ['quote' => …, 'author' => …]
        } catch (NinjasException $e) {
            // $translator->exception($e, 'imperium.ninjas') pour un message traduit ; $e->kind pour le type
        }
    }
}
```

Méthodes (JSON d'API Ninjas décodé, en anglais ; aucune réponse mise en cache, chaque appel consomme le quota) :

| Méthode | Réponse |
| --- | --- |
| `quoteOfTheDay()`, `randomQuote(?categories)` | `{quote, author, work, categories}` |
| `factOfTheDay()`, `fact()` | `{fact}` |
| `jokeOfTheDay()`, `joke()` | `{joke}` |
| `riddle()` | `{title, question, answer}` |
| `triviaOfTheDay()`, `trivia()` | `{category, question, answer}` |
| `advice()` | `{advice}` |
| `dayInHistory()` | `{year, month, day, event}` (date du jour) |
| `historicalEvents(?text, ?year, ?month, ?day)` | liste (10 au plus) |
| `geocode(city, ?country)`, `reverseGeocode(lat, lon)` | liste de lieux (`name`, `latitude`, `longitude`, `country`, `timezone`…) |
| `weather(lat, lon)` | météo actuelle (°C, m/s, heures Unix) |
| `forecast(lat, lon)` | 5 jours par pas de 3 h (`timestamp` en plus) |
| `airQuality(lat, lon)` | `overall_aqi` et polluants |
| `exchangeRate(from, to)` | `{currency_pair, exchange_rate, timestamp}` |
| `convert(from, to, amount)` | `{old_amount, old_currency, new_amount, new_currency}` |
| `worldTime(?timezone, ?lat, ?lon, ?city)` | heure locale détaillée |
| `publicHolidays(country, ?subdivision)` | jours fériés de l'année en cours |

Paramètres invalides : `NinjasException::INVALID`, sans appel sortant. Autres cas : `NOT_CONFIGURED`,
`UNAUTHORIZED` (clé refusée), `QUOTA`, `NOT_FOUND`, `UNAVAILABLE`.

Si vous affichez ces données, affichez aussi la mention d'attribution (offre gratuite) : voir `GET /status`.

## Côté Angular

Appelez l'API REST du plugin avec le `HttpClient` de l'hôte (voir [api.md](api.md)) ; affichez la mention
`attribution` renvoyée par `GET /status`.
