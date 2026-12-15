<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\WhatsAppFollowUpTask;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;

class WhatsAppFollowUpTaskController extends Controller
{
    public function index(Request $request)
    {
        $tasks = $this->assignedTasks($request)->where('status', 'pending')
            ->oldest('id')->paginate(20, ['id', 'lead_id', 'purpose', 'status', 'created_at']);

        return JsonResource::collection($tasks);
    }

    public function complete(Request $request, int $task)
    {
        DB::transaction(function () use ($request, $task): void {
            $entry = $this->assignedTasks($request)->lockForUpdate()->findOrFail($task);
            if ($entry->status === 'completed') {
                return;
            }

            $entry->update(['status' => 'completed']);
            AuditLog::record($request->user(), $entry, ['status' => 'pending'], ['status' => 'completed'], action: 'follow_up.completed');
        }, 3);

        return response()->noContent();
    }

    private function assignedTasks(Request $request): Builder
    {
        $userId = $request->user()->id;

        return WhatsAppFollowUpTask::where('assigned_staff_id', $userId)
            ->whereIn('lead_id', Lead::where('salesperson_id', $userId)->whereNull('anonymized_at')->select('id'));
    }
}
