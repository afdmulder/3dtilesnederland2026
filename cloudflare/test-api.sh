
#!/usr/bin/env bash

# Read-only smoke tests for Worker v0.3.0.
# Never print API keys or request URLs.

set -eu

cd "$(dirname "$0")"

if [[ -f ../.env ]]; then
    source ../.env
fi

BASE_URL=${TILESETS_API_BASE_URL:-https://api-local.3dtiles.nl}

[[ "$BASE_URL" == https://api-local.3dtiles.nl ]] || {
    echo 'Only the LOCAL endpoint is supported.'
    exit 1
}

for key in \
    "${TILESETS_API_KEY:-}" \
    "${CUSTOMER_API_KEY:-}" \
    "${DATA_API_KEY:-}" \
    "${EXPIRED_API_KEY:-}"; do

    [[ "$key" =~ ^[A-Za-z0-9_-]{22}$ ]] || {
        echo 'Configure all four API keys in .env or environment.'
        exit 1
    }
done

unique_keys=$(printf '%s\n' \
    "$TILESETS_API_KEY" \
    "$CUSTOMER_API_KEY" \
    "$DATA_API_KEY" \
    "$EXPIRED_API_KEY" | sort -u | wc -l)

[[ "$unique_keys" -eq 4 ]] || {
    echo 'Use four distinct API keys.'
    exit 1
}

fail=0
passed=0
failed=0

SANDCASTLE="https://sandcastle.cesium.com"
CITYTOUR="https://3dcitytour.nl"

#--------------------------------------------------
# Execute HTTP test
#--------------------------------------------------

check() {
    local label=$1
    local expected=$2
    local route=$3
    local origin=$4
    local method=${5:-GET}
    local actual

    local args=()

    [[ -z "$origin" ]] || args+=(-H "Origin: $origin")

    case "$method" in
        GET) ;;
        HEAD) args+=(--head) ;;
        *) args+=(-X "$method") ;;
    esac

    if actual=$(printf 'url = "%s/%s"\n' "$BASE_URL" "$route" | curl --config - -s --max-time 30 \
        -o /dev/null \
        -w '%{http_code}' \
        ${args[@]+"${args[@]}"}); then

        if [[ "$actual" == "$expected" ]]; then
            printf 'PASS %s (%s)\n' "$label" "$actual"
            passed=$((passed + 1))
        else
            printf 'FAIL %s (expected %s, got %s)\n' \
                "$label" "$expected" "$actual"

            failed=$((failed + 1))
            fail=1
        fi

    else
        printf 'FAIL %s (network error)\n' "$label"

        failed=$((failed + 1))
        fail=1
    fi
}

#--------------------------------------------------
# LEGACY regression tests
#--------------------------------------------------

echo ""
echo "=== LEGACY ==="

check 'Customer allowed origin' 200 \
    "v1/$CUSTOMER_API_KEY/ommoord/tileset.json" "$SANDCASTLE"

check 'Customer forbidden origin' 403 \
    "v1/$CUSTOMER_API_KEY/ommoord/tileset.json" "$CITYTOUR"

check 'Customer forbidden localhost' 403 \
    "v1/$CUSTOMER_API_KEY/ommoord/tileset.json" "http://localhost:5173"

check 'Customer forbidden dataset' 403 \
    "v1/$CUSTOMER_API_KEY/gebouwen/tileset.json" "$SANDCASTLE"

check 'Original customer' 200 \
    "v1/$TILESETS_API_KEY/ommoord/tileset.json" "$CITYTOUR"

check 'Missing origin' 403 \
    "v1/$CUSTOMER_API_KEY/ommoord/tileset.json" ""

check 'Invalid key format' 401 \
    "v1/invalid/ommoord/tileset.json" "$SANDCASTLE"

check 'Subtree HEAD' 200 \
    "v1/$CUSTOMER_API_KEY/ommoord/subtrees/0_0_0.subtree" \
    "$SANDCASTLE" HEAD

#--------------------------------------------------
# DEMO tests
#--------------------------------------------------

echo ""
echo "=== DEMO ==="

check 'Demo without API key' 200 \
    "demo/ommoord/tileset.json" "$SANDCASTLE"

