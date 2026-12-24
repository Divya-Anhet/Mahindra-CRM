<?php

use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\FieldWorkController;
use App\Http\Controllers\Api\GeneralQrController;
use App\Http\Controllers\Api\LeadController;
use App\Http\Controllers\Api\SalespersonDashboardController;
use App\Http\Controllers\Api\StaffTokenController;
use App\Http\Controllers\Api\TravelClaimController;
use App\Http\Controllers\Api\VisitController;
use App\Http\Controllers\Api\VisitQrController;
use App\Http\Controllers\Api\WhatsAppFollowUpTaskController;
use App\Http\Controllers\Api\WhatsAppWebhookController;
use App\Http\Controllers\Auth\StaffOtpController;
use App\Http\Controllers\FollowUpTaskController;
use App\Http\Controllers\Master\AppSettingsController;
use App\Http\Controllers\Master\AutoStandController;
use App\Http\Controllers\Master\BonusController;
use App\Http\Controllers\Master\CatalogAssetController;
use App\Http\Controllers\Master\FieldCoverageController;
use App\Http\Controllers\Master\LeadClassificationController;
use App\Http\Controllers\Master\LeadOrderStatusController;
use App\Http\Controllers\Master\LeadPurchaseController;
use App\Http\Controllers\Master\ReportingController;
use App\Http\Controllers\Master\ShowroomController;
use App\Http\Controllers\Master\StaffController;
use App\Http\Controllers\Master\StandThresholdController;
use App\Http\Controllers\Master\TargetRuleController;
use App\Http\Controllers\Master\TestDriveController;
use App\Http\Controllers\Master\VehicleModelController;
use App\Http\Controllers\StaffNotificationController;
use App\Http\Controllers\StaffPushDeviceController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::post('auth/login', [StaffTokenController::class, 'store'])->middleware('throttle:staff-sign-in')->name('auth.login');
    Route::post('auth/otp/request', [StaffOtpController::class, 'requestCode'])->middleware('throttle:staff-otp-request')->name('auth.otp.request');
    Route::post('auth/otp/verify', [StaffOtpController::class, 'verify'])->middleware('throttle:staff-otp-verify')->name('auth.otp.verify');

    Route::get('webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify'])->name('webhooks.whatsapp.verify');
    Route::post('webhooks/whatsapp', [WhatsAppWebhookController::class, 'handle'])
        ->middleware('throttle:whatsapp-webhook')
        ->name('webhooks.whatsapp.handle');

    Route::middleware(['auth:sanctum', 'staff.active'])->group(function () {
        Route::post('auth/logout', [StaffTokenController::class, 'destroy'])->name('auth.logout');
        Route::get('me', [StaffTokenController::class, 'show'])->name('me');
        Route::get('notifications', [StaffNotificationController::class, 'index'])->name('notifications.index');
        Route::get('notifications/unread-count', [StaffNotificationController::class, 'unreadCount'])->name('notifications.unread-count');
        Route::put('notifications/device', [StaffPushDeviceController::class, 'store'])
            ->middleware('throttle:10,1')->name('notifications.device');
        Route::post('notifications/{notification}/read', [StaffNotificationController::class, 'read'])->whereNumber('notification')->name('notifications.read');
        Route::apiResource('stands', AutoStandController::class)->only(['index', 'show'])->middleware('staff.access:view-stands');

        Route::middleware('staff.access:field-capture')->group(function () {
            Route::get('tasks', [FollowUpTaskController::class, 'index'])->name('tasks.index');
            Route::patch('tasks/{task}', [FollowUpTaskController::class, 'update'])->name('tasks.update');
            Route::get('whatsapp-follow-ups', [WhatsAppFollowUpTaskController::class, 'index'])->name('whatsapp-follow-ups.index');
            Route::post('whatsapp-follow-ups/{task}/complete', [WhatsAppFollowUpTaskController::class, 'complete'])
                ->whereNumber('task')->name('whatsapp-follow-ups.complete');
            Route::get('dashboard', SalespersonDashboardController::class)->name('dashboard');
            Route::post('stands/{stand}/visits', [VisitController::class, 'store'])->name('stands.visits.store');
            Route::get('customers', [CustomerController::class, 'index'])->name('customers.index');
            Route::get('customers/{customer}', [CustomerController::class, 'show'])->whereNumber('customer')->name('customers.show');
            Route::post('customers/{customer}/visits', [CustomerController::class, 'storeVisit'])->whereNumber('customer')->name('customers.visits.store');
            Route::get('customer-visits', [CustomerController::class, 'visits'])->name('customer-visits.index');
            Route::get('field-setup', [FieldWorkController::class, 'setup'])->name('field-setup');
            Route::post('attendance', [FieldWorkController::class, 'markAttendance'])->name('attendance.store');
            Route::get('work-activities', [FieldWorkController::class, 'index'])->name('work-activities.index');
            Route::post('work-activities', [FieldWorkController::class, 'store'])->name('work-activities.store');
            Route::post('work-activities/{activity}/claim', [TravelClaimController::class, 'store'])->whereNumber('activity')->name('work-activities.claim');
            Route::get('visits', [VisitController::class, 'index'])->name('visits.index');
            Route::get('visits/{visit}', [VisitController::class, 'show'])->name('visits.show');
            Route::patch('visits/{visit}', [VisitController::class, 'update'])->name('visits.update');
            Route::post('qr/general', [GeneralQrController::class, 'store'])->name('qr.general.store');
            Route::delete('qr/general', [GeneralQrController::class, 'revoke'])->name('qr.general.revoke');
            Route::post('visits/{visit}/qr', [VisitQrController::class, 'store'])->name('visits.qr.store');
            Route::get('visits/{visit}/qr', [VisitQrController::class, 'show'])->name('visits.qr.show');
            Route::post('visits/{visit}/qr/revoke', [VisitQrController::class, 'revoke'])->name('visits.qr.revoke');
            Route::get('leads', [LeadController::class, 'index'])->name('leads.index');
            Route::post('leads/plate-check', [LeadController::class, 'checkPlate'])->name('leads.plate-check');
            Route::post('leads', [LeadController::class, 'store'])->name('leads.store');
            Route::get('leads/{lead}', [LeadController::class, 'show'])->name('leads.show');
            Route::patch('leads/{lead}/location', [LeadController::class, 'updateLocation'])->name('leads.location.update');
            Route::patch('leads/{lead}/manual', [LeadController::class, 'updateManual'])->name('leads.manual.update');
        });

        Route::prefix('admin')->name('admin.')->middleware('staff.access:manage-master-data')->group(function () {
            Route::apiResource('users', StaffController::class)->except('destroy');
            Route::apiResource('showrooms', ShowroomController::class)->except('destroy');
            Route::apiResource('stands', AutoStandController::class)->except('destroy');
            Route::get('settings/stand-thresholds', [StandThresholdController::class, 'show'])->name('stand-thresholds.show');
            Route::patch('settings/stand-thresholds', [StandThresholdController::class, 'update'])->name('stand-thresholds.update');
            Route::get('settings', [AppSettingsController::class, 'show'])->name('settings.show');
            Route::patch('settings', [AppSettingsController::class, 'update'])->name('settings.update');
            Route::patch('settings/targets/{group}', [TargetRuleController::class, 'update'])->name('settings.targets.update');
            Route::get('models', [VehicleModelController::class, 'index'])->name('models.index');
            Route::post('models', [VehicleModelController::class, 'store'])->name('models.store');
            Route::post('models/{model}/assets', [CatalogAssetController::class, 'store'])->name('models.assets.store');
            Route::patch('assets/{asset}', [CatalogAssetController::class, 'update'])->name('assets.update');
            Route::delete('assets/{asset}', [CatalogAssetController::class, 'destroy'])->name('assets.destroy');
        });

        Route::get('admin/field-coverage', FieldCoverageController::class)
            ->middleware('staff.access:view-team-leads-reports')->name('admin.field-coverage');
        Route::get('admin/settings/targets', [TargetRuleController::class, 'show'])
            ->middleware('staff.access:view-team-leads-reports')->name('admin.settings.targets.show');

        Route::prefix('admin')->name('admin.')->middleware('staff.access:view-all-leads-reports')->group(function () {
            Route::get('leads', [ReportingController::class, 'leads'])->name('leads.index');
            Route::post('leads/{lead}/tasks', [FollowUpTaskController::class, 'store'])->name('leads.tasks.store');
            Route::post('leads/{lead}/order-status', [LeadOrderStatusController::class, 'store'])->name('leads.order-status');
            Route::patch('leads/{lead}/classification', [LeadClassificationController::class, 'update'])->name('leads.classification');
            Route::get('leads/{lead}', [ReportingController::class, 'lead'])->name('leads.show');
            Route::get('funnel', [ReportingController::class, 'funnel'])->name('funnel');
            Route::get('performance', [ReportingController::class, 'performance'])->name('performance');
            Route::get('referrals/tree', [ReportingController::class, 'referrals'])->name('referrals.tree');
        });

        Route::prefix('admin')->name('admin.')->middleware('staff.access:manage-bonuses')->group(function () {
            Route::get('bonuses', [BonusController::class, 'index'])->name('bonuses.index');
            Route::patch('bonuses/{bonus}', [BonusController::class, 'update'])->name('bonuses.update');
            Route::post('bonuses/{bonus}/reversals', [BonusController::class, 'reverse'])->name('bonuses.reverse');
        });

        Route::prefix('admin')->name('admin.')->middleware('staff.access:manage-test-drives')->group(function () {
            Route::get('test-drives', [TestDriveController::class, 'index'])->name('test-drives.index');
            Route::patch('test-drives/{testDrive}', [TestDriveController::class, 'update'])->name('test-drives.update');
            Route::post('test-drives/{testDrive}/attendance', [TestDriveController::class, 'attendance'])
                ->middleware('staff.access:confirm-attendance')
                ->name('test-drives.attendance');
            Route::post('leads/{lead}/purchase', [LeadPurchaseController::class, 'store'])
                ->middleware('staff.access:mark-purchase')
                ->name('leads.purchase');
        });
    });
});
