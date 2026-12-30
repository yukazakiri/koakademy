<?php

declare(strict_types=1);

use App\Filament\Resources\StudentEnrollments\Api\StudentEnrollmentController;
use App\Http\Controllers\AdministratorAuditLogController;
use App\Http\Controllers\AdministratorGradeReleaseController;
use App\Http\Controllers\AdministratorStudentDocumentController;
use App\Http\Controllers\AdministratorStudentDuplicateController;
use App\Http\Controllers\AdministratorStudentManagementController;
use App\Http\Controllers\Api\ActiveJobsController;
use App\Http\Controllers\Api\OrganizationController;
use App\Http\Controllers\Api\V1\AdminCredentialRequestApiController;
use App\Http\Controllers\Api\V1\AdminDashboardDeskApiController;
use App\Http\Controllers\Api\V1\AdminDeltaSyncApiController;
use App\Http\Controllers\Api\V1\AdminDocumentTemplateSettingsApiController;
use App\Http\Controllers\Api\V1\AdminEnrollmentDocumentApiController;
use App\Http\Controllers\Api\V1\AdminEnrollmentManagementApiController;
use App\Http\Controllers\Api\V1\AdminEnrollmentOperationsApiController;
use App\Http\Controllers\Api\V1\AdminGlobalSearchApiController;
use App\Http\Controllers\Api\V1\AdminGradingSettingsApiController;
use App\Http\Controllers\Api\V1\AdminPortalController;
use App\Http\Controllers\Api\V1\AdminPushNotificationApiController;
use App\Http\Controllers\Api\V1\AdminRecordsApiController;
use App\Http\Controllers\Api\V1\AdminReportingApiController;
use App\Http\Controllers\Api\V1\AdminStudentIdCardApiController;
use App\Http\Controllers\Api\V1\AdminStudentManagementApiController;
use App\Http\Controllers\Api\V1\AdminTransactionAnalyticsApiController;
use App\Http\Controllers\Api\V1\AdminTuitionUpdateRequestApiController;
use App\Http\Controllers\Api\V1\AdminUserManagementApiController;
use App\Http\Controllers\Api\V1\AiCopilotApiController;
use App\Http\Controllers\Api\V1\Auth\AuthTokenController;
use App\Http\Controllers\Api\V1\Auth\MobileMfaController;
use App\Http\Controllers\Api\V1\Auth\MobilePasskeyAuthController;
use App\Http\Controllers\Api\V1\Auth\MobileSocialAuthController;
use App\Http\Controllers\Api\V1\Auth\SignupController;
use App\Http\Controllers\Api\V1\ClassEnrollmentController;
use App\Http\Controllers\Api\V1\ClassPostController;
use App\Http\Controllers\Api\V1\DesktopBootstrapController;
use App\Http\Controllers\Api\V1\Faculty\FacultyClassApiController;
use App\Http\Controllers\Api\V1\Faculty\FacultyController;
use App\Http\Controllers\Api\V1\Faculty\FacultyPortalController;
use App\Http\Controllers\Api\V1\GeneralSettingController;
use App\Http\Controllers\Api\V1\GuardianCompanionApiController;
use App\Http\Controllers\Api\V1\HelpTicketApiController;
use App\Http\Controllers\Api\V1\NotificationApiController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\PublicMobileConfigController;
use App\Http\Controllers\Api\V1\PublicWebsiteController;
use App\Http\Controllers\Api\V1\StudentAlumniController;
use App\Http\Controllers\Api\V1\StudentClassApiController;
use App\Http\Controllers\Api\V1\StudentCredentialRequestApiController;
use App\Http\Controllers\Api\V1\StudentDocumentApiController;
use App\Http\Controllers\Api\V1\StudentEnrollmentApiController;
use App\Http\Controllers\Api\V1\StudentFinanceDocumentApiController;
use App\Http\Controllers\Api\V1\StudentPortalController;
use App\Http\Controllers\Api\V1\StudentTuitionUpdateRequestApiController;
use App\Http\Controllers\Api\V1\StudentVerificationController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware(['auth:sanctum', 'api.ability', 'throttle:60,1']);

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    Route::prefix('public')->name('public.')->group(function (): void {
        Route::get('/mobile-config', PublicMobileConfigController::class)->middleware('throttle:60,1')->name('mobile-config');
        Route::get('/settings', [GeneralSettingController::class, 'publicWebsiteSettings'])->middleware('throttle:60,1')->name('settings');
        Route::get('/enrollment-status', [PublicWebsiteController::class, 'enrollmentStatus'])->middleware('throttle:60,1')->name('enrollment-status');
        Route::get('/announcements', [PublicWebsiteController::class, 'announcements'])->middleware('throttle:60,1')->name('announcements');
        Route::get('/events', [PublicWebsiteController::class, 'events'])->middleware('throttle:60,1')->name('events');
    });

    Route::middleware(['auth:sanctum', 'api.ability', 'throttle:60,1'])->prefix('profile')->name('profile.')->group(function (): void {
        Route::get('/me', [ProfileController::class, 'show'])->name('me');
        Route::match(['put', 'patch'], '/me', [ProfileController::class, 'update'])->name('me.update');
        Route::post('/email-change/reauth-code', [App\Http\Controllers\EmailChangeController::class, 'sendReauthCode'])->middleware('throttle:3,1')->name('email-change.reauth-code');
        Route::delete('/email-change', [App\Http\Controllers\EmailChangeController::class, 'cancelPending'])->name('email-change.cancel');
        Route::post('/avatar', [ProfileController::class, 'uploadAvatar'])->middleware('throttle:15,1')->name('avatar.store');
        Route::delete('/avatar', [ProfileController::class, 'deleteAvatar'])->name('avatar.destroy');
        Route::match(['put', 'patch'], '/student', [ProfileController::class, 'updateStudent'])->name('student.update');
        Route::match(['put', 'patch'], '/faculty', [ProfileController::class, 'updateFaculty'])->name('faculty.update');
        Route::get('/calendar-feed', [ProfileController::class, 'calendarFeed'])->name('calendar-feed.show');
        Route::post('/calendar-feed/regenerate', [ProfileController::class, 'regenerateCalendarFeed'])->middleware('throttle:10,1')->name('calendar-feed.regenerate');
    });

    Route::middleware(['auth:sanctum', 'api.ability', 'throttle:30,1'])->prefix('ai')->name('ai.')->group(function (): void {
        Route::get('/agents', [AiCopilotApiController::class, 'agents'])->name('agents');
        Route::get('/conversations', [AiCopilotApiController::class, 'conversations'])->name('conversations.index');
        Route::get('/conversations/{conversationId}', [AiCopilotApiController::class, 'showConversation'])->name('conversations.show');
        Route::post('/chat', [AiCopilotApiController::class, 'chat'])->middleware('throttle:20,1')->name('chat');
    });

    Route::middleware(['auth:sanctum', 'api.ability', 'throttle:60,1'])->prefix('student')->name('student.')->group(function (): void {
        Route::get('/portal', StudentPortalController::class)->name('portal');
        Route::match(['put', 'patch'], '/alumni/career', [StudentAlumniController::class, 'updateCareer'])->middleware('throttle:20,1')->name('alumni.career.update');
        Route::post('/events/{event}/rsvp', [StudentAlumniController::class, 'toggleEventRsvp'])->whereNumber('event')->middleware('throttle:30,1')->name('events.rsvp');
        Route::get('/credential-requests', [StudentCredentialRequestApiController::class, 'index'])->name('credential-requests.index');
        Route::post('/credential-requests', [StudentCredentialRequestApiController::class, 'store'])->middleware('throttle:20,1')->name('credential-requests.store');
        Route::delete('/credential-requests/{credentialRequest}', [StudentCredentialRequestApiController::class, 'destroy'])->whereNumber('credentialRequest')->name('credential-requests.destroy');
        Route::get('/enrollment/options', [StudentEnrollmentApiController::class, 'options'])->name('enrollment.options');
        Route::post('/enrollment/submit', [StudentEnrollmentApiController::class, 'submit'])->middleware('throttle:10,1')->name('enrollment.submit');
        Route::get('/enrollments/load-changes', [StudentEnrollmentApiController::class, 'loadChangesIndex'])->name('enrollments.load-changes.index');
        Route::post('/enrollments/load-changes/preview', [StudentEnrollmentApiController::class, 'loadChangesPreview'])->middleware('throttle:30,1')->name('enrollments.load-changes.preview');
        Route::post('/enrollments/load-changes', [StudentEnrollmentApiController::class, 'loadChangesStore'])->middleware('throttle:15,1')->name('enrollments.load-changes.store');
        Route::get('/enrollments/waitlists', [StudentEnrollmentApiController::class, 'waitlists'])->name('enrollments.waitlists');
        Route::get('/guardian-links', [GuardianCompanionApiController::class, 'index'])->name('guardian-links.index');
        Route::post('/guardian-links', [GuardianCompanionApiController::class, 'store'])->middleware('throttle:15,1')->name('guardian-links.store');
        Route::delete('/guardian-links/{link}', [GuardianCompanionApiController::class, 'destroy'])->whereNumber('link')->name('guardian-links.destroy');
        Route::get('/documents', [StudentDocumentApiController::class, 'index'])->name('documents.index');
        Route::post('/documents', [StudentDocumentApiController::class, 'store'])->middleware('throttle:20,1')->name('documents.store');
        Route::delete('/documents/{documentType}', [StudentDocumentApiController::class, 'destroy'])->name('documents.destroy');
        Route::get('/documents/{documentType}/file', [StudentDocumentApiController::class, 'download'])->middleware('throttle:30,1')->name('documents.file');
        Route::get('/tuition-update-requests', [StudentTuitionUpdateRequestApiController::class, 'index'])->name('tuition-update-requests.index');
        Route::post('/tuition-update-requests', [StudentTuitionUpdateRequestApiController::class, 'store'])->middleware('throttle:20,1')->name('tuition-update-requests.store');
        Route::delete('/tuition-update-requests/{tuitionUpdateRequest}', [StudentTuitionUpdateRequestApiController::class, 'destroy'])->whereNumber('tuitionUpdateRequest')->name('tuition-update-requests.destroy');
        Route::get('/tuition-update-requests/receipts/{receipt}', [StudentTuitionUpdateRequestApiController::class, 'showReceipt'])->whereNumber('receipt')->middleware('throttle:30,1')->name('tuition-update-requests.receipts.show');
        Route::prefix('finance')->name('finance.')->group(function (): void {
            Route::post('/soa/issue', [StudentFinanceDocumentApiController::class, 'issueSoa'])->middleware('throttle:15,1')->name('soa.issue');
            Route::get('/soa/{issuance}/download', [StudentFinanceDocumentApiController::class, 'downloadSoa'])->middleware('throttle:30,1')->name('soa.download');
            Route::get('/assessment/download', [StudentFinanceDocumentApiController::class, 'downloadAssessment'])->middleware('throttle:30,1')->name('assessment.download');
            Route::get('/receipts/{transaction}/download', [StudentFinanceDocumentApiController::class, 'downloadReceipt'])->whereNumber('transaction')->middleware('throttle:30,1')->name('receipts.download');
        });
        Route::prefix('classes')->name('classes.')->group(function (): void {
            Route::get('/', [StudentClassApiController::class, 'index'])->name('index');
            Route::get('/{class}', [StudentClassApiController::class, 'show'])->whereNumber('class')->name('show');
            Route::get('/{class}/attendance', [StudentClassApiController::class, 'attendance'])->whereNumber('class')->name('attendance');
            Route::post('/{class}/attendance/check-in', [StudentClassApiController::class, 'qrCheckIn'])->whereNumber('class')->middleware('throttle:20,1')->name('attendance.check-in');
            Route::post('/{class}/attendance/{session}/excuse', [StudentClassApiController::class, 'submitExcuseSlip'])->whereNumber(['class', 'session'])->middleware('throttle:15,1')->name('attendance.excuse');
            Route::post('/{class}/posts/{post}/submit', [StudentClassApiController::class, 'submit'])->whereNumber(['class', 'post'])->middleware('throttle:30,1')->name('posts.submit');
            Route::post('/{class}/posts/{post}/quiz-attempt', [StudentClassApiController::class, 'submitQuizAttempt'])->whereNumber(['class', 'post'])->middleware('throttle:30,1')->name('posts.quiz-attempt');
            Route::post('/{class}/posts/{post}/unsubmit', [StudentClassApiController::class, 'unsubmit'])->whereNumber(['class', 'post'])->middleware('throttle:30,1')->name('posts.unsubmit');
            Route::get('/{class}/posts/{post}/comments', [StudentClassApiController::class, 'comments'])->whereNumber(['class', 'post'])->name('posts.comments.index');
            Route::post('/{class}/posts/{post}/comments', [StudentClassApiController::class, 'storeComment'])->whereNumber(['class', 'post'])->middleware('throttle:30,1')->name('posts.comments.store');
            Route::delete('/{class}/posts/{post}/comments/{comment}', [StudentClassApiController::class, 'destroyComment'])->whereNumber(['class', 'post', 'comment'])->name('posts.comments.destroy');
            Route::get('/{class}/posts/attachments/{file}', [StudentClassApiController::class, 'downloadPostAttachment'])->whereNumber('class')->middleware('throttle:30,1')->name('posts.attachments.download');
            Route::get('/{class}/posts/{post}/submissions/attachments/{file}', [StudentClassApiController::class, 'downloadSubmissionAttachment'])->whereNumber(['class', 'post'])->middleware('throttle:30,1')->name('posts.submissions.attachments.download');
        });
    });

    Route::middleware(['throttle:30,1'])->prefix('guardian')->name('guardian.')->group(function (): void {
        Route::get('/summary', [GuardianCompanionApiController::class, 'summary'])->name('summary');
    });

    Route::middleware(['auth:sanctum', 'api.ability', 'throttle:60,1'])->prefix('faculty')->name('faculty.')->group(function (): void {
        Route::get('/portal', FacultyPortalController::class)->middleware('api.etag')->name('portal');
        Route::get('/search', [FacultyPortalController::class, 'search'])->name('search');
        Route::post('/classes/{class}/interventions', [FacultyPortalController::class, 'sendIntervention'])->whereNumber('class')->middleware('throttle:30,1')->name('classes.interventions.store');
    });

    Route::middleware(['auth:sanctum', 'api.ability', 'throttle:60,1'])->prefix('faculty/classes')->name('faculty.classes.')->group(function (): void {
        Route::get('/{class}/topics', [FacultyClassApiController::class, 'topics'])->whereNumber('class')->name('topics.index');
        Route::post('/{class}/topics', [FacultyClassApiController::class, 'storeTopic'])->whereNumber('class')->name('topics.store');
        Route::match(['put', 'patch'], '/{class}/topics/{topic}', [FacultyClassApiController::class, 'updateTopic'])->whereNumber(['class', 'topic'])->name('topics.update');
        Route::delete('/{class}/topics/{topic}', [FacultyClassApiController::class, 'destroyTopic'])->whereNumber(['class', 'topic'])->name('topics.destroy');
        Route::post('/{class}/topics/reorder', [FacultyClassApiController::class, 'reorderTopics'])->whereNumber('class')->name('topics.reorder');

        Route::get('/{class}/posts', [FacultyClassApiController::class, 'posts'])->whereNumber('class')->name('posts.index');
        Route::post('/{class}/posts', [FacultyClassApiController::class, 'storePost'])->whereNumber('class')->name('posts.store');
        Route::match(['put', 'patch'], '/{class}/posts/{post}', [FacultyClassApiController::class, 'updatePost'])->whereNumber(['class', 'post'])->name('posts.update');
        Route::delete('/{class}/posts/{post}', [FacultyClassApiController::class, 'destroyPost'])->whereNumber(['class', 'post'])->name('posts.destroy');
        Route::get('/{class}/posts/{post}/submissions', [FacultyClassApiController::class, 'submissions'])->whereNumber(['class', 'post'])->name('posts.submissions.index');
        Route::post('/{class}/posts/{post}/submissions/excuse', [FacultyClassApiController::class, 'excuseSubmission'])->whereNumber(['class', 'post'])->name('posts.submissions.excuse');
        Route::post('/{class}/posts/{post}/submissions/bulk-action', [FacultyClassApiController::class, 'bulkSubmissionAction'])->whereNumber(['class', 'post'])->name('posts.submissions.bulk-action');
        Route::post('/{class}/posts/{post}/submissions/{submission}/grade', [FacultyClassApiController::class, 'gradeSubmission'])->whereNumber(['class', 'post', 'submission'])->name('posts.submissions.grade');
        Route::post('/{class}/clone-blueprint', [FacultyClassApiController::class, 'cloneBlueprint'])->whereNumber('class')->name('clone-blueprint');
        Route::get('/{class}/posts/{post}/comments', [FacultyClassApiController::class, 'comments'])->whereNumber(['class', 'post'])->name('posts.comments.index');
        Route::post('/{class}/posts/{post}/comments', [FacultyClassApiController::class, 'storeComment'])->whereNumber(['class', 'post'])->middleware('throttle:30,1')->name('posts.comments.store');
        Route::delete('/{class}/posts/{post}/comments/{comment}', [FacultyClassApiController::class, 'destroyComment'])->whereNumber(['class', 'post', 'comment'])->name('posts.comments.destroy');
        Route::get('/{class}/posts/attachments/{file}', [FacultyClassApiController::class, 'downloadPostAttachment'])->whereNumber('class')->middleware('throttle:30,1')->name('posts.attachments.download');
        Route::get('/{class}/posts/{post}/submissions/attachments/{file}', [FacultyClassApiController::class, 'downloadSubmissionAttachment'])->whereNumber(['class', 'post'])->middleware('throttle:30,1')->name('posts.submissions.attachments.download');

        Route::get('/{class}/grading-setup', [FacultyClassApiController::class, 'gradingSetup'])->whereNumber('class')->name('grading-setup.show');
        Route::put('/{class}/grading-setup', [FacultyClassApiController::class, 'updateGradingSetup'])->whereNumber('class')->name('grading-setup.update');
        Route::get('/{class}/classwork-gradebook', [FacultyClassApiController::class, 'classworkGradebook'])->whereNumber('class')->name('classwork-gradebook');
        Route::get('/{class}/grades/sync-preview', [FacultyClassApiController::class, 'previewSync'])->whereNumber('class')->name('grades.sync-preview');
        Route::post('/{class}/grades/sync-from-classwork', [FacultyClassApiController::class, 'syncFromClasswork'])->whereNumber('class')->name('grades.sync-from-classwork');
    });

    Route::middleware(['auth:sanctum', 'api.ability', 'throttle:60,1'])->prefix('help')->name('help.')->group(function (): void {
        Route::get('/tickets', [HelpTicketApiController::class, 'index'])->name('tickets.index');
        Route::post('/tickets', [HelpTicketApiController::class, 'store'])->middleware('throttle:20,1')->name('tickets.store');
        Route::get('/tickets/{ticket}', [HelpTicketApiController::class, 'show'])->whereNumber('ticket')->name('tickets.show');
        Route::post('/tickets/{ticket}/reply', [HelpTicketApiController::class, 'reply'])->whereNumber('ticket')->middleware('throttle:30,1')->name('tickets.reply');
    });

    Route::middleware(['auth:sanctum', 'api.ability', 'throttle:60,1'])->prefix('notifications')->name('notifications.')->group(function (): void {
        Route::get('/', [NotificationApiController::class, 'index'])->name('index');
        Route::delete('/', [NotificationApiController::class, 'clear'])->name('clear');
        Route::post('/read-all', [NotificationApiController::class, 'markAllAsRead'])->name('read-all');
        Route::post('/clear', [NotificationApiController::class, 'clear'])->name('clear.post');
        Route::post('/devices', [NotificationApiController::class, 'registerDevice'])->middleware('throttle:30,1')->name('devices.store');
        Route::delete('/devices', [NotificationApiController::class, 'unregisterDevice'])->middleware('throttle:30,1')->name('devices.destroy');
        Route::post('/devices/test', [NotificationApiController::class, 'sendTestPush'])->middleware('throttle:10,1')->name('devices.test');
        Route::post('/{id}/read', [NotificationApiController::class, 'markAsRead'])->name('read');
        Route::post('/{id}/unread', [NotificationApiController::class, 'markAsUnread'])->name('unread');
        Route::delete('/{id}', [NotificationApiController::class, 'destroy'])->name('destroy');
    });

    Route::post('/broadcasting/auth', [NotificationApiController::class, 'broadcastAuth'])
        ->middleware(['auth:sanctum', 'api.ability:mobile:read', 'throttle:60,1'])
        ->name('broadcasting.auth');

    Route::middleware(['auth:sanctum', 'api.ability', 'throttle:300,1'])->prefix('desktop')->name('desktop.')->group(function (): void {
        Route::get('/bootstrap', [DesktopBootstrapController::class, 'bootstrap'])->name('bootstrap');
    });

    Route::middleware(['auth:sanctum', 'api.ability', 'throttle:120,1'])->prefix('active-jobs')->name('active-jobs.')->group(function (): void {
        Route::get('/', [ActiveJobsController::class, 'index'])->name('index');
        Route::get('/{assessmentExport}', [ActiveJobsController::class, 'show'])->name('show');
        Route::post('/{assessmentExport}/retry', [ActiveJobsController::class, 'retry'])->name('retry');
        Route::post('/{assessmentExport}/cancel', [ActiveJobsController::class, 'cancel'])->name('cancel');
        Route::delete('/{assessmentExport}', [ActiveJobsController::class, 'dismiss'])->name('dismiss');
    });

    Route::middleware(['auth:sanctum', 'api.ability', 'throttle:300,1'])->prefix('admin')->name('admin.')->group(function (): void {
        Route::get('/audit-logs', [AdministratorAuditLogController::class, 'apiIndex'])->name('audit-logs.index');
        Route::get('/audit-logs/export', [AdministratorAuditLogController::class, 'export'])->name('audit-logs.export');
        Route::get('/organizations', [DesktopBootstrapController::class, 'organizations'])->middleware('api.etag')->name('organizations.index');
        Route::put('/context', [DesktopBootstrapController::class, 'updateContext'])->name('context.update');
        Route::get('/desks', [AdminDashboardDeskApiController::class, 'index'])->middleware('api.etag')->name('desks.index');
        Route::get('/desks/{desk}', [AdminDashboardDeskApiController::class, 'show'])->middleware('api.etag')->name('desks.show');
        Route::get('/monitoring/overview', [AdminDashboardDeskApiController::class, 'monitoringOverview'])->name('monitoring.overview');
        Route::prefix('reports')->name('reports.')->group(function (): void {
            Route::get('/catalog', [AdminReportingApiController::class, 'catalog'])->middleware('api.etag')->name('catalog');
            Route::post('/regulatory/export', [AdminReportingApiController::class, 'queueRegulatoryExport'])->name('regulatory.export');
            Route::get('/exports/{assessmentExport}/download', [AdminReportingApiController::class, 'downloadExport'])->name('exports.download');
            Route::get('/financial-audit', [AdminReportingApiController::class, 'financialAudit'])->middleware('api.etag')->name('financial-audit');
            Route::get('/academic-census', [AdminReportingApiController::class, 'academicCensus'])->middleware('api.etag')->name('academic-census');
            Route::get('/consolidated', [AdminReportingApiController::class, 'consolidated'])->middleware('api.etag')->name('consolidated');
        });
        Route::get('/portal', AdminPortalController::class)->name('portal');
        Route::get('/search', AdminGlobalSearchApiController::class)->name('search');
        Route::get('/sync/delta', AdminDeltaSyncApiController::class)->name('sync.delta');
        Route::get('/presence', [AdminPortalController::class, 'presence'])->name('presence');
        Route::get('/approvals', [AdminPortalController::class, 'approvals'])->name('approvals.index');
        Route::post('/approvals/batch-decide', [AdminPortalController::class, 'batchDecideApprovals'])->name('approvals.batch-decide');
        Route::post('/approvals/{approvalId}/decide', [AdminPortalController::class, 'decideApproval'])->name('approvals.decide');
        Route::get('/gate-logs', [AdminPortalController::class, 'gateLogs'])->name('gate-logs.index');
        Route::post('/gate-logs', [AdminPortalController::class, 'recordGateLog'])->middleware('throttle:120,1')->name('gate-logs.store');
        Route::post('/broadcasts', [AdminPortalController::class, 'createBroadcast'])->middleware('throttle:20,1')->name('broadcasts.store');
        Route::prefix('push-notifications')->name('push-notifications.')->group(function (): void {
            Route::get('/', [AdminPushNotificationApiController::class, 'index'])->name('index');
            Route::post('/send', [AdminPushNotificationApiController::class, 'send'])->middleware('throttle:20,1')->name('send');
            Route::post('/templates', [AdminPushNotificationApiController::class, 'storeTemplate'])->name('templates.store');
            Route::match(['put', 'patch'], '/templates/{template}', [AdminPushNotificationApiController::class, 'updateTemplate'])->whereNumber('template')->name('templates.update');
            Route::delete('/templates/{template}', [AdminPushNotificationApiController::class, 'destroyTemplate'])->whereNumber('template')->name('templates.destroy');
        });
        Route::get('/users', [AdminPortalController::class, 'searchUsers'])->name('users.index');
        Route::get('/users/options', [AdminUserManagementApiController::class, 'options'])->middleware('api.etag')->name('users.options');
        Route::post('/users', [AdminUserManagementApiController::class, 'store'])->name('users.store');
        Route::get('/users/{userId}', [AdminUserManagementApiController::class, 'show'])->whereNumber('userId')->name('users.show');
        Route::match(['put', 'patch'], '/users/{targetUser}', [AdminUserManagementApiController::class, 'update'])->whereNumber('targetUser')->name('users.update');
        Route::delete('/users/{targetUser}', [AdminUserManagementApiController::class, 'destroy'])->whereNumber('targetUser')->name('users.destroy');
        Route::post('/users/{userId}/restore', [AdminUserManagementApiController::class, 'restore'])->whereNumber('userId')->name('users.restore');
        Route::post('/users/{targetUser}/reset-2fa', [AdminUserManagementApiController::class, 'resetTwoFactor'])->whereNumber('targetUser')->name('users.reset-2fa');
        Route::post('/users/{targetUser}/toggle-suspend', [AdminPortalController::class, 'toggleSuspendUser'])->whereNumber('targetUser')->name('users.toggle-suspend');
        Route::post('/users/{targetUser}/revoke-sessions', [AdminPortalController::class, 'revokeUserSessions'])->whereNumber('targetUser')->name('users.revoke-sessions');
        Route::post('/users/{targetUser}/send-password-reset', [AdminPortalController::class, 'sendPasswordReset'])->whereNumber('targetUser')->name('users.password-reset');
        Route::post('/users/{targetUser}/verify-email', [AdminPortalController::class, 'verifyUserEmail'])->whereNumber('targetUser')->name('users.verify-email');
        Route::post('/tickets/{ticket}/reply', [AdminPortalController::class, 'replyTicket'])->whereNumber('ticket')->name('tickets.reply');
        Route::patch('/tickets/{ticket}/status', [AdminPortalController::class, 'updateTicketStatus'])->whereNumber('ticket')->name('tickets.status');
        Route::patch('/feature-toggles', [AdminPortalController::class, 'updateFeatureToggle'])->name('feature-toggles.update');
        Route::patch('/term', [AdminPortalController::class, 'updateAcademicTerm'])->name('term.update');
        Route::prefix('settings/document-templates')->name('settings.document-templates.')->group(function (): void {
            Route::get('/', [AdminDocumentTemplateSettingsApiController::class, 'show'])->name('show');
            Route::put('/', [AdminDocumentTemplateSettingsApiController::class, 'update'])->name('update');
            Route::post('/reset', [AdminDocumentTemplateSettingsApiController::class, 'reset'])->name('reset');
            Route::get('/audit-logs', [AdminDocumentTemplateSettingsApiController::class, 'auditLogs'])->name('audit-logs');
        });
        Route::prefix('settings/grading')->name('settings.grading.')->group(function (): void {
            Route::get('/', [AdminGradingSettingsApiController::class, 'show'])->name('show');
            Route::put('/', [AdminGradingSettingsApiController::class, 'updateGrading'])->name('update');
            Route::put('/grade-release', [AdminGradingSettingsApiController::class, 'updateGradeRelease'])->name('grade-release.update');
        });
        Route::post('/rooms/{room}/toggle-active', [AdminPortalController::class, 'toggleRoomActive'])->whereNumber('room')->name('rooms.toggle-active');
        Route::get('/students', [AdminPortalController::class, 'searchStudents'])->name('students.index');
        Route::get('/students/options', [AdminStudentManagementApiController::class, 'options'])->middleware('api.etag')->name('students.options');
        Route::post('/students', [AdminStudentManagementApiController::class, 'store'])->name('students.store');
        Route::post('/students/bulk-action', [AdminStudentManagementApiController::class, 'bulkAction'])->name('students.bulk-action');
        Route::post('/students/bulk-email', [AdministratorStudentManagementController::class, 'bulkSendEmail'])
            ->middleware('throttle:10,1')->name('students.bulk-email');
        Route::post('/students/batch-import/validate', [AdministratorStudentManagementController::class, 'validateBatchImport'])
            ->middleware('throttle:20,1')->name('students.batch-import.validate');
        Route::post('/students/batch-import/commit', [AdministratorStudentManagementController::class, 'commitBatchImport'])
            ->middleware('throttle:10,1')->name('students.batch-import.commit');
        Route::get('/students/duplicates', [AdministratorStudentDuplicateController::class, 'index'])
            ->middleware('throttle:20,1')->name('students.duplicates.index');
        Route::post('/students/duplicates/preview', [AdministratorStudentDuplicateController::class, 'preview'])
            ->name('students.duplicates.preview');
        Route::post('/students/duplicates/merge', [AdministratorStudentDuplicateController::class, 'merge'])
            ->middleware('throttle:10,1')->name('students.duplicates.merge');
        Route::get('/students/courses/{course}/subjects', [AdministratorStudentManagementController::class, 'getCourseSubjects'])
            ->whereNumber('course')->name('students.courses.subjects');
        Route::patch('/students/{student}/change-course', [AdministratorStudentManagementController::class, 'changeCourse'])
            ->whereNumber('student')->name('students.change-course');
        Route::patch('/students/{student}/update-id', [AdministratorStudentManagementController::class, 'updateStudentId'])
            ->whereNumber('student')->name('students.update-id');
        Route::post('/students/{student}/undo-id-change', [AdministratorStudentManagementController::class, 'undoStudentIdChange'])
            ->whereNumber('student')->name('students.undo-id-change');
        Route::post('/students/{student}/holds', [AdminPortalController::class, 'placeStudentHold'])->whereNumber('student')->name('students.holds.store');
        Route::patch('/students/{student}/subjects/{subject}', [AdministratorStudentManagementController::class, 'updateSubjectGradeApi'])
            ->whereNumber('student')->where('subject', '[0-9]+|non_credited')->name('students.subjects.update-grade');
        Route::delete('/students/{student}/subjects/{subjectEnrollment}', [AdministratorStudentManagementController::class, 'removeSubject'])
            ->whereNumber(['student', 'subjectEnrollment'])->name('students.subjects.remove');
        Route::post('/students/{student}/clearance', [AdminStudentManagementApiController::class, 'manageClearance'])->whereNumber('student')->name('students.clearance');
        Route::post('/students/{student}/grade-release-clearance', [AdministratorGradeReleaseController::class, 'clearance'])
            ->whereNumber('student')->name('students.grade-release-clearance');
        Route::post('/students/{student}/grade-releases', [AdministratorGradeReleaseController::class, 'publish'])
            ->whereNumber('student')->name('students.grade-releases.publish');
        Route::post('/students/{student}/grade-releases/unpublish', [AdministratorGradeReleaseController::class, 'unpublish'])
            ->whereNumber('student')->name('students.grade-releases.unpublish');
        Route::post('/students/{student}/grade-releases/retry-notifications', [AdministratorGradeReleaseController::class, 'retryNotifications'])
            ->whereNumber('student')->middleware('throttle:12,1')->name('students.grade-releases.retry-notifications');
        Route::patch('/students/{student}/status', [AdminStudentManagementApiController::class, 'updateStatus'])->whereNumber('student')->name('students.status');
        Route::post('/students/{student}/portal-account', [AdminStudentManagementApiController::class, 'provisionPortalAccount'])->whereNumber('student')->name('students.portal-account');
        Route::delete('/students/{student}', [AdminStudentManagementApiController::class, 'destroy'])->whereNumber('student')->name('students.destroy');
        Route::delete('/students/{student}/force', [AdministratorStudentManagementController::class, 'forceDestroy'])
            ->whereNumber('student')->name('students.force-destroy');
        Route::get('/students/{student}/tor', [AdministratorStudentManagementController::class, 'printTranscript'])
            ->whereNumber('student')->middleware('throttle:20,1')->name('students.tor');
        Route::get('/students/{student}/soa', [AdministratorStudentManagementController::class, 'printSoa'])
            ->whereNumber('student')->middleware('throttle:20,1')->name('students.soa');
        Route::post('/students/{studentId}/restore', [AdminStudentManagementApiController::class, 'restore'])->whereNumber('studentId')->name('students.restore');
        Route::get('/students/{student}/documents/fixed/{documentType}/file', [AdminEnrollmentDocumentApiController::class, 'studentFixedDocument'])->whereNumber('student')->name('students.documents.fixed.file');
        Route::get('/students/{student}/documents/export-zip', [AdminEnrollmentDocumentApiController::class, 'studentDocumentsZip'])->whereNumber('student')->name('students.documents.export-zip');
        Route::get('/students/documents/hub', [AdministratorStudentDocumentController::class, 'listAll'])
            ->name('students.documents.hub');
        Route::post('/students/documents/bulk-remind/preview', [AdministratorStudentDocumentController::class, 'previewBulkReminder'])
            ->middleware('throttle:30,1')->name('students.documents.bulk-remind.preview');
        Route::post('/students/documents/bulk-remind', [AdministratorStudentDocumentController::class, 'bulkRemind'])
            ->middleware('throttle:10,1')->name('students.documents.bulk-remind');
        Route::prefix('/students/{student}/documents')->where(['student' => '[0-9]+'])->name('students.documents.')->group(function (): void {
            Route::get('/dossier', [AdministratorStudentDocumentController::class, 'dossierJson'])->name('dossier');
            Route::post('/fixed', [AdministratorStudentDocumentController::class, 'updateFixed'])->name('fixed.store');
            Route::post('/fixed/{documentType}/review', [AdministratorStudentDocumentController::class, 'reviewFixed'])->name('fixed.review');
            Route::delete('/fixed/{documentType}', [AdministratorStudentDocumentController::class, 'destroyFixed'])->name('fixed.destroy');
            Route::post('/dynamic', [AdministratorStudentDocumentController::class, 'storeDynamic'])->name('dynamic.store');
            Route::get('/dynamic/{resource}', [AdministratorStudentDocumentController::class, 'showDynamic'])->whereNumber('resource')->name('dynamic.show');
            Route::delete('/dynamic/{resource}', [AdministratorStudentDocumentController::class, 'destroyDynamic'])->whereNumber('resource')->name('dynamic.destroy');
        });

        Route::prefix('/students/{student}/id-card')->where(['student' => '[0-9]+'])->name('students.id-card.')->group(function (): void {
            Route::get('/signature', [AdminStudentIdCardApiController::class, 'signature'])->name('signature.show');
            Route::post('/signature', [AdminStudentIdCardApiController::class, 'saveSignature'])->middleware('throttle:30,1')->name('signature.store');
            Route::get('/events', [AdminStudentIdCardApiController::class, 'events'])->name('events.index');
            Route::post('/events', [AdminStudentIdCardApiController::class, 'recordEvent'])->name('events.store');
        });

        Route::prefix('enrollments')->name('enrollments.')->group(function (): void {
            Route::get('/', [AdminEnrollmentManagementApiController::class, 'index'])->name('index');
            Route::get('/options', [AdminEnrollmentManagementApiController::class, 'options'])->middleware('api.etag')->name('options');
            Route::post('/discounts', [AdminEnrollmentManagementApiController::class, 'storeDiscount'])->name('discounts.store');
            Route::post('/', [AdminEnrollmentManagementApiController::class, 'store'])->name('store');
            Route::post('/bulk-action', [AdminEnrollmentManagementApiController::class, 'bulkAction'])->name('bulk-action');

            // Authentic KoAkademy Intake Procedure
            Route::get('/intake/students', [AdminEnrollmentManagementApiController::class, 'intakeStudents'])->name('intake.students');
            Route::get('/intake/student-context/{student}', [AdminEnrollmentManagementApiController::class, 'intakeStudentContext'])->whereNumber('student')->name('intake.student-context');
            Route::get('/intake/subjects', [AdminEnrollmentManagementApiController::class, 'intakeSubjects'])->name('intake.subjects');
            Route::get('/intake/subject-sections', [AdminEnrollmentManagementApiController::class, 'intakeSubjectSections'])->name('intake.subject-sections');
            Route::post('/intake/calculate-fees', [AdminEnrollmentManagementApiController::class, 'intakeCalculateFees'])->name('intake.calculate-fees');

            // Term-Level Operations (Window, Waitlists, Batch Cohort)
            Route::get('/period', [AdminEnrollmentOperationsApiController::class, 'showPeriod'])->name('period.show');
            Route::put('/period', [AdminEnrollmentOperationsApiController::class, 'updatePeriod'])->name('period.update');
            Route::get('/waitlists', [AdminEnrollmentOperationsApiController::class, 'waitlistsIndex'])->name('waitlists.index');
            Route::post('/waitlists', [AdminEnrollmentOperationsApiController::class, 'waitlistsStore'])->name('waitlists.store');
            Route::post('/waitlists/auto-assign', [AdminEnrollmentOperationsApiController::class, 'waitlistsAutoAssign'])->name('waitlists.auto-assign');
            Route::post('/waitlists/{subjectEnrollment}/assign', [AdminEnrollmentOperationsApiController::class, 'waitlistsAssign'])->whereNumber('subjectEnrollment')->name('waitlists.assign');
            Route::post('/waitlists/{waitlist}/promote', [AdminEnrollmentOperationsApiController::class, 'waitlistsPromote'])->whereNumber('waitlist')->name('waitlists.promote');
            Route::delete('/waitlists/{waitlist}', [AdminEnrollmentOperationsApiController::class, 'waitlistsDestroy'])->whereNumber('waitlist')->name('waitlists.destroy');
            Route::get('/batch/preview', [AdminEnrollmentOperationsApiController::class, 'batchPreview'])->name('batch.preview');
            Route::post('/batch', [AdminEnrollmentOperationsApiController::class, 'batchStore'])->name('batch.store');

            // Per-Enrollment Dossier, Workflow Transitions, Cashier, Requirements, Holds & Post-Enrollment Operations
            Route::get('/{enrollmentId}', [AdminEnrollmentManagementApiController::class, 'show'])->whereNumber('enrollmentId')->name('show');
            Route::put('/{enrollment}', [AdminEnrollmentManagementApiController::class, 'update'])->whereNumber('enrollment')->name('update');
            Route::patch('/{enrollment}', [AdminEnrollmentManagementApiController::class, 'update'])->whereNumber('enrollment')->name('patch');
            Route::patch('/{enrollment}/subjects/{subjectEnrollment}/section', [AdminEnrollmentManagementApiController::class, 'swapSubjectSection'])->whereNumber(['enrollment', 'subjectEnrollment'])->name('subjects.swap-section');
            Route::patch('/{enrollment}/subjects/{subjectEnrollment}', [AdminEnrollmentManagementApiController::class, 'updateSubjectLoad'])->whereNumber(['enrollment', 'subjectEnrollment'])->name('subjects.update');
            Route::post('/{enrollment}/retry-class-enrollment', [AdminEnrollmentManagementApiController::class, 'retryClassEnrollment'])->whereNumber('enrollment')->name('retry-class-enrollment');
            Route::post('/{enrollment}/transactions', [AdminEnrollmentManagementApiController::class, 'storeTransaction'])->whereNumber('enrollment')->name('transactions.store');
            Route::patch('/{enrollment}/transactions/{transaction}', [AdminEnrollmentManagementApiController::class, 'updateTransaction'])->whereNumber(['enrollment', 'transaction'])->name('transactions.update');
            Route::post('/{enrollment}/recalculate-balance', [AdminEnrollmentManagementApiController::class, 'recalculateBalance'])->whereNumber('enrollment')->name('recalculate-balance');
            Route::post('/{enrollment}/quick-enroll', [AdminEnrollmentManagementApiController::class, 'quickEnroll'])->whereNumber('enrollment')->name('quick-enroll');
            Route::post('/{enrollment}/transition', [AdminEnrollmentManagementApiController::class, 'transition'])->whereNumber('enrollment')->name('transition');
            Route::post('/{enrollment}/advance', [AdminEnrollmentManagementApiController::class, 'advance'])->whereNumber('enrollment')->name('advance');
            Route::post('/{enrollment}/verify-payment', [AdminEnrollmentManagementApiController::class, 'verifyPayment'])->whereNumber('enrollment')->name('verify-payment');
            Route::post('/{enrollment}/undo-academic', [AdminEnrollmentManagementApiController::class, 'undoAcademic'])->whereNumber('enrollment')->name('undo-academic');
            Route::post('/{enrollment}/undo-cashier', [AdminEnrollmentManagementApiController::class, 'undoCashier'])->whereNumber('enrollment')->name('undo-cashier');
            Route::post('/{enrollment}/cancel', [AdminEnrollmentManagementApiController::class, 'cancel'])->whereNumber('enrollment')->name('cancel');
            Route::post('/{enrollment}/undo-cancellation', [AdminEnrollmentManagementApiController::class, 'reopen'])->whereNumber('enrollment')->name('undo-cancellation');
            Route::post('/{enrollment}/reopen', [AdminEnrollmentManagementApiController::class, 'reopen'])->whereNumber('enrollment')->name('reopen');
            Route::post('/{enrollment}/resend-assessment', [AdminEnrollmentManagementApiController::class, 'resendAssessment'])->whereNumber('enrollment')->name('resend-assessment');
            Route::get('/{enrollment}/documents/assessment', [AdminEnrollmentDocumentApiController::class, 'assessment'])->whereNumber('enrollment')->name('documents.assessment');
            Route::post('/{enrollment}/documents/assessment/regenerate', [AdminEnrollmentDocumentApiController::class, 'regenerateAssessment'])->whereNumber('enrollment')->name('documents.assessment.regenerate');
            Route::get('/{enrollment}/documents/cor', [AdminEnrollmentDocumentApiController::class, 'cor'])->whereNumber('enrollment')->name('documents.cor');
            Route::get('/{enrollment}/documents/registration-form', [AdminEnrollmentDocumentApiController::class, 'registrationForm'])->whereNumber('enrollment')->name('documents.registration-form');
            Route::get('/{enrollment}/documents/grade-report', [AdminEnrollmentDocumentApiController::class, 'gradeReport'])->whereNumber('enrollment')->name('documents.grade-report');
            Route::get('/{enrollment}/documents/receipt/{transactionId}', [AdminEnrollmentDocumentApiController::class, 'receipt'])->whereNumber(['enrollment', 'transactionId'])->name('documents.receipt');
            Route::get('/{enrollment}/requirements/{requirement}/document', [AdminEnrollmentDocumentApiController::class, 'requirementDocument'])->whereNumber(['enrollment', 'requirement'])->name('requirements.document');
            Route::post('/{enrollment}/requirements/{requirement}/review', [AdminEnrollmentManagementApiController::class, 'reviewRequirement'])->whereNumber(['enrollment', 'requirement'])->name('requirements.review');
            Route::post('/{enrollment}/holds', [AdminEnrollmentManagementApiController::class, 'placeHold'])->whereNumber('enrollment')->name('holds.store');
            Route::post('/{enrollment}/holds/{hold}/release', [AdminEnrollmentManagementApiController::class, 'releaseHold'])->whereNumber(['enrollment', 'hold'])->name('holds.release');
            Route::post('/{enrollment}/holds/{hold}/override', [AdminEnrollmentManagementApiController::class, 'overrideHold'])->whereNumber(['enrollment', 'hold'])->name('holds.override');
            Route::get('/{enrollment}/load-changes', [AdminEnrollmentOperationsApiController::class, 'loadChangesIndex'])->whereNumber('enrollment')->name('load-changes.index');
            Route::post('/{enrollment}/load-changes/preview', [AdminEnrollmentOperationsApiController::class, 'loadChangesPreview'])->whereNumber('enrollment')->name('load-changes.preview');
            Route::post('/{enrollment}/load-changes', [AdminEnrollmentOperationsApiController::class, 'loadChangesStore'])->whereNumber('enrollment')->name('load-changes.store');
            Route::post('/{enrollment}/load-changes/{loadChange}/approve', [AdminEnrollmentOperationsApiController::class, 'loadChangesApprove'])->whereNumber(['enrollment', 'loadChange'])->name('load-changes.approve');
            Route::post('/{enrollment}/load-changes/{loadChange}/reject', [AdminEnrollmentOperationsApiController::class, 'loadChangesReject'])->whereNumber(['enrollment', 'loadChange'])->name('load-changes.reject');
            Route::get('/{enrollment}/transfers', [AdminEnrollmentOperationsApiController::class, 'transfersIndex'])->whereNumber('enrollment')->name('transfers.index');
            Route::post('/{enrollment}/transfers/preview', [AdminEnrollmentOperationsApiController::class, 'transfersPreview'])->whereNumber('enrollment')->name('transfers.preview');
            Route::post('/{enrollment}/transfers/section', [AdminEnrollmentOperationsApiController::class, 'transferSection'])->whereNumber('enrollment')->name('transfers.section');
            Route::post('/{enrollment}/transfers/program', [AdminEnrollmentOperationsApiController::class, 'shiftProgram'])->whereNumber('enrollment')->name('transfers.program');
            Route::delete('/{enrollment}', [AdminEnrollmentManagementApiController::class, 'destroy'])->whereNumber('enrollment')->name('destroy');
            Route::post('/{enrollmentId}/restore', [AdminEnrollmentManagementApiController::class, 'restore'])->whereNumber('enrollmentId')->name('restore');
        });
        Route::get('/classes', [AdminPortalController::class, 'searchClasses'])->name('classes.index');
        Route::post('/incidents', [AdminPortalController::class, 'createIncidentReport'])->name('incidents.store');
        Route::post('/ai/ask', [AdminPortalController::class, 'askAssistant'])->middleware('throttle:20,1')->name('ai.ask');
        Route::get('/grade-releases', [AdminPortalController::class, 'gradeReleaseSummary'])->name('grade-releases.index');
        Route::get('/grade-releases/{classId}', [AdminPortalController::class, 'classGradeReleaseStatus'])->whereNumber('classId')->name('grade-releases.show');
        Route::post('/grade-releases/{classId}/publish', [AdminPortalController::class, 'publishClassGrades'])->whereNumber('classId')->name('grade-releases.publish');
        Route::post('/students/verify', [AdminPortalController::class, 'verifyStudentGate'])->middleware('throttle:60,1')->name('students.verify');
        Route::post('/jobs/retry-failed', [AdminPortalController::class, 'retryFailedJobs'])->name('jobs.retry-failed');
        Route::prefix('jobs')->name('jobs.')->group(function (): void {
            Route::get('/', [ActiveJobsController::class, 'index'])->name('index');
            Route::get('/{assessmentExport}', [ActiveJobsController::class, 'show'])->name('show');
            Route::post('/{assessmentExport}/retry', [ActiveJobsController::class, 'retry'])->name('retry');
            Route::post('/{assessmentExport}/cancel', [ActiveJobsController::class, 'cancel'])->name('cancel');
            Route::delete('/{assessmentExport}', [ActiveJobsController::class, 'dismiss'])->name('dismiss');
        });
        Route::get('/tuition-update-requests', [AdminTuitionUpdateRequestApiController::class, 'index'])->name('tuition-update-requests.index');
        Route::post('/tuition-update-requests/{tuitionUpdateRequest}/approve', [AdminTuitionUpdateRequestApiController::class, 'approve'])->whereNumber('tuitionUpdateRequest')->name('tuition-update-requests.approve');
        Route::post('/tuition-update-requests/{tuitionUpdateRequest}/reject', [AdminTuitionUpdateRequestApiController::class, 'reject'])->whereNumber('tuitionUpdateRequest')->name('tuition-update-requests.reject');
        Route::get('/credential-requests', [AdminCredentialRequestApiController::class, 'index'])->name('credential-requests.index');
        Route::match(['put', 'patch'], '/credential-requests/{credentialRequest}', [AdminCredentialRequestApiController::class, 'update'])->whereNumber('credentialRequest')->name('credential-requests.update');

        // Admin Transactions Provenance & Analytics
        Route::prefix('transactions')->name('transactions.')->group(function (): void {
            Route::get('/', [AdminTransactionAnalyticsApiController::class, 'index'])->name('index');
            Route::get('/{transaction}', [AdminTransactionAnalyticsApiController::class, 'show'])->whereNumber('transaction')->name('show');
        });

        // Simple Admin Records & Operations Hub
        Route::prefix('records')->name('records.')->group(function (): void {
            Route::get('/overview', [AdminRecordsApiController::class, 'overview'])->name('overview');
            Route::get('/faculty', [AdminRecordsApiController::class, 'faculty'])->name('faculty.index');
            Route::post('/faculty/{facultyId}/status', [AdminRecordsApiController::class, 'updateFacultyStatus'])->name('faculty.status');
            Route::get('/departments', [AdminRecordsApiController::class, 'departments'])->name('departments.index');
            Route::post('/departments', [AdminRecordsApiController::class, 'storeDepartment'])->name('departments.store');
            Route::patch('/departments/{department}', [AdminRecordsApiController::class, 'updateDepartment'])->whereNumber('department')->name('departments.update');
            Route::get('/courses', [AdminRecordsApiController::class, 'courses'])->name('courses.index');
            Route::post('/rooms', [AdminRecordsApiController::class, 'storeRoom'])->name('rooms.store');
            Route::post('/events', [AdminRecordsApiController::class, 'storeEvent'])->name('events.store');
            Route::get('/enrollments', [AdminRecordsApiController::class, 'enrollments'])->name('enrollments.index');
            Route::get('/documents', [AdminRecordsApiController::class, 'documents'])->name('documents.index');
            Route::post('/documents/{documentRecord}/decide', [AdminRecordsApiController::class, 'decideDocument'])->whereNumber('documentRecord')->name('documents.decide');
            Route::get('/holds', [AdminRecordsApiController::class, 'holds'])->name('holds.index');
            Route::post('/holds/{hold}/release', [AdminRecordsApiController::class, 'releaseHold'])->whereNumber('hold')->name('holds.release');
            Route::get('/payments', [AdminRecordsApiController::class, 'payments'])->name('payments.index');
            Route::post('/payments', [AdminRecordsApiController::class, 'recordPayment'])->name('payments.store');
            Route::get('/students/{student}/payment-assessments', [AdminRecordsApiController::class, 'paymentAssessments'])->whereNumber('student')->name('students.payment-assessments.index');
            Route::get('/students/{student}', [AdminRecordsApiController::class, 'studentDetail'])->whereNumber('student')->name('students.show');
            Route::get('/students/{student}/cashier-context', [AdminRecordsApiController::class, 'studentCashierContext'])->whereNumber('student')->name('students.cashier-context');
            Route::match(['put', 'patch'], '/students/{student}', [AdminRecordsApiController::class, 'updateStudent'])->whereNumber('student')->name('students.update');
            Route::patch('/students/{student}/offline-profile', [AdminRecordsApiController::class, 'syncStudentProfile'])->whereNumber('student')->name('students.offline-profile.sync');
            Route::get('/classes-form-options', [AdminRecordsApiController::class, 'classFormOptions'])->name('classes.form-options');
            Route::get('/classes/{classId}', [AdminRecordsApiController::class, 'classDetail'])->whereNumber('classId')->name('classes.show');
            Route::match(['put', 'patch'], '/classes/{classId}', [AdminRecordsApiController::class, 'updateClass'])->whereNumber('classId')->name('classes.update');
            Route::get('/schedules', [AdminRecordsApiController::class, 'schedules'])->name('schedules.index');
            Route::post('/schedules', [AdminRecordsApiController::class, 'storeSchedule'])->name('schedules.store');
            Route::get('/room-schedules', [AdminRecordsApiController::class, 'roomSchedules'])->middleware('api.etag')->name('room-schedules.index');
            Route::match(['put', 'patch'], '/schedules/{schedule}', [AdminRecordsApiController::class, 'updateSchedule'])->whereNumber('schedule')->name('schedules.update');
            Route::delete('/schedules/{schedule}', [AdminRecordsApiController::class, 'destroySchedule'])->whereNumber('schedule')->name('schedules.destroy');
            Route::patch('/maintenance', [AdminRecordsApiController::class, 'toggleMaintenance'])->name('maintenance.toggle');
        });
    });
    Route::prefix('auth')->name('auth.')->group(function (): void {
        Route::get('/methods', [MobileSocialAuthController::class, 'methods'])->middleware('throttle:60,1')->name('methods');
        Route::get('/social/{provider}/redirect', [MobileSocialAuthController::class, 'redirect'])->middleware('throttle:30,1')->name('social.redirect');
        Route::post('/social/exchange', [MobileSocialAuthController::class, 'exchange'])->middleware('throttle:api-login')->name('social.exchange');
        Route::post('/social/google', [MobileSocialAuthController::class, 'google'])->middleware('throttle:api-login')->name('social.google');
        Route::post('/passkeys/options', [MobilePasskeyAuthController::class, 'options'])->middleware('throttle:api-login')->name('passkeys.options');
        Route::post('/passkeys/verify', [MobilePasskeyAuthController::class, 'verify'])->middleware('throttle:api-login')->name('passkeys.verify');
        Route::post('/login', [AuthTokenController::class, 'login'])->middleware('throttle:api-login')->name('login');
        Route::post('/challenge/email', [AuthTokenController::class, 'sendEmailChallenge'])->middleware('throttle:api-otp')->name('challenge.email');
        Route::post('/challenge/passkey/options', [AuthTokenController::class, 'passkeyChallengeOptions'])->middleware('throttle:api-otp')->name('challenge.passkey.options');
        Route::post('/challenge/verify', [AuthTokenController::class, 'verifyChallenge'])->middleware('throttle:api-otp')->name('challenge.verify');
        Route::post('/forgot-password', [AuthTokenController::class, 'forgotPassword'])->middleware('throttle:api-login')->name('password.email');
        Route::post('/reset-password', [AuthTokenController::class, 'resetPassword'])->middleware('throttle:api-login')->name('password.reset');

        Route::middleware(['auth:sanctum', 'api.ability'])->group(function (): void {
            Route::get('/me', [AuthTokenController::class, 'me'])->name('me');
            Route::post('/heartbeat', [AuthTokenController::class, 'heartbeat'])->middleware('throttle:30,1')->name('heartbeat');
            Route::get('/tokens', [AuthTokenController::class, 'tokens'])->name('tokens');
            Route::post('/logout', [AuthTokenController::class, 'logout'])->name('logout');
            Route::post('/logout-all', [AuthTokenController::class, 'logoutAll'])->name('logout-all');
            Route::delete('/tokens/{token}', [AuthTokenController::class, 'revokeToken'])->whereNumber('token')->name('tokens.destroy');
            Route::put('/password', [AuthTokenController::class, 'updatePassword'])->name('password.update');
            Route::get('/passkeys', [MobilePasskeyAuthController::class, 'index'])->name('passkeys.index');
            Route::post('/passkeys/register/options', [MobilePasskeyAuthController::class, 'registerOptions'])->name('passkeys.register.options');
            Route::post('/passkeys/register', [MobilePasskeyAuthController::class, 'register'])->name('passkeys.register');
            Route::delete('/passkeys/{passkey}', [MobilePasskeyAuthController::class, 'destroy'])->whereNumber('passkey')->name('passkeys.destroy');
            Route::get('/mfa', [MobileMfaController::class, 'show'])->name('mfa.show');
            Route::put('/mfa/protection', [MobileMfaController::class, 'toggleProtection'])->middleware('throttle:20,1')->name('mfa.protection.update');
            Route::put('/mfa/email', [MobileMfaController::class, 'toggleEmail'])->middleware('throttle:20,1')->name('mfa.email.update');
            Route::post('/mfa/app/setup', [MobileMfaController::class, 'beginAppSetup'])->middleware('throttle:20,1')->name('mfa.app.setup');
            Route::post('/mfa/app/confirm', [MobileMfaController::class, 'confirmAppSetup'])->middleware('throttle:10,1')->name('mfa.app.confirm');
            Route::post('/mfa/app/recovery-codes', [MobileMfaController::class, 'regenerateRecoveryCodes'])->middleware('throttle:20,1')->name('mfa.app.recovery-codes');
            Route::delete('/mfa/app', [MobileMfaController::class, 'disableApp'])->middleware('throttle:20,1')->name('mfa.app.destroy');
        });

        Route::post('/signup/email-lookup', [SignupController::class, 'emailLookup'])->middleware('throttle:signup-email-lookup')->name('signup.email-lookup');
        Route::post('/signup/send-otp', [SignupController::class, 'sendOtp'])->middleware('throttle:signup-send-otp')->name('signup.send-otp');
        Route::post('/signup', [SignupController::class, 'signup'])->middleware('throttle:signup-attempt')->name('signup');
    });
});

