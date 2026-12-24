<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Enums\TargetRuleGroup;
use App\Models\AppSetting;
use App\Models\AutoStand;
use App\Models\Consent;
use App\Models\ConsentText;
use App\Models\Lead;
use App\Models\Referral;
use App\Models\Showroom;
use App\Models\StaffNotification;
use App\Models\TestDrive;
use App\Models\TestDriveSlot;
use App\Models\User;
use App\Services\InboundMessageHandler;
use App\Services\StaffAuthentication;
use App\Services\TargetRules;
use App\Services\TemplateRegistry;
use App\Services\WhatsAppReferralService;
use App\Support\MobileNumber;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OperationsCompletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_referral_validation_localizes_preflight_and_browser_submission(): void
    {
        config(['udo.referral_intake' => 'web']);
        $seller = $this->staff(StaffRole::Salesperson, '+919333435005');
        $referrer = $this->lead($seller, '+919333435006');
        $link = app(WhatsAppReferralService::class)->link($referrer);
        $payload = [
            'name' => '   ',
            'wa_number' => '9333435007',
            'consent' => 0,
            'consent_text_id' => $referrer->latestConsent->consent_text_id,
            'submission_key' => 'invalid',
        ];
        foreach ([
            'ta' => ['உங்கள் முழுப் பெயரை உள்ளிடவும்.', 'தொடர ஒப்புதல் பெட்டியைத் தேர்ந்தெடுக்கவும்.', 'பரிந்துரை இணைப்பை மீண்டும் திறந்து சமர்ப்பிக்கவும்.'],
            'kn' => ['ನಿಮ್ಮ ಪೂರ್ಣ ಹೆಸರನ್ನು ನಮೂದಿಸಿ.', 'ಮುಂದುವರಿಯಲು ಸಮ್ಮತಿಯ ಪೆಟ್ಟಿಗೆಯನ್ನು ಗುರುತಿಸಿ.', 'ಶಿಫಾರಸು ಲಿಂಕ್ ಅನ್ನು ಮತ್ತೆ ತೆರೆದು ಸಲ್ಲಿಸಿ.'],
            'hi' => ['अपना पूरा नाम दर्ज करें।', 'जारी रखने के लिए सहमति वाले बॉक्स पर टिक करें।', 'रेफ़रल लिंक दोबारा खोलें और फिर जमा करें।'],
        ] as $language => [$nameError, $consentError, $linkError]) {
            $input = $payload + ['language' => $language];
            $errors = ['name' => $nameError, 'consent' => $consentError, 'submission_key' => $linkError];
            $this->postJson($link, $input, ['X-UDO-Referral-Check' => '1'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors($errors);
            $this->from($link)->post($link, $input)
                ->assertRedirect($link)
                ->assertSessionHasErrors($errors);
        }

        $this->postJson($link, $payload + ['language' => ['ta']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['language'])
            ->assertJsonPath('errors.name.0', 'The name field is required.');
        $this->assertDatabaseMissing('leads', ['wa_number' => '+919333435007']);
        $this->assertDatabaseEmpty('referrals');
    }

    public function test_signed_referrals_enforce_consent_expiry_dedupe_and_attribution(): void
    {
        config(['udo.referral_intake' => 'web']);
        $seller = $this->staff(StaffRole::Salesperson, '+919333435001');
        $first = $this->lead($seller, '+919333435002');
        $second = $this->lead($seller, '+919333435003');
        $links = app(WhatsAppReferralService::class);
        $firstLink = $links->link($first);
        $secondLink = $links->link($second);
        $this->get($firstLink)->assertOk()->assertSee('Sample invited you')->assertSee('driver-language');
        $this->get($firstLink.'0')->assertGone();

        $localized = ConsentText::create([
            'version' => 'demo-ta-1', 'language' => 'ta', 'active' => true,
            'purpose' => 'Demo only', 'controller_name' => 'Demo', 'body' => 'Synthetic Tamil consent notice',
        ]);
        $this->get($firstLink)->assertOk()->assertSee('Synthetic Tamil consent notice');
        $payload = [
            'name' => 'Referred Driver', 'language' => 'ta', 'wa_number' => '9333435004', 'consent' => 1,
            'consent_text_id' => $localized->id, 'submission_key' => Str::uuid()->toString(),
        ];
        $this->post($firstLink, [...$payload, 'language' => 'xx'])->assertSessionHasErrors('language');
        foreach (['hi', 'kn'] as $retiredLanguage) {
            $this->postJson($firstLink, [...$payload, 'language' => $retiredLanguage])
                ->assertUnprocessable()->assertJsonValidationErrors('language');
        }
        $this->post($firstLink, [...$payload, 'consent' => 0])->assertSessionHasErrors('consent');
        $this->post($firstLink, [...$payload, 'wa_number' => '9333435002'])->assertConflict();
        $checkHeaders = ['X-UDO-Referral-Check' => '1'];
        $this->postJson($firstLink, [...$payload, 'wa_number' => '9333435002'], $checkHeaders)
            ->assertConflict()
            ->assertExactJson(['message' => 'This number could not be registered for this referral.']);
        $this->postJson($firstLink, [...$payload, 'consent_text_id' => $first->latestConsent->consent_text_id], $checkHeaders)->assertConflict();
        $this->postJson($firstLink, $payload, $checkHeaders)->assertNoContent();
        $this->assertDatabaseMissing('leads', ['wa_number' => '+919333435004']);
        $this->get($firstLink)->assertOk()->assertDontSee($first->wa_number);

        $this->post($firstLink, $payload)->assertCreated();
        $this->post($firstLink, $payload)->assertOk();
        $this->post($secondLink, [...$payload, 'submission_key' => Str::uuid()->toString()])->assertConflict();

        $lead = Lead::where('wa_number', '+919333435004')->sole();
        $this->assertSame($first->id, $lead->referrer_lead_id);
        $this->assertSame('ta', $lead->language);
        $this->assertSame($localized->id, $lead->latestConsent->consent_text_id);
        $this->assertSame('referral_form', $lead->latestConsent->channel);
        $this->assertSame($first->id, $lead->receivedReferral->referrer_lead_id);
        $this->assertDatabaseHas('referrals', ['reason' => 'self_referral', 'referrer_lead_id' => $first->id]);
        $this->assertDatabaseHas('referrals', ['reason' => 'already_registered', 'referrer_lead_id' => $second->id]);
        $this->assertDatabaseHas('staff_notifications', ['user_id' => $seller->id, 'lead_id' => $lead->id]);
        $this->travel(8)->days();
        $this->get($firstLink)->assertGone();
    }

    public function test_attendance_purchase_and_payouts_use_direct_referral_and_audited_actions(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919333435010');
        $seller = $this->staff(StaffRole::Salesperson, '+919333435011');
        $referrer = $this->lead($seller, '+919333435012');
        $lead = $this->lead($seller, '+919333435013');
        $lead->update(['referrer_lead_id' => $referrer->id, 'status' => LeadStatus::TestDriveScheduled]);
        $referral = Referral::create([
            'referrer_lead_id' => $referrer->id, 'referred_lead_id' => $lead->id,
            'number_hash' => MobileNumber::hashForSuppression($lead->wa_number), 'status' => 'accepted',
        ]);
        $showroom = Showroom::create(['name' => 'Test showroom', 'address' => 'Demo address', 'active' => true]);
        $drive = TestDrive::create([
            'lead_id' => $lead->id, 'showroom_id' => $showroom->id,
            'date' => now()->toDateString(), 'time_slot' => '10:30 AM', 'booked_at' => now(),
        ]);
        $this->assertDatabaseCount('bonuses', 0);
        $this->actingAs($seller)->get(route('admin.bonuses.index'))->assertRedirect('/login');
        $this->get(route('admin.referrals.tree'))->assertRedirect('/login');
        $this->actingAs($admin)->post(route('admin.test-drives.attendance', $drive), ['attendance' => 'attended'])->assertRedirect();
        $bonus = $referral->bonuses()->sole();
        $this->assertNull($bonus->amount);
        $this->assertSame('pending', $bonus->status);
        $this->actingAs($admin)->get(route('admin.bonuses.index'))->assertOk()->assertSee('Amount pending');
        $this->get(route('admin.referrals.tree', ['status' => 'pending']))
            ->assertOk()->assertSeeInOrder(['Referral connections', $lead->name, 'Bonus approvals', 'Amount pending']);
        $this->patch(route('admin.bonuses.update', $bonus), ['status' => 'approved'])->assertSessionHasErrors('amount');
        AppSetting::singleton()->update(['bonus_test_drive_amount' => '125.50', 'bonus_purchase_amount' => '250.00']);
        $this->patch(route('admin.bonuses.update', $bonus), ['status' => 'on_hold'])->assertSessionHasErrors('notes');
        $this->patch(route('admin.bonuses.update', $bonus), ['status' => 'on_hold', 'notes' => 'Review sample booking'])->assertRedirect();
        $this->patch(route('admin.bonuses.update', $bonus), ['status' => 'approved'])->assertRedirect();
        $this->patch(route('admin.bonuses.update', $bonus), ['status' => 'paid'])->assertSessionHasErrors('payment_ref');
        $this->patch(route('admin.bonuses.update', $bonus), ['status' => 'paid', 'payment_ref' => 'TEST-001'])->assertRedirect();
        $this->patch(route('admin.bonuses.update', $bonus), ['status' => 'approved'])->assertSessionHasErrors('status');
        $reversal = ['amount' => '25.50', 'payment_ref' => 'TEST-REV-001', 'reason' => 'Sample payment reversal'];
        $this->post(route('admin.bonuses.reverse', $bonus), $reversal)->assertRedirect();
        $this->post(route('admin.bonuses.reverse', $bonus), $reversal)->assertRedirect();
        $this->post(route('admin.bonuses.reverse', $bonus), [
            ...$reversal, 'amount' => '101', 'payment_ref' => 'TEST-REV-002',
        ])->assertSessionHasErrors('amount');
        $this->assertDatabaseCount('bonus_adjustments', 1);
        $this->post(route('admin.leads.purchase', $lead))->assertRedirect();
        $this->assertSame('125.50', $bonus->fresh()->amount);
        $this->assertDatabaseHas('bonuses', ['referral_id' => $referral->id, 'type' => 'purchase', 'amount' => '250.00', 'status' => 'pending']);
        $this->assertDatabaseCount('bonuses', 2);
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $admin->id, 'action' => 'bonus.paid', 'record_id' => $bonus->id]);
    }

    public function test_admin_reporting_matches_stand_and_salesperson_filters(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919333435020');
        $seller = $this->staff(StaffRole::Salesperson, '+919333435021');
        $lead = $this->lead($seller, '+919333435022');
        $stand = AutoStand::create(['name' => 'Sample reporting stand', 'locality' => 'Test locality', 'auto_count' => 2, 'active' => true]);
        $lead->update(['stand_id' => $stand->id]);
        $this->actingAs($seller)->get(route('admin.analytics'))->assertRedirect('/login');
        $this->actingAs($admin);
        $this->get(route('admin.leads.index', ['query' => '9333435022']))->assertOk()->assertSee($lead->name);
        $this->get(route('admin.funnel'))->assertOk()->assertSee('1 lead in scope');
        $this->get(route('admin.performance'))->assertOk()->assertSee($seller->name);
        $this->get(route('admin.analytics', ['stand_id' => $lead->stand_id]))
            ->assertOk()
            ->assertSeeInOrder(['Lead funnel', '1 lead in scope', 'Salesperson performance', 'Visits', 'Leads', 'Test Drives', 'Attended', 'Purchased', $seller->name])
            ->assertDontSee('data-label="Referrals"', false)
            ->assertViewHas('people', fn ($people) => $people->first()->leads_count === 1);
        $otherStand = AutoStand::create(['name' => 'Empty reporting stand', 'locality' => 'Test locality', 'auto_count' => 0, 'active' => true]);
        $this->get(route('admin.analytics', ['stand_id' => $otherStand->id]))
            ->assertOk()
            ->assertViewHas('counts', fn ($counts) => $counts->sum() === 0)
            ->assertViewHas('people', fn ($people) => $people->first()->leads_count === 0);
        $this->get(route('admin.referrals.tree'))->assertOk();
    }

    public function test_notifications_and_data_rights_are_scoped(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919333435020');
        $seller = $this->staff(StaffRole::Salesperson, '+919333435021');
        $lead = $this->lead($seller, '+919333435022');
        $notice = StaffNotification::create(['user_id' => $seller->id, 'lead_id' => $lead->id, 'type' => 'lead_created',
            'subject' => 'New lead', 'event_key' => 'new-lead:'.$lead->id]);

        $this->actingAs($seller)->get(route('admin.leads.export', $lead))->assertRedirect('/login');
        $this->actingAs($admin)->post(route('notifications.read', $notice->id))->assertNotFound();
        $this->get(route('admin.leads.export', $lead))->assertOk()->assertJsonPath('data.lead.wa_number', $lead->wa_number);
        $this->patch(route('admin.leads.correct', $lead), ['name' => 'Corrected Driver'])->assertRedirect();
        $this->assertSame('Corrected Driver', $lead->fresh()->name);
        $this->post(route('admin.leads.anonymize', $lead))->assertSessionHasErrors('confirmed');
        $this->post(route('admin.leads.anonymize', $lead), ['confirmed' => 1])->assertRedirect();
        $this->assertNull($lead->fresh()->wa_number);
        $this->assertDatabaseHas('suppressions', ['number_hash' => MobileNumber::hashForSuppression($lead->wa_number)]);
        Sanctum::actingAs($seller);
        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('data.0.subject', 'New lead');
        $this->postJson('/api/v1/notifications/'.$notice->id.'/read')->assertNoContent();
        $this->assertNotNull($notice->fresh()->read_at);
    }

    public function test_configured_otp_is_delivered_and_accepted_only_once(): void
    {
        config(['udo.auth_mode' => 'otp', 'udo.otp_delivery_url' => 'https://sms.example.test/send', 'udo.otp_delivery_token' => 'test-gateway']);
        $seller = $this->staff(StaffRole::Salesperson, '+919333435030');
        Http::fake(['https://sms.example.test/send' => Http::response([], 202)]);
        $this->postJson('/api/v1/auth/otp/request', ['mobile' => $seller->mobile])->assertAccepted();
        [$sent] = Http::recorded()->sole();
        $code = $sent['otp'];
        $data = ['mobile' => $seller->mobile, 'otp' => $code];
        $token = $this->postJson('/api/v1/auth/otp/verify', $data)->assertOk()
            ->assertJsonPath('data.expires_at', null)->json('data.token');
        $this->postJson('/api/v1/auth/otp/verify', $data)->assertUnprocessable();
        $this->travel(30)->days();
        $this->withToken($token)->getJson('/api/v1/me')->assertOk();
        $this->postJson('/api/v1/auth/logout')->assertNoContent();
        auth()->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_otp_api_rejects_inactive_expired_invalid_and_wrong_mode_sessions(): void
    {
        config(['udo.auth_mode' => 'otp', 'udo.otp_delivery_url' => 'https://sms.example.test/send', 'udo.otp_delivery_token' => 'test-gateway']);
        $seller = $this->staff(StaffRole::Salesperson, '+919333435039');
        $password = $seller->createToken(StaffAuthentication::MOBILE_PASSWORD_TOKEN, ['*'], now()->addHour());
        $expired = $seller->createToken(StaffAuthentication::MOBILE_OTP_TOKEN, ['*'], now()->subMinute());
        $otp = $seller->createToken(StaffAuthentication::MOBILE_OTP_TOKEN, ['*'], now()->addHour());

        $this->withToken($otp->plainTextToken)->getJson('/api/v1/me')->assertOk();
        foreach ([$password->plainTextToken, $expired->plainTextToken, 'invalid-token'] as $credential) {
            auth()->forgetGuards();
            $this->withToken($credential)->getJson('/api/v1/me')->assertUnauthorized();
        }
        $seller->update(['active' => false]);
        auth()->forgetGuards();
        $this->withToken($otp->plainTextToken)->getJson('/api/v1/me')->assertUnauthorized();
        $this->assertFalse($seller->tokens()->whereKey($otp->accessToken->id)->exists());
    }

    public function test_enabled_visit_observations_are_validated_and_retained(): void
    {
        config(['udo.visit_observed_count_enabled' => true]);
        $admin = $this->staff(StaffRole::Admin, '+919333435039');
        app(TargetRules::class)->save(TargetRuleGroup::Distances, ['visit_gps_enabled' => true], CarbonImmutable::today('Asia/Kolkata'), null, $admin);
        $seller = $this->staff(StaffRole::Salesperson, '+919333435040');
        $stand = AutoStand::create(['name' => 'Test stand', 'locality' => 'Central', 'auto_count' => 12, 'active' => true]);
        $url = '/api/v1/stands/'.$stand->id.'/visits';
        Sanctum::actingAs($seller);
        $this->postJson($url, ['lat' => 12.3, 'observed_count' => 7])->assertUnprocessable();
        $this->postJson($url, ['lat' => 12.3, 'lng' => 76.6, 'observed_count' => 7])->assertCreated()
            ->assertJsonPath('data.observed_count', 7)->assertJsonPath('data.lat', 12.3);
        $this->postJson($url, ['observed_count' => 8])->assertOk()->assertJsonPath('data.observed_count', 7);
    }

    public function test_booking_uses_only_available_registered_slots_in_alternate_modes(): void
    {
        $seller = $this->staff(StaffRole::Salesperson, '+919333435050');
        $lead = $this->lead($seller, '+919333435051');
        $lead->update(['status' => LeadStatus::CatalogSent]);
        $showroom = Showroom::create(['name' => 'Test showroom', 'address' => 'Demo address', 'active' => true]);
        $tomorrow = now('Asia/Kolkata')->addDay();
        $fixedSlot = TestDriveSlot::create([
            'showroom_id' => $showroom->id, 'date' => $tomorrow->toDateString(), 'time_slot' => $tomorrow->format('H:i'),
        ]);
        $choiceSlot = TestDriveSlot::create([
            'showroom_id' => $showroom->id, 'date' => $tomorrow->copy()->addDay()->toDateString(), 'time_slot' => '10:30',
        ]);
        config(['udo.slot_strategy' => 'fixed_next_day', 'udo.fixed_booking_showroom_id' => $showroom->id]);
        $inbound = app(InboundMessageHandler::class);
        $prompt = fn (Lead $driver, string $id) => $driver->messageLogs()->create([
            'direction' => 'out', 'message_type' => 'template', 'provider_id' => $id,
            'status' => 'sent', 'sent_at' => now(), 'payload_redacted' => ['logical_template' => TemplateRegistry::TEST_DRIVE_QUESTION],
        ]);
        $prompt($lead, 'fixed-prompt');
        $this->assertSame('test_drive_requested', $inbound->handle('wamid.fixed-yes', $lead->wa_number, 'button', ['button_id' => 'test_drive_yes', 'reply_to' => 'fixed-prompt']));
        $this->assertSame($lead->testDrives()->sole()->id, $fixedSlot->fresh()->test_drive_id);

        config(['udo.slot_strategy' => 'driver_picked']);
        $second = $this->lead($seller, '+919333435052');
        $second->update(['status' => LeadStatus::CatalogSent]);
        $prompt($second, 'choice-prompt');
        $this->assertSame('test_drive_requested', $inbound->handle('wamid.choose-yes', $second->wa_number, 'button', ['button_id' => 'test_drive_yes', 'reply_to' => 'choice-prompt']));
        $offer = $second->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::TEST_DRIVE_SLOT_CHOICE)->sole();
        $this->assertSame('ignored', $inbound->handle('wamid.slot-taken', $second->wa_number, 'interactive', ['list_reply_id' => 'slot_select:'.$fixedSlot->id, 'reply_to' => $offer->provider_id]));
        $this->assertSame('test_drive_slot_selected', $inbound->handle('wamid.slot-available', $second->wa_number, 'interactive', ['list_reply_id' => 'slot_select:'.$choiceSlot->id, 'reply_to' => $offer->provider_id]));
        $this->assertSame($second->testDrives()->sole()->id, $choiceSlot->fresh()->test_drive_id);
    }

    private function staff(StaffRole $role, string $mobile): User
    {
        return User::create(['name' => 'Test '.$role->value, 'mobile' => $mobile, 'role' => $role, 'active' => true]);
    }

    private function lead(User $owner, string $mobile): Lead
    {
        $text = ConsentText::firstOrCreate(['version' => 'test-referral'], [
            'controller_name' => 'CAI Mahindra', 'body' => 'Receive WhatsApp updates', 'purpose' => 'UDO enquiry', 'active' => true,
        ]);
        $lead = Lead::create([
            'name' => 'Sample Driver', 'wa_number' => $mobile, 'source' => 'qr',
            'salesperson_id' => $owner->id, 'submission_key' => Str::uuid()->toString(),
            'last_activity_at' => now(),
        ]);
        Consent::create([
            'lead_id' => $lead->id, 'consent_text_id' => $text->id, 'purpose' => $text->purpose,
            'text_version' => $text->version, 'channel' => 'qr_form', 'granted_at' => now(),
        ]);

        return $lead;
    }
}
