# Imperium Clan Plugins

Plugins officiels hors cœur d'Imperium Clan Central (cœur : /home/coder/projects/imperium-clan-central, market :
/home/coder/projects/imperium-clan-market). Avant toute modification, appliquer la skill `symfony-angular-security`.

- `plugins/<dossier>/` : plugin.json, backend/ (src, migrations), i18n/, docs/, README ; `frontend/projects/plugin-<nom>/` :
  remote Angular (Native Federation, nom du remote = id du plugin). `tests/Unit/` : tests PHPUnit des plugins.
- Cœur figé dans `core.json` ; `ICC_CORE_DIR=../imperium-clan-central tools/core.sh --php` (copie icc-sdk dans
  frontend/projects/icc-sdk, non versionné, ne pas le modifier ici ; génère .core.neon). Après une modif d'icc-sdk dans le
  cœur : relancer tools/core.sh ; avant une release, monter `ref` de core.json vers un commit poussé du cœur.
- Vérifs : `tools/check.sh` (PHPUnit, PHPStan max, PHP-CS-Fixer, ESLint, i18n --check). Build : `tools/build.sh <id|all>`.
- Traductions : `tools/i18n/extract-all.sh` puis compléter les `i18n/en.json` (structure {schema, domain, locale, translations}).
- Release : monter la version dans plugin.json, tag `<id>@<version>` → CI (`.github/workflows/release.yml`, `.gitlab-ci.yml`)
  → zip attaché à la release → import dans le market (Mon compte › Dépôts GitHub / GitLab, ADR 0005 du market).
- Dev local sans CI : `tools/build.sh <id>`, retirer `package-lock.json` d'une copie du zip (`zip -d`, refusé par
  `market:publish` ; l'import GitHub/GitLab le met de côté pour l'analyse OSV), puis `bin/console market:publish <copie>`.
- Après une modification de code : `~/.local/bin/graphify update .`
