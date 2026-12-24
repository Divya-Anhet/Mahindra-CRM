<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('target_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 60);
            // 0 applies to everyone. MySQL unique indexes would allow repeated nulls here.
            $table->unsignedBigInteger('scope_id')->default(0);
            $table->foreignId('salesperson_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->date('effective_from');
            $table->json('value')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['key', 'scope_id', 'effective_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('target_rules');
    }
};
