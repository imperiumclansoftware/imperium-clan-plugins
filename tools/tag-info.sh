#!/usr/bin/env bash
# Tag de release « <id du plugin>@<version> » (ex. imperium.media@1.3.0) → « <dossier> <id> <version> <prerelease> ».
# Échoue si le plugin est inconnu ou si la version ne correspond pas à son plugin.json : la release publie
# exactement la version du manifeste. prerelease = true pour une version avec suffixe (1.4.0-beta.1).
set -euo pipefail
cd "$(dirname "$0")/.."
tag="${1:?Usage : tools/tag-info.sh <id>@<version>}"
[[ "$tag" =~ ^([a-z0-9][a-z0-9-]*(\.[a-z0-9][a-z0-9-]*)+)@([0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?)$ ]] || { echo "Tag invalide : $tag (attendu <id>@<version>)" >&2; exit 1; }
id="${BASH_REMATCH[1]}"; version="${BASH_REMATCH[3]}"
read_manifest() { node -e 'process.stdout.write(String(JSON.parse(require("fs").readFileSync(process.argv[1]))[process.argv[2]]))' "$1" "$2"; }
for manifest in plugins/*/plugin.json; do
  if [[ "$(read_manifest "$manifest" id)" == "$id" ]]; then
    declared="$(read_manifest "$manifest" version)"
    [[ "$declared" == "$version" ]] || { echo "Le tag annonce $version mais plugin.json déclare $declared" >&2; exit 1; }
    prerelease=false; [[ "$version" == *-* ]] && prerelease=true
    echo "$(basename "$(dirname "$manifest")") $id $version $prerelease"
    exit 0
  fi
done
echo "Plugin inconnu : $id" >&2; exit 1
