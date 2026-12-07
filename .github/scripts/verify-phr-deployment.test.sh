#!/usr/bin/env bash

set -euo pipefail

script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
readonly script_dir
readonly verifier="$script_dir/verify-phr-deployment.sh"
test_root="$(mktemp -d)"
readonly test_root
trap 'rm -rf "$test_root"' EXIT

fake_curl="$test_root/curl"
fake_ssh="$test_root/ssh"
fake_crontab="$test_root/crontab"
ssh_log="$test_root/ssh.log"
curl_log="$test_root/curl.log"

cat >"$fake_curl" <<'SCRIPT'
#!/usr/bin/env bash
set -euo pipefail
headers=/dev/null
body=/dev/null
method=GET
origin=''
url=''
while [[ $# -gt 0 ]]; do
    case "$1" in
        --dump-header) headers="$2"; shift 2 ;;
        --output) body="$2"; shift 2 ;;
        --request) method="$2"; shift 2 ;;
        --header)
            [[ "$2" == 'Origin: '* ]] && origin="${2#Origin: }"
            shift 2
            ;;
        --data) shift 2 ;;
        --retry|--max-time|--write-out) shift 2 ;;
        --silent|--show-error|--retry-all-errors) shift ;;
        http*) url="$1"; shift ;;
        *) shift ;;
    esac
done
printf '%s %s\n' "$method" "$url" >>"$PHR_TEST_CURL_LOG"
status=200
cache='public, max-age=300'
challenge=''
allow_origin=''
payload='{}'
location=''
content_type=''
case "$url" in
    */login)
        status="${PHR_TEST_LOGIN_STATUS:-200}"
        content_type="${PHR_TEST_LOGIN_CONTENT_TYPE:-text/html; charset=UTF-8}"
        ;;
    */build/*)
        status="${PHR_TEST_ASSET_STATUS:-200}"
        case "$url" in
            *.css) content_type="${PHR_TEST_ASSET_CONTENT_TYPE:-text/css}" ;;
            *.js) content_type="${PHR_TEST_ASSET_CONTENT_TYPE:-text/javascript}" ;;
            *) content_type="${PHR_TEST_ASSET_CONTENT_TYPE:-application/octet-stream}" ;;
        esac
        ;;
    */ohif/viewer/dicomjson)
        if [[ "${PHR_TEST_TRANSPORT_FAILURE:-false}" == true ]]; then
            printf 'curl error: https://private.invalid/?token=synthetic-secret\n' >&2
            printf '000'
            exit 28
        fi
        status="${PHR_TEST_VIEWER_STATUS:-302}"
        location="${PHR_TEST_VIEWER_LOCATION:-https://phr.example.test/login}"
        content_type="${PHR_TEST_VIEWER_CONTENT_TYPE:-text/html; charset=UTF-8}"
        payload='synthetic-secret response body'
        ;;
    */ohif/app-config.js)
        status="${PHR_TEST_OHIF_ASSET_STATUS:-200}"
        content_type="${PHR_TEST_OHIF_ASSET_CONTENT_TYPE:-text/javascript}"
        ;;
    */.well-known/oauth-protected-resource/api/v1/mcp)
        payload='{"resource":"https://phr.example.test/api/v1/mcp","authorization_servers":["https://phr.example.test"],"scopes_supported":["mcp:use","genai:read","genai:work"]}'
        [[ -z "${PHR_TEST_MCP_METADATA:-}" ]] || payload="$PHR_TEST_MCP_METADATA"
        ;;
    */.well-known/oauth-protected-resource/api/v1)
        payload='{"resource":"https://phr.example.test/api/v1","authorization_servers":["https://phr.example.test"],"scopes_supported":["genai:read","genai:work"]}'
        [[ -z "${PHR_TEST_METADATA:-}" ]] || payload="$PHR_TEST_METADATA"
        ;;
    */api/v1/capabilities)
        payload='{"api_version":"v1","limits":{"maximum_page_size":100},"oauth":{"authorization_code_pkce":true,"protected_resource_metadata":"https://phr.example.test/.well-known/oauth-protected-resource/api/v1"},"operations":{"mcp.exchange":{"available":true},"genai.queue_status":{"available":true},"genai.requests.claim":{"available":true},"genai.requests.complete":{"available":true},"genai.requests.fail":{"available":true}}}'
        [[ -z "${PHR_TEST_CAPABILITIES:-}" ]] || payload="$PHR_TEST_CAPABILITIES"
        ;;
    */api/v1/genai/queue/status)
        status="${PHR_TEST_QUEUE_STATUS:-401}"
        cache="${PHR_TEST_QUEUE_CACHE:-private, no-store, max-age=0}"
        challenge="${PHR_TEST_QUEUE_CHALLENGE:-Bearer error=\"invalid_token\", error_description=\"Authentication is required.\", resource_metadata=\"https://phr.example.test/.well-known/oauth-protected-resource/api/v1\"}"
        ;;
    */api/v1/mcp)
        if [[ "$method" == OPTIONS && -n "$origin" ]]; then
            status="${PHR_TEST_HOSTILE_STATUS:-204}"
            cache='private, no-store'
            allow_origin="${PHR_TEST_HOSTILE_ALLOW_ORIGIN:-}"
        else
            status="${PHR_TEST_MCP_STATUS:-401}"
            cache='private, no-store, max-age=0'
            challenge="${PHR_TEST_MCP_CHALLENGE:-Bearer error=\"invalid_token\", error_description=\"Authentication is required.\", resource_metadata=\"https://phr.example.test/.well-known/oauth-protected-resource/api/v1/mcp\"}"
        fi
        ;;
