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

## part-03: bookmarks CRUD and tags (many to many)

Docs: Routing (`prefix`, route model binding `{bookmark}`), Requests (`#[laravel::query]` + `Query<T>`), Validation
(`#[laravel::input(fills = Bookmark)]`, `#[fill(skip)]`, `Sometimes<T>`, `each(...)`, `url`), Models (`create!`
with `..&input`, `update!`, `first_or_create`, `delete`), Model Relationships (`with`, `has_where`, `doesnt_have`,
`with_count`, `order_by(Tag::bookmarks.count().desc())`, `sync`), Authorization (`#[policy]`,
`Access::deny_as_not_found`, `user.authorize`), Database (`db::transaction`), Responses (`Json`, `Created`,
`NoContent`), Error Handling (`with_errors` + `errors.respond`).

- Same API as PHP and Go. Input structs keep snake_case Rust fields and take the frontend's camelCase keys with
  `#[serde(rename = "faviconUrl")]`; fill structs write the column of the Rust field name.
- A fill struct lists the only columns a request may write; `tags` and `title` are `#[fill(skip)]` and handled by
  hand. Explicit fields before `..&input` win, so `create!(Bookmark { user: &user, title: &title, ..&input })`.
- PATCH: `Sometimes<T>` fields, `update!(bookmark { ..&input })` skips the missing ones, `Sometimes<Option<T>>`
  sent as null clears the column. Same idea as Go's `validation.Sometimes`.
- Blank tags: `Vec<Option<String>>` accepts the nulls the default middleware makes of `""` (Go hit the same thing
  and used `[]*string`).
- Ownership: route model binding loads the bookmark (404 if missing), then `BookmarkPolicy::manage` denies with
  `Access::deny_as_not_found()`. `errors.respond` turns any JSON 404 under `/api/bookmarks/` into
  `{"message":"북마크를 찾을 수 없습니다"}`, like Go's `renderError` and PHP's exception renderer.
- **Difference from Go:** the tag list can order by the relationship count in SQL
  (`order_by(Tag::bookmarks.count().desc())`); Go's `WithCount` couldn't, so it sorted in Go.
- `first_or_create(Tag::user_id.eq(..) & Tag::name.eq(..), create!(Tag { .. }))`: the `eq` values in the condition
  fill the new row, `..` says so to the compile-time required-column check.
- Queries inside `db::transaction`'s closure join the transaction without passing `tx` around.
- Browser check: login, list, tag counts and a favorite toggle (the dashboard PATCHes `isFavorite`, CSRF via the
  XSRF-TOKEN cookie) work against the shared frontend.
- Listing returns every bookmark with `nextCursor: null` for now: search and cursor paging come in part 6.

## part-04: page metadata and SSRF defence

Docs: HTTP Client (dedicated `Client`, `configure_transport`, `stream()` + `chunks()`, `timeout`,
`connect_timeout`, `user_agent`, `client::fake()`, `client::response()`, `assert_nothing_sent`), Container
(`app.instance`, `Inject<T>`), Error Handling (`abort!(400, "...")`), Rate Limiting. Outside Laravel: reqwest's
`dns::Resolve` (re-exported as `laravel::http::client::reqwest`), `ipnet`, `scraper`, `encoding_rs`, `tokio::net`.

- `support::fetch`: `Policy` (ports, blocked ranges, trusted addresses, limits) and `Fetcher`, a dedicated
  `Client` registered once with `app.instance(Fetcher::new(Policy::default()))` and injected with
  `Inject<Fetcher>`. The docs say `client::fake()` intercepts dedicated clients too, and it does.
- **Two checks, where Go needs one.** The resolver (`dns_resolver(CheckedResolver)`) sees host names only and
  refuses a name when any resolved address is blocked; reqwest then connects only to those addresses, so DNS
  rebinding is covered. reqwest skips the resolver for IP literals, so `Policy::check_url` checks literals up
  front (the 2026-12-14 experiment showed `127.0.0.1` leaking without it). Go's `Dialer.Control` sees the
  connected address for both. PHP's curl callback runs after connect.
