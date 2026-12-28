<?php

use App\Http\Controllers\Auth\StaffOtpController;
use App\Http\Controllers\Auth\StaffSessionController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FollowUpTaskController;
use App\Http\Controllers\Master\AdminLeadController;
use App\Http\Controllers\Master\AppSettingsController;
use App\Http\Controllers\Master\AutoStandController;
use App\Http\Controllers\Master\BonusController;
use App\Http\Controllers\Master\BulkWhatsAppController;
use App\Http\Controllers\Master\CatalogAssetController;
use App\Http\Controllers\Master\CustomerController;
use App\Http\Controllers\Master\CustomerImportController;
use App\Http\Controllers\Master\FieldCoverageController;
use App\Http\Controllers\Master\FieldWorkController;
use App\Http\Controllers\Master\LeadClassificationController;
use App\Http\Controllers\Master\LeadDataRightsController;
use App\Http\Controllers\Master\LeadOrderStatusController;
use App\Http\Controllers\Master\LeadPurchaseController;
use App\Http\Controllers\Master\MapGeocodeController;
use App\Http\Controllers\Master\ReportExportController;
use App\Http\Controllers\Master\ReportingController;
use App\Http\Controllers\Master\ShowroomController;
use App\Http\Controllers\Master\StaffController;
use App\Http\Controllers\Master\StandThresholdController;
use App\Http\Controllers\Master\TargetRuleController;
use App\Http\Controllers\Master\TestDriveController;
use App\Http\Controllers\Master\TestDriveSlotController;
use App\Http\Controllers\Master\TravelClaimController;
use App\Http\Controllers\Master\VehicleModelController;
use App\Http\Controllers\Master\WhatsAppTemplateController;
use App\Http\Controllers\PublicAssistanceController;
use App\Http\Controllers\PublicQrLeadController;
use App\Http\Controllers\PublicReferralController;
use App\Http\Controllers\QrPlateScanController;
use App\Http\Controllers\StaffNotificationController;
use Illuminate\Support\Facades\Route;

Route::get('p/assistance', [PublicAssistanceController::class, 'show'])->name('public.assistance');
Route::post('p/assistance/sales', [PublicAssistanceController::class, 'store'])
    ->middleware('throttle:10,1')->name('public.assistance.sales');
Route::post('p/assistance/service', [PublicAssistanceController::class, 'storeServiceCallback'])
    ->middleware('throttle:10,1')->name('public.assistance.service');
Route::post('p/assistance/chat', [PublicAssistanceController::class, 'chat'])
    ->middleware('throttle:20,1')->name('public.assistance.chat');
Route::post('p/q/{token}/plate', QrPlateScanController::class)
    ->middleware('throttle:qr-plate-scan')->name('public.qr.plate');
Route::post('p/q/{token}/plate-check', [PublicQrLeadController::class, 'checkPlate'])
    ->middleware('throttle:qr-lead-capture')->name('public.qr.plate-check');
Route::post('p/q/{token}/vehicle-lookup', [PublicQrLeadController::class, 'lookupVehicle'])
    ->middleware('throttle:qr-plate-scan')->name('public.qr.vehicle-lookup');

Route::get('p/q/{token}', [PublicQrLeadController::class, 'show'])->name('public.qr.show');
Route::post('p/q/{token}/leads', [PublicQrLeadController::class, 'store'])
    ->middleware('throttle:qr-lead-capture')
    ->name('public.qr.store');
Route::get('p/r/{referrer}', [PublicReferralController::class, 'show'])->whereNumber('referrer')->name('public.referral.show');
Route::post('p/r/{referrer}', [PublicReferralController::class, 'store'])->whereNumber('referrer')
    ->middleware('throttle:referral-capture')->name('public.referral.store');

Route::middleware('guest')->group(function () {
    Route::get('login', [StaffSessionController::class, 'create'])->name('login');
    Route::post('login', [StaffSessionController::class, 'store'])->middleware('throttle:staff-sign-in');
    Route::post('login/otp/request', [StaffOtpController::class, 'requestCode'])->middleware('throttle:staff-otp-request')->name('login.otp.request');
    Route::post('login/otp/verify', [StaffOtpController::class, 'verify'])->middleware('throttle:staff-otp-verify')->name('login.otp.verify');
});

