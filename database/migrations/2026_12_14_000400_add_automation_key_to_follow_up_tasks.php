<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('follow_up_tasks', function (Blueprint $table): void {
            $table->string('automation_key', 64)->nullable();
            $table->unique(['lead_id', 'automation_key'], 'follow_up_tasks_lead_automation_unique');
        });
    }

    public function down(): void
    {
        Schema::table('follow_up_tasks', function (Blueprint $table): void {
            $table->dropUnique('follow_up_tasks_lead_automation_unique');
            $table->dropColumn('automation_key');
        });
    }
};
