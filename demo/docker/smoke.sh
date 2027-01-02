#!/bin/bash
# Smoke test of the whole demo, from a clean stack to a rush whose orders get their tickets:
#   demo/docker/smoke.sh   (from the repository root)
# It honours COMPOSE_PROJECT_NAME and the DEMO_*_PORT variables of demo/docker-compose.yml, and takes the stack down
# with its volumes when it ends; set SMOKE_KEEP_STACK=1 to leave it running. Every wait is bounded, and all of them
# together end within SMOKE_BUDGET_SECONDS (780 by default), so a hang fails with its cause and the container logs
# before the 15-minute job of .github/workflows/demo.yml times out. The rush runs with RUSH_DEADLINE_SECONDS=120 unless
# it is set. DEMO_RUNTIME=swoole runs the applications and Pulse on OpenSwoole instead of FrankenPHP.
set -u
export RUSH_DEADLINE_SECONDS="${RUSH_DEADLINE_SECONDS:-120}"

compose=(docker compose -f demo/docker-compose.yml)
storefront="http://127.0.0.1:${DEMO_STOREFRONT_PORT:-8000}"
ticketing="http://127.0.0.1:${DEMO_TICKETING_PORT:-8001}"
pulse="http://127.0.0.1:${DEMO_PULSE_PORT:-8080}"
jaeger="http://127.0.0.1:${DEMO_JAEGER_PORT:-16686}"
started="$(date +%s)"
budget_ends=$(( started + ${SMOKE_BUDGET_SECONDS:-780} ))

cleanup() {
    if [ "${SMOKE_KEEP_STACK:-}" != "1" ]; then
        "${compose[@]}" down -v > /dev/null 2>&1
    fi
}
fail() {
    echo "DEMO SMOKE FAILED: $1" >&2
    "${compose[@]}" ps --all >&2
    "${compose[@]}" logs --no-color --tail 40 rabbitmq storefront storefront-worker ticketing ticketing-worker ticket-printer pulse 2>&1 | cut -c1-300 >&2
    exit 1
}
step() {
    echo "[demo smoke] $1 after $(( $(date +%s) - started )) s"
}
wait_until() {
    local seconds="$1"
    shift
    local deadline=$(( $(date +%s) + seconds ))
    [ "$deadline" -gt "$budget_ends" ] && deadline="$budget_ends"
    until "$@"; do
        [ "$(date +%s)" -ge "$deadline" ] && return 1
        sleep 2
    done
}
budget_note() {
    [ "$(date +%s)" -ge "$budget_ends" ] && echo " (the smoke's budget of ${SMOKE_BUDGET_SECONDS:-780} seconds ran out)"
}
trap cleanup EXIT

bin/ci-compose-pull.sh -f demo/docker-compose.yml -- || fail "Compose image pull failed"
"${compose[@]}" up -d --build --pull never --wait --wait-timeout 420 || fail "Compose startup failed or exceeded its 420-second health timeout"
step "every container is healthy"

service_connected() {
    curl -s "$pulse/services" | awk -v service="$1" '
        $0 ~ "<tr[^>]* data-service=\"" service "\"" { row = 1 }
        row && /data-status="connected"/ { found = 1 }
        row && /<\/tr>/ { row = 0 }
        END { exit found ? 0 : 1 }'
}
wait_until 45 service_connected ticketing || fail "ticketing is not Connected in Pulse ($pulse/services)$(budget_note)"
wait_until 30 service_connected storefront || fail "storefront is not Connected in Pulse ($pulse/services)$(budget_note)"
step "ticketing and storefront are Connected in Pulse"

doctor_output="$("${compose[@]}" exec -T pulse php bin/console ecotone:pulse:doctor --format json 2>&1)"
licence_check="$(jq -r '.checks[] | select(.name == "licence") | .status' <<<"$doctor_output" 2>/dev/null)"
[ "$licence_check" = "ok" ] || fail "a console process started in the pulse container with docker compose exec has no Ecotone licence: ecotone:pulse:doctor printed $(cut -c1-600 <<<"$doctor_output")"
step "a console process started in the pulse container gets the licence"

