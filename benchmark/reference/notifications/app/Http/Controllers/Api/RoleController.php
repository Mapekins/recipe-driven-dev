<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RoleController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json(['role' => $request->user()->role ?? 'user']);
    }

    public function update(Request $request, int|string $id): JsonResponse
    {
        $target = User::find($id);

        if ($target === null) {
            return response()->json(['message' => 'User not found.'], 404);
        }

        $actor = $request->user();

        if (! $actor->isAdmin() || $target->id === $actor->id) {
            return response()->json(['message' => 'You are not allowed to change this role.'], 403);
        }

        $validated = $request->validate([
            'role' => ['required', 'string', Rule::in(['user', 'moderator', 'admin'])],
        ]);

        $target->update(['role' => $validated['role']]);

        return response()->json(['id' => $target->id, 'role' => $target->role]);
    }
}