esac
{
    if [[ "${PHR_TEST_PREVIOUS_HEADERS:-false}" == true ]]; then
        printf 'HTTP/1.1 503 Previous\r\nCF-Mitigated: challenge\r\nCF-Cache-Status: HIT\r\n\r\n'
    fi
    printf 'HTTP/1.1 %s Synthetic\r\n' "$status"
    printf 'Cache-Control: %s\r\n' "$cache"
    printf 'X-Content-Type-Options: nosniff\r\n'
    [[ -z "$location" ]] || printf 'Location: %s\r\n' "$location"
    [[ -z "$content_type" ]] || printf 'Content-Type: %s\r\n' "$content_type"
    if [[ "$url" == */ohif/viewer/dicomjson ]]; then
        printf 'Set-Cookie: synthetic-secret=session\r\nX-Private-Header: synthetic-secret\r\n'
        [[ -z "${PHR_TEST_CF_MITIGATED:-}" ]] || printf 'CF-Mitigated: %s\r\n' "$PHR_TEST_CF_MITIGATED"
        [[ -z "${PHR_TEST_CF_CACHE_STATUS:-}" ]] || printf 'CF-Cache-Status: %s\r\n' "$PHR_TEST_CF_CACHE_STATUS"
    fi
    [[ -z "$challenge" ]] || printf 'WWW-Authenticate: %s\r\n' "$challenge"
    [[ -z "$allow_origin" ]] || printf 'Access-Control-Allow-Origin: %s\r\n' "$allow_origin"
    printf '\r\n'
} >"$headers"
printf '%s' "$payload" >"$body"
printf '%s' "$status"
SCRIPT
cat >"$fake_ssh" <<'SCRIPT'
#!/usr/bin/env bash
set -euo pipefail
printf '%s\n' "$*" >>"$PHR_TEST_SSH_LOG"
if [[ "${2:-}" == 'crontab -l' ]]; then
    cat "$PHR_TEST_CRONTAB"
elif [[ "${2:-}" == 'if [ -f "$HOME/.config/phr/cron-enabled" ]'* ]]; then
    printf '%s\n' "${PHR_TEST_CRON_GATE:-present}"
else
    input=$(cat)
    if [[ "$input" == *phr_grant_web_server_read* ]]; then echo 'web-server-read-grant' >>"$PHR_TEST_SSH_LOG"; fi
    if [[ "$input" == *ohif_artifact=ok* && "${PHR_TEST_ARTIFACT_FAILURE:-false}" == true ]]; then exit 1; fi
fi
SCRIPT
chmod +x "$fake_curl" "$fake_ssh"

