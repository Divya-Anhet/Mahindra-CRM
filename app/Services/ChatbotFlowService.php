<?php

namespace App\Services;

use App\Contracts\WhatsAppGateway;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\ChatbotDelivery;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\StaffNotification;
use App\Models\Suppression;
use App\Models\User;
use App\Services\WhatsApp\DeliveryStatuses;
use App\Support\MobileNumber;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ChatbotFlowService
{
    public function __construct(
        private readonly LeadCaptureService $capture,
        private readonly OperationsNotifications $notifications,
    ) {}

    public function whatsappEnabled(): bool
    {
        return (bool) config('udo.chatbot.enabled') || (bool) config('udo.client_whatsapp_journey');
    }

    public function websiteAvailable(): bool
    {
        return $this->salesAssignee() !== null
            || $this->salesContact() !== null
            || $this->serviceContact() !== null
            || $this->serviceAssignee() !== null;
    }

    public function welcomeMessage(): string
    {
        $configured = config('udo.chatbot.welcome_message');

        return is_string($configured) && trim($configured) !== ''
            ? trim($configured)
            : 'Welcome to Mahindra! How can we assist you today?';
    }

    public function salesInfo(): string
    {
        $configured = config('udo.chatbot.sales_info');

        return is_string($configured) && trim($configured) !== ''
            ? trim($configured)
            : 'Ask about Mahindra UDO or arrange a call from our sales team.';
    }

    public function salesContact(): ?string
    {
        $contact = config('udo.sales_contact');

        return is_string($contact) && trim($contact) !== '' ? trim($contact) : null;
    }

    public function serviceContact(): ?string
    {
        $contact = config('udo.service_contact');

        return is_string($contact) && trim($contact) !== '' ? trim($contact) : null;
    }

    public function salesNotice(): ?string
    {
        $notice = config('udo.website_sales_notice');

        return is_string($notice) && trim($notice) !== '' ? trim($notice) : null;
    }

    public function serviceNotice(): ?string
    {
        $notice = config('udo.chatbot.service_notice');

        return is_string($notice) && trim($notice) !== '' ? trim($notice) : null;
    }

    public function serviceCallbackConfirmation(): string
    {
        return $this->serviceNotice() ?? 'Thank you. Your service callback request has been received.';
    }

    public function salesAssignee(): ?User
    {
        $id = filter_var(config('udo.website_sales_assignee_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || $this->salesNotice() === null) {
            return null;
        }

        return User::where('role', StaffRole::Salesperson)->where('active', true)->find($id);
    }

    public function salesRecipient(Lead $lead): ?User
    {
        $customerOwnerId = Customer::where('lead_id', $lead->id)
            ->whereNull('anonymized_at')
            ->value('salesperson_id');
        if ($customerOwnerId !== null) {
            $owner = User::where('active', true)->where('role', StaffRole::Salesperson)->find($customerOwnerId);
            if ($owner !== null) {
                return $owner;
            }
        }

        return $lead->salesperson()->where('active', true)->where('role', StaffRole::Salesperson)->first()
            ?? $this->salesAssignee();
    }

    public function hasSalesCallback(Lead $lead, string $key): bool
    {
        $recipient = $this->salesRecipient($lead);
        if ($recipient === null) {
            return false;
        }

        $notice = StaffNotification::where('user_id', $recipient->id)->where('lead_id', $lead->id)
            ->where('event_key', 'chat_sales:'.$key)->where('type', 'chat_sales')->first();

        return $notice !== null && ($recipient->id === $lead->salesperson_id || $notice->callback_phone === $lead->wa_number);
    }

    public function serviceAssignee(): ?User
    {
        $id = filter_var(config('udo.chatbot.service_assignee_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || $this->serviceNotice() === null) {
            return null;
        }

        $assignee = User::find($id);

        return $assignee?->canSignIn() ? $assignee : null;
    }

    public function hasServiceCallback(string $number, string $key): bool
    {
        $recipient = $this->serviceAssignee();

        return $recipient !== null && StaffNotification::where('user_id', $recipient->id)
            ->where('event_key', 'service_callback:'.$key)->where('type', 'service_callback')
            ->first()?->callback_phone === $number;
    }

    /**
     * @return array<string, mixed>
     */
    public function websiteState(): array
    {
        $options = [];
        if ($this->salesContact() !== null || $this->salesAssignee() !== null) {
            $options[] = ['id' => 'sales', 'label' => 'Sales'];
        }
        if ($this->serviceContact() !== null || $this->serviceAssignee() !== null) {
            $options[] = ['id' => 'service', 'label' => 'Service'];
        }

        return [
            'welcome' => $this->welcomeMessage(),
            'options' => $options,
            'sales' => [
                'enabled' => $this->salesContact() !== null || $this->salesAssignee() !== null,
                'info' => $this->salesInfo(),
                'contact' => $this->salesContact(),
                'can_request_callback' => $this->salesAssignee() !== null,
                'notice' => $this->salesNotice(),
            ],
            'service' => [
                'enabled' => $this->serviceContact() !== null || $this->serviceAssignee() !== null,
                'contact' => $this->serviceContact(),
                'can_request_callback' => $this->serviceAssignee() !== null,
                'notice' => $this->serviceNotice(),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{outcome: string, lead_id: ?int}
     */
    public function captureWebsiteSalesEnquiry(array $input): array
    {
        $fallbackAssignee = $this->salesAssignee();
        abort_if($fallbackAssignee === null, 503, 'Sales enquiries are temporarily unavailable.');

        $number = MobileNumber::normalizeDriver($input['wa_number'] ?? null);
        if ($number !== null) {
            if (Suppression::active()->where('number_hash', MobileNumber::hashForSuppression($number))->exists()) {
                return ['outcome' => 'unavailable', 'lead_id' => null];
            }

            $existingLead = Lead::where('wa_number', $number)->whereNull('anonymized_at')->first();
            if ($existingLead !== null) {
                return DB::transaction(function () use ($existingLead, $fallbackAssignee): array {
                    $task = app(FollowUpTasks::class)->requestFromCustomer($existingLead, $fallbackAssignee);
                    if ($task === null) {
                        return ['outcome' => 'unavailable', 'lead_id' => null];
                    }

                    if ($task->wasRecentlyCreated) {
                        $this->notifications->salesCallback($task->lead, $task->salesperson, 'website:task:'.$task->id);
                    }

                    return ['outcome' => 'acknowledged', 'lead_id' => null];
                }, 3);
            }
        }

        $assignee = $fallbackAssignee;
        if ($number !== null) {
            $customerOwnerId = Customer::where('mobile', $number)->whereNull('anonymized_at')->value('salesperson_id');
            if ($customerOwnerId !== null) {
                $customerOwner = User::where('active', true)->where('role', StaffRole::Salesperson)->find($customerOwnerId);
                if ($customerOwner !== null) {
                    $assignee = $customerOwner;
                }
            }
        }

        try {
            $lead = $this->capture->captureWebsiteEnquiry($assignee, $input);

            return ['outcome' => 'captured', 'lead_id' => $lead->id];
        } catch (ConflictHttpException) {
            return ['outcome' => 'unavailable', 'lead_id' => null];
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{outcome: string}
     */
    public function captureServiceCallback(array $input, string $channel = 'website', ?Lead $existingLead = null): array
    {
        $assignee = $this->serviceAssignee();
        abort_if($assignee === null, 503, 'Service callbacks are temporarily unavailable.');

        $number = MobileNumber::normalizeDriver($existingLead?->wa_number ?? ($input['wa_number'] ?? null));
        if ($number === null) {
            throw ValidationException::withMessages(['wa_number' => 'Enter a valid Indian mobile number.']);
        }
        $hash = MobileNumber::hashForSuppression($number);
        if (Suppression::active()->where('number_hash', $hash)->exists()) {
            return ['outcome' => 'acknowledged'];
        }

        $key = 'service_callback:'.hash('sha256', (string) $input['submission_key']);

        DB::transaction(function () use ($assignee, $channel, $existingLead, $input, $key, $number): void {
            $lead = Lead::where('wa_number', $number)->whereNull('anonymized_at')->lockForUpdate()->first();
            if (($existingLead !== null && $lead?->id !== $existingLead->id)
                || Suppression::active()->where('number_hash', MobileNumber::hashForSuppression($number))->exists()
                || ! $this->notifications->serviceCallback($assignee, $channel, $key, $number, $lead)) {
                return;
            }

            AuditLog::record(null, $lead ?? $assignee, null, [
                'channel' => $channel,
                'lead_id' => $lead?->id,
                'assignee_id' => $assignee->id,
                'masked_mobile' => MobileNumber::mask($number),
                'requester_name' => Str::limit((string) ($input['name'] ?? ''), 80, ''),
                'phone_contact_requested' => true,
            ], action: 'chatbot.service_callback');
        }, 3);

        return ['outcome' => 'captured'];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handleUnknownWhatsApp(string $normalizedNumber, string $type, array $payload, string $providerMessageId, ?CarbonImmutable $receivedAt = null): string
    {
        if (! $this->whatsappEnabled()) {
            return 'unknown_lead';
        }
        if ($receivedAt !== null && ($receivedAt->isFuture() || $receivedAt->lte(now('UTC')->subDay()))) {
            return 'ignored';
        }

        $hash = MobileNumber::hashForSuppression($normalizedNumber);
        $eventHash = hash('sha256', $providerMessageId);
        $eventKey = 'wa_bot_msg:'.$eventHash;
        $stateKey = 'wa_bot_state:'.$hash;
        $lock = Cache::lock($stateKey.':reply_lock', 60);
        if (! $lock->get()) {
            return 'retry_chatbot';
        }

        try {
            if (Suppression::active()->where('number_hash', $hash)->exists()) {
                return 'suppressed';
            }
            if (Cache::has($eventKey) || ChatbotDelivery::where('event_hash', $eventHash)->exists()) {
                return 'duplicate_provider_id';
            }

            $input = $this->extractValue($payload);
            $confirmationKey = $this->confirmationKey($normalizedNumber, $providerMessageId);
            $confirmation = Cache::get($confirmationKey);
            $attemptKey = $eventKey.':attempts';
            $attempt = (int) Cache::get($attemptKey, 0) + 1;
            // A late retry of a menu choice must not redirect a newer callback to the wrong team.
            if ($attempt > 1 && $confirmation === null && Cache::get($stateKey.':prompt') !== $eventKey) {
                return 'ignored';
            }
            $state = Cache::get($stateKey);
            $reply = $this->prepareReply($normalizedNumber, $type, $input, $providerMessageId, $state['step'] ?? null, $confirmation);
            if (is_string($reply)) {
                return $reply;
            }

            $expiresAt = now('UTC')->addDay();
            if (isset($reply['confirmation'])) {
                // The callback is already recorded. Redelivery must only resend the acknowledgement.
                Cache::put($confirmationKey, $reply['confirmation'], $expiresAt);
            } else {
                Cache::put($stateKey.':prompt', $eventKey, $expiresAt);
            }
            if ($confirmation === null) {
                Cache::forget($stateKey);
            }

            if (Suppression::active()->where('number_hash', $hash)->exists()) {
                return 'suppressed';
            }
            Cache::put($attemptKey, $attempt, $expiresAt);
            // Reserve before provider I/O. Only a definite temporary rejection releases the event.
            $delivery = ChatbotDelivery::firstOrCreate(['event_hash' => $eventHash], [
                'action' => $reply['outcome'], 'status' => 'dispatching',
            ]);
            if (! $delivery->wasRecentlyCreated) {
                return 'duplicate_provider_id';
            }
            Cache::put($eventKey, 'dispatching', $expiresAt);
            $gateway = app(WhatsAppGateway::class);
            $result = isset($reply['buttons'])
                ? $gateway->sendReplyButtons($normalizedNumber, $reply['body'], $reply['buttons'])
                : $gateway->sendText($normalizedNumber, $reply['body']);

            $welcome = $reply['outcome'] === 'chat_welcome_sent';
            if ($result->isTransientFailure() && ! $result->outcomeUncertain && $attempt < 4) {
                $delivery->delete();
                Cache::forget($eventKey);

                return $welcome ? 'retry_welcome' : 'retry_chatbot';
            }

            Cache::forget($confirmationKey);
            if (! $result->accepted || ! $result->providerId || strlen($result->providerId) > 150) {
                $failure = $result->accepted || $result->outcomeUncertain || $result->errorCode === 'cloud_receipt_missing' ? 'outcome_unknown' : 'failed';
                $delivery->update([
                    'status' => $failure,
                    'error_code' => preg_match('/\A[a-zA-Z0-9_]{1,64}\z/', (string) $result->errorCode) ? $result->errorCode : null,
                ]);
                Cache::put($eventKey, $failure, $expiresAt);

                return ($welcome ? 'chat_welcome_' : 'chat_reply_').$failure;
            }

            $delivery->update(['provider_id' => $result->providerId, 'status' => 'sent']);
            app(DeliveryStatuses::class)->reconcile($result->providerId);
            Cache::put($eventKey, 'accepted', $expiresAt);
            if (isset($reply['step'])) {
                Cache::put($stateKey, ['step' => $reply['step']], now('UTC')->addMinutes(30));
            }

            return $reply['outcome'];
        } finally {
            $lock->release();
        }
    }

    public function confirmationKey(string $number, string $providerId): string
    {
        return 'wa_bot_confirmation:'.MobileNumber::hashForSuppression($number).':'.hash('sha256', $providerId);
    }

    /**
     * @return array{outcome: string, body: string, buttons?: list<array{id: string, title: string}>, step?: string, confirmation?: string}|string
     */
    private function prepareReply(string $number, string $type, string $input, string $providerId, ?string $step, ?string $confirmation): array|string
    {
        if ($confirmation === 'sales') {
            $assigned = Lead::where('submission_key', $this->deterministicUuid($providerId))
                ->where('source', 'whatsapp')
                ->where('wa_number', $number)
                ->whereHas('salesperson', fn ($q) => $q->where('active', true)->where('role', StaffRole::Salesperson))
                ->exists();

            return $assigned ? $this->callbackReply('sales') : 'ignored';
        }
        if ($confirmation === 'service') {
            return $this->hasServiceCallback($number, hash('sha256', $this->deterministicUuid($providerId)))
                ? $this->callbackReply('service') : 'ignored';
        }

        if ($type === 'text' && in_array(strtolower($input), ['hi', 'hello'], true)) {
            return [
                'outcome' => 'chat_welcome_sent',
                'body' => $this->welcomeMessage(),
                'buttons' => [['id' => 'chat:sales', 'title' => 'Sales'], ['id' => 'chat:service', 'title' => 'Service']],
                'step' => 'menu',
            ];
        }

        if ($input === 'chat:sales') {
            $lines = [$this->salesInfo()];
            if ($this->salesContact() !== null) {
                $lines[] = 'Sales contact: '.$this->salesContact();
            }
            $reply = ['outcome' => 'chat_sales_sent'];
            if ($this->salesAssignee() !== null && MobileNumber::isValidDriver($number)) {
                $reply['step'] = 'awaiting_sales_name';
                $lines[] = 'Reply with your full name to request a callback from our sales team.';
            } else {
                $lines[] = 'Sales callbacks are temporarily unavailable.';
            }
            $reply['body'] = implode("\n", $lines);

            return $reply;
        }

        if ($input === 'chat:service') {
            $contact = $this->serviceContact();
            $lines = $contact === null ? [] : ['Contact Mahindra Service at '.$contact.'.'];
            $reply = ['outcome' => 'chat_service_sent'];
            if ($this->serviceAssignee() !== null) {
                $reply['step'] = 'service_menu';
                $reply['buttons'] = [['id' => 'chat:service_callback', 'title' => 'Request callback']];
                $lines[] = 'You can also request a callback from the service team.';
            }
            if ($lines === []) {
                return 'chat_service_unconfigured';
            }
            $reply['body'] = implode("\n", $lines);

            return $reply;
        }

        if ($input === 'chat:service_callback') {
            if ($this->serviceAssignee() === null) {
                return 'chat_service_unconfigured';
            }
            if (! MobileNumber::isValidDriver($number)) {
                return 'ignored';
            }

            return [
                'outcome' => 'chat_service_prompted',
                'body' => 'Reply with your full name so the Mahindra Service team can call you back.',
                'step' => 'awaiting_service_name',
            ];
        }

        if ($type !== 'text' || ! in_array($step, ['awaiting_sales_name', 'awaiting_service_name'], true)) {
            return 'unknown_lead';
        }
        $name = Str::limit(trim(preg_replace('/\s+/u', ' ', $input) ?? ''), 150, '');
        if (mb_strlen($name) < 2 || ! MobileNumber::isValidDriver($number)) {
            return 'ignored';
        }
        $details = ['name' => $name, 'wa_number' => $number, 'submission_key' => $this->deterministicUuid($providerId)];
        if ($step === 'awaiting_sales_name') {
            $assignee = $this->salesAssignee();
            if ($assignee === null) {
                return 'ignored';
            }
            try {
                $this->capture->captureChatSalesEnquiry($assignee, $details);
            } catch (ConflictHttpException) {
                // Do not disclose a conflicting record or promise a callback that was never saved.
                return [
                    'outcome' => 'chat_sales_unconfirmed',
                    'body' => 'We could not confirm a sales callback. Please try again later.',
                ];
            }

            return $this->callbackReply('sales');
        }
        if ($this->serviceAssignee() === null) {
            return 'ignored';
        }
        $this->captureServiceCallback([...$details, 'phone_contact_requested' => true], channel: 'whatsapp');

        return $this->hasServiceCallback($number, hash('sha256', $details['submission_key']))
            ? $this->callbackReply('service') : 'ignored';
    }

    /** @return array{outcome: string, body: string, confirmation: string} */
    private function callbackReply(string $team): array
    {
        return [
            'confirmation' => $team,
            'outcome' => $team === 'sales' ? 'chat_sales_captured' : 'chat_service_callback_requested',
            'body' => $team === 'sales'
                ? ($this->salesNotice() ?? 'Our sales team has received your enquiry.')
                : $this->serviceCallbackConfirmation(),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function extractValue(array $payload): string
    {
        foreach (['button_id', 'list_reply_id', 'text'] as $key) {
            if (is_string($payload[$key] ?? null) && trim($payload[$key]) !== '') {
                return trim($payload[$key]);
            }
        }

        return '';
    }

    public function deterministicUuid(string $seed): string
    {
        $hex = hash('sha256', 'chatbot:'.$seed);

        return sprintf(
            '%s-%s-4%s-a%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 13, 3),
            substr($hex, 17, 3),
            substr($hex, 20, 12),
        );
    }
}
