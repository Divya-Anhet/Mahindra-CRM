<?php

use App\Http\Controllers\Auth\StaffSessionController;
use App\Http\Controllers\Master\AdminLeadController;
use App\Http\Controllers\Master\AppSettingsController;
use App\Http\Controllers\Master\AutoStandController;
use App\Http\Controllers\Master\CatalogAssetController;
use App\Http\Controllers\Master\LeadPurchaseController;
use App\Http\Controllers\Master\ShowroomController;
use App\Http\Controllers\Master\StaffController;
use App\Http\Controllers\Master\StandThresholdController;
use App\Http\Controllers\Master\TestDriveController;
use App\Http\Controllers\Master\VehicleModelController;
use App\Http\Controllers\PublicQrLeadController;
use Illuminate\Support\Facades\Route;

Route::get('p/q/{token}', [PublicQrLeadController::class, 'show'])->name('public.qr.show');
Route::post('p/q/{token}/leads', [PublicQrLeadController::class, 'store'])
    ->middleware('throttle:qr-lead-capture')
    ->name('public.qr.store');

Route::middleware('guest')->group(function () {
    Route::get('login', [StaffSessionController::class, 'create'])->name('login');
    Route::post('login', [StaffSessionController::class, 'store'])->middleware('throttle:staff-sign-in');
});

Route::middleware(['auth:web', 'staff.active:web'])->group(function () {
    Route::view('/', 'dashboard')->name('dashboard');
    Route::post('logout', [StaffSessionController::class, 'destroy'])->name('logout');

    Route::prefix('admin')->name('admin.')->middleware('staff.access:manage-master-data')->group(function () {
        Route::resource('users', StaffController::class)->except(['show', 'destroy']);
        Route::resource('showrooms', ShowroomController::class)->except(['show', 'destroy']);
        Route::resource('stands', AutoStandController::class)->parameters(['stands' => 'stand'])->except(['show', 'destroy']);
        Route::get('settings/stand-thresholds', [StandThresholdController::class, 'show'])->name('stand-thresholds.show');
        Route::patch('settings/stand-thresholds', [StandThresholdController::class, 'update'])->name('stand-thresholds.update');
        Route::get('settings', [AppSettingsController::class, 'show'])->name('settings.show');
        Route::patch('settings', [AppSettingsController::class, 'update'])->name('settings.update');
        Route::get('models', [VehicleModelController::class, 'index'])->name('models.index');
        Route::get('models/create', [VehicleModelController::class, 'create'])->name('models.create');
        Route::post('models', [VehicleModelController::class, 'store'])->name('models.store');
        Route::post('models/{model}/assets', [CatalogAssetController::class, 'store'])->name('models.assets.store');
        Route::patch('assets/{asset}', [CatalogAssetController::class, 'update'])->name('assets.update');
        Route::post('leads/{lead}/withdraw-consent', [AdminLeadController::class, 'withdrawConsent'])->name('leads.withdraw-consent');
    });

    Route::prefix('admin')->name('admin.')->middleware('staff.access:manage-test-drives')->group(function () {
        Route::get('test-drives', [TestDriveController::class, 'index'])->name('test-drives.index');
        Route::patch('test-drives/{testDrive}', [TestDriveController::class, 'update'])->name('test-drives.update');
        Route::post('test-drives/{testDrive}/attendance', [TestDriveController::class, 'attendance'])->name('test-drives.attendance');
        Route::get('leads/{lead}', [AdminLeadController::class, 'show'])->name('leads.show');
        Route::post('leads/{lead}/purchase', [LeadPurchaseController::class, 'store'])->name('leads.purchase');
    });
});
