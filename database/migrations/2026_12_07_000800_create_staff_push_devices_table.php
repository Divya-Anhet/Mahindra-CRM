<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_push_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('personal_access_token_id')->constrained()->cascadeOnDelete();
            $table->char('installation_hash', 64)->unique();
            $table->text('installation_id');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_push_devices');
    }
};
