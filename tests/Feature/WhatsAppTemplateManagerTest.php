<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppTemplateManagerTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private User $admin;

    private User $manager;

    private User $salesperson;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::create([
            'name' => 'Template Admin',
            'mobile' => '+919000001001',
            'role' => StaffRole::Admin,
            'active' => true,
        ]);
        $this->manager = User::create([
            'name' => 'Template Manager',
            'mobile' => '+919000001002',
            'role' => StaffRole::Manager,
            'active' => true,
        ]);
        $this->salesperson = User::create([
            'name' => 'Template Seller',
            'mobile' => '+919000001003',
            'role' => StaffRole::Salesperson,
            'active' => true,
        ]);
    }

    private function enableCloudMeta(): void
    {
        config([
            'udo.whatsapp_driver' => 'cloud',
            'udo.whatsapp_waba_id' => '1103485782762672',
            'udo.whatsapp_phone_number_id' => '1548524248346347',
            'udo.whatsapp_graph_version' => 'v25.0',
            'udo.whatsapp_access_token' => 'test-meta-token',
        ]);
    }

    public function test_fake_driver_renders_manual_mapping_without_making_meta_requests(): void
    {
        Http::preventStrayRequests();

        $this->actingAs($this->admin, 'web')
            ->get(route('admin.settings.message-templates'))
            ->assertOk()
            ->assertSeeText('Message template mapping')
            ->assertDontSeeText('Sync from Meta');
    }

    public function test_only_admins_can_access_or_mutate_whatsapp_templates(): void
    {
        $this->enableCloudMeta();
        Http::fake(['graph.facebook.com/*' => Http::response(['data' => []], 200)]);

        // Managers are authenticated on web but strictly forbidden (403) from template CRUD.
        $this->actingAs($this->manager, 'web')->get(route('admin.settings.message-templates'))->assertForbidden();
        $this->actingAs($this->manager, 'web')->post(route('admin.settings.message-templates.sync'))->assertForbidden();
        $this->actingAs($this->manager, 'web')->post(route('admin.settings.message-templates.store'), [
            'title' => 'Offer',
            'language' => 'en_US',
            'category' => 'MARKETING',
            'body' => 'Hello customer, check our UDO offer.',
        ])->assertForbidden();
        $this->actingAs($this->manager, 'web')->post(route('admin.settings.message-templates.assign'), [
            'purpose' => 'bulk_campaign',
            'locale' => 'en',
            'template_name' => 'mahindra_udo_offer_v1',
            'meta_language' => 'en_US',
        ])->assertForbidden();
        $this->actingAs($this->manager, 'web')->delete(route('admin.settings.message-templates.destroy', '12345'), [
            'template_name' => 'mahindra_udo_offer_v1',
            'meta_language' => 'en_US',
        ])->assertForbidden();

        // Salespeople are blocked from web admin routes altogether (redirected to login).
        $this->actingAs($this->salesperson, 'web')->get(route('admin.settings.message-templates'))->assertRedirect(route('login'));
        $this->actingAs($this->salesperson, 'web')->post(route('admin.settings.message-templates.store'), [
            'title' => 'Offer',
            'language' => 'en_US',
            'category' => 'MARKETING',
            'body' => 'Hello customer, check our UDO offer.',
        ])->assertRedirect(route('login'));
    }

    public function test_admin_lists_live_meta_templates_with_status_counts_and_active_badges(): void
    {
        $this->enableCloudMeta();
        AppSetting::singleton()->update([
            'template_map' => [
                'first_contact' => ['name' => 'mahindra_udo_welcome_v1', 'language' => 'en_US'],
            ],
        ]);

        Http::fake([
            'graph.facebook.com/v25.0/1103485782762672/message_templates*' => Http::response([
                'data' => [
                    [
                        'id' => '101',
                        'name' => 'mahindra_udo_welcome_v1',
                        'language' => 'en_US',
                        'status' => 'APPROVED',
                        'category' => 'MARKETING',
                        'parameter_format' => 'POSITIONAL',
                        'rejected_reason' => 'NONE',
                        'components' => [
                            ['type' => 'BODY', 'text' => 'Hello {{1}}, welcome to {{2}}.'],
                            ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Mahindra UDO']]],
                        ],
                    ],
                    [
                        'id' => '102',
                        'name' => 'mahindra_udo_diwali_v1',
                        'language' => 'ta',
                        'status' => 'REJECTED',
                        'category' => 'MARKETING',
                        'parameter_format' => 'POSITIONAL',
                        'rejected_reason' => 'INVALID_FORMAT',
                        'components' => [
                            ['type' => 'BODY', 'text' => 'தீபாவளி சலுகை'],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $this->actingAs($this->admin, 'web')
            ->get(route('admin.settings.message-templates'))
            ->assertOk()
            ->assertSeeText('mahindra_udo_welcome_v1')
            ->assertSeeText('Active: Welcome after QR registration')
            ->assertSeeText('Delete (In use)')
            ->assertSeeText('mahindra_udo_diwali_v1')
            ->assertSeeText('INVALID_FORMAT')
            ->assertSeeText('Sync from Meta');
    }

    public function test_admin_creates_template_with_auto_versioning_placeholder_validation_and_audit(): void
    {
        $this->enableCloudMeta();

        Http::fake([
            'graph.facebook.com/v25.0/1103485782762672/message_templates*' => Http::sequence()
                ->push(['data' => [
                    [
                        'id' => '201',
                        'name' => 'mahindra_udo_diwali_offer_v1',
                        'language' => 'en_US',
                        'status' => 'APPROVED',
                        'category' => 'MARKETING',
                        'components' => [['type' => 'BODY', 'text' => 'Old offer']],
                    ],
                ]], 200)
                ->push(['id' => '202', 'status' => 'PENDING'], 200),
        ]);

        // Missing required {{2}} placeholder for first_contact is rejected before calling Meta.
        $this->actingAs($this->admin, 'web')
            ->from(route('admin.settings.message-templates'))
            ->post(route('admin.settings.message-templates.store'), [
                '_form' => 'create_template',
                'purpose' => 'first_contact',
                'title' => 'New Welcome',
                'language' => 'en_US',
                'category' => 'MARKETING',
                'body' => 'Hello {{1}}, welcome to Mahindra.',
            ])
            ->assertRedirect(route('admin.settings.message-templates'))
            ->assertSessionHasErrors('body');

        // Creating a custom bulk template auto-increments _v2 on collision and writes audit log.
        $this->actingAs($this->admin, 'web')
            ->post(route('admin.settings.message-templates.store'), [
                '_form' => 'create_template',
                'purpose' => 'bulk_campaign',
                'title' => 'Diwali Offer',
                'language' => 'en_US',
                'category' => 'MARKETING',
                'header_type' => 'text',
                'header_text' => 'CAI Mahindra Festival Offer',
                'body' => 'Hello {{1}}, visit CAI Mahindra this week for special UDO offers.',
                'footer' => 'CAI Mahindra',
                'buttons' => 'Interested, Call me',
            ])
            ->assertRedirect(route('admin.settings.message-templates'))
            ->assertSessionHas('success');

        Http::assertSent(function (Request $request): bool {
            if ($request->method() !== 'POST') {
                return false;
            }
            $data = $request->data();

            return ($data['name'] ?? null) === 'mahindra_udo_diwali_offer_v2'
                && ($data['language'] ?? null) === 'en_US'
                && ($data['components'][0]['type'] ?? null) === 'HEADER'
                && ($data['components'][1]['example']['body_text'][0][0] ?? null) === 'Sample 1'
                && count($data['components'][3]['buttons'] ?? []) === 2;
        });

        // Auto-assigned because bulk_campaign had no mapping yet.
        $this->assertSame(
            ['name' => 'mahindra_udo_diwali_offer_v2', 'language' => 'en_US'],
            AppSetting::singleton()->refresh()->template_map['bulk_campaign'] ?? null,
        );
        $this->assertTrue(AuditLog::where('action', 'whatsapp_template.created')->exists());
    }

    public function test_admin_edits_template_as_zero_downtime_new_version_or_in_place(): void
    {
        $this->enableCloudMeta();
        AppSetting::singleton()->update([
            'template_map' => [
                'purchase_interest_thanks' => ['name' => 'mahindra_udo_thanks_v1', 'language' => 'en_US'],
            ],
        ]);

        $existingList = ['data' => [
            [
                'id' => '301',
                'name' => 'mahindra_udo_thanks_v1',
                'language' => 'en_US',
                'status' => 'APPROVED',
                'category' => 'UTILITY',
                'parameter_format' => 'POSITIONAL',
                'components' => [['type' => 'BODY', 'text' => 'Old thank you message.']],
            ],
        ]];

        Http::fake([
            'graph.facebook.com/v25.0/1103485782762672/message_templates*' => Http::sequence()
                ->push($existingList, 200)
                ->push($existingList, 200)
                ->push(['id' => '302', 'status' => 'PENDING'], 200)
                ->push($existingList, 200),
            'graph.facebook.com/v25.0/301' => Http::response(['success' => true], 200),
        ]);

        // Zero-downtime new version leaves live mapping on v1 while v2 is pending review.
        $this->actingAs($this->admin, 'web')
            ->patch(route('admin.settings.message-templates.update', '301'), [
                '_form' => 'edit_template_301',
                'purpose' => 'purchase_interest_thanks',
                'category' => 'UTILITY',
                'edit_mode' => 'new_version',
                'body' => 'Thank you for your interest in Mahindra UDO. Our advisor will call you soon.',
            ])
            ->assertRedirect(route('admin.settings.message-templates'))
            ->assertSessionHas('success');

        $this->assertSame(
            'mahindra_udo_thanks_v1',
            AppSetting::singleton()->refresh()->template_map['purchase_interest_thanks']['name'],
        );

        // In-place edit calls Meta's POST /{templateId} endpoint and records audit log.
        $this->actingAs($this->admin, 'web')
            ->patch(route('admin.settings.message-templates.update', '301'), [
                '_form' => 'edit_template_301',
                'purpose' => 'purchase_interest_thanks',
                'category' => 'UTILITY',
                'edit_mode' => 'in_place',
                'body' => 'Updated thank you copy from CAI Mahindra.',
            ])
            ->assertRedirect(route('admin.settings.message-templates'))
            ->assertSessionHas('success');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/v25.0/301'));
        $this->assertTrue(AuditLog::where('action', 'whatsapp_template.updated')->exists());
    }

    public function test_safe_delete_blocks_active_or_queued_templates_and_deletes_unused_ones(): void
    {
        $this->enableCloudMeta();
        AppSetting::singleton()->update([
            'template_map' => [
                'first_contact' => ['name' => 'mahindra_udo_active_v1', 'language' => 'en_US'],
            ],
        ]);

        Http::fake([
            'graph.facebook.com/v25.0/1103485782762672/message_templates*' => Http::response(['success' => true], 200),
        ]);

        // 1. Blocked while mapped to an active journey step.
        $this->actingAs($this->admin, 'web')
            ->from(route('admin.settings.message-templates'))
            ->delete(route('admin.settings.message-templates.destroy', '401'), [
                'template_name' => 'mahindra_udo_active_v1',
                'meta_language' => 'en_US',
            ])
            ->assertRedirect(route('admin.settings.message-templates'))
            ->assertSessionHasErrors('template');

        // 2. Blocked while queued messages reference it.
        $lead = Lead::create([
            'name' => 'Queued Lead',
            'wa_number' => '+919876543219',
            'source' => 'manual',
            'language' => 'en',
            'submission_key' => 'wa-tpl-queued-test',
            'last_activity_at' => now('UTC'),
        ]);
        MessageLog::create([
            'lead_id' => $lead->id,
            'direction' => 'out',
            'template_name' => 'mahindra_udo_queued_v1',
            'message_type' => 'template',
            'status' => 'queued',
            'payload_redacted' => [],
        ]);

        $this->actingAs($this->admin, 'web')
            ->from(route('admin.settings.message-templates'))
            ->delete(route('admin.settings.message-templates.destroy', '402'), [
                'template_name' => 'mahindra_udo_queued_v1',
                'meta_language' => 'en_US',
            ])
            ->assertRedirect(route('admin.settings.message-templates'))
            ->assertSessionHasErrors('template');

        // 3. Reassign first_contact to a replacement template, then delete the old unused one.
        $this->actingAs($this->admin, 'web')
            ->post(route('admin.settings.message-templates.assign'), [
                'purpose' => 'first_contact',
                'locale' => 'en',
                'template_name' => 'mahindra_udo_active_v2',
                'meta_language' => 'en_US',
            ])
            ->assertRedirect(route('admin.settings.message-templates'))
            ->assertSessionHas('success');

        $this->actingAs($this->admin, 'web')
            ->delete(route('admin.settings.message-templates.destroy', '401'), [
                'template_name' => 'mahindra_udo_active_v1',
                'meta_language' => 'en_US',
            ])
            ->assertRedirect(route('admin.settings.message-templates'))
            ->assertSessionHas('success');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && str_contains($request->url(), 'message_templates')
            && ($request->data()['hsm_id'] ?? null) === '401'
            && ($request->data()['name'] ?? null) === 'mahindra_udo_active_v1');
        $this->assertTrue(AuditLog::where('action', 'whatsapp_template.deleted')->exists());
    }
}
