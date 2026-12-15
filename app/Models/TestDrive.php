<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TestDrive extends Model
{
    protected $fillable = [
        'lead_id',
        'showroom_id',
        'date',
        'time_slot',
        'booked_at',
        'attendance',
        'attended_at',
        'assigned_staff_id',
        'recorded_by',
        'notes',
        'customer_rating',
        'customer_feedback',
        'feedback_at',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'booked_at' => 'datetime',
            'attended_at' => 'datetime',
            'customer_rating' => 'integer',
            'feedback_at' => 'datetime',
        ];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    public function showroom(): BelongsTo
    {
        return $this->belongsTo(Showroom::class, 'showroom_id');
    }

    public function confirmationMessage(): BelongsTo
    {
        return $this->belongsTo(MessageLog::class, 'confirmation_message_id');
    }

    public function followUpTasks(): HasMany
    {
        return $this->hasMany(FollowUpTask::class);
    }

    public function assignedStaff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_staff_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
