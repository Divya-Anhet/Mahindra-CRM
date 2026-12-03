<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leads', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('wa_number', 16)->unique();
            $table->string('language', 8)->default('en');
            $table->string('source', 16);
            $table->foreignId('stand_id')->nullable()->constrained('auto_stands')->restrictOnDelete();
            $table->foreignId('salesperson_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('visit_id')->nullable()->constrained('visits')->restrictOnDelete();
            $table->foreignId('qr_code_id')->nullable()->constrained('qr_codes')->restrictOnDelete();
            $table->string('status', 32)->default('new')->index();
            $table->char('submission_key', 36)->unique();
            $table->timestamp('last_activity_at');
            $table->timestamps();

            $table->index(['salesperson_id', 'updated_at']);
            $table->index('stand_id');
            $table->index('visit_id');
        });

        Schema::create('consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained('leads')->restrictOnDelete();
            $table->foreignId('consent_text_id')->constrained('consent_texts')->restrictOnDelete();
            $table->string('purpose', 500);
            $table->string('text_version', 64);
            $table->string('channel', 32)->default('qr_form');
            $table->timestamp('granted_at');
            $table->timestamp('withdrawn_at')->nullable();
            $table->string('withdraw_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['lead_id', 'granted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consents');
        Schema::dropIfExists('leads');
    }
};
