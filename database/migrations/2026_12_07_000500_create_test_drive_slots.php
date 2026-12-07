<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('test_drive_slots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('showroom_id')->constrained();
            $table->date('date');
            $table->string('time_slot', 5);
            $table->boolean('active')->default(true);
            $table->foreignId('test_drive_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['showroom_id', 'date', 'time_slot']);
            $table->index(['date', 'active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('test_drive_slots');
    }
};
