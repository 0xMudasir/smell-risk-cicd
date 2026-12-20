#!/usr/bin/env bash
# Check the CORS rules of the PHP API and send one prediction through it.
# Usage: scripts/cors-check.sh [api_url] [allowed_origin]
set -euo pipefail

API="${1:-http://localhost:8000}"
ALLOWED="${2:-http://localhost:4200}"
DISALLOWED="http://evil.example"
failures=0

# python on Windows, python3 on Linux. The call skips the Windows Store placeholder.
for candidate in python python3; do
  if "$candidate" -c '' 2>/dev/null; then PY="$candidate"; break; fi
done
: "${PY:?Python 3 is needed to build the example request}"

# check <name> <expected allow-origin value, empty for none> <expected status> <curl args...>
check() {
  local name="$1" expected="$2" status="$3"; shift 3
  local headers origin code
  # Keep only the header block (everything before the first empty line).
  headers="$(curl -sS -i "$@" | tr -d '\r' | awk '/^$/ {body=1} !body')" || { echo "FAIL  $name: no answer"; exit 1; }
  code="$(awk 'NR==1 {print $2}' <<<"$headers")"
  origin="$(awk -F': ' 'tolower($1)=="access-control-allow-origin" {print $2}' <<<"$headers")"
  if [[ "$origin" == "$expected" && "$code" == "$status" ]]; then
    echo "PASS  $name: status $code, allow-origin '${origin:-none}'"
  else
    echo "FAIL  $name: status $code (expected $status), allow-origin '${origin:-none}' (expected '${expected:-none}')"
    failures=$((failures + 1))
  fi
}

preflight=(-X OPTIONS -H 'Access-Control-Request-Method: POST' -H 'Access-Control-Request-Headers: content-type')
body="$(curl -sSf "$API/api/schema" | "$PY" -c '
import json, sys
print(json.dumps({"metrics": {f["name"]: f["median"] for f in json.load(sys.stdin)["features"]}}))')"

echo "API $API"
check "preflight, allowed origin"    "$ALLOWED" 204 "${preflight[@]}" -H "Origin: $ALLOWED" "$API/api/predict"
check "preflight, disallowed origin" ""         204 "${preflight[@]}" -H "Origin: $DISALLOWED" "$API/api/predict"
check "GET, allowed origin"          "$ALLOWED" 200 -H "Origin: $ALLOWED" "$API/api/health"
check "GET, disallowed origin"       ""         200 -H "Origin: $DISALLOWED" "$API/api/health"
check "POST predict, allowed origin" "$ALLOWED" 200 -H "Origin: $ALLOWED" \
      -H 'Content-Type: application/json' --data "$body" "$API/api/predict"

if [[ "$failures" -gt 0 ]]; then echo "$failures check(s) failed"; exit 1; fi
echo "All CORS checks passed"
