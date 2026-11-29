<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AttendanceAdminController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\OperationController;
use App\Http\Controllers\ProfileController;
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

Route::post('/login', [AuthController::class, 'login'])
    ->middleware('throttle:login');

Route::post('/admin/login', [AuthController::class, 'adminLogin'])
    ->middleware('throttle:login');

Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [ProfileController::class, 'show']);
    Route::put('/me', [ProfileController::class, 'update']);

    Route::middleware('operations.view')->group(function () {
        Route::get('/operations', [OperationController::class, 'index']);
        Route::get('/operations/{id}', [OperationController::class, 'show']);
    });

    Route::middleware('permission:operation_management')->group(function () {
        Route::post('/operations', [OperationController::class, 'store']);
        Route::put('/operations/{id}', [OperationController::class, 'update']);
        Route::post('/operations/{id}/cancel', [OperationController::class, 'cancel']);
        Route::post('/operations/{id}/complete', [OperationController::class, 'complete']);
        Route::get('/operations/{id}/signups', [OperationController::class, 'signups']);
        Route::delete('/operations/{id}/signups/{userId}', [OperationController::class, 'removeSignup']);
    });

    Route::middleware('permission:attendance_confirmation')->group(function () {
        Route::get('/admin/attendance', [AttendanceAdminController::class, 'index']);
        Route::post('/attendance/{id}/confirm', [AttendanceAdminController::class, 'confirm']);
        Route::post('/attendance/{id}/reject', [AttendanceAdminController::class, 'reject']);
        Route::post('/operations/{id}/attendance/manual', [AttendanceAdminController::class, 'manual']);
    });

    Route::post('/operations/{id}/signup', [OperationController::class, 'signup'])
        ->middleware('approved_volunteer');

    Route::middleware('approved_volunteer')->group(function () {
        Route::post('/operations/{id}/cancel-signup', [OperationController::class, 'cancelSignup']);
        Route::get('/my-tasks', [OperationController::class, 'myTasks']);
    });

    Route::middleware('permission:volunteer_approvals')->group(function () {
        Route::get('/volunteers', [VolunteerController::class, 'index']);
        Route::get('/volunteers/summary', [VolunteerController::class, 'summary']);
        Route::get('/volunteers/{id}/id-document', [VolunteerController::class, 'idDocument']);
        Route::post('/volunteers/{id}/approve', [VolunteerController::class, 'approve']);
        Route::post('/volunteers/{id}/reject', [VolunteerController::class, 'reject']);
    });

    Route::middleware('role:superadmin')->group(function () {
        Route::get('/admins', [AdminController::class, 'index']);
        Route::post('/admins', [AdminController::class, 'store']);
        Route::put('/admins/{id}', [AdminController::class, 'update']);
    });
});
