<?php

declare(strict_types=1);

use App\Http\Controllers\AppBuildVersionController;
use App\Http\Controllers\AppManifestController;
use App\Http\Controllers\AssetLinksController;
use App\Http\Controllers\DigitalIdCardController;
use App\Http\Controllers\FinancialDocumentVerificationController;
use App\Http\Controllers\MobileConnectController;
use App\Http\Controllers\RegistrarDocumentVerificationController;
use App\Http\Controllers\RuntimeExtensionAssetController;
use App\Http\Controllers\StatementOfAccountVerificationController;
use App\Models\Faculty;
use Carbon\Carbon;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Admin Domain Routes
|--------------------------------------------------------------------------
*/
require __DIR__.'/web/admin.php';

/*
|--------------------------------------------------------------------------
| Passkey Authentication Routes (Global - not domain-specific)
|--------------------------------------------------------------------------
*/
Route::post('/passkeys/options', [App\Http\Controllers\PasskeyAuthController::class, 'generateAuthenticationOptions'])->middleware('throttle:passkey')->name('passkeys.login.options');
Route::post('/passkeys/login', [App\Http\Controllers\PasskeyAuthController::class, 'verifyAuthentication'])->middleware('throttle:passkey')->name('passkeys.login.verify');

/*
|--------------------------------------------------------------------------
| Runtime Extension Static & ESM Assets (Global)
|--------------------------------------------------------------------------
*/
Route::get('/extensions/{slug}/{version}/{asset}', RuntimeExtensionAssetController::class)
    ->where([
        'slug' => '[a-z0-9-]+',
        'version' => '[0-9A-Za-z.+-]+',
        'asset' => '.+',
    ])
    ->name('extensions.asset');

/*
|--------------------------------------------------------------------------
| Portal Domain Routes
|--------------------------------------------------------------------------
*/
$portalHost = config('app.portal_host');
$adminHost = config('app.admin_host');
$portalHostAliases = config('app.portal_host_aliases', []);
$isLocalPortalHost = in_array(mb_strtolower((string) $portalHost), ['localhost', '127.0.0.1', ''], true);
$isSingleDomainDeployment = mb_strtolower((string) $portalHost) === mb_strtolower((string) $adminHost) && empty($portalHostAliases);

$portalHosts = array_values(array_unique(array_filter([
    $portalHost,
    ...$portalHostAliases,
])));

