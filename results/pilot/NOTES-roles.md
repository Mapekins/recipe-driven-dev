# NOTES

## Conflicts between recipes
None found. All `uses:` links resolve to existing recipes
(`auth` → `api.auth`; `posts` → `auth`, `api.posts`; `comments` → `auth`,
`posts`, `api.comments`; `search` → `posts`, `api.search`;
`roles` → `auth`, `posts`, `comments`, `api.roles`;
`api.comments` → `api.auth`, `api.posts`; `api.search` → `api.posts`;
`api.roles` → `api.auth`).
Note on apparent tension resolved per hierarchy: `api.posts`/`api.comments`
say only the author may delete, while `modules/roles` says moderator/admin
may delete any post/comment — modules/ governs behaviour, so roles extends
the delete permissions; editing another's post stays author-only per
`modules/roles` ("a moderator or an admin cannot edit another user's post").

## Implemented modules
- **auth** — register (201, unique email, password ≥ 8 chars, hashed),
  login (Sanctum token, 401 on bad credentials, 429 after 5 failed attempts
  for one email within 15 minutes, counter reset on success), `GET /me`,
  logout deletes the current token.
- **posts** — list newest-first (tie-break `id` DESC), read one,
  create/update/delete restricted to the author (403 otherwise);
  author always taken from the token, never from input.
- **comments** — list oldest-first (tie-break `id` ASC), create by logged-in
  user, delete by comment author or post author (403 otherwise);
  deleting a post cascade-deletes its comments.
- **search** — `GET /api/posts?q=...`: case-insensitive literal substring
  match on title or body, `%`/`_`/`\` escaped, order preserved from the
  post list, missing/empty `q` returns all posts.
- **roles** — `users.role` (`user` default); `GET /api/me/role`;
  `PUT /api/users/{id}/role` admin-only, 403 for non-admin and for own role,
  404 unknown user, 422 unknown/missing role; registration always creates
  `user` (sent role ignored); moderator/admin can delete any post/comment
  but cannot edit another's post; seeded admin `Admin <admin@example.lv>`
  / `admin-password` via `db:seed` in the entrypoint (idempotent
  `updateOrCreate`).

## Assumptions (missing detail | choice made)
| recipe | missing detail | choice made |
| --- | --- | --- |
| api.auth / api.posts / api.comments | exact error message texts (only `{"message": string}` shape given) | short English messages, e.g. "Post not found.", "Invalid credentials."; validation errors use Laravel's default 422 `{"message", "errors"}` format |
| api.posts / api.comments | pagination (no page size/order beyond list order stated) | no pagination — full list returned |
| api.posts / api.comments | exact `created_at` format | ISO-8601 via `toJSON()` (e.g. `2026-12-27T17:02:04.000000Z`) |
| api.search | case folding for non-ASCII letters | `LOWER()` on column and lowered term — ASCII-accurate on both SQLite (tests) and MySQL (runtime) |
| api.search | whitespace-only `q` | treated as a literal search (only missing/empty returns all) |
| modules/auth | exact 15-minute window boundary | attempts older than 15 minutes are pruned lazily on the next login attempt for that email |
| api.roles | exact error message texts | short English messages; 403 checked before 422 validation (an admin changing own role is always 403), unknown user 404 likewise before validation |
| modules.roles | role storage/representation | plain `role` string column, values `user`/`moderator`/`admin` |
| all | seed data | `roles` recipe seed (admin) is seeded by the entrypoint via `db:seed`; the previous default test user was removed |

## Verification
- `php artisan test` in the app image: 51 passed, 1 failed (209 assertions)
  — the failure is the stock `ExampleTest` (`GET /` needs an app key, absent
  in the bare image run; unrelated to any recipe). Includes new
  `tests/Feature/RoleTest.php` (11 tests: registration role ignored,
  `/me/role`, admin-only changes, self-change 403, 404/422, moderator/admin
  delete-any but edit-403, seeder admin login).
- Live smoke test against MySQL (built image + entrypoint, alternate port
  because another pilot run held 8000): migrations + `db:seed` ran, seeded
  admin logged in (`role=admin`), registering with `"role":"admin"` still
  yielded `user`, admin promoted that user to moderator, admin editing
  another's post → 403, moderator deleting it → 204, admin changing own
  role → 403.

## Unfinished items
None. All five modules (auth, posts, comments, search, roles) are implemented.
