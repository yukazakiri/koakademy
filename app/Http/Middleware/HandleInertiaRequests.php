<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Dashboards\DashboardRegistry;
use App\Enums\SchoolLevel;
use App\Features\Toggles\StudentAvatarUpload;
use App\Features\Toggles\StudentInformationUpdates;
use App\Features\Toggles\StudentSignaturePad;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\User;
use App\Modules\ModuleAccessService;
use App\Services\Ai\AiAgentAccess;
use App\Services\AnalyticsSettingsService;
use App\Services\AppBuildVersionService;
use App\Services\FacultyClassShareService;
use App\Services\GeneralSettingsService;
use App\Services\ModuleAdminNavigationService;
use App\Services\Newsletter\NewsletterSubscriptionService;
use App\Services\NotificationShareService;
use App\Services\OnboardingShareService;
use App\Services\SettingsShareService;
use App\Services\SocialiteProviderService;
use App\Services\StudentClassShareService;
use App\Support\AdministratorSidebarCounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Middleware;
use Inertia\Support\Header;
use Laravel\Pennant\Feature;
use Modules\Announcement\Services\AnnouncementDataService;
use Override;
use Symfony\Component\HttpFoundation\Response;

final class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    #[Override]
    protected $rootView = 'app';

    private static ?bool $hasSchoolsLevelColumn = null;

    /**
     * Determine the current asset version.
     */
    #[Override]
    public function version(Request $request): ?string
    {
        return app(AppBuildVersionService::class)->inertiaVersion();
    }

    /**
     * Handle asset version changes gracefully when soft updates are enabled so
     * active portal users are never forcibly reloaded mid-task.
     */
    #[Override]
    public function onVersionChange(Request $request, Response $response): Response
    {
        $buildVersionService = app(AppBuildVersionService::class);
        $clientVersion = $request->header(Header::VERSION);
        $serverVersion = $buildVersionService->inertiaVersion();

        if (
            $buildVersionService->requiresHardReload(is_string($clientVersion) ? $clientVersion : null, $serverVersion)
            || ! $response instanceof JsonResponse
            || ! $response->isSuccessful()
        ) {
            return parent::onVersionChange($request, $response);
        }

        $payload = $response->getData(true);

        if (! is_array($payload) || ! array_key_exists('component', $payload)) {
            return parent::onVersionChange($request, $response);
        }

        // Keep the Inertia page version aligned with the client's running JS bundle
        // so browser back/forward history remains consistent while signaling the
        // new release via props.appBuild and response headers.
        $payload['version'] = $clientVersion;
        $payload['props'] = is_array($payload['props'] ?? null) ? $payload['props'] : [];
        $payload['props']['appBuild'] = $buildVersionService->buildPayload();

        $response->setData($payload);
        $response->headers->set('X-App-Update-Available', 'true');

        if (is_string($serverVersion) && $serverVersion !== '') {
            $response->headers->set('X-App-Build-Id', $serverVersion);
        }

        return $response;
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        $settingsService = app(SettingsShareService::class);
        $notificationService = app(NotificationShareService::class);
        $onboardingService = app(OnboardingShareService::class);
        $facultyClassService = app(FacultyClassShareService::class);
        $studentClassService = app(StudentClassShareService::class);
        $announcementService = app(AnnouncementDataService::class);
        $analyticsService = app(AnalyticsSettingsService::class);
        $moduleAdminNavigationService = app(ModuleAdminNavigationService::class);
        $administratorSidebarCounts = app(AdministratorSidebarCounts::class);
        $socialiteProviderService = app(SocialiteProviderService::class);
        $generalSettingsService = app(GeneralSettingsService::class);
        $isAdministratorPortal = $request->is('administrators') || $request->is('administrators/*');
        $featureValues = $onboardingService->getAllFeatureValues($user);
        $studentInformationUpdatesEnabled = $user && Feature::for($user)->active(StudentInformationUpdates::class);
        $libraryModuleAvailable = app(ModuleAccessService::class)->isAvailable('LibrarySystem');
        $libraryEnabled = $libraryModuleAvailable && (bool) $generalSettingsService->getGlobalSetting('library_module_enabled', false);
        $onlineResourcesModuleEnabled = app(ModuleAccessService::class)->isAvailable('OnlineResources');
        $sidebarFeatureFlags = $onboardingService->getSidebarFeatureFlags($featureValues);
        $sidebarFeatureFlags['online-resources'] = ($sidebarFeatureFlags['online-resources'] ?? false) && $onlineResourcesModuleEnabled;
        $aiAgentFlags = app(AiAgentAccess::class)->flagsFor($user);

        return array_merge(
            parent::share($request),
            [
                'auth' => $settingsService->getAuthData($user),
                'socialMediaSettings' => fn () => $settingsService->getSocialMediaSettings(),
                'siteSettings' => fn (): array => $settingsService->getSiteSettings($request),
                'branding' => fn (): array => $settingsService->getBranding(),
                'seo' => $settingsService->getSeoSettings(...),
                'grading' => fn (): array => $settingsService->getGrading(),
                'analytics' => fn (): array => $analyticsService->getFrontendConfig(),
                'meta' => fn (): array => [
                    'appName' => $settingsService->getAppName($request),
                    'isPortalDomain' => $settingsService->isPortalDomain($request),
                ],
                'demoMode' => $this->getDemoModeData(),
                'status' => fn () => session('status'),
                'passwordPolicy' => fn (): array => [
                    'minLength' => app()->isProduction() ? 12 : 8,
                    'requireLetters' => true,
                    'requireMixedCase' => app()->isProduction(),
                    'requireNumbers' => true,
                    'requireSymbols' => app()->isProduction(),
                ],
                'featureNotice' => fn (): ?array => $request->attributes->get('feature_notice'),
                'settings' => fn (): array => $settingsService->getSettings($user),
                'socialAuthProviders' => $socialiteProviderService->enabledProviders(...),
                'version' => config('app.version'),
                'appBuild' => fn (): array => app(AppBuildVersionService::class)->buildPayload(),
                'ziggy' => function () use ($request): array {
                    $ziggyManifestHash = is_file(config_path('ziggy.php')) ? (string) filemtime(config_path('ziggy.php')) : '';
                    $cacheKey = 'ziggy_routes_payload_'.md5(serialize([config('app.version'), $ziggyManifestHash]));

                    return [
                        ...Cache::remember($cacheKey, 3600, static fn (): array => (new \Tighten\Ziggy\Ziggy)->toArray()),
                        'location' => $request->url(),
                    ];
                },
                'onboarding' => $isAdministratorPortal
                    ? Inertia::defer(fn (): array => [
                        'forceOnLogin' => (bool) config('onboarding.force_on_login'),
                        'features' => $onboardingService->getOnboardingFeatures($user),
                        'dismissEndpoint' => route('onboarding.dismiss'),
                    ], 'admin-shell', true)
                    : fn (): array => [
                        'forceOnLogin' => (bool) config('onboarding.force_on_login'),
                        'features' => $onboardingService->getOnboardingFeatures($user),
                        'dismissEndpoint' => route('onboarding.dismiss'),
                    ],
                'featureFlags' => [
                    'experimentalKeys' => config('onboarding.experimental_feature_keys', []),
                    'enabledRoutes' => array_merge(
                        $sidebarFeatureFlags,
                        ['library' => $libraryEnabled]
                    ),
                    'library' => $libraryEnabled,
                    'libraryModuleAvailable' => $libraryModuleAvailable,
                    'ai' => [
                        'any' => in_array(true, $aiAgentFlags, true),
                        'agents' => $aiAgentFlags,
                    ],
                    'studentSignaturePad' => $user && Feature::for($user)->active(StudentSignaturePad::class),
                    'studentAvatarUpload' => $user && Feature::for($user)->active(StudentAvatarUpload::class),
                    'studentInformationUpdates' => $studentInformationUpdatesEnabled,
                ],
                'facultyClasses' => fn (): array => $facultyClassService->getFacultyClasses($user),
                'studentClasses' => fn (): array => $studentClassService->getStudentClasses($user),
                'notifications' => $isAdministratorPortal
                    ? Inertia::defer(fn (): array => $notificationService->transformNotifications($user), 'admin-shell', true)
                    : fn (): array => $notificationService->transformNotifications($user),
                'unreadNotificationsCount' => $isAdministratorPortal
                    ? Inertia::defer(fn (): int => $notificationService->getUnreadCount($user), 'admin-shell', true)
                    : fn (): int => $notificationService->getUnreadCount($user),
                'unresolvedHelpTicketsCount' => $isAdministratorPortal
                    ? Inertia::defer(fn (): int => $onboardingService->getUnresolvedHelpTicketsCount($user), 'admin-shell', true)
                    : fn (): int => $onboardingService->getUnresolvedHelpTicketsCount($user),
                'newsletter' => fn (): array => $this->getNewsletterData($user),
                'adminSidebarCounts' => $isAdministratorPortal
                    ? Inertia::defer(fn (): ?array => $administratorSidebarCounts->resolve($request), 'admin-shell', true)
                    : fn (): ?array => $administratorSidebarCounts->resolve($request),
                'moduleAdminRoutes' => fn (): array => $user instanceof User && $user->canAccessAdminPortal()
                    ? $moduleAdminNavigationService->getRoutes()
                    : [],
                // Desk entries for the sidebar and command palette. Resolved by the registry
                // so the front end never has to restate which roles may open which desk.
                // Deferred with the rest of the admin shell: the sidebar renders before it
                // arrives and the nav simply fills in.
                'deskRoutes' => $isAdministratorPortal
                    ? Inertia::defer(
                        fn (): array => app(DashboardRegistry::class)->navigationFor($user),
                        'admin-shell',
                        true,
                    )
                    : [],
                'institutionOnboarding' => $isAdministratorPortal
                    ? Inertia::defer(fn (): ?array => $this->getInstitutionOnboardingData($request, $user), 'admin-shell', true)
                    : fn (): ?array => $this->getInstitutionOnboardingData($request, $user),
            ],
            [
                'announcements' => $isAdministratorPortal
                    ? Inertia::defer(fn (): array => $this->getSharedAnnouncements(
                        request: $request,
                        user: $user,
                        announcementService: $announcementService,
                    ), 'admin-shell', true)
                    : fn (): array => $this->getSharedAnnouncements(
                        request: $request,
                        user: $user,
                        announcementService: $announcementService,
                    ),
            ]
        );
    }

    /**
     * Newsletter prompt state shared with the portal frontend. Only student
     * and faculty users are ever prompted; admins and guests are skipped
     * without touching the database or the active newsletter provider.
     *
     * @return array{enabled: bool, shouldPrompt: bool, feedback: array{type: string, message: string}|null}
     */
    private function getNewsletterData(?User $user): array
    {
        $feedback = session('newsletter_feedback');

        if (! $user instanceof User || (! $user->isStudentRole() && ! $user->isFaculty())) {
            return [
                'enabled' => false,
                'shouldPrompt' => false,
                'feedback' => $feedback,
            ];
        }

        $newsletter = app(NewsletterSubscriptionService::class);

        return [
            'enabled' => $newsletter->isEnabled(),
            'shouldPrompt' => $newsletter->shouldPromptUser($user),
            'feedback' => $feedback,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getSharedAnnouncements(
        Request $request,
        ?User $user,
        AnnouncementDataService $announcementService,
    ): array {
        return $announcementService->getSharedBannerAnnouncements(
            user: $user,
            location: $this->resolveAnnouncementLocation($request),
        );
    }

    /**
     * @return array{needs_school_level: bool, school: array{id: int, name: string, code: string|null}|null, school_level_options: array<int, array{value: string, label: string, description: string}>, update_endpoint: string|null}|null
     */
    private function getInstitutionOnboardingData(Request $request, ?User $user): ?array
    {
        if (! $user instanceof User || ! $request->is('administrators/*')) {
            return null;
        }

        if (! $user->can('updateSchool', GeneralSetting::class)) {
            return null;
        }

        if (! $this->hasSchoolsLevelColumn()) {
            return null;
        }

        $activeSchoolId = app(GeneralSettingsService::class)->getActiveSchoolId();

        if ($activeSchoolId === null) {
            return null;
        }

        $school = School::query()->find($activeSchoolId);

        if (! $school instanceof School) {
            return null;
        }

        $schoolLevel = $school->getRawOriginal('school_level');

        return [
            'needs_school_level' => blank($schoolLevel),
            'school' => [
                'id' => $school->id,
                'name' => $school->name,
                'code' => $school->code,
            ],
            'school_level_options' => SchoolLevel::optionsForFrontend(),
            'update_endpoint' => route('administrators.system-management.school-level.update'),
        ];
    }

    private function hasSchoolsLevelColumn(): bool
    {
        if (self::$hasSchoolsLevelColumn === true) {
            return true;
        }

        if (Schema::hasTable('schools') && Schema::hasColumn('schools', 'school_level')) {
            self::$hasSchoolsLevelColumn = true;

            return true;
        }

        return false;
    }

    private function resolveAnnouncementLocation(Request $request): string
    {
        if ($request->routeIs('login')) {
            return 'login';
        }

        if ($request->routeIs('signup.*') || $request->is('signup')) {
            return 'signup';
        }

        if ($request->routeIs('enrollment.*') || $request->is('enrollment')) {
            return 'enrollment';
        }

        if ($request->is('student/*')) {
            return 'student_layout';
        }

        if ($request->is('faculty/*')) {
            return 'faculty_layout';
        }

        if ($request->is('administrators/*') || $request->is('admin/*')) {
            return 'admin_layout';
        }

        return 'home';
    }

    /**
     * @return array{enabled: bool, accounts: array<int, array{role: string, label: string, description: string}>}
     */
    private function getDemoModeData(): array
    {
        $accounts = collect(config('demo.accounts', []))
            ->map(static fn (array $account): array => [
                'role' => (string) $account['role'],
                'label' => (string) $account['label'],
                'description' => (string) $account['description'],
            ])
            ->values()
            ->all();

        return [
            'enabled' => app()->environment('demo'),
            'accounts' => $accounts,
        ];
    }
}
