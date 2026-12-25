#!/bin/bash
# Starts the web container of one version with 2 CPUs and 1 GB, and waits for /up.
#   bench/run.sh go 18080 [database|cookie]
# OCTANE=4 runs the PHP image under Laravel Octane (FrankenPHP worker mode) with 4 workers.
# SYNC=normal also sets SQLite's synchronous=NORMAL in PHP and Go (Rust uses it already).
set -e
name=$1; port=$2; session=${3:-}
args=(--cpus 2 --memory 1g -p "$port:8080" -v "markly-bench-$name:/app/storage"
  -e "APP_KEY=base64:$(head -c 32 /dev/urandom | base64)" -e "APP_URL=http://127.0.0.1:$port" -e RUN_MIGRATIONS=1)
[ -n "$session" ] && args+=(-e "SESSION_DRIVER=$session")
if [ "$SYNC" = normal ]; then
  [[ "$name" == php* ]] && args+=(-e DB_SYNCHRONOUS=normal)
  [ "$name" = go ] && args+=(-e "DATABASE_URL=sqlite:storage/database.sqlite?_pragma=synchronous(normal)")
fi
podman rm -f "markly-bench-$name" >/dev/null 2>&1 || true
podman volume rm -f "markly-bench-$name" >/dev/null 2>&1 || true
start=$(date +%s%N)
cmd=()
[ -n "$OCTANE" ] && cmd=(php artisan octane:frankenphp --host=0.0.0.0 --port=8080 "--workers=$OCTANE")
podman run -d --name "markly-bench-$name" "${args[@]}" "markly-$name" "${cmd[@]}" >/dev/null
until curl -sf -o /dev/null "http://127.0.0.1:$port/up"; do sleep 0.05; done
echo "$name answered /up after $(( ($(date +%s%N) - start) / 1000000 )) ms"
