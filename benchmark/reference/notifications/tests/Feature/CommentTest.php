<?php

namespace Tests\Feature;

use App\Models\Comment;
use App\Models\Post;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommentTest extends TestCase
{
    use RefreshDatabase;

    private function tokenFor(User $user): string
    {
        return $user->createToken('api')->plainTextToken;
    }

    public function test_anyone_can_list_comments_oldest_first(): void
    {
        $post = Post::factory()->create();
        $author = User::factory()->create(['name' => 'Alice']);
        $first = Comment::factory()->for($post)->for($author, 'author')->create(['created_at' => now()->subHour()]);
        $second = Comment::factory()->for($post)->for($author, 'author')->create(['created_at' => now()]);
        $third = Comment::factory()->for($post)->for($author, 'author')->create(['created_at' => now()]);

        $this->getJson("/api/posts/{$post->id}/comments")
            ->assertStatus(200)
            ->assertJsonStructure(['data' => [['id', 'text', 'author' => ['id', 'name'], 'created_at']]])
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('data.1.id', $second->id)
            ->assertJsonPath('data.2.id', $third->id)
            ->assertJsonPath('data.0.author.name', 'Alice');
    }

    public function test_listing_comments_of_missing_post_returns_404(): void
    {
        $this->getJson('/api/posts/9999/comments')
            ->assertStatus(404)
            ->assertJsonStructure(['message']);
    }

    public function test_logged_in_user_comments_as_author(): void
    {
        $post = Post::factory()->create();
        $user = User::factory()->create(['name' => 'Alice']);
        $token = $this->tokenFor($user);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/posts/{$post->id}/comments", [
                'text' => 'Nice post',
                'user_id' => 9999,
                'author_id' => 9999,
            ])
            ->assertStatus(201)
            ->assertJsonPath('text', 'Nice post')
            ->assertJsonPath('author.id', $user->id)
            ->assertJsonPath('author.name', 'Alice')
            ->assertJsonMissingPath('data');

        $this->assertDatabaseHas('comments', ['post_id' => $post->id, 'user_id' => $user->id, 'text' => 'Nice post']);
    }

    public function test_commenting_requires_login(): void
    {
        $post = Post::factory()->create();

        $this->postJson("/api/posts/{$post->id}/comments", ['text' => 'Hi'])
            ->assertStatus(401);
    }

    public function test_commenting_on_missing_post_returns_404(): void
    {
        $token = $this->tokenFor(User::factory()->create());

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/posts/9999/comments', ['text' => 'Hi'])
            ->assertStatus(404);
    }

    public function test_comment_validation_limits(): void
    {
        $post = Post::factory()->create();
        $token = $this->tokenFor(User::factory()->create());

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/posts/{$post->id}/comments", ['text' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['text']);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/posts/{$post->id}/comments", ['text' => str_repeat('a', 1001)])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['text']);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/posts/{$post->id}/comments", ['text' => str_repeat('a', 1000)])
            ->assertStatus(201);
    }

    public function test_comment_author_can_delete_comment(): void
    {
        $commentAuthor = User::factory()->create();
        $post = Post::factory()->create();
        $comment = Comment::factory()->for($post)->for($commentAuthor, 'author')->create();
        $token = $this->tokenFor($commentAuthor);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->deleteJson("/api/comments/{$comment->id}")
            ->assertStatus(204);

        $this->assertDatabaseMissing('comments', ['id' => $comment->id]);
    }

    public function test_post_author_can_delete_comment_on_their_post(): void
    {
        $postAuthor = User::factory()->create();
        $post = Post::factory()->for($postAuthor)->create();
        $comment = Comment::factory()->for($post)->create();
        $token = $this->tokenFor($postAuthor);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->deleteJson("/api/comments/{$comment->id}")
            ->assertStatus(204);

        $this->assertDatabaseMissing('comments', ['id' => $comment->id]);
    }

    public function test_unrelated_user_cannot_delete_comment(): void
    {
        $postAuthor = User::factory()->create();
        $post = Post::factory()->for($postAuthor)->create();
        $comment = Comment::factory()->for($post)->create();
        $token = $this->tokenFor(User::factory()->create());

        $this->withHeader('Authorization', "Bearer {$token}")
            ->deleteJson("/api/comments/{$comment->id}")
            ->assertStatus(403)
            ->assertJsonStructure(['message']);

        $this->assertDatabaseHas('comments', ['id' => $comment->id]);
    }

    public function test_deleting_missing_comment_returns_404(): void
    {
        $token = $this->tokenFor(User::factory()->create());

        $this->withHeader('Authorization', "Bearer {$token}")
            ->deleteJson('/api/comments/9999')
            ->assertStatus(404);
    }

    public function test_deleting_comment_requires_login(): void
    {
        $comment = Comment::factory()->create();

        $this->deleteJson("/api/comments/{$comment->id}")
            ->assertStatus(401);
    }

    public function test_deleting_post_deletes_its_comments(): void
    {
        $postAuthor = User::factory()->create();
        $post = Post::factory()->for($postAuthor)->create();
        $comment = Comment::factory()->for($post)->create();
        $token = $this->tokenFor($postAuthor);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->deleteJson("/api/posts/{$post->id}")
            ->assertStatus(204);

        $this->assertDatabaseMissing('comments', ['id' => $comment->id]);
    }
}
