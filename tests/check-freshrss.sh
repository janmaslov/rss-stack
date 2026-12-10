#!/usr/bin/env bash
set -euo pipefail

root=$(cd "$(dirname "$0")/.." && pwd)
engine=${CONTAINER_ENGINE:-docker}
image=${1:-docker.io/freshrss/freshrss:latest}
classifier=${LLM_EXTENSION_DIR:-$root/.build/xExtension-LlmClassification}
baseline=${LLM_BASELINE_DIR:-$classifier}
for dir in "$classifier" "$baseline"; do
    [[ -f "$dir/metadata.json" ]] || { echo "Missing LLM Classification extension at $dir" >&2; exit 2; }
done
[[ -f "$root/xExtension-RssCuration/vendor/autoload.php" ]] || { echo "Install the locked Composer dependencies as described in docs/maintenance.md." >&2; exit 2; }

container=$("$engine" create --network none \
    -e CRON_MIN= -e 'INTERNAL_HOST_ALLOWLIST=127.0.0.1:8190 127.0.0.1:8189' \
    -e CRAWL4AI_URL=http://127.0.0.1:8190 -e LLAMA_URL=http://127.0.0.1:8190 \
    -e CRAWL4AI_API_TOKEN=fixture-token \
    -e 'FRESHRSS_INSTALL=--default-user tester --db-type sqlite --api-enabled --base-url http://127.0.0.1' \
    -e 'FRESHRSS_USER=--user tester --password isolated-test --api-password reader-test --no-default-feeds' "$image")
trap '"$engine" rm -fv "$container" >/dev/null' EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
echo "Testing $image ($("$engine" inspect --format '{{.Image}}' "$container"))"

extensions=/var/www/FreshRSS/extensions
"$engine" cp "$root/xExtension-RssCuration" "$container:$extensions/xExtension-RssCuration"
"$engine" cp "$baseline" "$container:$extensions/xExtension-LlmClassification"
"$engine" cp "$root/decision-adapter" "$container:/opt/rss-curation"
"$engine" cp "$root/decision-adapter/apache.conf" "$container:/etc/apache2/conf-enabled/rss-curation.conf"
"$engine" cp "$root/tests" "$container:/tmp/curation-tests"
"$engine" start "$container" >/dev/null
"$engine" exec "$container" mkdir -p /opt/rss-curation/v1/chat
"$engine" exec "$container" mv /opt/rss-curation/decision.php /opt/rss-curation/v1/chat/completions
start_fixture() {
    "$engine" exec -d --user www-data "$container" php -S 127.0.0.1:8190 /tmp/curation-tests/fixture.php >/dev/null
    if ! "$engine" exec "$container" php -r '
    for ($n = 0; $n < 30; $n++) {
        if (@file_get_contents("http://127.0.0.1:8190/ready") === "Ready"
            && @file_get_contents("http://127.0.0.1/i/") !== false) exit(0);
        sleep(1);
    }
    exit(1);'; then
        "$engine" logs "$container" >&2
        exit 1
    fi
}
start_fixture
"$engine" exec --user www-data "$container" php /tmp/curation-tests/compatibility.php
# Set LLM_BASELINE_DIR to the unmodified upstream directory for a code upgrade
# over the populated account. Otherwise exercise the fork's single-output defaults.
if [[ ! "$baseline" -ef "$classifier" ]]; then
    "$engine" cp "$classifier" "$container:/tmp/curation-fork"
    "$engine" exec "$container" mv "$extensions/xExtension-LlmClassification" /tmp/curation-upstream
    "$engine" exec "$container" mv /tmp/curation-fork "$extensions/xExtension-LlmClassification"
    "$engine" restart "$container" >/dev/null
    start_fixture
fi
"$engine" exec --user www-data "$container" php /tmp/curation-tests/multi-output.php
"$engine" exec --user www-data "$container" php /tmp/curation-tests/editor-http.php

# Exercise onboarding against the candidate fork, including a repeat after a user edit.
"$engine" cp "$root/install" "$container:/tmp/curation-install"
"$engine" exec --user www-data "$container" php cli/create-user.php --user onboarding --no-default-feeds
"$engine" exec --user www-data "$container" php /tmp/curation-install/configure-reader.php onboarding
"$engine" exec --user www-data "$container" sh -ec '
    prompt=data/users/onboarding/extensions/LlmClassification/prompt.md
    test "$(cat /tmp/curation-install/starting-prompt.txt)" = "$(cat "$prompt")"
    sed -i "1cKeep: The article reports on open source software." "$prompt"
    before=$(sha256sum "$prompt")
    php /tmp/curation-install/configure-reader.php onboarding
    test "$before" = "$(sha256sum "$prompt")"
'
echo "PASS  first-run setup installs the starter prompt and preserves subsequent reader edits"