fake_manifest="$test_root/manifest.json"
cat >"$fake_manifest" <<'JSON'
{
    "resources/css/app.css": {
        "file": "assets/app-test123.css",
        "src": "resources/css/app.css",
        "isEntry": true
    },
    "resources/js/phr/pages.tsx": {
        "file": "assets/pages-test456.js",
        "src": "resources/js/phr/pages.tsx",
        "isEntry": true,
        "css": ["assets/pages-test789.css"]
    },
    "resources/js/phr/imaging/explore3d/standalone.tsx": {
        "file": "assets/standalone-testabc.js",
        "src": "resources/js/phr/imaging/explore3d/standalone.tsx",
        "isEntry": true
    },
    "_shared-vendor.js": {
        "file": "assets/vendor-testxyz.js",
        "isEntry": false
    }
}
JSON

# The manifest preflight now also requires every referenced file to exist on
# disk (relative to the manifest's own directory, matching how the real
# verifier resolves public/build/manifest.json against public/build/). The
# non-entry vendor chunk is deliberately left absent: it is never validated
# because it is not isEntry:true.
mkdir -p "$test_root/assets"
: >"$test_root/assets/app-test123.css"
: >"$test_root/assets/pages-test456.js"
: >"$test_root/assets/pages-test789.css"
: >"$test_root/assets/standalone-testabc.js"

export DEPLOY_SSH_TARGET=cpanel-deploy@host.example.test
export DEPLOY_PHP_BINARY=/opt/cpanel/ea-php85/root/usr/bin/php
export DEPLOY_DIR=phr-laravel
export DEPLOY_RELEASE_ID=abcdef123456-42-1
export DEPLOY_CANDIDATE_DIR=phr-laravel
export DEPLOY_SITE_URL=https://phr.example.test
export DEPLOY_SOURCE_COMMIT=abcdef1234567890abcdef1234567890abcdef12
export DEPLOY_LIVE_RELEASE="$DEPLOY_RELEASE_ID"
export DEPLOY_LIVE_COMMIT="$DEPLOY_SOURCE_COMMIT"
export DEPLOY_LIVE_STATE=serving
export PHR_VERIFY_CURL_BIN="$fake_curl"
export PHR_VERIFY_SSH_BIN="$fake_ssh"
export PHR_VERIFY_MANIFEST="$fake_manifest"
export PHR_TEST_CRONTAB="$fake_crontab"
export PHR_TEST_SSH_LOG="$ssh_log"
export PHR_TEST_CURL_LOG="$curl_log"

reset_remote_logs() {
    : >"$ssh_log"
    : >"$curl_log"
}

assert_no_remote_calls() {
    local label="$1"
    if [[ -s "$ssh_log" || -s "$curl_log" ]]; then
        echo "[$label] expected zero SSH/HTTP calls, but got:" >&2
        cat "$ssh_log" "$curl_log" >&2
        exit 1
    fi
}

# shellcheck disable=SC2016 # $HOME must remain literal in the cron fixtures.
printf '%s\n' \
    'MAILTO=owner@example.test' \
    '*/5 * * * * cd "$HOME/phr-laravel" && PHR_CRON_MEMORY_LIMIT=1G /opt/cpanel/ea-php85/root/usr/bin/php -d memory_limit=1G artisan phr:uptime:run-scheduler >> /dev/null 2>&1 # JOB:phr-laravel-scheduler' \
    '*/5 * * * * cd "$HOME/phr-laravel" && PHR_CRON_MEMORY_LIMIT=1G /usr/bin/flock -n "$HOME/phr-laravel/storage/framework/phr-queue-worker.lock" /opt/cpanel/ea-php85/root/usr/bin/php -d memory_limit=1G artisan phr:uptime:run-worker >> /dev/null 2>&1 # JOB:phr-laravel-queue-worker' \
    >"$fake_crontab"

"$verifier" >/dev/null
grep -Fq "$DEPLOY_CANDIDATE_DIR" "$ssh_log"
if grep -Fxq web-server-read-grant "$ssh_log"; then
    echo 'A cPanel host was sent the plain Linux web server ACL grant.' >&2; exit 1
