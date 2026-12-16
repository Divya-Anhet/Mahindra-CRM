<?php

use App\Support\WhatsAppJourneySchema as JourneySchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'manager_id')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->foreignId('manager_id')->nullable()->after('showroom_id');
            });
        }

        JourneySchema::column('users', 'manager_id', 'bigint unsigned', true);
        JourneySchema::foreign('users', 'manager_id', 'users', 'restrict');
    }

    public function down(): void
    {
        JourneySchema::assertColumnsEmpty('users', ['manager_id']);
        if (Schema::hasTable('users') && DB::table('users')->where('role', 'manager')->exists()) {
            throw new RuntimeException('Schema rollback blocked by existing users with manager role.');
        }

        if (Schema::hasColumn('users', 'manager_id')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropForeign(['manager_id']);
                $table->dropColumn('manager_id');
            });
        }
    }
};
