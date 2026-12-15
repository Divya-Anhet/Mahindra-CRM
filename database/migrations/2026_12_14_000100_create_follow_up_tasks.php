<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('follow_up_tasks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lead_id')->constrained()->restrictOnDelete();
            $table->foreignId('salesperson_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('manager_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('test_drive_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('subject', 120);
            $table->string('status', 16)->default('pending');
            $table->text('remarks')->nullable();
            $table->timestamp('due_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamp('escalated_at')->nullable();
            $table->string('escalation_trigger', 16)->nullable();
            $table->timestamps();
            $table->index(['status', 'due_at']);
            $table->index(['salesperson_id', 'due_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('follow_up_tasks');
    }
};