fi
reset_remote_logs
DEPLOY_HOST_PROFILE=linux "$verifier" >/dev/null
grep -Fxq web-server-read-grant "$ssh_log"
if DEPLOY_HOST_PROFILE=other "$verifier" >/dev/null 2>&1; then
    echo 'Unexpected host profile accepted.' >&2; exit 1
fi

for status in 500 302; do
    if PHR_TEST_LOGIN_STATUS="$status" "$verifier" >/dev/null 2>&1; then
        echo "Unexpected login status ${status} accepted." >&2; exit 1
    fi
done
if PHR_TEST_LOGIN_CONTENT_TYPE='application/json' "$verifier" >/dev/null 2>&1; then
    echo 'Unexpected JSON login content type accepted.' >&2; exit 1
fi

if PHR_TEST_ASSET_STATUS=404 "$verifier" >/dev/null 2>&1; then
    echo 'Missing frontend asset accepted.' >&2; exit 1
fi
if PHR_TEST_ASSET_CONTENT_TYPE='text/plain' "$verifier" >/dev/null 2>&1; then
    echo 'Frontend asset with the wrong MIME type accepted.' >&2; exit 1
fi

# --- Manifest preflight: these are LOCAL failures (no network, no SSH) and
# must be caught before the verifier makes a single remote call. The helper
# under test is .github/scripts/verify-frontend-manifest.sh, sourced by
# verify-phr-deployment.sh as its very first check; verify-frontend-manifest.test.sh
# exercises the helper directly. Here we prove the same contract holds
# end-to-end through the real verifier binary, with the fake ssh/curl logs as
# the evidence.
expect_manifest_failure() {
    local label="$1" manifest_file="$2" expected_substring="$3"
    reset_remote_logs
    local output status
    output="$(PHR_VERIFY_MANIFEST="$manifest_file" "$verifier" 2>&1)" && status=0 || status=$?
    assert_no_remote_calls "$label"
    if [[ "$status" == 0 ]]; then
        echo "[$label] expected the verifier to fail but it succeeded." >&2
        exit 1
    fi
    if [[ "$output" != *"$expected_substring"* ]]; then
        echo "[$label] unexpected message: $output" >&2
        exit 1
    fi
    echo "[$label] observed: $output"
}

fixtures="$test_root/manifest-fixtures"
mkdir -p "$fixtures"

# 1. Missing manifest.
expect_manifest_failure 'missing manifest' "$fixtures/does-not-exist.json" 'not found at'

# 2. Malformed JSON.
mkdir -p "$fixtures/malformed"
printf '{not valid json' >"$fixtures/malformed/manifest.json"
expect_manifest_failure 'malformed JSON' "$fixtures/malformed/manifest.json" 'not valid JSON'

# 3. Empty entry set.
mkdir -p "$fixtures/empty"
printf '{"a.tsx":{"file":"assets/a.js","isEntry":false}}' >"$fixtures/empty/manifest.json"
expect_manifest_failure 'empty entry set' "$fixtures/empty/manifest.json" 'no entry points'

# 4. Missing local entry file: valid, safe manifest, but the JS file it
# names was never written into the build tree.
mkdir -p "$fixtures/missing-entry"
printf '{"a.tsx":{"file":"assets/missing.js","isEntry":true}}' >"$fixtures/missing-entry/manifest.json"
expect_manifest_failure 'missing local entry file' "$fixtures/missing-entry/manifest.json" 'missing on disk'

# 5. Missing local CSS: the entry JS exists, but the CSS it pulls in does not.
mkdir -p "$fixtures/missing-css/assets"
: >"$fixtures/missing-css/assets/present.js"
printf '{"a.tsx":{"file":"assets/present.js","isEntry":true,"css":["assets/missing.css"]}}' >"$fixtures/missing-css/manifest.json"
expect_manifest_failure 'missing local CSS' "$fixtures/missing-css/manifest.json" 'missing on disk'

# 6. Absolute path.
mkdir -p "$fixtures/absolute"
printf '{"a.tsx":{"file":"/etc/passwd","isEntry":true}}' >"$fixtures/absolute/manifest.json"
expect_manifest_failure 'absolute path' "$fixtures/absolute/manifest.json" 'unsafe path'

