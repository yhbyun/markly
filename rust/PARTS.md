# Markly Rust: part notes

One commit and tag per part (`git diff part-0N-1 part-0N`), the same parts as `../markly-php/PARTS.md` and
`../markly-go/PARTS.md`. Notes for writing the posts, especially where Rust differs from PHP and Go.

Framework: `laravel-rust` 0.3 (crate imported as `laravel`, docs 0.x). The app ships its own agent guides in
`.agents/skills/`. The library is always named `app`, so imports start with `app::`.

## part-01: app, schema, shared frontend

Docs: Installation, Database (SQLite, `database-sqlite` feature), Migrations, Schema, Models (`#[model]`,
`#[default]`), Model Relationships (`#[belongs_to]`, `#[belongs_to_many]`), Factories (`#[factory]`, `create!`,
`state`), Seeding, Inertia (shared props in `HandleInertiaRequests`, `route.inertia`), Routing (`route.redirect`),
Configuration (`#[derive(Section)]`), Testing (`assert_inertia`, `assert_database_count`).

- `laravel new markly-rust --rust` ships Inertia + React; the shared frontend replaces its pages (copied from the
  PHP version's final state). `@source not '../../target'` keeps Tailwind from scanning the Cargo build directory.
- The database driver is a Cargo feature: `features = ["database-sqlite"]`, and
  `DATABASE_URL=sqlite://storage/app/database.sqlite?mode=rwc&journal_mode=wal&busy_timeout=5000`.
  `mode=rwc` creates the file on first connect.
- Migrations are Rust functions (`pub async fn migrate(tx)`), forward-only like Go. A migration runs inside a
  transaction. Schema builder calls mirror PHP (`foreign_id(...).constrained().cascade_on_delete()`, `unique([...])`).
- Models are structs with `#[model]`. Nullable columns are `Option<T>`, DB defaults are `#[default]` fields,
  hidden fields are `#[serde(skip)]` (password, google_id, share_token). `password` is `Option<PasswordHash>`, a
  type that can't be serialized by accident.
- Relationships are typed fields (`BelongsTo<User>`, `BelongsToMany<Tag>`); the join table name is `bookmark_tag`,
  same as PHP and Go. `attach` takes model references: `bookmark.tags().attach([&a, &b])`.
- Factories: `#[factory(Bookmark)]` + `definition` returning `create!(Bookmark { ... })`; a relation field takes
  another factory (`user: User::factory()`), like PHP's `User::factory()` in a definition.
- `UserSummary` (camelCase serde) is the shared `auth.user` prop; `googleLogin` comes from the `Markly` config
  section (filled in part 2). The skeleton's Welcome page, `/api` route and example middleware are gone.
- Build: first `cargo build` ~4 minutes; incremental test runs are seconds.
