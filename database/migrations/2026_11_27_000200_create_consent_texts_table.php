<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consent_texts', function (Blueprint $table) {
            $table->id();
            $table->string('version', 64)->unique();
            $table->string('purpose', 500);
            $table->string('controller_name', 150);
            $table->text('body');
            $table->boolean('active')->default(false)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consent_texts');
    }
};
