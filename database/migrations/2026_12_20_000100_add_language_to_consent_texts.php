<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('consent_texts', function (Blueprint $table): void {
            $table->string('language', 2)->default('en');
            $table->index(['language', 'active']);
        });
    }

    public function down(): void
    {
        Schema::table('consent_texts', function (Blueprint $table): void {
            $table->dropIndex(['language', 'active']);
            $table->dropColumn('language');
        });
    }
};
