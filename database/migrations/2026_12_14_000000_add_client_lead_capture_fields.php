<?php

use App\Support\WhatsAppJourneySchema as JourneySchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const SHARED_ANSWERS = ['purchase_interest', 'test_drive_response', 'finance_assistance'];

    private const CLIENT_COLUMNS = [
        'classification', 'driver_vehicle_details', 'latitude', 'longitude', 'location_description',
        'exchange_follow_up', 'booking_response', 'phone_follow_up_status',
    ];

    public function up(): void
    {
        JourneySchema::column('leads', 'classification', 'char(1)', false,
            fn (Blueprint $table) => $table->char('classification', 1)->default('E'), 'E');
        JourneySchema::index('leads', 'leads_classification_index', ['classification'], false);
        JourneySchema::column('leads', 'driver_vehicle_details', 'json', true,
            fn (Blueprint $table) => $table->json('driver_vehicle_details')->nullable());
        JourneySchema::column('leads', 'latitude', 'decimal(9,6)', true,
            fn (Blueprint $table) => $table->decimal('latitude', 9, 6)->nullable());
        JourneySchema::column('leads', 'longitude', 'decimal(9,6)', true,
            fn (Blueprint $table) => $table->decimal('longitude', 9, 6)->nullable());
        JourneySchema::column('leads', 'location_description', 'varchar(255)', true,
            fn (Blueprint $table) => $table->string('location_description', 255)->nullable());
        JourneySchema::column('leads', 'exchange_follow_up', 'tinyint(1)', false,
            fn (Blueprint $table) => $table->boolean('exchange_follow_up')->default(false), '0');
        foreach (self::SHARED_ANSWERS as $name) {
            JourneySchema::column('leads', $name, 'tinyint(1)', true,
                fn (Blueprint $table) => $table->boolean($name)->nullable());
        }
        JourneySchema::column('leads', 'booking_response', 'tinyint(1)', true,
            fn (Blueprint $table) => $table->boolean('booking_response')->nullable());
        JourneySchema::column('leads', 'phone_follow_up_status', 'varchar(20)', true,
            fn (Blueprint $table) => $table->string('phone_follow_up_status', 20)->nullable());

        DB::table('leads')->whereIn('status', ['test_drive_requested', 'test_drive_scheduled', 'test_drive_completed', 'no_show'])
            ->where('classification', 'E')->update(['classification' => 'T']);
        DB::table('leads')->whereIn('status', ['test_drive_requested', 'test_drive_scheduled', 'test_drive_completed', 'no_show'])
            ->whereNull('test_drive_response')->update(['test_drive_response' => true]);
        DB::table('leads')->where('status', 'test_drive_declined')
            ->whereNull('test_drive_response')->update(['test_drive_response' => false]);
        DB::table('leads')->where('status', 'purchased')
            ->where('classification', '!=', 'R')->update(['classification' => 'R']);

        foreach (['visit_id', 'stand_id'] as $column) {
            $definition = collect(Schema::getColumns('qr_codes'))->firstWhere('name', $column);
            if ($definition === null || $definition['type'] !== 'bigint unsigned') {
                throw new RuntimeException("Incompatible qr_codes.{$column} definition. Expected bigint unsigned.");
            }
            if (! $definition['nullable']) {
                Schema::table('qr_codes', fn (Blueprint $table) => $table->unsignedBigInteger($column)->nullable()->change());
            }
            JourneySchema::column('qr_codes', $column, 'bigint unsigned', true);
        }
        JourneySchema::index('qr_codes', 'qr_salesperson_visit_revoked_idx', ['salesperson_id', 'visit_id', 'revoked_at'], false);
    }

    public function down(): void
    {
        JourneySchema::assertColumnsEmpty('leads', [
            'driver_vehicle_details', 'latitude', 'longitude', 'location_description',
            'booking_response', 'phone_follow_up_status',
        ]);
        if (Schema::hasColumn('leads', 'classification') && DB::table('leads')->where('classification', '!=', 'E')->exists()) {
            throw new RuntimeException('Schema rollback blocked by recorded history in leads.classification.');
        }
        if (Schema::hasColumn('leads', 'exchange_follow_up') && DB::table('leads')->where('exchange_follow_up', true)->exists()) {
            throw new RuntimeException('Schema rollback blocked by recorded history in leads.exchange_follow_up.');
        }
        if (Schema::hasTable('qr_codes') && DB::table('qr_codes')->where(fn ($q) => $q->whereNull('visit_id')->orWhereNull('stand_id'))->exists()) {
            throw new RuntimeException('Schema rollback blocked by general QR codes without a visit or stand.');
        }

        $dropSharedAnswers = ! JourneySchema::migrationApplied('2026_12_15_000100_add_whatsapp_journey_responses');
        if ($dropSharedAnswers) {
            JourneySchema::assertColumnsEmpty('leads', self::SHARED_ANSWERS);
        }

        if (Schema::hasIndex('qr_codes', 'qr_salesperson_visit_revoked_idx')) {
            $hasSalespersonIndex = collect(Schema::getIndexes('qr_codes'))
                ->contains(fn (array $index): bool => $index['name'] !== 'qr_salesperson_visit_revoked_idx'
                    && ($index['columns'][0] ?? null) === 'salesperson_id');
            if (! $hasSalespersonIndex) {
                JourneySchema::index('qr_codes', 'qr_codes_salesperson_id_foreign', ['salesperson_id'], false);
            }
            Schema::table('qr_codes', fn (Blueprint $table) => $table->dropIndex('qr_salesperson_visit_revoked_idx'));
        }
        foreach (['visit_id', 'stand_id'] as $column) {
            $definition = collect(Schema::getColumns('qr_codes'))->firstWhere('name', $column);
            if ($definition !== null && $definition['nullable']) {
                Schema::table('qr_codes', fn (Blueprint $table) => $table->unsignedBigInteger($column)->nullable(false)->change());
            }
        }
        if (Schema::hasIndex('leads', 'leads_classification_index')) {
            Schema::table('leads', fn (Blueprint $table) => $table->dropIndex('leads_classification_index'));
        }
        JourneySchema::dropColumns('leads', [
            ...self::CLIENT_COLUMNS,
            ...($dropSharedAnswers ? self::SHARED_ANSWERS : []),
        ]);
    }
};