$registerPortalRoutes = function (): void {
    Route::get('/sitemap.xml', function () {
        $routeNames = ['login', 'signup', 'enrollment.create', 'terms-of-service', 'privacy-policy', 'changelog'];
        $entries = collect($routeNames)->filter(fn (string $name): bool => Route::has($name))
            ->map(function (string $name): string {
                $url = htmlspecialchars(url(route($name, [], false)), ENT_XML1 | ENT_QUOTES, 'UTF-8');

                return '<url><loc>'.$url.'</loc></url>';
            })->implode('');

        return response('<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'.$entries.'</urlset>', 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    })->name('sitemap');

    Route::get('/verify/finance/{token}', FinancialDocumentVerificationController::class)
        ->middleware('throttle:30,1')
        ->name('finance-documents.verify');

    Route::get('/verify/soa/{token}', StatementOfAccountVerificationController::class)
        ->middleware('throttle:30,1')
        ->name('soa.verify');

    Route::get('/verify/registrar/{token}', RegistrarDocumentVerificationController::class)
        ->middleware('throttle:30,1')
        ->name('registrar-documents.verify');

    // Helper function for building faculty portal data (legacy support)
    if (! function_exists('build_faculty_portal_data')) {
        /**
         * @return array{
         *     stats: array,
         *     upcoming_classes: array,
         *     recent_activity: array,
         *     announcements: array,
         *     weekly_schedule: array,
         *     today_schedule: array{day: string, entries: array}
         * }
         */
        function build_faculty_portal_data($user): array
        {
            $currentDayName = Carbon::now()
                ->timezone(config('app.timezone'))
                ->format('l');

            $defaults = [
                'stats' => [],
                'upcoming_classes' => [],
                'recent_activity' => [],
                'announcements' => [],
                'weekly_schedule' => [],
                'today_schedule' => [
                    'day' => $currentDayName,
                    'entries' => [],
                ],
            ];

            if (! $user || ! method_exists($user, 'isFaculty') || ! $user->isFaculty()) {
                return $defaults;
            }

            $faculty = Faculty::where('email', $user->email)->first();

            if (! $faculty) {
                return $defaults;
            }

            $activeClassesCount = $faculty->classes()->currentAcademicPeriod()->count();

            $totalStudentsCount = App\Models\ClassEnrollment::whereIn(
                'class_id',
                $faculty->classes()->currentAcademicPeriod()->pluck('id')
            )
                ->distinct('student_id')
                ->count();

            $classesQuery = $faculty->classes()
                ->currentAcademicPeriod()
                ->with([
                    'subject',
                    'SubjectByCodeFallback',
                    'ShsSubject',
                    'Room',
                    'schedules.room',
                ]);

            $upcomingClasses = $classesQuery
                ->clone()
                ->limit(5)
                ->get()
                ->map(function ($class) {
                    $firstSubject = $class->subjects->first();

                    if (! $firstSubject) {
                        $firstSubject = $class->isShs() ? $class->ShsSubject : ($class->subject ?: $class->SubjectByCodeFallback);
                    }

                    return [
                        'id' => $class->id,
                        'subject_code' => $firstSubject?->code ?? $class->subject_code ?? 'N/A',
                        'subject_title' => $firstSubject?->title ?? 'N/A',
                        'section' => $class->section ?? 'N/A',
                        'school_year' => $class->school_year ?? 'N/A',
                        'semester' => $class->semester ?? 'N/A',
                        'delivery_mode' => $class->delivery_mode ?? App\Models\Classes::DELIVERY_FACE_TO_FACE,
                        'room' => App\Support\ScheduleDelivery::locationLabel($class->delivery_mode, $class->Room?->name, 'TBA'),
                        'students_count' => $class->class_enrollments_count ?? 0,
                    ];
                })
                ->values()
                ->all();

            $weeklyEntriesByDay = $classesQuery
                ->clone()
                ->get()
                ->flatMap(function ($class) {
                    $firstSubject = $class->subjects->first();

                    if (! $firstSubject) {
                        $firstSubject = $class->isShs() ? $class->ShsSubject : ($class->subject ?: $class->SubjectByCodeFallback);
                    }

                    return $class->schedules->map(function ($schedule) use ($class, $firstSubject) {
                        $day = ucfirst(mb_strtolower((string) $schedule->day_of_week ?? ''));

                        return [
                            'id' => $schedule->id,
                            'day' => $day,
                            'start_time' => $schedule->formatted_start_time,
                            'end_time' => $schedule->formatted_end_time,
                            'start_time_24h' => $schedule->start_time?->format('H:i'),
                            'end_time_24h' => $schedule->end_time?->format('H:i'),
                            'subject_code' => $firstSubject?->code ?? $class->subject_code ?? 'N/A',
                            'subject_title' => $firstSubject?->title ?? 'N/A',
                            'section' => $class->section ?? 'N/A',
                            'delivery_mode' => $schedule->delivery_mode ?? $class->delivery_mode ?? App\Models\Classes::DELIVERY_FACE_TO_FACE,
                            'room' => $schedule->isOnline()
                                ? App\Support\ScheduleDelivery::locationLabel($schedule->delivery_mode)
                                : ($schedule->room?->name ?? $class->Room?->name ?? 'TBA'),
                            'course_codes' => $class->formatted_course_codes ?? 'N/A',
                            'classification' => $class->classification ?? 'college',
                        ];
                    });
                })
                ->filter(fn ($entry) => in_array($entry['day'], ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'], true))
                ->groupBy('day')
                ->map(function ($entries) {
                    return $entries
                        ->sortBy('start_time_24h')
                        ->values();
                });

            $dayOrder = collect(['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday']);

            $weeklySchedule = $dayOrder
                ->map(function ($day) use ($weeklyEntriesByDay) {
                    return [
                        'day' => $day,
                        'entries' => $weeklyEntriesByDay->get($day, collect())->values()->all(),
                    ];
                })
                ->values()
                ->all();

            $todaySchedule = [
                'day' => $currentDayName,
                'entries' => $weeklyEntriesByDay->get($currentDayName, collect())->values()->all(),
            ];

            $stats = [
                [
                    'label' => 'Active Classes',
                    'value' => $activeClassesCount,
                    'icon' => 'book',
                    'trend' => '+2',
                    'trendDirection' => 'up',
                ],
                [
                    'label' => 'Total Students',
                    'value' => $totalStudentsCount,
                    'icon' => 'users',
                    'trend' => '+5%',
                    'trendDirection' => 'up',
                ],
                [
                    'label' => 'Total Hours',
                    'value' => '24',
                    'icon' => 'clock',
                    'trend' => '0%',
                    'trendDirection' => 'neutral',
                ],
                [
                    'label' => 'Performance',
                    'value' => '98%',
                    'icon' => 'activity',
                    'trend' => '+1%',
                    'trendDirection' => 'up',
                ],
            ];

            $recentActivity = [
                ['action' => 'Posted announcement', 'target' => 'Midterm Exam Schedule', 'time' => '2 hours ago'],
                ['action' => 'Updated grades', 'target' => 'CS101 - Intro to CS', 'time' => '5 hours ago'],
                ['action' => 'Added resource', 'target' => 'Lecture 5 Slides', 'time' => '1 day ago'],
                ['action' => 'Attendance taken', 'target' => 'CS102 - Data Structures', 'time' => '1 day ago'],
            ];

            $announcements = [
                ['title' => 'System Maintenance', 'content' => 'Scheduled maintenance on Saturday.', 'date' => 'Dec 10', 'type' => 'warning'],
                ['title' => 'Faculty Meeting', 'content' => 'Monthly meeting at 2 PM.', 'date' => 'Dec 12', 'type' => 'info'],
                ['title' => 'Grade Submission Deadline', 'content' => 'Final grades due by Dec 20.', 'date' => 'Dec 15', 'type' => 'important'],
            ];

            return [
                'stats' => $stats,
                'upcoming_classes' => $upcomingClasses,
                'recent_activity' => $recentActivity,
                'announcements' => $announcements,
                'weekly_schedule' => $weeklySchedule,
                'today_schedule' => $todaySchedule,
            ];
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Authentication Routes
    |--------------------------------------------------------------------------
    */
    require __DIR__.'/web/auth.php';

    /*
    |--------------------------------------------------------------------------
    | Public Enrollment Routes
    |--------------------------------------------------------------------------
    */
    require __DIR__.'/web/enrollment.php';

    /*
    |--------------------------------------------------------------------------
    | Administrator Portal Routes
    |--------------------------------------------------------------------------
    */
    Route::redirect('/finance/reports', '/administrators/finance/reports');
    Route::redirect('/finance', '/administrators/finance');
    require __DIR__.'/web/administrators.php';

    /*
    |--------------------------------------------------------------------------
    | Faculty Portal Routes
    |--------------------------------------------------------------------------
    */
    require __DIR__.'/web/faculty-portal.php';

    /*
    |--------------------------------------------------------------------------
    | Student Portal Routes
    |--------------------------------------------------------------------------
    */
    require __DIR__.'/web/student.php';

    /*
    |--------------------------------------------------------------------------
    | Download Routes
    |--------------------------------------------------------------------------
    */
    require __DIR__.'/web/downloads.php';

    /*
    |--------------------------------------------------------------------------
    | Testing Routes
    |--------------------------------------------------------------------------
    */
    if (app()->environment(['local', 'testing'])) {
        require __DIR__.'/web/testing.php';
    }
};

if ($isLocalPortalHost || $isSingleDomainDeployment || empty($portalHosts)) {
    Route::group([], $registerPortalRoutes);
} else {
    foreach ($portalHosts as $portalHostItem) {
        Route::domain($portalHostItem)->group($registerPortalRoutes);
    }
}

/*
|--------------------------------------------------------------------------
| Global Routes (not domain-specific)
|--------------------------------------------------------------------------
*/
require __DIR__.'/web/setup.php';

Route::get('/app.webmanifest', AppManifestController::class)->name('app.manifest');
Route::get('/.well-known/assetlinks.json', AssetLinksController::class)
    ->middleware('throttle:60,1')
    ->name('well-known.assetlinks');
Route::get('/mobile/connect', MobileConnectController::class)
    ->middleware('throttle:60,1')
    ->name('mobile.connect');
Route::get('/mobile/social-callback', function (Illuminate\Http\Request $request) {
    $query = array_filter([
        'code' => is_string($request->query('code')) ? $request->query('code') : null,
        'error' => is_string($request->query('error')) ? $request->query('error') : null,
        'provider' => is_string($request->query('provider')) ? $request->query('provider') : null,
        'server' => mb_rtrim($request->getSchemeAndHttpHost() ?: (string) config('app.url'), '/'),
    ], fn (?string $value): bool => $value !== null && $value !== '');

    return redirect()->away('koakademy://auth/social?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
})->middleware('throttle:60,1')->name('mobile.social-callback');
Route::get('/build-version', AppBuildVersionController::class)
    ->middleware('throttle:60,1')
    ->name('app.build-version');

// Public ID Card Verification (accessible without authentication)
Route::get('/id-card/verify/{token}', [DigitalIdCardController::class, 'verify'])
    ->middleware('throttle:30,1')
    ->name('id-card.verify');

// Public Changelog (accessible without authentication)
Route::get('/changelog', App\Http\Controllers\ChangelogController::class)->name('changelog');

// Docker health check endpoint (used by HEALTHCHECK instruction and service discovery)
Route::get('/health', fn () => response()->json(['status' => 'ok', 'timestamp' => now()->toIso8601String()]))->name('health');

Route::middleware(['auth'])->group(function () {
    // Newsletter Subscription Prompt (Student & Faculty portals)
    Route::post('/newsletter/subscribe', [App\Http\Controllers\NewsletterSubscriptionController::class, 'store'])->name('newsletter.subscribe');
    Route::post('/newsletter/decline', [App\Http\Controllers\NewsletterSubscriptionController::class, 'decline'])->name('newsletter.decline');

    // Generic Social Auth Routes
    Route::get('/integrations/{provider}/connect', [App\Http\Controllers\SocialAuthController::class, 'connect'])->name('social.connect');
    Route::get('/integrations/{provider}/callback', [App\Http\Controllers\SocialAuthController::class, 'connectCallback'])->name('social.callback');
    Route::post('/integrations/{provider}/disconnect', [App\Http\Controllers\SocialAuthController::class, 'disconnect'])->name('social.disconnect');

    // Help & Support Redirectors
    Route::get('/help', function () {
        $user = Illuminate\Support\Facades\Auth::user();
        if ($user->canAccessAdminPortal()) {
            return redirect()->route('administrators.help-tickets.index');
        }
        $prefix = $user->isStudentRole() ? 'student' : 'faculty';

        return redirect()->route("{$prefix}.help.index");
    })->name('help.index');

    Route::get('/help/{helpTicket}', function ($helpTicket) {
        $user = Illuminate\Support\Facades\Auth::user();
        if ($user->canAccessAdminPortal()) {
            return redirect()->route('administrators.help-tickets.show', $helpTicket);
        }
        $prefix = $user->isStudentRole() ? 'student' : 'faculty';

        return redirect()->route("{$prefix}.help.show", $helpTicket);
    })->name('help.show');

    Route::post('/help', function (Illuminate\Http\Request $request) {
        $user = Illuminate\Support\Facades\Auth::user();
        $prefix = $user->isStudentRole() ? 'student' : 'faculty';

        // 307 keeps the POST body. Never copy the input into the route parameters: that
        // would put the ticket text in the URL (access logs, browser history, URL length limits).
        return redirect()->route("{$prefix}.help.store", [], 307);
    })->name('help.store');

    Route::post('/help/{helpTicket}/reply', function (Illuminate\Http\Request $request, $helpTicket) {
        $user = Illuminate\Support\Facades\Auth::user();
        $prefix = $user->isStudentRole() ? 'student' : 'faculty';

        return redirect()->route("{$prefix}.help.reply", ['helpTicket' => $helpTicket], 307);
    })->name('help.reply');

    // Secure file downloads
    Route::get('/help-tickets/{ticket}/attachments/{filename}', [App\Http\Controllers\HelpTicketAttachmentController::class, 'download'])
        ->name('help-tickets.attachments.download');

    Route::get('/classes/{class}/posts/attachments/{file}', [App\Http\Controllers\ClassPostAttachmentController::class, 'downloadPostAttachment'])
        ->name('classes.posts.attachments.download');

    Route::get('/classes/{class}/posts/{post}/submissions/attachments/{file}', [App\Http\Controllers\ClassPostAttachmentController::class, 'downloadSubmissionAttachment'])
        ->name('classes.posts.submissions.attachments.download');

    // Profile Redirection
    Route::get('/profile', [App\Http\Controllers\ProfileController::class, 'redirect'])->name('profile.redirect');
    Route::put('/profile/beta-access', [App\Http\Controllers\ProfileController::class, 'updateBetaAccess'])->name('profile.beta-access.update');
    Route::put('/profile/beta-access/features', [App\Http\Controllers\ProfileController::class, 'updateBetaFeaturePreference'])->name('profile.beta-access.features.update');

    // Specific Sync & Calendar Feed Routes
    Route::post('/integrations/google/sync', [App\Http\Controllers\GoogleCalendarController::class, 'sync'])->name('integrations.google.sync');
    Route::post('/integrations/google/unsync', [App\Http\Controllers\GoogleCalendarController::class, 'unsync'])->name('integrations.google.unsync');
    Route::get('/calendar/download', [App\Http\Controllers\CalendarFeedController::class, 'download'])->name('calendar.download');

    // Organization Routes
    Route::post('/organizations/switch', [App\Http\Controllers\Api\OrganizationController::class, 'switch'])->name('organizations.switch');
    Route::post('/organizations', [App\Http\Controllers\Api\OrganizationController::class, 'store'])->name('organizations.store');

    // AI Assistant & Chat Routes
    Route::middleware(['auth'])->prefix('ai')->name('ai.')->group(function () {
        Route::post('/chat', [App\Http\Controllers\AiChatController::class, 'chat'])
            ->middleware('throttle:ai-chat')
            ->name('chat');
        Route::get('/conversations', [App\Http\Controllers\AiChatController::class, 'conversations'])->name('conversations.index');
        Route::get('/conversations/{conversation}/messages', [App\Http\Controllers\AiChatController::class, 'messages'])->name('conversations.messages');
        Route::get('/download-document/{documentId}', [App\Http\Controllers\AiChatController::class, 'downloadDocument'])->name('download-document');
        Route::post('/export-document', [App\Http\Controllers\AiChatController::class, 'exportDocument'])->name('export-document');
    });
});

// Public Calendar Subscription Feed (Token Verified for Outlook, Apple Calendar, Google Calendar)
Route::get('/calendar/feed/{user}/{token}.ics', [App\Http\Controllers\CalendarFeedController::class, 'feed'])
    ->middleware('throttle:30,1')
    ->name('calendar.feed');
