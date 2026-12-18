<?php

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\AdminChatController;
use App\Http\Controllers\AdminCommunityController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AdminPersonalAttendanceController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\AttendanceAdminController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CmsController;
use App\Http\Controllers\CommunityController;
use App\Http\Controllers\CommunityMapController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EmailVerificationController;
use App\Http\Controllers\FieldReportController;
use App\Http\Controllers\GoogleAuthController;
use App\Http\Controllers\GuideController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\InternalCronController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OperationCommunicationController;
use App\Http\Controllers\OperationController;
use App\Http\Controllers\OperationInvitationController;
use App\Http\Controllers\OperationRecommendationController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SkillController;
use App\Http\Controllers\VolunteerCertificateController;
use App\Http\Controllers\VolunteerController;
use App\Http\Controllers\VolunteerReadinessController;
use App\Http\Controllers\ZoneController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class);

Route::post('/internal/purge-expired-data', [InternalCronController::class, 'purgeExpiredData'])
    ->middleware('throttle:internal-cron');

Route::get('/skills', [SkillController::class, 'index'])
    ->middleware('throttle:api');

Route::get('/verify/certificates/{code}', [VolunteerCertificateController::class, 'verify'])
    ->where('code', '[A-Za-z0-9]{8,32}')
    ->middleware('throttle:api');

Route::get('/zones', [ZoneController::class, 'index'])
    ->middleware('throttle:api');

Route::get('/app-config', [CmsController::class, 'publicConfig'])
    ->middleware('throttle:api');

Route::post('/register', [AuthController::class, 'register'])
    ->middleware('throttle:register');

Route::post('/register/check-email', [AuthController::class, 'checkEmail'])
    ->middleware('throttle:check-email');

Route::post('/login', [AuthController::class, 'login'])
    ->middleware('throttle:login');

Route::post('/auth/google', [GoogleAuthController::class, 'signIn'])
    ->middleware('throttle:login');

Route::post('/forgot-password', [PasswordResetController::class, 'forgot'])
    ->middleware('throttle:forgot-password');

Route::post('/reset-password', [PasswordResetController::class, 'reset'])
    ->middleware('throttle:reset-password');