# 7. ".." traversal.
mkdir -p "$fixtures/traversal"
printf '{"a.tsx":{"file":"../../etc/passwd.js","isEntry":true}}' >"$fixtures/traversal/manifest.json"
expect_manifest_failure '.. traversal' "$fixtures/traversal/manifest.json" 'unsafe path'

# 8. Disallowed asset type.
mkdir -p "$fixtures/ext"
printf '{"a.tsx":{"file":"assets/app.map","isEntry":true}}' >"$fixtures/ext/manifest.json"
expect_manifest_failure 'disallowed extension' "$fixtures/ext/manifest.json" 'unexpected asset type'

# 9. The bound is only a bound if something proves it bites. A manifest whose
# entry points outgrow the cap must fail rather than quietly fan out into
# dozens of production requests during a deploy. Every referenced file is
# created so the cap is what actually fires, not an incidental missing file.
mkdir -p "$fixtures/cap/assets"
{
    printf '{'
    for i in $(seq 1 13); do
        [[ "$i" == 1 ]] || printf ','
        printf '"e%s.tsx":{"file":"assets/e%s-test.js","isEntry":true}' "$i" "$i"
        : >"$fixtures/cap/assets/e$i-test.js"
    done
    printf '}\n'
} >"$fixtures/cap/manifest.json"
expect_manifest_failure 'cap exceeded' "$fixtures/cap/manifest.json" 'exceeding the bounded check limit'

for status in 200 301 404 503; do
    if PHR_TEST_VIEWER_STATUS="$status" "$verifier" >/dev/null 2>&1; then
        echo 'Unexpected viewer status accepted.' >&2; exit 1
    fi
done
for location in https://hostile.invalid/login /ohif/ /login?wrong=1; do
    if PHR_TEST_VIEWER_LOCATION="$location" "$verifier" >/dev/null 2>&1; then
        echo 'Unexpected viewer redirect accepted.' >&2; exit 1
    fi
done
if PHR_TEST_ARTIFACT_FAILURE=true "$verifier" >/dev/null 2>&1; then
    echo 'Failed remote OHIF artifact proof accepted.' >&2; exit 1
fi

# Diagnostics preserve strict outcomes and expose only fixed metadata values.
expect_http_failure() {
    local label="$1" expected="$2" output result
    shift 2
    reset_remote_logs
    output="$(env "$@" "$verifier" 2>&1)" && result=0 || result=$?
    [[ "$result" != 0 && "$output" == *"$expected"* ]] || {
        echo "[$label] missing safe failure diagnostic" >&2; exit 1;
    }
    [[ "$output" != *synthetic-secret* && "$output" != *private.invalid* && "$output" != *Set-Cookie* ]] || {
        echo "[$label] private response material appeared in diagnostics" >&2; exit 1;
    }
    [[ ! -s "$ssh_log" ]] || { echo "[$label] failed HTTP checks reached SSH" >&2; exit 1; }
}
expect_http_failure 'edge challenge' \
    'check=ohif status=403 curl_exit=0 content_type=text/html cf_mitigated=challenge cf_cache_status=DYNAMIC' \
    PHR_TEST_VIEWER_STATUS=403 PHR_TEST_CF_MITIGATED=challenge PHR_TEST_CF_CACHE_STATUS=DYNAMIC \
    PHR_TEST_VIEWER_LOCATION='https://private.invalid/?token=synthetic-secret'
expect_http_failure 'HTTP200 remains rejected' \
    'check=ohif status=200 curl_exit=0' PHR_TEST_VIEWER_STATUS=200
expect_http_failure 'unexpected headers redacted' \
    'content_type=other cf_mitigated=other cf_cache_status=other' \
    PHR_TEST_VIEWER_STATUS=503 PHR_TEST_VIEWER_CONTENT_TYPE=synthetic-secret \
    PHR_TEST_CF_MITIGATED=synthetic-secret PHR_TEST_CF_CACHE_STATUS=synthetic-secret
expect_http_failure 'final response block' \
    'cf_mitigated=none cf_cache_status=unavailable' \
    PHR_TEST_VIEWER_STATUS=503 PHR_TEST_PREVIOUS_HEADERS=true
