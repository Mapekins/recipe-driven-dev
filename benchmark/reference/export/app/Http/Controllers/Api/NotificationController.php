<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? 10);
        $user = $request->user();

        $query = Notification::query()
            ->with('actor')
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $total = (clone $query)->count();
        $unread = Notification::query()
            ->where('user_id', $user->id)
            ->where('read', false)
            ->count();

        $notifications = $query->skip(($page - 1) * $perPage)
            ->take($perPage)
            ->get();

        return response()->json([
            'data' => $notifications->map(fn (Notification $notification): array => $this->notificationPayload($notification))->all(),
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'unread' => $unread,
            ],
        ]);
    }

    public function markRead(Request $request, int|string $id): JsonResponse
    {
        $notification = Notification::query()
            ->where('user_id', $request->user()->id)
            ->find($id);

        if ($notification === null) {
            return response()->json(['message' => 'Notification not found.'], 404);
        }

        if (! $notification->read) {
            $notification->update(['read' => true]);
        }

        return response()->json(null, 204);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        Notification::query()
            ->where('user_id', $request->user()->id)
            ->where('read', false)
            ->update(['read' => true]);

        return response()->json(null, 204);
    }

    /**
     * @return array{id: int, type: string, post_id: int|null, comment_id: int|null, actor: array{id: int, name: string}|null, read: bool, created_at: string|null}
     */
    private function notificationPayload(Notification $notification): array
    {
        return [
            'id' => $notification->id,
            'type' => $notification->type,
            'post_id' => $notification->post_id !== null ? (int) $notification->post_id : null,
            'comment_id' => $notification->comment_id !== null ? (int) $notification->comment_id : null,
            'actor' => $notification->actor !== null ? [
                'id' => $notification->actor->id,
                'name' => $notification->actor->name,
            ] : null,
            'read' => (bool) $notification->read,
            'created_at' => $notification->created_at?->toJSON(),
        ];
    }
}
