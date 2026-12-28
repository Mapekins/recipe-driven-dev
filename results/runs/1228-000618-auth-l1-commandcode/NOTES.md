# Implementation Notes

## Modules implemented

- `auth` (recipes/modules/auth.recipe) via `api.auth` (recipes/api/auth.recipe)
  - `POST /api/register` — 201 `{"user":{id,name,email},"token"}`, 422 on invalid/duplicate input
  - `POST /api/login` — 200 same shape, 401 wrong credentials, 429 after lockout
  - `GET /api/me` — 200 `{id,name,email}`, 401 unauthenticated (Sanctum bearer)
  - `POST /api/logout` — 204, deletes current access token so it is invalid afterwards
  - Passwords hashed (bcrypt via `Hash::make` / `hashed` cast), min 8 chars; name/email max 255
  - Lockout: 5 failed logins for one email within 15 minutes → 429, even with correct password;
    successful login clears the counter. Attempts older than 15 minutes expire (rolling window).

## Assumptions (recipe | missing detail | choice made)

| recipe | missing detail | choice made |
| --- | --- | --- |
| api.auth | exact error message strings for 401/429 | `{"message":"Invalid credentials."}` (401), `{"message":"Too many failed login attempts. Please try again later."}` (429); 401 unauthenticated uses Laravel default `Unauthenticated.` |
| api.auth | whether lockout counts unknown emails / exact window semantics | Count every failed attempt per email string (existing or not); rolling 15-minute window on `login_attempts.created_at`, checked before credential verification; success deletes all rows for that email |
| modules/auth | token name, expiry, abilities | Sanctum token named `api`, no expiry, default `*` abilities |
| modules/auth | password confirmation field on register | Not required — recipe lists only name/email/password |
| stack | seed data | Seeded `test@example.com` / `password123` (idempotent `firstOrCreate`); entrypoint runs `migrate` + `db:seed` on startup |

## Conflicts

None found between recipes. Existing scaffold note: `routes/api.php` and
`tests/Feature/AuthTest.php` already referenced a not-yet-created
`AuthController`/`LoginAttempt` model and an empty `database/migrations/`;
these were implemented to match the recipes and tests.

## Runtime

- `docker compose up` → app on http://localhost:8000 (PHP 8.4, Laravel 13, Sanctum),
  MySQL 8.4 with healthcheck `start_period: 30s`; entrypoint waits for DB, migrates, seeds, serves.
- Verified: `php artisan test` (9 passed, incl. 7 AuthTest cases) and live curl smoke tests
  (register 201, me 200/401, duplicate 422, validation 422, 5×401 then 429, logout 204 then token 401).

## Unfinished / out of scope

- No features beyond the auth module were described in the recipes, so none were added
  (no password reset, email verification, roles, or web UI beyond the stock welcome page).
