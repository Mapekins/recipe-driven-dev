<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Post;
use App\Models\Tag;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TagController extends Controller
{
    public function update(Request $request, int|string $postId): JsonResponse
    {
        $post = Post::find($postId);

        if ($post === null) {
            return response()->json(['message' => 'Post not found.'], 404);
        }

        if (! $request->user() || $post->user_id !== $request->user()->id) {
            return response()->json(['message' => 'You are not the author of this post.'], 403);
        }

        $rawTags = $request->input('tags');

        if (is_array($rawTags)) {
            $request->merge(['tags' => $this->normalize($rawTags)]);
        }

        $validated = $request->validate([
            'tags' => ['present', 'array', 'max:5'],
            'tags.*' => ['required', 'string', 'min:1', 'max:30', 'regex:/^[a-z0-9-]+$/'],
        ]);

        $names = $validated['tags'];
        sort($names);

        $tagIds = [];

        foreach ($names as $name) {
            $tag = Tag::firstOrCreate(['name' => $name]);
            $tagIds[] = $tag->id;
        }

        $post->tags()->sync($tagIds);

        return response()->json(['tags' => $names]);
    }

    public function showForPost(int|string $postId): JsonResponse
    {
        $post = Post::find($postId);

        if ($post === null) {
            return response()->json(['message' => 'Post not found.'], 404);
        }

        $names = $post->tags()->orderBy('name')->pluck('name')->all();

        return response()->json(['tags' => $names]);
    }

    public function index(): JsonResponse
    {
        $tags = Tag::query()
            ->withCount('posts')
            ->whereHas('posts')
            ->orderBy('name')
            ->get(['id', 'name']);

        return response()->json([
            'data' => $tags->map(fn (Tag $tag): array => [
                'name' => $tag->name,
                'posts_count' => $tag->posts_count,
            ])->all(),
        ]);
    }

    /**
     * @param  list<string>  $tags
     * @return list<string>
     */
    private function normalize(array $tags): array
    {
        $names = [];

        foreach ($tags as $tag) {
            $normalized = is_string($tag) ? strtolower(trim($tag)) : $tag;

            if (! in_array($normalized, $names, true)) {
                $names[] = $normalized;
            }
        }

        sort($names);

        return $names;
    }
}