// General Settings API Routes
Route::middleware(['auth:sanctum', 'api.ability', 'throttle:60,1'])->prefix('settings')->name('api.settings.')->group(function (): void {
    // Standard CRUD operations
    Route::get('/', [GeneralSettingController::class, 'index'])->name('index');
    Route::post('/', [GeneralSettingController::class, 'store'])->name('store');
    Route::get('/{id}', [GeneralSettingController::class, 'show'])->whereNumber('id')->name('show');
    Route::put('/{id}', [GeneralSettingController::class, 'update'])->whereNumber('id')->name('update');
    Route::patch('/{id}', [GeneralSettingController::class, 'update'])->whereNumber('id')->name('patch');
    Route::delete('/{id}', [GeneralSettingController::class, 'destroy'])->whereNumber('id')->name('destroy');

    // Soft delete operations
    Route::post('/{id}/restore', [GeneralSettingController::class, 'restore'])->whereNumber('id')->name('restore');
    Route::delete('/{id}/force', [GeneralSettingController::class, 'forceDestroy'])->whereNumber('id')->name('force-destroy');

    // Additional endpoints
    Route::get('/current', [GeneralSettingController::class, 'current'])->name('current');
    Route::get('/key/{key}', [GeneralSettingController::class, 'getSetting'])->name('get-setting');
    Route::get('/service', [GeneralSettingController::class, 'serviceSettings'])->name('service-settings');

    // Service-based endpoints that utilize GeneralSettingsService
    Route::get('/user/preferences', [GeneralSettingController::class, 'userPreferences'])->name('user-preferences');
    Route::get('/global', [GeneralSettingController::class, 'globalSettings'])->name('global-settings');
    Route::post('/user/semester', [GeneralSettingController::class, 'updateUserSemester'])->name('update-user-semester');
    Route::post('/user/school-year', [GeneralSettingController::class, 'updateUserSchoolYear'])->name('update-user-school-year');
    Route::patch('/user/preferences', [GeneralSettingController::class, 'updateUserPreferences'])->name('update-user-preferences');
});

