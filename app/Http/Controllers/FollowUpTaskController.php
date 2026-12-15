<?php

namespace App\Http\Controllers;

use App\Http\Requests\FollowUpTaskRequest;
use App\Models\FollowUpTask;
use App\Models\Lead;
use App\Models\User;
use App\Services\FollowUpTasks;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FollowUpTaskController extends Controller
{
    public function index(Request $request)
    {
        $admin = $request->user()->can('view-all-leads-reports');
        $filters = $request->validate([
            'status' => ['nullable', Rule::in([...FollowUpTask::STATUSES, 'open', 'overdue', 'today', 'd1', 'd2', 'escalated'])],
            'salesperson_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $today = CarbonImmutable::today('Asia/Kolkata');
        $tasks = FollowUpTask::with(['lead:id,name,anonymized_at', 'salesperson:id,name', 'manager:id,name'])
            ->whereHas('lead', fn ($query) => $query->whereNull('anonymized_at'))
            ->when(! $admin, fn ($query) => $query->where('salesperson_id', $request->user()->id))
            ->when($admin && isset($filters['salesperson_id']), fn ($query) => $query->where('salesperson_id', $filters['salesperson_id']));

        match ($filters['status'] ?? null) {
            'open' => $tasks->open(),
            'overdue' => $tasks->open()->where('due_at', '<', now('UTC')),
            'today' => $tasks->where('due_at', '>=', $today->utc())->where('due_at', '<', $today->addDay()->utc()),
            'd1' => $tasks->open()->whereNotNull('reminded_at'),
            'd2' => $tasks->open()->where('escalation_trigger', 'd2'),
            'escalated' => $tasks->open()->whereNotNull('escalated_at'),
            null => null,
            default => $tasks->where('status', $filters['status']),
        };

        $page = $tasks->orderBy('due_at')->orderBy('id')->paginate(20)->withQueryString();
        if ($request->routeIs('api.*')) {
            return response()->json([
                'data' => $page->items(),
                'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            ]);
        }

        return view('master.tasks.index', [
            'tasks' => $page,
            'salespeople' => User::whereIn('id', FollowUpTask::select('salesperson_id'))->orderBy('name')->get(['id', 'name']),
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
}
