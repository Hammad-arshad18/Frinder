<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\NotificationResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    /** GET /notifications — in-app list mirroring push. */
    public function index(Request $request): JsonResponse
    {
        $page = $request->user()->notifications()->latest()->paginate(30);

        return response()->json([
            'data' => NotificationResource::collection($page->items())->resolve($request),
            'meta' => [
                'unread' => $request->user()->unreadNotifications()->count(),
                'current_page' => $page->currentPage(),
                'has_more' => $page->hasMorePages(),
            ],
        ]);
    }

    public function readAll(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->json(['unread' => 0]);
    }

    public function read(Request $request, string $id): JsonResponse
    {
        $request->user()->notifications()->whereKey($id)->update(['read_at' => now()]);

        return response()->json(['unread' => $request->user()->unreadNotifications()->count()]);
    }
}
