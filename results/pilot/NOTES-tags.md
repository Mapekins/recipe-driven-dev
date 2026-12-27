# Implementation notes

Implemented modules (ordered by `uses:`): auth, roles, posts, comments, search, tags.
Stack: PHP 8.4 / Laravel 13 / MySQL 8.4 / Laravel Sanctum (per `recipes/stack.recipe`), already
present in the skeleton. Auth, posts, comments, roles and search were already implemented in the
skeleton; the tags module (Tag model, migration, controller, routes, `?tag=` filter) was missing
and has been added. `docker compose up` runs migrations + admin seed via `docker/entrypoint.sh`
and serves on http://localhost:8000.

## Assumptions / choices for details not in the recipes

| recipe | missing detail | choice made |
| --- | --- | --- |
| api.auth | error message texts | Laravel defaults, e.g. `Invalid credentials.` (401), `Too many login attempts...` (429) |
| api.posts / api.comments | error message texts | Laravel defaults; 404 bodies are `{"message": "Post not found."}` / `{"message": "Comment not found."}` |
| api.posts / api.comments | pagination of lists | none — recipes give no page size, so full lists are returned in `{"data": [...]}` |
| api.tags | duplicate tags after normalization and 5-tag limit | limit applies after trim/lowercase/dedupe, per module rule order |
| api.tags | empty string in tags list | fails `min:1` after trim → 422 |
| api.tags | unused tag rows | tags are kept in the `tags` table but excluded from `GET /api/tags` (posts_count > 0) |
| modules.auth | what counts as a failed login | any login attempt with a wrong/nonexistent credential for that email; attempts older than 15 min expire |
| modules.roles | role column for existing users | default `user` via migration + model default |
| tests (phpunit.xml) | test database | in-memory SQLite (already configured in the skeleton); production uses MySQL via Docker |

## Conflicts

None found. All `uses:` links resolve to existing recipes.

## Unfinished items

None. All spec tests pass (63 tests, incl. 11 new TagTest cases) and a live
`docker compose up` smoke test (register, create post, set/list/filter tags, admin login) passes.
