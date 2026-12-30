<?php

namespace App\Models;

use App\Enums\StaffRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class WhatsAppFollowUpTask extends Model
{
    protected $table = 'whatsapp_follow_up_tasks';

    protected $attributes = ['status' => 'pending'];

    protected $fillable = ['lead_id', 'assigned_staff_id', 'purpose', 'status', 'journey_scope'];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    public function assignedStaff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_staff_id');
    }

    public function followUpTask(): HasOne
    {
        return $this->hasOne(FollowUpTask::class, 'whatsapp_follow_up_task_id');
    }

    public function scopeVisibleTo(Builder $query, User $actor): Builder
    {
        if ($actor->can('view-all-leads-reports')) {
            return $query;
        }

        if ($actor->role === StaffRole::Manager) {
            return $query->whereHas('lead.salesperson', fn (Builder $seller) => $seller->where('manager_id', $actor->id));
        }

        return $query->where('assigned_staff_id', $actor->id);
    }

    public function purposeLabel(): string
    {
        return match ($this->purpose) {
            'purchase_interest' => 'Purchase interest',
            'test_drive_response' => 'Test drive response',
            'finance_assistance' => 'Finance assistance',
            default => ucfirst(str_replace('_', ' ', $this->purpose)),
        };
    }
}