Route::post('/admin/login', [AuthController::class, 'adminLogin'])
    ->middleware('throttle:login');

Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/logout-all', [AuthController::class, 'logoutAll']);
    Route::get('/me', [ProfileController::class, 'show']);
    Route::post('/me/change-password', [ProfileController::class, 'changePassword']);
    Route::post('/me/email-verification/send', [EmailVerificationController::class, 'send'])
        ->middleware('throttle:email-verification-send');
    Route::post('/me/email-verification/verify', [EmailVerificationController::class, 'verify'])
        ->middleware('throttle:email-verification-verify');

    Route::middleware('password_changed')->group(function () {
        Route::put('/me', [ProfileController::class, 'update']);
        Route::post('/me/google/link', [GoogleAuthController::class, 'link']);
        Route::post('/me/resubmit', [ProfileController::class, 'resubmit']);
        Route::post('/me/deactivate', [ProfileController::class, 'deactivate']);
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead'])->whereNumber('id');
        Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);

    Route::middleware('role:admin,superadmin')->group(function () {
        Route::get('/admin/dashboard', [DashboardController::class, 'index']);
        Route::get('/admin/chats', [AdminChatController::class, 'index']);
        Route::get('/admin/chats/peers', [AdminChatController::class, 'peers']);
        Route::post('/admin/chats', [AdminChatController::class, 'store']);
        Route::get('/admin/me/attendance', [AdminPersonalAttendanceController::class, 'index']);
        Route::post('/admin/me/attendance/checkin', [AdminPersonalAttendanceController::class, 'checkin']);
        Route::post('/admin/me/attendance/checkout', [AdminPersonalAttendanceController::class, 'checkout']);
    });

    Route::middleware('permission:reports_exports')->group(function () {
        Route::get('/admin/analytics/readiness', [AnalyticsController::class, 'adminReadiness']);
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
        Route::get('/operations/{id}/updates', [OperationCommunicationController::class, 'indexUpdates'])->whereNumber('id');
        Route::get('/operations/{id}/messages', [OperationCommunicationController::class, 'indexMessages'])->whereNumber('id');
        Route::post('/operations/{id}/messages', [OperationCommunicationController::class, 'storeMessage'])
            ->middleware('throttle:30,1')
            ->whereNumber('id');
        Route::get('/community/map', [CommunityMapController::class, 'index']);
        Route::get('/field-reports/{id}/photo', [FieldReportController::class, 'photo'])->whereNumber('id');
    });

    Route::middleware('permission:operation_management')->group(function () {
        Route::post('/operations/scan-paper', [OperationController::class, 'scanPaper'])
            ->middleware('throttle:10,1');
        Route::post('/operations', [OperationController::class, 'store']);
        Route::put('/operations/{id}', [OperationController::class, 'update'])->whereNumber('id');
        Route::post('/operations/{id}/cancel', [OperationController::class, 'cancel'])->whereNumber('id');
        Route::post('/operations/{id}/complete', [OperationController::class, 'complete'])->whereNumber('id');
        Route::post('/operations/{id}/archive', [OperationController::class, 'archive'])->whereNumber('id');
        Route::post('/operations/{id}/unarchive', [OperationController::class, 'unarchive'])->whereNumber('id');
        Route::post('/operations/{id}/checkin-code/regenerate', [OperationController::class, 'regenerateCheckinCode'])
            ->whereNumber('id');
        Route::get('/operations/{id}/signups', [OperationController::class, 'signups'])->whereNumber('id');
        Route::get('/operations/{id}/recommended-volunteers', [OperationRecommendationController::class, 'recommendedVolunteers'])
            ->whereNumber('id');
        Route::post('/operations/{id}/invite', [OperationInvitationController::class, 'invite'])
            ->whereNumber('id');
        Route::delete('/operations/{id}/signups/{userId}', [OperationController::class, 'removeSignup'])
            ->whereNumber('id')
            ->whereNumber('userId');
        Route::get('/admin/field-reports', [FieldReportController::class, 'adminIndex']);
        Route::post('/admin/field-reports/{id}/convert', [FieldReportController::class, 'convert'])
            ->whereNumber('id');
        Route::post('/admin/field-reports/{id}/triage', [FieldReportController::class, 'triage'])
            ->whereNumber('id');
        Route::post('/operations/{id}/updates', [OperationCommunicationController::class, 'storeUpdate'])
            ->whereNumber('id');
        Route::post('/admin/notifications/broadcast', [NotificationController::class, 'broadcast']);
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

    Route::middleware('permission:community_publishing')->group(function () {
        Route::get('/admin/community-items', [AdminCommunityController::class, 'indexItems']);
        Route::post('/admin/community-items', [AdminCommunityController::class, 'storeItem']);
        Route::put('/admin/community-items/{id}', [AdminCommunityController::class, 'updateItem'])->whereNumber('id');
        Route::post('/admin/community-items/{id}/publish', [AdminCommunityController::class, 'publishItem'])->whereNumber('id');
        Route::post('/admin/community-items/{id}/archive', [AdminCommunityController::class, 'archiveItem'])->whereNumber('id');

        Route::get('/admin/evacuation-centers', [AdminCommunityController::class, 'indexEvacuationCenters']);
        Route::post('/admin/evacuation-centers', [AdminCommunityController::class, 'storeEvacuationCenter']);
        Route::put('/admin/evacuation-centers/{id}', [AdminCommunityController::class, 'updateEvacuationCenter'])->whereNumber('id');
        Route::delete('/admin/evacuation-centers/{id}', [AdminCommunityController::class, 'destroyEvacuationCenter'])->whereNumber('id');

        Route::get('/admin/emergency-contacts', [AdminCommunityController::class, 'indexEmergencyContacts']);
        Route::post('/admin/emergency-contacts', [AdminCommunityController::class, 'storeEmergencyContact']);
        Route::put('/admin/emergency-contacts/{id}', [AdminCommunityController::class, 'updateEmergencyContact'])->whereNumber('id');
        Route::delete('/admin/emergency-contacts/{id}', [AdminCommunityController::class, 'destroyEmergencyContact'])->whereNumber('id');

        Route::get('/admin/preparedness-tips', [AdminCommunityController::class, 'indexPreparednessTips']);
        Route::post('/admin/preparedness-tips', [AdminCommunityController::class, 'storePreparednessTip']);
        Route::put('/admin/preparedness-tips/{id}', [AdminCommunityController::class, 'updatePreparednessTip'])->whereNumber('id');
        Route::delete('/admin/preparedness-tips/{id}', [AdminCommunityController::class, 'destroyPreparednessTip'])->whereNumber('id');

        Route::get('/admin/app-help-entries', [AdminCommunityController::class, 'indexAppHelpEntries']);
        Route::post('/admin/app-help-entries', [AdminCommunityController::class, 'storeAppHelpEntry']);
        Route::put('/admin/app-help-entries/{id}', [AdminCommunityController::class, 'updateAppHelpEntry'])->whereNumber('id');
        Route::delete('/admin/app-help-entries/{id}', [AdminCommunityController::class, 'destroyAppHelpEntry'])->whereNumber('id');
    });

    Route::middleware('approved_volunteer')->group(function () {
        Route::get('/operations/recommended', [OperationRecommendationController::class, 'recommendedOperations']);
        Route::get('/volunteer/readiness-summary', [AnalyticsController::class, 'volunteerSummary']);
        Route::get('/field-reports', [FieldReportController::class, 'index']);
        Route::post('/field-reports', [FieldReportController::class, 'store']);
        Route::post('/field-reports/{id}/upvote', [FieldReportController::class, 'toggleUpvote'])
            ->whereNumber('id');
        Route::get('/community', [CommunityController::class, 'index']);
        Route::get('/evacuation-centers', [CommunityController::class, 'evacuationCenters']);
        Route::get('/emergency-contacts', [CommunityController::class, 'emergencyContacts']);
        Route::get('/preparedness-tips', [CommunityController::class, 'preparednessTips']);
        Route::post('/operations/{id}/cancel-signup', [OperationController::class, 'cancelSignup'])
            ->whereNumber('id');
        Route::get('/my-tasks', [OperationController::class, 'myTasks']);
        Route::get('/my-invitations', [OperationInvitationController::class, 'myInvitations']);
        Route::post('/operations/{id}/accept-invitation', [OperationInvitationController::class, 'accept'])
            ->whereNumber('id');
        Route::post('/operations/{id}/decline-invitation', [OperationInvitationController::class, 'decline'])
            ->whereNumber('id');
        Route::post('/operations/{id}/checkin', [AttendanceController::class, 'checkin'])
            ->whereNumber('id');
        Route::post('/operations/{id}/checkout', [AttendanceController::class, 'checkout'])
            ->whereNumber('id');
        Route::get('/me/attendance', [AttendanceController::class, 'history']);
        Route::get('/me/digital-id', [VolunteerCertificateController::class, 'digitalId']);
        Route::get('/me/certificates', [VolunteerCertificateController::class, 'index']);
        Route::post('/me/certificates', [VolunteerCertificateController::class, 'store']);
        Route::get('/me/readiness', [VolunteerReadinessController::class, 'show']);
        Route::patch('/me/readiness', [VolunteerReadinessController::class, 'update']);
        Route::get('/training-modules', [VolunteerReadinessController::class, 'indexModules']);
        Route::get('/training-modules/{id}', [VolunteerReadinessController::class, 'showModule'])->whereNumber('id');
        Route::post('/training-modules/{id}/quiz', [VolunteerReadinessController::class, 'submitQuiz'])->whereNumber('id');
        Route::post('/guide/ask', [GuideController::class, 'ask'])
            ->middleware('throttle:guide');
    });

    Route::middleware('permission:volunteer_approvals')->group(function () {
        Route::get('/volunteers', [VolunteerController::class, 'index']);
        Route::get('/volunteers/summary', [VolunteerController::class, 'summary']);
        Route::get('/volunteers/{id}/id-document', [VolunteerController::class, 'idDocument'])->whereNumber('id');
        Route::get('/volunteers/{id}/selfie', [VolunteerController::class, 'selfie'])->whereNumber('id');
        Route::post('/volunteers/{id}/approve', [VolunteerController::class, 'approve'])->whereNumber('id');
        Route::post('/volunteers/{id}/reject', [VolunteerController::class, 'reject'])->whereNumber('id');
        Route::post('/volunteers/{id}/archive', [VolunteerController::class, 'archive'])->whereNumber('id');
        Route::post('/volunteers/{id}/reactivate', [VolunteerController::class, 'reactivate'])->whereNumber('id');
        Route::post('/volunteers/{id}/restore', [VolunteerController::class, 'restore'])->whereNumber('id');
    });

    Route::middleware('role:superadmin')->group(function () {
        Route::get('/admins', [AdminController::class, 'index']);
        Route::get('/admin/cms', [CmsController::class, 'index']);
        Route::put('/admin/cms', [CmsController::class, 'update']);
        Route::post('/admins', [AdminController::class, 'store']);
        Route::put('/admins/{id}', [AdminController::class, 'update'])->whereNumber('id');
    });
    });
});
