<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\WhatsAppFollowUpTask;
use App\Services\FollowUpTasks;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WhatsAppFollowUpTaskController extends Controller
{
    public function index(Request $request)
    {
        $tasks = $this->assignedTasks($request)->where('status', 'pending')
            ->oldest('id')->paginate(20, ['id', 'lead_id', 'purpose', 'status', 'created_at']);

        return JsonResource::collection($tasks);
    }

    public function complete(Request $request, int $task, FollowUpTasks $tasks)
    {
        $tasks->completeWhatsAppTask($task, $request->user(), allowAdmin: false);

        return response()->noContent();
    }

    private function assignedTasks(Request $request): Builder
    {
        $userId = $request->user()->id;

        return WhatsAppFollowUpTask::where('assigned_staff_id', $userId)
            ->whereIn('lead_id', Lead::where('salesperson_id', $userId)->whereNull('anonymized_at')->select('id'));
    }
}
