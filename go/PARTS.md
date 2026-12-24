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

## part-02: authentication (session + Google)

Docs: Authentication (`auth.Validate`, `auth.Login`, `auth.Logout`, `RedirectIfAuthenticated`, `Authenticate`, route
names `login`/`home`), Validation (rule `.Message`, `rule.Message(...)`, `transform:"lowercase"`, `rule.Password`,
`hash.Password`, `model.Unique`), Hashing (`hash.Make`), Rate Limiting (`middleware.ThrottlePerMinute`), Social
Login (`social.Redirect`, `social.User`, `VerifiedEmail`, `FakeSocial`, `FakeSocialDenied`), Responses (`WithError`).

- Same behaviour as PHP. `auth.Attempt` would answer "These credentials do not match our records.", so the handler
  calls `auth.Validate` + `auth.Login` to give the Korean message with `web.Invalid`.
- Korean messages sit on each rule (`rule.Required.Message(...)`), not in a separate `messages()` map as in PHP.
  Trimming is done by the default middleware; `transform:"lowercase"` lowercases before `model.Unique` runs.
- `hash.Password` limits passwords to bcrypt's 72 bytes (PHP's `Password::min(8)` doesn't).
- Google login is first-party: `go.laravel.com/auth/social`, no package to install (PHP needs Socialite).
  Fakes: `client.FakeSocial(social.Google, &social.Profile{...})`, `FakeSocialDenied`.
- **Security difference found in the Go docs:** linking a Google account to an existing account whose email this
  app never verified removes that account's password and marks the email verified. Otherwise someone who signed up
  first with another person's address keeps a working password after the owner links Google (account
  pre-hijacking). Markly doesn't verify emails at signup, so this applies. **The PHP version (part 2) keeps the
  password: same hole, to fix there.**
- `services.Services.GoogleLogin` is read from env in `services.New`; tests flip it on `services.From(client.Context())`.

## part-03: bookmarks CRUD and tags (many to many)

Docs: Handlers (resource packages), Requests (`r.Query[T]`), Validation (`validation.Sometimes`, `rule.Each`,
`rule.URLSchemes`), Models (`model.Update` with `db.Values`, `FirstOrCreate`, `Latest`, `OrderByDesc`),
Relationships (`model.Sync`, `WhereHas`, `DoesntHave`, `WithCount` + `model:"count"`), Authorization
(`auth.Authorize`, `auth.DenyAsNotFound`), Database (`db.Transaction`), Responses (`web.JSON`, `web.Created`,
`web.NoContent`), Error Handling (`web.Errors{Render}`).

- Same API as PHP. The input structs take camelCase straight from JSON tags (`json:"faviconUrl"`); PHP needed
  `validationData()` to rename keys.
- PATCH uses `validation.Sometimes[T]` passed directly into `db.Values`: missing fields are skipped by the framework.
- The favorite toggle is its own resource package (`handlers/favorites`, `Store`), as the app's guide asks for
  non-CRUD verbs.
- `BookmarkResource` (camelCase) lives with the model; `ManageBookmark` returns `auth.DenyAsNotFound()`.
- 404s under `/api/bookmarks/` are rendered with the Korean message in `renderError` (`bootstrap/app.go`).
- **Differences found:**
  - The default input middleware turns `""` inside a list into `null`, so `[]string` failed "tags.3 is required";
    tags are `[]*string` and nulls are skipped. (PHP's ConvertEmptyStringsToNull also nulls them, but the PHP code
    filtered non-strings before validating.)
  - `WithCount` fills a non-column field, so the query can't `OrderByDesc("bookmarks_count")` (it panics with
    "no column"); the handler sorts the counts in Go.
  - `client.ActingAs(&user)` returns a new client; it doesn't change the one you have.
- Listing returns every bookmark with `nextCursor: null` for now: search and cursor paging come in part 6.

## part-04: page metadata and SSRF defence

