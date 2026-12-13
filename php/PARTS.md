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
