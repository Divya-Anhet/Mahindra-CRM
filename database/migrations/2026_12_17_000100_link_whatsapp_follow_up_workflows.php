<?php

use App\Models\Lead;
use App\Models\WhatsAppFollowUpTask;
use App\Services\FollowUpTasks;
use App\Support\WhatsAppJourneySchema as JourneySchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $table = 'follow_up_tasks';
        $column = collect(Schema::getColumns($table))->firstWhere('name', 'due_at');
        if (! $column['nullable']) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->timestamp('due_at')->nullable()->change());
        }
        JourneySchema::column($table, 'whatsapp_follow_up_task_id', 'bigint unsigned', true,
            fn (Blueprint $blueprint) => $blueprint->foreignId('whatsapp_follow_up_task_id')->nullable());
        JourneySchema::index($table, 'follow_up_tasks_whatsapp_follow_up_task_id_unique', ['whatsapp_follow_up_task_id'], true);
        JourneySchema::foreign($table, 'whatsapp_follow_up_task_id', 'whatsapp_follow_up_tasks', 'restrict');

        WhatsAppFollowUpTask::whereNotNull('assigned_staff_id')->whereDoesntHave('followUpTask')->eachById(function (WhatsAppFollowUpTask $entry): void {
            DB::transaction(function () use ($entry): void {
                $lead = Lead::lockForUpdate()->findOrFail($entry->lead_id);
                if ($lead->anonymized_at !== null) {
                    return;
                }
                $drive = $entry->purpose === 'test_drive_response' && $lead->testDrives()->count() === 1
                    ? $lead->testDrives()->first()
                    : null;
                app(FollowUpTasks::class)->linkWhatsAppTask($entry, $lead, $drive);
            }, 3);
        });
    }

    public function down(): void
    {
        JourneySchema::assertRollbackSafe();
        $table = 'follow_up_tasks';
        if (DB::table($table)->whereNotNull('whatsapp_follow_up_task_id')->orWhereNull('due_at')->exists()) {
            throw new RuntimeException('Retain the task schema while linked or unscheduled tasks exist.');
        }
        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->dropForeign(['whatsapp_follow_up_task_id']);
            $blueprint->dropUnique(['whatsapp_follow_up_task_id']);
            $blueprint->dropColumn('whatsapp_follow_up_task_id');
            $blueprint->timestamp('due_at')->nullable(false)->change();
        });
    }
};
