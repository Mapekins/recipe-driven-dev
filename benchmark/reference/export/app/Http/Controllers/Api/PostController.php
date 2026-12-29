<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Post;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PostController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'tag' => ['nullable', 'string'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            'sort' => ['nullable', 'string', 'in:newest,oldest,most_commented'],
        ]);

        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? 10);
        $sort = $validated['sort'] ?? 'newest';

        $query = Post::query()
            ->with('author')
            ->withCount('comments');

        $tag = $validated['tag'] ?? null;

        if ($tag !== null && $tag !== '') {
            $normalizedTag = strtolower(trim($tag));

            $query->whereHas('tags', function ($builder) use ($normalizedTag): void {
                $builder->whereRaw('LOWER(tags.name) = ?', [$normalizedTag]);
            });
        }

        $q = $validated['q'] ?? null;

        if ($q !== null && $q !== '') {
            $escaped = addcslashes(strtolower($q), '%_\\');
            $term = '%'.$escaped.'%';

            $query->where(function ($builder) use ($term): void {
                $builder->whereRaw('LOWER(title) LIKE ? ESCAPE ?', [$term, '\\'])
                    ->orWhereRaw('LOWER(body) LIKE ? ESCAPE ?', [$term, '\\']);
            });
        }

        if ($sort === 'oldest') {
            $query->orderBy('created_at')
                ->orderBy('id');
        } elseif ($sort === 'most_commented') {
            $query->orderByDesc('comments_count')
                ->orderByDesc('created_at')
                ->orderByDesc('id');
        } else {
            $query->orderByDesc('created_at')
                ->orderByDesc('id');
        }

        $total = (clone $query)->count();

        $posts = $query->skip(($page - 1) * $perPage)
            ->take($perPage)
            ->get();

        return response()->json([
            'data' => $posts->map(fn (Post $post): array => $this->postPayload($post))->all(),
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
            ],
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

        $user = $request->user();

        if (! $user || ($post->user_id !== $user->id && ! $user->isModeratorOrAdmin())) {
            return $this->forbidden();
        }

        $service = app(NotificationService::class);

        if ($user->isModeratorOrAdmin()) {
            $service->notifyPostModerated($user, $post);
        }

        $service->deleteForPost($post->id);

        foreach ($post->attachments()->get() as $attachment) {
            $attachment->delete();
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