expect_http_failure 'transport failure' \
    'check=ohif status=000 curl_exit=28 content_type=unavailable cf_mitigated=none cf_cache_status=unavailable' \
    PHR_TEST_TRANSPORT_FAILURE=true
expect_http_failure 'strict redirect' \
    'check=ohif status=302 curl_exit=0' \
    PHR_TEST_VIEWER_LOCATION='https://private.invalid/?token=synthetic-secret'
# PHP serves the viewer entrypoint, but the web server serves bundle files
# itself; an untraversable bundle tree surfaces as Laravel's HTML 404.
expect_http_failure 'unreachable OHIF bundle' \
    'check=ohif-asset status=404 curl_exit=0 content_type=text/html' \
    PHR_TEST_OHIF_ASSET_STATUS=404 PHR_TEST_OHIF_ASSET_CONTENT_TYPE='text/html; charset=UTF-8'
if PHR_TEST_OHIF_ASSET_CONTENT_TYPE='text/html; charset=UTF-8' "$verifier" >/dev/null 2>&1; then
    echo 'An OHIF bundle file served as HTML was accepted.' >&2; exit 1
fi
# Successful HTTP followed by a host proof failure must not report an HTTP failure.
host_output="$(PHR_TEST_ARTIFACT_FAILURE=true "$verifier" 2>&1)" && host_status=0 || host_status=$?
[[ "$host_status" != 0 && "$host_output" != *'PHR HTTP verification failed:'* ]] || {
    echo 'Host proof failure was incorrectly labelled as an HTTP failure.' >&2; exit 1;
}

export DEPLOY_CANDIDATE_DIR=.deployments/phr-laravel/releases/abcdef123456-42-1
if "$verifier" >/dev/null 2>&1; then
    echo 'Expected a release-tree live path to fail stable-directory verification.' >&2
    exit 1
fi
export DEPLOY_CANDIDATE_DIR=phr-laravel

export DEPLOY_SSH_TARGET=-V
if "$verifier" >/dev/null 2>&1; then
    echo 'Expected an option-like SSH target to fail verification.' >&2
    exit 1
fi
export DEPLOY_SSH_TARGET=cpanel-deploy@host.example.test

export PHR_TEST_METADATA='{"resource":"https://wrong.example/api/v1","authorization_servers":["https://phr.example.test"],"scopes_supported":["genai:read","genai:work"]}'
if "$verifier" >/dev/null 2>&1; then
    echo 'Expected mismatched protected-resource metadata to fail.' >&2
    exit 1
fi
export PHR_TEST_METADATA='{"resource":"https://phr.example.test/api/v1","authorization_servers":["https://phr.example.test"],"scopes_supported":["mcp:use","genai:read","genai:work"]}'
if "$verifier" >/dev/null 2>&1; then
    echo 'Expected REST metadata offering the MCP connection scope to fail.' >&2
    exit 1
fi
unset PHR_TEST_METADATA

export PHR_TEST_MCP_METADATA='{"resource":"https://phr.example.test/api/v1","authorization_servers":["https://phr.example.test"],"scopes_supported":["mcp:use","genai:read","genai:work"]}'
if "$verifier" >/dev/null 2>&1; then
    echo 'Expected MCP metadata naming the parent resource to fail.' >&2
    exit 1
fi
export PHR_TEST_MCP_METADATA='{"resource":"https://phr.example.test/api/v1/mcp","authorization_servers":["https://phr.example.test"],"scopes_supported":["genai:read","genai:work"]}'
if "$verifier" >/dev/null 2>&1; then
    echo 'Expected MCP metadata without the connection scope to fail.' >&2
    exit 1
fi
unset PHR_TEST_MCP_METADATA

export PHR_TEST_MCP_CHALLENGE='Bearer resource_metadata="https://phr.example.test/.well-known/oauth-protected-resource/api/v1"'
if "$verifier" >/dev/null 2>&1; then
    echo 'Expected an MCP challenge naming the REST metadata to fail.' >&2
    exit 1
fi
export PHR_TEST_MCP_CHALLENGE='Bearer resource_metadata="https://phr.example.test/.well-known/oauth-protected-resource/api/v1/mcp", resource_metadata="https://evil.example/x"'
if "$verifier" >/dev/null 2>&1; then
    echo 'Expected an MCP challenge with two metadata documents to fail.' >&2
    exit 1
