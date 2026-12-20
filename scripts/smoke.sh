#!/usr/bin/env bash
# Check a running deployment from the outside, through the web app's address only.
# Usage: scripts/smoke.sh [base_url]      e.g. scripts/smoke.sh http://localhost:8080
set -euo pipefail

BASE="${1:-http://localhost:8080}"
BASE="${BASE%/}"

# python on Windows, python3 on Linux. The call skips the Windows Store placeholder.
for candidate in python python3; do
  if "$candidate" -c '' 2>/dev/null; then PY="$candidate"; break; fi
done
: "${PY:?Python 3 is needed to read the JSON answers}"

fail() { echo "FAIL  $1"; exit 1; }
fetch() { curl -sSf -m 20 "$@"; }
# read_json <python expression over d>: prints the value, fails when it is false
read_json() { "$PY" -c "import json, sys; d = json.load(sys.stdin); v = $1; print(v); sys.exit(not v)"; }

echo "Smoke test of $BASE"

page="$(fetch "$BASE/")" || fail "the app does not answer"
grep -q '<app-root' <<<"$page" || fail "/ does not return the app"
echo "PASS  / returns the app"

health="$(fetch "$BASE/api/health")" || fail "health does not answer 200"
read_json "d['status'] == 'ok' and d['model_loaded'] and d['db'] == 'ok'" <<<"$health" >/dev/null || fail "health: $health"
echo "PASS  health ok, model loaded, database ok"

schema="$(fetch "$BASE/api/schema")" || fail "the schema does not load"
echo "PASS  schema has $(read_json "len(d['features'])" <<<"$schema") features"

body="$("$PY" -c "import json, sys
print(json.dumps({'metrics': {f['name']: f['median'] for f in json.load(sys.stdin)['features']}}))" <<<"$schema")"
result="$(fetch -H 'Content-Type: application/json' --data "$body" "$BASE/api/predict")" || fail "predict does not answer 200"
echo "PASS  predict with the schema medians: $(read_json "d['risk_tier'] in ('low', 'elevated', 'critical') and f\"{d['risk_tier']}, probability {d['probability']}\"" <<<"$result")"

history="$(fetch "$BASE/api/history")" || fail "the history does not load"
id="$(read_json "d['request_id']" <<<"$result")"
read_json "any(i['request_id'] == '$id' for i in d['items'])" <<<"$history" >/dev/null || fail "the prediction is not in the history"
echo "PASS  history has $(read_json "d['count']" <<<"$history") row(s), including this prediction"

echo "Smoke test passed"
