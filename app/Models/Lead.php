<?php

namespace App\Models;

use App\Enums\LeadClassification;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Services\CustomerRecords;
use App\Support\MobileNumber;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Lead extends Model
{
    protected $attributes = ['classification' => 'E'];

    protected $fillable = [
        'classification',
        'driver_vehicle_details',
        'latitude',
        'longitude',
        'location_description',
        'exchange_follow_up',
        'purchase_interest',
        'test_drive_response',
        'finance_assistance',
        'booking_response',
        'advance_payment_received_at',
        'order_confirmed_at',
        'phone_follow_up_status',
        'name',
        'wa_number',
        'language',
        'source',
        'stand_id',
        'salesperson_id',
        'visit_id',
        'qr_code_id',
        'referrer_lead_id',
        'model_id',
        'status',
        'submission_key',
        'last_activity_at',
    ];

    protected static function booted(): void
    {
        static::created(fn (Lead $lead) => app(CustomerRecords::class)->linkLead($lead));
        static::updated(fn (Lead $lead) => app(CustomerRecords::class)->syncLeadChanges($lead));
    }

    protected function casts(): array
    {
        return [
            'status' => LeadStatus::class,
            'classification' => LeadClassification::class,
            'driver_vehicle_details' => 'array',
            'latitude' => 'float',
            'longitude' => 'float',
            'exchange_follow_up' => 'boolean',
            'purchase_interest' => 'boolean',
            'test_drive_response' => 'boolean',
            'finance_assistance' => 'boolean',
            'booking_response' => 'boolean',
            'advance_payment_received_at' => 'datetime',
            'order_confirmed_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'anonymized_at' => 'datetime',
        ];
    }

    public function visibleWhatsAppNumber(?User $viewer): ?string
    {
        $mayViewFull = config('udo.lead_number_visibility') === 'full'
            && ($viewer?->role === StaffRole::Admin
                || ($viewer?->role === StaffRole::Salesperson && $this->salesperson_id === $viewer->id));

        return $mayViewFull ? $this->wa_number : MobileNumber::mask($this->wa_number);
    }

    public function stand(): BelongsTo
    {
        return $this->belongsTo(AutoStand::class, 'stand_id');
    }

    public function customer(): HasOne
    {
        return $this->hasOne(Customer::class);
    }

    public function salesperson(): BelongsTo
    {
        return $this->belongsTo(User::class, 'salesperson_id');
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(self::class, 'referrer_lead_id');
    }

    public function referrals(): HasMany
    {
        return $this->hasMany(Referral::class, 'referrer_lead_id');
    }

    public function receivedReferral(): HasOne
    {
        return $this->hasOne(Referral::class, 'referred_lead_id');
    }

    public function scopeWithDriveBookedOn(Builder $query, CarbonImmutable $localDay): Builder
    {
        $start = $localDay->startOfDay();

        // A no-show followed by a rebooking can produce two drives for one lead.
        return $query->whereHas('testDrives', fn (Builder $drives) => $drives
            ->withBookedSlot()
            ->where('booked_at', '>=', $start->utc())
            ->where('booked_at', '<', $start->addDay()->utc()));
    }

    public function scopeWithUpcomingDrive(Builder $query, CarbonImmutable $localDay): Builder
    {
        return $query->whereIn('status', [LeadStatus::TestDriveRequested->value, LeadStatus::TestDriveScheduled->value])
            ->whereHas('testDrives', fn (Builder $drives) => $drives
                ->withBookedSlot()
                ->whereNull('attendance')
                ->where('date', '>=', $localDay->toDateString()));
    }

    public function scopeAcceptedReferrals(Builder $query, ?int $standId, ?int $salespersonId): Builder
    {
        // Scope access to the referred lead, but credit the stand of the referrer.
        return $query
            ->when($salespersonId !== null, fn (Builder $leads) => $leads->where('salesperson_id', $salespersonId))
            ->whereHas('receivedReferral', fn (Builder $referrals) => $referrals
                ->where('status', 'accepted')
                ->whereHas('referrer', fn (Builder $referrers) => $referrers
                    ->when($salespersonId !== null, fn (Builder $q) => $q->where('salesperson_id', $salespersonId))
                    ->when($standId !== null, fn (Builder $q) => $q->where('stand_id', $standId))));
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class, 'visit_id');
    }

    public function qrCode(): BelongsTo
    {
        return $this->belongsTo(QrCode::class, 'qr_code_id');
    }

    public function consents(): HasMany
    {
        return $this->hasMany(Consent::class, 'lead_id');
    }

    public function latestConsent(): HasOne
    {
        return $this->hasOne(Consent::class, 'lead_id')->latestOfMany('granted_at');
    }

    public function latestActiveJourneyRenewal(): HasOne
    {
        return $this->hasOne(Consent::class)->ofMany(['id' => 'max'], fn (Builder $consents) => $consents
            ->where('channel', 'staging_reenrollment')->whereNull('withdrawn_at'));
    }

    public function scopeWithConfirmedTestDriveInterest(Builder $query): Builder
    {
        return $query->where(fn (Builder $answers) => $answers
            ->whereHas('latestActiveJourneyRenewal', fn (Builder $renewal) => $renewal->where('whatsapp_journey_answers->test_drive_response', true))
            ->orWhere(fn (Builder $original) => $original->whereDoesntHave('latestActiveJourneyRenewal')->where('test_drive_response', true)));
    }

    public function model(): BelongsTo
    {
        return $this->belongsTo(VehicleModel::class, 'model_id');
    }

    public function followUpTasks(): HasMany
    {
        return $this->hasMany(FollowUpTask::class);
    }

    public function whatsappFollowUpTasks(): HasMany
    {
        return $this->hasMany(WhatsAppFollowUpTask::class, 'lead_id');
    }

    public function testDrives(): HasMany
    {
        return $this->hasMany(TestDrive::class, 'lead_id');
    }

    public function latestTestDrive(): HasOne
    {
        return $this->hasOne(TestDrive::class, 'lead_id')->latestOfMany('id');
    }

    public function messageLogs(): HasMany
    {
        return $this->hasMany(MessageLog::class, 'lead_id');
    }

    public function latestOutboundMessage(): HasOne
    {
        return $this->hasOne(MessageLog::class, 'lead_id')
            ->ofMany(['id' => 'max'], fn ($query) => $query->where('direction', 'out'));
    }

    public function purchase(): HasOne
    {
        return $this->hasOne(Purchase::class, 'lead_id');
    }

    public function sourceLabel(): string
    {
        return match ($this->source) {
            'manual' => 'Manual entry',
            'website' => 'Website sales enquiry',
            'whatsapp' => 'WhatsApp chatbot',
            'general_qr' => 'General QR',
            'referral' => 'Referral',
            default => 'Visit QR',
        };
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(AuditLog::class, 'record_id')
            ->where('record_type', 'leads')
            ->whereIn('action', ['lead.status', 'lead.classification'])
            ->orderBy('id');
    }
}
