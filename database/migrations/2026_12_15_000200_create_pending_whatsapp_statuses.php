<?php

use App\Support\WhatsAppJourneySchema as JourneySchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $name = 'pending_whatsapp_statuses';
        if (! Schema::hasTable($name)) {
            Schema::create($name, function (Blueprint $table): void {
                $table->string('provider_id', 150)->primary();
                $table->string('status', 24);
                $table->string('error_code', 64)->nullable();
                $table->timestamp('received_at');
            });
        }
        JourneySchema::column($name, 'provider_id', 'varchar(150)', false);
        JourneySchema::column($name, 'status', 'varchar(24)', false);
        JourneySchema::column($name, 'error_code', 'varchar(64)', true);
        JourneySchema::column($name, 'received_at', 'timestamp', false);
        JourneySchema::index($name, 'primary', ['provider_id'], true);
        JourneySchema::index($name, 'pending_whatsapp_statuses_received_at_index', ['received_at'], false);
    }

    public function down(): void
    {
        JourneySchema::assertRollbackSafe();
        Schema::dropIfExists('pending_whatsapp_statuses');
    }
};
