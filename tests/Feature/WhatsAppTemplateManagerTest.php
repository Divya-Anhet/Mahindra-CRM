<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\CatalogAsset;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\User;
use App\Models\VehicleModel;
use App\Services\MetaTemplateManager;
use App\Services\TemplateRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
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
        $this->actingAs($this->manager, 'web')->delete(route('admin.settings.message-templates.destroy', '12345'))->assertForbidden();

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
        // Legacy "en" language in template_map must still recognize Meta's "en_US" template as active.
        AppSetting::singleton()->update([
            'template_map' => [
                'first_contact' => ['name' => 'mahindra_udo_welcome_v1', 'language' => 'en'],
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

    public function test_admin_creates_template_with_strict_placeholder_validation_auto_versioning_and_audit(): void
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
                        'components' => [['type' => 'BODY', 'text' => 'Old offer.']],
                    ],
                ]], 200)
                ->push(['id' => '202', 'status' => 'PENDING'], 200),
        ]);

        $page = route('admin.settings.message-templates');

        // 1. Missing required {{2}} for first_contact rejected.
        $this->actingAs($this->admin, 'web')->from($page)
            ->post(route('admin.settings.message-templates.store'), [
                '_form' => 'create_template', 'purpose' => 'first_contact', 'title' => 'New Welcome',
                'language' => 'en_US', 'category' => 'MARKETING', 'body' => 'Hello {{1}}, welcome to Mahindra.',
            ])->assertRedirect($page)->assertSessionHasErrors('body');

        // 2. Extra {{1}} on 0-param bulk_campaign rejected (prevents Meta #132000 at runtime).
        $this->actingAs($this->admin, 'web')->from($page)
            ->post(route('admin.settings.message-templates.store'), [
                '_form' => 'create_template', 'purpose' => 'bulk_campaign', 'title' => 'Bad Bulk',
                'language' => 'en_US', 'category' => 'MARKETING', 'body' => 'Hello {{1}}, special UDO offer!',
            ])->assertRedirect($page)->assertSessionHasErrors('body');

        // 3. Leading variable, variable in header_text, and duplicate buttons rejected.
        $this->actingAs($this->admin, 'web')->from($page)
            ->post(route('admin.settings.message-templates.store'), [
                '_form' => 'create_template', 'purpose' => 'custom', 'title' => 'Bad Structure',
                'language' => 'en_US', 'category' => 'MARKETING',
                'header_type' => 'text', 'header_text' => 'Offer {{1}}',
                'body' => '{{1}} check out our offer',
                'buttons' => 'Yes, yes',
            ])->assertRedirect($page)->assertSessionHasErrors(['header_text', 'body', 'buttons']);

        // 4. Valid 0-param bulk_campaign template auto-increments _v2 and writes audit log.
        $this->actingAs($this->admin, 'web')
            ->post(route('admin.settings.message-templates.store'), [
                '_form' => 'create_template',
                'purpose' => 'bulk_campaign',
                'title' => 'Diwali Offer',
                'language' => 'en_US',
                'category' => 'MARKETING',
                'header_type' => 'text',
                'header_text' => 'CAI Mahindra Festival Offer',
                'body' => 'Visit CAI Mahindra this week for special Mahindra UDO offers.',
                'footer' => 'CAI Mahindra',
                'buttons' => 'Interested, Call me',
            ])
            ->assertRedirect($page)
            ->assertSessionHas('success');

        Http::assertSent(function (Request $request): bool {
            if ($request->method() !== 'POST') {
                return false;
            }
            $data = $request->data();

            return ($data['name'] ?? null) === 'mahindra_udo_diwali_offer_v2'
                && ($data['language'] ?? null) === 'en_US'
                && ($data['components'][0]['type'] ?? null) === 'HEADER'
                && count($data['components'][3]['buttons'] ?? []) === 2;
        });

        $this->assertSame(
            ['name' => 'mahindra_udo_diwali_offer_v2', 'language' => 'en_US'],
            AppSetting::singleton()->refresh()->template_map['bulk_campaign'] ?? null,
        );
        $this->assertTrue(AuditLog::where('action', 'whatsapp_template.created')->exists());
        $this->assertNotEmpty(MetaTemplateManager::purposeSpecs()[TemplateRegistry::TEST_DRIVE_FEEDBACK_INVITATION]['buttons']['en']);
    }

    public function test_edit_enforces_meta_rules_preserves_named_format_and_blocks_video_headers(): void
    {
        $this->enableCloudMeta();
        AppSetting::singleton()->update([
            'template_map' => [
                'purchase_interest_thanks' => ['name' => 'mahindra_udo_thanks_v1', 'language' => 'en_US'],
            ],
        ]);

        $existingList = ['data' => [
            [
                'id' => '301', 'name' => 'mahindra_udo_thanks_v1', 'language' => 'en_US',
                'status' => 'APPROVED', 'category' => 'UTILITY', 'parameter_format' => 'POSITIONAL',
                'components' => [['type' => 'BODY', 'text' => 'Old thank you message.']],
            ],
            [
                'id' => '302', 'name' => 'mahindra_udo_pending_v1', 'language' => 'en_US',
                'status' => 'PENDING', 'category' => 'UTILITY', 'parameter_format' => 'POSITIONAL',
                'components' => [['type' => 'BODY', 'text' => 'Pending message.']],
            ],
            [
                'id' => '303', 'name' => 'mahindra_udo_confirm_v1', 'language' => 'en_US',
                'status' => 'APPROVED', 'category' => 'UTILITY', 'parameter_format' => 'NAMED',
                'components' => [['type' => 'BODY', 'text' => 'Hello {{driver_name}}, confirmed on {{date}} at {{time_slot}} ({{showroom_name}}, {{showroom_address}}).']],
            ],
            [
                'id' => '304', 'name' => 'mahindra_udo_video_v1', 'language' => 'en_US',
                'status' => 'APPROVED', 'category' => 'MARKETING', 'parameter_format' => 'POSITIONAL',
                'components' => [['type' => 'HEADER', 'format' => 'VIDEO'], ['type' => 'BODY', 'text' => 'Video promo.']],
            ],
        ]];

        Http::fake([
            'graph.facebook.com/v25.0/1103485782762672/message_templates*' => Http::sequence()
                ->push($existingList, 200) // in_place on PENDING (blocked)
                ->push($existingList, 200) // edit on VIDEO (blocked)
                ->push($existingList, 200) // new_version on unmapped NAMED 303 -> lookup
                ->push($existingList, 200) // createTemplate list
                ->push(['id' => '305', 'status' => 'PENDING'], 200) // createTemplate POST
                ->push($existingList, 200), // in_place on APPROVED 301
            'graph.facebook.com/v25.0/301' => Http::response(['success' => true], 200),
        ]);

        $page = route('admin.settings.message-templates');

        // 1. In-place edit on PENDING template is rejected.
        $this->actingAs($this->admin, 'web')->from($page)
            ->patch(route('admin.settings.message-templates.update', '302'), [
                '_form' => 'edit_template_302', 'purpose' => 'custom', 'category' => 'UTILITY',
                'edit_mode' => 'in_place', 'body' => 'Updated pending message text.',
            ])->assertRedirect($page)->assertSessionHasErrors('edit_mode');

        // 2. Editing a VIDEO-header template is blocked instead of silently stripping its header.
        $this->actingAs($this->admin, 'web')->from($page)
            ->patch(route('admin.settings.message-templates.update', '304'), [
                '_form' => 'edit_template_304', 'purpose' => 'custom', 'category' => 'MARKETING',
                'edit_mode' => 'new_version', 'body' => 'Updated video promo text.',
            ])->assertRedirect($page)->assertSessionHasErrors('body');

        // 3. New version of unmapped NAMED template 303 preserves parameter_format=NAMED & named examples.
        $this->actingAs($this->admin, 'web')
            ->patch(route('admin.settings.message-templates.update', '303'), [
                '_form' => 'edit_template_303', 'purpose' => 'custom', 'category' => 'UTILITY',
                'edit_mode' => 'new_version',
                'body' => 'Hi {{driver_name}}, test drive confirmed on {{date}} at {{time_slot}} in {{showroom_name}}, {{showroom_address}}.',
            ])->assertRedirect($page)->assertSessionHas('success');

        Http::assertSent(fn (Request $r): bool => $r->method() === 'POST'
            && str_contains($r->url(), 'message_templates')
            && ($r->data()['parameter_format'] ?? null) === 'NAMED'
            && isset($r->data()['components'][0]['example']['body_text_named_params']));

        // 4. In-place edit on APPROVED template 301 omits category (Meta rule).
        $this->actingAs($this->admin, 'web')
            ->patch(route('admin.settings.message-templates.update', '301'), [
                '_form' => 'edit_template_301', 'purpose' => 'purchase_interest_thanks',
                'category' => 'UTILITY', 'edit_mode' => 'in_place',
                'body' => 'Updated thank you copy from CAI Mahindra.',
            ])->assertRedirect($page)->assertSessionHas('success');

        Http::assertSent(fn (Request $r): bool => $r->method() === 'POST'
            && str_ends_with($r->url(), '/v25.0/301')
            && ! array_key_exists('category', $r->data()));
        $this->assertTrue(AuditLog::where('action', 'whatsapp_template.updated')->exists());
    }

    public function test_assign_rejects_rejected_pending_and_incompatible_templates_and_delete_uses_query_params(): void
    {
        $this->enableCloudMeta();
        AppSetting::singleton()->update([
            'template_map' => [
                'first_contact' => ['name' => 'mahindra_udo_active_v1', 'language' => 'en'],
            ],
        ]);

        $metaList = ['data' => [
            [
                'id' => '401', 'name' => 'mahindra_udo_active_v1', 'language' => 'en_US',
                'status' => 'APPROVED', 'category' => 'MARKETING', 'parameter_format' => 'POSITIONAL',
                'components' => [
                    ['type' => 'BODY', 'text' => 'Hello {{1}}, welcome to {{2}}.'],
                    ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Mahindra UDO']]],
                ],
            ],
            [
                'id' => '402', 'name' => 'mahindra_udo_queued_v1', 'language' => 'en_US',
                'status' => 'APPROVED', 'category' => 'MARKETING', 'parameter_format' => 'POSITIONAL',
                'components' => [['type' => 'BODY', 'text' => 'Queued message.']],
            ],
            [
                'id' => '403', 'name' => 'mahindra_udo_rejected_v1', 'language' => 'en_US',
                'status' => 'REJECTED', 'category' => 'MARKETING', 'parameter_format' => 'POSITIONAL',
                'components' => [
                    ['type' => 'BODY', 'text' => 'Hello {{1}}, welcome to {{2}}.'],
                    ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Mahindra UDO']]],
                ],
            ],
            [
                'id' => '404', 'name' => 'mahindra_udo_pending_v2', 'language' => 'en_US',
                'status' => 'PENDING', 'category' => 'MARKETING', 'parameter_format' => 'POSITIONAL',
                'components' => [
                    ['type' => 'BODY', 'text' => 'Hello {{1}}, welcome to {{2}}.'],
                    ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Mahindra UDO']]],
                ],
            ],
            [
                'id' => '405', 'name' => 'mahindra_udo_wrong_params_v1', 'language' => 'en_US',
                'status' => 'APPROVED', 'category' => 'MARKETING', 'parameter_format' => 'POSITIONAL',
                'components' => [['type' => 'BODY', 'text' => 'No placeholders here.']],
            ],
            [
                'id' => '406', 'name' => 'mahindra_udo_active_v2', 'language' => 'en_US',
                'status' => 'APPROVED', 'category' => 'MARKETING', 'parameter_format' => 'POSITIONAL',
                'components' => [
                    ['type' => 'BODY', 'text' => 'Hi {{1}}, thanks for visiting {{2}}.'],
                    ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Mahindra UDO']]],
                ],
            ],
        ]];

        Http::fake([
            'graph.facebook.com/v25.0/1103485782762672/message_templates*' => fn (Request $req) => $req->method() === 'DELETE'
                ? Http::response(['success' => true], 200)
                : Http::response($metaList, 200),
        ]);

        $page = route('admin.settings.message-templates');

        // 1. Delete blocked even when template_map has legacy "en" vs Meta's "en_US".
        $this->actingAs($this->admin, 'web')->from($page)
            ->delete(route('admin.settings.message-templates.destroy', '401'))
            ->assertRedirect($page)->assertSessionHasErrors('template');

        // 2. Delete blocked when queued MessageLog references it.
        $lead = Lead::create([
            'name' => 'Queued Lead', 'wa_number' => '+919876543219', 'source' => 'manual',
            'language' => 'en', 'submission_key' => 'wa-tpl-queued-test', 'last_activity_at' => now('UTC'),
        ]);
        MessageLog::create([
            'lead_id' => $lead->id, 'direction' => 'out', 'template_name' => 'mahindra_udo_queued_v1',
            'message_type' => 'template', 'status' => 'queued', 'payload_redacted' => [],
        ]);
        $this->actingAs($this->admin, 'web')->from($page)
            ->delete(route('admin.settings.message-templates.destroy', '402'))
            ->assertRedirect($page)->assertSessionHasErrors('template');

        // 3. Assign rejects REJECTED, PENDING-over-APPROVED, and incompatible (0-placeholder) templates.
        foreach (['mahindra_udo_rejected_v1', 'mahindra_udo_pending_v2', 'mahindra_udo_wrong_params_v1'] as $badName) {
            $this->actingAs($this->admin, 'web')->from($page)
                ->post(route('admin.settings.message-templates.assign'), [
                    'purpose' => 'first_contact', 'locale' => 'en', 'template_name' => $badName, 'meta_language' => 'en_US',
                ])->assertRedirect($page)->assertSessionHasErrors('template_name');
        }

        // 4. Assign valid APPROVED replacement v2, then safely delete old v1 via URL query params.
        $this->actingAs($this->admin, 'web')
            ->post(route('admin.settings.message-templates.assign'), [
                'purpose' => 'first_contact', 'locale' => 'en',
                'template_name' => 'mahindra_udo_active_v2', 'meta_language' => 'en_US',
            ])->assertRedirect($page)->assertSessionHas('success');

        $this->actingAs($this->admin, 'web')
            ->delete(route('admin.settings.message-templates.destroy', '401'))
            ->assertRedirect($page)->assertSessionHas('success');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && str_contains($request->url(), 'hsm_id=401')
            && str_contains($request->url(), 'name=mahindra_udo_active_v1'));
        $this->assertTrue(AuditLog::where('action', 'whatsapp_template.deleted')->exists());
    }

    public function test_media_uploads_accept_meta_sig_ids_reject_webp_and_isolate_regional_languages(): void
    {
        $this->enableCloudMeta();
        Storage::fake('local');
        Storage::disk('local')->put('catalogs/udo.pdf', '%PDF-1.4 synthetic pdf');
        Storage::disk('local')->put('catalogs/udo.webp', "RIFF\x12\x00\x00\x00WEBPVP8 \x06\x00\x00\x00\x00\x00\x00\x00\x00\x00");

        $model = VehicleModel::create(['code' => 'UDO', 'display_name' => 'Mahindra UDO', 'active' => true]);
        CatalogAsset::create([
            'model_id' => $model->id, 'language' => 'en', 'file_type' => 'pdf', 'version' => 'v1',
            'storage_key' => 'catalogs/udo.pdf', 'original_name' => 'udo.pdf', 'mime' => 'application/pdf', 'size' => 22,
            'approved' => true, 'approved_at' => now('UTC'),
        ]);
        CatalogAsset::create([
            'model_id' => $model->id, 'language' => 'en', 'file_type' => 'image', 'version' => 'v1',
            'storage_key' => 'catalogs/udo.webp', 'original_name' => 'udo.webp', 'mime' => 'image/webp', 'size' => 26,
            'approved' => true, 'approved_at' => now('UTC'),
        ]);

        AppSetting::singleton()->update([
            'template_map' => [
                'first_contact' => ['name' => 'mahindra_udo_shared_v1', 'language' => 'en_US'],
            ],
        ]);

        $regionalList = ['data' => [
            [
                'id' => '501', 'name' => 'mahindra_udo_shared_v1', 'language' => 'en_GB',
                'status' => 'REJECTED', 'category' => 'MARKETING', 'parameter_format' => 'POSITIONAL',
                'components' => [
                    ['type' => 'BODY', 'text' => 'Hello {{1}}, welcome to {{2}}.'],
                    ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Mahindra UDO']]],
                ],
            ],
            [
                'id' => '502', 'name' => 'mahindra_udo_shared_v1', 'language' => 'en_US',
                'status' => 'APPROVED', 'category' => 'MARKETING', 'parameter_format' => 'POSITIONAL',
                'components' => [
                    ['type' => 'BODY', 'text' => 'Hello {{1}}, welcome to {{2}}.'],
                    ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Mahindra UDO']]],
                ],
            ],
            [
                'id' => '503', 'name' => 'mahindra_udo_url_btn_v1', 'language' => 'en_US',
                'status' => 'APPROVED', 'category' => 'MARKETING', 'parameter_format' => 'POSITIONAL',
                'components' => [
                    ['type' => 'BODY', 'text' => 'Hello {{1}}, welcome to {{2}}.'],
                    ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Visit site', 'url' => 'https://example.test']]],
                ],
            ],
        ]];

        Http::fake([
            'graph.facebook.com/v25.0/app*' => Http::response(['id' => '9988776655'], 200),
            'graph.facebook.com/v25.0/9988776655/uploads*' => Http::response(['id' => 'upload:MTphdHRhY2htZW50?sig=ARZ_123.abc'], 200),
            'graph.facebook.com/v25.0/upload:*' => Http::response(['h' => '4::sample_pdf_handle'], 200),
            'graph.facebook.com/v25.0/1103485782762672/message_templates*' => Http::sequence()
                ->push($regionalList, 200) // index view check
                ->push($regionalList, 200) // delete unused en_GB 501 list
                ->push(['success' => true], 200) // delete unused en_GB 501 DELETE
                ->push($regionalList, 200) // assign URL-button template (rejected)
                ->push($regionalList, 200) // create PDF brochure list
                ->push(['id' => '504', 'status' => 'PENDING'], 200) // create PDF brochure POST
                ->push($regionalList, 200), // create WebP image brochure list
        ]);

        $page = route('admin.settings.message-templates');

        // 1. Regional en_US mapping renders en_US selected (not REJECTED en_GB).
        $this->actingAs($this->admin, 'web')
            ->get($page)
            ->assertOk()
            ->assertSee('value="mahindra_udo_shared_v1"'."\n", false)
            ->assertSee('data-lang="en_US"', false);

        // 2. Unused REJECTED en_GB variant can be deleted without colliding with active en_US mapping.
        $this->actingAs($this->admin, 'web')
            ->delete(route('admin.settings.message-templates.destroy', '501'))
            ->assertRedirect($page)
            ->assertSessionHas('success');

        // 3. Assigning a URL-button template to a quick-reply step is rejected.
        $this->actingAs($this->admin, 'web')->from($page)
            ->post(route('admin.settings.message-templates.assign'), [
                'purpose' => 'first_contact', 'locale' => 'en',
                'template_name' => 'mahindra_udo_url_btn_v1', 'meta_language' => 'en_US',
            ])->assertRedirect($page)->assertSessionHasErrors('template_name');

        // 4. PDF brochure upload succeeds with realistic Meta upload:...?sig=... session ID.
        $this->actingAs($this->admin, 'web')
            ->post(route('admin.settings.message-templates.store'), [
                '_form' => 'create_template', 'purpose' => 'catalog_pdf', 'title' => 'UDO Brochure',
                'language' => 'en_US', 'category' => 'UTILITY', 'header_type' => 'document',
                'body' => 'Hello {{1}}, here is your {{2}} brochure.',
            ])->assertRedirect($page)->assertSessionHas('success');

        // 5. WebP image brochure is rejected before uploading to Meta.
        $this->actingAs($this->admin, 'web')->from($page)
            ->post(route('admin.settings.message-templates.store'), [
                '_form' => 'create_template', 'purpose' => 'catalog_image', 'title' => 'UDO Image',
                'language' => 'en_US', 'category' => 'UTILITY', 'header_type' => 'image',
                'body' => 'Hello {{1}}, here is your {{2}} image.',
            ])->assertRedirect($page)->assertSessionHasErrors('header_type');

        // 6. Empty braces {{}} and leading-zero {{01}} are rejected by FormRequest validation.
        $this->actingAs($this->admin, 'web')->from($page)
            ->post(route('admin.settings.message-templates.store'), [
                '_form' => 'create_template', 'purpose' => 'custom', 'title' => 'Bad Braces',
                'language' => 'en_US', 'category' => 'UTILITY', 'header_type' => 'none',
                'body' => 'Hello {{}} and {{01}} today.',
            ])->assertRedirect($page)->assertSessionHasErrors('body');

        // 7. Malformed scalar template_map entry returns 422 (not 500) on AppSettingsRequest, while regional en_US succeeds.
        $this->actingAs($this->admin, 'web')
            ->patchJson(route('admin.settings.update'), [
                'template_map' => ['first_contact' => 'not-an-array'],
            ])->assertStatus(422);

        $this->actingAs($this->admin, 'web')
            ->patch(route('admin.settings.update'), [
                'templates' => [
                    'first_contact' => ['name' => 'mahindra_udo_shared_v1', 'language' => 'en_US'],
                ],
            ])->assertRedirect(route('admin.settings.show'))
            ->assertSessionHasNoErrors();
    }
}
