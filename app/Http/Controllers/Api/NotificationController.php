<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

class NotificationController extends Controller
{
    // GET /api/v1/notifications?filter=all|unread&per_page=20
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'filter' => 'nullable|in:all,unread',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);

        $user = $request->user();
        $query = ($data['filter'] ?? 'all') === 'unread'
            ? $user->unreadNotifications()
            : $user->notifications();

        $page = $query->paginate($data['per_page'] ?? 20);
        $page->through(fn (DatabaseNotification $n) => $this->format($n));

        return response()->json($page);
    }

    // GET /api/v1/notifications/unread-count
    public function unreadCount(Request $request): JsonResponse
    {
        return response()->json([
            'count' => $request->user()->unreadNotifications()->count(),
        ]);
    }

    // PATCH /api/v1/notifications/{id}/read
    public function markAsRead(Request $request, string $id): JsonResponse
    {
        $notification = $request->user()->notifications()->where('id', $id)->first();

        if (! $notification) {
            return response()->json(['message' => 'Notification introuvable.'], 404);
        }

        $notification->markAsRead();

        return response()->json($this->format($notification->fresh()));
    }

    // POST /api/v1/notifications/read-all
    public function markAllAsRead(Request $request): JsonResponse
    {
        $count = $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->json(['updated' => $count]);
    }

    private function format(DatabaseNotification $n): array
    {
        return [
            'id' => $n->id,
            'kind' => $n->data['kind'] ?? null,
            'values' => $n->data['values'] ?? [],
            'read_at' => $n->read_at,
            'created_at' => $n->created_at,
        ];
    }
}