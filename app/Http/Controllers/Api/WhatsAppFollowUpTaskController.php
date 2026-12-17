<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\WhatsAppFollowUpTask;
use App\Services\FollowUpTasks;
use App\Services\OperationsNotifications;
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
        $isFinanceRecipient = app(OperationsNotifications::class)->financeRecipient()?->id === $userId;

        return WhatsAppFollowUpTask::where('assigned_staff_id', $userId)
            ->whereHas('lead', function (Builder $lead) use ($userId, $isFinanceRecipient): void {
                $lead->whereNull('anonymized_at');
                if (! $isFinanceRecipient) {
                    $lead->where('salesperson_id', $userId);
                }
            })
            ->when(
                $isFinanceRecipient,
                fn (Builder $query) => $query->where(fn (Builder $scoped) => $scoped
                    ->where('purpose', 'finance_assistance')
                    ->orWhereHas('lead', fn (Builder $lead) => $lead->where('salesperson_id', $userId))),
            );
    }
}
