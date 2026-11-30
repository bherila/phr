#!/usr/bin/env bash

set -euo pipefail

script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
readonly script_dir
readonly verifier="$script_dir/verify-phr-candidate.sh"
test_root="$(mktemp -d)"
readonly test_root
trap 'rm -rf "$test_root"' EXIT

export HOME="$test_root/home"
candidate_path='.deployments/phr-laravel/releases/candidate'
stable_path='phr-laravel'
candidate_root="$HOME/$candidate_path"
stable_root="$HOME/$stable_path"
mkdir -p "$candidate_root" "$stable_root"
touch "$candidate_root/artisan" "$stable_root/artisan"
readonly digest='base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='
printf 'APP_KEY=synthetic-app-key\nAGENT_API_MUTATION_DIGEST_KEY=%s\n' "$digest" >"$candidate_root/.env"
cp "$candidate_root/.env" "$stable_root/.env"

fake_php="$test_root/php"
cat >"$fake_php" <<'SCRIPT'
#!/usr/bin/env bash
set -euo pipefail
if [[ "${1:-}" == '-d' ]]; then
    shift 2
fi
if [[ "${1:-}" == '-r' ]]; then
    printf '1G'
    exit 0
fi
[[ "${1:-}" == artisan ]] || exit 2
case "${2:-}" in
    schedule:list)
        printf '%s\n' \
            'genai:requeue-stale' \
            'phr:dicom:gc' \
            'phr:exports:purge' \
            'phr:native-backups:purge' \
            'phr:deleted-records:purge' \
            'phr:access-events:prune' | grep -Fxv "${PHR_TEST_SCHEDULE_OMIT:-none}"
        ;;
    config:show)
        printf 'queue.default ................................ database\n'
        ;;
    phr:queue:audit)
        printf 'queue-audit driver=database retry_after=%s pending_total=0 failed_total=0\n' "${PHR_TEST_RETRY_AFTER:-3660}"
        ;;
    phr:agent-api:verify-oauth-keys) ;;
    bherila-auth:provider-identity-cutover)
        [[ "${3:-}" == check ]] || exit 2
        exit "${PHR_TEST_CUTOVER_CHECK_STATUS:-0}"
        ;;
    about)
        routes=false events=false
        [[ -f "$PHR_TEST_CACHE_DIR/routes" ]] && routes=true
        [[ -f "$PHR_TEST_CACHE_DIR/events" ]] && events=true
        printf '{"cache":{"config":true,"events":%s,"routes":%s,"views":true}}\n' "$events" "$routes"
        ;;
    route:cache)
        printf 'route:cache\n' >>"$PHR_TEST_CACHE_DIR/calls"
        [[ "${PHR_TEST_ROUTE_CACHE_STATUS:-0}" == 0 ]] || exit "$PHR_TEST_ROUTE_CACHE_STATUS"
        touch "$PHR_TEST_CACHE_DIR/routes"
        ;;
    event:cache)
        printf 'event:cache\n' >>"$PHR_TEST_CACHE_DIR/calls"
        touch "$PHR_TEST_CACHE_DIR/events"
        ;;
    route:list)
        routes='[{"uri":"up"}]'
        printf '%s\n' "${PHR_TEST_ROUTE_LIST:-$routes}"
        ;;
    *) exit 2 ;;
esac
SCRIPT
chmod +x "$fake_php"

export PHR_TEST_CACHE_DIR="$test_root/cache"
reset_caches() {
    rm -rf "$PHR_TEST_CACHE_DIR"
    mkdir -p "$PHR_TEST_CACHE_DIR"
    touch "$PHR_TEST_CACHE_DIR/calls"
}
reset_caches

# A candidate the deployment left without route and event caches gets both (#471).
"$verifier" "$candidate_path" "$fake_php" "$stable_path" >/dev/null
[[ -f "$PHR_TEST_CACHE_DIR/routes" && -f "$PHR_TEST_CACHE_DIR/events" ]] || {
    echo 'Expected the candidate verifier to cache routes and events.' >&2; exit 1;
}

# A candidate that already has them is left as it is.
: >"$PHR_TEST_CACHE_DIR/calls"
"$verifier" "$candidate_path" "$fake_php" "$stable_path" >/dev/null
[[ ! -s "$PHR_TEST_CACHE_DIR/calls" ]] || {
    echo 'Expected existing route and event caches to be left alone.' >&2; exit 1;
}

# A candidate whose routes cannot be cached fails before selection.
reset_caches
if PHR_TEST_ROUTE_CACHE_STATUS=1 "$verifier" "$candidate_path" "$fake_php" "$stable_path" >/dev/null 2>&1; then
    echo 'Expected a candidate whose routes cannot be cached to fail.' >&2
    exit 1
fi

# So does a route cache that loads no routes.
reset_caches
if PHR_TEST_ROUTE_LIST='[]' "$verifier" "$candidate_path" "$fake_php" "$stable_path" >/dev/null 2>&1; then
    echo 'Expected an empty route cache to fail.' >&2
    exit 1
fi
reset_caches

# A schedule without the deleted-record purge (#469) fails.
if PHR_TEST_SCHEDULE_OMIT='phr:deleted-records:purge' "$verifier" "$candidate_path" "$fake_php" "$stable_path" >/dev/null 2>&1; then
    echo 'Expected a schedule missing phr:deleted-records:purge to fail.' >&2
    exit 1
fi
reset_caches

printf 'APP_KEY=synthetic-app-key\nAGENT_API_MUTATION_DIGEST_KEY=base64:BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB=\n' >"$candidate_root/.env"
if "$verifier" "$candidate_path" "$fake_php" "$stable_path" >/dev/null 2>&1; then
    echo 'Expected a candidate digest-key mismatch to fail.' >&2
    exit 1
fi
cp "$stable_root/.env" "$candidate_root/.env"

printf 'APP_KEY=synthetic-app-key\n' >"$stable_root/.env"
"$verifier" "$candidate_path" "$fake_php" "$stable_path" >/dev/null
printf 'APP_KEY=synthetic-app-key\nAGENT_API_MUTATION_DIGEST_KEY=malformed\n' >"$stable_root/.env"
if "$verifier" "$candidate_path" "$fake_php" "$stable_path" >/dev/null 2>&1; then
    echo 'Expected a malformed selected digest key to fail.' >&2
    exit 1
fi
printf 'APP_KEY=synthetic-app-key\nAGENT_API_MUTATION_DIGEST_KEY=%s\n' "$digest" >"$stable_root/.env"

export PHR_TEST_CUTOVER_CHECK_STATUS=1
if "$verifier" "$candidate_path" "$fake_php" "$stable_path" >/dev/null 2>&1; then
    echo 'Expected a configuration that disagrees with the recorded provider identity cutover to fail.' >&2
    exit 1
fi
unset PHR_TEST_CUTOVER_CHECK_STATUS

export PHR_TEST_RETRY_AFTER=3600
if "$verifier" "$candidate_path" "$fake_php" "$stable_path" >/dev/null 2>&1; then
    echo 'Expected an unsafe queue retry_after to fail.' >&2
    exit 1
fi

echo 'verify PHR candidate tests passed'
