<?php

use App\Http\Controllers\Auth\StaffSessionController;
use App\Http\Controllers\Master\AutoStandController;
use App\Http\Controllers\Master\ShowroomController;
use App\Http\Controllers\Master\StaffController;
use App\Http\Controllers\Master\StandThresholdController;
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

Route::middleware(['auth:web', 'staff.active'])->group(function () {
    Route::view('/', 'dashboard')->name('dashboard');
    Route::post('logout', [StaffSessionController::class, 'destroy'])->name('logout');

    Route::prefix('admin')->name('admin.')->middleware('staff.access:manage-master-data')->group(function () {
        Route::resource('users', StaffController::class)->except(['show', 'destroy']);
        Route::resource('showrooms', ShowroomController::class)->except(['show', 'destroy']);
        Route::resource('stands', AutoStandController::class)->parameters(['stands' => 'stand'])->except(['show', 'destroy']);
        Route::get('settings/stand-thresholds', [StandThresholdController::class, 'show'])->name('stand-thresholds.show');
        Route::patch('settings/stand-thresholds', [StandThresholdController::class, 'update'])->name('stand-thresholds.update');
    });
});
