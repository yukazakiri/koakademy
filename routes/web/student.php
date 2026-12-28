<?php

declare(strict_types=1);

use App\Http\Controllers\ApiKeyController;
use App\Http\Controllers\DigitalIdCardController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\StatementOfAccountIssuanceController;
use App\Http\Controllers\StudentAssessmentController;
use App\Http\Controllers\StudentDashboardController;
use App\Http\Controllers\StudentDocumentController;
use App\Http\Controllers\StudentGlobalSearchController;
use App\Http\Controllers\StudentGlobalSearchResultsController;
use App\Http\Controllers\StudentServicesController;
use App\Http\Controllers\StudentTuitionUpdateRequestController;
use App\Http\Controllers\UserSettingController;
use Illuminate\Support\Facades\Route;
use Modules\Announcement\Http\Controllers\PortalAnnouncementController;

/*
|--------------------------------------------------------------------------
| Student Portal Routes
|--------------------------------------------------------------------------
|
| Routes for authenticated students.
|
*/

Route::middleware(['auth', 'student.only', 'ensure.feature'])->prefix('student')->name('student.')->group(function (): void {
    Route::get('/dashboard', StudentDashboardController::class)->name('dashboard');

    // Global Search
    Route::get('/search', StudentGlobalSearchController::class)
        ->middleware('throttle:global-search')
        ->name('search');
    Route::get('/search/results', StudentGlobalSearchResultsController::class)
        ->middleware('throttle:global-search')
        ->name('search.results');

    // Settings (Semester/School Year Selector)
    Route::put('/settings/semester', [UserSettingController::class, 'updateSemester'])->name('settings.semester.update');
    Route::put('/settings/school-year', [UserSettingController::class, 'updateSchoolYear'])->name('settings.school-year.update');
    Route::put('/settings/active-school', [UserSettingController::class, 'updateActiveSchool'])->name('settings.active-school.update');

    // Profile
    Route::get('/profile', [ProfileController::class, 'index'])->name('profile');
    Route::put('/profile', [ProfileController::class, 'updateUser'])->name('profile.update');
    Route::post('/profile/email-change/reauth-code', [App\Http\Controllers\EmailChangeController::class, 'sendReauthCode'])->middleware('throttle:3,1')->name('profile.email-change.reauth-code');
    Route::delete('/profile/email-change', [App\Http\Controllers\EmailChangeController::class, 'cancelPending'])->name('profile.email-change.cancel');
    Route::put('/profile/student', [ProfileController::class, 'updateStudent'])->name('profile.student.update');
    Route::get('/profile/school-options', [ProfileController::class, 'studentSchoolOptions'])->name('profile.school-options');
    Route::get('/profile/password', [ProfileController::class, 'showChangePassword'])->name('profile.password');
    Route::put('/profile/password', [ProfileController::class, 'changePassword'])->name('profile.password.update');

    // Two Factor Authentication & Sessions
    Route::post('/profile/two-factor-authentication/enable', [ProfileController::class, 'enableTwoFactor'])->name('profile.two-factor.enable');
    Route::post('/profile/two-factor-authentication/confirm', [ProfileController::class, 'confirmTwoFactor'])->name('profile.two-factor.confirm');
    Route::delete('/profile/two-factor-authentication', [ProfileController::class, 'disableTwoFactor'])->name('profile.two-factor.disable');
    Route::post('/profile/two-factor-authentication/login-challenges', [ProfileController::class, 'toggleSecurityTwoFactor'])->name('profile.two-factor.login-challenges');
    Route::post('/profile/email-authentication', [ProfileController::class, 'toggleEmailAuthentication'])->name('profile.email-auth.toggle');
    Route::post('/profile/experimental-features', [ProfileController::class, 'toggleExperimentalFeatures'])->name('profile.experimental-features');
    Route::post('/profile/two-factor-authentication/recovery-codes', [ProfileController::class, 'regenerateRecoveryCodes'])->name('profile.two-factor.recovery-codes');
    Route::delete('/profile/other-browser-sessions', [ProfileController::class, 'logoutOtherBrowserSessions'])->name('profile.browser-sessions.logout');

    // Passkeys
    Route::post('/profile/passkeys/reauth/code', [App\Http\Controllers\PasskeyController::class, 'sendReauthCode'])
        ->middleware('throttle:passkey-reauth-email')
        ->name('passkeys.reauth.code');
    Route::post('/profile/passkeys/reauth', [App\Http\Controllers\PasskeyController::class, 'reauthenticate'])
        ->middleware('throttle:passkey-reauth')
        ->name('passkeys.reauth');
    Route::post('/profile/passkeys/options', [App\Http\Controllers\PasskeyController::class, 'generateRegistrationOptions'])
        ->middleware('passkey.reauth')
        ->name('passkeys.options');
    Route::post('/profile/passkeys', [App\Http\Controllers\PasskeyController::class, 'store'])
        ->middleware('passkey.reauth')
        ->name('passkeys.store');
    Route::delete('/profile/passkeys/{id}', [App\Http\Controllers\PasskeyController::class, 'destroy'])->name('passkeys.destroy');
    Route::get('/profile/passkeys', [App\Http\Controllers\PasskeyController::class, 'index'])->name('passkeys.index');

    // API Keys (Developer Mode)
    Route::get('/profile/api-keys', [ApiKeyController::class, 'index'])->name('api-keys.index');
    Route::post('/profile/api-keys', [ApiKeyController::class, 'store'])->name('api-keys.store');
    Route::delete('/profile/api-keys/{id}', [ApiKeyController::class, 'destroy'])->name('api-keys.destroy');
    Route::get('/profile/api-keys/developer-mode', [ApiKeyController::class, 'checkDeveloperMode'])->name('api-keys.developer-mode');
    Route::get('/profile/oauth-connections', [ApiKeyController::class, 'oauthConnections'])->name('oauth-connections.index');
    Route::delete('/profile/oauth-connections/{tokenId}', [ApiKeyController::class, 'revokeOAuthConnection'])->name('oauth-connections.destroy');

    // Help & Support
    Route::get('/help', [App\Http\Controllers\HelpTicketController::class, 'index'])->name('help.index');
    Route::post('/help', [App\Http\Controllers\HelpTicketController::class, 'store'])->name('help.store');
    Route::get('/help/{helpTicket}', [App\Http\Controllers\HelpTicketController::class, 'show'])->name('help.show');
    Route::post('/help/{helpTicket}/reply', [App\Http\Controllers\HelpTicketController::class, 'reply'])->name('help.reply');

    // Classes / Enrollment
    Route::get('/classes', App\Http\Controllers\StudentClassesController::class)->name('classes.index');
    Route::get('/classes/{class}', [App\Http\Controllers\StudentClassController::class, 'show'])->name('classes.show');
    Route::post('/classes/{class}/posts/{post}/submit', [App\Http\Controllers\StudentClassController::class, 'storeSubmission'])->name('classes.posts.submit');
    Route::post('/classes/{class}/posts/{post}/unsubmit', [App\Http\Controllers\StudentClassController::class, 'unsubmitSubmission'])->name('classes.posts.unsubmit');
    Route::post('/classes/{class}/posts/{post}/comments', [App\Http\Controllers\StudentClassController::class, 'storeComment'])->name('classes.posts.comments.store');
    Route::delete('/classes/{class}/posts/{post}/comments/{comment}', [App\Http\Controllers\StudentClassController::class, 'destroyComment'])->name('classes.posts.comments.destroy');
    Route::get('/schedule', App\Http\Controllers\StudentScheduleController::class)->name('schedule');
    Route::get('/tuition', [App\Http\Controllers\StudentTuitionController::class, 'index'])->name('tuition.index');
    Route::get('/tuition/update-requests', [StudentTuitionUpdateRequestController::class, 'index'])->name('tuition.update-requests.index');
    Route::post('/tuition/update-requests', [StudentTuitionUpdateRequestController::class, 'store'])->middleware('throttle:12,1')->name('tuition.update-requests.store');
    Route::get('/tuition/soa', [App\Http\Controllers\StudentTuitionController::class, 'soa'])->name('tuition.soa');
    Route::get('/tuition/assessment/download', [StudentAssessmentController::class, 'downloadForTerm'])->name('tuition.assessment.download');
    Route::get('/enrollments/{enrollment}/assessment/download', [StudentAssessmentController::class, 'download'])
        ->whereNumber('enrollment')
        ->name('enrollments.assessment.download');
    Route::post('/tuition/soa/issuances', [StatementOfAccountIssuanceController::class, 'store'])->name('tuition.soa.issuances.store');
    Route::get('/tuition/soa/issuances/{issuance}', [StatementOfAccountIssuanceController::class, 'show'])->name('tuition.soa.issuances.show');
    Route::get('/tuition/soa/issuances/{issuance}/download', [StatementOfAccountIssuanceController::class, 'download'])->name('tuition.soa.issuances.download');

    // Announcements
    Route::get('/announcements', [PortalAnnouncementController::class, 'index'])->name('announcements.index');

    // Notifications
    Route::get('/notifications/inbox', [App\Http\Controllers\NotificationController::class, 'inbox'])->name('notifications.inbox');
    Route::post('/notifications/{id}/read', [App\Http\Controllers\NotificationController::class, 'markAsRead'])->name('notifications.read');
    Route::post('/notifications/mark-all-read', [App\Http\Controllers\NotificationController::class, 'markAllAsRead'])->name('notifications.read-all');
    Route::delete('/notifications/{id}', [App\Http\Controllers\NotificationController::class, 'destroy'])->name('notifications.destroy');

    // Digital ID Card
    Route::get('/id-card', [DigitalIdCardController::class, 'show'])->name('id-card.show');
    Route::post('/id-card/refresh', [DigitalIdCardController::class, 'refresh'])->name('id-card.refresh');
    Route::get('/id-card/view', [DigitalIdCardController::class, 'index'])->name('id-card.index');

    // Self-Service Registrar Document Vault
    Route::get('/documents', [StudentDocumentController::class, 'index'])->name('documents.index');
    Route::post('/documents', [StudentDocumentController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('documents.store');
    Route::get('/documents/{documentType}/download', [StudentDocumentController::class, 'download'])->name('documents.download');

    // Alumni & Registrar Student Services (Credentials, Career Tracer, Campus Events)
    Route::get('/services', [StudentServicesController::class, 'index'])->name('services.index');
    Route::post('/services/credentials', [StudentServicesController::class, 'storeCredentialRequest'])
        ->middleware('throttle:20,1')
        ->name('services.credentials.store');
    Route::delete('/services/credentials/{credentialRequest}', [StudentServicesController::class, 'cancelCredentialRequest'])
        ->whereNumber('credentialRequest')
        ->name('services.credentials.cancel');
    Route::patch('/services/career', [StudentServicesController::class, 'updateCareer'])
        ->middleware('throttle:20,1')
        ->name('services.career.update');
    Route::post('/services/events/{event}/rsvp', [StudentServicesController::class, 'toggleEventRsvp'])
        ->whereNumber('event')
        ->middleware('throttle:30,1')
        ->name('services.events.rsvp');
});
