<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auto_stands', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('locality', 150);
            $table->unsignedInteger('auto_count');
            $table->text('notes')->nullable();
            $table->boolean('active')->default(true)->index();
            $table->timestamps();
        });

        Schema::create('stand_thresholds', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedInteger('weak_max')->nullable();
            $table->unsignedInteger('warm_max')->nullable();
            $table->unsignedInteger('hot_min')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stand_thresholds');
        Schema::dropIfExists('auto_stands');
    }
};
