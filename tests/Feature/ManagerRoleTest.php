<?php

namespace Tests\Feature;

use App\Enums\FollowUpTrigger;
use App\Enums\LeadClassification;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\AutoStand;
use App\Models\ConsentText;
use App\Models\FollowUpTask;
use App\Models\Lead;
use App\Models\Purchase;
use App\Models\Referral;
use App\Models\Showroom;
use App\Models\StaffNotification;
use App\Models\TestDrive;
use App\Models\User;
use App\Models\WhatsAppFollowUpTask;
use App\Services\FollowUpTasks;
use App\Services\InboundMessageHandler;
use App\Services\TemplateRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class ManagerRoleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'udo.auth_mode' => 'local-password',
            'udo.public_url' => 'https://udo.test',
            'udo.whatsapp_driver' => 'fake',
        ]);
    }

    public function test_manager_role_creation_hierarchy_validation_and_sign_in_rules(): void
    {
        $admin = $this->staff(StaffRole::Admin, '9876570001', 'Primary Admin');

        $this->actingAs($admin, 'web')
            ->post(route('admin.users.store'), [
                'name' => 'Regional Manager',
                'mobile' => '9876570002',
                'role' => StaffRole::Manager->value,
                'active' => 1,
                'password' => 'SecretPass1234',
                'password_confirmation' => 'SecretPass1234',
            ])
            ->assertRedirect(route('admin.users.index'));

        $manager = User::where('mobile', '+919876570002')->sole();
        $this->assertSame(StaffRole::Manager, $manager->role);

        $sales = $this->staff(StaffRole::Salesperson, '9876570003', 'Team Seller');

        // Self-manager assignment must be rejected.
        $this->actingAs($admin, 'web')
            ->patch(route('admin.users.update', $sales), [
                'name' => 'Team Seller',
                'mobile' => '9876570003',
                'role' => StaffRole::Salesperson->value,
                'manager_id' => $sales->id,
                'active' => 1,
            ])
            ->assertSessionHasErrors('manager_id');

        // Valid manager assignment persists and audits cleanly.
        $this->actingAs($admin, 'web')
            ->patch(route('admin.users.update', $sales), [
                'name' => 'Team Seller',
                'mobile' => '9876570003',
                'role' => StaffRole::Salesperson->value,
                'manager_id' => $manager->id,
                'active' => 1,
            ])
            ->assertRedirect(route('admin.users.index'));

        $this->assertSame($manager->id, $sales->fresh()->manager_id);

        // Managers cannot authenticate via the mobile salesperson endpoint.
        $this->postJson('/api/v1/auth/login', [
            'mobile' => '+919876570002',
            'password' => 'SecretPass1234',
            'device_name' => 'Android',
        ])->assertForbidden();
    }

    public function test_analytics_groups_gps_and_manual_locations_within_the_managers_team(): void
    {
        $manager = $this->staff(StaffRole::Manager, '9876570091', 'Location Manager');
        $seller = $this->staff(StaffRole::Salesperson, '9876570092', 'Team Sales', $manager->id);
        $outside = $this->staff(StaffRole::Salesperson, '9876570093', 'Other Sales');
        $first = $this->lead($seller, '9876570094', 'GPS One');
        $first->update(['source' => 'general_qr', 'stand_id' => null, 'latitude' => 11.0121, 'longitude' => 77.0124]);
        $second = $this->lead($seller, '9876570095', 'GPS Two');
        $second->update(['source' => 'general_qr', 'stand_id' => null, 'latitude' => 11.0141, 'longitude' => 77.0131]);
        $manual = $this->lead($seller, '9876570096', 'Manual Place');
        $manual->update(['source' => 'manual', 'location_description' => 'North depot']);
        $this->lead($seller, '9876570097', 'No Location');
        $private = $this->lead($outside, '9876570098', 'Outside Team');
        $private->update(['location_description' => 'Outside Team Place']);

        $this->actingAs($manager, 'web')->get(route('admin.analytics'))
            ->assertOk()->assertSee('Lead locations by source')->assertSee('North depot')->assertSee('Unrecorded')
            ->assertDontSee('Outside Team Place')->assertViewHas('geography', function ($results): bool {
                $gps = $results->getCollection()->firstWhere('location_kind', 'gps');

                return $results->total() === 3 && $gps?->source === 'general_qr'
                    && (int) $gps->lead_count === 2 && (int) $gps->unassigned_count === 2;
            });
        $this->actingAs($manager, 'web')->get(route('admin.analytics', ['source' => 'general_qr']))
            ->assertOk()->assertDontSee('North depot');
    }

    public function test_manager_is_strictly_scoped_to_assigned_team_and_blocked_from_admin_and_cross_team_data(): void
    {
        $admin = $this->staff(StaffRole::Admin, '9876570010', 'Sys Admin');
        $managerA = $this->staff(StaffRole::Manager, '9876570011', 'Manager Alpha');
        $managerB = $this->staff(StaffRole::Manager, '9876570012', 'Manager Beta');
        $sellerA = $this->staff(StaffRole::Salesperson, '9876570013', 'Seller Alpha', $managerA->id);
        $sellerB = $this->staff(StaffRole::Salesperson, '9876570014', 'Seller Beta', $managerB->id);

        $leadA = $this->lead($sellerA, '9876570015', 'Lead Alpha');
        $leadB = $this->lead($sellerB, '9876570016', 'Lead Beta');

        $taskA = FollowUpTask::create([
            'lead_id' => $leadA->id,
            'salesperson_id' => $sellerA->id,
            'manager_id' => $managerA->id,
            'subject' => 'Alpha follow-up',
            'status' => 'pending',
            'due_at' => now('UTC')->addHour(),
        ]);
        $taskB = FollowUpTask::create([
            'lead_id' => $leadB->id,
            'salesperson_id' => $sellerB->id,
            'manager_id' => $managerB->id,
            'subject' => 'Beta follow-up',
            'status' => 'pending',
            'due_at' => now('UTC')->addHour(),
        ]);

        $waTaskA = WhatsAppFollowUpTask::create([
            'lead_id' => $leadA->id,
            'assigned_staff_id' => $sellerA->id,
            'purpose' => 'purchase_interest',
            'status' => 'pending',
        ]);
        $waTaskB = WhatsAppFollowUpTask::create([
            'lead_id' => $leadB->id,
            'assigned_staff_id' => $sellerB->id,
            'purpose' => 'purchase_interest',
            'status' => 'pending',
        ]);

        $this->actingAs($managerA, 'web');

        // Dashboard, leads, analytics, and tasks only expose Team Alpha.
        $dashboard = $this->get(route('dashboard', ['range' => 'all']))->assertOk()->assertSee('Seller Alpha')->assertDontSee('Seller Beta')
            ->assertSee(route('admin.leads.index', ['test_drive_stage' => 'confirmed', 'drive_period' => 1]))
            ->assertSee(route('admin.leads.index', ['dashboard_metric' => 'referral_leads']))
            ->assertDontSee(route('admin.test-drives.index'))
            ->assertDontSee(route('admin.referrals.tree'));
        $this->assertSame(2, $dashboard->viewData('stats')['pending_tasks']);
        $this->get(route('admin.leads.index'))->assertOk()->assertSee('Lead Alpha')->assertDontSee('Lead Beta');
        $this->get(route('admin.analytics'))->assertOk()->assertSee('Seller Alpha')->assertDontSee('Seller Beta');
        $this->get(route('admin.tasks.index'))->assertOk()
            ->assertSee('Alpha follow-up')
            ->assertDontSee('Beta follow-up');

        // Own-team lead and task management succeed with single Assign Task card and without Admin DPDP controls.
        $mgrShow = $this->get(route('admin.leads.show', $leadA))
            ->assertOk()
            ->assertSee('Lead Alpha')
            ->assertSee('lead-detail__profile')
            ->assertSee('lead-detail__actions')
            ->assertSee('WhatsApp: Purchase interest')
            ->assertDontSee('Referral and personal data')
            ->assertDontSee('Anonymize lead')
            ->assertDontSee('Save classification');
        $this->assertSame(1, substr_count($mgrShow->getContent(), 'Assign follow-up task'));
        $this->post(route('admin.leads.tasks.store', $leadA), [
            'subject' => 'Team manager review',
            'due_at' => now('Asia/Kolkata')->addHours(2)->format('Y-m-d\TH:i'),
        ])->assertRedirect(route('admin.tasks.index'));
        $this->patch(route('admin.tasks.update', $taskA), [
            'status' => 'completed',
            'remarks' => 'Verified with Seller Alpha.',
        ])->assertRedirect();
        $this->post(route('admin.whatsapp-follow-ups.complete', $waTaskA->id))->assertRedirect();
        $this->assertSame('completed', $waTaskA->fresh()->status);

        // Cross-team access is blocked cleanly.
        $this->get(route('admin.leads.show', $leadB))->assertNotFound();
        $this->post(route('admin.leads.tasks.store', $leadB), [
            'subject' => 'Unauthorized',
            'due_at' => now('Asia/Kolkata')->addHours(2)->format('Y-m-d\TH:i'),
        ])->assertNotFound();
        $this->patch(route('admin.tasks.update', $taskB), ['status' => 'completed'])->assertNotFound();
        $this->post(route('admin.whatsapp-follow-ups.complete', $waTaskB->id))->assertNotFound();

        // Admin-only routes remain inaccessible to Managers.
        $this->get(route('admin.users.index'))->assertForbidden();
        $this->get(route('admin.settings.show'))->assertForbidden();
        $this->get(route('admin.campaigns.index'))->assertForbidden();
        $this->get(route('admin.bonuses.index'))->assertForbidden();
        $this->patch(route('admin.leads.classification', $leadA), ['classification' => 'B'])->assertForbidden();

        // Admin retains full visibility across both teams and sees single non-duplicated Lead Details action cards.
        $this->actingAs($admin, 'web')
            ->get(route('admin.leads.index'))
            ->assertOk()
            ->assertSee('Lead Alpha')
            ->assertSee('Lead Beta');
        $adminShow = $this->get(route('admin.leads.show', $leadA))
            ->assertOk()
            ->assertSee('lead-detail__profile')
            ->assertSee('lead-detail__actions')
            ->assertSee('Save classification')
            ->assertSee('Anonymize lead');
        $this->assertSame(1, substr_count($adminShow->getContent(), 'Assign follow-up task'));
        $this->assertSame(1, substr_count($adminShow->getContent(), 'Referral and personal data'));
    }

    public function test_bulk_messaging_controls_require_admin_permission_and_enabled_feature(): void
    {
        Queue::fake();
        $admin = $this->staff(StaffRole::Admin, '9876570192', 'Bulk Admin');
        $manager = $this->staff(StaffRole::Manager, '9876570193', 'Bulk Manager');
        $seller = $this->staff(StaffRole::Salesperson, '9876570194', 'Bulk Seller', $manager->id);
        $lead = $this->lead($seller, '9876570195', 'Team bulk lead');

        config(['udo.whatsapp_bulk.enabled' => true]);
        $this->actingAs($manager, 'web')->get(route('admin.leads.index'))->assertOk()
            ->assertSee($lead->name)
            ->assertDontSee('id="lead-whatsapp"', false)
            ->assertDontSee('name="lead_ids[]"', false)
            ->assertDontSee('Campaign history');
        $this->post(route('admin.leads.whatsapp'), [
            'submission_key' => (string) Str::uuid(),
            'lead_ids' => [$lead->id],
            'mode' => 'session',
            'message' => 'Synthetic test message',
        ])->assertForbidden();

        $this->actingAs($admin, 'web')->get(route('admin.leads.index'))->assertOk()
            ->assertSee('id="lead-whatsapp"', false)
            ->assertSee('name="lead_ids[]"', false)
            ->assertSee('Campaign history');

        config(['udo.whatsapp_bulk.enabled' => false]);
        $this->get(route('admin.leads.index'))->assertOk()
            ->assertDontSee('id="lead-whatsapp"', false)
            ->assertDontSee('name="lead_ids[]"', false)
            ->assertSee('Campaign history');
        $this->assertDatabaseCount('whatsapp_campaigns', 0);
    }

    public function test_linked_task_access_follows_current_lead_team_and_dashboard_filters_the_assignee(): void
    {
        $oldManager = $this->staff(StaffRole::Manager, '9876570041', 'Former manager');
        $newManager = $this->staff(StaffRole::Manager, '9876570042', 'Current manager');
        $oldSeller = $this->staff(StaffRole::Salesperson, '9876570043', 'Former seller', $oldManager->id);
        $newSeller = $this->staff(StaffRole::Salesperson, '9876570044', 'Current seller', $newManager->id);
        $admin = $this->staff(StaffRole::Admin, '9876570045', 'Admin');
        $lead = $this->lead($oldSeller, '9876570046', 'Reassigned customer');
        $entry = $lead->whatsappFollowUpTasks()->create([
            'assigned_staff_id' => $oldSeller->id,
            'purpose' => 'purchase_interest',
        ]);
        $task = app(FollowUpTasks::class)->linkWhatsAppTask($entry, $lead);
        $task->update(['due_at' => now()->subDays(3)]);
        $lead->update(['salesperson_id' => $newSeller->id]);

        $this->actingAs($oldSeller, 'sanctum')->getJson('/api/v1/tasks')
            ->assertOk()->assertJsonPath('meta.total', 0);
        $this->patchJson("/api/v1/tasks/{$task->id}", ['status' => 'completed'])->assertNotFound();
        $this->actingAs($oldManager, 'web')->get(route('admin.tasks.index'))->assertOk()
            ->assertDontSee('Reassigned customer');
        $this->patch(route('admin.tasks.update', $task), ['status' => 'completed'])->assertNotFound();
        $this->actingAs($newManager, 'web')->get(route('admin.tasks.index'))->assertOk()
            ->assertSee('Reassigned customer');

        app(FollowUpTasks::class)->sendDueAlerts(1440, 2880);
        $this->assertNull($task->fresh()->reminded_at);
        $this->assertNull($task->fresh()->escalated_at);

        $lead->whatsappFollowUpTasks()->create([
            'assigned_staff_id' => $oldSeller->id,
            'purpose' => 'finance_assistance',
        ]);

        $this->actingAs($admin, 'web');
        foreach ([$oldSeller->id => 1, $newSeller->id => 0] as $sellerId => $expected) {
            $filters = ['salesperson_id' => $sellerId];
            $dashboard = $this->get(route('dashboard', $filters))->assertOk();
            $list = $this->get(route('admin.tasks.index', [...$filters, 'status' => 'open']))->assertOk();
            $this->assertSame($expected, $list->viewData('tasks')->total());
            $this->assertSame($expected, $list->viewData('whatsappTasks')->total());
            $this->assertSame($expected * 2, $dashboard->viewData('stats')['pending_tasks']);
        }
        $this->actingAs($newManager, 'web')->patch(route('admin.tasks.update', $task), ['status' => 'completed'])
            ->assertRedirect();
        $this->assertSame('completed', $entry->fresh()->status);
    }

    public function test_follow_up_escalation_uses_the_active_manager_after_the_assigned_manager_is_deactivated(): void
    {
        $this->freezeTime();
        $formerManager = $this->staff(StaffRole::Manager, '9876570219', 'Former escalation manager');
        $manager = $this->staff(StaffRole::Manager, '9876570220', 'Active team manager');
        $seller = $this->staff(StaffRole::Salesperson, '9876570221', 'Escalation Sales', $manager->id);
        $lead = $this->lead($seller, '9876570222', 'Escalation customer');
        $task = $lead->followUpTasks()->create([
            'salesperson_id' => $seller->id,
            'manager_id' => $formerManager->id,
            'subject' => 'Pending test-drive follow-up',
            'status' => 'pending',
            'due_at' => now('UTC')->subDays(3),
        ]);
        $formerManager->update(['active' => false]);

        $this->actingAs($seller, 'sanctum')->getJson('/api/v1/tasks?status=open')
            ->assertOk()->assertJsonPath('data.0.can_escalate', true);

        $followUps = app(FollowUpTasks::class);
        $followUps->sendDueAlerts(1440, 2880);
        $followUps->sendDueAlerts(1440, 2880);
        $task->refresh();

        $this->assertSame($manager->id, $task->manager_id);
        $this->assertSame('d2', $task->escalation_trigger);
        $this->assertSame([$manager->id], StaffNotification::where('type', 'task_escalated')->pluck('user_id')->all());
        $this->actingAs($manager, 'web')->get(route('admin.tasks.index', ['status' => 'd2']))
            ->assertOk()->assertSee('Pending test-drive follow-up');
    }

    public function test_test_drive_drilldown_filters_event_date_and_preserves_manager_scope(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-17 12:00', 'Asia/Kolkata'));
        $manager = $this->staff(StaffRole::Manager, '9876570051', 'Manager');
        $seller = $this->staff(StaffRole::Salesperson, '9876570052', 'Seller', $manager->id);
        $other = $this->staff(StaffRole::Salesperson, '9876570053', 'Outside seller');
        $beforeMidnight = CarbonImmutable::parse('2026-12-16 23:59', 'Asia/Kolkata')->utc();
        $atMidnight = $beforeMidnight->addMinute();
        foreach ([
            [$seller, '9876570054', 'Drive in range', $atMidnight],
            [$seller, '9876570055', 'Drive out of range', $beforeMidnight],
            [$other, '9876570056', 'Outside team drive', $atMidnight],
        ] as [$owner, $number, $name, $booked]) {
            $lead = $this->lead($owner, $number, $name);
            $lead->forceFill(['test_drive_response' => true, 'created_at' => $beforeMidnight])->save();
            TestDrive::create(['lead_id' => $lead->id, 'booked_at' => $booked]);
        }
        $inRange = Lead::where('name', 'Drive in range')->sole();
        TestDrive::where('lead_id', $inRange->id)->update(['attendance' => 'no_show']);
        TestDrive::create(['lead_id' => $inRange->id, 'booked_at' => $atMidnight->addHour()]);

        $this->actingAs($manager, 'web');
        $url = route('admin.leads.index', ['test_drive_stage' => 'confirmed', 'drive_period' => 1, 'from' => '2026-12-17']);
        $overview = $this->get(route('dashboard', ['range' => 'today']))->assertOk()->assertSee($url);
        $this->assertSame(2, $overview->viewData('stats')['test_drives_confirmed']);
        $this->get($url)->assertOk()->assertSee('Drive in range')->assertSee('2 matching test-drive records')
            ->assertDontSee('Drive out of range')->assertDontSee('Outside team drive');
    }

    public function test_scheduled_test_drive_results_match_the_dashboard_scope_and_booked_date_in_india_time(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-19 12:00', 'Asia/Kolkata'));
        $admin = $this->staff(StaffRole::Admin, '9876570180', 'Test Drive Admin');
        $seller = $this->staff(StaffRole::Salesperson, '9876570181', 'Selected seller');
        $otherSeller = $this->staff(StaffRole::Salesperson, '9876570182', 'Out of scope seller');
        $showroom = Showroom::create(['name' => 'Test Drive Showroom', 'address' => 'Test address', 'active' => true]);
        $otherStand = AutoStand::create(['name' => 'Other stand', 'locality' => 'North', 'auto_count' => 10, 'active' => true]);
        $atMidnight = CarbonImmutable::parse('2026-12-19 00:00', 'Asia/Kolkata')->utc();
        $fixtures = [
            'Matching today' => [$seller, '9876570183', $atMidnight, [], []],
            'Matching yesterday' => [$seller, '9876570184', $atMidnight->subSecond(), [], []],
            'Prior period' => [$seller, '9876570185', $atMidnight->subDays(6)->subSecond(), [], []],
            'Already attended' => [$seller, '9876570186', $atMidnight, [], ['attendance' => 'attended']],
            'No show' => [$seller, '9876570187', $atMidnight, [], ['attendance' => 'no_show']],
            'Other salesperson' => [$otherSeller, '9876570188', $atMidnight, [], []],
            'Other stand' => [$seller, '9876570189', $atMidnight, ['stand_id' => $otherStand->id], []],
            'Other classification' => [$seller, '9876570190', $atMidnight, ['classification' => LeadClassification::Booked], []],
            'Waiting for a slot' => [$seller, '9876570191', $atMidnight, [], ['date' => null, 'time_slot' => null]],
        ];
        foreach ($fixtures as $name => [$owner, $number, $bookedAt, $leadChanges, $driveChanges]) {
            $lead = $this->lead($owner, $number, $name);
            $lead->update($leadChanges);
            $drives[$name] = TestDrive::create([
                ...[
                    'lead_id' => $lead->id, 'showroom_id' => $showroom->id,
                    'date' => '2026-12-20', 'time_slot' => '11:00', 'booked_at' => $bookedAt,
                ],
                ...$driveChanges,
            ]);
        }

        $matching = $drives['Matching today'];
        $scope = ['stand_id' => $matching->lead->stand_id, 'salesperson_id' => $seller->id, 'classification' => 'E'];
        $dashboard = $this->actingAs($admin, 'web')->get(route('dashboard', $scope + ['range' => '7d']))->assertOk();
        $this->assertSame(2, $dashboard->viewData('stats')['test_drives_scheduled']);
        $scope['from'] = '2026-12-13';
        foreach ($scope as $field => $value) {
            $dashboard->assertSee('name="'.$field.'" value="'.$value.'"', false);
        }

        $this->get(route('admin.leads.index', $scope + ['test_drive_stage' => 'scheduled', 'drive_period' => 1]))
            ->assertOk()->assertViewHas('leads', fn ($leads) => $leads->total() === 2
                && $leads->getCollection()->sum('matching_drive_events_count') === 2);

        $this->get(route('admin.test-drives.index', $scope + ['filter' => 'scheduled']))
            ->assertOk()->assertViewHas('drives', fn ($results) => $results->pluck('id')->all() === [
                $matching->id, $drives['Matching yesterday']->id,
            ])->assertSee('name="from" value="2026-12-13"', false);
        $this->get(route('admin.test-drives.index', $scope + ['filter' => 'scheduled', 'booked_date' => '2026-12-19']))
            ->assertOk()->assertViewHas('drives', fn ($results) => $results->pluck('id')->all() === [$matching->id]);
        $this->get(route('admin.test-drives.index', $scope + ['filter' => 'scheduled', 'booked_date' => '2026-12-12']))
            ->assertOk()->assertViewHas('drives', fn ($results) => $results->total() === 0);
    }

    public function test_task_summary_counts_every_matching_page_and_respects_the_manager_team(): void
    {
        $manager = $this->staff(StaffRole::Manager, '9876570021', 'Summary manager');
        $seller = $this->staff(StaffRole::Salesperson, '9876570022', 'Summary seller', $manager->id);
        $other = $this->staff(StaffRole::Salesperson, '9876570023', 'Other seller');
        $lead = $this->lead($seller, '9876570024', 'Summary lead');
        $otherLead = $this->lead($other, '9876570025', 'Other lead');
        $due = now('UTC')->subDay();
        foreach (range(1, 21) as $number) {
            FollowUpTask::create(['lead_id' => $lead->id, 'salesperson_id' => $seller->id, 'subject' => "Pending $number", 'due_at' => $due, 'status' => 'pending']);
        }
        FollowUpTask::create(['lead_id' => $lead->id, 'salesperson_id' => $seller->id, 'subject' => 'Completed', 'due_at' => $due, 'status' => 'completed']);
        FollowUpTask::create(['lead_id' => $otherLead->id, 'salesperson_id' => $other->id, 'subject' => 'Out of scope', 'due_at' => $due, 'status' => 'pending']);

        $this->actingAs($manager, 'web');
        foreach ([1, 2] as $page) {
            $this->get(route('admin.tasks.index', ['page' => $page]))->assertOk()
                ->assertViewHas('taskSummary', ['pending' => 21, 'delayed' => 0, 'completed' => 1, 'escalated' => 0]);
        }
        $this->get(route('admin.tasks.index', ['status' => 'overdue']))->assertOk()
            ->assertViewHas('taskSummary', ['pending' => 21, 'delayed' => 0, 'completed' => 0, 'escalated' => 0]);
    }

    public function test_web_assigned_task_exposes_its_resolved_manager_and_can_be_completed_from_the_api(): void
    {
        $admin = $this->staff(StaffRole::Admin, '9876570021', 'Task admin');
        $manager = $this->staff(StaffRole::Manager, '9876570022', 'Task manager');
        $seller = $this->staff(StaffRole::Salesperson, '9876570023', 'Task seller', $manager->id);
        $lead = $this->lead($seller, '9876570024', 'Task lead');

        $this->actingAs($admin, 'web')->post(route('admin.leads.tasks.store', $lead), [
            'subject' => 'Call driver', 'due_at' => now('Asia/Kolkata')->format('Y-m-d\TH:i'),
        ])->assertRedirect(route('admin.tasks.index'));
        $task = FollowUpTask::where('lead_id', $lead->id)->sole();
        $this->assertNull($task->manager_id);
        $this->get(route('admin.tasks.index'))->assertOk()->assertSeeText('Escalate to Task manager');

        Sanctum::actingAs($seller);
        $this->getJson('/api/v1/tasks?status=today')->assertOk()
            ->assertJsonPath('data.0.can_escalate', true)->assertJsonPath('data.0.manager_id', null);
        $this->patchJson("/api/v1/tasks/{$task->id}", [
            'status' => 'delayed', 'remarks' => 'Waiting for driver.', 'escalate' => true,
        ])->assertOk()->assertJsonPath('data.manager_id', $manager->id);
        $this->assertDatabaseHas('staff_notifications', ['user_id' => $manager->id, 'type' => 'task_escalated', 'lead_id' => $lead->id]);
        $this->getJson('/api/v1/tasks?status=escalated')->assertOk()->assertJsonPath('data.0.can_escalate', false);
        $this->patchJson("/api/v1/tasks/{$task->id}", ['status' => 'completed', 'remarks' => 'Driver reached.'])
            ->assertOk()->assertJsonPath('data.status', 'completed');

        $this->getJson('/api/v1/tasks?status=escalated')->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $task->id)
            ->assertJsonPath('data.0.status', 'completed')
            ->assertJsonPath('data.0.can_escalate', false);
        $this->getJson('/api/v1/tasks?status=open')->assertOk()->assertJsonPath('meta.total', 0);

        $this->actingAs($manager, 'web')->get(route('admin.tasks.index', ['status' => 'escalated']))
            ->assertOk()->assertSeeText('Driver reached.')
            ->assertViewHas('taskSummary', ['pending' => 0, 'delayed' => 0, 'completed' => 1, 'escalated' => 1]);
    }

    public function test_d1_notifies_salesperson_and_d2_escalates_to_assigned_manager_with_audit_history(): void
    {
        config(['udo.follow_up_automation.minutes.new_lead' => 60]);

        $managerA = $this->staff(StaffRole::Manager, '9876570021', 'Esc Manager A');
        $otherManager = $this->staff(StaffRole::Manager, '9876570022', 'Esc Manager B');
        $sellerA = $this->staff(StaffRole::Salesperson, '9876570023', 'Esc Seller A', $managerA->id);
        $lead = $this->lead($sellerA, '9876570024', 'Esc Lead');

        app(FollowUpTasks::class)->assignForEvent($lead, FollowUpTrigger::NewLead);
        $task = FollowUpTask::where('lead_id', $lead->id)->sole();
        $this->assertSame($managerA->id, $task->manager_id);

        // Simulate D+1 reached cleanly.
        $task->update(['due_at' => now('UTC')->subDays(1)->subMinutes(10)]);
        app(FollowUpTasks::class)->sendDueAlerts(1440, 2880);

        $task->refresh();
        $this->assertNotNull($task->reminded_at);
        $this->assertNull($task->escalated_at);
        $this->assertDatabaseHas('staff_notifications', ['user_id' => $sellerA->id, 'type' => 'task_d1', 'lead_id' => $lead->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'follow_up.reminded', 'record_id' => $task->id]);

        // Simulate D+2 reached cleanly.
        $task->update(['due_at' => now('UTC')->subDays(2)->subMinutes(10)]);
        app(FollowUpTasks::class)->sendDueAlerts(1440, 2880);

        $task->refresh();
        $this->assertNotNull($task->escalated_at);
        $this->assertSame('d2', $task->escalation_trigger);
        $this->assertDatabaseHas('staff_notifications', ['user_id' => $managerA->id, 'type' => 'task_escalated', 'lead_id' => $lead->id]);
        $this->assertDatabaseMissing('staff_notifications', ['user_id' => $otherManager->id, 'type' => 'task_escalated']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'follow_up.escalated', 'record_id' => $task->id]);
    }

    #[TestWith([2, null, true])]
    #[TestWith([2, 'Needs cleaner showroom', true])]
    #[TestWith([5, 'The handover was terrible', true])]
    #[TestWith([5, 'Negative feedback about the handover', true])]
    #[TestWith([5, 'Helpful salesperson', false])]
    public function test_feedback_alert_notifies_salespersons_assigned_manager_and_admins_without_cross_team_leak(int $rating, ?string $review, bool $alert): void
    {
        Queue::fake();
        config([
            'udo.whatsapp_documented_journey' => true,
            'udo.whatsapp_feedback_alert_below' => 3,
            'udo.negative_feedback_terms' => ['terrible'],
        ]);

        $admin = $this->staff(StaffRole::Admin, '9876570031', 'Alert Admin');
        $managerA = $this->staff(StaffRole::Manager, '9876570032', 'Alert Manager A');
        $managerB = $this->staff(StaffRole::Manager, '9876570033', 'Alert Manager B');
        $seller = $this->staff(StaffRole::Salesperson, '9876570034', 'Alert Seller', $managerA->id);

        $lead = $this->lead($seller, '9876570035', 'Low Rating Driver');
        $text = ConsentText::create(['version' => 'mgr-v1', 'purpose' => 'Updates', 'controller_name' => 'CAI', 'body' => 'Terms', 'active' => true]);
        $consent = $lead->consents()->create(['consent_text_id' => $text->id, 'purpose' => 'Updates', 'text_version' => 'mgr-v1', 'channel' => 'qr_form', 'granted_at' => now('UTC')->subHour()]);
        $drive = TestDrive::create([
            'lead_id' => $lead->id,
            'booked_at' => now('UTC')->subMinutes(30),
            'attendance' => 'attended',
            'attended_at' => now('UTC')->subMinutes(10),
        ]);
        $prompt = $lead->messageLogs()->create([
            'direction' => 'out',
            'message_type' => 'session_text',
            'template_name' => TemplateRegistry::TEST_DRIVE_FEEDBACK,
            'provider_id' => 'wamid.fb.prompt.mgr',
            'status' => 'delivered',
            'sent_at' => now('UTC')->subMinutes(5),
            'payload_redacted' => [
                'logical_template' => TemplateRegistry::TEST_DRIVE_FEEDBACK,
                'consent_id' => $consent->id,
                'feedback_drive_id' => $drive->id,
            ],
        ]);

        $handler = app(InboundMessageHandler::class);
        $reply = ['text' => trim("FEEDBACK {$rating} {$review}"), 'reply_to' => $prompt->provider_id];
        $outcome = $handler->handle(
            'wamid.fb.reply.mgr',
            $lead->wa_number,
            'text',
            $reply,
            CarbonImmutable::now('UTC'),
        );
        $this->assertSame('test_drive_feedback_recorded', $outcome);
        $this->assertSame('duplicate_provider_id', $handler->handle('wamid.fb.reply.mgr', $lead->wa_number, 'text', $reply, CarbonImmutable::now('UTC')));
        $this->assertSame($rating, $drive->fresh()->feedback_rating);
        $this->assertSame($review, $drive->fresh()->feedback_text);

        if ($alert) {
            $this->assertDatabaseHas('staff_notifications', ['user_id' => $managerA->id, 'type' => 'low_test_drive_rating', 'test_drive_id' => $drive->id]);
            $this->assertDatabaseHas('staff_notifications', ['user_id' => $admin->id, 'type' => 'low_test_drive_rating', 'test_drive_id' => $drive->id]);
        }
        $this->assertDatabaseMissing('staff_notifications', ['user_id' => $managerB->id, 'type' => 'low_test_drive_rating']);
        $this->assertSame($alert ? 2 : 0, StaffNotification::where('test_drive_id', $drive->id)->where('type', 'low_test_drive_rating')->count());
    }

    public function test_manager_migration_blocks_destructive_rollback_when_manager_records_exist_and_resumes_safely(): void
    {
        $manager = $this->staff(StaffRole::Manager, '9876570041', 'Protected Manager');

        try {
            Artisan::call('migrate:rollback', ['--step' => 1]);
            $this->fail('Rollback must fail when manager role records exist.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('manager', $e->getMessage());
        }

        // Remove manager history on isolated test DB and confirm clean rollback + re-migrate.
        User::whereKey($manager->id)->delete();
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--step' => 1]));
        $this->assertSame(0, Artisan::call('migrate'));
        $this->assertSame(0, Artisan::call('migrate'));
    }

    public function test_dashboard_booking_and_referral_drilldowns_match_the_filtered_counts(): void
    {
        $this->freezeTime();
        $admin = $this->staff(StaffRole::Admin, '9876570160', 'Dashboard Admin');
        $manager = $this->staff(StaffRole::Manager, '9876570161', 'Dashboard Manager');
        $seller = $this->staff(StaffRole::Salesperson, '9876570162', 'Team Sales', $manager->id);
        $outside = $this->staff(StaffRole::Salesperson, '9876570163', 'Outside Sales');
        $referrer = $this->lead($seller, '9876570164', 'Referrer');
        $retail = $this->lead($seller, '9876570165', 'Booked then retail');
        $other = $this->lead($outside, '9876570166', 'Outside retail');
        foreach ([$retail, $other] as $lead) {
            $lead->forceFill(['status' => LeadStatus::Purchased, 'classification' => LeadClassification::Retail, 'source' => 'referral'])->save();
            AuditLog::record($admin, $lead, ['classification' => 'T'], ['classification' => 'B'], action: 'lead.classification');
            Purchase::create(['lead_id' => $lead->id, 'verified_by' => $admin->id, 'verified_at' => now('UTC')]);
            Referral::create([
                'referred_lead_id' => $lead->id, 'referrer_lead_id' => $referrer->id,
                'number_hash' => hash('sha256', $lead->wa_number), 'status' => 'accepted',
            ]);
        }
        $filters = ['stand_id' => $retail->stand_id, 'classification' => 'R'];
        foreach ([$admin, $manager] as $viewer) {
            $scope = $viewer->is($admin) ? $filters + ['salesperson_id' => $seller->id] : $filters;
            $dashboard = $this->actingAs($viewer, 'web')->get(route('dashboard', $scope + ['range' => 'today']))->assertOk();
            $drilldown = $dashboard->viewData('leadDrilldownFilters');
            $this->assertSame(now('Asia/Kolkata')->toDateString(), $drilldown['from']);
            $this->assertSame($drilldown['from'], $drilldown['to']);
            $this->assertEquals($scope, array_diff_key($drilldown, ['from' => null, 'to' => null]));
            foreach ([
                'vehicle_bookings' => 'vehicle_bookings', 'retail_conversions' => 'purchased_count',
                'referral_leads' => 'total_referrals', 'referral_conversions' => 'referral_conversions',
            ] as $metric => $stat) {
                $url = route('admin.leads.index', ['dashboard_metric' => $metric, ...$drilldown]);
                $dashboard->assertSee($url);
                $rows = $this->get($url)->assertOk()->viewData('leads');
                $this->assertSame(1, $dashboard->viewData('stats')[$stat]);
                $this->assertSame([$retail->id], $rows->pluck('id')->all());
            }
        }
    }

    public function test_dashboard_counts_a_vehicle_booking_on_its_recorded_transition_date(): void
    {
        $enquiryDay = CarbonImmutable::parse('2026-12-01 12:00', 'Asia/Kolkata')->utc();
        $bookingDay = CarbonImmutable::parse('2026-12-05 00:00', 'Asia/Kolkata')->utc();
        $this->travelTo($enquiryDay);
        $admin = $this->staff(StaffRole::Admin, '9876570200', 'Bookings Admin');
        $seller = $this->staff(StaffRole::Salesperson, '9876570201', 'Bookings Sales');
        $lead = $this->lead($seller, '9876570202', 'Booked after enquiry');
        $legacy = $this->lead($seller, '9876570203', 'Booking without dated history');
        $legacy->update(['classification' => LeadClassification::Booked]);

        $this->travelTo($bookingDay);
        $lead->update(['classification' => LeadClassification::Booked]);
        AuditLog::record($admin, $lead, ['classification' => 'E'], ['classification' => 'B'], action: 'lead.classification');

        $this->actingAs($admin, 'web');
        foreach (['2026-12-01' => [], '2026-12-05' => [$lead->id]] as $date => $ids) {
            $this->get(route('admin.leads.index', [
                'dashboard_metric' => 'vehicle_bookings', 'from' => $date, 'to' => $date,
            ]))->assertOk()->assertViewHas('leads', fn ($rows) => $rows->pluck('id')->all() === $ids);
        }

        $today = $this->get(route('dashboard', ['range' => 'today']))->assertOk();
        $this->assertSame(1, $today->viewData('stats')['vehicle_bookings']);
        $all = $this->get(route('dashboard', ['range' => 'all']))->assertOk();
        $this->assertSame(2, $all->viewData('stats')['vehicle_bookings']);
    }

    public function test_dashboard_trend_follows_the_selected_india_date_range(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20 00:01', 'Asia/Kolkata')->utc());
        $admin = $this->staff(StaffRole::Admin, '9876570204', 'Trend Admin');
        $seller = $this->staff(StaffRole::Salesperson, '9876570205', 'Trend Sales');
        $this->lead($seller, '9876570206', 'Older enquiry')->forceFill([
            'created_at' => CarbonImmutable::parse('2026-10-01 00:00', 'Asia/Kolkata')->utc(),
        ])->save();
        $this->lead($seller, '9876570207', 'Previous India day')->forceFill([
            'created_at' => now('UTC')->subMinutes(2),
        ])->save();
        $lead = $this->lead($seller, '9876570208', 'Current India day');
        $lead->testDrives()->create(['booked_at' => now('UTC')]);

        $this->actingAs($admin, 'web');
        foreach ([
            'today' => ['20 Dec', 1, 1],
            '7d' => ['14 Dec', 7, 2],
            '30d' => ['21 Nov', 30, 2],
            'all' => ['Oct 2026', 3, 3],
        ] as $range => [$firstLabel, $points, $enquiries]) {
            $response = $this->get(route('dashboard', ['range' => $range, 'salesperson_id' => $seller->id]))->assertOk();
            $series = collect($response->viewData('trendSeries'));
            $this->assertCount($points, $series);
            $this->assertSame($firstLabel, $series->first()['label']);
            $this->assertSame($enquiries, $series->sum('leads'));
            $this->assertSame($response->viewData('stats')['total_leads'], $series->sum('leads'));
            $this->assertSame(1, $series->sum('drives'));
            $this->assertSame($response->viewData('stats')['test_drives_booked'], $series->sum('drives'));
        }
    }

    public function test_dashboard_salesperson_counts_actual_test_drive_bookings_and_separates_requests(): void
    {
        $now = CarbonImmutable::parse('2026-12-20 00:01', 'Asia/Kolkata')->utc();
        $this->travelTo($now);
        $manager = $this->staff(StaffRole::Manager, '9876570209', 'Performance Manager');
        $seller = $this->staff(StaffRole::Salesperson, '9876570210', 'Team Performance Sales', $manager->id);
        $outside = $this->staff(StaffRole::Salesperson, '9876570211', 'Outside Performance Sales');
        $older = $this->lead($seller, '9876570212', 'Older enquiry booked today');
        $older->forceFill(['status' => LeadStatus::TestDriveScheduled, 'created_at' => $now->subWeek()])->save();
        $showroom = Showroom::create(['name' => 'Performance Showroom', 'address' => 'Test address', 'active' => true]);
        $slot = ['showroom_id' => $showroom->id, 'date' => '2026-12-22', 'time_slot' => '11:00'];
        $older->testDrives()->create($slot + ['booked_at' => $now->subMinutes(2), 'attendance' => 'no_show']);
        $older->testDrives()->create($slot + ['booked_at' => $now]);
        $request = $this->lead($seller, '9876570213', 'Unscheduled request');
        $request->update(['status' => LeadStatus::TestDriveRequested]);
        $request->testDrives()->create(['booked_at' => $now]);
        $purchased = $this->lead($seller, '9876570214', 'Purchased without a drive');
        $purchased->update(['status' => LeadStatus::Purchased]);
        $outsideLead = $this->lead($outside, '9876570215', 'Outside team appointment');
        $outsideLead->testDrives()->create($slot + ['booked_at' => $now]);

        $this->actingAs($manager, 'web');
        $today = $this->get(route('dashboard', [
            'range' => 'today', 'stand_id' => $older->stand_id, 'salesperson_id' => $seller->id, 'classification' => 'E',
        ]))->assertOk();
        $this->assertSame([$seller->id => 1], $today->viewData('topSalespeople')->pluck('booked_count', 'id')->all());
        $this->assertSame(2, $today->viewData('stats')['total_leads']);
        $todaySlices = collect($today->viewData('statusSlices'))->pluck('count', 'label');
        $this->assertSame(1, $todaySlices['Test Drive Requested']);
        $this->assertSame(0, $todaySlices['Test Drive Booked']);
        $analyticsUrl = route('admin.analytics', [
            'from' => '2026-12-20', 'to' => '2026-12-20', 'stand_id' => $older->stand_id,
            'salesperson_id' => $seller->id, 'classification' => 'E',
        ]);
        $today->assertSee($analyticsUrl.'#salesperson-performance');
        $analytics = $this->get($analyticsUrl)->assertOk();
        $this->assertSame([$seller->id => 1], $analytics->viewData('people')->pluck('booked_count', 'id')->all());
        $this->assertSame(1, $analytics->viewData('standPerformance')->first()->booked_count);

        $all = $this->get(route('dashboard', ['range' => 'all']))->assertOk();
        $this->assertSame(2, $all->viewData('topSalespeople')->first()->booked_count);
        $analytics = $this->get(route('admin.analytics'))->assertOk();
        $this->assertSame(2, $analytics->viewData('people')->first()->booked_count);
        $this->assertSame(2, $analytics->viewData('standPerformance')->first()->booked_count);
        $allSlices = collect($all->viewData('statusSlices'))->pluck('count', 'label');
        $this->assertSame(1, $allSlices['Test Drive Booked']);
        $this->assertSame($all->viewData('stats')['total_leads'], $allSlices->sum());
    }

    public function test_today_pending_tasks_and_escalation_drilldowns_share_the_ist_date_range(): void
    {
        $start = CarbonImmutable::parse('2026-12-20 00:00', 'Asia/Kolkata')->utc();
        $this->travelTo($start->addHour());
        $admin = $this->staff(StaffRole::Admin, '9876570216', 'Task Admin');
        $seller = $this->staff(StaffRole::Salesperson, '9876570217', 'Task Sales');
        $lead = $this->lead($seller, '9876570218', 'Tasks in the date range');

        foreach ([
            'Before today' => $start->subSecond(),
            'First second today' => $start,
            'Last second today' => $start->addDay()->subSecond(),
            'First second tomorrow' => $start->addDay(),
        ] as $subject => $dueAt) {
            FollowUpTask::create([
                'lead_id' => $lead->id, 'salesperson_id' => $seller->id,
                'subject' => $subject, 'status' => 'pending', 'due_at' => $dueAt,
                'reminded_at' => $start, 'escalated_at' => $start, 'escalation_trigger' => 'd2',
            ]);
        }
        FollowUpTask::create([
            'lead_id' => $lead->id, 'salesperson_id' => $seller->id,
            'subject' => 'Unscheduled today', 'status' => 'delayed',
        ]);
        $lead->whatsappFollowUpTasks()->create(['assigned_staff_id' => $seller->id, 'purpose' => 'purchase_interest']);
        $lead->whatsappFollowUpTasks()->create(['assigned_staff_id' => $seller->id, 'purpose' => 'finance_assistance'])
            ->forceFill(['created_at' => $start->addDay()])->save();

        $filters = ['salesperson_id' => $seller->id, 'stand_id' => $lead->stand_id];
        $dashboard = $this->actingAs($admin, 'web')->get(route('dashboard', ['range' => 'today', ...$filters]))->assertOk();
        foreach (['open' => ['pending_tasks', 4], 'd1' => ['d1_tasks', 2], 'd2' => ['d2_tasks', 2]] as $status => [$metric, $expected]) {
            $this->assertSame($expected, $dashboard->viewData('stats')[$metric]);
            $url = route('admin.tasks.index', ['status' => $status, ...$dashboard->viewData('leadDrilldownFilters')]);
            $dashboard->assertSee($url);
            $page = $this->get($url)->assertOk()
                ->assertSee('First second today')->assertSee('Last second today')
                ->assertDontSee('Before today')->assertDontSee('First second tomorrow');
            $this->assertSame($expected, $page->viewData('tasks')->total() + $page->viewData('whatsappTasks')->total());
        }
        $this->get(route('admin.tasks.index', ['status' => 'open', 'from' => '2026-12-20', 'to' => '2026-12-20', ...$filters]))
            ->assertOk()->assertSee('Unscheduled today');
        $this->get(route('admin.tasks.index', ['status' => 'open', 'from' => '2026-12-21', ...$filters]))
            ->assertOk()->assertSee('First second tomorrow');
        foreach (['7d' => 5, '30d' => 5, 'all' => 7] as $range => $expected) {
            $this->get(route('dashboard', ['range' => $range, ...$filters]))->assertOk()
                ->assertViewHas('stats', fn (array $stats) => $stats['pending_tasks'] === $expected);
        }
    }

    public function test_retail_conversion_reports_use_purchase_verification_date_in_india_time(): void
    {
        $startOfDay = CarbonImmutable::parse('2026-12-20 00:00:00', 'Asia/Kolkata')->utc();
        $this->travelTo($startOfDay->addHour());
        $admin = $this->staff(StaffRole::Admin, '9876570180', 'Retail Admin');
        $seller = $this->staff(StaffRole::Salesperson, '9876570181', 'Retail Sales');
        $convertedToday = $this->lead($seller, '9876570182', 'Converted today');
        $convertedYesterday = $this->lead($seller, '9876570183', 'Converted yesterday');
        $classificationOnly = $this->lead($seller, '9876570184', 'Retail classification only');
        $classificationOnly->update(['classification' => LeadClassification::Retail]);

        foreach ([[$convertedToday, $startOfDay], [$convertedYesterday, $startOfDay->subSecond()]] as [$lead, $verifiedAt]) {
            $lead->forceFill([
                'status' => LeadStatus::Purchased,
                'classification' => LeadClassification::Retail,
                'created_at' => $startOfDay->subMonth(),
            ])->save();
            Purchase::create(['lead_id' => $lead->id, 'verified_by' => $admin->id, 'verified_at' => $verifiedAt]);
        }

        $scope = ['stand_id' => $convertedToday->stand_id, 'salesperson_id' => $seller->id, 'classification' => 'R'];
        $dashboard = $this->actingAs($admin, 'web')->get(route('dashboard', $scope + ['range' => 'today']))->assertOk();
        $this->assertSame(1, $dashboard->viewData('stats')['purchased_count']);
        $this->assertSame(1, $dashboard->viewData('stats')['total_leads']);

        $drilldown = route('admin.leads.index', ['dashboard_metric' => 'retail_conversions', 'from' => '2026-12-20', 'to' => '2026-12-20', ...$scope]);
        $dashboard->assertSee($drilldown);
        $this->get($drilldown)->assertOk()
            ->assertViewHas('leads', fn ($leads) => $leads->pluck('id')->all() === [$convertedToday->id]);

        $analytics = $this->get(route('admin.analytics', $scope + ['from' => '2026-12-20', 'to' => '2026-12-20']))->assertOk();
        $this->assertSame(1, $analytics->viewData('people')->first()->purchased_count);
        $this->assertSame(1, $analytics->viewData('standPerformance')->first()->purchased_count);
    }

    public function test_todays_leads_drilldown_preserves_all_filters_and_uses_india_midnight(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-19 19:00:00', 'UTC'));
        $admin = $this->staff(StaffRole::Admin, '9876570170', 'Dashboard Admin');
        $seller = $this->staff(StaffRole::Salesperson, '9876570171', 'Assigned Sales');
        $otherSeller = $this->staff(StaffRole::Salesperson, '9876570172', 'Other Sales');
        $matching = $this->lead($seller, '9876570173', 'Current India day');
        $this->lead($seller, '9876570174', 'Previous India day')
            ->forceFill(['created_at' => CarbonImmutable::parse('2026-12-19 18:29:59', 'UTC')])->save();
        $this->lead($seller, '9876570175', 'Next India day')
            ->forceFill(['created_at' => CarbonImmutable::parse('2026-12-20 18:30:00', 'UTC')])->save();
        $this->lead($otherSeller, '9876570176', 'Other salesperson');
        $this->lead($seller, '9876570177', 'Other classification')
            ->update(['classification' => LeadClassification::Booked]);
        $otherStand = AutoStand::create(['name' => 'Other stand', 'locality' => 'North', 'auto_count' => 10, 'active' => true]);
        $this->lead($seller, '9876570178', 'Different stand')->update(['stand_id' => $otherStand->id]);

        $filters = ['stand_id' => $matching->stand_id, 'salesperson_id' => $seller->id, 'classification' => 'E'];
        $drilldown = route('admin.leads.index', $filters + ['from' => '2026-12-20', 'to' => '2026-12-20']);
        $dashboard = $this->actingAs($admin, 'web')->get(route('dashboard', $filters + ['range' => 'all']))
            ->assertOk()->assertSee($drilldown)->assertSee('Test Drive Booked Date (IST)');

        $this->assertSame(1, $dashboard->viewData('stats')['today_leads']);
        $this->get($drilldown)->assertOk()
            ->assertViewHas('leads', fn ($leads) => $leads->pluck('id')->all() === [$matching->id]);
    }

    private function staff(StaffRole $role, string $number, string $name, ?int $managerId = null): User
    {
        return User::create([
            'name' => $name,
            'mobile' => '+91'.$number,
            'role' => $role,
            'manager_id' => $managerId,
            'active' => true,
            'password' => Hash::make('Password1234'),
        ]);
    }

    private function lead(User $seller, string $number, string $name): Lead
    {
        $stand = AutoStand::firstOrCreate(['name' => 'Manager Test Stand'], ['locality' => 'Central', 'auto_count' => 10, 'active' => true]);

        return Lead::create([
            'name' => $name,
            'wa_number' => '+91'.$number,
            'source' => 'manual',
            'stand_id' => $stand->id,
            'salesperson_id' => $seller->id,
            'status' => LeadStatus::New,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);
    }
}
