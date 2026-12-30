<?php

namespace App\Models;

use App\Enums\StaffRole;
use App\Services\OperationsNotifications;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FollowUpTask extends Model
{
    public const STATUSES = ['pending', 'delayed', 'completed'];

    protected $fillable = [
        'lead_id', 'salesperson_id', 'manager_id', 'test_drive_id', 'subject', 'status', 'remarks',
        'due_at', 'completed_at', 'reminded_at', 'escalated_at', 'escalation_trigger', 'automation_key', 'whatsapp_follow_up_task_id',
    ];

    protected function casts(): array
    {
        return [
            'due_at' => 'datetime',
            'completed_at' => 'datetime',
            'reminded_at' => 'datetime',
            'escalated_at' => 'datetime',
        ];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function salesperson(): BelongsTo
    {
        return $this->belongsTo(User::class, 'salesperson_id');
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function isCustomerRequest(): bool
    {
        return is_string($this->automation_key) && str_starts_with($this->automation_key, 'customer_request:');
    }

    public function canRecordCustomerOutcome(User $actor): bool
    {
        return $actor->role === StaffRole::Salesperson && $actor->active && $this->salesperson_id === $actor->id;
    }

    public function scopeCustomerRequests(Builder $query): Builder
    {
        return $query->where('automation_key', 'like', 'customer_request:%');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', ['pending', 'delayed']);
    }

    public function scopeVisibleTo(Builder $query, User $actor): Builder
    {
        if ($actor->can('view-all-leads-reports')) {
            return $query;
        }

        if ($actor->role === StaffRole::Manager) {
            return $query->where(fn (Builder $scope) => $scope
                ->where(fn (Builder $regular) => $regular->whereNull('whatsapp_follow_up_task_id')
                    ->where(fn (Builder $team) => $team->where('manager_id', $actor->id)
                        ->orWhereHas('salesperson', fn (Builder $seller) => $seller->where('manager_id', $actor->id))))
                ->orWhere(fn (Builder $linked) => $linked->whereNotNull('whatsapp_follow_up_task_id')
                    ->whereHas('lead.salesperson', fn (Builder $seller) => $seller->where('manager_id', $actor->id))));
        }

        $isFinanceRecipient = app(OperationsNotifications::class)->financeRecipient()?->id === $actor->id;

        return $query->where('salesperson_id', $actor->id)->where(fn (Builder $scope) => $scope
            ->whereNull('whatsapp_follow_up_task_id')
            ->orWhereHas('lead', fn (Builder $lead) => $lead->where('salesperson_id', $actor->id))
            ->when($isFinanceRecipient, fn (Builder $finance) => $finance->orWhereHas(
                'whatsappFollowUpTask', fn (Builder $entry) => $entry->where('purpose', 'finance_assistance'),
            )));
    }

    public function whatsappFollowUpTask(): BelongsTo
    {
        return $this->belongsTo(WhatsAppFollowUpTask::class);
    }

    public function scopeWithinTaskDates(Builder $query, ?CarbonImmutable $from, ?CarbonImmutable $until): Builder
    {
        return $query->when($from || $until, fn (Builder $dated) => $dated->where(fn (Builder $dates) => $dates
            ->where(fn (Builder $scheduled) => $scheduled->whereNotNull('due_at')
                ->when($from, fn (Builder $bound) => $bound->where('due_at', '>=', $from))
                ->when($until, fn (Builder $bound) => $bound->where('due_at', '<', $until)))
            ->orWhere(fn (Builder $unscheduled) => $unscheduled->whereNull('due_at')
                ->when($from, fn (Builder $bound) => $bound->where('created_at', '>=', $from))
                ->when($until, fn (Builder $bound) => $bound->where('created_at', '<', $until)))));
    }
}
