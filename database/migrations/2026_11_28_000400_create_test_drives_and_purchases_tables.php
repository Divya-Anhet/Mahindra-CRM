<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('test_drives', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained('leads')->restrictOnDelete();
            $table->foreignId('showroom_id')->nullable()->constrained('showrooms')->restrictOnDelete();
            $table->date('date')->nullable();
            $table->string('time_slot', 64)->nullable();
            $table->timestamp('booked_at');
            $table->string('attendance', 24)->nullable();
            $table->timestamp('attended_at')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('active_lead_id')
                ->virtualAs('CASE WHEN attendance IS NULL THEN lead_id END')
                ->nullable()
                ->unique();
            $table->timestamps();

            $table->index(['showroom_id', 'date']);
            $table->index(['lead_id', 'booked_at']);
        });

        Schema::create('purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->unique()->constrained('leads')->restrictOnDelete();
            $table->foreignId('verified_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('verified_at');
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchases');
        Schema::dropIfExists('test_drives');
    }
};
