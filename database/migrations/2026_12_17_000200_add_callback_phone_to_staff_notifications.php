<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('staff_notifications', 'callback_phone')) {
            Schema::table('staff_notifications', function (Blueprint $table): void {
                $table->text('callback_phone')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('staff_notifications', 'callback_phone')) {
            if (DB::table('staff_notifications')->whereNotNull('callback_phone')->exists()) {
                throw new RuntimeException('Callback contact records must be preserved before rolling back.');
            }

            Schema::table('staff_notifications', function (Blueprint $table): void {
                $table->dropColumn('callback_phone');
            });
        }
    }
};
