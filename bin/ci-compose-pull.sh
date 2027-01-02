#!/bin/bash
set -euo pipefail

compose=(docker compose)
while [ "$#" -gt 0 ] && [ "$1" != '--' ]; do
    compose+=("$1")
    shift
done
if [ "$#" -eq 0 ]; then
    echo 'Usage: bin/ci-compose-pull.sh [compose options] -- [services]' >&2
    exit 64
fi
shift

output="$(mktemp)"
trap 'rm -f "$output"' EXIT
transient='unexpected status from (GET|HEAD) request to https?://[^[:space:]]+/v2/[^[:space:]]*: (502 Bad Gateway|503 Service Unavailable|504 Gateway Timeout)([[:space:]]|$)'

for attempt in 1 2 3; do
    status=0
    "${compose[@]}" pull --ignore-buildable --policy missing "$@" >"$output" 2>&1 || status=$?
    cat "$output" >&2
    if [ "$status" -eq 0 ]; then
        exit 0
    fi
    if [ "$attempt" -eq 3 ]; then
        exit "$status"
    fi
    verified=0
    while IFS= read -r line || [ -n "$line" ]; do
        if [[ "$line" =~ $transient ]]; then
            verified=1
        elif printf '%s\n' "$line" | grep -Eiq 'error|failed|unauthorized|denied|manifest unknown|no such host|no space left'; then
            exit "$status"
        fi
    done <"$output"
    if [ "$verified" -ne 1 ]; then
        exit "$status"
    fi
    echo "Registry returned a transient HTTP error; retrying only the image pull in 5 seconds (attempt $((attempt + 1)) of 3)." >&2
    sleep 5
done
