<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppFollowUpTask extends Model
{
    protected $table = 'whatsapp_follow_up_tasks';

    protected $fillable = ['lead_id', 'assigned_staff_id', 'purpose', 'status', 'journey_scope'];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    public function assignedStaff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_staff_id');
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
