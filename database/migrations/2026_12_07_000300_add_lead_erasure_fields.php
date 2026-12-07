<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table): void {
            $table->string('wa_number', 16)->nullable()->change();
            $table->timestamp('anonymized_at')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('leads')->whereNull('wa_number')->exists()) {
            throw new LogicException('Anonymized leads require a nullable WhatsApp number.');
        }
        Schema::table('leads', function (Blueprint $table): void {
            $table->string('wa_number', 16)->nullable(false)->change();
            $table->dropColumn('anonymized_at');
        });
    }
};
