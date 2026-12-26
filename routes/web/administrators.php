<?php

declare(strict_types=1);

use App\Http\Controllers\AdministratorApplicantBulkActionController;
use App\Http\Controllers\AdministratorAuditLogController;
use App\Http\Controllers\AdministratorBatchEnrollmentController;
use App\Http\Controllers\AdministratorClassManagementController;
use App\Http\Controllers\AdministratorClassWorkspaceController;
use App\Http\Controllers\AdministratorCourseSchedulePdfController;
use App\Http\Controllers\AdministratorCredentialRequestController;
use App\Http\Controllers\AdministratorCurriculumImportController;
use App\Http\Controllers\AdministratorCurriculumManagementController;
use App\Http\Controllers\AdministratorDashboardController;
use App\Http\Controllers\AdministratorEnrollmentDiscountController;
use App\Http\Controllers\AdministratorEnrollmentLoadChangeController;
use App\Http\Controllers\AdministratorEnrollmentManagementController;
use App\Http\Controllers\AdministratorEnrollmentPeriodController;
use App\Http\Controllers\AdministratorEnrollmentPolicyController;
use App\Http\Controllers\AdministratorEnrollmentTransferController;
use App\Http\Controllers\AdministratorEnrollmentWaitlistController;
use App\Http\Controllers\AdministratorEventController;
use App\Http\Controllers\AdministratorFacultyCustomFieldController;
use App\Http\Controllers\AdministratorFacultyImportController;
use App\Http\Controllers\AdministratorFacultyManagementController;
use App\Http\Controllers\AdministratorFinanceController;
use App\Http\Controllers\AdministratorGlobalSearchController;
use App\Http\Controllers\AdministratorGlobalSearchResultsController;
use App\Http\Controllers\AdministratorGradeReleaseController;
use App\Http\Controllers\AdministratorIndustryCodeController;
use App\Http\Controllers\AdministratorModuleMarketplaceController;
use App\Http\Controllers\AdministratorRegistrarDocumentController;
use App\Http\Controllers\AdministratorRegistrarInsightsController;
use App\Http\Controllers\AdministratorRolesController;
use App\Http\Controllers\AdministratorSchedulingAnalyticsController;
use App\Http\Controllers\AdministratorStudentDocumentController;
use App\Http\Controllers\AdministratorStudentDuplicateController;
use App\Http\Controllers\AdministratorStudentHoldController;
use App\Http\Controllers\AdministratorStudentManagementController;
use App\Http\Controllers\AdministratorTuitionAdjustmentController;
use App\Http\Controllers\AdministratorTuitionUpdateRequestController;
use App\Http\Controllers\AdministratorUserManagementController;
use App\Http\Controllers\ApiKeyController;
use App\Http\Controllers\UserSettingController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

// Allow any authenticated user to stop impersonating (since they might be impersonating a non-admin)
Route::post('/administrators/users/stop-impersonating', [AdministratorUserManagementController::class, 'stopImpersonating'])
    ->middleware('auth')
    ->name('administrators.users.stop-impersonating');

