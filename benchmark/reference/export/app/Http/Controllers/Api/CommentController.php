<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Comment;
use App\Models\Post;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CommentController extends Controller
{
    public function index(Request $request, int|string $postId): JsonResponse
    {
        $post = Post::find($postId);

        if ($post === null) {
            return $this->postNotFound();
        }

        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? 10);

        $query = $post->comments()
            ->with('author')
            ->orderBy('created_at')
            ->orderBy('id');

        $total = (clone $query)->count();

        $comments = $query->skip(($page - 1) * $perPage)
            ->take($perPage)
            ->get();

        return response()->json([
            'data' => $comments->map(fn (Comment $comment): array => $this->commentPayload($comment))->all(),
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
            ],
        ]);
    }

    public function store(Request $request, int|string $postId): JsonResponse
    {
        $post = Post::find($postId);

        if ($post === null) {
            return $this->postNotFound();
        }

        $validated = $request->validate([
            'text' => ['required', 'string', 'min:1', 'max:1000'],
        ]);

        $comment = $post->comments()->create([
            'user_id' => $request->user()->id,
            'text' => $validated['text'],
        ]);

        $comment->setRelation('post', $post);

        app(NotificationService::class)->notifyCommentCreated($comment);

        return response()->json($this->commentPayload($comment->load('author')), 201);
    }

    public function destroy(Request $request, int|string $id): JsonResponse
    {
        $comment = Comment::query()->with('post')->find($id);

        if ($comment === null) {
            return $this->commentNotFound();
        }

        $user = $request->user();
        $userId = $user->id;

        if ($comment->user_id !== $userId && $comment->post->user_id !== $userId && ! $user->isModeratorOrAdmin()) {
            return response()->json(['message' => 'You are not allowed to delete this comment.'], 403);
        }

        $service = app(NotificationService::class);

        if ($user->isModeratorOrAdmin()) {
            $service->notifyCommentModerated($user, $comment);
        }

        $service->deleteForComment($comment->id);

        $comment->delete();

        return response()->json(null, 204);
    }

    /**
     * @return array{id: int, text: string, author: array{id: int, name: string}, created_at: string|null}
     */
    private function commentPayload(Comment $comment): array
    {
        return [
            'id' => $comment->id,
            'text' => $comment->text,
            'author' => [
                'id' => $comment->author->id,
                'name' => $comment->author->name,
            ],
            'created_at' => $comment->created_at?->toJSON(),
        ];
    }

    private function postNotFound(): JsonResponse
    {
        return response()->json(['message' => 'Post not found.'], 404);
    }

    private function commentNotFound(): JsonResponse
    {
        return response()->json(['message' => 'Comment not found.'], 404);
    }
}
