<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chatbot_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->char('event_hash', 64)->unique();
            $table->string('action', 48);
            $table->string('provider_id', 150)->nullable()->unique();
            $table->string('status', 24);
            $table->string('error_code', 64)->nullable();
            $table->unsignedBigInteger('provider_delivered_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chatbot_deliveries');
    }
};
