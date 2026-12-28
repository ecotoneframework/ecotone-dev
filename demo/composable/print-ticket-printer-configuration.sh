#!/bin/bash
# Writes demo/composable/ticket-printer.json again, as the ticket printer prints it itself:
#   demo/composable/print-ticket-printer-configuration.sh   (from the repository root, with the demo running)
# Run it after adding, renaming or removing a handler of the ticket printer, or moving one to another queue. It clears
# ticketing's cache, which keeps the configuration it was built with, so restart ticketing afterwards, and the printer
# when its code changed:
#   docker compose -f demo/docker-compose.yml restart ticket-printer && docker compose -f demo/docker-compose.yml restart ticketing ticketing-worker
# It honours COMPOSE_PROJECT_NAME like demo/docker-compose.yml. The file is replaced only when the printer printed its configuration.
set -euo pipefail
cd "$(dirname "$0")/../.."

compose=(docker compose -f demo/docker-compose.yml)
work="$(mktemp -d demo/composable/.print.XXXXXX)"
trap 'rm -rf "$work"' EXIT

if ! "${compose[@]}" exec -T ticket-printer php bin/console ecotone:composable:config > "$work/ticket-printer.json"; then
    echo "The configuration of ticket-printer could not be printed, and demo/composable/ticket-printer.json is unchanged. Check that the demo is running (docker compose -f demo/docker-compose.yml ps ticket-printer) and that the printer boots: the error above names what stops it, for example a handler that is not #[Asynchronous] on a queue channel." >&2
    exit 1
fi
if [ ! -s "$work/ticket-printer.json" ]; then
    echo "The ticket printer printed an empty configuration, and demo/composable/ticket-printer.json is unchanged. Run docker compose -f demo/docker-compose.yml exec ticket-printer php bin/console ecotone:composable:config to see what it prints." >&2
    exit 1
fi

mv "$work/ticket-printer.json" demo/composable/ticket-printer.json
rm -rf demo/ticketing/var/cache/dev
echo "demo/composable/ticket-printer.json written from the running ticket-printer. Restart the printer when its code changed, then ticketing to read the file: docker compose -f demo/docker-compose.yml restart ticket-printer && docker compose -f demo/docker-compose.yml restart ticketing ticketing-worker"
