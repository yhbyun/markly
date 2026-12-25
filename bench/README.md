# Load test

The numbers in part 10 of the series came from these scripts. Each version runs as one web container
with 2 CPUs and 1 GB (no queue worker, no scheduler), on the same machine as the load generator.

Needs podman, curl, python3 and [hey](https://github.com/rakyll/hey).

```shell
podman build -t markly-go go/          # and php/, rust/
bench/run.sh go 18080                  # optional third argument: SESSION_DRIVER (database, cookie)
bench/seed.sh 18080                    # a user, 50 bookmarks, one shared
bench/load.sh go 18080                 # /up, the share page, GET /api/bookmarks; 50 connections
```

`SYNC=normal bench/run.sh ...` sets SQLite's `synchronous` to `NORMAL` in PHP and Go, which Rust uses
by default. `OCTANE=4 bench/run.sh php-octane 18080` starts the PHP image under Laravel Octane
(FrankenPHP worker mode) with 4 workers; build it with `podman build -t markly-php-octane php/`. Remove the containers with `podman rm -f markly-bench-go` (and the volume of the same name).
