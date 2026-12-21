<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff_push_devices', function (Blueprint $table): void {
            $table->string('language', 2)->default('en');
        });
    }

    public function down(): void
    {
        Schema::table('staff_push_devices', function (Blueprint $table): void {
            $table->dropColumn('language');
        });
    }
};
