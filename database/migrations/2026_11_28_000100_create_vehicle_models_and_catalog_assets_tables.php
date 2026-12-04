<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicle_models', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('display_name', 150);
            $table->boolean('active')->default(true)->index();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('catalog_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('model_id')->constrained('vehicle_models')->restrictOnDelete();
            $table->string('file_type', 16);
            $table->string('storage_key', 255);
            $table->string('language', 8)->default('en');
            $table->string('version', 64);
            $table->boolean('approved')->default(false)->index();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('original_name', 255);
            $table->string('mime', 120);
            $table->unsignedBigInteger('size');
            $table->timestamps();

            $table->index(['model_id', 'language', 'approved']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_assets');
        Schema::dropIfExists('vehicle_models');
    }
};