Route::middleware(['auth:web', 'staff.active:web'])->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::post('logout', [StaffSessionController::class, 'destroy'])->name('logout');
    Route::get('notifications', [StaffNotificationController::class, 'index'])->name('notifications.index');
    Route::post('notifications/{notification}/read', [StaffNotificationController::class, 'read'])->whereNumber('notification')->name('notifications.read');

    Route::prefix('admin')->name('admin.')->middleware('staff.access:manage-master-data')->group(function () {
        Route::resource('users', StaffController::class)->except(['show', 'destroy']);
        Route::resource('showrooms', ShowroomController::class)->except(['show', 'destroy']);
        Route::resource('stands', AutoStandController::class)->parameters(['stands' => 'stand'])->except(['show', 'destroy']);
        Route::get('map/geocode', [MapGeocodeController::class, 'search'])->name('map.geocode');
        Route::get('settings/stand-thresholds', [StandThresholdController::class, 'show'])->name('stand-thresholds.show');
        Route::patch('settings/stand-thresholds', [StandThresholdController::class, 'update'])->name('stand-thresholds.update');
        Route::get('settings', [AppSettingsController::class, 'show'])->name('settings.show');
        Route::patch('settings', [AppSettingsController::class, 'update'])->name('settings.update');
        Route::get('settings/message-templates', [WhatsAppTemplateController::class, 'index'])->name('settings.message-templates');
        Route::post('settings/message-templates/sync', [WhatsAppTemplateController::class, 'sync'])
            ->middleware('throttle:20,1')->name('settings.message-templates.sync');
        Route::post('settings/message-templates', [WhatsAppTemplateController::class, 'store'])
            ->middleware('throttle:20,1')->name('settings.message-templates.store');
        Route::post('settings/message-templates/assign', [WhatsAppTemplateController::class, 'assign'])
            ->middleware('throttle:30,1')->name('settings.message-templates.assign');
        Route::patch('settings/message-templates/{templateId}', [WhatsAppTemplateController::class, 'update'])
            ->middleware('throttle:20,1')->where('templateId', '[A-Za-z0-9_-]+')->name('settings.message-templates.update');
        Route::delete('settings/message-templates/{templateId}', [WhatsAppTemplateController::class, 'destroy'])
            ->middleware('throttle:20,1')->where('templateId', '[A-Za-z0-9_-]+')->name('settings.message-templates.destroy');
        Route::patch('settings/targets/{group}', [TargetRuleController::class, 'update'])->name('settings.targets.update');
        Route::post('customers/allocate', [CustomerController::class, 'allocate'])->name('customers.allocate');
        Route::patch('customers/{customer}', [CustomerController::class, 'update'])->whereNumber('customer')->name('customers.update');
        Route::resource('customer-imports', CustomerImportController::class)->parameters(['customer-imports' => 'import'])->except(['create', 'edit']);
        Route::get('models', [VehicleModelController::class, 'index'])->name('models.index');
        Route::get('models/create', [VehicleModelController::class, 'create'])->name('models.create');
        Route::post('models', [VehicleModelController::class, 'store'])->name('models.store');
        Route::post('models/{model}/assets', [CatalogAssetController::class, 'store'])->name('models.assets.store');
        Route::get('assets/{asset}/preview', [CatalogAssetController::class, 'preview'])->name('assets.preview');
        Route::patch('assets/{asset}', [CatalogAssetController::class, 'update'])->name('assets.update');
        Route::delete('assets/{asset}', [CatalogAssetController::class, 'destroy'])->name('assets.destroy');
        Route::get('test-drive-slots', [TestDriveSlotController::class, 'index'])->name('test-drive-slots.index');
        Route::post('test-drive-slots', [TestDriveSlotController::class, 'store'])->name('test-drive-slots.store');
        Route::patch('test-drive-slots/{slot}', [TestDriveSlotController::class, 'update'])->name('test-drive-slots.update');
    });

    Route::prefix('admin')->name('admin.')->middleware('staff.access:view-team-leads-reports')->group(function () {
        Route::get('settings/targets', [TargetRuleController::class, 'show'])->name('settings.targets.show');
        Route::get('field-coverage', FieldCoverageController::class)->name('field-coverage');
        Route::get('field-work', FieldWorkController::class)->name('field-work');
        Route::get('travel-claims', [TravelClaimController::class, 'index'])->name('travel-claims.index');
        Route::patch('travel-claims/{claim}', [TravelClaimController::class, 'update'])->whereNumber('claim')->name('travel-claims.update');
        Route::get('travel-claims/{claim}/proofs/{proof}', [TravelClaimController::class, 'proof'])->whereNumber('claim')->name('travel-claims.proof');
        Route::get('customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::get('customers/{customer}', [CustomerController::class, 'show'])->whereNumber('customer')->name('customers.show');
        Route::get('customer-visits', [CustomerController::class, 'visits'])->name('customer-visits.index');
        Route::get('leads', [ReportingController::class, 'leads'])->name('leads.index');
        Route::post('leads/{lead}/tasks', [FollowUpTaskController::class, 'store'])->name('leads.tasks.store');
        Route::get('tasks', [FollowUpTaskController::class, 'index'])->name('tasks.index');
        Route::patch('tasks/{task}', [FollowUpTaskController::class, 'update'])->name('tasks.update');
        Route::post('whatsapp-follow-ups/{task}/complete', [FollowUpTaskController::class, 'completeWhatsApp'])
            ->whereNumber('task')->name('whatsapp-follow-ups.complete');
        Route::get('analytics', [ReportingController::class, 'analytics'])->name('analytics');
        Route::get('funnel', [ReportingController::class, 'funnel'])->name('funnel');
        Route::get('performance', [ReportingController::class, 'performance'])->name('performance');
    });

    Route::prefix('admin')->name('admin.')->middleware('staff.access:view-all-leads-reports')->group(function () {
        Route::get('reports/leads.csv', [ReportExportController::class, 'leads'])->middleware('staff.access:manage-data-rights')->name('reports.leads.export');
        Route::get('reports/performance.csv', [ReportExportController::class, 'performance'])->middleware('staff.access:manage-data-rights')->name('reports.performance.export');
        Route::post('leads/whatsapp', [BulkWhatsAppController::class, 'store'])->middleware('throttle:10,1')->name('leads.whatsapp');
        Route::get('whatsapp-campaigns', [BulkWhatsAppController::class, 'index'])->name('campaigns.index');
        Route::get('whatsapp-campaigns/{campaign}', [BulkWhatsAppController::class, 'show'])->whereNumber('campaign')->name('campaigns.show');
        Route::post('leads/{lead}/order-status', [LeadOrderStatusController::class, 'store'])->name('leads.order-status');
        Route::patch('leads/{lead}/classification', [LeadClassificationController::class, 'update'])->name('leads.classification');
        Route::get('referrals/tree', [ReportingController::class, 'referrals'])->name('referrals.tree');
        Route::post('referrals/tree', [ReportingController::class, 'storeReferral'])->name('referrals.store');
    });

    Route::prefix('admin')->name('admin.')->middleware('staff.access:manage-data-rights')->group(function () {
        Route::post('leads/{lead}/withdraw-consent', [AdminLeadController::class, 'withdrawConsent'])->name('leads.withdraw-consent');
        Route::get('leads/{lead}/data-export', [LeadDataRightsController::class, 'export'])->name('leads.export');
        Route::patch('leads/{lead}/data-correction', [LeadDataRightsController::class, 'correct'])->name('leads.correct');
        Route::post('leads/{lead}/anonymize', [LeadDataRightsController::class, 'anonymize'])->name('leads.anonymize');
    });

    Route::prefix('admin')->name('admin.')->middleware('staff.access:manage-bonuses')->group(function () {
        Route::get('bonuses', [ReportingController::class, 'referrals'])->name('bonuses.index');
        Route::patch('bonuses/{bonus}', [BonusController::class, 'update'])->name('bonuses.update');
        Route::post('bonuses/{bonus}/reversals', [BonusController::class, 'reverse'])->name('bonuses.reverse');
    });

    Route::prefix('admin')->name('admin.')->middleware('staff.access:view-lead-detail')->group(function () {
        Route::get('leads/{lead}', [AdminLeadController::class, 'show'])->name('leads.show');
    });

    Route::prefix('admin')->name('admin.')->middleware('staff.access:manage-test-drives')->group(function () {
        Route::get('test-drives', [TestDriveController::class, 'index'])->name('test-drives.index');
        Route::get('test-drives/{testDrive}/available-slots', [TestDriveController::class, 'availableSlots'])->name('test-drives.available-slots');
        Route::patch('test-drives/{testDrive}', [TestDriveController::class, 'update'])->name('test-drives.update');
        Route::post('test-drives/{testDrive}/attendance', [TestDriveController::class, 'attendance'])
            ->middleware('staff.access:confirm-attendance')
            ->name('test-drives.attendance');
        Route::post('leads/{lead}/purchase', [LeadPurchaseController::class, 'store'])
            ->middleware('staff.access:mark-purchase')
            ->name('leads.purchase');
    });
});
