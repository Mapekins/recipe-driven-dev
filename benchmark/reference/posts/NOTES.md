# Implementation Notes

## Implemented

Auth module (`recipes/modules/auth.recipe`, `recipes/api/auth.recipe`):

- `POST /api/register` — visitor; validates name/email/password; creates user with
  hashed password; returns 201 `{"user": {"id","name","email"}, "token"}`.
- `POST /api/login` — visitor; 200 with user + token on success; 401 on wrong
  credentials; 429 after lockout (see below).
- `GET /api/me` — authenticated (Sanctum bearer token); 200 `{"id","name","email"}`; 401 otherwise.
- `POST /api/logout` — authenticated; deletes the current access token (204),
  making the token invalid immediately.

Rules enforced server-side:

- Email unique per user (DB unique + validation `unique:users,email`).
- Password minimum 8 characters (`Password::min(8)`), stored hashed
  (Laravel `hashed` cast / bcrypt).
- 5 failed logins for one email within 15 minutes block further attempts with
  that email (429), even with the correct password. Attempts older than
  15 minutes are pruned at login time, so the block lifts after the window.
- Successful login deletes all recorded failed attempts for that email (counter reset).

Validation errors use Laravel's default JSON format, matching the recipe:
422 `{"message": string, "errors": {field: [string]}}`. Other errors return
`{"message": string}`.

Token implementation: Laravel Sanctum plain-text tokens (`personal_access_tokens`).

Posts module (`recipes/modules/posts.recipe`, `recipes/api/posts.recipe`):

- `GET /api/posts` — anyone; 200 `{"data": [post]}`, newest first (`created_at`
  DESC, then `id` DESC for ties).
- `GET /api/posts/{id}` — anyone; 200 unwrapped post; 404 if missing.
- `POST /api/posts` — logged-in user; 201 unwrapped post; author is always the
  authenticated user (any `user_id`/`author_id` in input is ignored); 401/422.
- `PUT /api/posts/{id}` — author only; title and body both required; 200 post;
  401/403/404/422.
- `DELETE /api/posts/{id}` — author only; 204; 401/403/404.
- Post object is never wrapped: `{"id", "title", "body", "author": {"id", "name"},
  "created_at"}`. Limits: title 1–150 chars, body 1–5000 chars (422 beyond).

Added: `app/Http/Controllers/Api/PostController.php`, `app/Models/Post.php`
(+ `User::posts()`), `posts` migration, `PostFactory`, posts routes in
`routes/api.php`, and `tests/Feature/PostTest.php` (12 tests).

Unauthenticated API requests now return 401 JSON instead of a redirect to the
undefined `login` route (which produced a 500 for non-JSON requests):
`$middleware->redirectGuestsTo(...)` in `bootstrap/app.php` returns `null`
for `api/*` requests.

## Assumptions (missing details)

| recipe | missing detail | choice made |
| --- | --- | --- |
| api.auth | Error message texts for 401/429 not specified | Framework-style messages: "Invalid credentials." (401), "Too many login attempts. Please try again later." (429) |
| api.auth | Token name/scope not specified | Sanctum token named `api`, no abilities restriction |
| modules/auth | Whether failed logins for non-existent emails count toward lockout | Counted (attempt recorded for the submitted email regardless of account existence) |
| api.auth | `GET /api/me` response envelope | Bare user object `{"id","name","email"}` exactly as written (register/login wrap it in `{"user": ...}`) |
| api.posts | Error message texts for 403/404 not specified | Framework-style messages: "Post not found." (404), "You are not the author of this post." (403) |
| api.posts | `created_at` format not specified | ISO 8601 via Carbon `toJSON()` |
| api.posts | List pagination not specified | No pagination; full list returned in `{"data": [...]}` |
| api.posts | Order of 403 vs 404 checks on update/delete not specified | 404 first (missing post), then 403 (not the author), matching the error listing order |
| api.posts | Extra fields in input (e.g. `user_id`) | Ignored; author always taken from the authenticated user |

## Conflicts

None found between recipes.

## Pre-existing scaffold (already in repo, extended not replaced)

- `routes/api.php`, `app/Models/User.php` (Sanctum `HasApiTokens`, `hashed` password cast),
  migrations for `users` and `personal_access_tokens`, Docker/MySQL setup were already present.
- Added: `app/Http/Controllers/Api/AuthController.php`,
  `app/Models/LoginAttempt.php`, `login_attempts` migration (already present, model was missing).
- `docker-compose.yml`: removed host `3306:3306` mapping for `db` (port already allocated on
  this machine by another project; the app reaches MySQL over the compose network, so host
  exposure is unnecessary) and added a named `vendor` volume so the bind mount `.:/app` does
  not shadow the image's Composer-installed `vendor/` directory (which previously forced a
  slow in-container reinstall on every start and left `vendor/autoload.php` missing at boot).
- `bootstrap/app.php`: guest redirect disabled for `api/*` (see Posts above).

## Verification

- `php artisan test` inside the app container (sqlite `:memory:`): 21 passed
  (104 assertions) — 7 pre-existing `AuthTest`s, 12 new `PostTest`s (list ordering
  incl. id tiebreak, unwrapped single post, 404, create-as-author ignoring input ids,
  401s, title/body limits at boundary, author update/delete, 403 for non-authors,
  both-fields-required), plus 2 framework example tests.
- Live smoke test against the running app (port 8001, since 8000 was already bound by a
  sibling pilot stack on this machine): register → create post (201, author from token)
  → list → update as author → non-author PUT 403 → no-token PUT/GET /me 401 → delete
  (204) → GET deleted post 404. All matched the recipes.
- Note: plain `docker compose run ... artisan test` inherits the compose MySQL env and
  fails to connect; tests must be run overriding `DB_CONNECTION=sqlite`,
  `DB_DATABASE=:memory:` (as phpunit.xml intends).

## Unfinished items

None. All recipes implemented; `docker compose up` runs migrations via the entrypoint and
serves on http://localhost:8000. No seed data is required by the recipes.