responses="$(mktemp -d)"
pulse_answers_whole() {
    local length
    curl -s -D "$responses/headers" -o "$responses/body" "$pulse$1" || fail "Pulse did not answer $1 on the ${DEMO_RUNTIME:-php} runtime"
    grep -q '^HTTP/[0-9.]* 200' "$responses/headers" || fail "Pulse answered $1 with $(head -1 "$responses/headers") on the ${DEMO_RUNTIME:-php} runtime"
    [ -s "$responses/body" ] || fail "Pulse sent $1 with an empty body on the ${DEMO_RUNTIME:-php} runtime"
    length="$(grep -i '^content-length:' "$responses/headers" | tr -dc '0-9')"
    if [ -n "$length" ] && [ "$length" != "$(wc -c < "$responses/body")" ]; then
        fail "Pulse sent $1 with Content-Length $length but $(wc -c < "$responses/body") bytes on the ${DEMO_RUNTIME:-php} runtime"
    fi
}
pulse_answers_whole /services
pulse_asset="$(grep -oE '/assets/[^"]+\.(css|js)' "$responses/body" | head -1)"
[ -n "$pulse_asset" ] || fail "Pulse's /services links no /assets file"
pulse_answers_whole "$pulse_asset"
rm -rf "$responses"
step "Pulse sends /services and $pulse_asset whole on the ${DEMO_RUNTIME:-php} runtime"

concert_id=
concert_on_sale_in_storefront() {
    concert_id="$("${compose[@]}" exec -T postgres psql -U ecotone -d storefront -tAc "SELECT concert_id FROM concerts WHERE artist = 'The Midnight Owls' AND status = 'on_sale'" 2>/dev/null | tr -d '[:space:]')"
    [ -n "$concert_id" ]
}
wait_until 30 concert_on_sale_in_storefront || fail "the seeded concert The Midnight Owls never reached the storefront's catalogue on sale$(budget_note)"
step "the seed is present: The Midnight Owls ($concert_id) is on sale in the storefront"

rush_output="$("${compose[@]}" exec -T storefront php artisan demo:rush "$concert_id" --buyers=20 2>&1)" || fail "demo:rush failed: $rush_output"
rush_id="$(grep -oE 'Started rush [0-9a-f-]{36}' <<<"$rush_output" | cut -d' ' -f3)"
[ -n "$rush_id" ] || fail "demo:rush did not name the rush it started: $rush_output"
step "rush $rush_id started"

rush_state=
rush_has() {
    rush_state="$(curl -s "$storefront/rushes/$rush_id/state.json")"
    jq -e "$1" <<<"$rush_state" > /dev/null 2>&1
}
wait_until 165 rush_has '.finishedAt != null' || fail "rush $rush_id did not finish within its RUSH_DEADLINE_SECONDS=$RUSH_DEADLINE_SECONDS: $rush_state$(budget_note)"
step "rush finished: $(jq -c '{created, held, paying, paid, issued, failed, gaveUp}' <<<"$rush_state")"
wait_until 30 rush_has '.issued >= 1' || fail "no order of rush $rush_id got its tickets issued: $rush_state$(budget_note)"
step "$(jq -r '.issued' <<<"$rush_state") orders of the rush have their tickets issued"

ticket_number=
newest_ticket_has_its_barcode_from_the_ticket_printer() {
    ticket_number="$("${compose[@]}" exec -T postgres psql -U ecotone -d ticketing -tAc "SELECT ticket_number FROM issued_tickets ORDER BY issued_at DESC, ticket_number DESC LIMIT 1" 2>/dev/null | tr -d '[:space:]')"
    [ -n "$ticket_number" ] && curl -s "$ticketing/tickets/$ticket_number" | grep -q 'class="printed-barcode"'
}
wait_until 45 newest_ticket_has_its_barcode_from_the_ticket_printer || fail "the ticket page of the newest ticket ($ticketing/tickets/$ticket_number) shows no barcode from the ticket printer, the composable unit ticketing registers from demo/composable/ticket-printer.json$(budget_note)"
step "ticket $ticket_number has its barcode from the ticket printer"

outages=0
pulse_lists_the_provider_outages_of_the_rush() {
    outages="$(curl -s "$pulse/dead-letters" | grep -oF 'data-failure-class title="App\Payment\PaymentProviderUnavailable"' | wc -l)"
    [ "$outages" -ge 1 ]
}
wait_until 30 pulse_lists_the_provider_outages_of_the_rush || fail "Pulse lists no PaymentProviderUnavailable dead letter of the rush's outage buyers ($pulse/dead-letters)$(budget_note)"
step "Pulse lists $outages PaymentProviderUnavailable dead letters"

traces_across_both_services=0
jaeger_has_a_trace_across_both_services() {
    traces_across_both_services="$(curl -s "$jaeger/api/traces?service=storefront&lookback=1h&limit=1000" | jq '[.data[] | select(([.processes[].serviceName] | index("storefront")) and ([.processes[].serviceName] | index("ticketing")))] | length' 2>/dev/null || echo 0)"
    [ "${traces_across_both_services:-0}" -ge 1 ]
}
wait_until 30 jaeger_has_a_trace_across_both_services || fail "Jaeger has no trace that spans storefront and ticketing ($jaeger)$(budget_note)"
step "Jaeger has $traces_across_both_services traces that span storefront and ticketing"

echo "[demo smoke] OK"
