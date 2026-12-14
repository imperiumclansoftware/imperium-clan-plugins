# API du plugin Wikipedia

## HTTP

Routes sous `/api/ext/imperium.wikipedia`, membres connectés, 120 appels par minute et par membre.

| Route | Réponse |
| --- | --- |
| `GET /status` | `{language, attribution}` : langue par défaut et mention de licence à afficher |
| `GET /search?q=&lang=` | `[{title, description, wikidataId, image}]` (10 au plus) |
| `GET /summary?title=&lang=` | `{title, description, extract, wikidataId, url, image, language}` |
| `GET /person/{Q…}?lang=` | personne Wikidata : `{id, label, description, birthName, birthDate, deathDate, gender, birthPlace, citizenship, occupations, heightCm, website, image, commonsCategory, identifiers, socials, wikipedia}` |
| `GET /commons?category=` ou `?q=` `&next=` | `{items: [{file, width, height, size, mime, author, credit, license, licenseUrl, description, date, pageUrl}], next}` |
| `GET /thumbnail/{120\|330\|500\|960\|1280}?file=` | vignette de Commons servie par l'instance (cache 7 jours) ; largeurs standard de Wikimedia, les seules qu'il accepte |

Erreurs : 400 (paramètre invalide), 404 (introuvable), 429 (limite du membre ou de Wikimedia), 502 (Wikimedia
injoignable).

## Service PHP

`Plugin\Imperium\Wikipedia\Service\Wikipedia` (autowiring ; en dépendance facultative, `?Wikipedia $wikipedia = null`) :

- `search()`, `summary()`, `person(qid)`, `findByIdentifier(property, value)` ;
- `commons('category'|'search', value, limit, next)`, `file(name, width)` (métadonnées + URL ; largeur arrondie à la marche standard de Wikimedia, `Wikipedia::step()`) ;
- `download(file, width, maxBytes)` / `fetchImage(url, maxBytes)` → `{content, mime, …}` (hôtes Wikimedia seulement).

Les échecs lèvent `WikipediaException` (`kind` : `NOT_FOUND`, `RATE_LIMITED`, `INVALID`, `UNAVAILABLE`).
