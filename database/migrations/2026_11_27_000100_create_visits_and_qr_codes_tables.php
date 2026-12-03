<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('salesperson_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('stand_id')->constrained('auto_stands')->restrictOnDelete();
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->text('notes')->nullable();
            $table->string('open_key', 64)
                ->virtualAs("CASE WHEN ended_at IS NULL THEN CONCAT(salesperson_id, '-', stand_id) END")
                ->nullable()
                ->unique();
            $table->timestamps();

            $table->index(['salesperson_id', 'started_at']);
            $table->index(['stand_id', 'started_at']);
        });

        Schema::create('qr_codes', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->char('token_hash', 64)->unique();
            $table->foreignId('visit_id')->constrained('visits')->restrictOnDelete();
            $table->foreignId('salesperson_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('stand_id')->constrained('auto_stands')->restrictOnDelete();
            $table->timestamp('issued_at');
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_reason', 150)->nullable();
            $table->timestamps();

            $table->index(['visit_id', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('qr_codes');
        Schema::dropIfExists('visits');
    }
};
