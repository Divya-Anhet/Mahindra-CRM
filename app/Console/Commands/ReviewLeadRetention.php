<?php

namespace App\Console\Commands;

use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Models\AppSetting;
use App\Models\Lead;
use App\Models\User;
use App\Services\LeadDataRights;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReviewLeadRetention extends Command
{
    protected $signature = 'udo:review-lead-retention {--apply : Anonymize eligible records} {--admin-id= : Approving admin ID for the audit log}';

    protected $description = 'Preview or apply the configured retention period to inactive non-financial leads';

    public function handle(LeadDataRights $rights): int
    {
        $days = AppSetting::singleton()->retention_days;
        if ($days === null) {
            $this->info('No lead retention period is configured.');

            return self::SUCCESS;
        }

        $cutoff = now('UTC')->subDays($days);
        $eligible = Lead::where('status', LeadStatus::Lost)->where('last_activity_at', '<=', $cutoff)
            ->whereNull('anonymized_at')->whereDoesntHave('purchase')
            ->whereDoesntHave('referrals.bonuses')->whereDoesntHave('receivedReferral.bonuses')
            ->whereDoesntHave('testDrives', fn ($query) => $query->where('date', '>=', now('Asia/Kolkata')->toDateString()));
        if (! $this->option('apply')) {
            $this->info($eligible->count().' inactive leads match the configured retention period.');

            return self::SUCCESS;
        }

        $admin = User::where('role', StaffRole::Admin)->where('active', true)->find($this->option('admin-id'));
        if ($admin === null) {
            $this->error('Provide an active approving admin ID.');

            return self::FAILURE;
        }

        $eligible->select('id')->eachById(function (Lead $lead) use ($eligible, $admin, $rights): void {
            DB::transaction(function () use ($lead, $eligible, $admin, $rights): void {
                $stillEligible = (clone $eligible)->whereKey($lead->id)->lockForUpdate()->first();
                if ($stillEligible !== null) {
                    $rights->anonymize($stillEligible, $admin);
                }
            }, 3);
        });
        $this->info('Retention review applied.');

        return self::SUCCESS;
    }
}