// Student Enrollment API Routes
Route::middleware(['auth:sanctum', 'api.ability', 'throttle:60,1'])->prefix('enrollments')->name('api.enrollments.')->group(function (): void {
    // Standard CRUD operations
    Route::get('/', [StudentEnrollmentController::class, 'index'])->name('index');
    Route::post('/', [StudentEnrollmentController::class, 'store'])->name('store');
    Route::post('/{id}/transitions', [StudentEnrollmentController::class, 'transition'])->whereNumber('id')->name('transitions.store');
    Route::post('/{id}/reopen', [StudentEnrollmentController::class, 'reopen'])->whereNumber('id')->name('reopen');
    Route::get('/{id}', [StudentEnrollmentController::class, 'show'])->name('show');
    Route::put('/{id}', [StudentEnrollmentController::class, 'update'])->name('update');
    Route::patch('/{id}', [StudentEnrollmentController::class, 'update'])->name('patch');
    Route::delete('/{id}', [StudentEnrollmentController::class, 'destroy'])->name('destroy');

    // Soft delete operations
    Route::post('/{id}/restore', [StudentEnrollmentController::class, 'restore'])->name('restore');
    Route::delete('/{id}/force', [StudentEnrollmentController::class, 'forceDestroy'])->name('force-destroy');

    // Additional endpoints
    Route::get('/statistics/summary', [StudentEnrollmentController::class, 'statistics'])->name('statistics');
    Route::get('/{id}/schedule', [StudentEnrollmentController::class, 'schedule'])->name('schedule');
    Route::get('/{id}/assessment', [StudentEnrollmentController::class, 'assessment'])->name('assessment');
});

