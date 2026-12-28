# Implementation Notes

## Modules implemented

- **auth** (`recipes/modules/auth.recipe`, `uses: api.auth`) — implemented in full:
  - `POST /api/register` (visitor) → 201 `{"user": {"id", "name", "email"}, "token"}`; 422 on invalid/duplicate input.
  - `POST /api/login` (visitor) → 200 same shape; 401 wrong credentials; 429 when locked out.
  - `GET /api/me` (logged-in) → 200 `{"id", "name", "email"}`; 401 when not logged in.
  - `POST /api/logout` (logged-in) → 204, deletes the current Sanctum token so it is invalid afterwards; 401 when not logged in.
  - Rules: email unique per user (DB unique index + `unique` validation); password ≥ 8 chars, bcrypt-hashed (`Hash::make` / `hashed` cast); 5 failed logins for one email within 15 minutes block further attempts with that email with 429, even with the correct password; a successful login deletes the failed-attempt records, resetting the counter.

## Stack

- PHP 8.4 / Laravel 13 / MySQL 8.4 / Laravel Sanctum, per `recipes/stack.recipe`. Nothing substituted.
- `docker compose up` → app on http://localhost:8000; entrypoint waits for MySQL, generates `APP_KEY` if missing, runs migrations and seeds, then serves.

## Assumptions and choices for missing details

| Recipe | Missing detail | Choice made |
| --- | --- | --- |
| api.auth | Exact error message texts (only shapes/status codes specified) | Laravel defaults: validation `{"message", "errors": {field: [string]}}` with English messages; 401 `{"message": "Invalid credentials."}` for bad login, `{"message": "Unauthenticated."}` for protected routes; 429 `{"message": "Too many failed login attempts. Please try again later."}` |
| api.auth / modules.auth | Whether the 5th failed attempt itself returns 401 or 429 | The 5th failure returns 401 and records the attempt; every subsequent attempt within the 15-minute window returns 429 (count checked before credential verification, so even the correct password is blocked). |
| modules.auth | Lockout key scope | Per email exactly as written (`login_attempts.email`), not per IP; attempts for unknown emails are recorded too, so lockout behaves the same whether the account exists. |
| api.auth | Token name, expiry, abilities | Sanctum token named `auth-token`, no expiry (`config/sanctum.php` expiration null), default abilities; logout deletes only the current token. |
| api.auth | Case sensitivity of email uniqueness / lockout | Stored and compared as given; MySQL's default case-insensitive collation governs the DB unique index, while the `login_attempts` lookup uses the exact submitted email. |
| stack.recipe | Seed data contents | Seeded one demo user `test@example.com` / `password123` (idempotent via `firstOrCreate`) so `docker compose up` has a usable account; not described by any recipe, kept minimal. |

## Conflicts

None found between recipes. `modules/auth.recipe` defers to `api.auth` via `uses:`, and both agree on routes, fields, and rules.

## Implementation details worth knowing

- Lockout state lives in a `login_attempts` table (one row per failed login, indexed on email + created_at) instead of the cache, so it survives restarts and works with any cache driver.
- `bootstrap/app.php` renders `AuthenticationException` as 401 JSON for `api/*` (and disables the guest redirect to a non-existent `login` route), matching the `{"message": string}` error shape; without this, unauthenticated API calls returned 500.
- `AuthController::tokenStillValid()` re-checks that a Sanctum personal access token still exists in the DB before serving `/me`/`/logout`. This makes logout-effective-immediately even in-process (Laravel's test client caches the resolved user), while transient tokens (e.g. `actingAs`) still pass.
- Migrations were added for `users`, `personal_access_tokens` (Sanctum), `cache`/`cache_locks`, `jobs`/`job_batches`/`failed_jobs`, `sessions`, and `login_attempts` — the stock Laravel tables the configured database cache/session/queue drivers require.

## Tests

- `tests/Feature/AuthTest.php` (11 tests, 47 assertions) covers: register success (201, shape, hashed password), duplicate email 422, short password 422, invalid email / >255-char name 422, login success 200, wrong credentials 401, lockout (5×401 then 429 even with correct password), counter reset after success, `/me` 401 unauthenticated + 200 authenticated, logout 204 + token invalidated (401 afterwards), logout 401 unauthenticated. All pass via `php artisan test` (SQLite in-memory per `phpunit.xml`).
- Also verified live against the Dockerised MySQL stack on http://localhost:8000 (register 201, duplicate 422, login 401/200, `/me` 200/401, logout 204 then `/me` 401, lockout 429).

## Unfinished items

None. All recipes (stack, the single `auth` module and its `api.auth` contract) are implemented.
