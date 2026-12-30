<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Consent;
use App\Models\MessageLog;
use App\Models\StaffNotification;
use App\Models\TestDrive;
use App\Support\DisplayTime;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class TestDriveFeedback
{
    /**
     * Evaluate low-rating alert eligibility using one unified precedence across both WhatsApp journeys:
     * prefer the inclusive client-change key (`low_rating_threshold`, <=) when configured, falling back
     * to the legacy strict-below key (`whatsapp_feedback_alert_below`, <). Returns false when unconfigured.
     */
    public function isLowRating(?int $rating, bool $preferStrictBelow = true): bool
    {
        if ($rating === null || $rating < 1 || $rating > 5) {
            return false;
        }

        $maxLow = filter_var(config('udo.low_rating_threshold'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 5],
        ]);
        if ($maxLow !== false) {
            return $rating <= $maxLow;
        }

        $below = filter_var(config('udo.whatsapp_feedback_alert_below'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 5],
        ]);

        return $below !== false && $rating < $below;
    }

    public function isNegative(?string $feedback): bool
    {
        if (! filled($feedback)) {
            return false;
        }
        if (preg_match('/\Anegative feedback\b/iu', ltrim($feedback)) === 1) {
            return true;
        }
        foreach (config('udo.negative_feedback_terms', []) as $term) {
            if (filled($term) && mb_stripos($feedback, $term) !== false) {
                return true;
            }
        }

        return false;
    }

    private const WORKFLOW_BOUNDARY_TEMPLATES = [
        TemplateRegistry::FIRST_CONTACT,
        TemplateRegistry::BOOKING_REFERRAL,
        'vehicle_menu',
        TemplateRegistry::CATALOG,
        TemplateRegistry::PURCHASE_INTEREST,
        'purchase_interest_question',
        'purchase_interest_thanks',
        TemplateRegistry::TEST_DRIVE_QUESTION,
        TemplateRegistry::TEST_DRIVE_SLOT_CHOICE,
        TemplateRegistry::TEST_DRIVE_CONFIRMATION,
        TemplateRegistry::FINANCE_ASSISTANCE,
        'finance_question',
        'vehicle_booking_question',
        TemplateRegistry::DECLINE_THANKS,
        TemplateRegistry::PURCHASE_UPDATE,
        'vehicle_purchased',
        'advance_payment_received',
        'order_confirmed',
    ];

    /**
     * Summarize resolved test-drive feedback for the Overview dashboard.
     *
     * @return array{count: int, average: ?float, recent: Collection<int, array<string, mixed>>}
     */
    public function dashboardRatings(Builder $driveBase, ?CarbonImmutable $rangeStartUtc, ?CarbonImmutable $rangeEndUtc = null): array
    {
        $drives = (clone $driveBase)
            ->withFeedback()
            ->with('lead:id,name')
            ->orderByDesc('id')
            ->get();

        $resolved = $this->forDrives($drives);

        $filtered = collect($resolved)->filter(function (array $entry) use ($rangeStartUtc, $rangeEndUtc): bool {
            if ($rangeStartUtc === null && $rangeEndUtc === null) {
                return true;
            }
            if (! $entry['timestamp_known'] || $entry['feedback_at'] === null) {
                return false;
            }
            if ($rangeStartUtc !== null && $entry['feedback_at']->lt($rangeStartUtc)) {
                return false;
            }
            if ($rangeEndUtc !== null && $entry['feedback_at']->gte($rangeEndUtc)) {
                return false;
            }

            return true;
        })->sort(function (array $left, array $right): int {
            $leftTs = $left['feedback_at']?->timestamp ?? -1;
            $rightTs = $right['feedback_at']?->timestamp ?? -1;

            if ($leftTs !== $rightTs) {
                return $rightTs <=> $leftTs;
            }

            return $right['drive']->id <=> $left['drive']->id;
        })->values();

        $numericRatings = $filtered->pluck('rating')->filter(fn ($rating): bool => $rating !== null);
        $count = $numericRatings->count();

        return [
            'count' => $count,
            'average' => $count > 0 ? (float) $numericRatings->avg() : null,
            'recent' => $filtered->take(5)->values(),
        ];
    }

    /**
     * Preload resolved feedback onto a collection of test drives to prevent N+1 resource queries.
     *
     * @param  Collection<int, TestDrive>  $drives
     * @return array<int, array<string, mixed>>
     */
    public function preloadForDrives(Collection $drives): array
    {
        $validDrives = $drives->filter(fn ($drive): bool => $drive instanceof TestDrive)->values();
        if ($validDrives->isEmpty()) {
            return [];
        }

        $resolved = $this->forDrives($validDrives);
        foreach ($validDrives as $drive) {
            $drive->setPreloadedFeedback($resolved[$drive->id] ?? null);
        }

        return $resolved;
    }

    /**
     * Resolve authoritative feedback for a single test drive.
     *
     * @return array<string, mixed>|null
     */
    public function forDrive(TestDrive $drive): ?array
    {
        if ($drive->hasPreloadedFeedback()) {
            return $drive->preloadedFeedback();
        }

        $resolved = $this->forDrives(collect([$drive]))[$drive->id] ?? null;
        $drive->setPreloadedFeedback($resolved);

        return $resolved;
    }

    /**
     * Resolve authoritative feedback for a collection of test drives in batched queries.
     *
     * @param  Collection<int, TestDrive>  $drives
     * @return array<int, array<string, mixed>>
     */
    public function forDrives(Collection $drives): array
    {
        $withFeedback = $drives->filter(fn (TestDrive $drive): bool => $drive->hasRecordedFeedback())->values();
        if ($withFeedback->isEmpty()) {
            return [];
        }

        $evidenceTargets = $withFeedback->filter(function (TestDrive $drive): bool {
            $hasDoc = $drive->feedback_rating !== null || $this->normalizeText($drive->feedback_text) !== null;
            $hasClient = $drive->customer_rating !== null || $this->normalizeText($drive->customer_feedback) !== null;

            return $drive->feedback_at === null || ($hasDoc && $hasClient);
        })->values();

        $auditsByDrive = collect();
        $notificationsByLead = collect();
        $logsByLead = collect();
        $consentsByLead = collect();

        if ($evidenceTargets->isNotEmpty()) {
            $driveIds = $evidenceTargets->pluck('id')->all();
            $leadIds = $evidenceTargets->pluck('lead_id')->unique()->values()->all();

            $auditsByDrive = AuditLog::query()
                ->where('record_type', 'test_drives')
                ->whereIn('record_id', $driveIds)
                ->whereIn('action', ['test_drive.feedback', 'test_drive.customer_feedback'])
                ->orderBy('id')
                ->get(['id', 'action', 'record_id', 'after_json', 'created_at'])
                ->groupBy('record_id');

            $notificationsByLead = StaffNotification::query()
                ->whereIn('lead_id', $leadIds)
                ->whereIn('type', ['low_test_drive_rating', 'test_drive_feedback_alert'])
                ->orderBy('id')
                ->get(['id', 'lead_id', 'test_drive_id', 'type', 'event_key', 'created_at'])
                ->groupBy('lead_id');

            $logsByLead = MessageLog::query()
                ->whereIn('lead_id', $leadIds)
                ->where(function (Builder $query): void {
                    $query->where(function (Builder $outbound): void {
                        $outbound->where('direction', 'out')
                            ->whereIn('status', ['sent', 'delivered', 'read']);
                    })->orWhere(function (Builder $inbound): void {
                        $inbound->where('direction', 'in')
                            ->whereIn('message_type', ['text', 'interactive', 'button']);
                    });
                })
                ->orderBy('id')
                ->get(['id', 'lead_id', 'direction', 'message_type', 'provider_id', 'status', 'transition_key', 'payload_redacted', 'sent_at', 'provider_delivered_at'])
                ->groupBy('lead_id');

            $consentsByLead = Consent::query()
                ->whereIn('lead_id', $leadIds)
                ->orderBy('id')
                ->get(['id', 'lead_id', 'channel', 'granted_at', 'withdrawn_at'])
                ->groupBy('lead_id');
        }

        $resolved = [];
        foreach ($withFeedback as $drive) {
            $entry = $this->resolveSingle(
                $drive,
                $auditsByDrive->get($drive->id, collect()),
                $notificationsByLead->get($drive->lead_id, collect()),
                $logsByLead->get($drive->lead_id, collect()),
                $consentsByLead->get($drive->lead_id, collect()),
            );

            if ($entry !== null) {
                $resolved[$drive->id] = $entry;
            }
        }

        return $resolved;
    }

    /**
     * @param  Collection<int, AuditLog>  $driveAudits
     * @param  Collection<int, StaffNotification>  $leadNotifications
     * @param  Collection<int, MessageLog>  $leadLogs
     * @param  Collection<int, Consent>  $leadConsents
     * @return array<string, mixed>|null
     */
    private function resolveSingle(
        TestDrive $drive,
        Collection $driveAudits,
        Collection $leadNotifications,
        Collection $leadLogs,
        Collection $leadConsents,
    ): ?array {
        $docRating = $drive->feedback_rating !== null ? (int) $drive->feedback_rating : null;
        $docText = $this->normalizeText($drive->feedback_text);
        $clientRating = $drive->customer_rating !== null ? (int) $drive->customer_rating : null;
        $clientText = $this->normalizeText($drive->customer_feedback);

        $hasDoc = $docRating !== null || $docText !== null;
        $hasClient = $clientRating !== null || $clientText !== null;

        if (! $hasDoc && ! $hasClient) {
            return null;
        }

        if ($hasDoc && ! $hasClient) {
            $timestamp = $this->resolveTimestamp(
                $drive,
                'documented',
                false,
                $driveAudits,
                $leadNotifications,
                $leadLogs,
                $leadConsents,
            );

            return $this->entry($drive, $docRating, $docText, $timestamp, 'documented', false);
        }

        if ($hasClient && ! $hasDoc) {
            $timestamp = $this->resolveTimestamp(
                $drive,
                'client',
                false,
                $driveAudits,
                $leadNotifications,
                $leadLogs,
                $leadConsents,
            );

            return $this->entry($drive, $clientRating, $clientText, $timestamp, 'client', false);
        }

        $ratingsConflict = $docRating !== null && $clientRating !== null && $docRating !== $clientRating;
        $commentsConflict = $docText !== null && $clientText !== null && $docText !== $clientText;
        $hasConflict = $ratingsConflict || $commentsConflict;

        $source = $this->resolveAuthoritativeSource($drive, $driveAudits, $leadNotifications, $leadLogs, $leadConsents);

        if ($source === 'client') {
            $rating = $hasConflict ? $clientRating : ($clientRating ?? $docRating);
            $comment = $hasConflict ? $clientText : ($clientText ?? $docText);
        } else {
            $rating = $hasConflict ? $docRating : ($docRating ?? $clientRating);
            $comment = $hasConflict ? $docText : ($docText ?? $clientText);
        }

        $timestamp = $this->resolveTimestamp(
            $drive,
            $source,
            $hasConflict,
            $driveAudits,
            $leadNotifications,
            $leadLogs,
            $leadConsents,
        );

        return $this->entry($drive, $rating, $comment, $timestamp, $source, $hasConflict);
    }

    /**
     * @param  Collection<int, AuditLog>  $driveAudits
     * @param  Collection<int, StaffNotification>  $leadNotifications
     * @param  Collection<int, MessageLog>  $leadLogs
     * @param  Collection<int, Consent>  $leadConsents
     */
    private function resolveAuthoritativeSource(
        TestDrive $drive,
        Collection $driveAudits,
        Collection $leadNotifications,
        Collection $leadLogs,
        Collection $leadConsents,
    ): string {
        $docEvent = $this->sourceEvidence($drive, 'documented', $driveAudits, $leadNotifications, $leadLogs, $leadConsents);
        $clientEvent = $this->sourceEvidence($drive, 'client', $driveAudits, $leadNotifications, $leadLogs, $leadConsents);

        if ($docEvent['submitted_at'] !== null && $clientEvent['submitted_at'] !== null) {
            return $clientEvent['submitted_at']->lt($docEvent['submitted_at']) ? 'client' : 'documented';
        }

        $docAudit = $driveAudits->firstWhere('action', 'test_drive.feedback');
        $clientAudit = $driveAudits->firstWhere('action', 'test_drive.customer_feedback');

        if ($docAudit !== null && $clientAudit !== null) {
            return $clientAudit->created_at->lt($docAudit->created_at) ? 'client' : 'documented';
        }

        if ($docEvent['submitted_at'] !== null) {
            return 'documented';
        }
        if ($clientEvent['submitted_at'] !== null) {
            return 'client';
        }

        if ($docAudit !== null && $clientEvent['prompt_at'] === null) {
            return 'documented';
        }
        if ($clientAudit !== null && $docEvent['prompt_at'] === null) {
            return 'client';
        }

        if ($docEvent['recorded_at'] !== null && $clientEvent['recorded_at'] === null) {
            return 'documented';
        }
        if ($clientEvent['recorded_at'] !== null && $docEvent['recorded_at'] === null) {
            return 'client';
        }

        if ($docEvent['prompt_at'] !== null && $clientEvent['prompt_at'] === null) {
            return 'documented';
        }
        if ($clientEvent['prompt_at'] !== null && $docEvent['prompt_at'] === null) {
            return 'client';
        }
        if ($docEvent['prompt_at'] !== null && $clientEvent['prompt_at'] !== null) {
            return $clientEvent['prompt_at']->lt($docEvent['prompt_at']) ? 'client' : 'documented';
        }

        if (! config('udo.whatsapp_documented_journey') && config('udo.client_whatsapp_journey')) {
            return 'client';
        }

        return 'documented';
    }

    /**
     * Timestamp hierarchy:
     *   1. Stored `test_drives.feedback_at` (unless an earlier authoritative conflict submission time exists)
     *   2. Explicit submission timestamp from `audit_logs.after_json['feedback_at']`
     *   3. Reliably correlated inbound `message_logs.sent_at`
     *   Processing-only times (`audit_logs.created_at`, `staff_notifications.created_at`) are kept in `recorded_at`
     *   with `timestamp_known = false`.
     *
     * @param  Collection<int, AuditLog>  $driveAudits
     * @param  Collection<int, StaffNotification>  $leadNotifications
     * @param  Collection<int, MessageLog>  $leadLogs
     * @param  Collection<int, Consent>  $leadConsents
     * @return array{timestamp: ?CarbonImmutable, source: string, recorded_at: ?CarbonImmutable, recorded_source: ?string}
     */
    private function resolveTimestamp(
        TestDrive $drive,
        string $source,
        bool $hasConflict,
        Collection $driveAudits,
        Collection $leadNotifications,
        Collection $leadLogs,
        Collection $leadConsents,
    ): array {
        $primary = $this->sourceEvidence($drive, $source, $driveAudits, $leadNotifications, $leadLogs, $leadConsents);

        if ($drive->feedback_at !== null) {
            $recordedAt = $this->toImmutableUtc($drive->feedback_at);

            if ($hasConflict && $source === 'documented') {
                $clientAudit = $driveAudits->firstWhere('action', 'test_drive.customer_feedback');
                $docAudit = $driveAudits->firstWhere('action', 'test_drive.feedback');
                if ($docAudit === null && $clientAudit !== null && $primary['submitted_at'] !== null
                    && $primary['submitted_at']->lt($recordedAt)) {
                    return [
                        'timestamp' => $primary['submitted_at'],
                        'source' => $primary['submitted_source'],
                        'recorded_at' => $primary['recorded_at'],
                        'recorded_source' => $primary['recorded_source'],
                    ];
                }
            }

            return [
                'timestamp' => $recordedAt,
                'source' => 'feedback_at',
                'recorded_at' => $primary['recorded_at'],
                'recorded_source' => $primary['recorded_source'],
            ];
        }

        if ($primary['submitted_at'] !== null) {
            return [
                'timestamp' => $primary['submitted_at'],
                'source' => $primary['submitted_source'],
                'recorded_at' => $primary['recorded_at'],
                'recorded_source' => $primary['recorded_source'],
            ];
        }

        $fallbackProcessingAt = $primary['recorded_at'];
        $fallbackProcessingSource = $primary['recorded_source'];

        if (! $hasConflict) {
            $secondary = $this->sourceEvidence(
                $drive,
                $source === 'documented' ? 'client' : 'documented',
                $driveAudits,
                $leadNotifications,
                $leadLogs,
                $leadConsents,
            );
            if ($secondary['submitted_at'] !== null) {
                return [
                    'timestamp' => $secondary['submitted_at'],
                    'source' => $secondary['submitted_source'],
                    'recorded_at' => $fallbackProcessingAt ?? $secondary['recorded_at'],
                    'recorded_source' => $fallbackProcessingSource ?? $secondary['recorded_source'],
                ];
            }
            $fallbackProcessingAt ??= $secondary['recorded_at'];
            $fallbackProcessingSource ??= $secondary['recorded_source'];
        }

        return [
            'timestamp' => null,
            'source' => 'unknown',
            'recorded_at' => $fallbackProcessingAt,
            'recorded_source' => $fallbackProcessingSource,
        ];
    }

    /**
     * @param  Collection<int, AuditLog>  $driveAudits
     * @param  Collection<int, StaffNotification>  $leadNotifications
     * @param  Collection<int, MessageLog>  $leadLogs
     * @param  Collection<int, Consent>  $leadConsents
     * @return array{
     *     submitted_at: ?CarbonImmutable,
     *     submitted_source: string,
     *     recorded_at: ?CarbonImmutable,
     *     recorded_source: ?string,
     *     prompt_at: ?CarbonImmutable
     * }
     */
    private function sourceEvidence(
        TestDrive $drive,
        string $source,
        Collection $driveAudits,
        Collection $leadNotifications,
        Collection $leadLogs,
        Collection $leadConsents,
    ): array {
        $auditAction = $source === 'documented' ? 'test_drive.feedback' : 'test_drive.customer_feedback';
        $audit = $driveAudits->firstWhere('action', $auditAction);

        $notification = $leadNotifications->first(function (StaffNotification $item) use ($drive, $source): bool {
            if ($source === 'documented') {
                return $item->type === 'low_test_drive_rating'
                    && ($item->test_drive_id === $drive->id || $item->event_key === "low_test_drive_rating:{$drive->id}");
            }

            return $item->type === 'test_drive_feedback_alert'
                && ($item->test_drive_id === $drive->id || $item->event_key === "test_drive_feedback_alert:drive:{$drive->id}");
        });

        $recordedAt = $audit?->created_at !== null
            ? $this->toImmutableUtc($audit->created_at)
            : ($notification?->created_at !== null ? $this->toImmutableUtc($notification->created_at) : null);
        $recordedSource = $audit?->created_at !== null
            ? 'audit_log'
            : ($notification?->created_at !== null ? 'staff_notification' : null);

        $prompts = $leadLogs->filter(fn (MessageLog $log): bool => $this->isPromptForDrive($log, $drive->id, $source))->values();
        $activePrompt = $prompts->last();
        $promptAt = $activePrompt !== null ? $this->messageTimestamp($activePrompt) : null;

        $auditSubmittedAt = $this->parseAuditSubmissionTimestamp($audit);
        if ($auditSubmittedAt !== null) {
            return [
                'submitted_at' => $auditSubmittedAt,
                'submitted_source' => 'audit_payload',
                'recorded_at' => $recordedAt,
                'recorded_source' => $recordedSource,
                'prompt_at' => $promptAt,
            ];
        }

        $replyAt = null;
        if ($prompts->isNotEmpty()) {
            foreach ($prompts->reverse() as $prompt) {
                $matchedAt = $this->recoverInboundReplyTimestamp($leadLogs, $leadConsents, $prompt, $drive->id);
                if ($matchedAt !== null) {
                    $replyAt = $matchedAt;
                    $promptAt = $this->messageTimestamp($prompt);
                    break;
                }
            }
        }

        if ($replyAt !== null) {
            return [
                'submitted_at' => $replyAt,
                'submitted_source' => 'message_log',
                'recorded_at' => $recordedAt,
                'recorded_source' => $recordedSource,
                'prompt_at' => $promptAt,
            ];
        }

        return [
            'submitted_at' => null,
            'submitted_source' => 'unknown',
            'recorded_at' => $recordedAt,
            'recorded_source' => $recordedSource,
            'prompt_at' => $promptAt,
        ];
    }

    private function parseAuditSubmissionTimestamp(?AuditLog $audit): ?CarbonImmutable
    {
        $raw = data_get($audit?->after_json, 'feedback_at');
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($raw)->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    private function isPromptForDrive(MessageLog $log, int $driveId, string $source): bool
    {
        if ($log->direction !== 'out') {
            return false;
        }
        $sentOrDelivered = $log->sent_at !== null
            || $log->provider_delivered_at !== null
            || in_array($log->status, ['sent', 'delivered', 'read'], true);
        if (! $sentOrDelivered) {
            return false;
        }

        $logical = data_get($log->payload_redacted, 'logical_template');
        if ($source === 'documented') {
            return $logical === TemplateRegistry::TEST_DRIVE_FEEDBACK
                && (int) data_get($log->payload_redacted, 'feedback_drive_id') === $driveId;
        }

        if ($logical !== 'test_drive_feedback_question') {
            return false;
        }

        return (int) data_get($log->payload_redacted, 'feedback_drive_id') === $driveId
            || $log->transition_key === 'drive:'.$driveId;
    }

    /**
     * Recover a historical customer submission timestamp only from explicitly correlated inbound replies
     * within the prompt's consent interval and workflow boundaries.
     *
     * @param  Collection<int, MessageLog>  $leadLogs
     * @param  Collection<int, Consent>  $leadConsents
     */
    private function recoverInboundReplyTimestamp(
        Collection $leadLogs,
        Collection $leadConsents,
        MessageLog $prompt,
        int $driveId,
    ): ?CarbonImmutable {
        $promptAt = $this->messageTimestamp($prompt);
        if ($promptAt === null) {
            return null;
        }

        [$consentStart, $consentEnd] = $this->consentIntervalForPrompt($leadConsents, $prompt, $promptAt);

        $ignoredProviderHashes = $this->nonFeedbackInboundHashes($leadLogs, $prompt->id);

        $nextBoundary = $leadLogs->first(function (MessageLog $log) use ($prompt, $driveId): bool {
            if ($log->id <= $prompt->id) {
                return false;
            }

            if ($log->direction === 'in') {
                return in_array($log->message_type, ['interactive', 'button'], true)
                    || data_get($log->payload_redacted, 'keyword') === 'opt_out';
            }

            if ($log->direction !== 'out') {
                return false;
            }

            $logical = data_get($log->payload_redacted, 'logical_template');
            if ($logical === TemplateRegistry::TEST_DRIVE_FEEDBACK) {
                return (int) data_get($log->payload_redacted, 'feedback_drive_id') !== $driveId;
            }
            if ($logical === 'test_drive_feedback_question') {
                $targetId = (int) data_get($log->payload_redacted, 'feedback_drive_id');

                return $targetId !== 0 ? $targetId !== $driveId : $log->transition_key !== 'drive:'.$driveId;
            }

            return in_array($log->message_type, ['session_list', 'campaign_session', 'campaign_template'], true)
                || in_array($logical, self::WORKFLOW_BOUNDARY_TEMPLATES, true);
        });

        $candidates = $leadLogs->filter(function (MessageLog $log) use (
            $prompt,
            $driveId,
            $promptAt,
            $consentStart,
            $consentEnd,
            $nextBoundary,
            $ignoredProviderHashes,
        ): bool {
            if ($log->id <= $prompt->id) {
                return false;
            }
            if ($nextBoundary !== null && $log->id >= $nextBoundary->id) {
                return false;
            }
            if ($log->direction !== 'in' || $log->message_type !== 'text' || $log->sent_at === null) {
                return false;
            }
            if (data_get($log->payload_redacted, 'keyword') === 'opt_out') {
                return false;
            }

            $taggedDriveId = data_get($log->payload_redacted, 'feedback_drive_id');
            if ($taggedDriveId !== null && (int) $taggedDriveId !== $driveId) {
                return false;
            }

            $logReplyTo = data_get($log->payload_redacted, 'reply_to');
            if (is_string($logReplyTo) && $logReplyTo !== '' && $prompt->provider_id !== null && $logReplyTo !== $prompt->provider_id) {
                return false;
            }

            if ($log->provider_id !== null && isset($ignoredProviderHashes[hash('sha256', $log->provider_id)])) {
                return false;
            }

            $sentAt = $this->toImmutableUtc($log->sent_at);
            if ($sentAt->lt($promptAt)) {
                return false;
            }
            if ($consentStart !== null && $sentAt->lt($consentStart)) {
                return false;
            }
            if ($consentEnd !== null && $sentAt->gt($consentEnd)) {
                return false;
            }

            return true;
        })->values();

        if ($candidates->isEmpty()) {
            return null;
        }

        // Require explicit inbound correlation (`feedback_drive_id` or `reply_to` matching this prompt).
        $explicit = $candidates->filter(function (MessageLog $log) use ($prompt, $driveId): bool {
            $taggedDrive = (int) data_get($log->payload_redacted, 'feedback_drive_id') === $driveId;
            $replyMatches = $prompt->provider_id !== null && data_get($log->payload_redacted, 'reply_to') === $prompt->provider_id;

            return $taggedDrive || $replyMatches;
        })->values();

        return $explicit->isNotEmpty() ? $this->toImmutableUtc($explicit->last()->sent_at) : null;
    }

    /**
     * @param  Collection<int, Consent>  $leadConsents
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    private function consentIntervalForPrompt(Collection $leadConsents, MessageLog $prompt, CarbonImmutable $promptAt): array
    {
        if ($leadConsents->isEmpty()) {
            return [null, null];
        }

        $consentId = data_get($prompt->payload_redacted, 'staging_consent_id')
            ?? data_get($prompt->payload_redacted, 'consent_id');
        if ($consentId === null && is_string($prompt->transition_key)
            && preg_match('/\Arenewed:([1-9][0-9]*):/', $prompt->transition_key, $match)) {
            $consentId = (int) $match[1];
        }

        $consent = $consentId !== null
            ? $leadConsents->firstWhere('id', (int) $consentId)
            : $leadConsents->filter(fn (Consent $c): bool => $c->granted_at !== null
                && $this->toImmutableUtc($c->granted_at)->lte($promptAt))->last();

        if ($consent === null) {
            $next = $leadConsents->first(fn (Consent $c): bool => $c->granted_at !== null
                && $this->toImmutableUtc($c->granted_at)->gt($promptAt));

            return [null, $next?->granted_at ? $this->toImmutableUtc($next->granted_at) : null];
        }

        $start = $consent->granted_at !== null ? $this->toImmutableUtc($consent->granted_at) : null;
        $withdrawnAt = $consent->withdrawn_at !== null ? $this->toImmutableUtc($consent->withdrawn_at) : null;
        $nextConsent = $leadConsents->first(fn (Consent $c): bool => $c->id > $consent->id && $c->granted_at !== null);
        $nextGrantedAt = $nextConsent?->granted_at !== null ? $this->toImmutableUtc($nextConsent->granted_at) : null;

        $end = $withdrawnAt;
        if ($nextGrantedAt !== null && ($end === null || $nextGrantedAt->lt($end))) {
            $end = $nextGrantedAt;
        }

        return [$start, $end];
    }

    /**
     * Outbound FAQ, chat-session, and decline prompts record sha256(inbound_provider_id) in transition_key.
     *
     * @param  Collection<int, MessageLog>  $leadLogs
     * @return array<string, true>
     */
    private function nonFeedbackInboundHashes(Collection $leadLogs, int $afterId): array
    {
        $hashes = [];

        foreach ($leadLogs as $log) {
            if ($log->id <= $afterId || $log->direction !== 'out' || ! is_string($log->transition_key)) {
                continue;
            }

            if (preg_match('/\A(?:faq:|interest_declined:|booking_request:)?([a-f0-9]{64})\z/', $log->transition_key, $match)) {
                $hashes[$match[1]] = true;
            }
        }

        return $hashes;
    }

    private function messageTimestamp(MessageLog $log): ?CarbonImmutable
    {
        if ($log->sent_at !== null) {
            return $this->toImmutableUtc($log->sent_at);
        }
        if ($log->provider_delivered_at !== null) {
            return CarbonImmutable::createFromTimestamp((int) $log->provider_delivered_at, 'UTC');
        }

        return null;
    }

    private function toImmutableUtc(CarbonInterface $timestamp): CarbonImmutable
    {
        return CarbonImmutable::instance($timestamp)->utc();
    }

    private function normalizeText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @param  array{timestamp: ?CarbonImmutable, source: string, recorded_at: ?CarbonImmutable, recorded_source: ?string}  $timestamp
     * @return array<string, mixed>
     */
    private function entry(
        TestDrive $drive,
        ?int $rating,
        ?string $comment,
        array $timestamp,
        ?string $source,
        bool $hasConflict,
    ): array {
        return [
            'drive' => $drive,
            'rating' => $rating,
            'comment' => $comment,
            'feedback_at' => $timestamp['timestamp'],
            'timestamp_known' => $timestamp['timestamp'] !== null,
            'timestamp_source' => $timestamp['source'],
            'recorded_at' => $timestamp['recorded_at'],
            'recorded_source' => $timestamp['recorded_source'],
            'source' => $source,
            'has_conflict' => $hasConflict,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $resolved
     * @return array<string, mixed>
     */
    public function apiAttributes(TestDrive $drive, ?array $resolved = null): array
    {
        $resolved ??= $this->forDrive($drive);
        if ($resolved === null) {
            return [
                'feedback_rating' => null,
                'feedback_text' => null,
                'feedback_at' => null,
                'feedback_at_ist' => null,
                'feedback_timestamp_known' => false,
                'feedback_recorded_at' => null,
                'feedback_recorded_at_ist' => null,
            ];
        }

        return [
            'feedback_rating' => $resolved['rating'],
            'feedback_text' => $resolved['comment'],
            'feedback_at' => $resolved['feedback_at']?->toIso8601String(),
            'feedback_at_ist' => $resolved['timestamp_known']
                ? DisplayTime::format($resolved['feedback_at'])
                : null,
            'feedback_timestamp_known' => $resolved['timestamp_known'],
            'feedback_recorded_at' => $resolved['recorded_at']?->toIso8601String(),
            'feedback_recorded_at_ist' => $resolved['recorded_at'] !== null
                ? DisplayTime::format($resolved['recorded_at'])
                : null,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $resolved
     * @return array<string, mixed>|null
     */
    public function exportAttributes(TestDrive $drive, ?array $resolved = null): ?array
    {
        $resolved ??= $this->forDrive($drive);
        if ($resolved === null) {
            return null;
        }

        return [
            'rating' => $resolved['rating'],
            'comment' => $resolved['comment'],
            'feedback_at' => $resolved['feedback_at']?->toIso8601String(),
            'timestamp_known' => $resolved['timestamp_known'],
            'timestamp_source' => $resolved['timestamp_source'],
            'recorded_at' => $resolved['recorded_at']?->toIso8601String(),
            'recorded_source' => $resolved['recorded_source'],
            'source' => $resolved['source'],
        ];
    }
}
