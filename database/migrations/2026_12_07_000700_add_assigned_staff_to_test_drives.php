<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('test_drives', function (Blueprint $table) {
            $table->foreignId('assigned_staff_id')->nullable()->constrained('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('test_drives', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assigned_staff_id');
        });
    }
};
