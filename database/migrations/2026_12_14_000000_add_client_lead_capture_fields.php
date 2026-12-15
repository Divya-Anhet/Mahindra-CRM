<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table): void {
            $table->char('classification', 1)->default('E')->index();
            $table->json('driver_vehicle_details')->nullable();
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->string('location_description', 255)->nullable();
            $table->boolean('exchange_follow_up')->default(false);
            $table->boolean('purchase_interest')->nullable();
            $table->boolean('test_drive_response')->nullable();
            $table->boolean('finance_assistance')->nullable();
            $table->boolean('booking_response')->nullable();
            $table->string('phone_follow_up_status', 20)->nullable();
        });
        DB::table('leads')->whereIn('status', ['test_drive_requested', 'test_drive_scheduled', 'test_drive_completed', 'no_show'])
            ->update(['classification' => 'T', 'test_drive_response' => true]);
        DB::table('leads')->where('status', 'test_drive_declined')->update(['test_drive_response' => false]);
        DB::table('leads')->where('status', 'purchased')->update(['classification' => 'R']);

        Schema::table('qr_codes', function (Blueprint $table): void {
            $table->unsignedBigInteger('visit_id')->nullable()->change();
            $table->unsignedBigInteger('stand_id')->nullable()->change();
            $table->index(['salesperson_id', 'visit_id', 'revoked_at'], 'qr_salesperson_visit_revoked_idx');
        });
    }

    public function down(): void
    {
        DB::table('leads')->whereIn('qr_code_id', DB::table('qr_codes')->select('id')->whereNull('visit_id'))
            ->update(['qr_code_id' => null]);
        DB::table('qr_codes')->whereNull('visit_id')->delete();
        Schema::table('qr_codes', function (Blueprint $table): void {
            $table->dropIndex('qr_salesperson_visit_revoked_idx');
            $table->unsignedBigInteger('visit_id')->nullable(false)->change();
            $table->unsignedBigInteger('stand_id')->nullable(false)->change();
        });
        Schema::table('leads', function (Blueprint $table): void {
            $table->dropColumn([
                'classification', 'driver_vehicle_details', 'latitude', 'longitude', 'location_description',
                'exchange_follow_up', 'purchase_interest', 'test_drive_response', 'finance_assistance', 'booking_response',
                'phone_follow_up_status',
            ]);
        });
    }
};