- The URL parser (WHATWG rules) turns `2130706433` and `0x7f.1` into `127.0.0.1`, so Go's `looksNumeric` check
  isn't needed: the literal check sees an IPv4 host.
- Redirects off (`Policy::none()`) and followed by hand (max 3), each hop through `check_url` again; `no_proxy()`;
  body cap by reading `chunks()` and stopping at 2 MiB. The per-request timeout applies per chunk while
  streaming, so `tokio::time::timeout` bounds the whole fetch (10 s).
- The resolver's refusal comes back wrapped (reqwest error inside the client's `Error::Connection`); the fetcher
  walks `source()` to tell "blocked" from "failed".
- **No ConnectTimeout trap here:** `.timeout()`, `.connect_timeout()`, `.user_agent()` and `configure_transport`
  compose. A mutation check (resolver check disabled) makes the real-socket test fail, so the test does see it.
- `support::page_meta` parses with `scraper` and decodes with `encoding_rs` (header charset, then
  `<meta charset>`, else UTF-8). `client::response().body(bytes)` takes raw EUC-KR bytes for the test.
- `store` without a title reads the page; `description`/`faviconUrl` are `Sometimes<Option<String>>` so a field
  sent as null wins (`is_missing()`), like Go.
- The big-page test doesn't set `HTTP_PROXY` (Go's did with `t.Setenv`): `std::env::set_var` is `unsafe` in
  edition 2024 and would leak into parallel tests. `no_proxy()` is in the code.
- Live check against `/api/meta`: the 7 internal targets blocked, example.com, github.com (301 to https) and
  rust-lang.org read.

## part-05: queued screenshots

Docs: Queues (`#[derive(Queueable)]` + `#[job(tries, timeout)]`, `handle` with `Inject<T>` and `Section<T>`,
`failed`, dispatching inside `db::transaction`, `discard` driver, `queue::fake()` + `assert_pushed_where`,
`app.job(..).assert_succeeded()`), Processes (`Process::new(..).timeout(..).env(..).run()`, `process::fake()` with
an `Invocation` closure, `assert_ran_where`, `assert_nothing_ran`), File Storage (`storage::put`/`delete`,
`storage::response`, `storage::fake("local")`), Strings (`laravel::str::random`), Routing (`Params<String>`).

- Same flow as PHP and Go: a new bookmark, a changed URL and "다시 시도" call `Bookmark::queue_screenshot`; the
  job carries its URL and does nothing when the bookmark has moved on; the check repeats inside the transaction.
- **No `afterCommit()` needed**, as in Go: `dispatch()` inside `db::transaction` waits for the commit.
- **The egress proxy runs inside the worker** (`support::egress_proxy`): a tokio listener on 127.0.0.1:0 and a
  task per connection, like Go's goroutines; PHP needs a child process. It uses the same `fetch::Policy` (ports,
  blocked ranges, trusted addresses) as the metadata fetcher. CONNECT and absolute-URI http both handled.
- Chromium writes the JPEG itself (`--screenshot=shot.jpeg`, no image crate); XDG dirs point at the capture's
  temp dir; `--disable-dev-shm-usage`; refuses to run as root unless `SCREENSHOT_ALLOW_NO_SANDBOX`.
- Tests: the test app's `QUEUE_CONNECTION` is `discard` (the starter uses `sync`, which would run Chromium in every
  test that saves a bookmark), like Go. Job tests use `app.job(..)` with `process::fake()` writing the JPEG where
  `--screenshot=` points; the proxy is real. `CHROMIUM_PATH=/bin/sh` in the test app so the path check passes
  before the fake answers.
- The thumbnail route checks the name by hand (22 letters/digits + `.jpg`); Rust routes constrain parameters by
  type, not by regex like Go's `routing.Matches`.
