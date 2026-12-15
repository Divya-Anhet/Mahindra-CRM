<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table): void {
            $table->timestamp('advance_payment_received_at')->nullable();
            $table->timestamp('order_confirmed_at')->nullable();
        });
        Schema::table('test_drives', function (Blueprint $table): void {
            $table->unsignedTinyInteger('customer_rating')->nullable();
            $table->text('customer_feedback')->nullable();
            $table->timestamp('feedback_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table): void {
            $table->dropColumn(['advance_payment_received_at', 'order_confirmed_at']);
        });
        Schema::table('test_drives', function (Blueprint $table): void {
            $table->dropColumn(['customer_rating', 'customer_feedback', 'feedback_at']);
        });
    }
};
