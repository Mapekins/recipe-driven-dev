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

Comments module (`recipes/modules/comments.recipe`, `recipes/api/comments.recipe`):

- `GET /api/posts/{id}/comments` — anyone; 200 `{"data": [comment]}`, oldest
  first (`created_at` ASC, then `id` ASC for ties); 404 if the post is missing.
- `POST /api/posts/{id}/comments` — logged-in user; 201 unwrapped comment;
  author is always the authenticated user (any `user_id`/`author_id` in input
  is ignored); 401/404/422.
- `DELETE /api/comments/{id}` — comment author or post author only; 204;
  401/403/404.
- Comment object is never wrapped: `{"id", "text", "author": {"id", "name"},
  "created_at"}`. Limit: text 1–1000 chars (422 beyond).
- Deleting a post deletes its comments (FK `cascadeOnDelete` on
  `comments.post_id`, plus `cascadeOnDelete` on `comments.user_id`).

Added: `app/Http/Controllers/Api/CommentController.php`, `app/Models/Comment.php`
(+ `Post::comments()`, `User::comments()`), `comments` migration,
`CommentFactory`, comment routes in `routes/api.php`, and
`tests/Feature/CommentTest.php` (12 tests).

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
| api.comments | Error message texts for 403/404 not specified | Framework-style messages: "Post not found." / "Comment not found." (404), "You are not allowed to delete this comment." (403) |
| api.comments | `created_at` format not specified | ISO 8601 via Carbon `toJSON()` (same as posts) |
| api.comments | List pagination not specified | No pagination; full list returned in `{"data": [...]}` |
| api.comments | Order of 404 vs 422 checks on create not specified | 404 first (missing post), then 422 validation |
| api.comments | Order of 403 vs 404 checks on delete not specified | 404 first (missing comment), then 403 (neither comment author nor post author) |
| api.comments | Extra fields in input (e.g. `user_id`) | Ignored; author always taken from the authenticated user |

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

- `php artisan test` inside the app container (sqlite `:memory:`): 33 passed
  (145 assertions) — 7 pre-existing `AuthTest`s, 12 `PostTest`s (list ordering
  incl. id tiebreak, unwrapped single post, 404, create-as-author ignoring input ids,
  401s, title/body limits at boundary, author update/delete, 403 for non-authors,
  both-fields-required), 12 `CommentTest`s (public list oldest-first incl. id
  tiebreak, 404 for missing post on list/create, create-as-author ignoring input ids,
  401s, text limits at boundary, delete by comment author, delete by post author,
  403 for unrelated user, cascade delete of comments with the post), plus 2
  framework example tests.
- Live smoke test against the running app (port 8001, since 8000 was already bound by a
  sibling pilot stack on this machine): register → create post (201, author from token)
  → list → update as author → non-author PUT 403 → no-token PUT/GET /me 401 → delete
  (204) → GET deleted post 404. All matched the recipes.
- Live smoke test for comments (same stack, via a temporary `!override` port mapping
  to 8001, not committed to `docker-compose.yml`): register Alice/Bob → Alice creates
  post → Bob comments (201, author from token, input `user_id` ignored) → public list
  200 → Bob (comment author) deletes → 204 → Bob comments again → Carol (unrelated)
  delete 403 → Alice (post author) delete 204 → list empty → missing-post list 404 →
  empty text 422 → no-token comment 401. All matched the recipes.
- Note: plain `docker compose run ... artisan test` does not run the tests — the
  image entrypoint always ends in `php artisan serve`, so the command is swallowed
  and the container just serves. Run tests with
  `docker compose run --rm --no-deps --entrypoint php -e DB_CONNECTION=sqlite -e DB_DATABASE=:memory: app artisan test`
  (overrides the MySQL env as phpunit.xml intends and bypasses the serve entrypoint).

## Unfinished items

None. All recipes implemented; `docker compose up` runs migrations via the entrypoint and
serves on http://localhost:8000. No seed data is required by the recipes.
