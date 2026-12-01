<?php

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AttendanceAdminController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CommunityController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\OperationController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SkillController;
use App\Http\Controllers\VolunteerController;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => response()->json([
    'status' => 'ok',
    'service' => 'esagip-api',
    'time' => now(),
]));

Route::get('/skills', [SkillController::class, 'index'])
    ->middleware('throttle:api');

Route::post('/register', [AuthController::class, 'register'])
    ->middleware('throttle:register');

Route::post('/register/check-email', [AuthController::class, 'checkEmail'])
    ->middleware('throttle:check-email');

Route::post('/login', [AuthController::class, 'login'])
    ->middleware('throttle:login');

Route::post('/admin/login', [AuthController::class, 'adminLogin'])
    ->middleware('throttle:login');

Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [ProfileController::class, 'show']);
    Route::put('/me', [ProfileController::class, 'update']);
    Route::post('/me/resubmit', [ProfileController::class, 'resubmit']);

    Route::middleware('role:admin,superadmin')->get('/admin/dashboard', [DashboardController::class, 'index']);

    Route::middleware('permission:reports_exports')->group(function () {
        Route::get('/admin/reports/operations', [ReportController::class, 'operations']);
        Route::get('/admin/reports/roster.csv', [ReportController::class, 'rosterCsv']);
        Route::get('/admin/reports/operations.csv', [ReportController::class, 'operationsCsv']);
    });

    Route::middleware('permission:activity_logs')->group(function () {
        Route::get('/admin/activity-logs', [ActivityLogController::class, 'index']);
        Route::get('/admin/activity-logs.csv', [ActivityLogController::class, 'exportCsv']);
    });

    Route::middleware('operations.view')->group(function () {
        Route::get('/operations', [OperationController::class, 'index']);
        Route::get('/operations/{id}', [OperationController::class, 'show'])->whereNumber('id');
    });

    Route::middleware('permission:operation_management')->group(function () {
        Route::post('/operations', [OperationController::class, 'store']);
        Route::put('/operations/{id}', [OperationController::class, 'update'])->whereNumber('id');
        Route::post('/operations/{id}/cancel', [OperationController::class, 'cancel'])->whereNumber('id');
        Route::post('/operations/{id}/complete', [OperationController::class, 'complete'])->whereNumber('id');
        Route::post('/operations/{id}/checkin-code/regenerate', [OperationController::class, 'regenerateCheckinCode'])
            ->whereNumber('id');
        Route::get('/operations/{id}/signups', [OperationController::class, 'signups'])->whereNumber('id');
        Route::delete('/operations/{id}/signups/{userId}', [OperationController::class, 'removeSignup'])
            ->whereNumber('id')
            ->whereNumber('userId');
    });

    Route::middleware('permission:attendance_confirmation')->group(function () {
        Route::get('/admin/attendance', [AttendanceAdminController::class, 'index']);
        Route::post('/attendance/{id}/confirm', [AttendanceAdminController::class, 'confirm'])->whereNumber('id');
        Route::post('/attendance/{id}/reject', [AttendanceAdminController::class, 'reject'])->whereNumber('id');
        Route::post('/operations/{id}/attendance/manual', [AttendanceAdminController::class, 'manual'])
            ->whereNumber('id');
    });

    Route::post('/operations/{id}/signup', [OperationController::class, 'signup'])
        ->middleware('approved_volunteer')
        ->whereNumber('id');

    Route::middleware('approved_volunteer')->group(function () {
        Route::get('/community', [CommunityController::class, 'index']);
        Route::post('/operations/{id}/cancel-signup', [OperationController::class, 'cancelSignup'])
            ->whereNumber('id');
        Route::get('/my-tasks', [OperationController::class, 'myTasks']);
        Route::post('/operations/{id}/checkin', [AttendanceController::class, 'checkin'])
            ->whereNumber('id');
        Route::post('/operations/{id}/checkout', [AttendanceController::class, 'checkout'])
            ->whereNumber('id');
        Route::get('/me/attendance', [AttendanceController::class, 'history']);
    });

    Route::middleware('permission:volunteer_approvals')->group(function () {
        Route::get('/volunteers', [VolunteerController::class, 'index']);
        Route::get('/volunteers/summary', [VolunteerController::class, 'summary']);
        Route::get('/volunteers/{id}/id-document', [VolunteerController::class, 'idDocument'])->whereNumber('id');
        Route::post('/volunteers/{id}/approve', [VolunteerController::class, 'approve'])->whereNumber('id');
        Route::post('/volunteers/{id}/reject', [VolunteerController::class, 'reject'])->whereNumber('id');
    });

    Route::middleware('role:superadmin')->group(function () {
        Route::get('/admins', [AdminController::class, 'index']);
        Route::post('/admins', [AdminController::class, 'store']);
        Route::put('/admins/{id}', [AdminController::class, 'update'])->whereNumber('id');
    });
});
