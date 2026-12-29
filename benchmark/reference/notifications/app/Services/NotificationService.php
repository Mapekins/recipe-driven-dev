<?php

namespace App\Services;

use App\Models\Comment;
use App\Models\Notification;
use App\Models\Post;
use App\Models\User;
use Illuminate\Support\Collection;

class NotificationService
{
    /**
     * Notify the post author (type "comment") and prior commenters other
     * than the post author (type "reply") about a new comment. Never notify
     * the actor about their own action; one comment gives a user at most
     * one notification.
     */
    public function notifyCommentCreated(Comment $comment): void
    {
        $post = $comment->post;

        if ($post === null) {
            return;
        }

        $actorId = $comment->user_id;

        /** @var array<int, string> $types recipient id => notification type */
        $types = [];

        if ($post->user_id !== $actorId) {
            $types[$post->user_id] = 'comment';
        }

        $priorCommenterIds = $post->comments()
            ->where('id', '!=', $comment->id)
            ->distinct()
            ->pluck('user_id');

        foreach ($priorCommenterIds as $userId) {
            $userId = (int) $userId;

            if ($userId === $actorId || isset($types[$userId])) {
                continue;
            }

            $types[$userId] = 'reply';
        }

        foreach ($types as $userId => $type) {
            Notification::create([
                'user_id' => $userId,
                'type' => $type,
                'post_id' => $post->id,
                'comment_id' => $comment->id,
                'actor_id' => $actorId,
                'read' => false,
            ]);
        }
    }

    /**
     * Remove "comment"/"reply" notifications pointing at a deleted comment.
     * "moderation" notifications stay.
     */
    public function deleteForComment(int $commentId): void
    {
        Notification::query()
            ->where('comment_id', $commentId)
            ->whereIn('type', ['comment', 'reply'])
            ->delete();
    }

    /**
     * Remove "comment"/"reply" notifications pointing at a deleted post.
     * "moderation" notifications stay.
     */
    public function deleteForPost(int $postId): void
    {
        Notification::query()
            ->where('post_id', $postId)
            ->whereIn('type', ['comment', 'reply'])
            ->delete();
    }

    /**
     * Staff (moderator/admin) deleted a post they do not own: tell only
     * the post author. comment_id is null for a deleted post.
     */
    public function notifyPostModerated(User $actor, Post $post): void
    {
        if ($actor->id === $post->user_id) {
            return;
        }

        Notification::create([
            'user_id' => $post->user_id,
            'type' => 'moderation',
            'post_id' => $post->id,
            'comment_id' => null,
            'actor_id' => $actor->id,
            'read' => false,
        ]);
    }

    /**
     * Staff deleted a comment. Staff acting as post author on their own
     * post (or as comment author) get no moderation notification; only the
     * comment author is told, and never about their own action.
     */
    public function notifyCommentModerated(User $actor, Comment $comment): void
    {
        $post = $comment->post;

        if ($comment->user_id === $actor->id) {
            return;
        }

        if ($post !== null && $post->user_id === $actor->id) {
            return;
        }

        Notification::create([
            'user_id' => $comment->user_id,
            'type' => 'moderation',
            'post_id' => $comment->post_id,
            'comment_id' => $comment->id,
            'actor_id' => $actor->id,
            'read' => false,
        ]);
    }
}
