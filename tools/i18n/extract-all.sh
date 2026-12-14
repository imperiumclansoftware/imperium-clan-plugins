#!/usr/bin/env bash
# Relève les chaînes traduisibles de chaque plugin (ADR 0007 du cœur). Avec --check (CI) : échoue si un
# sources.json n'est pas à jour. Compléter ensuite les i18n/en.json.
set -euo pipefail
cd "$(dirname "$0")/../.."
x() { node tools/i18n/extract.mjs "$@" ${CHECK:-}; }
[[ "${1:-}" == "--check" ]] && CHECK=--check
for manifest in plugins/*/plugin.json; do
  dir="$(dirname "$manifest")"; name="$(basename "$dir")"
  id="$(node -e 'process.stdout.write(JSON.parse(require("fs").readFileSync(process.argv[1])).id)' "$manifest")"
  sources=("$dir/backend/src")
  [[ -d "frontend/projects/plugin-${name#imperium-}/src" ]] && sources+=("frontend/projects/plugin-${name#imperium-}/src")
  x --domain "$id" --manifest "$manifest" --out "$dir/i18n" "${sources[@]}"
done
