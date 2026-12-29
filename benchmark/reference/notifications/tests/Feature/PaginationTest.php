<?php

namespace Tests\Feature;

use App\Models\Comment;
use App\Models\Post;
use App\Models\Tag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaginationTest extends TestCase
{
    use RefreshDatabase;

    public function test_posts_pagination_defaults(): void
    {
        Post::factory()->count(12)->create();

        $response = $this->getJson('/api/posts')
            ->assertStatus(200)
            ->assertJsonStructure(['data', 'meta' => ['page', 'per_page', 'total']])
            ->assertJsonPath('meta.page', 1)
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('meta.total', 12);

        $this->assertCount(10, $response->json('data'));
    }

    public function test_posts_second_page_and_page_after_last(): void
    {
        $posts = Post::factory()->count(5)->create();

        $page2 = $this->getJson('/api/posts?page=2&per_page=2')
            ->assertStatus(200)
            ->assertJsonPath('meta.page', 2)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 5);

        $this->assertCount(2, $page2->json('data'));

        $this->getJson('/api/posts?page=99&per_page=2')
            ->assertStatus(200)
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.page', 99)
            ->assertJsonPath('meta.total', 5);
    }

    public function test_posts_per_page_bounds(): void
    {
        Post::factory()->count(3)->create();

        $this->getJson('/api/posts?per_page=1')
            ->assertStatus(200)
            ->assertJsonPath('meta.per_page', 1);

        $this->getJson('/api/posts?per_page=50')
            ->assertStatus(200)
            ->assertJsonPath('meta.per_page', 50);
    }

    public function test_invalid_pagination_parameters_return_422(): void
    {
        foreach (['page=0', 'page=-1', 'page=abc', 'page=1.5', 'per_page=0', 'per_page=51', 'per_page=abc', 'per_page=1.5', 'sort=unknown'] as $query) {
            $this->getJson("/api/posts?{$query}")
                ->assertStatus(422)
                ->assertJsonPath($query === 'sort=unknown' ? 'errors.sort' : (str_contains($query, 'per_page') ? 'errors.per_page' : 'errors.page'), fn ($value) => is_array($value));
        }

        $post = Post::factory()->create();

        foreach (['page=0', 'per_page=0', 'per_page=51', 'page=abc'] as $query) {
            $this->getJson("/api/posts/{$post->id}/comments?{$query}")
                ->assertStatus(422);
        }
    }

    public function test_sort_newest_is_default_and_oldest_reverses(): void
    {
        $oldest = Post::factory()->create(['created_at' => now()->subHours(3)]);
        $middle = Post::factory()->create(['created_at' => now()->subHours(2)]);
        $newest = Post::factory()->create(['created_at' => now()->subHour()]);

        $this->getJson('/api/posts')
            ->assertJsonPath('data.0.id', $newest->id)
            ->assertJsonPath('data.1.id', $middle->id)
            ->assertJsonPath('data.2.id', $oldest->id);

        $this->getJson('/api/posts?sort=newest')
            ->assertJsonPath('data.0.id', $newest->id);

        $this->getJson('/api/posts?sort=oldest')
            ->assertJsonPath('data.0.id', $oldest->id)
            ->assertJsonPath('data.1.id', $middle->id)
            ->assertJsonPath('data.2.id', $newest->id);
    }

    public function test_sort_tie_breaks_by_id(): void
    {
        $sameTime = now();
        $first = Post::factory()->create(['created_at' => $sameTime]);
        $second = Post::factory()->create(['created_at' => $sameTime]);
        $third = Post::factory()->create(['created_at' => $sameTime]);

        $this->getJson('/api/posts?sort=newest')
            ->assertJsonPath('data.0.id', $third->id)
            ->assertJsonPath('data.1.id', $second->id)
            ->assertJsonPath('data.2.id', $first->id);

        $this->getJson('/api/posts?sort=oldest')
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('data.1.id', $second->id)
            ->assertJsonPath('data.2.id', $third->id);
    }

    public function test_sort_most_commented_with_newest_tie_break(): void
    {
        $popularOld = Post::factory()->create(['created_at' => now()->subHours(5)]);
        $popularNew = Post::factory()->create(['created_at' => now()->subHour()]);
        $mid = Post::factory()->create(['created_at' => now()->subHours(2)]);
        $quietNewest = Post::factory()->create(['created_at' => now()]);

        Comment::factory()->count(2)->for($popularOld)->create();
        Comment::factory()->count(2)->for($popularNew)->create();
        Comment::factory()->create(['post_id' => $mid->id]);

        $this->getJson('/api/posts?sort=most_commented')
            ->assertStatus(200)
            ->assertJsonPath('data.0.id', $popularNew->id)
            ->assertJsonPath('data.1.id', $popularOld->id)
            ->assertJsonPath('data.2.id', $mid->id)
            ->assertJsonPath('data.3.id', $quietNewest->id);
    }

    public function test_pagination_meta_counts_only_matching_posts_with_search_and_tag(): void
    {
        $authorTag = Tag::factory()->create(['name' => 'php']);
        $match1 = Post::factory()->create(['title' => 'Laravel one', 'created_at' => now()->subHours(3)]);
        $match2 = Post::factory()->create(['title' => 'Laravel two', 'created_at' => now()->subHours(2)]);
        $match3 = Post::factory()->create(['title' => 'Laravel three', 'created_at' => now()->subHour()]);
        $match1->tags()->attach($authorTag->id);
        $match2->tags()->attach($authorTag->id);
        $match3->tags()->attach($authorTag->id);

        Post::factory()->create(['title' => 'Laravel untagged']);
        $untaggedMatch = Post::factory()->create(['title' => 'Vue tips']);
        $untaggedMatch->tags()->attach($authorTag->id);

        $filtered = $this->getJson('/api/posts?q=Laravel&tag=php&per_page=2')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.per_page', 2);

        $this->assertCount(2, $filtered->json('data'));

        $this->getJson('/api/posts?q=Laravel&tag=php&per_page=2&page=2')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 3);

        $this->getJson('/api/posts?q=Laravel&per_page=2&page=1&sort=oldest')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 4);
    }

    public function test_comments_pagination_oldest_first_meta(): void
    {
        $post = Post::factory()->create();
        $first = Comment::factory()->for($post)->create(['created_at' => now()->subHours(3)]);
        $second = Comment::factory()->for($post)->create(['created_at' => now()->subHours(2)]);
        $third = Comment::factory()->for($post)->create(['created_at' => now()->subHour()]);

        $this->getJson("/api/posts/{$post->id}/comments")
            ->assertStatus(200)
            ->assertJsonStructure(['data', 'meta' => ['page', 'per_page', 'total']])
            ->assertJsonPath('meta.page', 1)
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('data.1.id', $second->id)
            ->assertJsonPath('data.2.id', $third->id);

        $this->getJson("/api/posts/{$post->id}/comments?page=2&per_page=2")
            ->assertStatus(200)
            ->assertJsonPath('meta.page', 2)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.0.id', $third->id);

        $this->getJson("/api/posts/{$post->id}/comments?page=99&per_page=2")
            ->assertStatus(200)
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.total', 3);
    }

    public function test_tags_and_attachments_are_not_paginated(): void
    {
        $post = Post::factory()->create();
        $tag = Tag::factory()->create(['name' => 'php']);
        $tag->posts()->attach($post->id);

        $tagsResponse = $this->getJson('/api/tags?page=1&per_page=1')
            ->assertStatus(200)
            ->assertJsonPath('data', [['name' => 'php', 'posts_count' => 1]]);

        $this->assertArrayNotHasKey('meta', $tagsResponse->json());
    }
}
