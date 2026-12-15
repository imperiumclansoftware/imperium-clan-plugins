# API du plugin Immich

## HTTP

Routes sous `/api/ext/imperium.immich`, membres connectés ; droit `imperium.immich.browse` sauf `/status`.

| Route | Réponse |
| --- | --- |
| `GET /status` | `{configured, canBrowse}` |
| `GET /about` | `{version}` du serveur Immich (vérifie l'adresse et la clé) |
| `GET /albums` | `[{id, name, assetCount, thumbnailAssetId, updatedAt, shared}]` |
| `GET /people?page=` | `{items: [{id, name, birthDate}], hasNextPage}` |
| `GET /assets?album=` ou `?person=` `&next=` | `{items: [{id, fileName, mime, width, height, takenAt, size, revision}], next}` (images seulement ; `revision` change quand le fichier est remplacé, modifié ou pivoté — plugin ≥ 1.1) |
| `GET /thumbnail/{thumbnail\|preview\|person}/{id}` | image servie par l'instance (cache privé) |

Erreurs : 400 (requête ou format invalide), 403 (droit manquant), 404, 429, 502 (Immich injoignable ou clé
refusée), 503 (plugin non configuré).

## Service PHP

`Plugin\Imperium\Immich\Service\Immich` (en dépendance facultative : `?Immich $immich = null`, et vérifier
`isGranted('imperium.immich.browse')`) :

- `isConfigured()`, `about()`, `albums()`, `people(page)`, `assets('album'|'person', id, next, size)`, `asset(id)` ;
- `thumbnail(id, size)` et `download(id, maxBytes)` → `{content, mime}` ;
- `Immich::isId()` valide un identifiant (UUID).

Les échecs lèvent `ImmichException` (`kind` : `NOT_CONFIGURED`, `UNAUTHORIZED`, `NOT_FOUND`, `UNAVAILABLE`, `INVALID`, `UNSUPPORTED`).
