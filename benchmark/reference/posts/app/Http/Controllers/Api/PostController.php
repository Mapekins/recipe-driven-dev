<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Post;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PostController extends Controller
{
    public function index(): JsonResponse
    {
        $posts = Post::query()
            ->with('author')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => $posts->map(fn (Post $post): array => $this->postPayload($post))->all(),
        ]);
    }

    public function show(int|string $id): JsonResponse
    {
        $post = $this->findPost($id);

        if ($post === null) {
            return $this->notFound();
        }

        return response()->json($this->postPayload($post));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validatePost($request);

        $post = Post::create([
            'user_id' => $request->user()->id,
            'title' => $validated['title'],
            'body' => $validated['body'],
        ]);

        return response()->json($this->postPayload($post->load('author')), 201);
    }

    public function update(Request $request, int|string $id): JsonResponse
    {
        $post = $this->findPost($id);

        if ($post === null) {
            return $this->notFound();
        }

        if (! $request->user() || $post->user_id !== $request->user()->id) {
            return $this->forbidden();
        }

        $validated = $this->validatePost($request);

        $post->update([
            'title' => $validated['title'],
            'body' => $validated['body'],
        ]);

        return response()->json($this->postPayload($post->load('author')));
    }

    public function destroy(Request $request, int|string $id): JsonResponse
    {
        $post = $this->findPost($id);

        if ($post === null) {
            return $this->notFound();
        }

        if (! $request->user() || $post->user_id !== $request->user()->id) {
            return $this->forbidden();
        }

        $post->delete();

        return response()->json(null, 204);
    }

    private function findPost(int|string $id): ?Post
    {
        return Post::query()->with('author')->find($id);
    }

    /**
     * @return array{title: string, body: string}
     */
    private function validatePost(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'min:1', 'max:150'],
            'body' => ['required', 'string', 'min:1', 'max:5000'],
        ]);
    }

    /**
     * @return array{id: int, title: string, body: string, author: array{id: int, name: string}, created_at: string|null}
     */
    private function postPayload(Post $post): array
    {
        return [
            'id' => $post->id,
            'title' => $post->title,
            'body' => $post->body,
            'author' => [
                'id' => $post->author->id,
                'name' => $post->author->name,
            ],
            'created_at' => $post->created_at?->toJSON(),
        ];
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => 'Post not found.'], 404);
    }

    private function forbidden(): JsonResponse
    {
        return response()->json(['message' => 'You are not the author of this post.'], 403);
    }
}
