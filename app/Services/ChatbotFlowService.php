<?php

namespace App\Services;

use App\Contracts\WhatsAppGateway;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\Suppression;
use App\Models\User;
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

    public function serviceAssignee(): ?User
    {
        $id = filter_var(config('udo.chatbot.service_assignee_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || $this->serviceNotice() === null) {
            return null;
        }

        $assignee = User::find($id);

        return $assignee?->canSignIn() ? $assignee : null;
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
        $assignee = $this->salesAssignee();
        abort_if($assignee === null, 503, 'Sales enquiries are temporarily unavailable.');

        try {
            $lead = $this->capture->captureWebsiteEnquiry($assignee, $input);

            return ['outcome' => 'captured', 'lead_id' => $lead->id];
        } catch (ConflictHttpException) {
            return ['outcome' => 'acknowledged', 'lead_id' => null];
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

        $hash = MobileNumber::hashForSuppression($normalizedNumber);
        if (Suppression::active()->where('number_hash', $hash)->exists()) {
            return 'suppressed';
        }

        $input = $this->extractValue($payload);
        $stateKey = 'wa_bot_state:'.$hash;
        $state = Cache::get($stateKey);
        $normalizedInput = strtolower(trim($input));

        $isGreeting = $type === 'text' && in_array($normalizedInput, ['hi', 'hello'], true);
        $isMenuChoice = in_array($input, ['chat:sales', 'chat:service', 'chat:service_callback'], true);
        $hasPendingReply = is_array($state) && $type === 'text' && $input !== '' && in_array($state['step'] ?? null, ['awaiting_sales_name', 'awaiting_service_name'], true);

        if (! $isGreeting && ! $isMenuChoice && ! $hasPendingReply) {
            return 'unknown_lead';
        }

        $eventKey = 'wa_bot_msg:'.hash('sha256', $providerMessageId);
        if ($isGreeting) {
            return $this->sendWelcome($normalizedNumber, $hash, $eventKey, $stateKey, $receivedAt);
        }

        if (! Cache::add($eventKey, true, CarbonImmutable::now('UTC')->addDay())) {
            return 'duplicate_provider_id';
        }

        $gateway = app(WhatsAppGateway::class);

        if ($input === 'chat:sales') {
            $lines = [$this->salesInfo()];
            if ($this->salesContact() !== null) {
                $lines[] = 'Sales contact: '.$this->salesContact();
            }
            if ($this->salesAssignee() !== null) {
                Cache::put($stateKey, ['step' => 'awaiting_sales_name'], now('UTC')->addMinutes(30));
                $lines[] = 'Reply with your full name to request a callback from our sales team.';
            } else {
                Cache::forget($stateKey);
            }
            $gateway->sendText($normalizedNumber, implode("\n", $lines));

            return 'chat_sales_sent';
        }

        if ($input === 'chat:service') {
            $contact = $this->serviceContact();
            $serviceAssignee = $this->serviceAssignee();
            if ($contact === null && $serviceAssignee === null) {
                Cache::forget($stateKey);

                return 'chat_service_unconfigured';
            }

            $lines = [];
            if ($contact !== null) {
                $lines[] = 'Contact Mahindra Service at '.$contact.'.';
            }
            if ($serviceAssignee !== null) {
                Cache::put($stateKey, ['step' => 'service_menu'], now('UTC')->addMinutes(30));
                $lines[] = 'You can also request a callback from the service team.';
                $gateway->sendReplyButtons(
                    $normalizedNumber,
                    implode("\n", $lines),
                    [['id' => 'chat:service_callback', 'title' => 'Request callback']],
                );

                return 'chat_service_sent';
            }

            Cache::forget($stateKey);
            $gateway->sendText($normalizedNumber, implode("\n", $lines));

            return 'chat_service_sent';
        }

        if ($input === 'chat:service_callback') {
            if ($this->serviceAssignee() === null) {
                Cache::forget($stateKey);

                return 'chat_service_unconfigured';
            }
            if (! MobileNumber::isValidDriver($normalizedNumber)) {
                return 'ignored';
            }

            Cache::put($stateKey, ['step' => 'awaiting_service_name'], now('UTC')->addMinutes(30));
            $gateway->sendText(
                $normalizedNumber,
                'Reply with your full name so the Mahindra Service team can call you back.',
            );

            return 'chat_service_prompted';
        }

        if ($hasPendingReply) {
            $name = Str::limit(trim(preg_replace('/\s+/u', ' ', $input) ?? ''), 150, '');
            if (mb_strlen($name) < 2) {
                return 'ignored';
            }

            $step = $state['step'];
            Cache::forget($stateKey);
            $submissionKey = $this->deterministicUuid($providerMessageId);

            if ($step === 'awaiting_sales_name') {
                $assignee = $this->salesAssignee();
                if ($assignee === null) {
                    return 'ignored';
                }

                try {
                    $this->capture->captureChatSalesEnquiry($assignee, [
                        'name' => $name,
                        'wa_number' => $normalizedNumber,
                        'submission_key' => $submissionKey,
                    ]);
                } catch (ConflictHttpException) {
                    // Preserve uniform response when the number already exists without creating a duplicate lead.
                }

                $gateway->sendText(
                    $normalizedNumber,
                    $this->salesNotice() ?? "Thank you, {$name}. Our sales team has received your enquiry.",
                );

                return 'chat_sales_captured';
            }

            if ($step === 'awaiting_service_name' && $this->serviceAssignee() !== null) {
                $this->captureServiceCallback([
                    'name' => $name,
                    'wa_number' => $normalizedNumber,
                    'submission_key' => $submissionKey,
                    'phone_contact_requested' => true,
                ], channel: 'whatsapp');

                $gateway->sendText(
                    $normalizedNumber,
                    $this->serviceCallbackConfirmation(),
                );

                return 'chat_service_callback_requested';
            }
        }

        return 'unknown_lead';
    }

    private function sendWelcome(string $number, string $hash, string $eventKey, string $stateKey, ?CarbonImmutable $receivedAt): string
    {
        if ($receivedAt !== null && $receivedAt->lte(now('UTC')->subDay())) {
            return 'ignored';
        }

        $lock = Cache::lock($eventKey.':welcome_lock', 60);
        if (! $lock->get()) {
            return 'retry_welcome';
        }

        try {
            if (Cache::has($eventKey)) {
                return 'duplicate_provider_id';
            }
            if (Suppression::active()->where('number_hash', $hash)->exists()) {
                return 'suppressed';
            }

            $expiresAt = now('UTC')->addDay();
            $attemptKey = $eventKey.':attempts';
            $attempt = (int) Cache::get($attemptKey, 0) + 1;
            Cache::put($attemptKey, $attempt, $expiresAt);
            // Reserve the event before sending. A crash or ambiguous provider response must not cause a second send.
            Cache::put($eventKey, 'dispatching', $expiresAt);
            $result = app(WhatsAppGateway::class)->sendReplyButtons($number, $this->welcomeMessage(), [
                ['id' => 'chat:sales', 'title' => 'Sales'],
                ['id' => 'chat:service', 'title' => 'Service'],
            ]);

            if ($result->accepted) {
                Cache::put($eventKey, 'accepted', $expiresAt);
                Cache::put($stateKey, ['step' => 'menu'], now('UTC')->addMinutes(30));

                return 'chat_welcome_sent';
            }
            if ($result->isTransientFailure() && ! $result->outcomeUncertain && $attempt < 4) {
                Cache::forget($eventKey);

                return 'retry_welcome';
            }

            Cache::put($eventKey, $result->outcomeUncertain ? 'outcome_unknown' : 'failed', $expiresAt);

            return $result->outcomeUncertain ? 'chat_welcome_outcome_unknown' : 'chat_welcome_failed';
        } finally {
            $lock->release();
        }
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
