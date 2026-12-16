<?php

use App\Support\WhatsAppJourneySchema as JourneySchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['advance_payment_received_at', 'order_confirmed_at'] as $column) {
            JourneySchema::column('leads', $column, 'timestamp', true,
                fn (Blueprint $table) => $table->timestamp($column)->nullable());
        }
        JourneySchema::column('test_drives', 'customer_rating', 'tinyint unsigned', true,
            fn (Blueprint $table) => $table->unsignedTinyInteger('customer_rating')->nullable());
        JourneySchema::column('test_drives', 'customer_feedback', 'text', true,
            fn (Blueprint $table) => $table->text('customer_feedback')->nullable());
        JourneySchema::column('test_drives', 'feedback_at', 'timestamp', true,
            fn (Blueprint $table) => $table->timestamp('feedback_at')->nullable());
    }

    public function down(): void
    {
        JourneySchema::assertColumnsEmpty('leads', ['advance_payment_received_at', 'order_confirmed_at']);
        JourneySchema::assertColumnsEmpty('test_drives', ['customer_rating', 'customer_feedback', 'feedback_at']);
        JourneySchema::dropColumns('leads', ['advance_payment_received_at', 'order_confirmed_at']);
        JourneySchema::dropColumns('test_drives', ['customer_rating', 'customer_feedback', 'feedback_at']);
    }
};
