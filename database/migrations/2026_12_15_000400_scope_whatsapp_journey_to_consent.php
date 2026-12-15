<?php

use App\Support\WhatsAppJourneySchema as JourneySchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TASKS = 'whatsapp_follow_up_tasks';

    private const ORIGINAL_INDEX = 'whatsapp_follow_up_tasks_lead_id_purpose_unique';

    private const CONSENT_INDEX = 'whatsapp_follow_up_journey_unique';

    public function up(): void
    {
        JourneySchema::column('consents', 'whatsapp_journey_answers', 'json', true,
            fn (Blueprint $table) => $table->json('whatsapp_journey_answers')->nullable());
        JourneySchema::column(self::TASKS, 'journey_scope', 'bigint unsigned', false,
            fn (Blueprint $table) => $table->unsignedBigInteger('journey_scope')->default(0), '0');

        JourneySchema::index(self::TASKS, self::CONSENT_INDEX, ['lead_id', 'purpose', 'journey_scope'], true);
        if (Schema::hasIndex(self::TASKS, self::ORIGINAL_INDEX)) {
            JourneySchema::index(self::TASKS, self::ORIGINAL_INDEX, ['lead_id', 'purpose'], true);
            Schema::table(self::TASKS, fn (Blueprint $table) => $table->dropUnique(self::ORIGINAL_INDEX));
        }
    }

    public function down(): void
    {
        JourneySchema::assertRollbackSafe();
        JourneySchema::index(self::TASKS, self::ORIGINAL_INDEX, ['lead_id', 'purpose'], true);
        if (Schema::hasIndex(self::TASKS, self::CONSENT_INDEX)) {
            Schema::table(self::TASKS, fn (Blueprint $table) => $table->dropUnique(self::CONSENT_INDEX));
        }
        JourneySchema::dropColumns(self::TASKS, ['journey_scope']);
        JourneySchema::dropColumns('consents', ['whatsapp_journey_answers']);
    }
};
