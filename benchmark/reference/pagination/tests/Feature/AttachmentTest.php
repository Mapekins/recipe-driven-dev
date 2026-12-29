<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttachmentTest extends TestCase
{
    use RefreshDatabase;

    private function tokenFor(User $user): string
    {
        return $user->createToken('api')->plainTextToken;
    }

    private function pngFile(string $name = 'image.png'): UploadedFile
    {
        // 1x1 transparent PNG.
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAwMCAO+ip1sAAAAASUVORK5CYII=');

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    public function test_author_can_upload_attachment(): void
    {
        Storage::fake('local');
        $author = User::factory()->create();
        $post = Post::factory()->for($author)->create();
        $token = $this->tokenFor($author);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->post("/api/posts/{$post->id}/attachments", [
                'file' => $this->pngFile('photo.png'),
            ])
            ->assertStatus(201)
            ->assertJsonStructure(['id', 'name', 'size', 'mime_type'])
            ->assertJsonPath('name', 'photo.png')
            ->assertJsonPath('mime_type', 'image/png');

        $this->assertSame(1, $post->attachments()->count());
        $attachment = $post->attachments()->first();
        Storage::disk('local')->assertExists($attachment->path);
    }

    public function test_upload_detects_type_from_content_not_name(): void
    {
        Storage::fake('local');
        $author = User::factory()->create();
        $post = Post::factory()->for($author)->create();
        $token = $this->tokenFor($author);

        // PNG bytes in a file named .txt must still be accepted as PNG.
        $this->withHeader('Authorization', "Bearer {$token}")
            ->post("/api/posts/{$post->id}/attachments", [
                'file' => $this->pngFile('photo.txt'),
            ])
            ->assertStatus(201)
            ->assertJsonPath('mime_type', 'image/png');
    }

    public function test_non_author_cannot_upload(): void
    {
        Storage::fake('local');
        $post = Post::factory()->create();
        $token = $this->tokenFor(User::factory()->create());

        $this->withHeader('Authorization', "Bearer {$token}")
            ->post("/api/posts/{$post->id}/attachments", [
                'file' => $this->pngFile(),
            ])
            ->assertStatus(403)
            ->assertJsonStructure(['message']);

        $this->assertSame(0, $post->attachments()->count());
    }

    public function test_upload_requires_login(): void
    {
        $post = Post::factory()->create();

        $this->post("/api/posts/{$post->id}/attachments", [
            'file' => $this->pngFile(),
        ])->assertStatus(401);
    }

    public function test_upload_to_missing_post_returns_404(): void
    {
        Storage::fake('local');
        $token = $this->tokenFor(User::factory()->create());

        $this->withHeader('Authorization', "Bearer {$token}")
            ->post('/api/posts/9999/attachments', [
                'file' => $this->pngFile(),
            ])
            ->assertStatus(404);
    }

    public function test_upload_validation_missing_wrong_type_and_too_large(): void
    {
        Storage::fake('local');
        $author = User::factory()->create();
        $post = Post::factory()->for($author)->create();
        $token = $this->tokenFor($author);
        $headers = ['Authorization' => "Bearer {$token}"];

        // Missing file.
        $this->withHeaders($headers)
            ->post("/api/posts/{$post->id}/attachments", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);

        // Wrong type (plain text detected from content).
        $this->withHeaders($headers)
            ->post("/api/posts/{$post->id}/attachments", [
                'file' => UploadedFile::fake()->createWithContent('note.png', 'just some text'),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);

        // Too large (1 MiB + 1) even with a valid PNG header.
        $big = "\x89PNG\r\n\x1a\n".str_repeat('a', 1048577);
        $this->withHeaders($headers)
            ->post("/api/posts/{$post->id}/attachments", [
                'file' => UploadedFile::fake()->createWithContent('big.png', $big),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);

        $this->assertSame(0, $post->attachments()->count());
    }

    public function test_anyone_can_list_attachments_oldest_first(): void
    {
        Storage::fake('local');
        $author = User::factory()->create();
        $post = Post::factory()->for($author)->create();
        $token = $this->tokenFor($author);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->post("/api/posts/{$post->id}/attachments", ['file' => $this->pngFile('first.png')])
            ->assertStatus(201);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->post("/api/posts/{$post->id}/attachments", ['file' => $this->pngFile('second.png')])
            ->assertStatus(201);

        $this->getJson("/api/posts/{$post->id}/attachments")
            ->assertStatus(200)
            ->assertJsonStructure(['data' => [['id', 'name', 'size', 'mime_type']]])
            ->assertJsonPath('data.0.name', 'first.png')
            ->assertJsonPath('data.1.name', 'second.png');
    }

    public function test_listing_attachments_of_missing_post_returns_404(): void
    {
        $this->getJson('/api/posts/9999/attachments')->assertStatus(404);
    }

    public function test_anyone_can_download_attachment_with_headers(): void
    {
        Storage::fake('local');
        $author = User::factory()->create();
        $post = Post::factory()->for($author)->create();
        $token = $this->tokenFor($author);

        $upload = $this->withHeader('Authorization', "Bearer {$token}")
            ->post("/api/posts/{$post->id}/attachments", ['file' => $this->pngFile('photo.png')])
            ->assertStatus(201);

        $id = $upload->json('id');

        $download = $this->get("/api/attachments/{$id}");
        $download->assertStatus(200);
        $download->assertHeader('Content-Type', 'image/png');
        $this->assertStringContainsString('attachment', $download->headers->get('Content-Disposition'));
        $this->assertStringContainsString('photo.png', $download->headers->get('Content-Disposition'));
    }

    public function test_downloading_missing_attachment_returns_404(): void
    {
        $this->getJson('/api/attachments/9999')->assertStatus(404);
    }

    public function test_author_can_delete_attachment_and_file_removed(): void
    {
        Storage::fake('local');
        $author = User::factory()->create();
        $post = Post::factory()->for($author)->create();
        $token = $this->tokenFor($author);

        $upload = $this->withHeader('Authorization', "Bearer {$token}")
            ->post("/api/posts/{$post->id}/attachments", ['file' => $this->pngFile()])
            ->assertStatus(201);

        $attachment = $post->attachments()->findOrFail($upload->json('id'));
        $path = $attachment->path;
        Storage::disk('local')->assertExists($path);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->deleteJson("/api/attachments/{$attachment->id}")
            ->assertStatus(204);

        $this->assertDatabaseMissing('attachments', ['id' => $attachment->id]);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_non_author_cannot_delete_attachment(): void
    {
        Storage::fake('local');
        $author = User::factory()->create();
        $post = Post::factory()->for($author)->create();
        $authorToken = $this->tokenFor($author);
        $other = User::factory()->create();

        $upload = $this->withHeader('Authorization', "Bearer {$authorToken}")
            ->post("/api/posts/{$post->id}/attachments", ['file' => $this->pngFile()])
            ->assertStatus(201);

        Sanctum::actingAs($other);

        $this->deleteJson("/api/attachments/{$upload->json('id')}")
            ->assertStatus(403);

        $this->assertSame(1, $post->attachments()->count());
    }

    public function test_deleting_attachment_requires_login_and_missing_returns_404(): void
    {
        Storage::fake('local');
        $author = User::factory()->create();
        $post = Post::factory()->for($author)->create();
        $token = $this->tokenFor($author);

        // Unauthenticated delete is rejected before any authenticated call.
        $this->deleteJson('/api/attachments/1')->assertStatus(401);

        $upload = $this->withHeader('Authorization', "Bearer {$token}")
            ->post("/api/posts/{$post->id}/attachments", ['file' => $this->pngFile()])
            ->assertStatus(201);

        $id = $upload->json('id');

        $this->assertNotNull($id);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->deleteJson('/api/attachments/9999')
            ->assertStatus(404);
    }

    public function test_deleting_post_deletes_attachments_and_files(): void
    {
        Storage::fake('local');
        $author = User::factory()->create();
        $post = Post::factory()->for($author)->create();
        $token = $this->tokenFor($author);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->post("/api/posts/{$post->id}/attachments", ['file' => $this->pngFile()])
            ->assertStatus(201);

        $attachment = $post->attachments()->first();
        $path = $attachment->path;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->deleteJson("/api/posts/{$post->id}")
            ->assertStatus(204);

        $this->assertDatabaseMissing('attachments', ['id' => $attachment->id]);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_pdf_and_jpeg_are_accepted(): void
    {
        Storage::fake('local');
        $author = User::factory()->create();
        $post = Post::factory()->for($author)->create();
        $token = $this->tokenFor($author);
        $headers = ['Authorization' => "Bearer {$token}"];

        $pdf = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF";
        $this->withHeaders($headers)
            ->post("/api/posts/{$post->id}/attachments", [
                'file' => UploadedFile::fake()->createWithContent('doc.pdf', $pdf),
            ])
            ->assertStatus(201)
            ->assertJsonPath('mime_type', 'application/pdf');

        // Minimal JPEG SOI header bytes.
        $jpeg = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9";
        $this->withHeaders($headers)
            ->post("/api/posts/{$post->id}/attachments", [
                'file' => UploadedFile::fake()->createWithContent('photo.jpg', $jpeg),
            ])
            ->assertStatus(201)
            ->assertJsonPath('mime_type', 'image/jpeg');
    }
}
