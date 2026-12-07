<?php

use App\Support\MobileNumber;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('referrals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('referrer_lead_id')->constrained('leads');
            $table->foreignId('referred_lead_id')->nullable()->unique()->constrained('leads');
            $table->string('number_hash', 64);
            $table->string('status', 32);
            $table->string('reason', 64)->nullable();
            $table->timestamps();
            $table->index(['referrer_lead_id', 'status']);
        });

        Schema::create('bonuses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('referral_id')->constrained();
            $table->foreignId('referrer_lead_id')->constrained('leads');
            $table->string('type', 16);
            $table->decimal('amount', 12, 2)->nullable();
            $table->char('currency', 3)->default('INR');
            $table->string('status', 16)->default('pending')->index();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->string('payment_ref', 120)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['referral_id', 'type']);
        });

        Schema::table('app_settings', function (Blueprint $table): void {
            $table->decimal('bonus_test_drive_amount', 12, 2)->nullable();
            $table->decimal('bonus_purchase_amount', 12, 2)->nullable();
            $table->unsignedInteger('retention_days')->nullable();
        });

        DB::table('leads')->whereNotNull('referrer_lead_id')->select(['id', 'referrer_lead_id', 'created_at', 'wa_number'])
            ->eachById(function (object $lead): void {
                DB::table('referrals')->insert([
                    'referrer_lead_id' => $lead->referrer_lead_id,
                    'referred_lead_id' => $lead->id,
                    'number_hash' => MobileNumber::hashForSuppression($lead->wa_number),
                    'status' => 'accepted',
                    'created_at' => $lead->created_at,
                    'updated_at' => $lead->created_at,
                ]);
            });
    }

    public function down(): void
    {
        Schema::table('app_settings', fn (Blueprint $table) => $table->dropColumn(['bonus_test_drive_amount', 'bonus_purchase_amount', 'retention_days']));
        Schema::dropIfExists('bonuses');
        Schema::dropIfExists('referrals');
    }
};
