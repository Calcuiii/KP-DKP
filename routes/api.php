<?php

use App\Http\Controllers\Api\MobileAdminAttendanceController;
use App\Http\Controllers\Api\MobileAdminOfficeController;
use App\Http\Controllers\Api\MobileAttendanceController;
use App\Http\Controllers\Api\MobileLeaveController;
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

        Route::get('/admin/attendance', [MobileAdminAttendanceController::class, 'index']);
        Route::get('/admin/attendance/{application}', [MobileAdminAttendanceController::class, 'show'])
            ->whereNumber('application');
        Route::post('/admin/attendance/export', [MobileAdminAttendanceController::class, 'exportLink']);
        Route::get('/admin/schedule', [MobileAdminAttendanceController::class, 'schedule']);
        Route::match(['put', 'post'], '/admin/schedule', [MobileAdminAttendanceController::class, 'updateSchedule'])
            ->middleware('throttle:20,1,mobile-admin-schedule');

        Route::get('/admin/office', [MobileAdminOfficeController::class, 'show']);
        Route::match(['put', 'post'], '/admin/office', [MobileAdminOfficeController::class, 'activate'])
            ->middleware('throttle:20,1,mobile-admin-office');

        Route::get('/leave', [MobileLeaveController::class, 'index']);
        Route::post('/leave', [MobileLeaveController::class, 'store'])->middleware('throttle:20,1,mobile-leave');
        Route::get('/admin/leave', [MobileLeaveController::class, 'adminIndex']);
        Route::post('/admin/leave/{leave}/seen', [MobileLeaveController::class, 'markSeen'])->whereNumber('leave');
        Route::get('/admin/leave/{leave}/attachment', [MobileLeaveController::class, 'attachment'])->whereNumber('leave');
        Route::post('/admin/leave/{leave}/attachment-link', [MobileLeaveController::class, 'attachmentLink'])
            ->whereNumber('leave');
    });
    Route::get('/admin/leave/{leave}/download', [MobileLeaveController::class, 'download'])
        ->whereNumber('leave')
        ->middleware(['signed', 'throttle:30,1'])
        ->name('mobile.admin.leave.download');
    Route::get('/admin/attendance/export/{user}', [MobileAdminAttendanceController::class, 'download'])
        ->whereNumber('user')
        ->middleware(['signed', 'throttle:30,1'])
        ->name('mobile.admin.attendance.xlsx');
});
