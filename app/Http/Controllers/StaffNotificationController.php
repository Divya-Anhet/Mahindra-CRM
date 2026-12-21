<?php

namespace App\Http\Controllers;

use App\Models\StaffNotification;
use App\Services\ChatbotFlowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StaffNotificationController extends Controller
{
    public function index(Request $request, ChatbotFlowService $chatbot)
    {
        $notifications = StaffNotification::where('user_id', $request->user()->id)->latest('id')->paginate(20);

        $isSalesBackup = null;
        foreach ($notifications as $notification) {
            if ($notification->type === 'chat_sales' && $notification->getRawOriginal('callback_phone') !== null) {
                $notification->lead_id = null;
                $isSalesBackup ??= $chatbot->salesAssignee()?->id === $request->user()->id;
                if ($isSalesBackup) {
                    $notification->makeVisible('callback_phone');
                } else {
                    $notification->callback_phone = null;
                }
            } elseif ($notification->type === 'service_callback') {
                $notification->makeVisible('callback_phone');
            }
        }

        if ($request->routeIs('api.*')) {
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
