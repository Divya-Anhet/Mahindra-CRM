<?php

use App\Support\WhatsAppJourneySchema as JourneySchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['message_logs', 'pending_whatsapp_statuses'] as $name) {
            JourneySchema::column($name, 'provider_delivered_at', 'bigint unsigned', true,
                fn (Blueprint $table) => $table->unsignedBigInteger('provider_delivered_at')->nullable());
        }
    }

    public function down(): void
    {
        JourneySchema::assertRollbackSafe();
        foreach (['message_logs', 'pending_whatsapp_statuses'] as $name) {
            JourneySchema::dropColumns($name, ['provider_delivered_at']);
        }
    }
};
