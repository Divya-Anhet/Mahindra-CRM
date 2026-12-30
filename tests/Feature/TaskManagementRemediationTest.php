<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\StaffNotification;
use App\Models\Suppression;
use App\Models\User;
use App\Services\CustomerAllocations;
use App\Services\FollowUpTasks;
use App\Services\LeadCaptureService;
use App\Support\MobileNumber;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class TaskManagementRemediationTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    public function test_open_callback_follows_reallocation_and_is_visible_to_the_new_salesperson(): void
    {
        $former = $this->staff(StaffRole::Salesperson);
        $current = $this->staff(StaffRole::Salesperson);
        $admin = $this->staff(StaffRole::Admin);
        $lead = $this->lead($former);
        $customer = Customer::updateOrCreate(['mobile' => $lead->wa_number], [
            'lead_id' => $lead->id, 'name' => $lead->name, 'source' => 'import', 'salesperson_id' => $former->id,
        ]);
        $tasks = app(FollowUpTasks::class);
        $completed = $tasks->requestFromCustomer($lead);
        $tasks->update($completed, $former, ['status' => 'completed', 'remarks' => 'Called the customer.']);
        $open = $tasks->requestFromCustomer($lead);
        $manual = $tasks->assign($lead, $admin, ['subject' => 'Manual task', 'due_at' => '2026-12-31T13:00']);

        app(CustomerAllocations::class)->allocate([$customer->id], $current, CarbonImmutable::today('Asia/Kolkata'), $admin);
        $this->assertSame($current->id, $open->fresh()->salesperson_id);
        $this->assertSame($open->id, $tasks->requestFromCustomer($lead)->id);
        $this->assertSame($former->id, $manual->fresh()->salesperson_id);
        $this->assertSame($former->id, $completed->fresh()->salesperson_id);
        $this->assertSame('completed', $completed->fresh()->status);
        $this->assertDatabaseHas('staff_notifications', ['type' => 'task_assigned', 'user_id' => $current->id, 'lead_id' => $lead->id]);
        $this->assertSame(3, $lead->followUpTasks()->count());
        app(CustomerAllocations::class)->allocate([$customer->id], $former, CarbonImmutable::today('Asia/Kolkata'), $admin);
        app(CustomerAllocations::class)->allocate([$customer->id], $current, CarbonImmutable::today('Asia/Kolkata'), $admin);
        $this->assertDatabaseCount('follow_up_tasks', 3);
        $this->assertSame(2, StaffNotification::where('user_id', $current->id)->where('type', 'task_assigned')->count());

        $this->actingAs($admin, 'web')->get(route('admin.tasks.index', ['salesperson_id' => $current->id]))
            ->assertOk()->assertSeeText('Customer asked for a follow-up')->assertDontSeeText('Manual task');
        Sanctum::actingAs($current);
        $this->getJson('/api/v1/tasks?status=open')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $open->id);
        Sanctum::actingAs($former);
        $this->getJson('/api/v1/tasks?status=open')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $manual->id);
    }

    public function test_lost_lead_gets_no_callback_promise_from_either_website_entry_point(): void
    {
        $seller = $this->staff(StaffRole::Salesperson);
        $lead = $this->lead($seller);
        $lead->update(['status' => LeadStatus::Lost]);
        $this->configureWebsiteSales($seller);
        $input = ['name' => $lead->name, 'wa_number' => $lead->wa_number, 'phone_contact_requested' => true, 'submission_key' => (string) Str::uuid()];

        $this->post(route('public.assistance.sales'), $input)->assertRedirect(route('public.assistance'))
            ->assertSessionMissing('sales_enquiry_received')->assertSessionHas('sales_enquiry_unavailable');
        $this->get(route('public.assistance'))->assertOk()->assertDontSeeText('Sales will call shortly.');
        $this->postJson(route('public.assistance.chat'), ['action' => 'submit_sales_enquiry', ...$input])
            ->assertOk()->assertJsonPath('data.messages.0', 'We could not arrange a sales callback from this request.');
        $this->assertSame(0, $lead->followUpTasks()->count());
        $this->assertSame(LeadStatus::Lost, $lead->fresh()->status);
    }

    public function test_website_promises_callback_only_when_an_actionable_task_exists(): void
    {
        $seller = $this->staff(StaffRole::Salesperson);
        $this->configureWebsiteSales($seller);
        $input = ['name' => 'Website enquiry', 'wa_number' => '+919876500005', 'phone_contact_requested' => true, 'submission_key' => (string) Str::uuid()];

        $this->postJson(route('public.assistance.chat'), ['action' => 'submit_sales_enquiry', ...$input])
            ->assertOk()->assertJsonPath('data.messages.0', 'Sales will call shortly.');
        $lead = Lead::where('wa_number', $input['wa_number'])->sole();
        $task = $lead->followUpTasks()->sole();
        $this->assertSame($seller->id, $task->salesperson_id);
        $this->assertNotNull($task->due_at);

        $this->post(route('public.assistance.sales'), [...$input, 'submission_key' => (string) Str::uuid()])
            ->assertSessionHas('sales_enquiry_received', 'Sales will call shortly.');
        $this->assertSame($task->id, $lead->followUpTasks()->sole()->id);

        Suppression::create(['number_hash' => MobileNumber::hashForSuppression($lead->wa_number), 'reason' => 'opt_out']);
        $this->post(route('public.assistance.sales'), [...$input, 'submission_key' => (string) Str::uuid()])
            ->assertSessionMissing('sales_enquiry_received')->assertSessionHas('sales_enquiry_unavailable');
        $this->assertSame($task->id, $lead->followUpTasks()->sole()->id);
        $this->assertSame(0, $lead->consents()->count());
    }

    public function test_website_rolls_back_new_lead_when_a_callback_task_cannot_be_assigned(): void
    {
        $seller = $this->staff(StaffRole::Salesperson);
        $this->configureWebsiteSales($seller);
        $this->mock(FollowUpTasks::class)->shouldReceive('requestFromCustomer')->once()->andReturnNull();
        $input = ['name' => 'Website enquiry', 'wa_number' => '+919876500005', 'phone_contact_requested' => true, 'submission_key' => (string) Str::uuid()];

        $this->post(route('public.assistance.sales'), $input)->assertRedirect(route('public.assistance'))
            ->assertSessionMissing('sales_enquiry_received')->assertSessionHas('sales_enquiry_unavailable');
        $this->assertDatabaseMissing('leads', ['wa_number' => $input['wa_number']]);
    }

    public function test_manager_dashboard_and_task_list_agree_for_unlinked_whatsapp_tasks(): void
    {
        $manager = $this->staff(StaffRole::Manager);
        $seller = $this->staff(StaffRole::Salesperson);
        $externalSeller = $this->staff(StaffRole::Salesperson);
        $seller->update(['manager_id' => $manager->id]);
        $lead = $this->lead($seller);
        $outsideLead = $this->lead($externalSeller, '+919876509999');

        $lead->whatsappFollowUpTasks()->create(['assigned_staff_id' => $externalSeller->id, 'purpose' => 'finance_assistance']);
        $outsideLead->whatsappFollowUpTasks()->create(['assigned_staff_id' => $externalSeller->id, 'purpose' => 'purchase_interest']);
        $this->actingAs($manager, 'web');
        $dashboard = $this->get(route('dashboard', ['range' => 'all']))->assertOk();
        $list = $this->get(route('admin.tasks.index', ['status' => 'open']))->assertOk();
        $this->assertSame(1, $list->viewData('whatsappTasks')->total());
        $this->assertSame($lead->id, $list->viewData('whatsappTasks')->first()->lead_id);
        $this->assertSame(1, $dashboard->viewData('stats')['pending_tasks']);
        $otherManager = $this->staff(StaffRole::Manager);
        $externalSeller->update(['manager_id' => $otherManager->id]);
        $this->assertSame($lead->id, $this->get(route('admin.tasks.index', ['status' => 'open']))->viewData('whatsappTasks')->first()->lead_id);
    }

    public function test_only_assigned_salesperson_can_close_customer_callback_and_status_syncs(): void
    {
        $seller = $this->staff(StaffRole::Salesperson);
        $admin = $this->staff(StaffRole::Admin);
        $manager = $this->staff(StaffRole::Manager);
        $other = $this->staff(StaffRole::Salesperson);
        $seller->update(['manager_id' => $manager->id]);
        $lead = $this->lead($seller);
        $task = app(FollowUpTasks::class)->requestFromCustomer($lead);
        $input = ['status' => 'completed', 'remarks' => 'Discussed the booking.'];

        $this->actingAs($admin, 'web')->get(route('admin.leads.show', $lead))->assertOk()
            ->assertSeeTextInOrder(['Customer asked for a follow-up', 'Pending', 'IST']);
        $this->patch(route('admin.tasks.update', $task), ['status' => 'completed'])->assertForbidden();
        $this->patch(route('admin.tasks.update', $task), $input)->assertForbidden();
        $this->actingAs($manager, 'web')->patch(route('admin.tasks.update', $task), ['status' => 'completed'])->assertForbidden();
        $this->actingAs($manager, 'web')->patch(route('admin.tasks.update', $task), $input)->assertForbidden();
        $this->actingAs($admin, 'web')->patch(route('admin.tasks.update', $task), ['status' => 'delayed', 'remarks' => 'Supervisor follow-up note.'])
            ->assertRedirect();
        Sanctum::actingAs($other);
        $this->patchJson("/api/v1/tasks/{$task->id}", ['status' => 'completed'])->assertNotFound();
        $this->patchJson("/api/v1/tasks/{$task->id}", $input)->assertNotFound();
        Sanctum::actingAs($seller);
        $this->patchJson("/api/v1/tasks/{$task->id}", [...$input, 'remarks' => ' '])
            ->assertUnprocessable()->assertJsonValidationErrors('remarks');
        $this->patchJson("/api/v1/tasks/{$task->id}", $input)->assertOk()
            ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.remarks', $input['remarks']);
        $this->actingAs($admin, 'web')->patch(route('admin.tasks.update', $task), ['status' => 'pending', 'remarks' => 'Attempted reopen'])
            ->assertForbidden();
        $this->actingAs($manager, 'web')->patch(route('admin.tasks.update', $task), ['status' => 'delayed', 'remarks' => 'Attempted reopen'])
            ->assertForbidden();
        $this->assertSame('completed', $task->fresh()->status);
        $this->assertSame($input['remarks'], $task->fresh()->remarks);
        $this->actingAs($admin, 'web')->get(route('admin.leads.show', $lead))->assertOk()
            ->assertSeeTextInOrder(['Customer asked for a follow-up', 'Completed', 'IST']);
        $this->assertSame('completed', $this->get(route('admin.tasks.index'))->viewData('tasks')->firstWhere('id', $task->id)->status);

        $manual = app(FollowUpTasks::class)->assign($lead, $admin, ['subject' => 'Admin manual follow-up', 'due_at' => '2026-12-31T13:00']);
        $this->actingAs($admin, 'web')->patch(route('admin.tasks.update', $manual), ['status' => 'completed'])
            ->assertRedirect();
        $this->assertSame('completed', $manual->fresh()->status);

        $inactiveTask = app(FollowUpTasks::class)->requestFromCustomer($lead);
        $seller->update(['active' => false]);
        Sanctum::actingAs($seller->fresh());
        $this->patchJson("/api/v1/tasks/{$inactiveTask->id}", $input)->assertUnauthorized();
        try {
            app(FollowUpTasks::class)->update($inactiveTask, $seller->fresh(), $input);
            $this->fail('Inactive salesperson must not close a customer-requested follow-up.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame('pending', $inactiveTask->fresh()->status);
    }

    public function test_open_callback_reassignment_succeeds_even_when_lead_owner_already_matches_new_customer_owner(): void
    {
        $former = $this->staff(StaffRole::Salesperson);
        $current = $this->staff(StaffRole::Salesperson);
        $admin = $this->staff(StaffRole::Admin);
        $lead = $this->lead($current);
        $customer = Customer::updateOrCreate(['mobile' => $lead->wa_number], [
            'lead_id' => $lead->id, 'name' => $lead->name, 'source' => 'import', 'salesperson_id' => $former->id,
        ]);
        $task = app(FollowUpTasks::class)->requestFromCustomer($lead);
        $this->assertSame($former->id, $task->salesperson_id);

        app(CustomerAllocations::class)->allocate([$customer->id], $current, CarbonImmutable::today('Asia/Kolkata'), $admin);

        $this->assertSame($current->id, $task->fresh()->salesperson_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'follow_up.reassigned', 'record_id' => $task->id]);
    }

    public function test_whatsapp_chat_sales_capture_rolls_back_when_callback_task_cannot_be_assigned(): void
    {
        $seller = $this->staff(StaffRole::Salesperson);
        $this->mock(FollowUpTasks::class)->shouldReceive('requestFromCustomer')->once()->andReturnNull();
        $input = ['name' => 'WhatsApp enquiry', 'wa_number' => '+919876500009', 'submission_key' => (string) Str::uuid()];

        $this->expectException(ConflictHttpException::class);
        try {
            app(LeadCaptureService::class)->captureChatSalesEnquiry($seller, $input);
        } finally {
            $this->assertDatabaseMissing('leads', ['wa_number' => $input['wa_number']]);
        }
    }

    public function test_mobile_task_filters_use_ist_deadlines_independently_of_assignment_time(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-29 18:29:00', 'UTC'));
        $seller = $this->staff(StaffRole::Salesperson);
        $admin = $this->staff(StaffRole::Admin);
        $lead = $this->lead($seller);
        $task = app(FollowUpTasks::class)->assign($lead, $admin, ['subject' => 'After midnight', 'due_at' => '2026-12-30T00:00']);

        Sanctum::actingAs($seller);
        $this->getJson('/api/v1/tasks?status=today')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/tasks?status=open')->assertOk()->assertJsonPath('data.0.id', $task->id);
        $this->getJson('/api/v1/tasks?status=overdue')->assertOk()->assertJsonPath('meta.total', 0);

        $this->travelTo(CarbonImmutable::parse('2026-12-29 18:31:00', 'UTC'));
        $this->getJson('/api/v1/tasks?status=today')->assertOk()->assertJsonPath('data.0.id', $task->id);
        $this->getJson('/api/v1/tasks?status=overdue')->assertOk()->assertJsonPath('data.0.id', $task->id);

        $this->patchJson("/api/v1/tasks/{$task->id}", ['status' => 'completed'])->assertOk();
        $this->getJson('/api/v1/tasks?status=completed')->assertOk()->assertJsonPath('data.0.id', $task->id);
        $this->getJson('/api/v1/tasks?status=overdue')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_unscheduled_follow_up_is_labelled_on_lead_details(): void
    {
        $seller = $this->staff(StaffRole::Salesperson);
        $admin = $this->staff(StaffRole::Admin);
        $lead = $this->lead($seller);
        $lead->followUpTasks()->create(['salesperson_id' => $seller->id, 'subject' => 'Unscheduled task', 'status' => 'pending']);

        $this->actingAs($admin, 'web')->get(route('admin.leads.show', $lead))
            ->assertOk()->assertSeeTextInOrder(['Unscheduled task', 'Pending', 'No due date', $seller->name]);
        $this->actingAs($admin, 'web')->get(route('admin.tasks.index'))
            ->assertOk()->assertSeeTextInOrder(['Unscheduled task', $seller->name, 'No due date']);
    }

    private function configureWebsiteSales(User $seller): void
    {
        config(['udo.chatbot.enabled' => true, 'udo.website_sales_assignee_id' => $seller->id, 'udo.website_sales_notice' => 'Sales will call shortly.']);
    }

    private function staff(StaffRole $role): User
    {
        return User::create(['name' => 'Audit '.$role->value, 'mobile' => '+91900000'.(1000 + User::count()), 'role' => $role, 'active' => true]);
    }

    private function lead(User $seller, string $number = '+919876500005'): Lead
    {
        return Lead::create([
            'name' => 'Synthetic customer', 'wa_number' => $number, 'language' => 'en', 'source' => 'qr',
            'salesperson_id' => $seller->id, 'status' => LeadStatus::New,
            'submission_key' => (string) Str::uuid(), 'last_activity_at' => now(),
        ]);
    }
}
