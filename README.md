# Markly

Markly is a small bookmark app built three times, with the same features and the same React frontend:

| Folder | Stack |
| --- | --- |
| [`php/`](php) | Laravel 13 (PHP), Inertia, Pest |
| [`rust/`](rust) | Laravel Rust 0.5, Inertia |
| [`go/`](go) | Laravel Go 0.5, Inertia |

It is the companion code for the Markly series on [laravelrocks.com](https://laravelrocks.com/tags/markly/) ([Korean](https://laravelrocks.com/ko/tags/markly/)), which compares how the three frameworks handle each feature.

## Tags

Each folder was its own repository before they were merged here, so tags carry the folder name:

- `php/part-03`, `rust/part-03`, `go/part-03`: the code as first written for part 3.
- `rust/upgrade-0.4`, `rust/upgrade-0.5` (and the same for `go/`): framework upgrades.

Fixes found while writing a post land on `main` later, and each folder's `PARTS.md` lists them. The code quoted in a post matches `main` at the time the post was published.

## Running one version

Each folder is a normal app for its framework. Run the commands inside the folder.

- PHP: `composer run setup`, then `composer run dev`.
- Rust and Go: copy `.env.example` to `.env`, then `npm install`, `npm run build`, `laravel key:generate`, `laravel migrate` and `laravel serve`. Without the `laravel` CLI, use `cargo run -- <command>` (Rust) or `go run . <command>` (Go).

See each folder's `PARTS.md` for what every part added.

The load test for the part 10 post is in `bench/` (see `bench/README.md`).