Docs: HTTP Client (`Transport`, `CheckRedirect`, `Stream`, `Accept`, faking with `httpclienttest`), Rate Limiting.
Outside Laravel: `net.Dialer.Control`, `golang.org/x/net/html` (+ `html/charset`), `net/url`, `net/netip`.

- `support/fetch`: `Policy` (ports, blocked ranges, trusted addresses, limits) and `Fetcher`. The address check is a
  `net.Dialer` `Control` function: it runs on the resolved address **before connect** (PHP's curl pre-request
  callback runs after connect, before the request). So with no server on port 80, `127.0.0.1.nip.io` reports
  "blocked" in Go and "failed to connect" in PHP.
- The fetcher is built once in `services.New` and sends through the application's HTTP client, so
  `httpclienttest` fakes it in tests and real sockets go through the check.
- Redirects off (`http.ErrUseLastResponse`) and followed by hand (max 3), each hop checked; `Proxy = nil`;
  `Stream` + `io.LimitReader` for the 2 MiB cap (Go keeps the beginning of a big page without any extra work;
  PHP needed `progress` + `on_headers` + a sink).
- `support/pagemeta` parses with `x/net/html` and decodes the charset with `html/charset` (EUC-KR test).
- **The bug the network test caught:** the first version chained `.ConnectTimeout(5s)` after `.Transport(...)`.
  `ConnectTimeout` *replaces any previous Transport with the shared pool* (its doc comment says so; the name
  doesn't), so the address check vanished silently and `http://localhost.:<port>/` read "internal secret" from
  a local server. Removed; the dialer has its own timeout. The earlier standalone experiment didn't chain
  `ConnectTimeout`, which is why it passed. A test with a real socket is the only kind that sees this.
- `store` without a title reads the page; `description`/`faviconUrl` are `Sometimes` so a field sent as null wins.
- Live check against `/api/meta`: the 7 internal targets blocked, public pages read, redirects followed.

## part-05: queued screenshots

Docs: Queues (jobs, `jobs.All`, `JobOptions`, `Failed`, dispatching inside transactions, `queuetest`,
`client.Attempt`), Processes (`process.Timeout(...).Env(...).EnsureSuccessful().Run`, `processtest.AnswerFunc`,
`AssertRanWhere`), File Storage (`storage.Put`/`Delete`, `web.DiskFile`, `laraveltest.FakeDisk`), Routing
(`routing.Matches`), services in jobs (`services.From(ctx)`).

- Same flow as PHP: new bookmark, changed URL and "다시 시도" call `actions.QueueScreenshot`; the job carries its URL
  and does nothing when the bookmark has moved on; the check repeats inside the transaction.
- **No `afterCommit()` needed:** `queue.Dispatch` with a transaction's `ctx` waits for the commit by itself.
- **The egress proxy runs inside the worker** (`support/screenshot/proxy.go`): `net.Listen` on 127.0.0.1:0 and a
  goroutine per connection, as in Rust. PHP has to start `php artisan markly:egress-proxy` as a child process and
  talk to it through stdout. Blocked hosts and the byte budget are plain fields the taker reads afterwards.
- The proxy resolves the name, refuses if any address is blocked, and dials the checked address with the same
  `Dialer.Control` check; CONNECT and absolute-URI http both handled with `http.ReadRequest` / `req.Write`.
- Chromium writes the JPEG itself (`--screenshot=shot.jpeg`); XDG dirs point at the capture's temp dir (the lesson
  from the PHP container run is built in from the start), plus `--disable-dev-shm-usage`.
- File names: `rand.Text()[:22]` from `crypto/rand`.
- Tests: `QUEUE_CONNECTION=discard` in `tests.New` (the starter uses `sync`, which would run Chromium in every
  test that creates a bookmark). The job is tested with `client.Attempt` and `processtest` writing the JPEG where
  `--screenshot=` points; the proxy is real in those tests. `client.Disk("local")`: the default disk needs its name.