Route::middleware(['auth', 'administrators.only'])
    ->prefix('administrators')
    ->name('administrators.')
    ->group(function (): void {
        Route::get('/', function () {
            return redirect()->route('administrators.dashboard');
        })->name('home');

        // Dedicated dashboard views
        Route::get('/dashboard/overview', [AdministratorDashboardController::class, 'overview'])->name('dashboard.overview');
        Route::get('/dashboard/enrollment', [AdministratorDashboardController::class, 'enrollment'])->name('dashboard.enrollment');
        Route::get('/dashboard/students', [AdministratorDashboardController::class, 'students'])->name('dashboard.students');
        Route::get('/dashboard/operations', [AdministratorDashboardController::class, 'operations'])->name('dashboard.operations');
        Route::get('/dashboard/legacy', [AdministratorDashboardController::class, 'overview'])->name('dashboard.legacy');

        // Role-scoped desks. The registry decides which desks a user may open, so there is
        // one route for every desk rather than one route per role.
        Route::get('/desks/{desk}', [AdministratorDashboardController::class, 'show'])
            ->name('desks.show');

        Route::get('/dashboard', [AdministratorDashboardController::class, 'index'])
            ->name('dashboard');

        Route::get('/settings', [App\Http\Controllers\ProfileController::class, 'index'])->name('settings.index');
        Route::get('/settings/newsletter', [App\Http\Controllers\AdministratorSystemManagementController::class, 'newsletter'])->name('settings.newsletter.index');
        Route::put('/settings', [App\Http\Controllers\ProfileController::class, 'updateUser'])->name('settings.update');
        Route::post('/settings/email-change/reauth-code', [App\Http\Controllers\EmailChangeController::class, 'sendReauthCode'])->middleware('throttle:3,1')->name('settings.email-change.reauth-code');
        Route::delete('/settings/email-change', [App\Http\Controllers\EmailChangeController::class, 'cancelPending'])->name('settings.email-change.cancel');
        Route::put('/settings/payment-workspace', [App\Http\Controllers\ProfileController::class, 'updatePaymentWorkspace'])->name('settings.payment-workspace.update');
        Route::put('/settings/faculty', [App\Http\Controllers\ProfileController::class, 'updateFaculty'])->name('settings.faculty.update');
        Route::put('/settings/password', [App\Http\Controllers\ProfileController::class, 'changePassword'])->name('settings.password.update');
        Route::post('/settings/two-factor-authentication/enable', [App\Http\Controllers\ProfileController::class, 'enableTwoFactor'])->name('settings.two-factor.enable');
        Route::post('/settings/two-factor-authentication/confirm', [App\Http\Controllers\ProfileController::class, 'confirmTwoFactor'])->name('settings.two-factor.confirm');
        Route::delete('/settings/two-factor-authentication', [App\Http\Controllers\ProfileController::class, 'disableTwoFactor'])->name('settings.two-factor.disable');
        Route::post('/settings/two-factor-authentication/login-challenges', [App\Http\Controllers\ProfileController::class, 'toggleSecurityTwoFactor'])->name('settings.two-factor.login-challenges');
        Route::post('/settings/email-authentication', [App\Http\Controllers\ProfileController::class, 'toggleEmailAuthentication'])->name('settings.email-auth.toggle');
        Route::post('/settings/two-factor-authentication/recovery-codes', [App\Http\Controllers\ProfileController::class, 'regenerateRecoveryCodes'])->name('settings.two-factor.recovery-codes');
        Route::delete('/settings/other-browser-sessions', [App\Http\Controllers\ProfileController::class, 'logoutOtherBrowserSessions'])->name('settings.browser-sessions.logout');

        Route::post('/settings/passkeys/reauth/code', [App\Http\Controllers\PasskeyController::class, 'sendReauthCode'])
            ->middleware('throttle:passkey-reauth-email')
            ->name('settings.passkeys.reauth.code');
        Route::post('/settings/passkeys/reauth', [App\Http\Controllers\PasskeyController::class, 'reauthenticate'])
            ->middleware('throttle:passkey-reauth')
            ->name('settings.passkeys.reauth');
        Route::post('/settings/passkeys/options', [App\Http\Controllers\PasskeyController::class, 'generateRegistrationOptions'])
            ->middleware('passkey.reauth')
            ->name('settings.passkeys.options');
        Route::post('/settings/passkeys', [App\Http\Controllers\PasskeyController::class, 'store'])
            ->middleware('passkey.reauth')
            ->name('settings.passkeys.store');
        Route::delete('/settings/passkeys/{id}', [App\Http\Controllers\PasskeyController::class, 'destroy'])->name('settings.passkeys.destroy');
        Route::get('/settings/passkeys', [App\Http\Controllers\PasskeyController::class, 'index'])->name('settings.passkeys.index');

        Route::get('/settings/api-keys', [ApiKeyController::class, 'index'])->name('settings.api-keys.index');
        Route::post('/settings/api-keys', [ApiKeyController::class, 'store'])->name('settings.api-keys.store');
        Route::delete('/settings/api-keys/{id}', [ApiKeyController::class, 'destroy'])->name('settings.api-keys.destroy');
        Route::get('/settings/api-keys/developer-mode', [ApiKeyController::class, 'checkDeveloperMode'])->name('settings.api-keys.developer-mode');
        Route::get('/settings/oauth-connections', [ApiKeyController::class, 'oauthConnections'])->name('settings.oauth-connections.index');
        Route::delete('/settings/oauth-connections/{tokenId}', [ApiKeyController::class, 'revokeOAuthConnection'])->name('settings.oauth-connections.destroy');

        Route::post('/settings/experimental-features', [App\Http\Controllers\ProfileController::class, 'toggleExperimentalFeatures'])->name('settings.experimental-features');

        Route::get('/enrollments', [AdministratorEnrollmentManagementController::class, 'index'])->name('enrollments.index');
        Route::get('/enrollments/applicants', [AdministratorEnrollmentManagementController::class, 'applicants'])->name('enrollments.applicants');
        Route::post('/enrollments/applicants/bulk-action', AdministratorApplicantBulkActionController::class)->name('enrollments.applicants.bulk-action');
        Route::get('/registrar/analytics', [AdministratorRegistrarInsightsController::class, 'analytics'])->name('registrar.analytics.index');
        Route::get('/registrar/analytics/export', [AdministratorRegistrarInsightsController::class, 'export'])->name('registrar.analytics.export');
        Route::post('/registrar/analytics/student-profile-imports', [AdministratorRegistrarInsightsController::class, 'storeStudentProfileImport'])
            ->middleware('throttle:10,1')
            ->name('registrar.analytics.student-profile-imports.store');
        Route::post('/registrar/analytics/student-profile-imports/{studentProfileImport}/confirm', [AdministratorRegistrarInsightsController::class, 'confirmStudentProfileImport'])
            ->middleware('throttle:10,1')
            ->name('registrar.analytics.student-profile-imports.confirm');
        Route::get('/registrar/reports', [AdministratorRegistrarInsightsController::class, 'reports'])->name('registrar.reports.index');
        Route::get('/registrar/reports/regulatory/course-options', [AdministratorRegistrarInsightsController::class, 'regulatoryCourseOptions'])
            ->name('registrar.reports.regulatory.course-options');
        Route::get('/registrar/reports/regulatory/{reportKey}/preview', [AdministratorRegistrarInsightsController::class, 'regulatoryPreview'])
            ->where('reportKey', '[a-z0-9_-]+')
            ->name('registrar.reports.regulatory.preview');
        Route::get('/registrar/reports/regulatory/{reportKey}/export', [AdministratorRegistrarInsightsController::class, 'regulatoryExport'])
            ->where('reportKey', '[a-z0-9_-]+')
            ->name('registrar.reports.regulatory.export');
        // Legacy aliases retained for existing bookmarks and integrations.
        Route::get('/registrar/reports/ched/preview', [AdministratorRegistrarInsightsController::class, 'chedPreview'])->name('registrar.reports.ched.preview');
        Route::get('/registrar/reports/ched/export', [AdministratorRegistrarInsightsController::class, 'chedExport'])->name('registrar.reports.ched.export');
        Route::get('/registrar/documents/preview', [AdministratorRegistrarDocumentController::class, 'preview'])->name('registrar.documents.preview');
        Route::get('/registrar/documents/pdf', [AdministratorRegistrarDocumentController::class, 'pdf'])->name('registrar.documents.pdf');

        // Official Registrar Credential & Document Requests
        Route::get('/document-requests', [AdministratorCredentialRequestController::class, 'index'])->name('document-requests.index');
        Route::patch('/document-requests/{credentialRequest}', [AdministratorCredentialRequestController::class, 'update'])
            ->whereNumber('credentialRequest')
            ->name('document-requests.update');

        // Campus & Alumni Events Management
        Route::get('/events', [AdministratorEventController::class, 'index'])->name('events.index');
        Route::post('/events', [AdministratorEventController::class, 'store'])->name('events.store');
        Route::put('/events/{event}', [AdministratorEventController::class, 'update'])
            ->whereNumber('event')
            ->name('events.update');
        Route::delete('/events/{event}', [AdministratorEventController::class, 'destroy'])
            ->whereNumber('event')
            ->name('events.destroy');
        Route::get('/enrollments/create', [AdministratorEnrollmentManagementController::class, 'create'])->name('enrollments.create');
        Route::get('/enrollments/batch', [AdministratorBatchEnrollmentController::class, 'index'])->name('enrollments.batch.index');
        Route::get('/enrollments/batch/preview', [AdministratorBatchEnrollmentController::class, 'preview'])->name('enrollments.batch.preview');
        Route::post('/enrollments/batch', [AdministratorBatchEnrollmentController::class, 'store'])->name('enrollments.batch.store');
        Route::get('/enrollments/waitlists', [AdministratorEnrollmentWaitlistController::class, 'index'])->name('enrollments.waitlists.index');
        Route::post('/enrollments/waitlists', [AdministratorEnrollmentWaitlistController::class, 'store'])->name('enrollments.waitlists.store');
        Route::post('/enrollments/waitlists/auto-assign', [AdministratorEnrollmentWaitlistController::class, 'autoAssign'])->name('enrollments.waitlists.auto-assign');
        Route::post('/enrollments/waitlists/assign/{subjectEnrollment}', [AdministratorEnrollmentWaitlistController::class, 'assign'])
            ->whereNumber('subjectEnrollment')
            ->name('enrollments.waitlists.assign');
        Route::post('/enrollments/waitlists/{waitlist}/promote', [AdministratorEnrollmentWaitlistController::class, 'promote'])
            ->whereNumber('waitlist')
            ->name('enrollments.waitlists.promote');
        Route::delete('/enrollments/waitlists/{waitlist}', [AdministratorEnrollmentWaitlistController::class, 'destroy'])
            ->whereNumber('waitlist')
            ->name('enrollments.waitlists.destroy');
        Route::post('/enrollments', [AdministratorEnrollmentManagementController::class, 'store'])->name('enrollments.store');
        Route::post('/enrollments/bulk-action', [AdministratorEnrollmentManagementController::class, 'bulkAction'])->name('enrollments.bulk-action');
        Route::post('/enrollments/discounts', [AdministratorEnrollmentDiscountController::class, 'store'])->name('enrollments.discounts.store');
        Route::get('/enrollments/period', [AdministratorEnrollmentPeriodController::class, 'show'])->name('enrollments.period.show');
        Route::put('/enrollments/period', [AdministratorEnrollmentPeriodController::class, 'upsert'])->name('enrollments.period.upsert');
        Route::get('/enrollments/holds', [AdministratorStudentHoldController::class, 'index'])->name('enrollments.holds.index');
        Route::post('/enrollments/holds', [AdministratorStudentHoldController::class, 'store'])->name('enrollments.holds.store');
        Route::get('/enrollments/holds/students/{student}', [AdministratorStudentHoldController::class, 'forStudent'])
            ->whereNumber('student')
            ->name('enrollments.holds.student');
        Route::post('/enrollments/holds/{hold}/release', [AdministratorStudentHoldController::class, 'release'])
            ->whereNumber('hold')
            ->name('enrollments.holds.release');
        Route::post('/enrollments/holds/{hold}/override', [AdministratorStudentHoldController::class, 'override'])
            ->whereNumber('hold')
            ->name('enrollments.holds.override');

        // Enrollment Form Data API endpoints
        Route::get('/enrollments/api/students', [AdministratorEnrollmentManagementController::class, 'searchStudents'])->name('enrollments.api.students');
        Route::get('/enrollments/api/subjects', [AdministratorEnrollmentManagementController::class, 'searchSubjects'])->name('enrollments.api.subjects');
        Route::get('/enrollments/api/sections', [AdministratorEnrollmentManagementController::class, 'getSubjectSections'])->name('enrollments.api.sections');
        Route::get('/enrollments/api/student-details', [AdministratorEnrollmentManagementController::class, 'getStudentDetails'])->name('enrollments.api.student-details');
        Route::get('/enrollments/api/calculate-fees', [AdministratorEnrollmentManagementController::class, 'calculateSubjectFees'])->name('enrollments.api.calculate-fees');
        Route::get('/enrollments/api/year-level-by-department', [AdministratorEnrollmentManagementController::class, 'yearLevelByDepartment'])->name('enrollments.api.year-level-by-department');
        Route::get('/enrollments/api/department-by-year-level', [AdministratorEnrollmentManagementController::class, 'departmentByYearLevel'])->name('enrollments.api.department-by-year-level');

        Route::patch('/enrollments/{student}', [AdministratorEnrollmentManagementController::class, 'update'])->whereNumber('student')->name('enrollments.scholarship.update');
        Route::post('/enrollments/applicants/{student}/notify-approval', [AdministratorEnrollmentManagementController::class, 'notifyApplicantApproval'])->whereNumber('student')->name('enrollments.applicants.notify-approval');
        Route::get('/enrollments/applicants/{student}', [AdministratorEnrollmentManagementController::class, 'applicant'])->whereNumber('student')->name('enrollments.applicants.show');
        Route::get('/enrollments/applicants/{student}/documents/{requirement}', [AdministratorEnrollmentManagementController::class, 'applicantDocument'])
            ->whereNumber(['student', 'requirement'])
            ->name('enrollments.applicants.document');
        Route::get('/enrollments/applicants/{student}/cancel/preview', [AdministratorEnrollmentManagementController::class, 'previewApplicantCancellation'])
            ->whereNumber('student')
            ->name('enrollments.applicants.cancel.preview');
        Route::post('/enrollments/applicants/{student}/cancel', [AdministratorEnrollmentManagementController::class, 'cancelApplicant'])
            ->whereNumber('student')
            ->name('enrollments.applicants.cancel');
        Route::post('/enrollments/applicants/{student}/cancel/revert', [AdministratorEnrollmentManagementController::class, 'revertApplicantCancellation'])
            ->whereNumber('student')
            ->name('enrollments.applicants.cancel.revert');
        Route::get('/enrollments/{enrollment}', [AdministratorEnrollmentManagementController::class, 'show'])->whereNumber('enrollment')->withTrashed()->name('enrollments.show');
        Route::get('/enrollments/{enrollment}/summary', [AdministratorEnrollmentManagementController::class, 'summary'])->whereNumber('enrollment')->name('enrollments.summary');
        Route::patch('/enrollments/{enrollment}/remarks', [AdministratorEnrollmentManagementController::class, 'updateRemarks'])
            ->whereNumber('enrollment')
            ->name('enrollments.remarks.update');
        Route::patch('/enrollments/{enrollment}/subjects/{subjectEnrollment}/section', [AdministratorEnrollmentManagementController::class, 'swapSubjectSection'])
            ->whereNumber(['enrollment', 'subjectEnrollment'])
            ->name('enrollments.subjects.section.update');

        // Enrollment Actions
        Route::post('/enrollments/{enrollment}/verify-head-dept', [AdministratorEnrollmentManagementController::class, 'verifyHeadDept'])->whereNumber('enrollment')->name('enrollments.verify-head-dept');
        Route::post('/enrollments/{enrollment}/verify-cashier', [AdministratorEnrollmentManagementController::class, 'verifyCashier'])->whereNumber('enrollment')->name('enrollments.verify-cashier');
        Route::post('/enrollments/{enrollment}/verify-cashier-no-receipt', [AdministratorEnrollmentManagementController::class, 'verifyCashierNoReceipt'])->whereNumber('enrollment')->name('enrollments.verify-cashier-no-receipt');
        Route::post('/enrollments/{enrollment}/undo-cashier', [AdministratorEnrollmentManagementController::class, 'undoCashierVerification'])->whereNumber('enrollment')->name('enrollments.undo-cashier');
        Route::post('/enrollments/{enrollment}/undo-head-dept', [AdministratorEnrollmentManagementController::class, 'undoHeadDeptVerification'])->whereNumber('enrollment')->name('enrollments.undo-head-dept');
        Route::post('/enrollments/{enrollment}/advance-pipeline-step', [AdministratorEnrollmentManagementController::class, 'advancePipelineStep'])->whereNumber('enrollment')->name('enrollments.advance-pipeline-step');
        Route::post('/enrollments/{enrollment}/transitions', [AdministratorEnrollmentPolicyController::class, 'transition'])->whereNumber('enrollment')->name('enrollments.transitions.store');
        Route::post('/enrollments/{enrollment}/reopen', [AdministratorEnrollmentPolicyController::class, 'reopen'])->whereNumber('enrollment')->name('enrollments.reopen');
        Route::post('/enrollments/{enrollment}/cancel', [AdministratorEnrollmentPolicyController::class, 'cancel'])->whereNumber('enrollment')->name('enrollments.cancel');
        Route::post('/enrollments/{enrollment}/undo-cancellation', [AdministratorEnrollmentManagementController::class, 'undoCancellation'])->whereNumber('enrollment')->name('enrollments.undo-cancellation');
        Route::post('/enrollments/{enrollment}/requirements/{requirement}/review', [AdministratorEnrollmentPolicyController::class, 'reviewRequirement'])
            ->whereNumber(['enrollment', 'requirement'])
            ->scopeBindings()
            ->name('enrollments.requirements.review');
        Route::get('/enrollments/{enrollment}/requirements/{requirement}/document', [AdministratorEnrollmentManagementController::class, 'requirementDocument'])
            ->whereNumber(['enrollment', 'requirement'])
            ->scopeBindings()
            ->name('enrollments.requirements.document');
        Route::post('/enrollments/{enrollment}/enroll-class', [AdministratorEnrollmentManagementController::class, 'enrollInClass'])->whereNumber('enrollment')->name('enrollments.enroll-class');
        Route::post('/enrollments/{enrollment}/retry-enrollment', [AdministratorEnrollmentManagementController::class, 'retryEnrollment'])->whereNumber('enrollment')->name('enrollments.retry-enrollment');
        Route::post('/enrollments/{enrollment}/resend-assessment', [AdministratorEnrollmentManagementController::class, 'resendAssessment'])->whereNumber('enrollment')->middleware('throttle:6,1')->name('enrollments.resend-assessment');
        Route::post('/enrollments/{enrollment}/create-assessment-pdf', [AdministratorEnrollmentManagementController::class, 'createAssessmentPdf'])->whereNumber('enrollment')->name('enrollments.create-assessment-pdf');
        Route::get('/enrollments/{enrollment}/class-schedule-changes/preview', [AdministratorEnrollmentManagementController::class, 'classScheduleChangesPreview'])->whereNumber('enrollment')->name('enrollments.class-schedule-changes.preview');
        Route::post('/enrollments/{enrollment}/class-schedule-changes/notify', [AdministratorEnrollmentManagementController::class, 'notifyClassScheduleChanges'])->whereNumber('enrollment')->middleware('throttle:6,1')->name('enrollments.class-schedule-changes.notify');
        Route::get('/enrollments/{enrollment}/assessment-preview-data', [AdministratorEnrollmentManagementController::class, 'assessmentPreviewData'])->whereNumber('enrollment')->name('enrollments.assessment-preview-data');
        Route::get('/enrollments/{enrollment}/assessment-preview', [AdministratorEnrollmentManagementController::class, 'assessmentPreview'])->whereNumber('enrollment')->name('enrollments.assessment-preview');
        Route::get('/enrollments/{enrollment}/assessment-download', [AdministratorEnrollmentManagementController::class, 'downloadAssessment'])->whereNumber('enrollment')->name('enrollments.assessment-download');
        Route::get('/enrollments/{enrollment}/edit', [AdministratorEnrollmentManagementController::class, 'edit'])->whereNumber('enrollment')->name('enrollments.edit');
        Route::put('/enrollments/{enrollment}', [AdministratorEnrollmentManagementController::class, 'updateEnrollment'])->whereNumber('enrollment')->name('enrollments.update');
        Route::post('/enrollments/{enrollment}/quick-enroll', [AdministratorEnrollmentManagementController::class, 'quickEnroll'])->whereNumber('enrollment')->name('enrollments.quick-enroll');
        Route::patch('/enrollments/{enrollment}/transactions/{transaction}', [AdministratorEnrollmentManagementController::class, 'updateTransaction'])->whereNumber('enrollment')->whereNumber('transaction')->name('enrollments.transactions.update');
        Route::patch('/enrollments/{enrollment}/tuition', [AdministratorEnrollmentManagementController::class, 'updateTuition'])->whereNumber('enrollment')->name('enrollments.tuition.update');
        Route::delete('/enrollments/{enrollment}', [AdministratorEnrollmentManagementController::class, 'destroy'])->whereNumber('enrollment')->name('enrollments.destroy');
        Route::delete('/enrollments/{enrollment}/force', [AdministratorEnrollmentManagementController::class, 'forceDestroy'])->whereNumber('enrollment')->name('enrollments.force-destroy');
        Route::post('/enrollments/{enrollment}/restore', [AdministratorEnrollmentManagementController::class, 'restore'])->whereNumber('enrollment')->name('enrollments.restore');
        Route::get('/enrollments/{enrollment}/activity-log', [AdministratorEnrollmentManagementController::class, 'activityLog'])->whereNumber('enrollment')->name('enrollments.activity-log');
        Route::post('/enrollments/{enrollment}/restore-subjects', [AdministratorEnrollmentManagementController::class, 'restoreSubjects'])->whereNumber('enrollment')->name('enrollments.restore-subjects');
        Route::get('/enrollments/{enrollment}/load-changes', [AdministratorEnrollmentLoadChangeController::class, 'index'])
            ->whereNumber('enrollment')
            ->name('enrollments.load-changes.index');
        Route::post('/enrollments/{enrollment}/load-changes/preview', [AdministratorEnrollmentLoadChangeController::class, 'preview'])
            ->whereNumber('enrollment')
            ->name('enrollments.load-changes.preview');
        Route::post('/enrollments/{enrollment}/load-changes', [AdministratorEnrollmentLoadChangeController::class, 'store'])
            ->whereNumber('enrollment')
            ->name('enrollments.load-changes.store');
        Route::post('/enrollments/{enrollment}/load-changes/{loadChange}/approve', [AdministratorEnrollmentLoadChangeController::class, 'approve'])
            ->whereNumber(['enrollment', 'loadChange'])
            ->name('enrollments.load-changes.approve');
        Route::post('/enrollments/{enrollment}/load-changes/{loadChange}/reject', [AdministratorEnrollmentLoadChangeController::class, 'reject'])
            ->whereNumber(['enrollment', 'loadChange'])
            ->name('enrollments.load-changes.reject');
        Route::get('/enrollments/{enrollment}/load-changes/{loadChange}/slip', [AdministratorEnrollmentLoadChangeController::class, 'slip'])
            ->whereNumber(['enrollment', 'loadChange'])
            ->name('enrollments.load-changes.slip');
        Route::get('/enrollments/{enrollment}/transfers', [AdministratorEnrollmentTransferController::class, 'index'])
            ->whereNumber('enrollment')
            ->name('enrollments.transfers.index');
        Route::post('/enrollments/{enrollment}/transfers/preview', [AdministratorEnrollmentTransferController::class, 'preview'])
            ->whereNumber('enrollment')
            ->name('enrollments.transfers.preview');
        Route::post('/enrollments/{enrollment}/transfers/section', [AdministratorEnrollmentTransferController::class, 'transferSection'])
            ->whereNumber('enrollment')
            ->name('enrollments.transfers.section');
        Route::post('/enrollments/{enrollment}/transfers/program', [AdministratorEnrollmentTransferController::class, 'shiftProgram'])
            ->whereNumber('enrollment')
            ->name('enrollments.transfers.program');

        // Enrollment Reports
        Route::post('/enrollments/reports/bulk-assessments', [AdministratorEnrollmentManagementController::class, 'generateBulkAssessments'])->name('enrollments.reports.bulk-assessments');
        Route::get('/enrollments/reports/data', [AdministratorEnrollmentManagementController::class, 'enrollmentReportData'])->name('enrollments.reports.data');
        Route::get('/enrollments/reports/preview-pdf', [AdministratorEnrollmentManagementController::class, 'enrollmentReportPreviewPdf'])->name('enrollments.reports.preview-pdf');
        Route::get('/enrollments/reports/pdf', [AdministratorEnrollmentManagementController::class, 'enrollmentReportPdf'])->name('enrollments.reports.pdf');
        Route::get('/enrollments/reports/export', [AdministratorEnrollmentManagementController::class, 'enrollmentReportExport'])->name('enrollments.reports.export');
        Route::get('/enrollments/reports/subject-options', [AdministratorEnrollmentManagementController::class, 'reportSubjectOptions'])->name('enrollments.reports.subject-options');
        Route::get('/enrollments/reports/course-options', [AdministratorEnrollmentManagementController::class, 'reportCourseOptions'])->name('enrollments.reports.course-options');

        // Global Search (Administrator)
        Route::get('/search', AdministratorGlobalSearchController::class)
            ->middleware('throttle:global-search')
            ->name('search');

        Route::get('/search/results', AdministratorGlobalSearchResultsController::class)
            ->middleware('throttle:global-search')
            ->name('search.results');

        // Semester / School Year preferences (Administrator)
        Route::put('/settings/semester', [UserSettingController::class, 'updateSemester'])->name('settings.semester.update');
        Route::put('/settings/school-year', [UserSettingController::class, 'updateSchoolYear'])->name('settings.school-year.update');
        Route::put('/settings/active-school', [UserSettingController::class, 'updateActiveSchool'])->name('settings.active-school.update');
        Route::put('/settings/tuition-adjustment-workspace', [App\Http\Controllers\ProfileController::class, 'updateTuitionAdjustmentWorkspace'])->name('settings.tuition-adjustment-workspace.update');

        // Finance and Billing
        Route::get('/finance', [AdministratorFinanceController::class, 'index'])->name('finance.index');
        Route::get('/finance/invoices', [AdministratorFinanceController::class, 'invoices'])->name('finance.invoices');
        Route::post('/finance/invoices/{enrollment}/send', [AdministratorFinanceController::class, 'sendInvoice'])->whereNumber('enrollment')->middleware('throttle:6,1')->name('finance.invoices.send');
        Route::get('/finance/payments', [AdministratorFinanceController::class, 'payments'])->name('finance.payments');
        Route::get('/finance/payments/create', [AdministratorFinanceController::class, 'create'])->name('finance.payments.create');
        Route::post('/finance/payments', [AdministratorFinanceController::class, 'store'])->name('finance.payments.store');
        Route::post('/finance/payments/ledger/resolve', [AdministratorFinanceController::class, 'resolvePaymentLedger'])
            ->middleware('throttle:120,1')
            ->name('finance.payments.ledger.resolve');
        Route::post('/finance/payments/batch', [AdministratorFinanceController::class, 'storeBatch'])
            ->middleware('throttle:30,1')
            ->name('finance.payments.batch.store');
        Route::get('/finance/tuition-adjustments', [AdministratorTuitionAdjustmentController::class, 'index'])->name('finance.tuition-adjustments.index');
        Route::get('/finance/tuition-adjustments/rows', [AdministratorTuitionAdjustmentController::class, 'rows'])->name('finance.tuition-adjustments.rows');
        Route::get('/finance/tuition-adjustments/template', [AdministratorTuitionAdjustmentController::class, 'downloadTemplate'])->name('finance.tuition-adjustments.template');
        Route::post('/finance/tuition-adjustments/imports', [AdministratorTuitionAdjustmentController::class, 'storeSpreadsheetImport'])
            ->middleware('throttle:30,1')
            ->name('finance.tuition-adjustments.imports.store');
        Route::get('/finance/tuition-adjustments/imports/{spreadsheetImport}', [AdministratorTuitionAdjustmentController::class, 'showSpreadsheetImport'])
            ->name('finance.tuition-adjustments.imports.show');
        Route::post('/finance/tuition-adjustments/imports/{spreadsheetImport}/confirm', [AdministratorTuitionAdjustmentController::class, 'confirmSpreadsheetImport'])
            ->middleware('throttle:30,1')
            ->name('finance.tuition-adjustments.imports.confirm');
        Route::get('/finance/tuition-update-requests', [AdministratorTuitionUpdateRequestController::class, 'index'])->name('finance.tuition-update-requests.index');
        Route::get('/finance/tuition-update-requests/{tuitionUpdateRequest}', [AdministratorTuitionUpdateRequestController::class, 'show'])->whereNumber('tuitionUpdateRequest')->name('finance.tuition-update-requests.show');
        Route::post('/finance/tuition-update-requests/{tuitionUpdateRequest}/claim', [AdministratorTuitionUpdateRequestController::class, 'claim'])->whereNumber('tuitionUpdateRequest')->middleware('throttle:30,1')->name('finance.tuition-update-requests.claim');
        Route::post('/finance/tuition-update-requests/{tuitionUpdateRequest}/resolve-payment', [AdministratorTuitionUpdateRequestController::class, 'resolvePayment'])->whereNumber('tuitionUpdateRequest')->middleware('throttle:30,1')->name('finance.tuition-update-requests.resolve-payment');
        Route::post('/finance/tuition-update-requests/{tuitionUpdateRequest}/adjust-payment', [AdministratorTuitionUpdateRequestController::class, 'adjustPayment'])->whereNumber('tuitionUpdateRequest')->middleware('throttle:30,1')->name('finance.tuition-update-requests.adjust-payment');
        Route::post('/finance/tuition-update-requests/{tuitionUpdateRequest}/adjust-and-resolve-payment', [AdministratorTuitionUpdateRequestController::class, 'adjustAndResolvePayment'])->whereNumber('tuitionUpdateRequest')->middleware('throttle:30,1')->name('finance.tuition-update-requests.adjust-and-resolve-payment');
        Route::post('/finance/tuition-update-requests/{tuitionUpdateRequest}/record-and-resolve-payment', [AdministratorTuitionUpdateRequestController::class, 'recordAndResolvePayment'])->whereNumber('tuitionUpdateRequest')->middleware('throttle:30,1')->name('finance.tuition-update-requests.record-and-resolve-payment');
        Route::post('/finance/tuition-update-requests/{tuitionUpdateRequest}/resolve-adjustment', [AdministratorTuitionUpdateRequestController::class, 'resolveAdjustment'])->whereNumber('tuitionUpdateRequest')->middleware('throttle:30,1')->name('finance.tuition-update-requests.resolve-adjustment');
        Route::post('/finance/tuition-update-requests/{tuitionUpdateRequest}/resolve', [AdministratorTuitionUpdateRequestController::class, 'resolve'])->whereNumber('tuitionUpdateRequest')->middleware('throttle:30,1')->name('finance.tuition-update-requests.resolve');
        Route::post('/finance/tuition-update-requests/{tuitionUpdateRequest}/reject', [AdministratorTuitionUpdateRequestController::class, 'reject'])->whereNumber('tuitionUpdateRequest')->middleware('throttle:30,1')->name('finance.tuition-update-requests.reject');
        Route::post('/finance/tuition-update-requests/{tuitionUpdateRequest}/resend-email', [AdministratorTuitionUpdateRequestController::class, 'resendEmail'])->whereNumber('tuitionUpdateRequest')->middleware('throttle:30,1')->name('finance.tuition-update-requests.resend-email');
        Route::post('/finance/tuition-adjustments/resolve', [AdministratorTuitionAdjustmentController::class, 'resolve'])
            ->middleware('throttle:120,1')
            ->name('finance.tuition-adjustments.resolve');
        Route::post('/finance/tuition-adjustments/preview', [AdministratorTuitionAdjustmentController::class, 'preview'])
            ->middleware('throttle:60,1')
            ->name('finance.tuition-adjustments.preview');
        Route::get('/finance/tuition-adjustments/revisions/{tuition}', [AdministratorTuitionAdjustmentController::class, 'revisions'])
            ->whereNumber('tuition')
            ->name('finance.tuition-adjustments.revisions');
        Route::post('/finance/tuition-adjustments/batch', [AdministratorTuitionAdjustmentController::class, 'storeBatch'])
            ->middleware('throttle:30,1')
            ->name('finance.tuition-adjustments.batch.store');
        Route::post('/finance/tuition-adjustments/{adjustment}/retry-notification', [AdministratorTuitionAdjustmentController::class, 'retryNotification'])
            ->whereNumber('adjustment')
            ->middleware('throttle:12,1')
            ->name('finance.tuition-adjustments.notifications.retry');
        Route::post('/finance/payments/{transaction}/resend-receipt', [AdministratorFinanceController::class, 'resendReceipt'])->whereNumber('transaction')->middleware('throttle:6,1')->name('finance.payments.resend-receipt');
        Route::get('/finance/documents/{issuance}/download', [AdministratorFinanceController::class, 'downloadFinancialDocument'])->name('finance.documents.download');
        Route::post('/finance/documents/{issuance}/resend', [AdministratorFinanceController::class, 'resendFinancialDocument'])->middleware('throttle:6,1')->name('finance.documents.resend');
        Route::get('/finance/payments/{transaction}', [AdministratorFinanceController::class, 'show'])->name('finance.payments.show');
        Route::get('/finance/api/student-details', [AdministratorFinanceController::class, 'getStudentDetails'])->name('finance.api.student-details');
        Route::get('/finance/api/students/{student}/transactions', [AdministratorFinanceController::class, 'studentTransactions'])->whereNumber('student')->name('finance.api.student-transactions');
        Route::get('/finance/reports', [AdministratorFinanceController::class, 'reports'])->name('finance.reports');

        // Finance Report API Endpoints
        Route::get('/finance/reports/daily-collection', [AdministratorFinanceController::class, 'dailyCollectionReport'])->name('finance.reports.daily-collection');
        Route::get('/finance/reports/collection', [AdministratorFinanceController::class, 'collectionReport'])->name('finance.reports.collection');
        Route::get('/finance/reports/outstanding-balances', [AdministratorFinanceController::class, 'outstandingBalancesReport'])->name('finance.reports.outstanding-balances');
        Route::get('/finance/reports/scholarship', [AdministratorFinanceController::class, 'scholarshipReport'])->name('finance.reports.scholarship');
        Route::get('/finance/reports/revenue-breakdown', [AdministratorFinanceController::class, 'revenueBreakdownReport'])->name('finance.reports.revenue-breakdown');
        Route::get('/finance/reports/fully-paid', [AdministratorFinanceController::class, 'fullyPaidReport'])->name('finance.reports.fully-paid');
        Route::get('/finance/reports/cashier-performance', [AdministratorFinanceController::class, 'cashierPerformanceReport'])->name('finance.reports.cashier-performance');

        // Students Management
        Route::get('/students', [AdministratorStudentManagementController::class, 'index'])->name('students.index');
        Route::get('/students/create', [AdministratorStudentManagementController::class, 'create'])->name('students.create');
        Route::get('/students/generate-id', [AdministratorStudentManagementController::class, 'generateId'])->name('students.generate-id');
        Route::post('/students', [AdministratorStudentManagementController::class, 'store'])->name('students.store');
        Route::post('/students/quick-create', [AdministratorStudentManagementController::class, 'quickStore'])->name('students.quick-create');
        Route::post('/students/batch-import/validate', [AdministratorStudentManagementController::class, 'validateBatchImport'])->name('students.batch-import.validate');
        Route::post('/students/batch-import/commit', [AdministratorStudentManagementController::class, 'commitBatchImport'])->name('students.batch-import.commit');
        Route::patch('/students/bulk/update-status', [AdministratorStudentManagementController::class, 'bulkUpdateStatus'])->name('students.bulk-update-status');
        Route::patch('/students/bulk/promote', [AdministratorStudentManagementController::class, 'bulkPromote'])->name('students.bulk-promote');
        Route::post('/students/bulk/restore', [AdministratorStudentManagementController::class, 'bulkRestore'])->name('students.bulk-restore');
        Route::post('/students/bulk/manage-clearance', [AdministratorStudentManagementController::class, 'bulkManageClearance'])->name('students.bulk-manage-clearance');
        Route::post('/students/bulk/publish-grades', [AdministratorStudentManagementController::class, 'bulkPublishGrades'])->name('students.bulk-publish-grades');
        Route::post('/students/bulk/email', [AdministratorStudentManagementController::class, 'bulkSendEmail'])->name('students.bulk-email');
        Route::post('/students/bulk/portal-accounts', [AdministratorStudentManagementController::class, 'bulkProvisionPortalAccounts'])->name('students.bulk-portal-accounts');
        Route::delete('/students/bulk', [AdministratorStudentManagementController::class, 'bulkDestroy'])->name('students.bulk-destroy');
        Route::delete('/students/bulk/force', [AdministratorStudentManagementController::class, 'bulkForceDestroy'])->name('students.bulk-force-destroy');
        Route::get('/students/documents', [AdministratorStudentDocumentController::class, 'listAll'])->name('students.documents.list');
        Route::post('/students/documents/bulk-remind', [AdministratorStudentDocumentController::class, 'bulkRemind'])->name('students.documents.bulk-remind');
        Route::get('/students/duplicates', [AdministratorStudentDuplicateController::class, 'index'])->name('students.duplicates.index');
        Route::post('/students/duplicates/preview', [AdministratorStudentDuplicateController::class, 'preview'])->name('students.duplicates.preview');
        Route::post('/students/duplicates/merge', [AdministratorStudentDuplicateController::class, 'merge'])->name('students.duplicates.merge');
        Route::get('/students/field-values', [AdministratorStudentManagementController::class, 'fieldValues'])->name('students.field-values');
        Route::get('/students/education-school-options', [AdministratorStudentManagementController::class, 'educationSchoolOptions'])->name('students.education-school-options');
        Route::patch('/students/{student}/quick-update', [AdministratorStudentManagementController::class, 'quickUpdate'])->name('students.quick-update')->withTrashed();
        Route::post('/students/{student}/grade-release-clearance', [AdministratorGradeReleaseController::class, 'clearance'])->name('students.grade-release-clearance');
        Route::post('/students/{student}/grade-releases', [AdministratorGradeReleaseController::class, 'publish'])->name('students.grade-releases.publish');
        Route::post('/students/{student}/grade-releases/unpublish', [AdministratorGradeReleaseController::class, 'unpublish'])->name('students.grade-releases.unpublish');
        Route::post('/students/{student}/grade-releases/retry-notifications', [AdministratorGradeReleaseController::class, 'retryNotifications'])->middleware('throttle:12,1')->name('students.grade-releases.retry-notifications');
        Route::get('/students/{student}', [AdministratorStudentManagementController::class, 'show'])->name('students.show')->withTrashed();
        Route::get('/students/{student}/current-enrollment', [AdministratorStudentManagementController::class, 'currentEnrollment'])->name('students.current-enrollment')->withTrashed();
        Route::get('/students/{student}/tuition/soa', [AdministratorStudentManagementController::class, 'printSoa'])->name('students.tuition.soa');
        Route::get('/students/{student}/documents', [AdministratorStudentDocumentController::class, 'index'])->name('students.documents.index');
        Route::get('/students/{student}/documents/dossier', [AdministratorStudentDocumentController::class, 'dossierJson'])->name('students.documents.dossier');
        Route::get('/students/{student}/documents/export-zip', [AdministratorStudentDocumentController::class, 'exportZip'])->name('students.documents.export-zip');
        Route::get('/students/{student}/documents/fixed/{documentType}', [AdministratorStudentDocumentController::class, 'showFixed'])->name('students.documents.fixed.show');
        Route::post('/students/{student}/documents/fixed', [AdministratorStudentDocumentController::class, 'updateFixed'])->name('students.documents.fixed.update');
        Route::post('/students/{student}/documents/fixed/{documentType}/review', [AdministratorStudentDocumentController::class, 'reviewFixed'])->name('students.documents.fixed.review');
        Route::delete('/students/{student}/documents/fixed/{documentType?}', [AdministratorStudentDocumentController::class, 'destroyFixed'])->name('students.documents.fixed.destroy');
        Route::get('/students/{student}/documents/dynamic/{resource}', [AdministratorStudentDocumentController::class, 'showDynamic'])->name('students.documents.dynamic.show');
        Route::post('/students/{student}/documents/dynamic', [AdministratorStudentDocumentController::class, 'storeDynamic'])->name('students.documents.dynamic.store');
        Route::delete('/students/{student}/documents/dynamic/{resource}', [AdministratorStudentDocumentController::class, 'destroyDynamic'])->name('students.documents.dynamic.destroy');
        Route::get('/students/{student}/edit', [AdministratorStudentManagementController::class, 'edit'])->name('students.edit')->withTrashed();
        Route::put('/students/{student}', [AdministratorStudentManagementController::class, 'update'])->name('students.update')->withTrashed();
        Route::post('/students/{student}/subjects', [AdministratorStudentManagementController::class, 'addSubject'])->name('students.subjects.add')->withTrashed();
        Route::patch('/students/{student}/subjects/{subject}', [AdministratorStudentManagementController::class, 'updateSubjectGrade'])->name('students.subjects.update-grade')->withTrashed();
        Route::delete('/students/{student}/subjects/{subjectEnrollment}', [AdministratorStudentManagementController::class, 'removeSubject'])->name('students.subjects.remove')->withTrashed();

        // Student Actions
        Route::post('/students/{student}/link-account', [AdministratorStudentManagementController::class, 'linkAccount'])->name('students.link-account');
        Route::post('/students/{student}/portal-account', [AdministratorStudentManagementController::class, 'managePortalAccount'])->name('students.portal-account');
        Route::patch('/students/{student}/update-id', [AdministratorStudentManagementController::class, 'updateStudentId'])->name('students.update-id');
        Route::post('/students/{student}/undo-id-change', [AdministratorStudentManagementController::class, 'undoStudentIdChange'])->name('students.undo-id-change');
        Route::patch('/students/{student}/change-course', [AdministratorStudentManagementController::class, 'changeCourse'])->name('students.change-course');
        Route::get('/students/courses/{course}/subjects', [AdministratorStudentManagementController::class, 'getCourseSubjects'])->name('students.courses.subjects');
        Route::post('/students/{student}/retry-enrollment', [AdministratorStudentManagementController::class, 'retryClassEnrollment'])->name('students.retry-enrollment');
        Route::patch('/students/{student}/update-tuition', [AdministratorStudentManagementController::class, 'updateTuition'])->name('students.update-tuition');
        Route::get('/students/{student}/signature', [AdministratorStudentManagementController::class, 'showSignature'])->name('students.signature.show')->withTrashed();
        Route::post('/students/{student}/signature', [AdministratorStudentManagementController::class, 'updateSignature'])->name('students.signature.update');
        Route::delete('/students/{student}/signature', [AdministratorStudentManagementController::class, 'destroySignature'])->name('students.signature.destroy');
        Route::post('/students/{student}/manage-clearance', [AdministratorStudentManagementController::class, 'manageClearance'])->name('students.manage-clearance');
        Route::patch('/students/{student}/update-status', [AdministratorStudentManagementController::class, 'updateStatus'])->name('students.update-status');
        Route::post('/students/{student}/restore', [AdministratorStudentManagementController::class, 'restore'])->name('students.restore');
        Route::delete('/students/{student}', [AdministratorStudentManagementController::class, 'destroy'])->name('students.destroy')->withTrashed();
        Route::delete('/students/{student}/force', [AdministratorStudentManagementController::class, 'forceDestroy'])->name('students.force-destroy');

        // Classes Management
        Route::get('/classes', [AdministratorClassManagementController::class, 'index'])->name('classes.index');
        Route::get('/classes/create', [AdministratorClassManagementController::class, 'create'])->name('classes.create');
        Route::post('/classes', [AdministratorClassManagementController::class, 'store'])->name('classes.store');

        // Static routes — must come before /classes/{class} to avoid route parameter conflicts
        Route::post('/classes/bulk-action', [AdministratorClassWorkspaceController::class, 'bulkClassAction'])->name('classes.bulk-action');
        Route::post('/classes/preflight', [AdministratorClassWorkspaceController::class, 'preflight'])->name('classes.workspace.preflight');
        Route::post('/classes/batch-blueprint', [AdministratorClassWorkspaceController::class, 'batchBlueprint'])->name('classes.workspace.batch-blueprint');
        Route::get('/classes/compare', [AdministratorClassManagementController::class, 'compare'])->name('classes.compare');
        Route::get('/classes/options/subjects', [AdministratorClassManagementController::class, 'subjectOptions'])->name('classes.options.subjects');
        Route::get('/classes/options/shs-strands', [AdministratorClassManagementController::class, 'shsStrandOptions'])->name('classes.options.shs-strands');
        Route::get('/classes/options/shs-subjects', [AdministratorClassManagementController::class, 'shsSubjectOptions'])->name('classes.options.shs-subjects');

        // Parameterized routes
        Route::get('/classes/{class}/edit', [AdministratorClassManagementController::class, 'edit'])->name('classes.edit')->withTrashed();
        Route::patch('/classes/{class}', [AdministratorClassManagementController::class, 'update'])->name('classes.update');
        Route::patch('/classes/{class}/schedule', [AdministratorClassManagementController::class, 'updateSchedule'])->name('classes.schedule.update');
        Route::delete('/classes/{class}', [AdministratorClassManagementController::class, 'destroy'])->name('classes.destroy');
        Route::post('/classes/{class}/copy', [AdministratorClassManagementController::class, 'copy'])->name('classes.copy');
        Route::post('/classes/{class}/restore', [AdministratorClassManagementController::class, 'restore'])->name('classes.restore');
        Route::delete('/classes/{class}/force', [AdministratorClassManagementController::class, 'forceDestroy'])->name('classes.force-destroy');

        // Class workspace (inline roster ledger, scheduling studio, parallel sections & waitlist promotion)
        Route::get('/classes/{class}/workspace', [AdministratorClassWorkspaceController::class, 'show'])->name('classes.workspace.show');
        Route::get('/classes/{class}/students/search', [AdministratorClassWorkspaceController::class, 'searchStudents'])->name('classes.workspace.students.search');
        Route::post('/classes/{class}/enrollments', [AdministratorClassWorkspaceController::class, 'enroll'])->name('classes.workspace.enrollments.store');
        Route::post('/classes/{class}/enrollments/bulk-move', [AdministratorClassWorkspaceController::class, 'bulkMove'])->name('classes.workspace.enrollments.bulk-move');
        Route::patch('/classes/{class}/enrollments/{enrollment}', [AdministratorClassWorkspaceController::class, 'updateEnrollment'])->name('classes.workspace.enrollments.update');
        Route::delete('/classes/{class}/enrollments/{enrollment}', [AdministratorClassWorkspaceController::class, 'dropEnrollment'])->name('classes.workspace.enrollments.destroy');
        Route::post('/classes/{class}/enrollments/{enrollmentId}/restore', [AdministratorClassWorkspaceController::class, 'restoreEnrollment'])->name('classes.workspace.enrollments.restore');
        Route::post('/classes/{class}/schedule/impact', [AdministratorClassWorkspaceController::class, 'previewScheduleImpact'])->name('classes.workspace.schedule.impact');
        Route::patch('/classes/{class}/schedule/workspace', [AdministratorClassWorkspaceController::class, 'updateScheduleWorkspace'])->name('classes.workspace.schedule.update');
        Route::get('/classes/{class}/parallel-sections', [AdministratorClassWorkspaceController::class, 'parallelSections'])->name('classes.workspace.parallel-sections');
        Route::post('/classes/{class}/waitlist/promote', [AdministratorClassWorkspaceController::class, 'promoteWaitlist'])->name('classes.workspace.waitlist.promote');
        Route::post('/classes/{class}/grades/verify', [AdministratorClassWorkspaceController::class, 'verifyGrades'])->name('classes.workspace.grades.verify');
        Route::post('/classes/{class}/schedule-notices/send', [AdministratorClassWorkspaceController::class, 'sendScheduleNotices'])->name('classes.workspace.schedule-notices.send');
        Route::patch('/classes/{class}/quick-settings', [AdministratorClassWorkspaceController::class, 'quickSettings'])->name('classes.workspace.quick-settings')->withTrashed();

        Route::get('/classes/{class}', [AdministratorClassManagementController::class, 'show'])->name('classes.show')->withTrashed();
        Route::get('/classes/{class}/export-student-list', [AdministratorClassManagementController::class, 'exportStudentList'])->name('classes.export-student-list');
        Route::post('/classes/{class}/move-student', [AdministratorClassManagementController::class, 'moveStudent'])->name('classes.move-student');

        // Curriculum & Program Management
        Route::get('/curriculum', [AdministratorCurriculumManagementController::class, 'index'])->name('curriculum.index');
        Route::get('/curriculum/programs', [AdministratorCurriculumManagementController::class, 'programs'])->name('curriculum.programs.index');
        Route::post('/curriculum/programs', [AdministratorCurriculumManagementController::class, 'storeProgram'])->name('curriculum.programs.store');
        Route::get('/curriculum/programs/deletion-impact', [AdministratorCurriculumManagementController::class, 'programDeletionImpact'])->name('curriculum.programs.deletion-impact');
        Route::delete('/curriculum/programs', [AdministratorCurriculumManagementController::class, 'destroyPrograms'])->name('curriculum.programs.destroy-many');
        Route::get('/curriculum/programs/{course}', [AdministratorCurriculumManagementController::class, 'showProgram'])->name('curriculum.programs.show');
        Route::put('/curriculum/programs/{course}', [AdministratorCurriculumManagementController::class, 'updateProgram'])->name('curriculum.programs.update');
        Route::put('/curriculum/programs/{course}/toggle-status', [AdministratorCurriculumManagementController::class, 'toggleProgramStatus'])->name('curriculum.programs.toggle-status');
        Route::delete('/curriculum/programs/{course}', [AdministratorCurriculumManagementController::class, 'destroyProgram'])->name('curriculum.programs.destroy');
        // Industry / authority course codes (per-school regulatory lists, populated by import)
        Route::get('/curriculum/code-authorities', [AdministratorIndustryCodeController::class, 'authorities'])->name('curriculum.code-authorities.index');
        Route::post('/curriculum/code-authorities', [AdministratorIndustryCodeController::class, 'storeAuthority'])->name('curriculum.code-authorities.store');
        Route::put('/curriculum/code-authorities/{codeAuthority}', [AdministratorIndustryCodeController::class, 'updateAuthority'])->name('curriculum.code-authorities.update');
        Route::get('/curriculum/authority-codes/search', [AdministratorIndustryCodeController::class, 'searchCodes'])->name('curriculum.authority-codes.search');
        Route::post('/curriculum/authority-codes', [AdministratorIndustryCodeController::class, 'storeCode'])->name('curriculum.authority-codes.store');
        Route::put('/curriculum/authority-codes/{industryCourseCode}', [AdministratorIndustryCodeController::class, 'updateCode'])->name('curriculum.authority-codes.update');
        Route::get('/curriculum/code-authorities/{codeAuthority}/template', [AdministratorIndustryCodeController::class, 'downloadTemplate'])->name('curriculum.code-authorities.template');
        Route::post('/curriculum/code-authority-imports', [AdministratorIndustryCodeController::class, 'storeImport'])->middleware('throttle:10,1')->name('curriculum.code-authority-imports.store');
        Route::post('/curriculum/code-authority-imports/{codeAuthorityImport}/confirm', [AdministratorIndustryCodeController::class, 'confirmImport'])->middleware('throttle:20,1')->name('curriculum.code-authority-imports.confirm');

        Route::post('/curriculum/programs/{course}/subjects', [AdministratorCurriculumManagementController::class, 'storeSubject'])->name('curriculum.programs.subjects.store');
        Route::put('/curriculum/programs/{course}/subjects/{subject}', [AdministratorCurriculumManagementController::class, 'updateSubject'])->name('curriculum.programs.subjects.update');
        Route::delete('/curriculum/programs/{course}/subjects/{subject}', [AdministratorCurriculumManagementController::class, 'destroySubject'])->name('curriculum.programs.subjects.destroy');

        // Scheduling Analytics (Schedule Studio) & Reinvented Schedule Board
        Route::get('/schedule', function (Illuminate\Http\Request $request) {
            return redirect()->route('administrators.scheduling-analytics.index', $request->query());
        })->name('schedule.redirect');
        Route::get('/schedule-board', [AdministratorSchedulingAnalyticsController::class, 'board'])->name('schedule-board.index');
        Route::get('/schedule-xray', [AdministratorSchedulingAnalyticsController::class, 'xray'])->name('schedule-xray.index');
        Route::get('/schedule-floorboard', [AdministratorSchedulingAnalyticsController::class, 'floorboard'])->name('schedule-floorboard.index');
        Route::get('/schedule-triage', [AdministratorSchedulingAnalyticsController::class, 'triage'])->name('schedule-triage.index');
        Route::get('/schedule-canvas', [AdministratorSchedulingAnalyticsController::class, 'canvas'])->name('schedule-canvas.index');
        Route::get('/scheduling-analytics', [AdministratorSchedulingAnalyticsController::class, 'index'])->name('scheduling-analytics.index');
        Route::get('/scheduling-analytics/courses/{course}/pdf', AdministratorCourseSchedulePdfController::class)->name('scheduling-analytics.courses.pdf');
        Route::get('/scheduling-analytics/students/search', [AdministratorSchedulingAnalyticsController::class, 'searchStudents'])->name('scheduling-analytics.students.search');
        Route::get('/scheduling-analytics/students/{studentId}/schedule', [AdministratorSchedulingAnalyticsController::class, 'getStudentSchedule'])->name('scheduling-analytics.students.schedule');
        Route::get('/scheduling-analytics/schedules/{schedule}/suggestions', [AdministratorSchedulingAnalyticsController::class, 'suggestResolutions'])->name('scheduling-analytics.schedules.suggestions');
        Route::post('/scheduling-analytics/schedules/batch-update', [AdministratorSchedulingAnalyticsController::class, 'batchUpdateSchedules'])->name('scheduling-analytics.schedules.batch-update');
        Route::patch('/scheduling-analytics/schedules/{schedule}', [AdministratorSchedulingAnalyticsController::class, 'updateSchedule'])->name('scheduling-analytics.schedules.update');
        Route::delete('/scheduling-analytics/schedules/{schedule}', [AdministratorSchedulingAnalyticsController::class, 'destroySchedule'])->name('scheduling-analytics.schedules.destroy');
        Route::post('/scheduling-analytics/classes', [AdministratorSchedulingAnalyticsController::class, 'storeClass'])->name('scheduling-analytics.classes.store');
        Route::post('/scheduling-analytics/classes/{class}/schedules', [AdministratorSchedulingAnalyticsController::class, 'storeClassSchedules'])->whereNumber('class')->name('scheduling-analytics.classes.schedules.store');
        Route::post('/scheduling-analytics/generate-offerings', [AdministratorSchedulingAnalyticsController::class, 'generateOfferings'])->name('scheduling-analytics.offerings.generate');
        Route::post('/scheduling-analytics/publish', [AdministratorSchedulingAnalyticsController::class, 'publishTerm'])->name('scheduling-analytics.publish');
        Route::patch('/scheduling-analytics/policy', [AdministratorSchedulingAnalyticsController::class, 'updateSchedulingPolicy'])->name('scheduling-analytics.policy.update');

        // Faculty Management
        Route::get('/faculties', [AdministratorFacultyManagementController::class, 'index'])->name('faculties.index');
        Route::get('/faculties/create', [AdministratorFacultyManagementController::class, 'create'])->name('faculties.create');
        Route::get('/faculties/imports/template', [AdministratorFacultyImportController::class, 'downloadTemplate'])->name('faculties.imports.template');
        Route::post('/faculties/imports', [AdministratorFacultyImportController::class, 'store'])->middleware('throttle:10,1')->name('faculties.imports.store');
        Route::post('/faculties/imports/{facultyBulkImport}/confirm', [AdministratorFacultyImportController::class, 'confirm'])->middleware('throttle:20,1')->name('faculties.imports.confirm');
        Route::post('/faculties', [AdministratorFacultyManagementController::class, 'store'])->name('faculties.store');
        Route::patch('/faculties/bulk/status', [AdministratorFacultyManagementController::class, 'bulkUpdateStatus'])->name('faculties.bulk.status');
        Route::post('/faculties/bulk/portal-accounts', [AdministratorFacultyManagementController::class, 'bulkProvisionPortalAccounts'])->name('faculties.bulk.portal-accounts');
        Route::get('/faculties/{faculty}', [AdministratorFacultyManagementController::class, 'show'])->name('faculties.show');
        Route::get('/faculties/{faculty}/edit', [AdministratorFacultyManagementController::class, 'edit'])->name('faculties.edit');
        Route::put('/faculties/{faculty}', [AdministratorFacultyManagementController::class, 'update'])->name('faculties.update');
        Route::delete('/faculties/{faculty}', [AdministratorFacultyManagementController::class, 'destroy'])->name('faculties.destroy');
        Route::post('/faculties/{faculty}/assign-classes', [AdministratorFacultyManagementController::class, 'assignClasses'])->name('faculties.assign-classes');
        Route::post('/faculties/{faculty}/portal-account', [AdministratorFacultyManagementController::class, 'managePortalAccount'])->name('faculties.portal-account');
        Route::post('/faculties/{faculty}/notice', [AdministratorFacultyManagementController::class, 'sendNotice'])->name('faculties.notice');
        Route::post('/faculties/{faculty}/deadlines', [AdministratorFacultyManagementController::class, 'storeDeadline'])->name('faculties.deadlines.store');
        Route::delete('/faculties/{faculty}/classes/{class}', [AdministratorFacultyManagementController::class, 'unassignClass'])->name('faculties.classes.unassign');
        Route::put('/faculties/{faculty}/faculty-id-number', [AdministratorFacultyManagementController::class, 'updateFacultyIdNumber'])->name('faculties.update-id-number');

        // Departments Management
        Route::get('/departments', [App\Http\Controllers\AdministratorDepartmentManagementController::class, 'index'])->name('departments.index');
        Route::get('/departments/create', [App\Http\Controllers\AdministratorDepartmentManagementController::class, 'create'])->name('departments.create');
        Route::post('/departments', [App\Http\Controllers\AdministratorDepartmentManagementController::class, 'store'])->name('departments.store');
        Route::get('/departments/{department}/edit', [App\Http\Controllers\AdministratorDepartmentManagementController::class, 'edit'])->name('departments.edit');
        Route::put('/departments/{department}', [App\Http\Controllers\AdministratorDepartmentManagementController::class, 'update'])->name('departments.update');
        Route::delete('/departments/{department}', [App\Http\Controllers\AdministratorDepartmentManagementController::class, 'destroy'])->name('departments.destroy');

        // Rooms Management
        Route::get('/rooms', [App\Http\Controllers\AdministratorRoomManagementController::class, 'index'])->name('rooms.index');
        Route::get('/rooms/create', [App\Http\Controllers\AdministratorRoomManagementController::class, 'create'])->name('rooms.create');
        Route::post('/rooms', [App\Http\Controllers\AdministratorRoomManagementController::class, 'store'])->name('rooms.store');
        Route::get('/rooms/{room}/edit', [App\Http\Controllers\AdministratorRoomManagementController::class, 'edit'])->whereNumber('room')->name('rooms.edit');
        Route::put('/rooms/{room}', [App\Http\Controllers\AdministratorRoomManagementController::class, 'update'])->whereNumber('room')->name('rooms.update');
        Route::patch('/rooms/{room}/toggle-status', [App\Http\Controllers\AdministratorRoomManagementController::class, 'toggleStatus'])->whereNumber('room')->name('rooms.toggle-status');
        Route::delete('/rooms/{room}', [App\Http\Controllers\AdministratorRoomManagementController::class, 'destroy'])->whereNumber('room')->name('rooms.destroy');

        // Audit Logs
        Route::get('/audit-logs', [AdministratorAuditLogController::class, 'index'])->name('audit-logs.index');
        Route::get('/audit-logs/export', [AdministratorAuditLogController::class, 'export'])->name('audit-logs.export');

        // User Management
        Route::get('/users', [AdministratorUserManagementController::class, 'index'])->name('users.index');
        Route::get('/users/create', [AdministratorUserManagementController::class, 'create'])->name('users.create');
        Route::post('/users', [AdministratorUserManagementController::class, 'store'])->name('users.store');
        Route::get('/users/{user}', [AdministratorUserManagementController::class, 'show'])->whereNumber('user')->name('users.show');
        Route::put('/users/{user}/access', [App\Http\Controllers\AdministratorUserAccessController::class, 'update'])->name('users.access.update');
        Route::delete('/users/{user}/sessions', [App\Http\Controllers\AdministratorUserAccessController::class, 'destroySessions'])->name('users.sessions.destroy');
        Route::delete('/users/{user}/tokens/{token}', [App\Http\Controllers\AdministratorUserAccessController::class, 'destroyToken'])->whereNumber('token')->name('users.tokens.destroy');
        Route::get('/users/{user}/oauth-connections', [App\Http\Controllers\AdministratorUserAccessController::class, 'oauthConnections'])->name('users.oauth-connections.index');
        Route::delete('/users/{user}/oauth-connections/{tokenId}', [App\Http\Controllers\AdministratorUserAccessController::class, 'revokeOAuthConnection'])->name('users.oauth-connections.destroy');
        Route::get('/users/{user}/edit', [AdministratorUserManagementController::class, 'edit'])->name('users.edit');
        Route::put('/users/{user}', [AdministratorUserManagementController::class, 'update'])->name('users.update');
        Route::delete('/users/{user}', [AdministratorUserManagementController::class, 'destroy'])->name('users.destroy');
        Route::post('/users/{user}/impersonate', [AdministratorUserManagementController::class, 'impersonate'])->name('users.impersonate');
        Route::post('/users/{user}/reset-password', [AdministratorUserManagementController::class, 'resetPassword'])->name('users.reset-password');
        Route::put('/users/{user}/verify-email', [AdministratorUserManagementController::class, 'verifyEmail'])->name('users.verify-email');

        // Roles & Permissions Management
        Route::get('/roles', [AdministratorRolesController::class, 'index'])->name('roles.index');
        Route::get('/roles/{role}/edit', [AdministratorRolesController::class, 'edit'])->name('roles.edit');
        Route::post('/roles', [AdministratorRolesController::class, 'store'])->name('roles.store');
        Route::put('/roles/{role}', [AdministratorRolesController::class, 'update'])->name('roles.update');
        Route::delete('/roles/{role}', [AdministratorRolesController::class, 'destroy'])->name('roles.destroy');
        Route::post('/roles/assign', [AdministratorRolesController::class, 'assignRole'])->name('roles.assign');
        Route::post('/permissions', [AdministratorRolesController::class, 'createPermission'])->name('permissions.store');
        Route::delete('/permissions/{permission}', [AdministratorRolesController::class, 'destroyPermission'])->name('permissions.destroy');

        // Feature Toggles Management
        Route::get('/feature-toggles/users', [App\Http\Controllers\AdministratorFeatureToggleController::class, 'searchUsers'])->name('feature-toggles.users');
        Route::post('/feature-toggles/groups', [App\Http\Controllers\AdministratorFeatureToggleController::class, 'saveGroup'])->name('feature-toggles.groups.store');
        Route::put('/feature-toggles/{featureKey}/policy', [App\Http\Controllers\AdministratorFeatureToggleController::class, 'update'])->name('feature-toggles.policy.update');
        Route::get('/feature-toggles/{featureKey}/details', [App\Http\Controllers\AdministratorFeatureToggleController::class, 'details'])->name('feature-toggles.details');
        Route::post('/feature-toggles/{featureKey}/impact', [App\Http\Controllers\AdministratorFeatureToggleController::class, 'impact'])->middleware('throttle:20,1')->name('feature-toggles.impact');
        Route::post('/feature-toggles/{featureKey}/assignments', [App\Http\Controllers\AdministratorFeatureToggleController::class, 'assign'])->name('feature-toggles.assignments.store');
        Route::delete('/feature-toggles/{featureKey}/assignments/{assignment}', [App\Http\Controllers\AdministratorFeatureToggleController::class, 'removeAssignment'])->whereNumber('assignment')->name('feature-toggles.assignments.destroy');
        Route::get('/feature-toggles/{featureKey}/preview', [App\Http\Controllers\AdministratorFeatureToggleController::class, 'preview'])->name('feature-toggles.preview');
        Route::get('/feature-toggles', [App\Http\Controllers\AdministratorFeatureToggleController::class, 'index'])->name('feature-toggles.index');
        Route::post('/feature-toggles/{featureKey}/toggle', [App\Http\Controllers\AdministratorFeatureToggleController::class, 'toggle'])->name('feature-toggles.toggle');
        Route::post('/feature-toggles/{featureKey}/activate-for-user', [App\Http\Controllers\AdministratorFeatureToggleController::class, 'activateForUser'])->name('feature-toggles.activate-for-user');
        Route::post('/feature-toggles/{featureKey}/deactivate-for-user', [App\Http\Controllers\AdministratorFeatureToggleController::class, 'deactivateForUser'])->name('feature-toggles.deactivate-for-user');
        Route::post('/feature-toggles/{featureKey}/purge-overrides', [App\Http\Controllers\AdministratorFeatureToggleController::class, 'purgeOverrides'])->name('feature-toggles.purge-overrides');
        Route::get('/feature-toggles/{featureKey}/overridden-users', [App\Http\Controllers\AdministratorFeatureToggleController::class, 'overriddenUsers'])->name('feature-toggles.overridden-users');

        // System Management
        Route::get('/system-management', [App\Http\Controllers\AdministratorSystemManagementController::class, 'index'])->name('system-management.index');
        Route::get('/module-marketplace', [AdministratorModuleMarketplaceController::class, 'index'])->name('module-marketplace.index');
        if (class_exists(App\Http\Controllers\AdministratorEnterpriseLicenseController::class)) {
            Route::post('/enterprise/schools/{school}/license', [App\Http\Controllers\AdministratorEnterpriseLicenseController::class, 'store'])
                ->middleware('throttle:10,1')->name('enterprise.licenses.store');
        }
        if (class_exists(App\Http\Controllers\AdministratorSchoolCapabilityController::class)) {
            Route::put('/enterprise/schools/{school}/capabilities/{capability}', [App\Http\Controllers\AdministratorSchoolCapabilityController::class, 'update'])
                ->name('enterprise.capabilities.update');
        }
        Route::post('/module-marketplace/acknowledge-restart', [AdministratorModuleMarketplaceController::class, 'acknowledgeRestart'])
            ->name('module-marketplace.acknowledge-restart');
        Route::post('/module-marketplace/trigger-deploy', [AdministratorModuleMarketplaceController::class, 'triggerDeploy'])
            ->middleware('throttle:2,1')
            ->name('module-marketplace.trigger-deploy');
        Route::post('/module-marketplace/{module}/enable', [AdministratorModuleMarketplaceController::class, 'enable'])
            ->where('module', '[A-Za-z][A-Za-z0-9_-]*')
            ->name('module-marketplace.enable');
        Route::post('/module-marketplace/{module}/disable', [AdministratorModuleMarketplaceController::class, 'disable'])
            ->where('module', '[A-Za-z][A-Za-z0-9_-]*')
            ->name('module-marketplace.disable');
        Route::post('/module-marketplace/{module}/install', [AdministratorModuleMarketplaceController::class, 'install'])
            ->where('module', '[A-Za-z][A-Za-z0-9_-]*')
            ->middleware('throttle:5,1')
            ->name('module-marketplace.install');
        Route::post('/module-marketplace/{module}/update', [AdministratorModuleMarketplaceController::class, 'update'])
            ->where('module', '[A-Za-z][A-Za-z0-9_-]*')
            ->middleware('throttle:5,1')
            ->name('module-marketplace.update');
        Route::post('/module-marketplace/{module}/rollback', [AdministratorModuleMarketplaceController::class, 'rollback'])
            ->where('module', '[A-Za-z][A-Za-z0-9_-]*')
            ->middleware('throttle:5,1')
            ->name('module-marketplace.rollback');
        Route::delete('/module-marketplace/{module}/uninstall', [AdministratorModuleMarketplaceController::class, 'uninstall'])
            ->where('module', '[A-Za-z][A-Za-z0-9_-]*')
            ->middleware('throttle:5,1')
            ->name('module-marketplace.uninstall');
        Route::get('/system-management/school', [App\Http\Controllers\AdministratorSystemManagementController::class, 'school'])->name('system-management.school.index');
        Route::get('/system-management/enrollment-pipeline', [App\Http\Controllers\AdministratorSystemManagementController::class, 'enrollmentPipeline'])->name('system-management.enrollment-pipeline.index');
        Route::get('/system-management/seo', [App\Http\Controllers\AdministratorSystemManagementController::class, 'seo'])->name('system-management.seo.index');
        Route::get('/system-management/analytics', [App\Http\Controllers\AdministratorSystemManagementController::class, 'analytics'])->name('system-management.analytics.index');
        Route::get('/system-management/brand', [App\Http\Controllers\AdministratorSystemManagementController::class, 'brand'])->name('system-management.brand.index');
        Route::get('/system-management/brand/appearance', [App\Http\Controllers\AdministratorSystemManagementController::class, 'brand'])->name('system-management.brand.appearance.index');
        Route::get('/system-management/socialite', [App\Http\Controllers\AdministratorSystemManagementController::class, 'socialite'])->name('system-management.socialite.index');
        Route::get('/system-management/integrations', [App\Http\Controllers\AdministratorSystemManagementController::class, 'integrations'])->name('system-management.integrations.index');
        Route::get('/system-management/mail', [App\Http\Controllers\AdministratorSystemManagementController::class, 'mail'])->name('system-management.mail.index');
        Route::get('/system-management/email-templates', [App\Http\Controllers\AdministratorSystemManagementController::class, 'emailTemplates'])->name('system-management.email-templates.index');
        Route::get('/system-management/email-templates/{policy}/edit', [App\Http\Controllers\AdministratorSystemManagementController::class, 'editEmailTemplate'])->whereNumber('policy')->name('system-management.email-templates.edit');
        Route::post('/system-management/email-templates/{policy}/preview', [App\Http\Controllers\AdministratorSystemManagementController::class, 'previewEmailTemplate'])->whereNumber('policy')->name('system-management.email-templates.preview');
        Route::get('/system-management/newsletter', [App\Http\Controllers\AdministratorSystemManagementController::class, 'newsletter'])->name('system-management.newsletter.index');
        Route::get('/system-management/api', [App\Http\Controllers\AdministratorSystemManagementController::class, 'api'])->name('system-management.api.index');
        Route::get('/system-management/ai', [App\Http\Controllers\AdministratorSystemManagementController::class, 'ai'])->name('system-management.ai.index');
        Route::get('/system-management/pulse', [App\Http\Controllers\AdministratorSystemManagementController::class, 'pulse'])->name('system-management.pulse.index');
        Route::get('/system-management/observability', [App\Http\Controllers\AdministratorSystemManagementController::class, 'observability'])->name('system-management.observability.index');
        Route::get('/system-management/log-retention', [App\Http\Controllers\AdministratorSystemManagementController::class, 'logRetention'])->name('system-management.log-retention.index');
        Route::put('/system-management/log-retention', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateLogRetention'])->name('system-management.log-retention.update');
        Route::post('/system-management/log-retention/clean', [App\Http\Controllers\AdministratorSystemManagementController::class, 'cleanSystemLogs'])->middleware('throttle:6,1')->name('system-management.log-retention.clean');
        Route::get('/system-management/identifiers', [App\Http\Controllers\AdministratorSystemManagementController::class, 'identifiers'])->name('system-management.identifiers.index');
        Route::get('/system-management/student-configuration', [App\Http\Controllers\AdministratorSystemManagementController::class, 'studentConfiguration'])->name('system-management.student-configuration.index');
        Route::put('/system-management/student-configuration', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateStudentConfiguration'])->name('system-management.student-configuration.update');
        Route::get('/system-management/legal-notices', [App\Http\Controllers\Administrators\LegalNoticeSettingsController::class, 'index'])->name('system-management.legal-notices.index');
        Route::put('/system-management/legal-notices', [App\Http\Controllers\Administrators\LegalNoticeSettingsController::class, 'update'])->name('system-management.legal-notices.update');
        Route::get('/system-management/faculty-fields', [App\Http\Controllers\AdministratorSystemManagementController::class, 'facultyFields'])->name('system-management.faculty-fields.index');
        Route::post('/system-management/school', [App\Http\Controllers\AdministratorSystemManagementController::class, 'storeSchool'])->name('system-management.school.store');
        Route::put('/system-management/school', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateSchool'])->name('system-management.school.update');
        Route::put('/system-management/school-details', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateSchoolDetails'])->name('system-management.school-details.update');
        Route::put('/system-management/school-level', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateSchoolLevel'])->name('system-management.school-level.update');
        Route::put('/system-management/schools/{school}/curriculum-capabilities', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateSchoolCurriculumCapabilities'])->name('system-management.schools.curriculum-capabilities.update');
        Route::put('/system-management/academic-calendar', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateAcademicCalendar'])->name('system-management.academic-calendar.update');
        Route::put('/system-management/schools/{school}', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateManagedSchool'])->name('system-management.schools.update');
        Route::patch('/system-management/schools/{school}/status', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateSchoolStatus'])->name('system-management.schools.status.update');
        Route::delete('/system-management/schools/{school}', [App\Http\Controllers\AdministratorSystemManagementController::class, 'destroySchool'])->name('system-management.schools.destroy');
        Route::delete('/system-management/schools/{school}/force', [App\Http\Controllers\AdministratorSystemManagementController::class, 'forceDestroySchool'])->name('system-management.schools.force-destroy');
        Route::put('/system-management/seo', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateSeo'])->name('system-management.seo.update');
        Route::put('/system-management/analytics', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateAnalytics'])->name('system-management.analytics.update');
        Route::put('/system-management/observability', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateObservability'])->name('system-management.observability.update');
        Route::put('/system-management/observability/tools', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateObservabilityTools'])->name('system-management.observability.tools.update');
        Route::delete('/system-management/observability/tools', [App\Http\Controllers\AdministratorSystemManagementController::class, 'resetObservabilityTools'])->name('system-management.observability.tools.reset');
        Route::post('/system-management/observability/tools/test', [App\Http\Controllers\AdministratorSystemManagementController::class, 'testObservabilityTool'])->middleware('throttle:10,1')->name('system-management.observability.tools.test');
        Route::post('/system-management/observability/tools/trail-recording', [App\Http\Controllers\AdministratorSystemManagementController::class, 'toggleTrailRecording'])->middleware('throttle:20,1')->name('system-management.observability.tools.trail-recording');
        Route::post('/system-management/observability/test', [App\Http\Controllers\AdministratorSystemManagementController::class, 'testObservability'])->name('system-management.observability.test');
        Route::put('/system-management/brand', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateBrand'])->name('system-management.brand.update');
        Route::put('/system-management/socialite', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateSocialite'])->name('system-management.socialite.update');
        Route::put('/system-management/integrations', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateIntegrations'])->name('system-management.integrations.update');
        Route::put('/system-management/newsletter', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateNewsletter'])->name('system-management.newsletter.update');
        Route::put('/system-management/api', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateApiManagement'])->name('system-management.api.update');
        Route::put('/system-management/ai', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateAi'])->name('system-management.ai.update');
        Route::post('/system-management/ai/fetch-models', [App\Http\Controllers\AdministratorSystemManagementController::class, 'fetchAiModels'])->name('system-management.ai.fetch-models');
        Route::post('/system-management/ai/test-connection', [App\Http\Controllers\AdministratorSystemManagementController::class, 'testAiConnection'])->name('system-management.ai.test-connection');
        Route::post('/system-management/ai/mcp-servers', [App\Http\Controllers\AdministratorSystemManagementController::class, 'storeMcpServer'])->name('system-management.ai.mcp-servers.store');
        Route::put('/system-management/ai/mcp-servers/{mcpServer}', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateMcpServer'])->name('system-management.ai.mcp-servers.update');
        Route::delete('/system-management/ai/mcp-servers/{mcpServer}', [App\Http\Controllers\AdministratorSystemManagementController::class, 'destroyMcpServer'])->name('system-management.ai.mcp-servers.destroy');
        Route::post('/system-management/ai/mcp-servers/{mcpServer}/discover', [App\Http\Controllers\AdministratorSystemManagementController::class, 'discoverMcpServerTools'])->middleware('throttle:10,1')->name('system-management.ai.mcp-servers.discover');
        Route::put('/system-management/enrollment-pipeline', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateEnrollmentPipeline'])->name('system-management.enrollment-pipeline.update');
        Route::put('/system-management/email-templates/{policy}', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateEmailTemplate'])->whereNumber('policy')->name('system-management.email-templates.update');
        Route::post('/system-management/enrollment-policies', [AdministratorEnrollmentPolicyController::class, 'store'])->name('system-management.enrollment-policies.store');
        Route::get('/system-management/enrollment-policies/compatibility', [AdministratorEnrollmentPolicyController::class, 'compatibility'])->name('system-management.enrollment-policies.compatibility');
        Route::get('/system-management/enrollment-policies/{policy}/inheritance', [AdministratorEnrollmentPolicyController::class, 'inheritance'])->whereNumber('policy')->name('system-management.enrollment-policies.inheritance');
        Route::post('/system-management/enrollment-policies/activate', [AdministratorEnrollmentPolicyController::class, 'activate'])->name('system-management.enrollment-policies.activate');
        Route::post('/system-management/enrollment-policies/deactivate', [AdministratorEnrollmentPolicyController::class, 'deactivate'])->name('system-management.enrollment-policies.deactivate');
        Route::post('/system-management/enrollment-policies/import', [AdministratorEnrollmentPolicyController::class, 'import'])->name('system-management.enrollment-policies.import');
        Route::post('/system-management/enrollment-policies/{policy}/clone', [AdministratorEnrollmentPolicyController::class, 'clonePolicy'])->whereNumber('policy')->name('system-management.enrollment-policies.clone');
        Route::put('/system-management/enrollment-policies/{policy}/draft', [AdministratorEnrollmentPolicyController::class, 'updateDraft'])->whereNumber('policy')->name('system-management.enrollment-policies.draft.update');
        Route::post('/system-management/enrollment-policies/{policy}/versions/{version}/simulate', [AdministratorEnrollmentPolicyController::class, 'simulate'])->whereNumber(['policy', 'version'])->name('system-management.enrollment-policies.versions.simulate');
        Route::post('/system-management/enrollment-policies/{policy}/versions/{version}/publish', [AdministratorEnrollmentPolicyController::class, 'publish'])->whereNumber(['policy', 'version'])->name('system-management.enrollment-policies.versions.publish');
        Route::post('/system-management/enrollment-policies/{policy}/versions/{version}/rollback', [AdministratorEnrollmentPolicyController::class, 'rollback'])->whereNumber(['policy', 'version'])->name('system-management.enrollment-policies.versions.rollback');
        Route::get('/system-management/enrollment-policies/{policy}/versions/{version}/export', [AdministratorEnrollmentPolicyController::class, 'export'])->whereNumber(['policy', 'version'])->name('system-management.enrollment-policies.versions.export');
        Route::post('/system-management/newsletter/test', [App\Http\Controllers\AdministratorSystemManagementController::class, 'testNewsletterConnection'])->name('system-management.newsletter.test');
        Route::get('/system-management/notifications', [App\Http\Controllers\AdministratorSystemManagementController::class, 'notifications'])->name('system-management.notifications.index');
        Route::put('/system-management/notifications', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateNotificationChannels'])->name('system-management.notifications.update');
        Route::post('/system-management/notifications/push/send', [App\Http\Controllers\AdministratorPushNotificationController::class, 'send'])
            ->middleware('throttle:20,1')
            ->name('system-management.notifications.push.send');
        Route::post('/system-management/notifications/push/templates', [App\Http\Controllers\AdministratorPushNotificationController::class, 'storeTemplate'])
            ->name('system-management.notifications.push.templates.store');
        Route::put('/system-management/notifications/push/templates/{template}', [App\Http\Controllers\AdministratorPushNotificationController::class, 'updateTemplate'])
            ->whereNumber('template')
            ->name('system-management.notifications.push.templates.update');
        Route::delete('/system-management/notifications/push/templates/{template}', [App\Http\Controllers\AdministratorPushNotificationController::class, 'destroyTemplate'])
            ->whereNumber('template')
            ->name('system-management.notifications.push.templates.destroy');
        Route::get('/system-management/finance-documents', [App\Http\Controllers\AdministratorSystemManagementController::class, 'financeDocuments'])->name('system-management.finance_documents.index');
        Route::put('/system-management/finance-documents', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateFinanceDocuments'])->name('system-management.finance_documents.update');
        Route::get('/system-management/document-templates', [App\Http\Controllers\AdministratorSystemManagementController::class, 'documentTemplates'])->name('system-management.document_templates.index');
        Route::put('/system-management/document-templates', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateDocumentTemplates'])->name('system-management.document_templates.update');
        Route::post('/system-management/document-templates/reset', [App\Http\Controllers\AdministratorSystemManagementController::class, 'resetDocumentTemplates'])->name('system-management.document_templates.reset');
        Route::get('/system-management/document-templates/preview', [App\Http\Controllers\AdministratorSystemManagementController::class, 'previewDocumentTemplate'])->name('system-management.document_templates.preview');
        Route::get('/system-management/tuition-payment-schedule', [App\Http\Controllers\AdministratorSystemManagementController::class, 'tuitionPaymentSchedule'])->name('system-management.tuition_payment_schedule.index');
        Route::put('/system-management/tuition-payment-schedule', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateTuitionPaymentSchedule'])->name('system-management.tuition_payment_schedule.update');
        Route::get('/system-management/grading', [App\Http\Controllers\AdministratorSystemManagementController::class, 'grading'])->name('system-management.grading.index');
        Route::put('/system-management/grading', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateGrading'])->name('system-management.grading.update');
        Route::put('/system-management/grade-release', [AdministratorGradeReleaseController::class, 'settings'])->name('system-management.grade-release.update');
        Route::put('/system-management/identifiers', [App\Http\Controllers\AdministratorSystemManagementController::class, 'updateIdentifiers'])->name('system-management.identifiers.update');
        Route::post('/system-management/faculty-fields', [AdministratorFacultyCustomFieldController::class, 'store'])->name('system-management.faculty-fields.store');
        Route::put('/system-management/faculty-fields/{facultyCustomFieldDefinition}', [AdministratorFacultyCustomFieldController::class, 'update'])->name('system-management.faculty-fields.update');
        Route::delete('/system-management/faculty-fields/{facultyCustomFieldDefinition}', [AdministratorFacultyCustomFieldController::class, 'destroy'])->name('system-management.faculty-fields.destroy');

        // Help Tickets
        Route::get('/help-tickets', [App\Http\Controllers\AdministratorHelpTicketController::class, 'index'])->name('help-tickets.index');
        Route::get('/help-tickets/{helpTicket}', [App\Http\Controllers\AdministratorHelpTicketController::class, 'show'])->name('help-tickets.show');
        Route::post('/help-tickets/{helpTicket}/reply', [App\Http\Controllers\AdministratorHelpTicketController::class, 'reply'])->name('help-tickets.reply');
        Route::put('/help-tickets/{helpTicket}', [App\Http\Controllers\AdministratorHelpTicketController::class, 'update'])->name('help-tickets.update');
        Route::delete('/help-tickets/{helpTicket}', [App\Http\Controllers\AdministratorHelpTicketController::class, 'destroy'])->name('help-tickets.destroy');

        // Notifications
        Route::get('/notifications/inbox', [App\Http\Controllers\NotificationController::class, 'inbox'])->name('notifications.inbox');
        Route::post('/notifications/{id}/read', [App\Http\Controllers\NotificationController::class, 'markAsRead'])->name('notifications.read');
        Route::post('/notifications/mark-all-read', [App\Http\Controllers\NotificationController::class, 'markAllAsRead'])->name('notifications.read-all');
        Route::delete('/notifications/{id}', [App\Http\Controllers\NotificationController::class, 'destroy'])->name('notifications.destroy');

        // Administrative AI Assistant & Document Workflows
        Route::prefix('ai')->name('ai.')->group(function () {
            Route::post('/curriculum-imports', [AdministratorCurriculumImportController::class, 'stage'])->name('curriculum-imports.stage');
            Route::get('/curriculum-imports/{import}', [AdministratorCurriculumImportController::class, 'show'])->name('curriculum-imports.show');
            Route::post('/curriculum-imports/{import}/approve', [AdministratorCurriculumImportController::class, 'approve'])->name('curriculum-imports.approve');
            Route::post('/curriculum-imports/{import}/apply', [AdministratorCurriculumImportController::class, 'apply'])->name('curriculum-imports.apply');
            Route::get('/', [App\Http\Controllers\AdministratorAiController::class, 'index'])
                ->name('index');
            Route::get('/conversations', [App\Http\Controllers\AdministratorAiController::class, 'conversations'])
                ->name('conversations.index');
            Route::get('/conversations/{conversation}', [App\Http\Controllers\AdministratorAiController::class, 'showConversation'])
                ->name('conversations.show');
            Route::patch('/conversations/{conversation}', [App\Http\Controllers\AdministratorAiController::class, 'updateConversation'])
                ->name('conversations.update');
            Route::delete('/conversations/{conversation}', [App\Http\Controllers\AdministratorAiController::class, 'destroyConversation'])
                ->name('conversations.destroy');
            Route::post('/chat', [App\Http\Controllers\AdministratorAiController::class, 'chat'])
                ->middleware('throttle:ai-chat')
                ->name('chat');
            Route::get('/download-document/{documentId}', [App\Http\Controllers\AdministratorAiController::class, 'downloadDocument'])
                ->name('download-document');
            Route::post('/export-document', [App\Http\Controllers\AdministratorAiController::class, 'exportDocument'])
                ->name('export-document');
            Route::get('/analytics-summary', [App\Http\Controllers\AdministratorAiController::class, 'analyticsSummary'])
                ->name('analytics-summary');
            Route::get('/agent-tools', [App\Http\Controllers\AdministratorAiController::class, 'agentTools'])
                ->name('agent-tools');
        });
    });
