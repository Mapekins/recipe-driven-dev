<?php

namespace Tests\Feature;

use App\Models\LoginAttempt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_returns_201_with_user_and_token(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'password' => 'password123',
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure(['user' => ['id', 'name', 'email'], 'token'])
            ->assertJsonPath('user.name', 'Alice')
            ->assertJsonPath('user.email', 'alice@example.com');

        $this->assertDatabaseHas('users', ['email' => 'alice@example.com']);
        $this->assertNotEquals('password123', User::first()->password);
    }

    public function test_register_validation_errors(): void
    {
        $this->postJson('/api/register', [
            'name' => 'Alice',
            'email' => 'not-an-email',
            'password' => 'short',
        ])->assertStatus(422)->assertJsonValidationErrors(['email', 'password']);

        User::factory()->create(['email' => 'alice@example.com']);

        $this->postJson('/api/register', [
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'password' => 'password123',
        ])->assertStatus(422)->assertJsonValidationErrors(['email']);
    }

    public function test_login_me_and_logout(): void
    {
        User::factory()->create(['email' => 'alice@example.com', 'password' => 'password123']);

        $this->getJson('/api/me')->assertStatus(401);

        $login = $this->postJson('/api/login', [
            'email' => 'alice@example.com',
            'password' => 'password123',
        ]);
        $login->assertStatus(200)->assertJsonStructure(['user' => ['id', 'name', 'email'], 'token']);

        $token = $login->json('token');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/me')
            ->assertStatus(200)
            ->assertJsonPath('email', 'alice@example.com');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/logout')
            ->assertStatus(204);

        // Token row must actually be deleted (logout makes it invalid).
        [$tokenId] = explode('|', $token);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $tokenId]);
    }

    public function test_deleted_token_is_rejected(): void
    {
        $user = User::factory()->create(['email' => 'alice@example.com', 'password' => 'password123']);
        $token = $user->createToken('api')->plainTextToken;

        $user->tokens()->delete();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/me')
            ->assertStatus(401);
    }

    public function test_login_wrong_credentials_401(): void
    {
        User::factory()->create(['email' => 'alice@example.com', 'password' => 'password123']);

        $this->postJson('/api/login', [
            'email' => 'alice@example.com',
            'password' => 'wrong-password',
        ])->assertStatus(401)->assertJsonStructure(['message']);
    }

    public function test_five_failed_logins_block_even_correct_password(): void
    {
        User::factory()->create(['email' => 'alice@example.com', 'password' => 'password123']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', [
                'email' => 'alice@example.com',
                'password' => 'wrong-password',
            ])->assertStatus(401);
        }

        $this->postJson('/api/login', [
            'email' => 'alice@example.com',
            'password' => 'password123',
        ])->assertStatus(429)->assertJsonStructure(['message']);

        // After 15 minutes the block lifts (oldest attempts expire).
        Carbon::setTestNow(now()->addMinutes(16));

        $this->postJson('/api/login', [
            'email' => 'alice@example.com',
            'password' => 'password123',
        ])->assertStatus(200);

        Carbon::setTestNow();
    }

    public function test_successful_login_resets_counter(): void
    {
        User::factory()->create(['email' => 'alice@example.com', 'password' => 'password123']);

        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/login', [
                'email' => 'alice@example.com',
                'password' => 'wrong-password',
            ])->assertStatus(401);
        }

        $this->postJson('/api/login', [
            'email' => 'alice@example.com',
            'password' => 'password123',
        ])->assertStatus(200);

        $this->assertSame(0, LoginAttempt::count());

        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/login', [
                'email' => 'alice@example.com',
                'password' => 'wrong-password',
            ])->assertStatus(401);
        }

        $this->postJson('/api/login', [
            'email' => 'alice@example.com',
            'password' => 'password123',
        ])->assertStatus(200);
    }
}