// Class Enrollment API Routes
Route::middleware(['auth:sanctum', 'api.ability', 'throttle:60,1'])->prefix('class-enrollments')->name('api.class-enrollments.')->group(function (): void {
    // Standard CRUD operations
    Route::get('/', [ClassEnrollmentController::class, 'index'])->name('index');
    Route::post('/', [ClassEnrollmentController::class, 'store'])->name('store');
    Route::get('/{id}', [ClassEnrollmentController::class, 'show'])->name('show');
    Route::put('/{id}', [ClassEnrollmentController::class, 'update'])->name('update');
    Route::patch('/{id}', [ClassEnrollmentController::class, 'update'])->name('patch');
    Route::delete('/{id}', [ClassEnrollmentController::class, 'destroy'])->name('destroy');

    // Soft delete operations
    Route::post('/{id}/restore', [ClassEnrollmentController::class, 'restore'])->name('restore');
    Route::delete('/{id}/force', [ClassEnrollmentController::class, 'forceDestroy'])->name('force-destroy');

    // Grade management endpoints
    Route::patch('/{id}/grades', [ClassEnrollmentController::class, 'updateGrades'])->name('update-grades');
    Route::post('/{id}/finalize', [ClassEnrollmentController::class, 'finalizeGrades'])->name('finalize-grades');
    Route::post('/{id}/verify', [ClassEnrollmentController::class, 'verifyGrades'])->name('verify-grades');

    // Additional endpoints
    Route::get('/class/{classId}', [ClassEnrollmentController::class, 'byClass'])->name('by-class');
    Route::get('/class/{classId}/statistics', [ClassEnrollmentController::class, 'gradeStatistics'])->name('grade-statistics');
    Route::patch('/class/{classId}/bulk-grades', [ClassEnrollmentController::class, 'bulkUpdateGrades'])->name('bulk-update-grades');
});