- Checked end to end with `queue:work`: two bookmarks, two screenshots, `ready`.

## part-06: search and cursor pagination

Docs: Pagination (`CursorPaginate`, `r.Page`, `NextCursor`), Query Builder (`WhereGroup`, `WhereRaw`/`OrWhereRaw`,
`WhereLike`), Models (`Count`).

- Same API as PHP: `{items, total, nextCursor}`, `cursor` and `limit` query parameters.
- `CursorPaginate(r, r.Page(limit))` reads the `cursor` parameter itself. `NextCursor()` returns a zero value at the
  end (checked with `IsZero`), sent as `null`.
- Search uses `WhereRaw("... like ? escape '!'")` inside `WhereGroup`. `WhereLike` exists and is case-insensitive
  on every database, but it doesn't escape `%`/`_` in the user's text, so "100%" would match "100 coverage".
- Ordering: `Latest("created_at").OrderByDesc("id")`. Go's timestamps carry microseconds, so same-second ties are
  rarer than in PHP's second-precision `created_at`, but the id is still the guarantee a cursor needs.
- Checked in the browser: 44 bookmarks as 24 + 20, the button disappears, "100%" finds one.
- 0.4: `r.Query` drops an optional parameter that fails its rules and keeps the zero value, so `limit=1000`,
  `abc` or `0` gives 24 rows (as in Rust); PHP answers 422. Test added.

- **Infinite scroll (post-0.4 fix, 2026-12-23):** the shared dashboard now loads the next page when the "더 보기"
  row comes within 400px of the viewport (`IntersectionObserver`); the button stays for keyboards and after an
  error, which pauses auto-loading so a failing page isn't retried in a loop. Checked in Chromium on all three
  ports: 62 bookmarks load as 24 + 24 + 14 by scrolling.
- `created_at` comes from `timestamps()` and is nullable, but cursor columns can't hold NULL (all three docs). A
  row with NULL `created_at` silently drops out of the list (tested on all three: total 63, 62 load). The models
  always set it, so only raw inserts can cause this.

## part-07: public share links

Docs: Inertia (error pages: `ErrorPage`, `error.status`/`error.message` props), Routing (`routing.Matches`),
File Storage (`Move`), `crypto/rand.Text`.

- Same behaviour as PHP: `isPublic: true` gives a 22-character token and `shareUrl: /s/<token>`; private again
  clears the token and renames the screenshot file; new bookmarks are private.
- **The Inertia error page is built in:** `inertia.Middleware{ErrorPage: "Error"}` (already in the starter) renders
  404s and others with the shared `Error.tsx` and the `error` prop it expects. PHP needed a `respond()` hook in
  `bootstrap/app.php` to do the same.
- `models.PublicBookmark` limits the share page to the public fields (no id, favorite flag or share URL).
- Tokens from `crypto/rand.Text()` (base32) cut to 22 characters, the same length as PHP's `Str::random(22)`.

## part-08: scheduled tasks and cleanup

Docs: Task Scheduling (`s.Command(...).EveryTenMinutes().WithoutOverlapping()`, `schedule:list`), Artisan Console
(commands as types in `commands.All`), Queues (`queue:flush --hours`), File Storage (`storage.Files`,
`LastModified`), Models (`Update` on a query, `Pluck`), Testing (`client.Command`, `client.Travel`).

- Same three tasks as PHP. The logic lives in `actions/cleanup.go`; the commands only print the counts, so tests
  call the commands and could call the functions directly.
