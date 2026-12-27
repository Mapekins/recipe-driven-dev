# NOTES

## Conflicts between recipes
None found. All `uses:` links resolve to existing recipes
(`auth` → `api.auth`; `posts` → `auth`, `api.posts`; `comments` → `auth`,
`posts`, `api.comments`; `search` → `posts`, `api.search`;
`api.comments` → `api.auth`, `api.posts`; `api.search` → `api.posts`).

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

## Assumptions (missing detail | choice made)
| recipe | missing detail | choice made |
| --- | --- | --- |
| api.auth / api.posts / api.comments | exact error message texts (only `{"message": string}` shape given) | short English messages, e.g. "Post not found.", "Invalid credentials."; validation errors use Laravel's default 422 `{"message", "errors"}` format |
| api.posts / api.comments | pagination (no page size/order beyond list order stated) | no pagination — full list returned |
| api.posts / api.comments | exact `created_at` format | ISO-8601 via `toJSON()` (e.g. `2026-12-27T17:02:04.000000Z`) |
| api.search | case folding for non-ASCII letters | `LOWER()` on column and lowered term — ASCII-accurate on both SQLite (tests) and MySQL (runtime) |
| api.search | whitespace-only `q` | treated as a literal search (only missing/empty returns all) |
| modules/auth | exact 15-minute window boundary | attempts older than 15 minutes are pruned lazily on the next login attempt for that email |
| all | seed data | no recipe requires seed data; `DatabaseSeeder`'s default test user is not seeded by the entrypoint |

## Verification
- `php artisan test` in the app container: 41 passed (175 assertions),
  including new `tests/Feature/SearchTest.php` (literal `%`/`_`, case
  insensitivity, empty/missing `q`, 422 for `q` > 100 chars).
- Live smoke test against MySQL via `docker compose up`
  (http://localhost:8000): register → create posts → search verified
  case-insensitive, literal `%`/`_`, and 422 on 101-char `q`.

## Unfinished items
None. All four modules (auth, posts, comments, search) are implemented.