// Class Posts API Routes
Route::middleware(['auth:sanctum', 'api.ability', 'throttle:60,1'])->prefix('class-posts')->name('api.class-posts.')->group(function (): void {
    // Standard CRUD operations
    Route::get('/', [ClassPostController::class, 'index'])->name('index');
    Route::post('/', [ClassPostController::class, 'store'])->name('store');
    Route::get('/{id}', [ClassPostController::class, 'show'])->name('show');
    Route::put('/{id}', [ClassPostController::class, 'update'])->name('update');
    Route::patch('/{id}', [ClassPostController::class, 'update'])->name('patch');
    Route::delete('/{id}', [ClassPostController::class, 'destroy'])->name('destroy');

    // Soft delete operations
    Route::post('/{id}/restore', [ClassPostController::class, 'restore'])->name('restore');
    Route::delete('/{id}/force', [ClassPostController::class, 'forceDestroy'])->name('force-destroy');

    // Additional endpoints
    Route::get('/class/{classId}', [ClassPostController::class, 'byClass'])->name('by-class');
    Route::get('/{id}/attachments/{attachmentIndex}/download', [ClassPostController::class, 'downloadAttachment'])->name('download-attachment');
    Route::post('/{id}/attachments', [ClassPostController::class, 'uploadAttachment'])->name('upload-attachment');
    Route::delete('/{id}/attachments/{attachmentIndex}', [ClassPostController::class, 'deleteAttachment'])->name('delete-attachment');
});

