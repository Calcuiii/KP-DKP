<?php

use App\Http\Controllers\Api\MobileAttendanceController;
use App\Http\Controllers\Api\VerifyAttendanceParticipantController;
use App\Http\Middleware\AuthenticateAttendanceService;
use Illuminate\Support\Facades\Route;

Route::post('/participants/verify', VerifyAttendanceParticipantController::class)
    ->middleware(['throttle:60,1', AuthenticateAttendanceService::class])
    ->name('api.participants.verify');

Route::prefix('mobile')->group(function (): void {
    Route::post('/login/google', [MobileAttendanceController::class, 'login'])->middleware('throttle:10,1');
    Route::post('/login/admin', [MobileAttendanceController::class, 'loginAdmin'])->middleware('throttle:10,1');
    Route::middleware('throttle:60,1')->group(function (): void {
        Route::post('/logout', [MobileAttendanceController::class, 'logout']);
        Route::get('/attendance', [MobileAttendanceController::class, 'history']);
        Route::post('/attendance', [MobileAttendanceController::class, 'store']);
    });
});
