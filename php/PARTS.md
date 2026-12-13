# Markly PHP: part notes

One commit and tag per part (`git diff part-0N-1 part-0N`). Notes for writing the posts.

## part-01: app, schema, shared frontend

Docs: Migrations, Eloquent (relationships: one to many, many to many), Factories, Seeding, Inertia (server-side setup), Vite.

- `laravel new --php --database sqlite --phpunit`, no starter kit: the React frontend is shared with the Go and Rust versions
  (copied from `~/work/markly-rust/resources/js`), wired with `inertiajs/inertia-laravel` 3.8 and `@inertiajs/vite`.
- Schema follows the original Markly (users, bookmarks, tags, pivot) in Laravel conventions:
  `timestamps`, `remember_token`, pivot named `bookmark_tag`. Dropped `token_version` (JWT invalidation; sessions don't need it).
  `password` is nullable for Google-only accounts. `thumbnail_status` (none/pending/ready/failed) + `thumbnail_path` replace
  `thumbnail_url` (the URL is derived from the path).
- `user_id` is not fillable: bookmarks and tags are always created through `$user->bookmarks()` / `$user->tags()`.
- Shared props match `SharedProps` in `resources/js/types.ts`: `name`, `auth.user` (`User::summary()`), `googleClientId`.
- Login/Signup pages render; their forms start working in part 2.
