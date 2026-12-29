# Implementation notes

Stack (from recipes/stack.recipe, unchanged): PHP 8.4, Laravel 13, MySQL 8.4, Laravel Sanctum. `docker compose up` migrates and seeds the admin (Admin <admin@example.lv> / admin-password, role admin) and serves on http://localhost:8000.

Most modules (auth, posts, comments, tags, search, roles, pagination, attachments) were already implemented in this workspace and passing their feature tests; I verified them (88 tests) and kept them as-is. The missing piece was the notifications module, implemented per recipes/modules/notifications.recipe + recipes/api/notifications.recipe:

- `notifications` table: id, user_id (recipient), type (comment|reply|moderation), post_id, comment_id (null when a post was deleted), actor_id (commenter/deleter), read, timestamps. post_id/comment_id/actor_id are plain nullable columns (no FK) so moderation notifications survive deletion of the post/comment they refer to.
- Comment creation notifies the post author with type "comment" and every other prior commenter with type "reply"; the actor is never notified and each user gets at most one notification per comment (post author wins over "reply").
- Moderation: staff (moderator/admin) deleting a post notifies only the post author (comment_id null); staff deleting a comment notifies only the comment author, except when the staff user is the post author (acts as post author, no moderation note) or the comment author (never notified about own action).
- Deleting a comment or post removes its "comment"/"reply" notifications; "moderation" notifications stay.
- API: GET /api/notifications (own only, newest first, page/per_page defaults 1/10, meta also has "unread" = all unread count), POST /api/notifications/{id}/read (204, also when already read; 404 for another user's or a missing notification), POST /api/notifications/read-all (204). "read-all" is registered before "{id}/read" so it cannot be captured as an id.

## Assumptions (missing detail | choice made)

| Recipe | Missing detail | Choice made |
| --- | --- | --- |
| api.notifications | Tie-break order for notifications created at the same time | Newest first, then id descending (consistent with the post list order) |
| api.notifications | Exact error message texts | Laravel defaults, e.g. "Notification not found." (message-only shape per api.notifications) |
| api.notifications | Whether marking an already-read notification read also succeeds | Yes, 204 (spec: "also when already read") |
| modules.notifications | Whether deleting a comment/post by its author or the post author creates a moderation notification | No — only staff deletions where the actor is neither the item's author nor its post author (per "staff ... act as post author" and "nobody is notified about their own action") |
| modules.notifications | Behaviour when the actor (commenter/deleter) has been deleted | actor_id is nullable with ON DELETE SET NULL; the payload then serialises "actor": null |
| api.pagination (as applied to notifications) | Exact validation error keys for bad page/per_page | Laravel defaults: errors.page / errors.per_page with 422 |

## Conflicts

None found between recipes. No `uses:` link points to a missing recipe; stack, modules and api contracts are all present, so nothing is blocked.

## Verification

- `php artisan test` (sqlite :memory: via phpunit.xml): 107 passed, including 19 new NotificationTest cases covering comment/reply generation, at-most-one and no-self notification, list pagination/unread/owner scoping, mark-read/read-all, moderation on post and comment deletion, staff-as-post-author exception, and cleanup of comment/reply notifications while moderation notifications survive.
- `docker compose up --build`: app container migrates (including the notifications table), seeds the admin, and serves on port 8000; smoke-tested over HTTP (register Alice+Bob, Alice posts, Bob comments → Alice gets one unread "comment" notification, Bob none; mark-read returns 204 and unread drops to 0; invalid per_page → 422; unauthenticated → 401). The containers were left running after verification; `docker compose down` stops them, and the seeded data in the dbdata volume persists across restarts.

## Unfinished items

None. All modules in recipes/modules/ are implemented.
