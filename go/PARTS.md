# Markly Go: part notes

One commit and tag per part (`git diff part-0N-1 part-0N`), the same parts as `../markly-php/PARTS.md`.
Notes for writing the posts, especially where Go differs from PHP.

Framework: `go.laravel.com` v0.3.0 (docs 0.x). The app ships its own agent guides in `.agents/skills/`.

## part-01: app, schema, shared frontend

Docs: Database (SQLite), Migrations, Schema Builder, Models (struct tags, defaults), Relationships
(`belongs_to_many`, join table names), Factories, Seeding, Inertia (shared props, `route.Inertia`), Routing (`route.Redirect`).

- `laravel new markly-go --go` ships Inertia + React already; the shared frontend replaces its pages (copied from
  the PHP version's final state, so it already has the `googleLogin` prop and the cursor list API).
- Default driver is PostgreSQL; switched to `sqlite.Driver` + `DATABASE_URL=sqlite:storage/database.sqlite` to match PHP.
- Same schema as PHP. Differences: no down migrations (forward-only); the join table's default name is `bookmark_tag`
  as in PHP; `ForeignID(...).Constrained()` returns a foreign key builder without `.Index()`, so the `tag_id` index is
  a table index.
- Models are plain structs: nullable columns are pointers (`Name *string`, `Password *string`), DB defaults are
  tagged `db:",default"`, relationships are tagged `model:"belongs_to_many"` and never lazy-loaded.
  `URL`/`FaviconURL`/`AvatarURL` get explicit `db:` names.
- `factory.For("user", User)` needs a `belongs_to` field on the model: `Tag` without `User *User` panics at init.
- Shared props come from `share` in `bootstrap/app.go`; `googleLogin` comes from the services struct (filled in part 2).
- The skeleton's `/api/version` route and Welcome page are gone.
