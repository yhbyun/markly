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

## part-02: authentication (session + Google)

Docs: Authentication (`Auth<User>`, `validate` + `login`, `remember`, `logout`, `#[laravel::auth::page(login|home)]`,
`Authenticate`, `RedirectIfAuthenticated`, `Redirect::intended`), Validation (`#[laravel::input]`,
`#[validate(anyone)]`, `.message(...)` per rule, `#[transform(lowercase)]`, `unique(User::email)`, `password`,
`InvalidInput`, `invalid!`), Hashing (`laravel::hash::Password` fields; `create!` hashes), Rate Limiting
(`Throttle::per_minute(20).bucket("auth")`), Social Login (`social::redirect`, `social::user`, `verified_email`,
`social::Error::Denied`, `social::fake`, `social::User::fake`), Testing (`acting_as`, `assert_authenticated_as`,
`assert_guest`, `assert_invalid_messages`, `#[laravel::test(app = ...)]` with `with_envs`).

- Same behaviour as PHP and Go. `auth.attempt` answers in English, so the handler calls `validate` + `login` and
  raises `invalid!(email => "...")`, as in Go.
- Korean messages sit on each rule (`required.message("...")`), like Go and unlike PHP's `messages()` map. Every
  input struct must say who may submit it (`anyone`), or the handler doesn't compile.
- Password fields are `laravel::hash::Password`: never logged, never flashed as old input, too-long passwords fail
  validation. `create!(User { password: &form.password })` hashes it, so there is no `hash::make` call.
- The `name` field is `Option<String>`: the default TrimStrings + ConvertEmptyStringsToNull middleware turn `" "`
  into `None`, as PHP does.
- Google login is first-party (`laravel::auth::social`), like Go. The docs' own callback example clears the
  password of an unverified account before linking it; Markly does the same (Go does, PHP got the fix later).
  The docs use `provider`/`provider_id` columns; Markly keeps `google_id` to match the other two versions.
- `social::Error::Denied` is matched to go back to `/login`; other errors propagate (403 bad state, 502 provider).
  `social::redirect` returns 404 when `GOOGLE_CLIENT_ID`/`SECRET` are missing, so the button and the route agree.
- Errors on a redirect: `redirect!(sessions::create).with_errors(InvalidInput)`.
- The fake profile has no avatar setter (`social::User::fake` has `name`, `verified_email`, `unverified_email`,
  `raw`), so the avatar copy isn't covered by a test here.
- The `googleLogin = true` test builds its own app with `with_envs`, instead of mutating config like Go's test.
- Factory column overrides chain after `create()`: `User::factory().create().email("...")`.
