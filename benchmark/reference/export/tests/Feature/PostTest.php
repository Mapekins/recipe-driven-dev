<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PostTest extends TestCase
{
    use RefreshDatabase;

    private function tokenFor(User $user): string
    {
        return $user->createToken('api')->plainTextToken;
    }

    public function test_anyone_can_list_posts_newest_first(): void
    {
        $author = User::factory()->create(['name' => 'Alice']);
        $first = Post::factory()->for($author)->create(['created_at' => now()->subHour()]);
        $second = Post::factory()->for($author)->create(['created_at' => now()]);
        $third = Post::factory()->for($author)->create(['created_at' => now()]);

        $this->getJson('/api/posts')
            ->assertStatus(200)
            ->assertJsonStructure(['data' => [['id', 'title', 'body', 'author' => ['id', 'name'], 'created_at']]])
            ->assertJsonPath('data.0.id', $third->id)
            ->assertJsonPath('data.1.id', $second->id)
            ->assertJsonPath('data.2.id', $first->id)
            ->assertJsonPath('data.0.author.name', 'Alice');
    }

    public function test_anyone_can_read_a_single_post_unwrapped(): void
    {
        $post = Post::factory()->create(['title' => 'Hello']);

        $this->getJson("/api/posts/{$post->id}")
            ->assertStatus(200)
            ->assertJsonPath('id', $post->id)
            ->assertJsonPath('title', 'Hello')
            ->assertJsonMissingPath('data');
    }

    public function test_reading_missing_post_returns_404(): void
    {
        $this->getJson('/api/posts/9999')
            ->assertStatus(404)
            ->assertJsonStructure(['message']);
    }

    public function test_logged_in_user_creates_post_as_author(): void
    {
        $user = User::factory()->create(['name' => 'Alice']);
        $token = $this->tokenFor($user);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/posts', [
                'title' => 'My post',
                'body' => 'Post body',
                'user_id' => 9999,
                'author_id' => 9999,
            ])
            ->assertStatus(201)
            ->assertJsonPath('title', 'My post')
            ->assertJsonPath('author.id', $user->id)
            ->assertJsonPath('author.name', 'Alice');

        $this->assertDatabaseHas('posts', ['user_id' => $user->id, 'title' => 'My post']);
    }

    public function test_creating_post_requires_login(): void
    {
        $this->postJson('/api/posts', ['title' => 'T', 'body' => 'B'])
            ->assertStatus(401);
    }

    public function test_post_validation_limits(): void
    {
        $token = $this->tokenFor(User::factory()->create());

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/posts', ['title' => '', 'body' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['title', 'body']);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/posts', [
                'title' => str_repeat('a', 151),
                'body' => str_repeat('b', 5001),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['title', 'body']);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/posts', [
                'title' => str_repeat('a', 150),
                'body' => str_repeat('b', 5000),
            ])
            ->assertStatus(201);
    }

    public function test_author_can_update_post(): void
    {
        $author = User::factory()->create();
        $post = Post::factory()->for($author)->create(['title' => 'Old']);
        $token = $this->tokenFor($author);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("/api/posts/{$post->id}", ['title' => 'New', 'body' => 'New body'])
            ->assertStatus(200)
            ->assertJsonPath('title', 'New')
            ->assertJsonPath('body', 'New body');

        $this->assertDatabaseHas('posts', ['id' => $post->id, 'title' => 'New']);
    }

    public function test_update_requires_both_fields(): void
    {
        $author = User::factory()->create();
        $post = Post::factory()->for($author)->create();
        $token = $this->tokenFor($author);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("/api/posts/{$post->id}", ['title' => 'Only title'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['body']);
    }

    public function test_non_author_cannot_update_or_delete(): void
    {
        $author = User::factory()->create();
        $other = User::factory()->create();
        $post = Post::factory()->for($author)->create(['title' => 'Mine']);
        $token = $this->tokenFor($other);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("/api/posts/{$post->id}", ['title' => 'Hacked', 'body' => 'Hacked'])
            ->assertStatus(403)
            ->assertJsonStructure(['message']);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->deleteJson("/api/posts/{$post->id}")
            ->assertStatus(403);

        $this->assertDatabaseHas('posts', ['id' => $post->id, 'title' => 'Mine']);
    }

    public function test_author_can_delete_post(): void
    {
        $author = User::factory()->create();
        $post = Post::factory()->for($author)->create();
        $token = $this->tokenFor($author);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->deleteJson("/api/posts/{$post->id}")
            ->assertStatus(204);

        $this->assertDatabaseMissing('posts', ['id' => $post->id]);
    }

    public function test_update_and_delete_missing_post_return_404(): void
    {
        $token = $this->tokenFor(User::factory()->create());

        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson('/api/posts/9999', ['title' => 'T', 'body' => 'B'])
            ->assertStatus(404);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->deleteJson('/api/posts/9999')
            ->assertStatus(404);
    }

    public function test_update_and_delete_require_login(): void
    {
        $post = Post::factory()->create();

        $this->putJson("/api/posts/{$post->id}", ['title' => 'T', 'body' => 'B'])
            ->assertStatus(401);

        $this->deleteJson("/api/posts/{$post->id}")
            ->assertStatus(401);
    }
}
