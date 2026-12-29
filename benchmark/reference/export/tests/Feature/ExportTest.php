<?php

namespace Tests\Feature;

use App\Models\Comment;
use App\Models\Post;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExportTest extends TestCase
{
    use RefreshDatabase;

    private function tokenFor(User $user): string
    {
        return $user->createToken('api')->plainTextToken;
    }

    /**
     * @return list<list<string>>
     */
    private function csvRows(string $content): array
    {
        $rows = [];
        $output = fopen('php://temp', 'r+b');
        fwrite($output, $content);
        rewind($output);

        while (($row = fgetcsv($output, null, ',', '"', '')) !== false) {
            $rows[] = array_map(fn ($cell) => $cell === null ? '' : (string) $cell, $row);
        }

        fclose($output);

        return $rows;
    }

    public function test_export_requires_login(): void
    {
        $this->get('/api/posts/export')->assertStatus(401);
    }

    public function test_user_exports_only_own_posts_by_default(): void
    {
        $user = User::factory()->create(['name' => 'Alice']);
        $other = User::factory()->create(['name' => 'Bob']);

        $mineOld = Post::factory()->for($user)->create(['title' => 'Mine old', 'created_at' => now()->subHours(2)]);
        $mineNew = Post::factory()->for($user)->create(['title' => 'Mine new', 'created_at' => now()->subHour()]);
        Post::factory()->for($other)->create(['title' => 'Not mine', 'created_at' => now()]);

        $response = $this->withHeader('Authorization', "Bearer {$this->tokenFor($user)}")
            ->get('/api/posts/export');

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'text/csv; charset=utf-8');
        $response->assertHeader('Content-Disposition', 'attachment; filename="posts.csv"');

        $content = $response->getContent();
        $this->assertStringStartsNotWith("\xEF\xBB\xBF", $content, 'CSV must be UTF-8 without BOM');

        $rows = $this->csvRows($content);

        $this->assertSame(['id', 'title', 'author', 'created_at', 'comments_count', 'tags'], $rows[0]);
        $this->assertCount(3, $rows);
        $this->assertSame((string) $mineNew->id, $rows[1][0]);
        $this->assertSame('Mine new', $rows[1][1]);
        $this->assertSame('Alice', $rows[1][2]);
        $this->assertSame($mineNew->created_at->toJSON(), $rows[1][3]);
        $this->assertSame('0', $rows[1][4]);
        $this->assertSame('', $rows[1][5]);
        $this->assertSame((string) $mineOld->id, $rows[2][0]);
    }

    public function test_admin_can_export_all_posts_with_all_1(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Admin']);
        $alice = User::factory()->create(['name' => 'Alice']);
        $bob = User::factory()->create(['name' => 'Bob']);

        $first = Post::factory()->for($alice)->create(['title' => 'Alice post', 'created_at' => now()->subHour()]);
        $second = Post::factory()->for($bob)->create(['title' => 'Bob post', 'created_at' => now()]);

        $response = $this->withHeader('Authorization', "Bearer {$this->tokenFor($admin)}")
            ->get('/api/posts/export?all=1');

        $response->assertStatus(200);

        $rows = $this->csvRows($response->getContent());

        $this->assertCount(3, $rows);
        $this->assertSame((string) $second->id, $rows[1][0]);
        $this->assertSame('Bob', $rows[1][2]);
        $this->assertSame((string) $first->id, $rows[2][0]);
        $this->assertSame('Alice', $rows[2][2]);
    }

    public function test_non_admin_all_1_is_forbidden(): void
    {
        foreach (['user', 'moderator'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            Post::factory()->for($user)->create(['title' => 'Mine']);

            $this->withHeader('Authorization', "Bearer {$this->tokenFor($user)}")
                ->getJson('/api/posts/export?all=1')
                ->assertStatus(403)
                ->assertJsonStructure(['message']);
        }
    }

    public function test_export_includes_comments_count_and_sorted_tags(): void
    {
        $user = User::factory()->create(['name' => 'Alice']);
        $post = Post::factory()->for($user)->create(['title' => 'Tagged', 'created_at' => now()]);
        Comment::factory()->count(2)->for($post)->create();
        $post->tags()->attach([
            Tag::factory()->create(['name' => 'php'])->id,
            Tag::factory()->create(['name' => 'laravel'])->id,
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$this->tokenFor($user)}")
            ->get('/api/posts/export')
            ->assertStatus(200);

        $rows = $this->csvRows($response->getContent());

        $this->assertSame('2', $rows[1][4]);
        $this->assertSame('laravel;php', $rows[1][5]);
    }

    public function test_export_search_and_tag_filters_match_post_list(): void
    {
        $user = User::factory()->create();
        $token = $this->tokenFor($user);

        $match = Post::factory()->for($user)->create(['title' => 'Laravel tips', 'body' => 'x', 'created_at' => now()->subHour()]);
        $tagOnly = Post::factory()->for($user)->create(['title' => 'Vue tips', 'body' => 'x', 'created_at' => now()]);
        $textOnly = Post::factory()->for($user)->create(['title' => 'Laravel news', 'body' => 'x', 'created_at' => now()]);
        $php = Tag::factory()->create(['name' => 'php']);
        $php->posts()->attach([$match->id, $tagOnly->id]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->get('/api/posts/export?q=Laravel&tag=PHP')
            ->assertStatus(200);

        $rows = $this->csvRows($response->getContent());

        $this->assertCount(2, $rows);
        $this->assertSame((string) $match->id, $rows[1][0]);

        // Tag filter alone is case-insensitive; q alone matches title/body.
        $tagResponse = $this->withHeader('Authorization', "Bearer {$token}")
            ->get('/api/posts/export?tag=php')
            ->assertStatus(200);
        $tagRows = $this->csvRows($tagResponse->getContent());
        $this->assertCount(3, $tagRows);

        $qResponse = $this->withHeader('Authorization', "Bearer {$token}")
            ->get('/api/posts/export?q=laravel')
            ->assertStatus(200);
        $qRows = $this->csvRows($qResponse->getContent());
        $this->assertCount(3, $qRows);
    }

    public function test_export_q_too_long_returns_422(): void
    {
        $user = User::factory()->create();

        $this->withHeader('Authorization', "Bearer {$this->tokenFor($user)}")
            ->getJson('/api/posts/export?q='.str_repeat('a', 101))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['q']);
    }

    public function test_export_is_not_split_into_pages_and_tie_breaks_by_id_desc(): void
    {
        $user = User::factory()->create();
        $sameTime = now();
        $first = Post::factory()->for($user)->create(['title' => 'First', 'created_at' => $sameTime]);
        $second = Post::factory()->for($user)->create(['title' => 'Second', 'created_at' => $sameTime]);
        $third = Post::factory()->for($user)->create(['title' => 'Third', 'created_at' => $sameTime]);

        // 12 more posts: more than the default page size of 10.
        Post::factory()->for($user)->count(12)->create(['created_at' => $sameTime]);

        $response = $this->withHeader('Authorization', "Bearer {$this->tokenFor($user)}")
            ->get('/api/posts/export')
            ->assertStatus(200);

        $rows = $this->csvRows($response->getContent());

        $this->assertCount(16, $rows); // header + 15 posts
        $ids = array_column($rows, 0);
        $this->assertContains((string) $first->id, $ids);
        // Same timestamp: highest id first among the named three at the tail end ordering.
        $positions = array_flip($ids);
        $this->assertLessThan($positions[(string) $second->id], $positions[(string) $third->id]);
        $this->assertLessThan($positions[(string) $first->id], $positions[(string) $second->id]);
    }

    public function test_export_formula_prefixes_are_guarded(): void
    {
        $author = User::factory()->create(['name' => '=evil-author']);
        $token = $this->tokenFor($author);

        $titles = ['=SUM(1)', '+plus', '-minus', '@mention', 'normal'];

        foreach ($titles as $index => $title) {
            Post::factory()->for($author)->create([
                'title' => $title,
                'created_at' => now()->subMinutes(10 - $index),
            ]);
        }

        $post = Post::factory()->for($author)->create([
            'title' => '  =leading-space-not-guarded',
            'created_at' => now(),
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->get('/api/posts/export')
            ->assertStatus(200);

        $rows = $this->csvRows($response->getContent());
        $content = $response->getContent();

        $titles = array_column(array_slice($rows, 1), 1);
        $this->assertContains("'=SUM(1)", $titles);
        $this->assertContains("'+plus", $titles);
        $this->assertContains("'-minus", $titles);
        $this->assertContains("'@mention", $titles);
        $this->assertContains('normal', $titles);
        $this->assertContains('  =leading-space-not-guarded', $titles);
        $this->assertStringContainsString("'=SUM(1)", $content);
        $this->assertStringContainsString("'+plus", $content);
        $this->assertStringContainsString("'-minus", $content);
        $this->assertStringContainsString("'@mention", $content);
        $this->assertStringContainsString("'=evil-author", $content);
        $this->assertStringContainsString('  =leading-space-not-guarded', $content);
        $this->assertStringNotContainsString("'=leading-space", $content);

        // Guarded author appears on every row.
        foreach (array_slice($rows, 1) as $row) {
            $this->assertSame("'=evil-author", $row[2]);
        }

        $this->assertNotNull($post);
    }

    public function test_export_quotes_values_with_commas_quotes_and_newlines(): void
    {
        $user = User::factory()->create(['name' => 'Doe, Jane']);
        $post = Post::factory()->for($user)->create([
            'title' => "He said \"hello\",\nthen left",
            'created_at' => now(),
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$this->tokenFor($user)}")
            ->get('/api/posts/export')
            ->assertStatus(200);

        $rows = $this->csvRows($response->getContent());

        $this->assertCount(2, $rows);
        $this->assertSame($post->title, $rows[1][1]);
        $this->assertSame('Doe, Jane', $rows[1][2]);
    }

    public function test_export_route_does_not_shadow_post_show(): void
    {
        $user = User::factory()->create();
        $post = Post::factory()->for($user)->create(['title' => 'Real post']);

        $this->getJson("/api/posts/{$post->id}")
            ->assertStatus(200)
            ->assertJsonPath('title', 'Real post');
    }

    public function test_export_all_other_values_mean_own_posts_for_admin(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $other = User::factory()->create();
        Post::factory()->for($admin)->create(['title' => 'Admin own']);
        Post::factory()->for($other)->create(['title' => 'Other post']);

        foreach (['all=0', 'all=2', 'all=true', ''] as $query) {
            $url = '/api/posts/export'.($query !== '' ? "?{$query}" : '');

            $response = $this->withHeader('Authorization', "Bearer {$this->tokenFor($admin)}")
                ->get($url)
                ->assertStatus(200);

            $rows = $this->csvRows($response->getContent());

            $this->assertCount(2, $rows, "Expected only admin posts for [{$url}]");
            $this->assertSame('Admin own', $rows[1][1]);
        }
    }
}
