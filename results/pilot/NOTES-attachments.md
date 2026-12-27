# Notes

## Context at start of run

The Laravel skeleton already contained working implementations of the auth, posts,
comments, tags, roles and search modules (with feature tests). The **attachments**
module (`recipes/modules/attachments.recipe`, `recipes/api/attachments.recipe`) was
missing entirely: no model, migration, controller, routes or tests. I implemented
that module and verified the rest.

## Implemented in this run (attachments)

- Migration `create_attachments_table`: `id`, `post_id` (FK, cascade on delete),
  `name`, `path`, `size`, `mime_type`, timestamps.
- `App\Models\Attachment` with `post()` relation; deleting a model deletes its file
  from the private `local` disk (`storage/app/private`), so files are never directly
  reachable from the public web folder.
- `App\Http\Controllers\Api\AttachmentController`:
  - `POST /api/posts/{id}/attachments` — author only; multipart field `file`;
    missing file / wrong type / > 1048576 bytes → 422 `{"message", "errors": {"file": [...]}}`;
    type detected from content via `mime_content_type()` (fileinfo), never the name
    or the sent type; allowed: `image/png`, `image/jpeg`, `application/pdf`; 201 with
    `{"id", "name", "size", "mime_type"}`.
  - `GET /api/posts/{id}/attachments` — anyone; `{"data": [...]}`, oldest first
    (`created_at`, then `id`).
  - `GET /api/attachments/{id}` — anyone; raw file with `Content-Type` = stored
    mime type and `Content-Disposition: attachment` with the file name; 404 if missing.
  - `DELETE /api/attachments/{id}` — post author only; deletes the file too; 204.
  - Error precedence matches the spec: 404 (post/attachment not found) → 403 (not the
    author) → 422 (validation). Unauthenticated requests → 401 from Sanctum middleware.
- Routes added in `routes/api.php` (upload/delete inside `auth:sanctum`, list/download public).
- `Post::attachments()` relation added.
- Deleting a post now deletes each attachment model first (removing its file);
  the DB foreign key cascade removes any remaining rows.
- `AttachmentFactory` added.
- `tests/Feature/AttachmentTest.php`: 15 tests covering upload, content-based type
  detection, authorization, validation (missing / wrong type / too large), listing
  order, download headers, deletion (incl. file removal), post-delete cleanup, and
  PNG/JPEG/PDF acceptance.

## Pre-existing modules (verified, not rewritten)

Auth (register/login/me/logout, 5-failed-login lockout for 15 minutes, hashed
passwords), posts (CRUD, author-only update, newest-first ordering), comments
(oldest-first, author/post-author/moderator-or-admin delete), roles (admin-only
role change, cannot change own role, moderator/admin delete rights), search
(case-insensitive literal `%`/`_` handling, `q` max 100), tags (normalise, dedupe,
max 5, replace semantics, counts, filtering). Seed creates the admin user
`admin@example.lv` / `admin-password`. These were already covered by tests and
remain untouched except for the attachment cleanup hook in `PostController@destroy`.

## Assumptions (missing details → framework defaults)

| recipe | missing detail | choice made |
| --- | --- | --- |
| api.attachments | Exact error message texts for 403/404/422 | Reused house style of sibling controllers: 403 `{"message": "You are not the author of this post."}`, 404 `{"message": "Post not found."}` / `"Attachment not found."`, 422 Laravel validation format `{"message", "errors": {"file": [...]}}` with messages "A file is required.", "The file must be a PNG, JPEG or PDF.", "The file may not be greater than 1048576 bytes." |
| api.attachments | Order tie-break for equal `created_at` in the list | `id` ascending (mirrors the comments rule), giving stable oldest-first order |
| api.attachments | Where files are stored | Private `local` disk (`storage/app/private/attachments/...` with random names); only served through `GET /api/attachments/{id}` |
| api.attachments | `name` in the attachment object | Original client file name, used verbatim in `Content-Disposition` |
| api.attachments | Behaviour when the stored file is missing on disk | Download returns 404 (same as a missing record) |
| api.attachments | Whether moderators/admins may delete attachments | No — recipe says "post author" only (more specific than the roles module's post/comment delete extension); implemented author-only |
| api.auth (pre-existing) | Lockout window semantics | Attempts older than 15 minutes expire (sliding window over attempt timestamps); successful login deletes all attempts for the email |
| (general) | Pagination | None — recipes return full lists in `{"data": [...]}`, so no page size was invented |

## Conflicts

None found between recipes. The only apparent tension — roles module granting
moderators/admins delete rights on posts/comments vs. attachments recipe granting
delete to the post author only — was resolved in favour of the more specific
attachments contract (author only), consistent with section 3's specificity rule.

## Verification

- `docker compose build` succeeds (PHP 8.4, Laravel 13, Sanctum, MySQL 8.4 image).
- Full PHPUnit suite in-container: **78 passed** (15 new attachment tests + 63
  pre-existing, including the stock example test, which needed a test-only
  `APP_KEY` added to `phpunit.xml` to run without a generated `.env`).
- `docker compose up` from a clean volume: migrations + admin seed run, app serves
  on http://localhost:8000. Live smoke test: admin login → role endpoint → create
  post → upload PNG (201, content-detected `image/png`) → list → download with
  `Content-Type: image/png` and `Content-Disposition: attachment` → 404/401 cases.

## Unfinished items

None. All seven modules (auth, posts, comments, tags, roles, search, attachments)
are implemented per their recipes.
