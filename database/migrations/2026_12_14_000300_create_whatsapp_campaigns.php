<?php

use App\Support\WhatsAppJourneySchema as JourneySchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'whatsapp_campaigns';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $table): void {
                $table->id();
                $table->uuid('submission_key');
                $table->foreignId('created_by');
                $table->text('body')->nullable();
                $table->string('attachment_path')->nullable();
                $table->string('attachment_type', 16)->nullable();
                $table->timestamps();
            });
        }

        JourneySchema::column(self::TABLE, 'id', 'bigint unsigned', false, increments: true);
        JourneySchema::column(self::TABLE, 'submission_key', 'char(36)', false);
        JourneySchema::column(self::TABLE, 'created_by', 'bigint unsigned', false);
        JourneySchema::column(self::TABLE, 'body', 'text', true);
        JourneySchema::column(self::TABLE, 'attachment_path', 'varchar(255)', true);
        JourneySchema::column(self::TABLE, 'attachment_type', 'varchar(16)', true);
        foreach (['created_at', 'updated_at'] as $column) {
            JourneySchema::column(self::TABLE, $column, 'timestamp', true);
        }
        JourneySchema::index(self::TABLE, 'primary', ['id'], true);
        JourneySchema::index(self::TABLE, 'whatsapp_campaigns_submission_key_unique', ['submission_key'], true);
        JourneySchema::foreign(self::TABLE, 'created_by', 'users', 'restrict');
    }

    public function down(): void
    {
        JourneySchema::assertTableEmpty(self::TABLE);
        Schema::dropIfExists(self::TABLE);
    }
};