- PHP's `queue:prune-failed` is `queue:flush --hours=168` here.
- No `inspire` command any more.
- **Testing note:** `client.Travel` moves `date.Now`, but file times on disk come from the real clock, so the sweep
  test ages the files with `os.Chtimes` (the fake disk's root comes from `config.From(ctx).Filesystems.Disks`).
  PHP used `touch()` the same way.

## part-09: testing with fakes

Docs: Testing (`tests.New`, `laraveltest.Env`, `FakeDisk`, HTTP and Inertia assertions, `client.Attempt`,
`client.Command`, `client.Travel`), HTTP Client (`httpclienttest`), Processes (`processtest`), Queues
(`queuetest`), Social Login (`FakeSocial`).

Tests were written with every part; this part adds the full user story and takes stock.

- `TestSignUpSaveAPageGetItsScreenshotAndShareIt`: sign up → save a page (title from a faked page) → the screenshot
  job runs inline (`laraveltest.Env` sets `QUEUE_CONNECTION=sync` for this one test) → thumbnail served → share →
  logged-out visitor sees it. The egress proxy is real in this test; only Chromium is faked.
- `go test -race ./...`: no data races, including the proxy's goroutines and the byte counter. PHP has no equivalent.
- Every fake is first-party and per test application, so tests could run with `t.Parallel()`; the suite takes
  ~5 s anyway (61 tests).
- The fakes in use, by outside dependency:
  | Dependency | Fake | Where |
  | --- | --- | --- |
  | Web pages | `httpclienttest.New(client).Respond(...)` | pagemeta_test, full_flow_test |
  | Google | `client.FakeSocial`, `FakeSocialDenied` | google_login_test |
  | Chromium | `processtest.New(client).Respond("*", AnswerFunc)` writing the JPEG | screenshots_test, full_flow_test |
  | Queue | `QUEUE_CONNECTION=discard` in `tests.New`, `queuetest.New`, `client.Attempt` | screenshots_test |
  | Disk | `laraveltest.FakeDisk()` | screenshots_test, shares_test, cleanup_test |
  | Real sockets on purpose | `httptest.Server` | fetch_network_test, support/screenshot/proxy_test |
- Compared with PHP: no third-party fake (PHP's Socialite fake is a package); Go's process fake hands the test a
  `*process.Command` with typed `Args`, where PHP's closure parses the `PendingProcess` command array.

## part-10: ready to deploy (not deployed)

Docs: Deployment (`go build`, what goes on the server, `SERVER_HOST`, graceful stop, migrations with `--force`,
queue workers and the scheduler), Middleware (built-in `SecurityHeaders`, trusted proxies `m.Proxies`, trusted hosts),
Requests (`r.IsSecure`).

- `Dockerfile`: Node stage for the assets, Go stage for one static binary (`CGO_ENABLED=0`; the SQLite driver is pure
  Go and the views are embedded), runtime `debian:trixie-slim` with the binary, `public/`, `chromium` and
  `fonts-noto-cjk`. Image 964 MB (PHP's 1.48 GB); almost all of it is Chromium. No web server process: the binary
  serves HTTP itself (PHP needed FrankenPHP).
- `compose.yaml` and `docker/entrypoint.sh` mirror PHP's: one image, `web` / `queue` (`./app queue:work`) /
  `scheduler` (`./app schedule:work`), one `storage` volume, migrations only in `web`.
- Security headers: Go already sends `X-Frame-Options` and `nosniff` (built-in `SecurityHeaders`); the app adds
  `Referrer-Policy` and, in production, the CSP (`support/security`), with `upgrade-insecure-requests` only on https,
  the PHP container lesson. `TRUSTED_PROXIES` fills `m.Proxies`.
- Production checks the Host header against `APP_URL` (built-in `TrustHosts`); PHP has no such default. The test sets
  `APP_URL=http://example.com`, httptest's host.
- The container lessons from PHP (Chromium's XDG dirs, `/dev/shm`, plain-http CSP) were built in from part 5 and
  this part, so the first container run worked: `/up` 200, signup, two bookmarks with page titles, both screenshots
  `ready` with the sandbox on. Verified with podman (3 containers in a pod, shared volume), not `podman compose`
  (needs the podman API socket).
- Not done: a real deploy, TLS, backups of the SQLite volume, the benchmark.

## upgrade: go.laravel.com v0.4.0

On top of part-10; the part tags stay on v0.3.0. From `docs/upgrade.md` in the module:

- Relationship names moved to the end or are inferred: `factories.Bookmark.For("user", user)` is now `For(user)`
  (one `belongs_to User` relationship, so the name is inferred).
- Attaching by id needs the named form: `model.Attach(ctx, &b, "tags", ids...)` is now `model.AttachTo(...)`.
  `model.Attach(ctx, &b, tag)` with models alone infers the relationship.
- `WhereHas` is now `HasWhere`.
- A factory `For(User)` on a model without a `belongs_to` User field still panics at init, now with
  `model: Tag has no relationship that factory.For can use for models.User`.
- Not adopted (optional): embedding `model.Model` to track loaded relationships.

## fix: tag counts ordered in SQL

Written for the part 3 post. The part-03 note above says `WithCount` can't be ordered by in the query, so the
handler sorted in Go. That was wrong: `OrderByCountDesc("bookmarks")` (model-relationships.md, "Counting related
models" and the leaderboard example) exists in 0.3 and 0.4. `handlers/tags` now orders in SQL like PHP and Rust;
`TestTagsComeWithCountsMostUsedFirst` checks an order that differs from name order.

## upgrade: go.laravel.com v0.5.0

2026-12-24, on top of the part 6 commit. The breaking changes in `docs/upgrade.md` (mailable `Build(ctx)`,
notification `Messages(ctx, ...)`, `Input.Mismatches(ctx)`) don't touch Markly: only `go.mod`/`go.sum` changed;
`go vet` and `go test ./...` pass. Behavior changes: guest throttles and `auth.AttemptThrottled` key by
`r.IPNetwork()` (IPv4 address or IPv6 `/64`). Verified with `WithIP`: after 20 failed logins from `2001:db8::1`,
`2001:db8::2` gets 429, `2001:db8:0:1::1` and an IPv4 address get 200. Lost connections now retry the query once,
writes included (not in transactions).

## fix for the part 7 post (2026-12-24)

- `SetPublic(false)` copies the screenshot (`storage.Copy`) and deletes the old name in `db.AfterCommit` instead
  of `storage.Move` inside the transaction (a rollback left the row on a missing file). Test added.
- Removed the `routing.Matches` constraint on `/s/{token}`: a failed constraint is a 404 "before the route's
  middleware and handler run" (routing.md), so `/s/short` got the plain built-in 404 page, not the Inertia
  `Error` page. The handler's lookup answers 404 instead, like Rust. `TestUnknownTokensGetTheErrorPage` checks it.
- Production check (`APP_DEBUG=false`, Host must match APP_URL): 404s and 429 render `Error` with reason phrases;
  cross-site POST is the built-in 403 page. The 20/min login throttle let 22-25 requests through in a burst
  (the remaining count refills over the minute).

## fix for the part 8 post (2026-12-24)

- Overlap locks expire after 10 minutes (stuck screenshots) and an hour (sweep) via `WithoutOverlappingFor`; the
  default 24 hours would block the 10-minute task for a day after a crashed run.
- `SweepThumbnails` takes its cutoff from `time.Now()`, since file times come from the real clock (was
  `date.Now(ctx)`, which time travel moves).
- New test: the three cleanups appear in `schedule:list`, as PHP and Rust already check.

## notes from the part 10 load test (2026-12-24)

- No `.env` in the image, so `SESSION_DRIVER` falls back to `cookie` (the docs' default); the `.env.example` says
  `database`. With `database`, the share page dropped from about 10,000 to 140 requests a second: every guest
  request writes a session row, and SQLite syncs every commit (`synchronous` stays `FULL`; the framework sets
  only WAL and `busy_timeout`). `DATABASE_URL=sqlite:storage/database.sqlite?_pragma=synchronous(normal)`: 3,600.
- During 20 s of constant writes the WAL file grew to 2.5 GB (checkpoints never caught up); `podman stats`
  counted it as page cache (650 MB), while the process itself used about 15 MB.
