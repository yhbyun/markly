#!/bin/bash
# Sends load with hey (github.com/rakyll/hey) to /up, the share page and the bookmark API.
#   bench/load.sh go 18080
set -e
name=$1; port=$2; base=http://127.0.0.1:$port; out=$(dirname "$0")/out/$port
cookie=$(cat "$out/cookie"); share=$(cat "$out/share-path")
run() {
  local label=$1 duration=$2; shift 2
  hey -z 5s -c 50 "$@" >/dev/null   # warm up
  hey -z "$duration" -c 50 "$@" > "$out/$label.txt"
  printf '%-5s %-6s %10s req/s  p50 %ss  p99 %ss  %s\n' "$name" "$label" \
    "$(awk '/Requests\/sec/ {printf "%.0f", $2}' "$out/$label.txt")" \
    "$(awk '/50%% in/ {print $3}' "$out/$label.txt")" "$(awk '/99%% in/ {print $3}' "$out/$label.txt")" \
    "$(sed -n '/Status code/,/^$/p' "$out/$label.txt" | tail -n +2 | tr -s ' ' | tr '\n' ' ')"
}
run up 6s "$base/up"   # hey keeps at most 1,000,000 results, so this one runs shorter
run share 20s "$base$share"
run api 20s -H "$cookie" -H 'Accept: application/json' "$base/api/bookmarks"
podman stats --no-stream --format "{{.Name}} {{.MemUsage}}" "markly-bench-$name"
