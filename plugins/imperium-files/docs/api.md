# API du plugin Fichiers

## HTTP

Routes sous `/api/ext/imperium.files`, droit `imperium.files.view`, 300 appels par minute et par membre. Contrat
de `uiHttpFileSource` (ic-angular-uikit). Identifiants opaques `{fournisseur}:{identifiant local}` (`shared:` =
racine de l'espace partagé) ; aucun chemin n'est accepté.

| Route | Réponse |
| --- | --- |
| `GET ?folder=` | `{items: [UiFileEntry], path: [{id, name}], can: {create, rename, move, remove, upload}, accept}` ; sans `folder` : un dossier par fournisseur visible |
| `POST /folders` | `{parentId, name}` → dossier créé (espace partagé, `imperium.files.manage`) |
| `PATCH /{id}` | `{name}` → élément renommé (espace partagé) |
| `POST /move` | `{ids, targetId}` (espace partagé, 500 éléments au plus) |
| `POST /delete` | `{ids}` → 204 ; dans un dossier de plugin, selon ses règles |
| `POST /upload` | multipart `file` (+ `folder`) → `UiFileEntry` |
| `GET /content/{id}` | fichier de l'espace partagé (`nosniff`, CSP `sandbox` ; pièce jointe sauf aperçu sûr ou `?download=1`) |

Erreurs : `{error}` traduit, statut 400 / 403 / 404 / 409 / 413 / 429.

## Publier des fichiers depuis un plugin

Implémenter `App\Plugin\Sdk\Files\FileProvider` (cœur ≥ 0.1.9, ADR 0013) : le service est balisé
automatiquement. `key()` (`[a-z][a-z0-9-]{1,30}`), `label()`, `canView()`, `list(?string $folder)` →
`FileListing(items, path, canUpload, canRemove, accept)`, `upload()`, `remove()`. Les identifiants locaux sont
choisis par le plugin (jamais des chemins) ; les droits sont vérifiés dans chaque méthode ; les erreurs sont des
`FileException` (message traduit, statut). Les URL des fichiers pointent vers les routes protégées du plugin.
`FileNames::sanitize()` / `unique()` fabriquent des noms de dossiers lisibles et sûrs.
