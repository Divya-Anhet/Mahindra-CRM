<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bonus_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bonus_id')->constrained();
            $table->foreignId('recorded_by')->constrained('users');
            $table->decimal('amount', 12, 2);
            $table->string('payment_ref', 120);
            $table->text('reason');
            $table->timestamps();
            $table->unique(['bonus_id', 'payment_ref']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bonus_adjustments');
    }
};