check 'Demo without origin' 200 \
    "demo/ommoord/tileset.json" ""

check 'Demo arbitrary origin' 200 \
    "demo/ommoord/tileset.json" "https://example.com"

check 'Demo GLB' 200 \
    "demo/ommoord/content/1_0_0.glb" ""

check 'Demo subtree' 200 \
    "demo/ommoord/subtrees/0_0_0.subtree" ""

check 'Demo HEAD' 200 \
    "demo/ommoord/tileset.json" "" HEAD

check 'Demo OPTIONS' 204 \
    "demo/ommoord/tileset.json" "$SANDCASTLE" OPTIONS

check 'Demo missing object' 404 \
    "demo/ommoord/nonexistent.glb" ""

check 'Demo unsupported method' 405 \
    "demo/ommoord/tileset.json" "" POST

check 'Demo unknown dataset' 403 \
    "demo/unknown/tileset.json" ""

for dataset in buildings_nl trees_nl streetlights_nl forests_nl; do
    check "Demo forbidden $dataset" 403 \
        "demo/$dataset/tileset.json" ""
done

#--------------------------------------------------
# DATA authorization tests
#--------------------------------------------------

echo ""
echo "=== DATA ==="

for dataset in buildings_nl trees_nl streetlights_nl forests_nl; do
    check "Customer forbidden $dataset" 403 \
        "v1/$CUSTOMER_API_KEY/$dataset/tileset.json" "$SANDCASTLE"
done

check 'DATA reserved demo dataset' 400 \
    "v1/$CUSTOMER_API_KEY/demo/tileset.json" "$SANDCASTLE"

#--------------------------------------------------
# DATA delivery tests
#--------------------------------------------------

echo ""
echo "=== DATA DELIVERY ==="

for dataset in buildings_nl trees_nl streetlights_nl forests_nl; do

    check "DATA $dataset tileset" 200 \
        "v1/$DATA_API_KEY/$dataset/tileset.json" "$SANDCASTLE"

    check "DATA $dataset GLB" 200 \
        "v1/$DATA_API_KEY/$dataset/content/1_0_0.glb" "$SANDCASTLE"

    check "DATA $dataset subtree" 200 \
        "v1/$DATA_API_KEY/$dataset/subtrees/0_0_0.subtree" "$SANDCASTLE"

done

check 'DATA HEAD' 200 \
    "v1/$DATA_API_KEY/buildings_nl/tileset.json" "$SANDCASTLE" HEAD

check 'DATA OPTIONS' 204 \
    "v1/$DATA_API_KEY/buildings_nl/tileset.json" "$SANDCASTLE" OPTIONS

check 'DATA missing object' 404 \
    "v1/$DATA_API_KEY/buildings_nl/nonexistent.glb" "$SANDCASTLE"

check 'DATA forbidden origin' 403 \
    "v1/$DATA_API_KEY/buildings_nl/tileset.json" "$CITYTOUR"

check 'DATA missing origin' 403 \
    "v1/$DATA_API_KEY/buildings_nl/tileset.json" ""

check 'DATA forbidden legacy dataset' 403 \
    "v1/$DATA_API_KEY/ommoord/tileset.json" "$SANDCASTLE"

#--------------------------------------------------
# Expired API key tests
#--------------------------------------------------

echo ""
echo "=== EXPIRATION ==="

check 'Expired API key GET' 403 \
    "v1/$EXPIRED_API_KEY/buildings_nl/tileset.json" "$SANDCASTLE"

check 'Expired API key HEAD' 403 \
    "v1/$EXPIRED_API_KEY/buildings_nl/tileset.json" "$SANDCASTLE" HEAD

check 'Expired API key OPTIONS' 403 \
    "v1/$EXPIRED_API_KEY/buildings_nl/tileset.json" "$SANDCASTLE" OPTIONS

#--------------------------------------------------
# Summary
#--------------------------------------------------

echo ""
echo "=== SUMMARY ==="
printf 'Passed: %s\n' "$passed"
printf 'Failed: %s\n' "$failed"
printf 'Total:  %s\n' "$((passed + failed))"

exit "$fail"
