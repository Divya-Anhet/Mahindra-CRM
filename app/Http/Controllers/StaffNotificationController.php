<?php

namespace App\Http\Controllers;

use App\Models\StaffNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StaffNotificationController extends Controller
{
    public function index(Request $request)
    {
        $notifications = StaffNotification::where('user_id', $request->user()->id)->latest('id')->paginate(20);

        if ($request->routeIs('api.*')) {
            foreach ($notifications as $notification) {
                if ($notification->type === 'service_callback') {
                    $notification->makeVisible('callback_phone');
                }
            }

            return JsonResource::collection($notifications);
        }

        return view('master.notifications.index', ['notifications' => $notifications]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        return response()->json(['data' => [
            'unread_count' => StaffNotification::where('user_id', $request->user()->id)->whereNull('read_at')->count(),
        ]]);
    }

    public function read(Request $request, int $notification)
    {
        $entry = StaffNotification::where('user_id', $request->user()->id)->findOrFail($notification);
        StaffNotification::whereKey($entry->id)->whereNull('read_at')->update(['read_at' => now('UTC')]);

        return $request->routeIs('api.*') ? response()->noContent() : redirect()->route('notifications.index');
    }
}
