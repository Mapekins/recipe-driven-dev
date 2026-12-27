<?php

namespace Tests\Feature;

use App\Models\Post;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_q_returns_all_posts_newest_first(): void
    {
        $old = Post::factory()->create(['title' => 'Old', 'created_at' => now()->subHour()]);
        $new = Post::factory()->create(['title' => 'New', 'created_at' => now()]);

        $this->getJson('/api/posts')
            ->assertStatus(200)
            ->assertJsonPath('data.0.id', $new->id)
            ->assertJsonPath('data.1.id', $old->id);
    }

    public function test_empty_q_returns_all_posts(): void
    {
        Post::factory()->count(2)->create();

        $this->getJson('/api/posts?q=')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');
    }

    public function test_search_matches_title_and_body(): void
    {
        $byTitle = Post::factory()->create(['title' => 'Laravel tips', 'body' => 'nothing here', 'created_at' => now()->subHour()]);
        $byBody = Post::factory()->create(['title' => 'nothing here', 'body' => 'All about Laravel', 'created_at' => now()]);
        Post::factory()->create(['title' => 'unrelated', 'body' => 'also unrelated', 'created_at' => now()]);

        $this->getJson('/api/posts?q=Laravel')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $byBody->id)
            ->assertJsonPath('data.1.id', $byTitle->id);
    }

    public function test_search_is_case_insensitive(): void
    {
        $post = Post::factory()->create(['title' => 'Hello World', 'body' => 'text']);

        foreach (['hello', 'HELLO', 'HeLLo WoRLd'] as $q) {
            $this->getJson('/api/posts?q='.urlencode($q))
                ->assertStatus(200)
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $post->id);
        }
    }

    public function test_percent_is_treated_literally(): void
    {
        $literal = Post::factory()->create(['title' => '100% sure', 'body' => 'x']);
        Post::factory()->create(['title' => '1000 sure', 'body' => 'x']);

        $this->getJson('/api/posts?q='.urlencode('100%'))
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $literal->id);
    }

    public function test_underscore_is_treated_literally(): void
    {
        $literal = Post::factory()->create(['title' => 'a_b', 'body' => 'x']);
        Post::factory()->create(['title' => 'acb', 'body' => 'x']);

        $this->getJson('/api/posts?q='.urlencode('_b'))
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $literal->id);
    }

    public function test_search_without_matches_returns_empty_list(): void
    {
        Post::factory()->create(['title' => 'something', 'body' => 'else']);

        $this->getJson('/api/posts?q=nomatch')
            ->assertStatus(200)
            ->assertJsonPath('data', []);
    }

    public function test_too_long_q_returns_422(): void
    {
        $this->getJson('/api/posts?q='.str_repeat('a', 101))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['q']);

        $this->getJson('/api/posts?q='.str_repeat('a', 100))
            ->assertStatus(200);
    }
}
