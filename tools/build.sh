#!/usr/bin/env bash
# Construit et empaquette des plugins pour le market : tools/build.sh <plugin…|all> [-o dossier] [--front-only|--no-front]
#   <plugin> = identifiant (imperium.media) ou dossier (imperium-media). Sortie : dist/<id>-<version>.zip
#   --front-only : construit seulement les remotes (CI : job Node) ; --no-front : empaquette les remotes déjà construits.
# Le remote Angular du plugin est le projet frontend « plugin-<nom> » s'il existe (imperium-media → plugin-media).
# Prérequis : tools/core.sh (icc-sdk) et npm ci dans frontend/.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"
OUT="$ROOT/dist"
FRONT=yes
ARGS=()
while [[ $# -gt 0 ]]; do
  case "$1" in
    -o) OUT="$(mkdir -p "$2" && cd "$2" && pwd)"; shift 2 ;;
    --front-only) FRONT=only; shift ;;
    --no-front) FRONT=no; shift ;;
    *) ARGS+=("$1"); shift ;;
  esac
done
[[ ${#ARGS[@]} -gt 0 ]] || { echo "Usage : tools/build.sh <plugin…|all> [-o dossier]" >&2; exit 1; }
if [[ "${ARGS[0]}" == "all" ]]; then
  ARGS=(); for d in plugins/*/plugin.json; do ARGS+=("$(basename "$(dirname "$d")")"); done
fi
mkdir -p "$OUT"
manifest() { node -e 'process.stdout.write(String(JSON.parse(require("fs").readFileSync(process.argv[1]))[process.argv[2]]))' "$1" "$2"; }

for arg in "${ARGS[@]}"; do
  dir="$arg"
  if [[ ! -f "plugins/$dir/plugin.json" ]]; then
    dir=""
    for m in plugins/*/plugin.json; do [[ "$(manifest "$m" id)" == "$arg" ]] && dir="$(basename "$(dirname "$m")")"; done
    [[ -n "$dir" ]] || { echo "Plugin inconnu : $arg" >&2; exit 1; }
  fi
  id="$(manifest "plugins/$dir/plugin.json" id)"
  version="$(manifest "plugins/$dir/plugin.json" version)"
  project="plugin-${dir#imperium-}"
  zip="$OUT/$id-$version.zip"
  if [[ -d "frontend/projects/$project" ]]; then
    [[ "$FRONT" == no ]] || (cd frontend && npx ng build "$project")
    [[ "$FRONT" == only ]] && continue
    php tools/pack-plugin.php "plugins/$dir" "frontend/dist/$project/browser" -o "$zip" --lock frontend/package-lock.json
  elif [[ "$FRONT" != only ]]; then
    php tools/pack-plugin.php "plugins/$dir" -o "$zip"
  fi
done
