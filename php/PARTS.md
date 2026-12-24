# Markly PHP: part notes

One commit and tag per part (`git diff part-0N-1 part-0N`). Notes for writing the posts.

## part-01: app, schema, shared frontend

Docs: Migrations, Eloquent (relationships: one to many, many to many), Factories, Seeding, Inertia (server-side setup), Vite.

- `laravel new --php --database sqlite --phpunit`, no starter kit (tests moved to Pest later: see "tests moved to Pest" at the end): the React frontend is shared with the Go and Rust versions
  (copied from `~/work/markly-rust/resources/js`), wired with `inertiajs/inertia-laravel` 3.8 and `@inertiajs/vite`.
- Schema follows the original Markly (users, bookmarks, tags, pivot) in Laravel conventions:
  `timestamps`, `remember_token`, pivot named `bookmark_tag`. Dropped `token_version` (JWT invalidation; sessions don't need it).
  `password` is nullable for Google-only accounts. `thumbnail_status` (none/pending/ready/failed) + `thumbnail_path` replace
  `thumbnail_url` (the URL is derived from the path).
- `user_id` is not fillable: bookmarks and tags are always created through `$user->bookmarks()` / `$user->tags()`.
- Shared props match `SharedProps` in `resources/js/types.ts`: `name`, `auth.user` (`User::summary()`), `googleClientId`.
- Login/Signup pages render; their forms start working in part 2.

## part-02: authentication (session + Google)

Docs: Authentication (manually authenticating users, remembering users, logging out), Validation (form requests,
custom messages), Rate Limiting (`throttle` middleware), Socialite.

- Email login/signup with form requests; Korean messages live in `messages()`. Email is trimmed and lowercased
  in `prepareForValidation`. `Auth::attempt` fails the same way for a wrong password and for a Google-only account
  (null password), so the response does not reveal which accounts exist by sign-in method.
- Only the POST endpoints are throttled (20/min per IP).
- Logout invalidates the session, regenerates the CSRF token and calls `Inertia::clearHistory()`.
- **Changed from the original:** Google login is the server-side OAuth redirect (Socialite) instead of the Google
  Identity Services button + ID token check. The shared frontend changed with it: `GoogleButton` is a plain link to
  `/auth/google/redirect`, the shared prop is `googleLogin: boolean` instead of `googleClientId`, and
  `useAuthForm` lost `google()`. Go and Rust follow the same flow with their own social login modules.
- Account matching: same `google_id` logs in; same email links the Google account only when Google says the
  email is verified (`email_verified` in the raw profile), otherwise the user is told to log in with email.
- Tests fake Google with `Socialite::fake('google', GoogleUser::fake([...]))`.

## part-03: bookmarks CRUD and tags (many to many)

Docs: Routing (route model binding), Controllers, Validation (form requests, `sometimes`), Eloquent API Resources,
Eloquent Relationships (`belongsToMany`, `sync`, `whereHas`, `whereDoesntHave`, `withCount`), Authorization (policies,
`denyAsNotFound`), Database Transactions, Error Handling (rendering exceptions).

- JSON API under `/api` in `routes/web.php`: same session cookie and CSRF check as the pages (the frontend sends
  `X-XSRF-TOKEN`), so no tokens are needed.
- `BookmarkResource` emits the camelCase shape of `Bookmark` in `resources/js/api.ts`; `JsonResource::withoutWrapping()`
  drops the `data` key. The request maps camelCase input to snake_case in `validationData()`.
- Update uses `sometimes`: a missing field is untouched, `null` clears it.
- Tags are normalized (trim, lowercase, unique, no blanks) before validation, synced with `sync()`, and tags no
  bookmark uses are deleted in the same transaction.
- Ownership: `BookmarkPolicy::manage` returns `denyAsNotFound`, and unknown ids get the same 404 message, so a caller
  can't tell "not yours" from "doesn't exist".
- Listing: newest first, `tag` and `favorite` filters, `offset` (infinite scroll) wins over `page`. Search (`q`) comes in part 6.
- `Bookmark::$attributes` mirrors the column defaults so a freshly created model serializes `thumbnailStatus: none`.
- Not yet: title from the page (part 4), screenshots (part 5), share links (part 7). Until then a missing title is the URL.

## part-04: page metadata and SSRF defence

Docs: HTTP Client (options, timeouts, `withoutRedirecting`, faking, `preventStrayRequests`), Rate Limiting.
Outside Laravel: Guzzle request options (`sink`, `on_headers`, `progress`, `protocols`, `proxy`, `curl`),
PHP 8.4 `CURLOPT_PREREQFUNCTION`, PHP 8.4 `Dom\HTMLDocument`, PHP 8.5 `Uri\WhatWg\Url`.

- `POST /api/meta` (30/min per user) and `store` without a title both read the page: title, description, preview
  image, favicon. A field the user sent, even as null, wins over the page.
- `AddressPolicy`: http(s) only, no credentials, ports 80/443/8080/8443, the same blocked IPv4/IPv6 ranges as Go and
  Rust (`IpUtils::checkIp`), `localhost` names rejected up front.
- `SafeFetcher`: the connect-time check is `CURLOPT_PREREQFUNCTION`, which receives the IP curl actually connected to,
  so names that resolve to loopback (`localhost.`, `127.0.0.1.nip.io`) and DNS rebinding are caught. It runs after
  the TCP connect and before the request is sent (Go's `Dialer.Control` runs before connect; reqwest's resolver
  runs only for names). Proven in `SafeFetcherNetworkTest` against a real local server that must see no request.
- Redirects are followed by hand (max 3) and every hop is checked again.
- **Gotchas found while building:**
  - `stream => true` makes Guzzle use its PHP stream handler, which ignores curl options: the IP check would not run.
    Guzzle 8 throws on that combination; older versions would have dropped the check silently. So: no `stream`;
    the size cap is the `progress` callback (returning true aborts), `on_headers` keeps the headers and a `sink`
    stream keeps the bytes that arrived. Laravel throws the response away on an aborted transfer.
  - Guzzle 8 refuses curl options it manages itself (`CURLOPT_PROTOCOLS_STR`, `CURLOPT_NOPROXY`): use the
    `protocols` and `proxy` request options. `proxy` with `no => ['*']` also ignores `HTTP(S)_PROXY`.
  - `Uri\WhatWg\Url::getUsername()` is null, not '', when absent.
- `markly.fetch.trusted_ips` (empty by default) lets the network test talk to a local server.
- `Tests\TestCase` calls `Http::preventStrayRequests()`: a part-3 test had been hitting example.com for real.
- Charset: header, then `<meta charset>`, converted with `mb_convert_encoding` (EUC-KR test).

## part-05: queued screenshots

Docs: Queues (jobs, `afterCommit`, `$tries`, `$timeout`, `failed()`), Processes (`start`, `waitUntil`, `stop`,
`timeout`, `preventStrayProcesses`), File Storage (local disk, `Storage::response`), Artisan Console (commands with
`#[Signature]`), Database Transactions (`lockForUpdate`), Mocking (`$this->mock`).

- New bookmark, changed URL and "다시 시도" all call `Bookmark::queueScreenshot()`: status `pending`, then
  `CaptureScreenshot` dispatched `afterCommit()`. The job carries the URL it was queued for and does nothing if the
  bookmark's URL has changed since (a newer job owns the thumbnail); the check is repeated under `lockForUpdate`.
- `ScreenshotTaker` runs headless Chromium through Laravel's `Process`. Chromium's only network path is an egress
  proxy started for that one screenshot: `php artisan markly:egress-proxy`, a `stream_select` loop that accepts
  CONNECT and absolute-URI requests, resolves the host, refuses if any address is blocked, and connects to the
  checked address. It prints `PORT`, `BLOCKED <host>` and `EXCEEDED` (64 MB budget, 32 sockets); the job reads them.
  Rust and the original run the proxy inside the server process; PHP has no async runtime in the worker, so it is a
  child process.
- Chromium flags close the side doors: `--proxy-bypass-list=<-loopback>`, `--disable-quic`, WebRTC policy, and a list
  of background features. Refuses to run as root without `SCREENSHOT_ALLOW_NO_SANDBOX=1`.
- `--screenshot=shot.jpeg` makes Chromium write a 640×400 JPEG itself, so no GD/Imagick (Rust converts PNG with `image`).
- Files: `storage/app/private/thumbnails/<22 random chars>.jpg`, served by `/thumbnails/{file}` with an immutable cache
  header (the name changes with every capture). `thumbnailUrl` is derived from `thumbnail_path`.
- Tests: `QUEUE_CONNECTION=null` in phpunit.xml and `Process::preventStrayProcesses()` in the base test case, so
  creating a bookmark in a test never launches Chromium. The job is tested with a mocked `ScreenshotTaker`; the proxy
  is tested as a real process on a real port.
- Checked end to end: `queue:work` + browser login + two bookmarks → titles, favicons and screenshots on the dashboard.

## part-06: search and cursor pagination

Docs: Pagination (cursor pagination, `cursorPaginate`, `nextCursor()`), Query Builder (`when`, grouped `orWhere`,
raw expressions with bindings).

- `q` searches title, description and URL with LIKE. `!` escapes `%` and `_` (`like ? escape '!'`) so "100%" is
  literal; works the same on SQLite, MySQL and PostgreSQL. The OR group is wrapped in `where(fn)` so it can't
  leak past the `user_id` condition.
- **Changed from the original:** the list API is cursor-based. `BookmarkList` is now `{items, total, nextCursor}`;
  the shared frontend sends `cursor` instead of `offset`/`page` and shows "더 보기" while `nextCursor` is set.
  The original used `offset = items.length` to survive deletes; a cursor survives deletes and inserts by design
  (test: delete a loaded item, the next page doesn't skip one).
- Order is `created_at desc, id desc`; the id breaks same-second ties, which a cursor needs to be exact.
- `total` is a separate `count()` on the same filters (the dashboard shows "북마크 N개").
- Checked in the browser: 44 bookmarks load as 24 + 20, the button disappears, "100%" finds one.
- A bad `limit` (`1000`, `abc`, `0`) is a 422; Rust and Go 0.4 fall back to 24.

- **Infinite scroll (post-0.4 fix, 2026-12-23):** the shared dashboard now loads the next page when the "더 보기"
  row comes within 400px of the viewport (`IntersectionObserver`); the button stays for keyboards and after an
  error, which pauses auto-loading so a failing page isn't retried in a loop. Checked in Chromium on all three
  ports: 62 bookmarks load as 24 + 24 + 14 by scrolling.
- `created_at` comes from `timestamps()` and is nullable, but cursor columns can't hold NULL (all three docs). A
  row with NULL `created_at` silently drops out of the list (tested on all three: total 63, 62 load). The models
  always set it, so only raw inserts can cause this.

## part-07: public share links

Docs: Routing (route parameter constraints), Error Handling (`respond` to customize rendered responses), Inertia
(error pages), Strings (`Str::random`), File Storage (`move`). Considered: URL Generation (signed URLs).

- `isPublic: true` on update gives the bookmark a random 22-character token and `shareUrl: /s/<token>`;
  saving as public again keeps it. New bookmarks are always private (`store` ignores `isPublic`).
- Private again: the token is cleared, so the old link 404s, and a re-share gets a new link. The screenshot file is
  renamed too, because its URL was visible on the share page and is served with an immutable cache header.
  (The original keeps the token in the row; clearing it is simpler to reason about.)
- Why a stored random token and not a signed URL: a signed URL can't be revoked without rotating the app key or
  storing state anyway, and it can't be shortened. Revocation per bookmark is the feature here.
- `/s/{token}` renders the shared `SharedBookmark` page with only the public fields (`PublicBookmark`) and the owner's
  name: no id, no favorite flag, no share URL.
- Errors on pages (403/404/419/429/500/503) render the shared Inertia `Error` page through
  `withExceptions()->respond()`; JSON and API requests keep JSON; local 500s keep Laravel's debug page.
  The 404 for `/s/...` shows the share-specific message.

## part-08: scheduled tasks and cleanup

Docs: Task Scheduling (`Schedule::command`, frequencies, `withoutOverlapping`, `schedule:work`), Artisan Console,
Queues (pruning failed jobs), File Storage (`files`, `lastModified`, `delete`).

- `markly:fail-stuck-screenshots` every 10 minutes: a bookmark `pending` for 15+ minutes lost its job (the job's
  timeout is 60 s), so it becomes `failed` and the card offers "다시 시도". If the lost job does run later, it still
  sets `ready` (it only checks the URL), so a false "failed" heals itself.
- `markly:sweep-thumbnails` daily: deletes screenshot files no bookmark references, but only files older than an
  hour, since a running job writes the file before it saves the path. Looks up paths in chunks of 500.
- `queue:prune-failed --hours=168` daily: Laravel's own command.
- Production needs one cron line, `* * * * * php artisan schedule:run`; locally `php artisan schedule:work`.
- The Inspire example command from the skeleton is gone.

## part-09: testing with fakes

Docs: Testing (HTTP tests, console tests, parallel testing), Mocking, HTTP Client (faking, stray requests),
Processes (faking, `describe`, `assertRan`, stray processes), Queues (`Queue::fake`, sync driver), File Storage
(`Storage::fake`), Socialite (`Socialite::fake`), Inertia (`assertInertia`).

Tests were written with every part; this part adds the two that tie them together and takes stock.

- `ScreenshotTakerTest`: the whole screenshot pipeline without Chromium. `Process::fake` answers the egress proxy
  with `describe()->output("PORT 4321\n...")` and the browser with a closure that writes the JPEG to the path in its
  `--screenshot=` flag. Asserts the flags that keep Chromium inside the proxy, and that an internal URL never starts
  a process (`assertNothingRan`).
- `FullFlowTest`: sign up → save a page (title from a faked page) → screenshot job runs inline (`queue.default=sync`)
  → thumbnail served → share → logged-out visitor sees it. Every outside dependency faked.
- **Found by faking:** `ScreenshotTaker` typed the proxy as `Illuminate\Process\InvokedProcess`; the fake returns
  `FakeInvokedProcess`. Typed by the contract now, which has no `stop()`, so the proxy is stopped with
  `signal(15)` + `wait()`.
- The fakes in use, by outside dependency:
  | Dependency | Fake | Where |
  | --- | --- | --- |
  | Web pages | `Http::fake`, `preventStrayRequests` (base TestCase) | PageMetaApiTest, FullFlowTest |
  | Google | `Socialite::fake` | GoogleLoginTest |
  | Chromium + proxy | `Process::fake`, `preventStrayProcesses` (base TestCase) | ScreenshotTakerTest, FullFlowTest |
  | Queue | `QUEUE_CONNECTION=null` (phpunit.xml), `Queue::fake`, sync per test | ScreenshotTest, FullFlowTest |
  | Disk | `Storage::fake` | ScreenshotTest, ShareTest, CleanupTest |
  | Real sockets on purpose | Symfony `Process` + `php -S` | SafeFetcherNetworkTest, EgressProxyTest |
- `php artisan test --parallel` (brianium/paratest): 90 tests, ~5 s; the socket tests dominate.

## part-10: ready to deploy (not deployed)

Docs: Deployment (server requirements, `optimize`, health route `/up`), Configuration (environment), Queues (running
workers, `--max-time`, pcntl), Task Scheduling (`schedule:work`), Requests (trusted proxies), Octane is not used.

Decided with the user: build and verify the deployment locally; the real deploy and the PHP/Go/Rust performance
comparison wait until the Go and Rust ports exist.

- `Dockerfile`: Node stage builds the assets; runtime is FrankenPHP on PHP 8.5 (`dunglas/frankenphp:php8.5-trixie`),
  one binary for web server + PHP, plus `pcntl` (job timeouts), `chromium`, `fonts-noto-cjk` (Korean pages in
  screenshots). Runs as user `markly` (uid 1000), so Chromium keeps its sandbox.
- `docker/entrypoint.sh`: makes the storage dirs and the SQLite file on the shared volume, migrates only where
  `RUN_MIGRATIONS=1` (the web container), runs `php artisan optimize`, then the command.
- `compose.yaml`: one image, three services: `web` (FrankenPHP `php-server`, health check on `/up`), `queue`
  (`queue:work --tries=1 --max-time=3600`), `scheduler` (`schedule:work`), one `storage` volume (DB + screenshots).
- `SecurityHeaders` middleware: nosniff, SAMEORIGIN, referrer policy; in production a CSP with `script-src 'self'`
  and nothing from Google (the redirect login needs no Google script, unlike the original).
- **Found while running the containers:**
  - `upgrade-insecure-requests` on a plain-http deployment makes the browser rewrite our own redirects to https:
    signup "hung". Now only sent when the request is https; `TRUSTED_PROXIES` lets a TLS proxy in front count.
    The Rust version sends it unconditionally in production.
  - Chromium crashed at start (SIGTRAP, crashpad "--database is required") because the FrankenPHP image sets
    `XDG_CONFIG_HOME=/config`, root-owned. Not the sandbox: `--no-sandbox` crashed too. Fix: run Chromium with
    `XDG_CONFIG_HOME`/`XDG_CACHE_HOME` in the capture's temp dir. Also `--disable-dev-shm-usage` (64 MB /dev/shm).
  - Caddy needs `/data/caddy` and `/config/caddy` owned by the non-root user.
  - Composer in the image needs `unzip`.
- Verified with podman (3 containers in a pod, shared volume, same env as compose.yaml; `podman compose` itself was
  not run because it needs the podman API socket): `/up` 200, signup, two bookmarks with titles from the pages,
  both screenshots `ready` with the sandbox on.
- Not done: a real deploy, TLS, backups of the SQLite volume, the benchmark.

## fix after part-10: Google linking and unverified passwords

Found while building the Go version (its social login docs do this): linking a Google account to an existing
account whose email this app never verified now removes that account's password and remember token, and marks the
email verified. Before, someone who signed up first with another person's address kept a working password after
the owner linked Google (account pre-hijacking). New Google accounts are marked verified too. The part-02 tag
still points at the old code; the post should show this commit.

## fix after the 0.4 upgrade: unverified Google emails, open sessions

Written for the part 2 post. An email Google hasn't verified now gets no account and no link, in all three versions,
with one message ("Google 계정의 이메일이 인증되지 않았습니다..."), as the Go and Rust social login docs do. Before,
PHP created an account for it (and marked it verified), and Go/Rust said "an account with this email exists" even
when none did. Linking in PHP also deletes the account's rows in `sessions`: `AuthenticateSession` returns early for
a user without a password, so clearing the password alone left the squatter's open sessions working. In Go and Rust,
clearing the password ends the sessions and remember cookies made with it (their social login docs).

## tests moved to Pest

The posts show Pest, the default for a new Laravel project and what the first series used, so the posts now say
`laravel new ... --pest`. Converted with `pest --drift tests` (run without the `AI_AGENT` env var, or Pest switches
to its agent output and rejects the argument), then cleaned up by hand:

- `tests/Pest.php` binds `Tests\TestCase` for `Feature` and `Unit` (both unit tests used the Laravel test case).
- Shared helpers moved there: `FAKE_JPEG` (was a class constant in two files) and `fakeBrowser()` (was a static
  method of `ScreenshotTakerTest`, also called from `FullFlowTest`).
- `expectException` became `expect(fn () => ...)->toThrow(...)`, data providers became inline `->with([...])`.
- 95 tests, 350 assertions, serial and `--parallel`. The part tags still point at the PHPUnit code; tag `pest`
  marks this commit.


## fix: each throttled route keeps its own count

Found while writing the part 4 post. `throttle:60,1`, `throttle:10,1` and `throttle:30,1` all count under one key,
the user's id (`ThrottleRequests::resolveRequestSignature` doesn't include the route), with each route checking that
shared count against its own limit. Ten `/api/meta` calls made the screenshot retry answer 429. Go and Rust don't
share here: Go shares a count only between routes with the same limit, and every Rust throttle has a `bucket`.
Now named limiters (`RateLimiter::for('meta', ...)`, `throttle:meta`), which key by limiter name.
`PageMetaApiTest` checks that 30 page reads leave the screenshot limit alone; it fails on the old routes.

## fix: network tests wait for the test server

`SafeFetcherNetworkTest` slept 300 ms after starting `php -S` and assumed the server was up. Once, with a Rust
build running alongside, it wasn't: curl failed to connect before the connect-time check could run, so the test saw
`FetchFailed` instead of `BlockedUrl`. Both tests now wait for the server's "started" line with `waitUntil`.

## fix for the part 7 post (2026-12-24)

- `setPublic(false)` moved the screenshot inside the update transaction; a rollback left the row on the old path
  (still public) with the file already renamed. Now `Storage::copy` inside, `DB::afterCommit` deletes the old
  name (runs at once outside a transaction; not on the 13.x database docs page, public method on the connection).
  Test: a rolled back change keeps the screenshot the row points at.
- Error page moved from `$exceptions->respond()` + `Inertia::render` to `Inertia::handleExceptionsUsing` (Inertia
  3.x docs, now at laravel.com/inertia/docs) with `withSharedData()`: an unmatched URL (`/nope`, `/s/short`) had an
  empty asset version and no shared props, because `HandleInertiaRequests` never ran. Test in its own `test()`:
  Inertia's shared props from an earlier request in the same test leak into the next one.
- Production check (`APP_DEBUG=false`): 404 token/short/unknown path, 419 cross-site POST, 429 all render `Error`
  with the exception's message ("The route nope could not be found.", "CSRF token mismatch.", "Too Many Attempts.").

## fix for the part 8 post (2026-12-24)

- The overlap locks get an expiry: 10 minutes for `markly:fail-stuck-screenshots`, 60 for the sweep. With a bare
  `withoutOverlapping()` a run killed mid-way leaves a lock that blocks the task for 24 hours. Checked with tinker:
  the lock row for the stuck-screenshot task now expires 600 s after it is taken.
- The sweep's cutoff comes from `time()`, the clock file times use. With `now()`, a test that travels ahead would
  have seen every file as old, including one a job had just written.

## fix for the part 10 post (2026-12-24): SQLite in WAL mode

- The first load test gave 36 requests a second on the share page and the API, against 1,600 on `/up`. Every
  page request writes the session row (`SESSION_DRIVER` defaults to `database`), and SQLite ran in its default
  rollback journal with a full sync: about 25 ms per request even alone (3 ms with `file` or `array` sessions).
- `config/database.php`: `journal_mode` `wal` and `busy_timeout` 5000, as the Go framework sets by default and
  the Rust `.env` does; `synchronous` reads `DB_SYNCHRONOUS` (unset keeps SQLite's `FULL`). Share page: 36 -> 120
  requests a second; with `DB_SYNCHRONOUS=normal`, 370.
- Not tried: FrankenPHP's worker mode or Octane. `php-server` boots the framework on every request.

## fix: IMMEDIATE transactions on SQLite (2026-12-24)

- 40 wrong-password logins sent at once got a `500` now and then: `database is locked` on the rate limiter's
  `update "cache"`. The database cache increments inside a transaction; a `DEFERRED` one starts as a reader and
  fails at once when it tries to write after another connection did, without waiting for the busy timeout.
  It happened before the WAL change too (1 run in 3), and more often after it (3 in 3).
- `transaction_mode` is `IMMEDIATE` now, as Go's driver does with `_txlock=immediate`: 5 runs, exactly 20 logins
  through and 20 `429`, no `500`. Rust and Go never failed this test.
- Rust and Go let 21 of 40 sequential logins through (all 40 at once: 20). Their limiter is a token bucket
  (rate-limiting docs), so one attempt comes back every 3 s; PHP keeps the count until the minute is over.
