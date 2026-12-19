<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TestDrive extends Model
{
    private ?array $preloadedFeedback = null;

    private bool $hasPreloadedFeedbackState = false;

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
            'feedback_rating' => 'integer',
            'customer_rating' => 'integer',
            'feedback_at' => 'datetime',
        ];
    }

    public function hasRecordedFeedback(): bool
    {
        return $this->feedback_rating !== null
            || filled($this->feedback_text)
            || $this->customer_rating !== null
            || filled($this->customer_feedback)
            || $this->feedback_at !== null;
    }

    public function scopeWithFeedback(Builder $query): Builder
    {
        return $query->where(function (Builder $feedback): void {
            $feedback->whereNotNull('feedback_rating')
                ->orWhereNotNull('feedback_text')
                ->orWhereNotNull('customer_rating')
                ->orWhereNotNull('customer_feedback')
                ->orWhereNotNull('feedback_at');
        });
    }

    public function scopeScheduled(Builder $query): Builder
    {
        return $query->whereNotNull('date')->whereNotNull('showroom_id')->whereNull('attendance');
    }

    public function scopeWithBookedSlot(Builder $query): Builder
    {
        return $query->whereNotNull('showroom_id')->whereNotNull('date')->where('time_slot', '<>', '');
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

    protected static function booted(): void
    {
        static::saved(function (self $drive): void {
            $drive->clearPreloadedFeedback();
        });
    }

    public function refresh(): static
    {
        $this->clearPreloadedFeedback();

        return parent::refresh();
    }

    public function clearPreloadedFeedback(): void
    {
        $this->preloadedFeedback = null;
        $this->hasPreloadedFeedbackState = false;
    }

    public function setPreloadedFeedback(?array $resolved): void
    {
        $this->preloadedFeedback = $resolved;
        $this->hasPreloadedFeedbackState = true;
    }

    public function hasPreloadedFeedback(): bool
    {
        return $this->hasPreloadedFeedbackState;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function preloadedFeedback(): ?array
    {
        return $this->preloadedFeedback;
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
