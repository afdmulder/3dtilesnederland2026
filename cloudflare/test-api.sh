#!/usr/bin/env bash
# Read-only smoke tests; never print API keys or request URLs.
set -eu
cd "$(dirname "$0")"
if [[ -f ../.env ]]; then source ../.env; fi
BASE_URL=${TILESETS_API_BASE_URL:-https://api-test.3dtiles.nl}
[[ "$BASE_URL" == https://api-test.3dtiles.nl ]] || { echo 'Only the test endpoint is supported.'; exit 1; }
for key in "${TILESETS_API_KEY:-}" "${CUSTOMER_API_KEY:-}"; do
  [[ "$key" =~ ^[A-Za-z0-9_-]{22}$ ]] || { echo 'Configure both API keys in .env or environment.'; exit 1; }
done
[[ "$TILESETS_API_KEY" != "$CUSTOMER_API_KEY" ]] || { echo 'Use two distinct keys.'; exit 1; }
fail=0
check() {
  local label=$1 expected=$2 key=$3 path=$4 origin=$5 method=${6:-GET} actual
  local args=()
  [[ -z "$origin" ]] || args+=(-H "Origin: $origin")
  [[ "$method" != HEAD ]] || args+=(--head)
  if actual=$(curl -s --max-time 30 -o /dev/null -w '%{http_code}' ${args[@]+"${args[@]}"} "$BASE_URL/v1/$key/$path"); then
    if [[ "$actual" == "$expected" ]]; then printf 'PASS %s (%s)\n' "$label" "$actual"; else printf 'FAIL %s (expected %s, got %s)\n' "$label" "$expected" "$actual"; fail=1; fi
  else printf 'FAIL %s (network error)\n' "$label"; fail=1; fi
}
check 'Customer allowed origin' 200 "$CUSTOMER_API_KEY" ommoord/tileset.json https://sandcastle.cesium.com
check 'Customer forbidden origin' 403 "$CUSTOMER_API_KEY" ommoord/tileset.json https://3dcitytour.nl
check 'Customer forbidden localhost' 403 "$CUSTOMER_API_KEY" ommoord/tileset.json http://localhost:5173
check 'Customer forbidden dataset' 403 "$CUSTOMER_API_KEY" gebouwen/tileset.json https://sandcastle.cesium.com
check 'Original customer' 200 "$TILESETS_API_KEY" ommoord/tileset.json https://3dcitytour.nl
check 'Missing origin' 403 "$CUSTOMER_API_KEY" ommoord/tileset.json ''
check 'Invalid key format' 401 invalid ommoord/tileset.json https://sandcastle.cesium.com
check 'Subtree HEAD' 200 "$CUSTOMER_API_KEY" ommoord/subtrees/0_0_0.subtree https://sandcastle.cesium.com HEAD
exit "$fail"