- A new bookmark answers `thumbnailStatus: "pending"` from here on (part 3's test changed).
- Checked end to end with `queue:work` and real Chromium: example.com and rust-lang.org `ready`,
  `127.0.0.1.nip.io` `failed` ("the page itself is blocked by the egress policy").

## part-06: search and cursor pagination

Docs: Pagination (`cursor_paginate`, `next_cursor`, `items`), Query Builder (`contains`, `|` conditions,
`count`), Requests (`#[laravel::query]` with `#[default = 24]` and `min_value`/`max_value`).

- Same API as PHP and Go: `{items, total, nextCursor}`, `cursor` and `limit` query parameters.
- `cursor_paginate(limit)` reads the `cursor` parameter itself; `next_cursor()` is `Option<String>`, which
  serializes to `null` at the end (Go checks `IsZero`).
- **Search escapes for free:** `Bookmark::title.contains(q)` escapes `%`, `_` and `\`, so "100%" means the text.
  PHP and Go escape by hand with `!` and `escape '!'`. `contains` uses `like`, case-insensitive on SQLite.
- `filter(a | b | c)` is wrapped in parentheses, so the ORs stay inside `user.bookmarks()` (Go needs
  `WhereGroup`).
- A query is a value: `query.count()` borrows it, then the same query is paginated.
- A bad `limit` (`1000`, `abc`) falls back to 24 instead of failing: `#[laravel::query]` drops fields that fail
  their rules. Go 0.4's `r.Query` does the same; PHP answers 422.
- Factory: `.state(move |b, _| b.created_at(now.clone())).count(5)` gives five rows the same instant; column
  setters after `create()` exist for one row, not for `count(n)`.
- Browser check: 44 bookmarks as 24 + 20 with "더 보기", the button disappears, "100%" finds one.
- **Infinite scroll (post-0.4 fix, 2026-12-23):** the shared dashboard now loads the next page when the "더 보기"
  row comes within 400px of the viewport (`IntersectionObserver`); the button stays for keyboards and after an
  error, which pauses auto-loading so a failing page isn't retried in a loop. Checked in Chromium on all three
  ports: 62 bookmarks load as 24 + 24 + 14 by scrolling.
- `created_at` comes from `timestamps()` and is nullable, but cursor columns can't hold NULL (all three docs). A
  row with NULL `created_at` silently drops out of the list (tested on all three: total 63, 62 load). The models
  always set it, so only raw inserts can cause this.

## part-07: public share links

Docs: Inertia (`error_page` in `HandleInertiaRequests`, the `error` prop), Routing (`Params<String>`), Errors
(`or_abort(404)`), Model Relationships (`with((a, b))`), File Storage (`storage::move_to`), Strings
(`laravel::str::random(22)`).

- Same behaviour as PHP and Go: `isPublic: true` gives a 22-character token and `shareUrl: /s/<token>`; private
  again clears the token and renames the screenshot file; sharing again gives a new link; new bookmarks are
  private (`NewBookmark` has no `is_public` field, so the fill struct can't write it).
- **The Inertia error page is built in**, as in Go: `error_page() -> Some("Error")` (set in part 1) renders the
  404 for an unknown token with the shared `Error.tsx`. PHP needed a `respond()` hook.
- `PublicBookmark` limits the share page to the public fields (no id, favorite flag or share URL); the test checks
  with `assert_inertia().missing(..)`.
- `set_public` lives on the model, next to `queue_screenshot`; `update!` writes the flag, token and renamed path in
  one statement.
- Browser check: the share page as a guest shows the card and owner name; `/s/nope` shows the error page.

## part-08: scheduled tasks and cleanup

Docs: Task Scheduling (`#[schedule::tasks]`, `schedule.command(..).every_ten_minutes().without_overlapping()`,
`schedule:list`), Artisan Console (`#[command]`, `console.success`), Queues (`queue:flush --hours`), File Storage
(`disk.files`, `last_modified`), Models (query `update()` with column setters, `pluck`), Testing (`app.command`,
`app.travel`).

- Same three tasks as PHP and Go. The logic lives in `support/cleanup.rs`; the commands in `console/cleanup.rs`
  only print the counts. The starter's `inspire` command is gone.
- PHP's `queue:prune-failed` is `queue:flush --hours=168` here, as in Go.
- `Bookmark::query().filter(..).update().thumbnail_status("failed")` updates matching rows without loading them
  and also sets `updated_at`.
- **Testing difference:** `app.travel` moves `laravel::now()`, not file times, and the fake disk doesn't expose
  its temp folder, so a test can't age files the way PHP (`touch`) and Go (`os.Chtimes`) do. `sweep_thumbnails`
  takes the minimum age as a parameter instead: the command passes an hour, the test passes 1 hour (nothing
  deleted) and then 0 (the orphan is deleted, the used file stays). The cutoff uses `SystemTime::now()` because
  file times come from the real clock.

## part-09: testing with fakes

Docs: Testing (`#[laravel::test(app = ..)]`, `with_env`, HTTP and Inertia assertions, `app.job`, `app.command`,
`app.travel`), HTTP Client (`client::fake`), Processes (`process::fake`), Queues (`queue::fake`, the `sync` and
`discard` connections), Social Login (`social::fake`), File Storage (`storage::fake`).

Tests were written with every part; this part adds the full user story and takes stock.

- `sign_up_save_a_page_get_its_screenshot_and_share_it`: sign up, save a page (title and description from a faked
  page, tags deduplicated), the screenshot job runs inside the request (`QUEUE_CONNECTION=sync` for this one test,
  after the transaction commits), the thumbnail is served as `image/jpeg`, share, a logged-out visitor sees the
  share page. The egress proxy is real in this test; only Chromium is faked.
- The other tests run with `QUEUE_CONNECTION=discard` (set in `src/testing.rs`), so a test that doesn't care about
  screenshots never starts one; `queue::fake()` records what was pushed, and `app.job(..)` runs one job directly.
- Every test gets its own application and in-memory database, and `cargo test` runs them in parallel threads by
  default: 64 tests in about 2 s after the build. Go needs `t.Parallel()` per test; PHP needs `--parallel`.
- The fakes in use, by outside dependency:
  | Dependency | Fake | Where |
  | --- | --- | --- |
  | Web pages | `client::fake().with(pattern, client::response()..)` | page_meta, full_flow |
  | Google | `social::fake().with(..)`, `social::User::fake(id)` | google_login |
  | Chromium | `process::fake().with("*", closure)` writing the JPEG | screenshots, full_flow |
  | Queue | `QUEUE_CONNECTION=discard`, `queue::fake()`, `app.job(..)`, `sync` in full_flow | screenshots, bookmarks |
  | Disk | `storage::fake("local")` with `assert_exists`/`assert_missing` | screenshots, shares, cleanup, full_flow |
  | Real sockets on purpose | `tokio::net::TcpListener` | fetch_network, `support::egress_proxy` unit tests |
- Compared with Go: the process fake hands the closure an `Invocation` with `arguments()` (`OsStr`) and `env(name)`;
  the social fake's user has no avatar setter, so the avatar isn't asserted. There is no `-race` step to add: the
  compiler rejects data races in safe code.

## part-10: ready to deploy (not deployed)

Docs: Deployment (`cargo build --release`, what goes on the server, `SERVER_HOST`, graceful stop, `migrate --force`,
queue workers and the scheduler, `/up`), Middleware (`#[middleware]`, `middleware.append`, built-in
`SecurityHeaders`, `trust_proxies`, trusted hosts), Requests (`is_secure`), Configuration (`config.section`).

- `Dockerfile`: Node stage for the assets, Rust stage for one release binary (migrations built in), runtime
  `debian:trixie-slim` with the binary, `public/`, `resources/views/` (the root view is read at run time, unlike
  Go's embedded views), `chromium` and `fonts-noto-cjk`. No web server process, as in Go.
- `compose.yaml` and `docker/entrypoint.sh` are Go's with the image name changed: one image, `web` / `queue`
  (`./app queue:work`) / `scheduler` (`./app schedule:work`), one `storage` volume, migrations only in `web`.
- Security headers: `SecurityHeaders` already sends `X-Frame-Options: SAMEORIGIN` and `nosniff`; the app's
  `security_headers` middleware adds `Referrer-Policy` and, in production, the CSP, with `upgrade-insecure-requests`
  only when `request.is_secure()`. `TRUSTED_PROXIES` (comma-separated, in the `Markly` section) fills
  `trust_proxies`.
- **Setup closures read config from their argument:** `laravel::config()` panics inside `with_middleware`, because
  the application isn't built yet; `config.section::<Markly>()` works.
- Production answers only the `APP_URL` host (trusted hosts are on by default, as in Go); the test checks a 400 for
  another host.
- **Testing production:** `refresh_database` refuses to run unless `APP_ENV=testing`, so the production header tests
  build their own application without it (the login page needs no tables).
- Container run (podman, 3 containers in a pod, shared volume, not `podman compose`): migrations in `web`, `/up`
  200, headers as above without `upgrade-insecure-requests` on plain http, signup, two bookmarks with page titles,
  both screenshots `ready` (about 1 s each in the worker) with the sandbox on. Image 975 MB (Go 964 MB, PHP
  1.48 GB); almost all of it is Chromium.
- Gotcha: rootless podman forwards the port on IPv4 only, so `http://localhost:8768` failed in the browser
  (it tried `::1`); `APP_URL` has to name the host the browser uses, because production checks the Host header.
- Not done: a real deploy, TLS, backups of the SQLite volume, the benchmark.

## upgrade: laravel-rust 0.4.0

On top of part-10; the part tags stay on 0.3. The breaking changes in the crate's `docs/upgrade.md`
(`#[validate]` choice lists in brackets, `load_where`, `laravel::str::Ulid`, `TypesenseEngine`) don't touch Markly:
only `Cargo.toml` changed, and all tests pass. Behavior change worth a line in part 2: "remember me" cookies now
carry an expiration date that Laravel checks.

## upgrade: laravel-rust 0.5.0

2026-12-24, on top of the part 6 commit. The breaking changes in `docs/upgrade.md` (dispatch returns `Option<JobId>`,
`retry_on_lost_connection` removed, `config::app::App` gains `locale`/`fallback_locale`) don't touch Markly:
`CaptureScreenshot { .. }.dispatch().await?` ignores the value. Only `Cargo.toml`/`Cargo.lock` changed; 69 tests pass,
no warnings. Behavior changes: guest throttles and login throttling count an IPv6 `/64` as one client
(`request.ip_network()`); verified with `with_ip` that 20 failed logins from `2001:db8::1` make `2001:db8::2` get 429
(PHP keys by exact address: 302). Lost connections now retry the query once, writes included (not in transactions).

## fix for the part 7 post (2026-12-24)

- `set_public(false)` copies the screenshot (`storage::copy`) and deletes the old name in `db::after_commit`
  instead of `storage::move_to` inside the transaction. The callback ignores a delete error: a failed after-commit
  callback makes `db::transaction` return `AfterCommitError` though the data is saved. Test: a rolled back change
  keeps the screenshot the row points at.
- Production check (`APP_DEBUG=false`, Host must match APP_URL): 404 token/`/s/short`/unknown path and 429 render
  `Error` with reason phrases; cross-site POST is the built-in 403 page (CSRF runs before HandleInertiaRequests).

## fix for the part 8 post (2026-12-24)

- Stuck screenshots fail after 15 minutes, as in PHP and Go (was 10); the test travels 16 minutes.
- Overlap locks expire after 10 minutes (stuck screenshots) and an hour (sweep) via `without_overlapping_for`;
  the default 24 hours would block the 10-minute task for a day after a crashed run.
- Command output matches PHP and Go ("Marked N stuck screenshot(s) failed.", "Deleted N unused screenshot(s).").

## notes from the part 10 load test (2026-12-24)

- No `.env` in the image, so `SESSION_DRIVER` falls back to `cookie` (the docs' default); the `.env.example` says
  `database`. With `database` the share page still served about 4,000 requests a second (cookie: 13,000 to
  16,000): the SQLite driver sets `synchronous = NORMAL` unless the URL names another value
  (`laravel-rust-database` 0.5.0, `src/db/driver/sqlite.rs`), so a commit doesn't wait for fsync.
- During 20 s of constant writes the WAL file grew to 1.5 GB; `podman stats` showed 650 MB, nearly all page cache.
- `curl http://localhost:PORT` got "Connection reset by peer" from this container (Go and PHP answered); the
  scripts use 127.0.0.1.
