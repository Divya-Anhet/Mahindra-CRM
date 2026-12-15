<?php

use App\Support\WhatsAppJourneySchema as JourneySchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'follow_up_tasks';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $table): void {
                $table->id();
                $table->foreignId('lead_id');
                $table->foreignId('salesperson_id');
                $table->foreignId('manager_id')->nullable();
                $table->foreignId('test_drive_id')->nullable();
                $table->string('subject', 120);
                $table->string('status', 16)->default('pending');
                $table->text('remarks')->nullable();
                $table->timestamp('due_at');
                $table->timestamp('completed_at')->nullable();
                $table->timestamp('reminded_at')->nullable();
                $table->timestamp('escalated_at')->nullable();
                $table->string('escalation_trigger', 16)->nullable();
                $table->timestamps();
            });
        }

        JourneySchema::column(self::TABLE, 'id', 'bigint unsigned', false, increments: true);
        JourneySchema::column(self::TABLE, 'lead_id', 'bigint unsigned', false);
        JourneySchema::column(self::TABLE, 'salesperson_id', 'bigint unsigned', false);
        JourneySchema::column(self::TABLE, 'manager_id', 'bigint unsigned', true);
        JourneySchema::column(self::TABLE, 'test_drive_id', 'bigint unsigned', true);
        JourneySchema::column(self::TABLE, 'subject', 'varchar(120)', false);
        JourneySchema::column(self::TABLE, 'status', 'varchar(16)', false, default: 'pending');
        JourneySchema::column(self::TABLE, 'remarks', 'text', true);
        JourneySchema::column(self::TABLE, 'due_at', 'timestamp', false);
        foreach (['completed_at', 'reminded_at', 'escalated_at'] as $column) {
            JourneySchema::column(self::TABLE, $column, 'timestamp', true);
        }
        JourneySchema::column(self::TABLE, 'escalation_trigger', 'varchar(16)', true);
        foreach (['created_at', 'updated_at'] as $column) {
            JourneySchema::column(self::TABLE, $column, 'timestamp', true);
        }

        JourneySchema::index(self::TABLE, 'primary', ['id'], true);
        JourneySchema::index(self::TABLE, 'follow_up_tasks_status_due_at_index', ['status', 'due_at'], false);
        JourneySchema::index(self::TABLE, 'follow_up_tasks_salesperson_id_due_at_index', ['salesperson_id', 'due_at'], false);
        JourneySchema::index(self::TABLE, 'follow_up_tasks_lead_id_index', ['lead_id'], false);

        JourneySchema::foreign(self::TABLE, 'lead_id', 'leads', 'restrict');
        JourneySchema::foreign(self::TABLE, 'salesperson_id', 'users', 'restrict');
        JourneySchema::foreign(self::TABLE, 'manager_id', 'users', 'restrict');
        JourneySchema::foreign(self::TABLE, 'test_drive_id', 'test_drives', 'restrict');
    }

    public function down(): void
    {
        JourneySchema::assertTableEmpty(self::TABLE);
        Schema::dropIfExists(self::TABLE);
    }
};
