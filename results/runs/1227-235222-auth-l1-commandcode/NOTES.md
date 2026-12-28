# Notes

## Recipe conflicts

No conflicts found between recipes.

## Assumptions (recipe | missing detail | choice made)

- `api.auth` | exact text of 401 and 429 error messages | 401: `Invalid credentials.`; 429: `Too many login attempts. Please try again later.`
- `api.auth` | validation behaviour on `POST /api/login` for missing/invalid email or missing password | standard Laravel 422 validation response `{"message": ..., "errors": {...}}`
- `api.auth` | token name and abilities | Sanctum token named `api` with default abilities (`*`)
- `api.auth` | logout response body | empty body (`204 No Content`)
- `modules.auth` | email case handling | emails are trimmed and lowercased on register and login; uniqueness and attempt tracking use the normalized email
- `modules.auth` | failed logins for an email with no registered user | recorded in `login_attempts` and counted toward the same 5-attempts-per-15-minutes limit
- `modules.auth` | meaning of "within 15 minutes" | attempts with `created_at >= now() - 15 minutes` count; older attempts are ignored
- `modules.auth` | order of validation vs. lockout on login | request validation (422) runs before the failed-attempt check (429)
- `modules.auth` | token lifetime | Sanctum default (no expiration)
- `data` | schema for auth entities | standard Laravel `users`, `password_reset_tokens`, `sessions`, `personal_access_tokens`, plus `login_attempts` (`id`, indexed `email`, timestamps)
- `data` | user primary key type | Laravel default auto-incrementing bigint `id`
- `stack` | password hashing algorithm | Laravel default bcrypt (`BCRYPT_ROUNDS` from env)
- `stack` | session/cache/queue storage | Laravel `.env.example` defaults (database-backed) retained; `sessions` table created
- `modules.auth` | concurrent failed-login race conditions | not handled with locking; each failed request inserts a row sequentially

## Seed data

No recipe requires seed data. Migrations run automatically via `docker/entrypoint.sh`; `DatabaseSeeder` is not invoked by the entrypoint.

## Unfinished items

None.
