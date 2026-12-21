<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\InboundMessageHandler;
use App\Services\WhatsApp\DeliveryStatuses;
use App\Services\WhatsApp\PromptStillSending;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class WhatsAppWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        $mode = (string) ($request->query('hub_mode') ?? $request->query('hub.mode', ''));
        $token = (string) ($request->query('hub_verify_token') ?? $request->query('hub.verify_token', ''));
        $challenge = (string) ($request->query('hub_challenge') ?? $request->query('hub.challenge', ''));
        $expected = (string) config('udo.whatsapp_verify_token', '');

        if ($mode !== 'subscribe' || $expected === '' || ! hash_equals($expected, $token)) {
            abort(403, 'Invalid webhook verification token.');
        }

        return response($challenge, 200)->header('Content-Type', 'text/plain');
    }

    public function handle(Request $request, InboundMessageHandler $inbound, DeliveryStatuses $statuses): JsonResponse
    {
        $secret = (string) config('udo.whatsapp_app_secret', '');
        if ($secret === '') {
            abort(503, 'Webhook signature secret is not configured.');
        }

        $signature = (string) $request->header('X-Hub-Signature-256', '');
        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);

        if (! hash_equals($expected, $signature)) {
            abort(403, 'Invalid webhook signature.');
        }

        $entries = $request->input('entry', []);
        if (! is_array($entries)) {
            return response()->json(['status' => 'ok']);
        }

        $retry = false;
        foreach ($entries as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = (array) ($change['value'] ?? []);
                if (config('udo.whatsapp_driver') === 'cloud'
                    && ((string) config('udo.whatsapp_phone_number_id') === '' || (string) ($value['metadata']['phone_number_id'] ?? '') !== (string) config('udo.whatsapp_phone_number_id'))) {
                    continue;
                }

                foreach ((array) ($value['statuses'] ?? []) as $statusUpdate) {
                    $statuses->record((array) $statusUpdate);
                }

                foreach ((array) ($value['messages'] ?? []) as $message) {
                    try {
                        $retry = $this->dispatchInboundMessage((array) $message, $inbound) || $retry;
                    } catch (PromptStillSending) {
                        $retry = true;
                    }
                }
            }
        }

        return $retry
            ? response()->json(['status' => 'retry'], 503)
            : response()->json(['status' => 'ok']);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function dispatchInboundMessage(array $message, InboundMessageHandler $inbound): bool
    {
        $providerId = isset($message['id']) ? (string) $message['id'] : '';
        $from = isset($message['from']) ? (string) $message['from'] : '';
        $type = isset($message['type']) ? (string) $message['type'] : 'text';

        if ($providerId === '' || $from === '') {
            return false;
        }

        $contextId = $message['context']['id'] ?? null;
        $payload = ['provider_event' => true];
        if (is_string($contextId) && $contextId !== '') {
            $payload['reply_to'] = $contextId;
        }
        if ($type === 'text') {
            $payload['text'] = $message['text']['body'] ?? '';
        } elseif ($type === 'interactive') {
            $interactive = (array) ($message['interactive'] ?? []);
            if (isset($interactive['list_reply'])) {
                $payload['list_reply_id'] = $interactive['list_reply']['id'] ?? '';
                $payload['list_reply_title'] = $interactive['list_reply']['title'] ?? '';
            } elseif (isset($interactive['button_reply'])) {
                $payload['button_id'] = $interactive['button_reply']['id'] ?? '';
                $payload['button_title'] = $interactive['button_reply']['title'] ?? '';
            }
        } elseif ($type === 'button') {
            $payload['button_id'] = $message['button']['payload'] ?? '';
            $payload['button_title'] = $message['button']['text'] ?? '';
        }

        $timestamp = $message['timestamp'] ?? null;
        $receivedAt = (is_string($timestamp) || is_int($timestamp))
            && preg_match('/\A[1-9][0-9]{0,9}\z/', (string) $timestamp)
            && (int) $timestamp <= now('UTC')->timestamp
            ? CarbonImmutable::createFromTimestampUTC((int) $timestamp)
            : null;

        $outcome = $inbound->handle($providerId, $from, $type, $payload, $receivedAt);

        return in_array($outcome, ['retry_welcome', 'retry_chatbot'], true);
    }
}
