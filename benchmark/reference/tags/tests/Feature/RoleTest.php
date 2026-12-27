<?php

namespace Tests\Feature;

use App\Models\Comment;
use App\Models\Post;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoleTest extends TestCase
{
    use RefreshDatabase;

    private function tokenFor(User $user): string
    {
        return $user->createToken('api')->plainTextToken;
    }

    public function test_new_user_has_user_role_and_registration_role_is_ignored(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'Mallory',
            'email' => 'mallory@example.com',
            'password' => 'password123',
            'role' => 'admin',
        ]);
        $response->assertStatus(201);

        $this->assertSame('user', User::where('email', 'mallory@example.com')->first()->role);

        $token = $response->json('token');
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/me/role')
            ->assertStatus(200)
            ->assertJsonPath('role', 'user');
    }

    public function test_me_role_requires_login(): void
    {
        $this->getJson('/api/me/role')->assertStatus(401);
    }

    public function test_admin_can_change_another_users_role(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $target = User::factory()->create(['role' => 'user']);

        $this->withHeader('Authorization', "Bearer {$this->tokenFor($admin)}")
            ->putJson("/api/users/{$target->id}/role", ['role' => 'moderator'])
            ->assertStatus(200)
            ->assertJsonPath('id', $target->id)
            ->assertJsonPath('role', 'moderator');

        $this->assertSame('moderator', $target->fresh()->role);
    }

    public function test_admin_cannot_change_own_role(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->withHeader('Authorization', "Bearer {$this->tokenFor($admin)}")
            ->putJson("/api/users/{$admin->id}/role", ['role' => 'user'])
            ->assertStatus(403);

        $this->assertSame('admin', $admin->fresh()->role);
    }

    public function test_non_admin_cannot_change_roles(): void
    {
        $user = User::factory()->create(['role' => 'user']);
        $moderator = User::factory()->create(['role' => 'moderator']);
        $target = User::factory()->create(['role' => 'user']);

        $this->withHeader('Authorization', "Bearer {$this->tokenFor($user)}")
            ->putJson("/api/users/{$target->id}/role", ['role' => 'admin'])
            ->assertStatus(403);

        $this->withHeader('Authorization', "Bearer {$this->tokenFor($moderator)}")
            ->putJson("/api/users/{$target->id}/role", ['role' => 'admin'])
            ->assertStatus(403);

        $this->assertSame('user', $target->fresh()->role);
    }

    public function test_changing_role_of_missing_user_404_and_unknown_role_422(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $target = User::factory()->create(['role' => 'user']);
        $token = $this->tokenFor($admin);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson('/api/users/9999/role', ['role' => 'user'])
            ->assertStatus(404);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("/api/users/{$target->id}/role", ['role' => 'superuser'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['role']);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("/api/users/{$target->id}/role", [])
            ->assertStatus(422);
    }

    public function test_changing_role_requires_login(): void
    {
        $target = User::factory()->create();

        $this->putJson("/api/users/{$target->id}/role", ['role' => 'admin'])
            ->assertStatus(401);
    }

    public function test_moderator_and_admin_can_delete_any_post_but_not_edit(): void
    {
        $author = User::factory()->create();
        $post = Post::factory()->for($author)->create();

        foreach (['moderator', 'admin'] as $role) {
            $privileged = User::factory()->create(['role' => $role]);
            $token = $this->tokenFor($privileged);

            $this->withHeader('Authorization', "Bearer {$token}")
                ->putJson("/api/posts/{$post->id}", ['title' => 'Hacked', 'body' => 'Hacked'])
                ->assertStatus(403);

            $this->withHeader('Authorization', "Bearer {$token}")
                ->deleteJson("/api/posts/{$post->id}")
                ->assertStatus(204);

            $replacement = Post::factory()->for($author)->create();
            $post = $replacement;
        }
    }

    public function test_moderator_and_admin_can_delete_any_comment(): void
    {
        $postAuthor = User::factory()->create();
        $post = Post::factory()->for($postAuthor)->create();

        foreach (['moderator', 'admin'] as $role) {
            $commentAuthor = User::factory()->create();
            $comment = Comment::factory()->for($post)->for($commentAuthor, 'author')->create();
            $privileged = User::factory()->create(['role' => $role]);

            $this->withHeader('Authorization', "Bearer {$this->tokenFor($privileged)}")
                ->deleteJson("/api/comments/{$comment->id}")
                ->assertStatus(204);

            $this->assertDatabaseMissing('comments', ['id' => $comment->id]);
        }
    }

    public function test_regular_user_still_cannot_delete_others_post_or_comment(): void
    {
        $author = User::factory()->create(['role' => 'user']);
        $post = Post::factory()->for($author)->create();
        $comment = Comment::factory()->for($post)->create();
        $other = User::factory()->create(['role' => 'user']);

        $this->withHeader('Authorization', "Bearer {$this->tokenFor($other)}")
            ->deleteJson("/api/posts/{$post->id}")
            ->assertStatus(403);

        $this->withHeader('Authorization', "Bearer {$this->tokenFor($other)}")
            ->deleteJson("/api/comments/{$comment->id}")
            ->assertStatus(403);
    }

    public function test_seeder_creates_admin(): void
    {
        $this->seed();

        $admin = User::where('email', 'admin@example.lv')->first();
        $this->assertNotNull($admin);
        $this->assertSame('Admin', $admin->name);
        $this->assertSame('admin', $admin->role);

        $this->postJson('/api/login', [
            'email' => 'admin@example.lv',
            'password' => 'admin-password',
        ])->assertStatus(200);
    }
}
