# Imperium Clan Plugins

Plugins officiels d'[Imperium Clan Central](https://github.com/imperiumclansoftware/imperium-clan-central) qui ne font
pas partie du cœur. Chacun est publié sur le market comme un paquet indépendant (backend Symfony + remote Angular).
Journaux et Traductions restent dans le dépôt du cœur (plugins d'administration fournis avec le market Docker).

| Plugin | Dossier | Remote Angular | Type |
| --- | --- | --- | --- |
| TMDB (`imperium.tmdb`) | `plugins/imperium-tmdb` | `frontend/projects/plugin-tmdb` (widgets) | service |
| Célébrités (`imperium.celebrities`) | `plugins/imperium-celebrities` | `frontend/projects/plugin-celebrities` | fonctionnalité |
| Médias (`imperium.media`) | `plugins/imperium-media` | `frontend/projects/plugin-media` | fonctionnalité |
| Fichiers (`imperium.files`) | `plugins/imperium-files` | `frontend/projects/plugin-files` | fonctionnalité |
| Téléchargements (`imperium.downloader`) | `plugins/imperium-downloader` | `frontend/projects/plugin-downloader` | fonctionnalité |
| API Ninjas (`imperium.ninjas`) | `plugins/imperium-ninjas` | `frontend/projects/plugin-ninjas` (widgets) | service |
| Wikipédia (`imperium.wikipedia`) | `plugins/imperium-wikipedia` | — | service |
| Openverse (`imperium.openverse`) | `plugins/imperium-openverse` | — | service |
| Immich (`imperium.immich`) | `plugins/imperium-immich` | — | service |
| Hello (`imperium.hello`) | `plugins/imperium-hello` | `frontend/projects/plugin-hello` | exemple |

## Dépendance au cœur

Les plugins s'appuient sur le cœur : classes PHP `App\…` (contrats `App\Plugin\Sdk`, stockage, réglages) et SDK
Angular `icc-sdk`, partagé en singleton par Native Federation. La version utilisée est figée dans `core.json`
(dépôt + commit). `tools/core.sh` prépare ce cœur :

- en développement, à côté du dépôt du cœur : `ICC_CORE_DIR=../imperium-clan-central tools/core.sh --php` ;
- sinon (CI) : clone superficiel dans `.core/` au commit de `core.json`.

Il copie `icc-sdk` dans `frontend/projects/icc-sdk` (non versionné, ne jamais le modifier ici) et génère la
configuration PHPStan locale. Relancez-le après toute modification d'icc-sdk ou montée de `core.json`.

## Développer

```bash
ICC_CORE_DIR=../imperium-clan-central tools/core.sh --php
(cd frontend && npm ci)
tools/check.sh                # PHPUnit, PHPStan, PHP-CS-Fixer, ESLint, traductions
tools/build.sh imperium.media # → dist/imperium.media-1.3.0.zip
```

Traductions (ADR 0007 du cœur) : après toute modification de texte, `tools/i18n/extract-all.sh` puis compléter les
`plugins/*/i18n/en.json`. Guide complet : `docs/plugins/developing.md` du dépôt du cœur.

## Publier une version

1. Monter `version` dans `plugins/<plugin>/plugin.json` (et la mentionner dans son README).
2. Pousser le commit, puis le tag `<id>@<version>` : `git tag imperium.media@1.3.0 && git push origin imperium.media@1.3.0`.
3. La CI (GitHub Actions ou GitLab CI) vérifie tout, construit `<id>-<version>.zip` et l'attache à une release
   (GitLab : registre de paquets générique + lien de release). Un suffixe (`1.4.0-beta.1`) donne une pré-version.
4. Sur le market : **Mon compte › Dépôts GitHub / GitLab** → le dépôt → **Importer** le paquet. Il suit la chaîne
   habituelle (analyse des dépendances, modération, signature).

Dépôt du cœur privé : secret / variable CI `CORE_REPO_TOKEN` (jeton en lecture seule sur ce dépôt).
