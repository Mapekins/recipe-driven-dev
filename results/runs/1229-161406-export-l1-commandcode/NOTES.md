# Implementation notes

Stack: PHP 8.4, Laravel 13, MySQL 8.4, Laravel Sanctum (per `recipes/stack.recipe`).
`docker compose up` starts the app on http://localhost:8000 with migrations and the
seeded admin (`admin@example.lv` / `admin-password`) via `docker/entrypoint.sh`.

All modules in `recipes/modules/` are implemented: auth, posts, comments, tags,
roles, notifications, attachments, export, pagination, search. Routes, field
names, status codes and error formats follow `recipes/api/` exactly.

## Assumptions (missing details)

Format: `recipe | missing detail | choice made`

- `api.export | format of the created_at column values | ISO-8601 via `toJSON()` (e.g. `2026-12-29T14:33:05.000000Z`), same rendering as the JSON `created_at` fields`
- `api.export | which values the formula guard applies to | every text cell (title, author, tags); guarded only when the very first character is =, +, - or @ — a leading space means no guard, `id`/`created_at`/`comments_count` are never guarded`
- `api.export | meaning of all values other than all=1 | own posts; all=1 without the admin role returns 403 {"message": ...}`
- `api.export | line endings | PHP fputcsv default (\n); standard RFC-4180-style quoting for commas, quotes and newlines`
- `api.attachments | exact error bodies | 422 {"message", "errors": {"file": [...]}} via Laravel ValidationException, consistent with api.auth formats`
- `api.auth | login throttle window | failed attempts older than 15 minutes are pruned lazily on login; 5 recent failures -> 429, success clears the counter`
- `api.notifications | notification ordering ties | newest first by created_at, ties by id descending`
- `api.pagination | empty page/page params | defaults page=1, per_page=10; non-integer or out-of-range values -> 422`
- whole app | `recipes/ has no data/, security/, product/, ui/, ux/, tests/ or ops/ folders | treated as optional per task section 2; schema, permissions and limits taken from modules/ + api/ recipes`

## Conflicts

None found between recipes. `api.pagination` explicitly overrides the bare list
responses of `api.posts`/`api.comments`/`api.search` (adds `meta`, `sort`, `page`,
`per_page`), and `api.notifications` extends the meta with `unread`; both are
applied. `modules/roles` extends the delete permissions of `api.posts` and
`api.comments` (moderator/admin may delete any post/comment but still may not
edit another user's post); implemented accordingly.

## Pre-existing code

The repository already contained a Laravel 13 skeleton implementing auth, posts,
comments, tags, roles, notifications, attachments, pagination and search,
including migrations, seeders, factories and feature tests. This run verified
that code against every recipe and added the one missing piece:

- `GET /api/posts/export` (`ExportController`, route registered before
  `GET /api/posts/{id}` so `export` is not captured as an id):
  own posts by default, `all=1` admin-only, `q`/`tag` filters identical to the
  post list, unpaginated newest-first (id-desc tie-break), columns
  `id,title,author,created_at,comments_count,tags`, tags joined with `;`,
  formula-prefix guard, `text/csv; charset=utf-8`, `posts.csv` attachment.
- `tests/Feature/ExportTest.php` covering the export recipe.

## Verification

- Feature/unit suite: 119 tests passed (653 assertions), run in the app Docker
  image against SQLite in-memory (`php artisan test`).
- `docker compose up` verified end-to-end: MySQL 8.4 healthy, migrations and
  admin seed applied, app serving on :8000. Smoke test: admin login, post
  creation, CSV export (headers, quoting, formula guard), 401 without a token,
  `/api/me/role` — all correct against MySQL.

## Unfinished items

None. All modules from the recipes are implemented and the application starts
with `docker compose up`.
