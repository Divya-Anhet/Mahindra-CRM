<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained('leads')->restrictOnDelete();
            $table->string('direction', 8);
            $table->string('template_name', 120)->nullable();
            $table->string('message_type', 32);
            $table->string('provider_id', 150)->nullable();
            $table->string('status', 24)->index();
            $table->string('error_code', 64)->nullable();
            $table->string('error', 500)->nullable();
            $table->json('payload_redacted');
            $table->string('transition_key', 120)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['direction', 'provider_id']);
            $table->unique(['lead_id', 'template_name', 'transition_key'], 'message_logs_dedupe_unique');
            $table->index(['lead_id', 'direction', 'sent_at']);
            $table->index(['lead_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_logs');
    }
};
