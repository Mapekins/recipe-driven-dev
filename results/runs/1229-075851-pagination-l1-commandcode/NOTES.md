# Implementation Notes

## Recipe check

- `recipes/stack.recipe` present: PHP 8.4, Laravel 13, MySQL 8.4, Laravel Sanctum. Matches the existing skeleton (`composer.json`, `docker-compose.yml`).
- `recipes/modules/` contains 8 module recipes; `recipes/api/` contains a contract for every module. No `BLOCKED.md` condition applies.
- Every `uses:` link resolves to an existing recipe (`auth`, `posts`, `comments`, `tags`, `roles`, `search`, `pagination`, `attachments` and their `api.*` counterparts).
- Optional folders (`data/`, `security/`, `product/`, `ui/`, `ux/`, `tests/`, `ops/`) are absent; per spec this is not an error. Behaviour was taken from `modules/` + `api/` only.

## Modules implemented (in `uses:` order)

1. **auth** — register/login/logout/me, hashed passwords, unique email, 5-failed-login block within 15 minutes (429), reset on success. Sanctum bearer tokens.
2. **posts** — CRUD, author-only update/delete (extended by roles), newest-first list with id tie-break.
3. **comments** — list oldest-first, create as logged-in user, delete by comment author / post author (extended by roles).
4. **search** — case-insensitive literal substring match on title/body (`%`, `_`, `\` escaped, `ESCAPE` clause), `q` max 100 chars.
5. **tags** — set replaces all, trim + lowercase + dedupe + alphabetical, max 5 per post, name regex `^[a-z0-9-]+$` (1–30 chars), tag list with `posts_count` excluding unused tags, filter posts by tag case-insensitively, combinable with `q`.
6. **pagination** — see below (the focus of this run; the other modules were already present in the skeleton and were verified against their recipes).
7. **roles** — `user`/`moderator`/`admin`; admin changes another user's role, cannot change own; moderator/admin can delete any post/comment but cannot edit another's post. Seeded admin `admin@example.lv` / `admin-password`.
8. **attachments** — PNG/JPEG/PDF detected from content (`mime_content_type`), max 1048576 bytes, stored on the private `local` disk only, downloadable through the API with the stored mime type and attachment disposition, deleted with the post / on delete.

## Pagination module (`api/pagination.recipe` wins over the base list recipes)

`api.pagination` explicitly "changes the list responses of the recipes above where they differ", so it overrides:

- `GET /api/posts` now returns `{"data": [...], "meta": {"page", "per_page", "total"}}` instead of the bare `{"data": [...]}` from `api.posts`/`api.search`/`api.tags`. `total` counts all posts matching `q` + `tag` filters, not just the page.
- `GET /api/posts/{id}/comments` likewise returns `data` + `meta`, ordered oldest first.
- `page` (optional, integer ≥ 1, default 1) and `per_page` (optional, integer 1–50, default 10). Invalid values (0, negative, non-integer, `per_page` > 50) return **422**. A page past the last returns 200 with empty `data` and the correct `total`.
- `sort` on `GET /api/posts` (optional): `newest` (default: `created_at` desc, id desc), `oldest` (`created_at` asc, id asc), `most_commented` (existing-comment count desc, then newest first: `created_at` desc, id desc). Unknown sort values return **422**. All parameters (`page`, `per_page`, `sort`, `q`, `tag`) combine.
- Tag list (`GET /api/tags`) and attachment list (`GET /api/posts/{id}/attachments`) are **not** paginated and gained no `meta`, per `modules/pagination.recipe`.
- Single-object responses (post, comment, attachment) remain unwrapped, per `api.posts` / `api.comments` / `api.attachments`.

Implementation: slicing with `skip`/`take` plus a cloned `count()` for `total` in `PostController@index` / `CommentController@index`, rather than Laravel's `paginate()`, so the JSON shape is exactly `{"data", "meta": {"page", "per_page", "total"}}` with no extra keys.

## Conflicts and resolutions

| recipes | conflict | resolution |
| --- | --- | --- |
| `api.posts` + `api.search` + `api.tags` vs `api.pagination` | List responses: bare `{"data"}` vs paginated `{"data", "meta"}` | `api.pagination` wins (more specific, states it overrides the others where they differ). |
| `api.posts` ("author" only) vs `modules/roles` + `api.roles` | Who may delete a post/comment | Roles module extends delete permission to moderator/admin; edit stays author-only. Implemented in `PostController@destroy`, `CommentController@destroy`. |
| `api.comments` ("comment author or post author") vs `modules/roles` | Comment deletion | Moderator/admin added as deleters. |

No other disagreements found between module and API recipes.

## Assumptions (missing detail | choice made)

| recipe | missing detail | choice made |
| --- | --- | --- |
| `api.pagination` | Behaviour for an unknown `sort` value | 422 validation error (`sort` must be one of `newest`, `oldest`, `most_commented`), consistent with "invalid parameter: 422". |
| `api.pagination` | Tie-break for `oldest` when `created_at` is equal | `id` ascending (mirrors the documented newest/id-descending rule from `modules/posts`). |
| `api.pagination` | Tie-break for `most_commented` when count and `created_at` are equal | `id` descending (newest first). |
| `api.pagination` | Extra keys in `meta` (e.g. `last_page`) | None — only the three specified keys (`page`, `per_page`, `total`). |
| `api.posts` / `api.comments` | Format of `created_at` | ISO-8601 via Carbon `toJSON()` (Laravel default). |
| `api.tags` | `tag` filter for a name that fails the tag-name pattern | Treated as a normal (non-matching) filter returning an empty page, not a 422 — the recipe only specifies case-insensitive matching. |
| `api.attachments` | Error message texts | Laravel-default style `{"message": ...}` / validation errors; status codes and fields exactly as specified. |
| `modules/auth` | Whether failed-login counting is per email string or per account | Per email string as submitted (counts attempts even for unknown emails), attempts older than 15 minutes expire. |
| — (runtime) | Cold-start DB race: the entrypoint's readiness probe could connect to MySQL's temporary init server, losing the seed silently | `docker/entrypoint.sh` now requires a real `SELECT 1` and retries migrate+seed until the seeded admin row is verified present. No recipe change; `recipes/` untouched. |

Also hardened `TagController@update`: non-string tag entries now reach validation (422) instead of raising a TypeError on `trim()`.

## Verification

- `php artisan test` in the app container: **88 passed** (410 assertions), including a new `tests/Feature/PaginationTest.php` covering defaults, bounds, invalid parameters (422), all three sorts with tie-breaks, page-after-last, meta totals under combined `q`+`tag` filtering, comment pagination, and that tags/attachments stay unpaginated.
- `docker compose up` (fresh volumes, cold MySQL): migrations + admin seed complete, app serves on http://localhost:8000; verified live: `GET /api/posts?per_page=2&sort=most_commented` returns `data`+`meta`, `per_page=51` returns 422, seeded admin login returns a token.

## Unfinished items

None. All eight modules are implemented and the runtime contract (`docker compose up` → http://localhost:8000 with migrations and seed data) is satisfied.