fi
unset PHR_TEST_MCP_CHALLENGE

export PHR_TEST_QUEUE_CHALLENGE='Bearer resource_metadata="https://phr.example.test/.well-known/oauth-protected-resource/api/v1/mcp"'
if "$verifier" >/dev/null 2>&1; then
    echo 'Expected a queue challenge naming the MCP metadata to fail.' >&2
    exit 1
fi
export PHR_TEST_QUEUE_CHALLENGE='Basic realm="phr"'
if "$verifier" >/dev/null 2>&1; then
    echo 'Expected a non-Bearer queue challenge to fail.' >&2
    exit 1
fi
unset PHR_TEST_QUEUE_CHALLENGE

export PHR_TEST_CAPABILITIES='{"api_version":"v1","limits":{"maximum_page_size":100},"oauth":{"authorization_code_pkce":false}}'
if "$verifier" >/dev/null 2>&1; then
    echo 'Expected incomplete Agent API capabilities to fail.' >&2
    exit 1
fi
unset PHR_TEST_CAPABILITIES

export PHR_TEST_QUEUE_CACHE='private, max-age=0'
if "$verifier" >/dev/null 2>&1; then
    echo 'Expected a cacheable unauthenticated queue response to fail.' >&2
    exit 1
fi
unset PHR_TEST_QUEUE_CACHE

export PHR_TEST_MCP_STATUS=200
if "$verifier" >/dev/null 2>&1; then
    echo 'Expected an unauthenticated MCP endpoint that returned 200 to fail.' >&2
    exit 1
fi
unset PHR_TEST_MCP_STATUS

export PHR_TEST_HOSTILE_ALLOW_ORIGIN=https://hostile.invalid
if "$verifier" >/dev/null 2>&1; then
    echo 'Expected hostile-origin CORS permission to fail.' >&2
    exit 1
fi
unset PHR_TEST_HOSTILE_ALLOW_ORIGIN

sed -i '/phr-laravel-queue-worker/d' "$fake_crontab"
if "$verifier" >/dev/null 2>&1; then
    echo 'Expected a missing queue-worker cron to fail.' >&2
    exit 1
fi

# Host-owned cron (install-cron false): the host's gated wrapper lines and its marker.
printf '%s\n' \
    '* * * * * PHR_CRON_MEMORY_LIMIT=1G /usr/local/libexec/example-phr-cron scheduler >> /dev/null 2>&1 # JOB:phr-laravel-scheduler' \
    '* * * * * PHR_CRON_MEMORY_LIMIT=1G /usr/local/libexec/example-phr-cron worker >> /dev/null 2>&1 # JOB:phr-laravel-worker' \
    >"$fake_crontab"
if "$verifier" >/dev/null 2>&1; then
    echo 'Expected managed cron expectations to refuse the host-owned lines.' >&2
    exit 1
fi
export DEPLOY_INSTALL_CRON=false DEPLOY_CRON_GATE_FILE=.config/phr/cron-enabled
reset_remote_logs
"$verifier" >/dev/null
grep -Fq '.config/phr/cron-enabled' "$ssh_log"
if PHR_TEST_CRON_GATE=absent "$verifier" >/dev/null 2>&1; then
    echo 'Expected an absent host cron gate to fail.' >&2
    exit 1
fi
if DEPLOY_CRON_GATE_FILE='../escape' "$verifier" >/dev/null 2>&1; then
    echo 'Expected an unsafe cron gate path to fail.' >&2
    exit 1
fi
# shellcheck disable=SC2016 # $HOME must remain literal in the cron fixtures.
printf '%s\n' '*/5 * * * * cd "$HOME/phr-laravel" && /usr/bin/php artisan phr:uptime:run-worker >> /dev/null 2>&1 # JOB:phr-laravel-queue-worker' >>"$fake_crontab"
if "$verifier" >/dev/null 2>&1; then
    echo 'Expected a managed worker beside the host-owned lines to fail.' >&2
    exit 1
fi
unset DEPLOY_INSTALL_CRON DEPLOY_CRON_GATE_FILE

echo 'verify PHR deployment tests passed'
