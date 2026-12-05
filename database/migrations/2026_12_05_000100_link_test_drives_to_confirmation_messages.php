<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('test_drives', function (Blueprint $table) {
            $table->foreignId('confirmation_message_id')->nullable()->constrained('message_logs')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('test_drives', function (Blueprint $table) {
            $table->dropConstrainedForeignId('confirmation_message_id');
        });
    }
};
