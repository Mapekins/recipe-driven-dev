<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TagTest extends TestCase
{
    use RefreshDatabase;

    private function tokenFor(User $user): string
    {
        return $user->createToken('api')->plainTextToken;
    }

    public function test_author_can_set_tags_normalized_sorted_deduped(): void
    {
        $author = User::factory()->create();
        $post = Post::factory()->for($author)->create();
        $token = $this->tokenFor($author);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("/api/posts/{$post->id}/tags", ['tags' => [' PHP ', 'Laravel', 'php', 'web-dev']])
            ->assertStatus(200)
            ->assertJsonPath('tags', ['laravel', 'php', 'web-dev']);

        $this->assertEqualsCanonicalizing(
            ['laravel', 'php', 'web-dev'],
            $post->fresh()->tags->pluck('name')->all()
        );
    }

    public function test_setting_tags_replaces_previous(): void
    {
        $author = User::factory()->create();
        $post = Post::factory()->for($author)->create();
        $token = $this->tokenFor($author);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("/api/posts/{$post->id}/tags", ['tags' => ['php']])
            ->assertStatus(200);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("/api/posts/{$post->id}/tags", ['tags' => ['laravel']])
            ->assertStatus(200)
            ->assertJsonPath('tags', ['laravel']);

        $this->assertSame(['laravel'], $post->fresh()->tags->pluck('name')->all());
    }

    public function test_empty_tags_list_clears_tags(): void
    {
        $author = User::factory()->create();
        $post = Post::factory()->for($author)->create();
        $post->tags()->attach(Tag::factory()->create(['name' => 'php']));
        $token = $this->tokenFor($author);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("/api/posts/{$post->id}/tags", ['tags' => []])
            ->assertStatus(200)
            ->assertJsonPath('tags', []);

        $this->assertSame([], $post->fresh()->tags->pluck('name')->all());
    }

    public function test_anyone_can_read_post_tags_sorted(): void
    {
        $post = Post::factory()->create();
        $post->tags()->attach([
            Tag::factory()->create(['name' => 'php'])->id,
            Tag::factory()->create(['name' => 'laravel'])->id,
        ]);

        $this->getJson("/api/posts/{$post->id}/tags")
            ->assertStatus(200)
            ->assertJsonPath('tags', ['laravel', 'php']);

        $this->getJson('/api/posts/9999/tags')->assertStatus(404);
    }

    public function test_tag_list_with_counts_sorted_unused_excluded(): void
    {
        $p1 = Post::factory()->create();
        $p2 = Post::factory()->create();
        $php = Tag::factory()->create(['name' => 'php']);
        $laravel = Tag::factory()->create(['name' => 'laravel']);
        Tag::factory()->create(['name' => 'unused']);
        $php->posts()->attach([$p1->id, $p2->id]);
        $laravel->posts()->attach($p1->id);

        $this->getJson('/api/tags')
            ->assertStatus(200)
            ->assertJsonPath('data', [
                ['name' => 'laravel', 'posts_count' => 1],
                ['name' => 'php', 'posts_count' => 2],
            ]);
    }

    public function test_filter_posts_by_tag_case_insensitive(): void
    {
        $author = User::factory()->create();
        $tagged = Post::factory()->for($author)->create(['title' => 'Tagged']);
        $other = Post::factory()->for($author)->create(['title' => 'Other']);
        $tagged->tags()->attach(Tag::factory()->create(['name' => 'php']));

        $this->getJson('/api/posts?tag=PHP')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $tagged->id);

        $this->getJson('/api/posts?tag=unknown')
            ->assertStatus(200)
            ->assertJsonPath('data', []);
    }

    public function test_filter_by_tag_combined_with_q(): void
    {
        $author = User::factory()->create();
        $match = Post::factory()->for($author)->create(['title' => 'Laravel tips', 'body' => 'x']);
        $tagOnly = Post::factory()->for($author)->create(['title' => 'Vue tips', 'body' => 'x']);
        $textOnly = Post::factory()->for($author)->create(['title' => 'Laravel news', 'body' => 'x']);
        $php = Tag::factory()->create(['name' => 'php']);
        $php->posts()->attach([$match->id, $tagOnly->id]);

        $this->getJson('/api/posts?q=Laravel&tag=php')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $match->id);
    }

    public function test_setting_tags_requires_login(): void
    {
        $post = Post::factory()->create();

        $this->putJson("/api/posts/{$post->id}/tags", ['tags' => ['php']])->assertStatus(401);
    }

    public function test_non_author_cannot_set_tags(): void
    {
        $author = User::factory()->create();
        $other = User::factory()->create();
        $post = Post::factory()->for($author)->create();

        $this->withHeader('Authorization', "Bearer {$this->tokenFor($other)}")
            ->putJson("/api/posts/{$post->id}/tags", ['tags' => ['php']])
            ->assertStatus(403);
    }

    public function test_author_validation_and_missing_post(): void
    {
        $author = User::factory()->create();
        $post = Post::factory()->for($author)->create();
        $token = $this->tokenFor($author);

        // Missing post.
        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson('/api/posts/9999/tags', ['tags' => ['php']])
            ->assertStatus(404);

        // More than 5 tags.
        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("/api/posts/{$post->id}/tags", ['tags' => ['a', 'b', 'c', 'd', 'e', 'f']])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['tags']);

        // Invalid characters.
        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("/api/posts/{$post->id}/tags", ['tags' => ['bad_tag!']])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['tags.0']);

        // Too long name.
        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("/api/posts/{$post->id}/tags", ['tags' => [str_repeat('a', 31)]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['tags.0']);

        // Empty name after trim.
        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("/api/posts/{$post->id}/tags", ['tags' => ['   ']])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['tags.0']);

        // Missing tags key.
        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("/api/posts/{$post->id}/tags", [])
            ->assertStatus(422);

        // Exactly 5 tags and a 30-char name are valid.
        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("/api/posts/{$post->id}/tags", ['tags' => ['a', 'b', 'c', 'd', str_repeat('e', 30)]])
            ->assertStatus(200);
    }

    public function test_deleting_post_removes_tag_usage_from_list(): void
    {
        $author = User::factory()->create();
        $post = Post::factory()->for($author)->create();
        $post->tags()->attach(Tag::factory()->create(['name' => 'php']));
        $token = $this->tokenFor($author);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->deleteJson("/api/posts/{$post->id}")
            ->assertStatus(204);

        $this->getJson('/api/tags')
            ->assertStatus(200)
            ->assertJsonPath('data', []);
    }
}

