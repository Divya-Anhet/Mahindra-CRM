<?php

namespace App\Http\Controllers;

use App\Enums\LeadClassification;
use App\Enums\StaffRole;
use App\Http\Requests\FollowUpTaskRequest;
use App\Models\FollowUpTask;
use App\Models\Lead;
use App\Models\User;
use App\Models\WhatsAppFollowUpTask;
use App\Services\FollowUpTasks;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FollowUpTaskController extends Controller
{
    public function index(Request $request, FollowUpTasks $followUps)
    {
        $user = $request->user();
        $isAdmin = $user->can('view-all-leads-reports');
        $isManager = $user->role === StaffRole::Manager;
        $teamIds = $isManager ? $user->teamMembers()->pluck('id')->all() : null;
        $filters = $request->validate([
            'status' => ['nullable', Rule::in([...FollowUpTask::STATUSES, 'open', 'overdue', 'today', 'd1', 'd2', 'escalated'])],
            'salesperson_id' => ['nullable', 'integer', 'min:1'],
            'stand_id' => ['nullable', 'integer', 'min:1'],
            'classification' => ['nullable', Rule::enum(LeadClassification::class)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), 'after_or_equal:from')],
        ]);
        $today = CarbonImmutable::today('Asia/Kolkata');
        $from = isset($filters['from']) ? CarbonImmutable::parse($filters['from'], 'Asia/Kolkata')->startOfDay()->utc() : null;
        $until = isset($filters['to']) ? CarbonImmutable::parse($filters['to'], 'Asia/Kolkata')->addDay()->startOfDay()->utc() : null;
        $leadScope = fn ($query) => $query->whereNull('anonymized_at')
            ->when(isset($filters['stand_id']), fn ($leads) => $leads->where('stand_id', $filters['stand_id']))
            ->when(isset($filters['classification']), fn ($leads) => $leads->where('classification', $filters['classification']));
        $tasks = FollowUpTask::with([
            'lead:id,name,anonymized_at,salesperson_id', 'lead.salesperson:id,manager_id',
            'salesperson:id,name,manager_id', 'manager:id,name',
        ])
            ->whereHas('lead', $leadScope)
            ->withinTaskDates($from, $until)
            ->visibleTo($user)
            ->when(($isAdmin || $isManager) && isset($filters['salesperson_id']), fn ($query) => $query->where('salesperson_id', $filters['salesperson_id']));

        match ($filters['status'] ?? null) {
            'open' => $tasks->open(),
            'overdue' => $tasks->open()->where('due_at', '<', now('UTC')),
            'today' => $tasks->where('due_at', '>=', $today->utc())->where('due_at', '<', $today->addDay()->utc()),
            'd1' => $tasks->open()->whereNotNull('reminded_at'),
            'd2' => $tasks->open()->where('escalation_trigger', 'd2'),
            'escalated' => $tasks->whereNotNull('escalated_at'),
            null => null,
            default => $tasks->where('status', $filters['status']),
        };

        $page = (clone $tasks)->orderBy('due_at')->orderBy('id')->paginate(20)->withQueryString();
        $recipients = $followUps->escalationRecipients($page->getCollection());
        if ($request->routeIs('api.*')) {
            $items = $page->getCollection()->map(function (FollowUpTask $task) use ($recipients): array {
                $task->lead->makeHidden(['salesperson_id', 'salesperson']);
                $task->salesperson->makeHidden('manager_id');

                return [
                    ...$task->toArray(),
                    'can_escalate' => isset($recipients[$task->id]),
                    'requires_outcome' => $task->isCustomerRequest(),
                ];
            });

            return response()->json([
                'data' => $items,
                'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            ]);
        }

        $whatsappQuery = WhatsAppFollowUpTask::with(['lead:id,name,anonymized_at', 'assignedStaff:id,name'])
            ->whereDoesntHave('followUpTask')
            ->whereHas('lead', $leadScope)
            ->when($from, fn ($query) => $query->where('created_at', '>=', $from))
            ->when($until, fn ($query) => $query->where('created_at', '<', $until))
            ->when(! $isAdmin && ! $isManager, fn ($query) => $query->where('assigned_staff_id', $user->id))
            ->when($isManager, fn ($query) => $query->whereIn('assigned_staff_id', $teamIds ?: [-1]))
            ->when(($isAdmin || $isManager) && isset($filters['salesperson_id']), fn ($query) => $query->where('assigned_staff_id', $filters['salesperson_id']));

        match ($filters['status'] ?? null) {
            'open', 'pending' => $whatsappQuery->where('status', 'pending'),
            'completed' => $whatsappQuery->where('status', 'completed'),
            null => null,
            default => $whatsappQuery->whereRaw('1 = 0'),
        };

        $whatsappStatusTotals = (clone $whatsappQuery)->toBase()->select('status')->selectRaw('COUNT(*) AS total')
            ->groupBy('status')->pluck('total', 'status');
        $statusTotals = (clone $tasks)->toBase()->select('status')->selectRaw('COUNT(*) AS total')
            ->groupBy('status')->pluck('total', 'status');

        $whatsappTasks = $whatsappQuery
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->paginate(20, ['*'], 'wa_page')
            ->withQueryString();

        $salespeopleQuery = $isManager
            ? User::where('manager_id', $user->id)
            : User::whereIn('id', FollowUpTask::select('salesperson_id')
                ->pluck('salesperson_id')
                ->merge(WhatsAppFollowUpTask::whereNotNull('assigned_staff_id')->pluck('assigned_staff_id'))
                ->unique()
                ->all());

        return view('master.tasks.index', [
            'tasks' => $page,
            'leadAndDateFilters' => array_intersect_key($filters, array_flip(['stand_id', 'classification', 'from', 'to'])),
            'whatsappTasks' => $whatsappTasks,
            'escalationRecipients' => $recipients,
            'taskSummary' => [
                'pending' => (int) $statusTotals->get('pending', 0) + (int) $whatsappStatusTotals->get('pending', 0),
                'delayed' => (int) $statusTotals->get('delayed', 0),
                'completed' => (int) $statusTotals->get('completed', 0) + (int) $whatsappStatusTotals->get('completed', 0),
                'escalated' => (clone $tasks)->whereNotNull('escalated_at')->count(),
            ],
            'salespeople' => $salespeopleQuery->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(FollowUpTaskRequest $request, Lead $lead, FollowUpTasks $tasks)
    {
        $created = $tasks->assign($lead, $request->user(), $request->validated());

        return $request->routeIs('api.*')
            ? response()->json(['data' => $created], 201)
            : redirect()->route('admin.tasks.index')->with('success', 'Follow-up task assigned.');
    }

    public function update(FollowUpTaskRequest $request, FollowUpTask $task, FollowUpTasks $tasks)
    {
        $updated = $tasks->update($task, $request->user(), $request->validated());

        return $request->routeIs('api.*')
            ? response()->json(['data' => $updated])
            : back()->with('success', 'Follow-up task updated.');
    }

    public function completeWhatsApp(Request $request, int $task, FollowUpTasks $tasks)
    {
        $tasks->completeWhatsAppTask($task, $request->user(), allowAdmin: true);

        return back()->with('success', 'WhatsApp follow-up marked completed.');
    }
}
