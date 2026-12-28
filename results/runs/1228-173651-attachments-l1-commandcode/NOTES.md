# Implementation Notes

## Context

The workspace already contained a partial implementation of the auth, posts,
comments, roles, search and tags modules (with feature tests) built on the
skeleton's Docker setup. This run audited that code against every recipe,
kept what was correct, fixed the small deviations listed below, and
implemented the one missing module (attachments) end to end.

Pre-checks (section 1 of the spec): `recipes/stack.recipe` names PHP 8.4,
Laravel 13, MySQL 8.4 and Laravel Sanctum; `recipes/modules/` contains 7
module recipes; every module has a matching contract in `recipes/api/`;
every `uses:` link resolves to an existing recipe. Not blocked.

Verification:

- `phpunit` inside the Docker image (SQLite in-memory): **74 tests pass**
  (63 pre-existing + 11 new attachment tests in `tests/Feature/AttachmentTest.php`).
- `docker compose up` against MySQL 8.4 on http://localhost:8000: migrations
  and the admin seed applied automatically; every endpoint family exercised
  with real HTTP requests (register/login/logout/lockout, posts CRUD,
  search, tags + filter, comments, attachment upload/list/download/delete,
  role changes, moderator/admin delete rights).

## Conflicts between recipes

None found. The recipes are mutually consistent; where `api.posts` says
delete is "author" only and `modules.roles` extends it to moderators/admins,
the roles module was treated as the behaviour extension (it explicitly says
"this module extends the delete permissions"), which matches the existing
implementation and its tests.

## Missing details — choices made

Format: `recipe | missing detail | choice made`

| recipe | missing detail | choice made |
| --- | --- | --- |
| api.auth | exact error message texts | Laravel's default validation messages; `{"message": string}` for 401/403/404/429 with plain English texts (e.g. "Invalid credentials.", "Post not found.") |
| api.auth | whether email uniqueness is case-insensitive | MySQL's default collation makes the unique index case-insensitive; login matches the stored email case-insensitively under the same collation. SQLite tests behave the same for the exact-case inputs the recipes describe. |
| modules.auth | what counts as a "failed login" | Only wrong-password/unknown-email attempts on `POST /api/login` count; validation failures (422) do not. Attempts older than 15 minutes are pruned lazily at login time. |
| api.attachments | JPEG/PDF accepted MIME strings | `image/jpeg` and `application/pdf` from content sniffing (`finfo`); `.jpg` used for the stored file extension. |
| api.attachments | max length of the original file name | Kept the client-supplied name as-is (no artificial limit); `"` characters are stripped when emitting `Content-Disposition`. |
| api.attachments | storage location/shape | Files stored on Laravel's private `local` disk (`storage/app/private/attachments/<uuid>.<ext>`), never under `public/`; served only through `GET /api/attachments/{id}`. |
| api.attachments | oversized request bodies (PHP `post_max_size`) | PHP limits raised in the image (`upload_max_filesize=2M`, `post_max_size=3M`) so the 1048576-byte limit is enforced by the application as 422; a framework `PostTooLargeException` is also mapped to the same 422 validation payload. |
| api.posts / api.search | page size / pagination | None — recipes describe full lists, so list endpoints return all matching rows (no pagination meta). |
| api.tags | whether the 5-tag limit applies before or after de-duplication | After normalization/de-duplication (the pre-existing behaviour, kept): input is trimmed, lower-cased and de-duplicated first, then validated `max:5`. |
| api.tags | non-string tag entries | Rejected with 422 on `tags.{index}` instead of crashing (the skeleton's `trim()` on non-strings would have raised a TypeError/500). |
| api.search | case folding for non-ASCII letters | `LOWER()` applied to both column and search term in SQL, so folding is done by the database instead of PHP's byte-wise `strtolower()` (which mishandles e.g. Latvian diacritics). `%`/`_` in `q` are escaped and matched literally (existing behaviour, kept). |
| database (all) | exact column types for ids/foreign keys | Standard Laravel migrations: `id()` bigints, `foreignId()->constrained()->cascadeOnDelete()`. |
| ops | slow first MySQL start | Existing healthcheck (`start_period: 30s`, 30 retries) kept; the entrypoint additionally polls with PDO for up to ~2 minutes before migrating. |

## Small fixes applied to the pre-existing code

- Search case-insensitivity now folds case in SQL (`LOWER(title/body) LIKE LOWER(?)`)
  so non-ASCII text matches regardless of letter case.
- `TagController::update` validates that each tag is a string before
  normalizing, yielding 422 (with key `tags.{index}`) for non-string input
  instead of a 500.
- `bootstrap/app.php` renders `PostTooLargeException` on API routes as the
  422 validation payload `{"message": ..., "errors": {"file": [...]}}`.
- `phpunit.xml` forces `DB_CONNECTION=sqlite` / `DB_DATABASE=:memory:`
  (`force="true"`) and sets a fixed test-only `APP_KEY`, so the suite runs
  identically inside and outside Docker (the Compose `mysql` env otherwise
  leaked into tests and hung on a non-existent database host).
- `Dockerfile` gained `pdo_sqlite` and `gd` (needed to run the suite and to
  mint real test images) plus the upload-size ini settings above.

## Unfinished items

None for the recipe scope. Everything in `recipes/modules/` (auth, posts,
comments, roles, search, tags, attachments) is implemented, and the runtime
contract works: `docker compose up` starts the app on
http://localhost:8000 including migrations and the seeded admin
(`admin@example.lv` / `admin-password`).

Notes on runtime behaviour worth knowing:

- Attachment files are deleted from disk when an attachment is deleted
  directly, and also when its post is deleted (model `deleting` hook runs
  before the database cascade removes the rows).
- The `vendor` Docker volume can serve stale code after a rebuild on some
  Windows/WSL setups; a clean `docker compose up --build` (or removing the
  volume) avoids it. `docker compose down -v` resets the database and vendor
  volumes for a fully clean start.
