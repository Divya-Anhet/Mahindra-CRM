<?php

namespace App\Services\WhatsApp;

use App\Models\ChatbotDelivery;
use App\Models\MessageLog;
use Illuminate\Support\Facades\DB;

class DeliveryStatuses
{
    private const RANK = ['sent' => 1, 'failed' => 2, 'delivered' => 3, 'read' => 4];

    public function record(array $event): void
    {
        $providerId = $event['id'] ?? null;
        $status = $event['status'] ?? null;
        if (! is_string($providerId) || $providerId === '' || strlen($providerId) > 150
            || ! is_string($status) || ! isset(self::RANK[$status = strtolower($status)])) {
            return;
        }

        $code = $event['errors'][0]['code'] ?? null;
        $errorCode = $status === 'failed'
            ? ((is_int($code) || is_string($code)) && ctype_digit((string) $code) && strlen((string) $code) <= 64
                ? (string) $code : 'provider_failed')
            : null;
        $timestamp = $event['timestamp'] ?? null;
        $deliveredAt = in_array($status, ['delivered', 'read'], true)
            && (is_int($timestamp) || is_string($timestamp))
            && preg_match('/\A[1-9][0-9]{0,9}\z/', (string) $timestamp)
            && (int) $timestamp <= now('UTC')->timestamp ? (int) $timestamp : null;

        DB::transaction(function () use ($providerId, $status, $errorCode, $deliveredAt): void {
            $message = $this->findMessage($providerId);
            if ($message !== null) {
                $this->apply($message, $status, $errorCode, $deliveredAt);
                $this->applyPending($message, $providerId);

                return;
            }

            $pending = DB::table('pending_whatsapp_statuses')->where('provider_id', $providerId);
            DB::table('pending_whatsapp_statuses')->insertOrIgnore([
                'provider_id' => $providerId, 'status' => $status, 'error_code' => $errorCode,
                'received_at' => now('UTC'), 'provider_delivered_at' => $deliveredAt,
            ]);
            $previous = $pending->lockForUpdate()->first();
            if ($previous !== null) {
                $updates = self::RANK[$status] > self::RANK[$previous->status]
                    ? ['status' => $status, 'error_code' => $errorCode] : [];
                if ($deliveredAt !== null && ($previous->provider_delivered_at === null || $deliveredAt < $previous->provider_delivered_at)) {
                    $updates['provider_delivered_at'] = $deliveredAt;
                }
                if ($updates !== []) {
                    $pending->update($updates);
                }
            }

            // The sender may have linked the ID and checked for receipts after our
            // initial lookup but before this receipt became visible to it.
            DB::afterCommit(fn () => $this->reconcile($providerId));
        }, 3);
    }

    public function reconcile(string $providerId): void
    {
        DB::transaction(function () use ($providerId): void {
            $message = $this->findMessage($providerId);
            if ($message !== null) {
                $this->applyPending($message, $providerId);
            }
        }, 3);
    }

    public function reconcilePending(): void
    {
        DB::table('pending_whatsapp_statuses as pending')->where(fn ($query) => $query
            ->whereExists(fn ($messages) => $messages->select('id')->from('message_logs')
                ->whereColumn('message_logs.provider_id', 'pending.provider_id')->where('direction', 'out'))
            ->orWhereExists(fn ($direct) => $direct->select('id')->from('chatbot_deliveries')
                ->whereColumn('chatbot_deliveries.provider_id', 'pending.provider_id')))
            ->select('pending.provider_id')
            ->eachById(fn ($row) => $this->reconcile($row->provider_id), 100, 'pending.provider_id', 'provider_id');

        $cutoff = now('UTC')->subDays(7);
        DB::table('pending_whatsapp_statuses')->where('received_at', '<', $cutoff)
            ->select('provider_id')->eachById(function ($row) use ($cutoff): void {
                DB::transaction(function () use ($row, $cutoff): void {
                    // Use the same lock order as webhook ingestion and the send worker.
                    $message = $this->findMessage($row->provider_id);
                    if ($message !== null) {
                        $this->applyPending($message, $row->provider_id);
                    } else {
                        DB::table('pending_whatsapp_statuses')->where('provider_id', $row->provider_id)
                            ->where('received_at', '<', $cutoff)->delete();
                    }
                }, 3);
            }, 100, 'provider_id');
    }

    private function findMessage(string $providerId): MessageLog|ChatbotDelivery|null
    {
        return MessageLog::where('direction', 'out')->where('provider_id', $providerId)->lockForUpdate()->first()
            ?? ChatbotDelivery::where('provider_id', $providerId)->lockForUpdate()->first();
    }

    private function applyPending(MessageLog|ChatbotDelivery $message, string $providerId): void
    {
        $query = DB::table('pending_whatsapp_statuses')->where('provider_id', $providerId);
        $pending = $query->lockForUpdate()->first();
        if ($pending !== null) {
            $this->apply($message, $pending->status, $pending->error_code, $pending->provider_delivered_at);
            $query->delete();
        }
    }

    private function apply(MessageLog|ChatbotDelivery $message, string $status, ?string $errorCode, ?int $deliveredAt): void
    {
        $updates = [];
        if (self::RANK[$status] > (self::RANK[$message->status] ?? 0)) {
            $updates = [
                'status' => $status,
                'error_code' => $errorCode,
            ];
            if ($message instanceof MessageLog) {
                $updates['error'] = $status === 'failed' ? 'WhatsApp reported a delivery failure.' : null;
            }
        }
        $startedAt = $message instanceof ChatbotDelivery
            ? $message->created_at?->timestamp
            : data_get($message->payload_redacted, 'dispatch_started_at', $message->sent_at?->timestamp);
        if ($deliveredAt !== null && $startedAt !== null && $deliveredAt >= $startedAt
            && ($message->provider_delivered_at === null || $deliveredAt < $message->provider_delivered_at)) {
            $updates['provider_delivered_at'] = $deliveredAt;
            if ($message instanceof MessageLog && is_array($message->payload_redacted['timing'] ?? null)) {
                $timing = $message->payload_redacted['timing'];
                $deliveredMs = $deliveredAt * 1000;
                $queuedMs = isset($timing['queued_at_ms']) && is_int($timing['queued_at_ms']) ? $timing['queued_at_ms'] : null;
                $acceptedMs = isset($timing['meta_completed_at_ms']) && is_int($timing['meta_completed_at_ms']) ? $timing['meta_completed_at_ms'] : null;
                $timing['delivered_at_ms'] = $deliveredMs;
                if ($acceptedMs !== null) {
                    $timing['meta_delivery_ms'] = max(0, $deliveredMs - $acceptedMs);
                }
                if ($queuedMs !== null) {
                    $timing['total_delivery_ms'] = max(0, $deliveredMs - $queuedMs);
                }
                $updates['payload_redacted'] = array_replace($message->payload_redacted, ['timing' => $timing]);
            }
        }
        if ($updates !== []) {
            $message->update($updates);
        }
    }
}
