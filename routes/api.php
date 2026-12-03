<?php

use App\Http\Controllers\Api\StaffTokenController;
use App\Http\Controllers\Master\AutoStandController;
use App\Http\Controllers\Master\ShowroomController;
use App\Http\Controllers\Master\StaffController;
use App\Http\Controllers\Master\StandThresholdController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::post('auth/login', [StaffTokenController::class, 'store'])->middleware('throttle:staff-sign-in')->name('auth.login');

    Route::middleware(['auth:sanctum', 'staff.active'])->group(function () {
        Route::post('auth/logout', [StaffTokenController::class, 'destroy'])->name('auth.logout');
        Route::get('me', [StaffTokenController::class, 'show'])->name('me');
        Route::apiResource('stands', AutoStandController::class)->only(['index', 'show'])->middleware('staff.access:view-stands');

        Route::prefix('admin')->name('admin.')->middleware('staff.access:manage-master-data')->group(function () {
            Route::apiResource('users', StaffController::class)->except('destroy');
            Route::apiResource('showrooms', ShowroomController::class)->except('destroy');
            Route::apiResource('stands', AutoStandController::class)->except('destroy');
            Route::get('settings/stand-thresholds', [StandThresholdController::class, 'show'])->name('stand-thresholds.show');
            Route::patch('settings/stand-thresholds', [StandThresholdController::class, 'update'])->name('stand-thresholds.update');
        });
    });
});
