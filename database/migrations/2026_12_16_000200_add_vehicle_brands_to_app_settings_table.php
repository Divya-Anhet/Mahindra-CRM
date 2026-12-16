<?php

use App\Support\WhatsAppJourneySchema as JourneySchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('app_settings', 'vehicle_brands')) {
            Schema::table('app_settings', function (Blueprint $table): void {
                $table->json('vehicle_brands')->nullable()->after('retention_days');
            });
        }

        JourneySchema::column('app_settings', 'vehicle_brands', 'json', true);
    }

    public function down(): void
    {
        JourneySchema::assertColumnsEmpty('app_settings', ['vehicle_brands']);
        JourneySchema::dropColumns('app_settings', ['vehicle_brands']);
    }
};
