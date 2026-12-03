<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('auto_stands', function (Blueprint $table) {
            $table->decimal('lat', 10, 7)->nullable()->after('locality');
            $table->decimal('lng', 10, 7)->nullable()->after('lat');
        });

        Schema::table('showrooms', function (Blueprint $table) {
            $table->decimal('lat', 10, 7)->nullable()->after('address');
            $table->decimal('lng', 10, 7)->nullable()->after('lat');
            $table->json('hours_json')->nullable()->after('lng');
        });
    }

    public function down(): void
    {
        Schema::table('showrooms', function (Blueprint $table) {
            $table->dropColumn(['lat', 'lng', 'hours_json']);
        });

        Schema::table('auto_stands', function (Blueprint $table) {
            $table->dropColumn(['lat', 'lng']);
        });
    }
};
