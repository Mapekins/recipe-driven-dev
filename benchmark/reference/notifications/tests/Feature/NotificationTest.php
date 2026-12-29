<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\Post;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use RefreshDatabase;

    private function commentOn(Post $post, User $commenter, string $text = 'Nice post'): array
    {
        Sanctum::actingAs($commenter);

        return $this->postJson("/api/posts/{$post->id}/comments", ['text' => $text])
            ->assertStatus(201)
            ->json();
    }

    private function notificationsFor(User $user): array
    {
        Sanctum::actingAs($user);

        return $this->getJson('/api/notifications')
            ->assertStatus(200)
            ->json('data');
    }

    public function test_post_author_is_notified_about_another_users_comment(): void
    {
        $author = User::factory()->create(['name' => 'Alice']);
        $commenter = User::factory()->create(['name' => 'Bob']);
        $post = Post::factory()->for($author)->create();

        $comment = $this->commentOn($post, $commenter);

        Sanctum::actingAs($author);

        $this->getJson('/api/notifications')
            ->assertStatus(200)
            ->assertJsonStructure([
                'data' => [['id', 'type', 'post_id', 'comment_id', 'actor' => ['id', 'name'], 'read', 'created_at']],
                'meta' => ['page', 'per_page', 'total', 'unread'],
            ])
            ->assertJsonPath('data.0.type', 'comment')
            ->assertJsonPath('data.0.post_id', $post->id)
            ->assertJsonPath('data.0.comment_id', $comment['id'])
            ->assertJsonPath('data.0.actor.id', $commenter->id)
            ->assertJsonPath('data.0.actor.name', 'Bob')
            ->assertJsonPath('data.0.read', false)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.unread', 1);

        // The commenter is not notified about their own action.
        $this->assertSame([], $this->notificationsFor($commenter));
    }

    public function test_prior_commenter_gets_reply_post_author_gets_comment_each_time(): void
    {
        $author = User::factory()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $post = Post::factory()->for($author)->create();

        $this->commentOn($post, $first);
        $secondComment = $this->commentOn($post, $second, 'Me too');

        $authorNotifications = $this->notificationsFor($author);
        $this->assertCount(2, $authorNotifications);
        $this->assertSame(['comment', 'comment'], array_column($authorNotifications, 'type'));

        $firstNotifications = $this->notificationsFor($first);
        $this->assertCount(1, $firstNotifications);
        $this->assertSame('reply', $firstNotifications[0]['type']);
        $this->assertSame($post->id, $firstNotifications[0]['post_id']);
        $this->assertSame($secondComment['id'], $firstNotifications[0]['comment_id']);
        $this->assertSame($second->id, $firstNotifications[0]['actor']['id']);

        $this->assertSame([], $this->notificationsFor($second));
    }

    public function test_no_notification_for_commenting_on_own_post(): void
    {
        $author = User::factory()->create();
        $post = Post::factory()->for($author)->create();

        $this->commentOn($post, $author);

        $this->assertSame([], $this->notificationsFor($author));
    }

    public function test_repeated_commenting_does_not_notify_the_actor(): void
    {
        $author = User::factory()->create();
        $commenter = User::factory()->create();
        $post = Post::factory()->for($author)->create();

        $this->commentOn($post, $commenter);
        $this->commentOn($post, $commenter, 'Again');

        // Actor never told about own action; post author told twice.
        $this->assertSame([], $this->notificationsFor($commenter));
        $this->assertCount(2, $this->notificationsFor($author));
    }

    public function test_post_author_who_commented_before_gets_at_most_one_notification(): void
    {
        $author = User::factory()->create();
        $commenter = User::factory()->create();
        $post = Post::factory()->for($author)->create();

        // Post author comments on own post first (no notifications yet).
        $this->commentOn($post, $author);

        // Someone else comments: author is both post author and prior
        // commenter, but must receive exactly one "comment" notification.
        $this->commentOn($post, $commenter);

        $notifications = $this->notificationsFor($author);
        $this->assertCount(1, $notifications);
        $this->assertSame('comment', $notifications[0]['type']);
    }

    public function test_post_author_reply_notifies_prior_commenter(): void
    {
        $author = User::factory()->create();
        $commenter = User::factory()->create();
        $post = Post::factory()->for($author)->create();

        $this->commentOn($post, $commenter);
        $this->commentOn($post, $author, 'Thanks!');

        $notifications = $this->notificationsFor($commenter);
        $this->assertCount(1, $notifications);
        $this->assertSame('reply', $notifications[0]['type']);
        $this->assertSame($author->id, $notifications[0]['actor']['id']);
    }

    public function test_list_requires_login_and_validates_pagination(): void
    {
        $this->getJson('/api/notifications')->assertStatus(401);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        foreach (['page=0', 'page=abc', 'per_page=0', 'per_page=51'] as $query) {
            $this->getJson("/api/notifications?{$query}")
                ->assertStatus(422);
        }
    }

    public function test_list_newest_first_pagination_and_unread_count(): void
    {
        $user = User::factory()->create();
        $actor = User::factory()->create();

        $first = Notification::factory()->for($user)->for($actor, 'actor')->create(['created_at' => now()->subHours(3)]);
        $second = Notification::factory()->for($user)->for($actor, 'actor')->create(['created_at' => now()->subHours(2)]);
        $third = Notification::factory()->for($user)->for($actor, 'actor')->create(['created_at' => now()->subHour()]);
        $fourth = Notification::factory()->for($user)->for($actor, 'actor')->create(['created_at' => now()->subHour(), 'read' => true]);

        Sanctum::actingAs($user);

        $this->getJson('/api/notifications?per_page=2')
            ->assertStatus(200)
            ->assertJsonPath('meta.page', 1)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('meta.unread', 3)
            ->assertJsonPath('data.0.id', $fourth->id)
            ->assertJsonPath('data.1.id', $third->id);

        $this->getJson('/api/notifications?per_page=2&page=2')
            ->assertStatus(200)
            ->assertJsonPath('data.0.id', $second->id)
            ->assertJsonPath('data.1.id', $first->id)
            ->assertJsonPath('meta.unread', 3);

        $this->getJson('/api/notifications?per_page=2&page=99')
            ->assertStatus(200)
            ->assertJsonPath('data', []);
    }

    public function test_only_own_notifications_are_listed(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        Notification::factory()->for($other)->create();
        Notification::factory()->for($user)->create();

        $this->assertCount(1, $this->notificationsFor($user));
        $this->assertCount(1, $this->notificationsFor($other));
    }

    public function test_mark_one_read_is_idempotent_and_owner_only(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $mine = Notification::factory()->for($user)->create(['read' => false]);
        $theirs = Notification::factory()->for($other)->create(['read' => false]);

        $this->postJson("/api/notifications/{$mine->id}/read")->assertStatus(401);

        Sanctum::actingAs($user);

        $this->postJson("/api/notifications/{$mine->id}/read")
            ->assertStatus(204);
        $this->assertTrue($mine->fresh()->read);

        // Already read: still 204.
        $this->postJson("/api/notifications/{$mine->id}/read")
            ->assertStatus(204);

        // Another user's notification looks missing.
        $this->postJson("/api/notifications/{$theirs->id}/read")
            ->assertStatus(404);
        $this->assertFalse($theirs->fresh()->read);

        $this->postJson('/api/notifications/9999/read')
            ->assertStatus(404);

        $this->assertTrue($this->notificationsFor($user)[0]['read']);
    }

    public function test_read_all_marks_only_own_notifications(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        Notification::factory()->for($user)->count(3)->create(['read' => false]);
        $theirs = Notification::factory()->for($other)->create(['read' => false]);

        $this->postJson('/api/notifications/read-all')->assertStatus(401);

        Sanctum::actingAs($user);

        $this->postJson('/api/notifications/read-all')
            ->assertStatus(204);

        $this->getJson('/api/notifications')
            ->assertJsonPath('meta.unread', 0);

        $this->assertFalse($theirs->fresh()->read);
    }

    public function test_deleting_a_comment_removes_its_notifications(): void
    {
        $author = User::factory()->create();
        $commenter = User::factory()->create();
        $post = Post::factory()->for($author)->create();

        $comment = $this->commentOn($post, $commenter);
        $this->assertCount(1, $this->notificationsFor($author));

        Sanctum::actingAs($commenter);

        $this->deleteJson("/api/comments/{$comment['id']}")
            ->assertStatus(204);

        $this->assertSame([], $this->notificationsFor($author));
        $this->assertDatabaseMissing('notifications', ['comment_id' => $comment['id']]);
    }

    public function test_moderator_deleting_comment_notifies_comment_author(): void
    {
        $author = User::factory()->create();
        $commenter = User::factory()->create(['name' => 'Bob']);
        $moderator = User::factory()->create(['role' => 'moderator', 'name' => 'Mod']);
        $post = Post::factory()->for($author)->create();

        $comment = $this->commentOn($post, $commenter);

        Sanctum::actingAs($moderator);

        $this->deleteJson("/api/comments/{$comment['id']}")
            ->assertStatus(204);

        $notifications = $this->notificationsFor($commenter);
        $this->assertCount(1, $notifications);
        $this->assertSame('moderation', $notifications[0]['type']);
        $this->assertSame($post->id, $notifications[0]['post_id']);
        $this->assertSame($comment['id'], $notifications[0]['comment_id']);
        $this->assertSame($moderator->id, $notifications[0]['actor']['id']);

        // The post author's earlier "comment" notification is cleaned up,
        // and no moderation notification goes to the post author.
        $this->assertSame([], $this->notificationsFor($author));
    }

    public function test_post_author_deleting_comment_sends_no_moderation(): void
    {
        $author = User::factory()->create();
        $commenter = User::factory()->create();
        $post = Post::factory()->for($author)->create();

        $comment = $this->commentOn($post, $commenter);

        Sanctum::actingAs($author);

        $this->deleteJson("/api/comments/{$comment['id']}")
            ->assertStatus(204);

        $this->assertSame([], $this->notificationsFor($commenter));
    }

    public function test_staff_deleting_comment_on_own_post_acts_as_post_author(): void
    {
        $moderator = User::factory()->create(['role' => 'moderator']);
        $commenter = User::factory()->create();
        $post = Post::factory()->for($moderator)->create();

        $comment = $this->commentOn($post, $commenter);

        Sanctum::actingAs($moderator);

        $this->deleteJson("/api/comments/{$comment['id']}")
            ->assertStatus(204);

        // No moderation notification; the "comment" notification is gone.
        $this->assertSame([], $this->notificationsFor($commenter));
        $this->assertSame([], $this->notificationsFor($moderator));
    }

    public function test_staff_deleting_own_comment_sends_no_self_moderation(): void
    {
        $author = User::factory()->create();
        $moderator = User::factory()->create(['role' => 'admin']);
        $post = Post::factory()->for($author)->create();

        $comment = $this->commentOn($post, $moderator);

        Sanctum::actingAs($moderator);

        $this->deleteJson("/api/comments/{$comment['id']}")
            ->assertStatus(204);

        $this->assertSame([], $this->notificationsFor($moderator));
        $this->assertSame([], $this->notificationsFor($author));
    }

    public function test_admin_deleting_post_notifies_only_the_post_author(): void
    {
        $author = User::factory()->create();
        $commenter = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        $post = Post::factory()->for($author)->create();

        $this->commentOn($post, $commenter);

        Sanctum::actingAs($admin);

        $this->deleteJson("/api/posts/{$post->id}")
            ->assertStatus(204);

        $notifications = $this->notificationsFor($author);
        $this->assertCount(1, $notifications);
        $this->assertSame('moderation', $notifications[0]['type']);
        $this->assertSame($post->id, $notifications[0]['post_id']);
        $this->assertNull($notifications[0]['comment_id']);
        $this->assertSame($admin->id, $notifications[0]['actor']['id']);

        // People who commented are not told about a post deletion.
        $this->assertSame([], $this->notificationsFor($commenter));
    }

    public function test_author_deleting_own_post_sends_no_moderation_and_cleans_up(): void
    {
        $author = User::factory()->create();
        $commenter = User::factory()->create();
        $post = Post::factory()->for($author)->create();

        $this->commentOn($post, $commenter);
        $this->assertCount(1, $this->notificationsFor($author));

        Sanctum::actingAs($author);

        $this->deleteJson("/api/posts/{$post->id}")
            ->assertStatus(204);

        $this->assertSame([], $this->notificationsFor($author));
        $this->assertSame([], $this->notificationsFor($commenter));
        $this->assertDatabaseMissing('notifications', ['post_id' => $post->id]);
    }

    public function test_moderation_notifications_survive_post_deletion_cleanup(): void
    {
        $author = User::factory()->create();
        $commenter = User::factory()->create();
        $moderator = User::factory()->create(['role' => 'moderator']);
        $admin = User::factory()->create(['role' => 'admin']);
        $post = Post::factory()->for($author)->create();

        $comment = $this->commentOn($post, $commenter);

        // Moderator removes the comment: commenter gets a moderation note.
        Sanctum::actingAs($moderator);

        $this->deleteJson("/api/comments/{$comment['id']}")
            ->assertStatus(204);

        $this->assertCount(1, $this->notificationsFor($commenter));

        // Admin removes the post: "comment"/"reply" notes are cleaned up
        // but the earlier moderation note stays.
        Sanctum::actingAs($admin);

        $this->deleteJson("/api/posts/{$post->id}")
            ->assertStatus(204);

        $commenterNotifications = $this->notificationsFor($commenter);
        $this->assertCount(1, $commenterNotifications);
        $this->assertSame('moderation', $commenterNotifications[0]['type']);

        $authorNotifications = $this->notificationsFor($author);
        $this->assertCount(1, $authorNotifications);
        $this->assertSame('moderation', $authorNotifications[0]['type']);
        $this->assertNull($authorNotifications[0]['comment_id']);
    }
}
