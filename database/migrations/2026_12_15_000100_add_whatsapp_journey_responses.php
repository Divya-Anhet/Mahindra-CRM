<?php

use App\Support\WhatsAppJourneySchema as JourneySchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ANSWERS = ['purchase_interest', 'test_drive_response', 'finance_assistance'];

    public function up(): void
    {
        foreach (self::ANSWERS as $name) {
            JourneySchema::column('leads', $name, 'tinyint(1)', true, fn (Blueprint $table) => $table->boolean($name)->nullable());
        }

        JourneySchema::column('test_drives', 'feedback_rating', 'tinyint unsigned', true, fn (Blueprint $table) => $table->unsignedTinyInteger('feedback_rating')->nullable());
        JourneySchema::column('test_drives', 'feedback_text', 'text', true, fn (Blueprint $table) => $table->text('feedback_text')->nullable());

        $name = 'whatsapp_follow_up_tasks';
        if (! Schema::hasTable($name)) {
            Schema::create($name, function (Blueprint $table): void {
                $table->id();
                $table->foreignId('lead_id');
                $table->foreignId('assigned_staff_id')->nullable();
                $table->string('purpose', 32);
                $table->string('status', 16)->default('pending');
                $table->timestamps();
            });
        }
        JourneySchema::column($name, 'id', 'bigint unsigned', false, increments: true);
        JourneySchema::column($name, 'lead_id', 'bigint unsigned', false);
        JourneySchema::column($name, 'assigned_staff_id', 'bigint unsigned', true);
        JourneySchema::column($name, 'purpose', 'varchar(32)', false);
        JourneySchema::column($name, 'status', 'varchar(16)', false, default: 'pending');
        foreach (['created_at', 'updated_at'] as $column) {
            JourneySchema::column($name, $column, 'timestamp', true);
        }
        JourneySchema::index($name, 'primary', ['id'], true);
        if (! Schema::hasColumn($name, 'journey_scope')) {
            JourneySchema::index($name, 'whatsapp_follow_up_tasks_lead_id_purpose_unique', ['lead_id', 'purpose'], true);
        }
        JourneySchema::foreign($name, 'lead_id', 'leads', 'cascade');
        JourneySchema::foreign($name, 'assigned_staff_id', 'users', 'set null');
    }

    public function down(): void
    {
        JourneySchema::assertRollbackSafe();
        Schema::dropIfExists('whatsapp_follow_up_tasks');
        JourneySchema::dropColumns('test_drives', ['feedback_rating', 'feedback_text']);
        if (! JourneySchema::migrationApplied('2026_12_14_000000_add_client_lead_capture_fields')) {
            JourneySchema::dropColumns('leads', self::ANSWERS);
        }
    }
};
