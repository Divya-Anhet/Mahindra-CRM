<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->foreignId('model_id')->nullable()->after('qr_code_id')->constrained('vehicle_models')->restrictOnDelete();
        });

        Schema::create('app_settings', function (Blueprint $table) {
            $table->id();
            $table->json('whatsapp_waba_ids')->nullable();
            $table->json('template_map')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_settings');

        Schema::table('leads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('model_id');
        });
    }
};
