<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('salesperson_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('showroom_id')->constrained('showrooms')->restrictOnDelete();
            $table->date('work_date')->index();
            $table->timestamp('marked_at');
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->unsignedInteger('distance_metres');
            $table->timestamps();
            $table->unique(['salesperson_id', 'work_date']);
        });

        Schema::create('work_activities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('salesperson_id')->constrained('users')->restrictOnDelete();
            $table->string('type', 16);
            $table->string('transport', 40)->nullable();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->restrictOnDelete();
            $table->foreignId('customer_visit_id')->nullable()->unique()->constrained('customer_visits')->restrictOnDelete();
            $table->timestamp('happened_at');
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->decimal('km_entered', 8, 2)->nullable();
            $table->text('notes')->nullable();
            $table->char('submission_key', 36)->unique();
            $table->timestamps();
            $table->index(['salesperson_id', 'happened_at']);
        });

        Schema::create('travel_claims', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('work_activity_id')->unique()->constrained('work_activities')->restrictOnDelete();
            $table->foreignId('salesperson_id')->constrained('users')->restrictOnDelete();
            $table->date('trip_date');
            $table->string('vehicle_type', 40);
            $table->string('km_method', 16);
            $table->decimal('kilometres', 8, 2);
            $table->decimal('rate_per_km', 10, 2);
            $table->decimal('calculated_amount', 12, 2);
            $table->decimal('amount', 12, 2);
            $table->string('approver', 16);
            $table->json('proofs')->nullable();
            $table->string('status', 16)->default('pending')->index();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_reason', 500)->nullable();
            $table->timestamps();
            $table->index(['salesperson_id', 'trip_date']);
        });

        Schema::table('app_settings', function (Blueprint $table): void {
            $table->string('closing_message_ta', 1000)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('app_settings', function (Blueprint $table): void {
            $table->dropColumn('closing_message_ta');
        });
        Schema::dropIfExists('travel_claims');
        Schema::dropIfExists('work_activities');
        Schema::dropIfExists('attendances');
    }
};
