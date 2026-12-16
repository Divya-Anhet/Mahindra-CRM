<?php

use App\Support\WhatsAppJourneySchema as JourneySchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'follow_up_tasks';

    private const UNIQUE_INDEX = 'follow_up_tasks_lead_automation_unique';

    public function up(): void
    {
        JourneySchema::column(self::TABLE, 'automation_key', 'varchar(64)', true,
            fn (Blueprint $table) => $table->string('automation_key', 64)->nullable());
        JourneySchema::index(self::TABLE, self::UNIQUE_INDEX, ['lead_id', 'automation_key'], true);
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }
        JourneySchema::assertColumnsEmpty(self::TABLE, ['automation_key']);

        $hasLeadIndex = collect(Schema::getIndexes(self::TABLE))
            ->contains(fn (array $index): bool => $index['name'] !== self::UNIQUE_INDEX
                && ($index['columns'][0] ?? null) === 'lead_id');
        if (! $hasLeadIndex) {
            JourneySchema::index(self::TABLE, 'follow_up_tasks_lead_id_index', ['lead_id'], false);
        }

        if (Schema::hasIndex(self::TABLE, self::UNIQUE_INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->dropUnique(self::UNIQUE_INDEX);
            });
        }

        JourneySchema::dropColumns(self::TABLE, ['automation_key']);
    }
};
