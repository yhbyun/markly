#!/bin/bash
# Signs up, saves 50 bookmarks (the store route allows 60 a minute) and shares one.
# Leaves the session cookie and the share path in bench/out/PORT/.
#   bench/seed.sh 18080
set -e
port=$1; base=http://127.0.0.1:$port; out=$(dirname "$0")/out/$port; jar=$out/jar
mkdir -p "$out"; : > "$jar"
xsrf() { python3 -c "import sys, urllib.parse
for line in open(sys.argv[1]):
    f = line.rstrip('\n').split('\t')
    if len(f) == 7 and f[5] == 'XSRF-TOKEN': print(urllib.parse.unquote(f[6]))" "$jar" | tail -1; }
post() { curl -s -c "$jar" -b "$jar" -H "X-XSRF-TOKEN: $(xsrf)" "$@"; }

curl -s -c "$jar" -b "$jar" -o /dev/null "$base/signup"
post -o /dev/null -H 'X-Inertia: true' --data-urlencode name=Bench \
  --data-urlencode email=bench@example.com --data-urlencode password=long-enough-pass "$base/signup"
for i in $(seq 1 50); do
  post -o "$out/bookmark.json" -H 'Content-Type: application/json' -H 'Accept: application/json' \
    -d "{\"url\":\"https://example.com/post-$i\",\"title\":\"Post $i\",\"tags\":[\"laravel\",\"tag-$((i % 10))\"]}" \
    "$base/api/bookmarks"
done
id=$(python3 -c "import json, sys; print(json.load(open(sys.argv[1]))['id'])" "$out/bookmark.json")
post -o "$out/share.json" -X PATCH -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"isPublic":true}' "$base/api/bookmarks/$id"
python3 -c "import json, sys; print(json.load(open(sys.argv[1]))['shareUrl'])" "$out/share.json" > "$out/share-path"
python3 - "$jar" > "$out/cookie" <<'PY'
import sys
pairs = []
for line in open(sys.argv[1]):
    line = line.removeprefix('#HttpOnly_')
    f = line.rstrip('\n').split('\t')
    if not line.startswith('#') and len(f) == 7:
        pairs.append(f'{f[5]}={f[6]}')
print('Cookie: ' + '; '.join(pairs))
PY
echo "seeded: share page $(cat "$out/share-path")"
