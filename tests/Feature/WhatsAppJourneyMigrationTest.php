<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\StaffNotification;
use App\Models\User;
use App\Support\WhatsAppJourneySchema;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class WhatsAppJourneyMigrationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_callback_phone_migration_preserves_notifications_and_refuses_to_drop_callback_data(): void
    {
        $migration = require database_path('migrations/2026_12_17_000200_add_callback_phone_to_staff_notifications.php');
        $staff = User::create(['name' => 'Service Staff', 'mobile' => '+919876540981', 'role' => 'admin', 'active' => true]);
        $migration->down();
        $historical = StaffNotification::create([
            'user_id' => $staff->id, 'type' => 'service_callback',
            'subject' => 'Historical service callback', 'event_key' => 'old-callback', 'read_at' => now('UTC'),
        ]);
        $migration->up();
        $migration->up();
        $this->assertSame($historical->read_at->format('Y-m-d H:i:s'), $historical->fresh()->read_at->format('Y-m-d H:i:s'));
        $this->assertNull($historical->fresh()->callback_phone);
        $historical->update(['callback_phone' => '+919876540982']);
        try {
            $migration->down();
            $this->fail('Rollback must preserve callback contacts.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Callback contact records must be preserved', $exception->getMessage());
            $this->assertSame('+919876540982', $historical->fresh()->callback_phone);
        } finally {
            $historical->update(['callback_phone' => null]);
        }
    }

    #[TestWith([1])]
    #[TestWith([2])]
    #[TestWith([3])]
    #[TestWith([4])]
    public function test_migration_command_resumes_after_each_consent_scope_ddl(int $committedSteps): void
    {
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--step' => $this->rollbackStepsThrough('2026_12_15_000400_scope_whatsapp_journey_to_consent')]));
        $lead = Lead::withoutEvents(fn () => Lead::create(['name' => 'Legacy task owner', 'wa_number' => '+919876543097', 'language' => 'en',
            'source' => 'qr', 'status' => 'catalog_sent', 'submission_key' => (string) Str::uuid(), 'last_activity_at' => now('UTC')]));
        $task = DB::table('whatsapp_follow_up_tasks')->insertGetId(['lead_id' => $lead->id, 'purpose' => 'purchase_interest', 'status' => 'completed']);
        Schema::table('consents', fn ($table) => $table->json('whatsapp_journey_answers')->nullable());
        if ($committedSteps >= 2) {
            Schema::table('whatsapp_follow_up_tasks', fn ($table) => $table->unsignedBigInteger('journey_scope')->default(0));
        }
        if ($committedSteps >= 3) {
            Schema::table('whatsapp_follow_up_tasks', fn ($table) => $table->unique(['lead_id', 'purpose', 'journey_scope'], 'whatsapp_follow_up_journey_unique'));
        }
        if ($committedSteps >= 4) {
            Schema::table('whatsapp_follow_up_tasks', fn ($table) => $table->dropUnique(['lead_id', 'purpose']));
        }
        try {
            $this->assertSame(0, Artisan::call('migrate'));
            $this->assertTrue(Schema::hasIndex('whatsapp_follow_up_tasks', 'whatsapp_follow_up_journey_unique', 'unique'));
            $this->assertFalse(Schema::hasIndex('whatsapp_follow_up_tasks', 'whatsapp_follow_up_tasks_lead_id_purpose_unique'));
            $this->assertDatabaseHas('migrations', ['migration' => '2026_12_15_000400_scope_whatsapp_journey_to_consent']);
            $this->assertDatabaseHas('whatsapp_follow_up_tasks', ['id' => $task, 'lead_id' => $lead->id, 'status' => 'completed', 'journey_scope' => 0]);
        } finally {
            DB::table('whatsapp_follow_up_tasks')->where('id', $task)->delete();
            if (! Schema::hasColumn('whatsapp_follow_up_tasks', 'journey_scope')) {
                Schema::table('consents', fn ($table) => $table->dropColumn('whatsapp_journey_answers'));
                Artisan::call('migrate');
            }
        }
    }

    public function test_earlier_journey_migrations_resume_missing_indexes_and_constraints(): void
    {
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--step' => $this->rollbackStepsThrough('2026_12_15_000100_add_whatsapp_journey_responses')]));
        if (! Schema::hasColumn('leads', 'purchase_interest')) {
            Schema::table('leads', fn ($table) => $table->boolean('purchase_interest')->nullable());
        }
        Schema::create('whatsapp_follow_up_tasks', function ($table): void {
            $table->id();
            $table->foreignId('lead_id');
            $table->foreignId('assigned_staff_id')->nullable();
            $table->string('purpose', 32);
            $table->string('status', 16)->default('pending');
            $table->timestamps();
        });
        Schema::table('whatsapp_follow_up_tasks', fn ($table) => $table->foreign('assigned_staff_id')->references('id')->on('users')->nullOnDelete());
        Schema::create('pending_whatsapp_statuses', function ($table): void {
            $table->string('provider_id', 150)->primary();
            $table->string('status', 24);
            $table->string('error_code', 64)->nullable();
            $table->timestamp('received_at');
        });
        Schema::table('message_logs', fn ($table) => $table->unsignedBigInteger('provider_delivered_at')->nullable());
        $lead = Lead::withoutEvents(fn () => Lead::create(['name' => 'Legacy guest', 'wa_number' => '+919876543096', 'language' => 'en',
            'source' => 'qr', 'status' => 'catalog_sent', 'submission_key' => (string) Str::uuid(), 'last_activity_at' => now('UTC')]));
        $this->assertSame(0, Artisan::call('migrate'));
        $this->assertSame(0, Artisan::call('migrate'));
        $this->assertDatabaseHas('leads', ['id' => $lead->id, 'name' => 'Legacy guest']);
        $this->assertTrue(Schema::hasIndex('pending_whatsapp_statuses', ['received_at']));
        $this->assertSame(['assigned_staff_id', 'lead_id'], collect(Schema::getForeignKeys('whatsapp_follow_up_tasks'))->pluck('columns.0')->sort()->values()->all());
        $this->assertTrue(Schema::hasColumn('pending_whatsapp_statuses', 'provider_delivered_at'));
    }

    public function test_incompatible_partial_migration_fails_with_an_actionable_diagnostic(): void
    {
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--step' => $this->rollbackStepsThrough('2026_12_15_000400_scope_whatsapp_journey_to_consent')]));
        Schema::table('consents', fn ($table) => $table->string('whatsapp_journey_answers')->nullable());
        try {
            try {
                Artisan::call('migrate');
                $this->fail('A similarly named incompatible column must not be accepted.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Incompatible journey column consents.whatsapp_journey_answers. Expected json', $e->getMessage());
            }
            $this->assertDatabaseMissing('migrations', ['migration' => '2026_12_15_000400_scope_whatsapp_journey_to_consent']);
            $this->assertFalse(Schema::hasColumn('whatsapp_follow_up_tasks', 'journey_scope'));
        } finally {
            // The deliberately incompatible test column never held data.
            Schema::table('consents', fn ($table) => $table->dropColumn('whatsapp_journey_answers'));
            Artisan::call('migrate');
        }
    }

    public function test_full_rollback_is_blocked_before_reversing_any_migration_with_original_answers(): void
    {
        $lead = Lead::create(['name' => 'Synthetic history', 'wa_number' => '+919876543097', 'language' => 'en',
            'source' => 'qr', 'status' => 'catalog_sent', 'submission_key' => (string) Str::uuid(), 'last_activity_at' => now('UTC')]);
        $lead->forceFill(['test_drive_response' => false])->save();
        try {
            try {
                Artisan::call('migrate:rollback', ['--step' => $this->rollbackStepsThrough('2026_12_15_000400_scope_whatsapp_journey_to_consent')]);
                $this->fail('Rollback must preserve the original-consent response.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('test_drive_response', $e->getMessage());
            }
            $this->assertTrue(Schema::hasColumn('consents', 'whatsapp_journey_answers'));
            $this->assertFalse($lead->fresh()->test_drive_response);
            $this->assertSame(1, Artisan::call('udo:preflight-whatsapp-rollback'));
        } finally {
            if (Schema::hasColumn('leads', 'test_drive_response')) {
                $lead->forceFill(['test_drive_response' => null])->save();
            }
            Artisan::call('migrate');
        }
    }

    public function test_rollback_preflight_lists_all_history_before_any_schema_reversal(): void
    {
        $extraSteps = $this->rollbackStepsThrough('2026_12_15_000400_scope_whatsapp_journey_to_consent') - 1;
        if ($extraSteps > 0) {
            $this->assertSame(0, Artisan::call('migrate:rollback', ['--step' => $extraSteps]));
        }

        DB::beginTransaction();
        try {
            $lead = Lead::withoutEvents(fn () => Lead::create(['name' => 'Mixed journey', 'wa_number' => '+919876543095', 'language' => 'en',
                'source' => 'qr', 'status' => 'catalog_sent', 'submission_key' => (string) Str::uuid(), 'last_activity_at' => now('UTC')]));
            $lead->forceFill(['purchase_interest' => true, 'test_drive_response' => false, 'finance_assistance' => true])->save();
            $lead->testDrives()->create(['booked_at' => now()])->forceFill(['feedback_rating' => 4, 'feedback_text' => 'Synthetic'])->save();
            $text = DB::table('consent_texts')->insertGetId(['version' => 'migration-fixture', 'purpose' => 'Test', 'controller_name' => 'Test', 'body' => 'Synthetic', 'active' => true]);
            $renewed = $lead->consents()->create(['consent_text_id' => $text, 'purpose' => 'Test', 'text_version' => 'migration-fixture',
                'channel' => 'staging_reenrollment', 'granted_at' => now()]);
            $renewed->forceFill(['whatsapp_journey_answers' => ['test_drive_response' => true]])->save();
            DB::table('whatsapp_follow_up_tasks')->insert([
                ['lead_id' => $lead->id, 'purpose' => 'purchase_interest', 'status' => 'completed', 'journey_scope' => 0],
                ['lead_id' => $lead->id, 'purpose' => 'test_drive_response', 'status' => 'pending', 'journey_scope' => $renewed->id],
            ]);
            $lead->messageLogs()->create(['direction' => 'out', 'message_type' => 'template', 'status' => 'delivered',
                'payload_redacted' => [], 'provider_delivered_at' => now()->timestamp]);
            DB::table('pending_whatsapp_statuses')->insert(['provider_id' => 'synthetic-pending', 'status' => 'sent', 'received_at' => now()]);
            $this->assertSame([
                'leads.purchase_interest', 'leads.test_drive_response', 'leads.finance_assistance',
                'test_drives.feedback_rating', 'test_drives.feedback_text', 'consents.whatsapp_journey_answers',
                'message_logs.provider_delivered_at', 'whatsapp_follow_up_tasks', 'pending_whatsapp_statuses',
            ], WhatsAppJourneySchema::rollbackBlockers());
            $this->assertSame(1, Artisan::call('udo:preflight-whatsapp-rollback'));
            try {
                Artisan::call('migrate:rollback', ['--step' => 4]);
                $this->fail('Fixture history must block the entire rollback.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('pending_whatsapp_statuses', $e->getMessage());
            }
            $this->assertSame(['test_drive_response' => true], $renewed->fresh()->whatsapp_journey_answers);
            $this->assertSame(4, $lead->testDrives()->sole()->feedback_rating);
            $this->assertDatabaseCount('whatsapp_follow_up_tasks', 2);
        } finally {
            DB::rollBack();
            if ($extraSteps > 0) {
                Artisan::call('migrate');
            }
        }
    }

    public function test_ec2_staging_upgrade_and_shared_column_rollback_cooperation(): void
    {
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--step' => $this->rollbackStepsThrough('2026_12_14_000000_add_client_lead_capture_fields')]));

        $m1 = require database_path('migrations/2026_12_15_000100_add_whatsapp_journey_responses.php');
        $m2 = require database_path('migrations/2026_12_15_000200_create_pending_whatsapp_statuses.php');
        $m1->up();
        $m2->up();
        $nextBatch = ((int) DB::table('migrations')->max('batch')) + 1;
        DB::table('migrations')->insert([
            ['migration' => '2026_12_15_000100_add_whatsapp_journey_responses', 'batch' => $nextBatch],
            ['migration' => '2026_12_15_000200_create_pending_whatsapp_statuses', 'batch' => $nextBatch],
        ]);

        $leadId = DB::table('leads')->insertGetId([
            'name' => 'EC2 staged driver',
            'wa_number' => '+919876543088',
            'language' => 'en',
            'source' => 'qr',
            'status' => 'test_drive_scheduled',
            'purchase_interest' => true,
            'test_drive_response' => false,
            'finance_assistance' => true,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);

        try {
            $this->assertSame(0, Artisan::call('migrate'));
            $this->assertSame(0, Artisan::call('migrate'));

            $upgraded = DB::table('leads')->where('id', $leadId)->first();
            $this->assertSame('T', $upgraded->classification);
            $this->assertSame(1, (int) $upgraded->purchase_interest);
            $this->assertSame(0, (int) $upgraded->test_drive_response);
            $this->assertSame(1, (int) $upgraded->finance_assistance);
            $this->assertTrue(Schema::hasTable('follow_up_tasks'));
            $this->assertTrue(Schema::hasTable('whatsapp_campaigns'));
            $this->assertTrue(Schema::hasColumn('consents', 'whatsapp_journey_answers'));

            try {
                Artisan::call('migrate:rollback', ['--step' => $this->rollbackStepsThrough('2026_12_15_000100_add_whatsapp_journey_responses')]);
                $this->fail('Journey data must block rollback of 2026_12_15 migrations.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('test_drive_response', $e->getMessage());
            }

            DB::table('leads')->where('id', $leadId)->delete();
            $this->assertSame(0, Artisan::call('migrate:rollback', ['--step' => $this->rollbackStepsThrough('2026_12_15_000300_add_provider_delivery_timestamps')]));
            $this->assertSame(0, Artisan::call('migrate:rollback', ['--step' => $this->rollbackStepsThrough('2026_12_14_000000_add_client_lead_capture_fields')]));
            $this->assertTrue(Schema::hasColumn('leads', 'purchase_interest'));
            $this->assertTrue(Schema::hasColumn('leads', 'test_drive_response'));
            $this->assertTrue(Schema::hasColumn('leads', 'finance_assistance'));
            $this->assertFalse(Schema::hasColumn('leads', 'classification'));
        } finally {
            DB::table('leads')->where('id', $leadId)->delete();
            if (! Schema::hasColumn('leads', 'classification')) {
                Artisan::call('migrate');
            }
        }
    }

    public function test_client_migrations_resume_partial_ddl_and_block_destructive_rollback(): void
    {
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--step' => $this->rollbackStepsThrough('2026_12_14_000000_add_client_lead_capture_fields')]));
        Schema::table('leads', function ($table): void {
            $table->char('classification', 1)->default('E');
            $table->boolean('purchase_interest')->nullable();
        });
        Schema::table('qr_codes', fn ($table) => $table->unsignedBigInteger('visit_id')->nullable()->change());

        try {
            $this->assertSame(0, Artisan::call('migrate'));
            $this->assertSame(0, Artisan::call('migrate'));
            $this->assertTrue(Schema::hasIndex('leads', 'leads_classification_index'));
            $this->assertTrue(Schema::hasIndex('qr_codes', 'qr_salesperson_visit_revoked_idx'));
            $this->assertTrue(Schema::hasIndex('follow_up_tasks', 'follow_up_tasks_lead_automation_unique', 'unique'));

            $leadId = DB::table('leads')->insertGetId([
                'name' => 'Campaign lead',
                'wa_number' => '+919876543089',
                'language' => 'en',
                'source' => 'manual',
                'status' => 'new',
                'classification' => 'E',
                'submission_key' => (string) Str::uuid(),
                'last_activity_at' => now('UTC'),
            ]);
            $userId = DB::table('users')->insertGetId([
                'name' => 'Campaign Seller',
                'mobile' => '+919876543087',
                'role' => 'salesperson',
                'active' => true,
            ]);
            DB::table('follow_up_tasks')->insert([
                'lead_id' => $leadId,
                'salesperson_id' => $userId,
                'subject' => 'Follow up',
                'status' => 'pending',
                'due_at' => now('UTC'),
                'automation_key' => 'new_lead',
            ]);

            try {
                Artisan::call('migrate:rollback', ['--step' => $this->rollbackStepsThrough('2026_12_14_000400_add_automation_key_to_follow_up_tasks')]);
                $this->fail('Populated follow_up_tasks.automation_key must block rollback.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('automation_key', $e->getMessage());
            }

            DB::table('follow_up_tasks')->where('lead_id', $leadId)->delete();
            DB::table('leads')->where('id', $leadId)->delete();
            DB::table('users')->where('id', $userId)->delete();
            $this->assertSame(0, Artisan::call('migrate:rollback', ['--step' => $this->rollbackStepsThrough('2026_12_14_000000_add_client_lead_capture_fields')]));
            $this->assertFalse(Schema::hasColumn('leads', 'classification'));
            $this->assertFalse(Schema::hasTable('follow_up_tasks'));
        } finally {
            Artisan::call('migrate');
        }
    }

    private function rollbackStepsThrough(string $migration): int
    {
        $applied = DB::table('migrations')->orderByDesc('batch')->orderByDesc('migration')->pluck('migration');
        $index = $applied->search($migration);
        $this->assertNotFalse($index, "Migration {$migration} is not applied.");

        return $index + 1;
    }
}
