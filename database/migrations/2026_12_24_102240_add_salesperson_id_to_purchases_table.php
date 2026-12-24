<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchases', function (Blueprint $table): void {
            // Nullable and intentionally not blindly backfilled from leads.salesperson_id,
            // because a lead may have been reallocated after the purchase occurred.
            $table->foreignId('salesperson_id')
                ->nullable()
                ->after('lead_id')
                ->constrained('users')
                ->nullOnDelete();
            $table->index(['salesperson_id', 'verified_at']);
        });
    }

    public function down(): void
    {
        Schema::table('purchases', function (Blueprint $table): void {
            $table->dropForeign(['salesperson_id']);
            $table->dropIndex(['salesperson_id', 'verified_at']);
            $table->dropColumn('salesperson_id');
        });
    }
};
