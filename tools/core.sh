#!/usr/bin/env bash
# Prépare le cœur d'Imperium Clan Central dont dépendent les plugins (version figée dans core.json) :
#   - ICC_CORE_DIR défini (ex. ../imperium-clan-central en développement) : ce dossier est utilisé tel quel ;
#   - sinon .core/ : clone superficiel du dépôt du cœur au commit « ref » de core.json (déjà présent : mis à jour).
# Ensuite : copie d'icc-sdk dans frontend/projects/icc-sdk (le SDK partagé avec l'hôte, jamais modifié ici) et
# génération de .core.neon (PHPStan). Avec --php : installe aussi les dépendances Composer du cœur (tests, PHPStan).
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"
read_json() { node -e 'process.stdout.write(String(JSON.parse(require("fs").readFileSync(process.argv[1]))[process.argv[2]]))' core.json "$1"; }

if [[ -n "${ICC_CORE_DIR:-}" ]]; then
  CORE="$(cd "$ICC_CORE_DIR" && pwd)"
else
  CORE="$ROOT/.core"
  REPO="$(read_json repository)"
  REF="$(read_json ref)"
  if [[ ! -d "$CORE/.git" ]]; then
    git init -q "$CORE"
    git -C "$CORE" remote add origin "$REPO"
  fi
  if [[ "$(git -C "$CORE" rev-parse -q --verify HEAD 2>/dev/null || true)" != "$REF" ]]; then
    git -C "$CORE" fetch -q --depth 1 origin "$REF"
    git -C "$CORE" checkout -q --detach FETCH_HEAD
  fi
fi

[[ -f "$CORE/frontend/projects/icc-sdk/src/public-api.ts" ]] || { echo "icc-sdk introuvable dans $CORE" >&2; exit 1; }
rm -rf frontend/projects/icc-sdk
cp -R "$CORE/frontend/projects/icc-sdk" frontend/projects/icc-sdk

if [[ "${1:-}" == "--php" && ! -f "$CORE/backend/vendor/autoload.php" ]]; then
  composer install -q --no-interaction --no-progress --working-dir="$CORE/backend"
fi

cat > .core.neon <<NEON
# Généré par tools/core.sh — ne pas modifier, ne pas versionner.
includes:
    - $CORE/backend/vendor/phpstan/phpstan-symfony/extension.neon
    - $CORE/backend/vendor/phpstan/phpstan-symfony/rules.neon
    - $CORE/backend/vendor/phpstan/phpstan-doctrine/extension.neon
    - $CORE/backend/vendor/phpstan/phpstan-doctrine/rules.neon
parameters:
    bootstrapFiles:
        - $CORE/backend/vendor/autoload.php
NEON
echo "$CORE" > .core-dir
echo "Cœur : $CORE (icc-sdk copié, .core.neon généré)"
