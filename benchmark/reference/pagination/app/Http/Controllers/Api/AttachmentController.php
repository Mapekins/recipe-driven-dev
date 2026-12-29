<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Post;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AttachmentController extends Controller
{
    private const MAX_SIZE = 1048576;

    /**
     * @var list<string>
     */
    private const ALLOWED_MIME_TYPES = ['image/png', 'image/jpeg', 'application/pdf'];

    public function index(int|string $postId): JsonResponse
    {
        $post = Post::find($postId);

        if ($post === null) {
            return $this->postNotFound();
        }

        $attachments = $post->attachments()
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $attachments->map(fn (Attachment $attachment): array => $this->attachmentPayload($attachment))->all(),
        ]);
    }

    public function store(Request $request, int|string $postId): JsonResponse
    {
        $post = Post::find($postId);

        if ($post === null) {
            return $this->postNotFound();
        }

        if ($post->user_id !== $request->user()->id) {
            return response()->json(['message' => 'You are not the author of this post.'], 403);
        }

        $file = $request->file('file');

        if ($file === null || ! $file->isValid()) {
            throw ValidationException::withMessages([
                'file' => ['A file is required.'],
            ]);
        }

        if ($file->getSize() > self::MAX_SIZE) {
            throw ValidationException::withMessages([
                'file' => ['The file may not be greater than 1048576 bytes.'],
            ]);
        }

        $mimeType = $this->detectMimeType($file->getRealPath(), $file->getMimeType());

        if (! in_array($mimeType, self::ALLOWED_MIME_TYPES, true)) {
            throw ValidationException::withMessages([
                'file' => ['The file must be a PNG, JPEG or PDF.'],
            ]);
        }

        $path = $file->store('attachments', 'local');

        $attachment = $post->attachments()->create([
            'name' => $file->getClientOriginalName(),
            'path' => $path,
            'size' => $file->getSize(),
            'mime_type' => $mimeType,
        ]);

        return response()->json($this->attachmentPayload($attachment), 201);
    }

    public function show(int|string $id): BinaryFileResponse|JsonResponse
    {
        $attachment = Attachment::find($id);

        if ($attachment === null || ! Storage::disk('local')->exists($attachment->path)) {
            return $this->attachmentNotFound();
        }

        $disposition = 'attachment; filename="'.$this->escapeFilename($attachment->name).'"';

        return response()->download(
            Storage::disk('local')->path($attachment->path),
            $attachment->name,
            [
                'Content-Type' => $attachment->mime_type,
                'Content-Disposition' => $disposition,
            ],
        );
    }

    public function destroy(Request $request, int|string $id): JsonResponse
    {
        $attachment = Attachment::with('post')->find($id);

        if ($attachment === null) {
            return $this->attachmentNotFound();
        }

        if ($attachment->post === null || $attachment->post->user_id !== $request->user()->id) {
            return response()->json(['message' => 'You are not the author of this post.'], 403);
        }

        $attachment->delete();

        return response()->json(null, 204);
    }

    private function detectMimeType(string|false $path, ?string $fallback): string
    {
        $detected = $path !== false && $path !== '' ? mime_content_type($path) : false;

        if ($detected === false || $detected === '') {
            $detected = $fallback;
        }

        return (string) $detected;
    }

    private function escapeFilename(string $name): string
    {
        return str_replace(['"', "\\", "\r", "\n"], '', $name);
    }

    /**
     * @return array{id: int, name: string, size: int, mime_type: string}
     */
    private function attachmentPayload(Attachment $attachment): array
    {
        return [
            'id' => $attachment->id,
            'name' => $attachment->name,
            'size' => (int) $attachment->size,
            'mime_type' => $attachment->mime_type,
        ];
    }

    private function postNotFound(): JsonResponse
    {
        return response()->json(['message' => 'Post not found.'], 404);
    }

    private function attachmentNotFound(): JsonResponse
    {
        return response()->json(['message' => 'Attachment not found.'], 404);
    }
}