// Active Jobs API Routes (for real-time job tracking)
Route::middleware(['web', 'auth'])->prefix('jobs')->name('api.jobs.')->group(function (): void {
    Route::get('/', [ActiveJobsController::class, 'index'])->name('index');
    Route::get('/{assessmentExport}', [ActiveJobsController::class, 'show'])->name('show');
    Route::post('/{assessmentExport}/retry', [ActiveJobsController::class, 'retry'])->name('retry');
    Route::post('/{assessmentExport}/cancel', [ActiveJobsController::class, 'cancel'])->name('cancel');
    Route::delete('/{assessmentExport}', [ActiveJobsController::class, 'dismiss'])->name('dismiss');
});

// Organization API Routes (Multi-tenancy)
Route::middleware(['web', 'auth'])->prefix('organizations')->name('api.organizations.')->group(function (): void {
    Route::get('/', [OrganizationController::class, 'index'])->name('index');
    Route::get('/current', [OrganizationController::class, 'current'])->name('current');
    Route::post('/switch', [OrganizationController::class, 'switch'])->name('switch');
    Route::post('/', [OrganizationController::class, 'store'])->name('store');
    Route::put('/{id}', [OrganizationController::class, 'update'])->whereNumber('id')->name('update');
    Route::delete('/context', [OrganizationController::class, 'clear'])->name('clear-context');
});

