#!/usr/bin/env bash
# Vérifications des plugins (CI et local) : tools/check.sh [php|front|i18n|all]
# Prérequis : tools/core.sh --php, npm ci dans frontend/.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"
CORE="$(cat .core-dir 2>/dev/null || true)"
[[ -n "$CORE" ]] || { echo "Lancez d'abord tools/core.sh --php" >&2; exit 1; }
export ICC_CORE_DIR="$CORE"
BIN="$CORE/backend/vendor/bin"
what="${1:-all}"

if [[ "$what" == php || "$what" == all ]]; then
  "$BIN/phpunit" -c phpunit.xml.dist
  "$BIN/phpstan" analyse --no-progress -c phpstan.dist.neon --memory-limit=1G
  "$BIN/php-cs-fixer" fix --dry-run --diff
fi
if [[ "$what" == front || "$what" == all ]]; then
  (cd frontend && npx ng lint)
fi
if [[ "$what" == i18n || "$what" == all ]]; then
  tools/i18n/extract-all.sh --check
fi