// Student Verification API Routes
Route::middleware(['auth:sanctum', 'api.ability'])->prefix('students')->name('api.students.')->group(function (): void {
    Route::post('/verify', [StudentVerificationController::class, 'verify'])->middleware('throttle:30,1')->name('verify');
});

// Faculty Mobile App API Routes
Route::middleware(['auth:sanctum', 'api.ability', 'throttle:60,1'])->prefix('faculty')->name('api.faculty.')->group(function (): void {
    Route::get('/profile', [FacultyController::class, 'profile'])->name('profile');
    Route::match(['put', 'patch'], '/profile', [FacultyController::class, 'updateProfile'])->name('update-profile');

    Route::get('/classes', [FacultyController::class, 'classes'])->name('classes');
    Route::get('/classes/{classId}', [FacultyController::class, 'classDetails'])->name('class-details');
    Route::get('/classes/{classId}/students', [FacultyController::class, 'classStudents'])->name('class-students');

    Route::get('/schedules', [FacultyController::class, 'schedules'])->name('schedules');

    Route::get('/students', [FacultyController::class, 'students'])->name('students');

    // Attendance
    Route::get('/classes/{classId}/attendance/sessions', [FacultyController::class, 'attendanceSessions'])->name('attendance-sessions');
    Route::post('/classes/{classId}/attendance/sessions', [FacultyController::class, 'storeAttendanceSession'])->name('store-attendance-session');
    Route::put('/classes/{classId}/attendance/sessions/{sessionId}', [FacultyController::class, 'updateAttendanceSession'])->name('update-attendance-session');
    Route::post('/classes/{classId}/attendance/sessions/{sessionId}/records', [FacultyController::class, 'updateAttendanceRecords'])->name('update-attendance-records');
    Route::post('/classes/{classId}/attendance/sessions/{sessionId}/records/{recordId}/review-excuse', [FacultyController::class, 'reviewAttendanceExcuse'])->name('review-attendance-excuse');
    Route::get('/classes/{classId}/attendance/sessions/{sessionId}/records/{recordId}/excuse-attachment', [FacultyController::class, 'downloadAttendanceExcuseAttachment'])->name('download-attendance-excuse-attachment');
    Route::post('/classes/{classId}/attendance/sessions/{sessionId}/qr-token', [FacultyController::class, 'generateAttendanceQrToken'])->name('attendance-qr-token');

    // Grades
    Route::patch('/classes/{classId}/enrollments/{enrollmentId}/grades', [FacultyController::class, 'updateGrades'])->name('update-grades');
    Route::post('/classes/{classId}/grades/submit', [FacultyController::class, 'submitGrades'])->name('submit-grades');
});
