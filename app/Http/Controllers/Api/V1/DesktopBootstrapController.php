<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Dashboards\DashboardRegistry;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UpdateDesktopContextRequest;
use App\Models\School;
use App\Models\User;
use App\Modules\ModuleAccessService;
use App\Services\Ai\AiAgentAccess;
use App\Services\GeneralSettingsService;
use App\Services\NotificationShareService;
use App\Services\TenantContext;
use App\Settings\SiteSettings;
use App\Support\AdministratorSidebarCounts;
use App\Support\DesktopWorkflowCapabilities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

final class DesktopBootstrapController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly GeneralSettingsService $settingsService,
        private readonly DashboardRegistry $dashboardRegistry,
        private readonly SiteSettings $siteSettings,
        private readonly ModuleAccessService $moduleAccess,
        private readonly AiAgentAccess $aiAgentAccess,
        private readonly AdministratorSidebarCounts $sidebarCounts,
        private readonly NotificationShareService $notificationShare,
        private readonly DesktopWorkflowCapabilities $desktopCapabilities,
    ) {}

    public function bootstrap(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->canAccessAdminPortal()) {
            return $this->forbiddenResponse();
        }

        $desks = $this->dashboardRegistry->optionsFor($user);
        $defaultDesk = $this->dashboardRegistry->defaultFor($user);
        $aiFlags = $this->safeCall(fn (): array => $this->aiAgentAccess->flagsFor($user), []);

        return response()->json([
            'data' => [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role?->value ?? 'user',
                    'role_label' => $user->role?->getLabel() ?? 'Administrator',
                    'department_id' => $user->department_id,
                    'avatar_url' => method_exists($user, 'getFilamentAvatarUrl') ? $user->getFilamentAvatarUrl() : null,
                    'can_access_all_organizations' => $this->tenantContext->canAccessAllOrganizations(),
                    'permissions' => $this->resolvePermissions($user),
                ],
                'branding' => [
                    'app_name' => $this->siteSettings->getAppName(),
                    'app_short_name' => $this->siteSettings->getAppShortName(),
                    'organization_name' => $this->siteSettings->getOrganizationName(),
                    'organization_short_name' => $this->siteSettings->organization_short_name ?: $this->siteSettings->getAppShortName(),
                    'logo_url' => $this->siteSettings->getLogo(),
                    'theme_color' => $this->siteSettings->theme_color ?: '#f59e0b',
                    'currency' => $this->siteSettings->currency ?: 'PHP',
                    'version' => (string) config('app.version', '1.0.0'),
                    'environment' => (string) app()->environment(),
                ],
                'context' => $this->buildContextPayload(),
                'desks' => $desks,
                'default_desk_id' => $defaultDesk?->id(),
                'modules' => [
                    'library' => $this->isModuleAvailable('LibrarySystem') && (bool) $this->settingsService->getGlobalSetting('library_module_enabled', false),
                    'inventory' => $this->isModuleAvailable('Inventory') && (bool) $this->settingsService->getGlobalSetting('inventory_module_enabled', false),
                    'cashier' => $this->isModuleAvailable('Cashier'),
                    'announcements' => $this->isModuleAvailable('Announcement'),
                    'medical_records' => $this->isModuleAvailable('StudentMedicalRecords'),
                    'notification_center' => $this->isModuleAvailable('NotificationCenter'),
                    'enterprise_reporting' => $this->isModuleAvailable('EnterpriseReporting'),
                    'ai_assistant' => in_array(true, $aiFlags, true),
                ],
                'desktop_capabilities' => $this->desktopCapabilities->forUser($user),
                'sidebar_counts' => $this->buildSidebarCounts($request, $user),
                'server_time' => now()->toIso8601String(),
            ],
        ]);
    }

    public function organizations(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->canAccessAdminPortal()) {
            return $this->forbiddenResponse();
        }

        $organizations = $this->tenantContext->getAccessibleOrganizations();
        $organizations->loadCount(['departments', 'users']);

        return response()->json([
            'data' => [
                'organizations' => $organizations->map(static fn (School $school): array => [
                    'id' => $school->id,
                    'name' => $school->name,
                    'code' => $school->code,
                    'is_active' => (bool) $school->is_active,
                    'departments_count' => (int) ($school->departments_count ?? 0),
                    'users_count' => (int) ($school->users_count ?? 0),
                ])->values()->all(),
                'current_school_id' => $this->tenantContext->getCurrentSchoolId(),
                'can_access_all_organizations' => $this->tenantContext->canAccessAllOrganizations(),
            ],
        ]);
    }

    public function updateContext(UpdateDesktopContextRequest $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->canAccessAdminPortal()) {
            return $this->forbiddenResponse();
        }

        $validated = $request->validated();

        if (array_key_exists('school_id', $validated) && $validated['school_id'] !== null) {
            $schoolId = (int) $validated['school_id'];
            if (! $this->tenantContext->canAccessOrganization($schoolId)) {
                return response()->json([
                    'error' => true,
                    'message' => 'You do not have access to this organization.',
                    'code' => 'SCHOOL_FORBIDDEN',
                ], 403);
            }

            $school = School::query()->find($schoolId);
            if (! $school instanceof School || ! $school->is_active) {
                return response()->json([
                    'error' => true,
                    'message' => 'Organization not found or inactive.',
                    'code' => 'SCHOOL_NOT_FOUND',
                ], 404);
            }

            $this->tenantContext->setApiSchool($school);
        }

        if (isset($validated['semester'])) {
            $this->settingsService->updateUserSemester((int) $validated['semester']);
        }

        if (isset($validated['school_year_start'])) {
            $this->settingsService->updateUserSchoolYear((int) $validated['school_year_start']);
        }

        return response()->json([
            'message' => 'Desktop context updated successfully.',
            'data' => [
                'context' => $this->buildContextPayload(),
                'desktop_capabilities' => $this->desktopCapabilities->forUser($user),
                'sidebar_counts' => $this->buildSidebarCounts($request, $user),
                'server_time' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildContextPayload(): array
    {
        $accessibleSchools = $this->tenantContext->getAccessibleOrganizations();
        $accessibleSchools->loadCount(['departments', 'users']);
        $currentSchool = $this->tenantContext->getCurrentSchool();

        $currentSemester = $this->settingsService->getCurrentSemester();
        $currentSchoolYearStart = $this->settingsService->getCurrentSchoolYearStart();
        $currentSchoolYearString = $this->settingsService->getCurrentSchoolYearString();

        $globalModel = $this->settingsService->getGlobalSettingsModel();
        $institutionSemester = (int) ($globalModel?->semester ?? $currentSemester);
        $institutionStartYear = $globalModel?->school_starting_date
            ? (int) $globalModel->school_starting_date->year
            : $currentSchoolYearStart;

        $availableSemesters = [];
        foreach ($this->settingsService->getAvailableSemesters() as $value => $label) {
            $availableSemesters[] = [
                'value' => (int) $value,
                'label' => (string) $label,
            ];
        }

        $availableSchoolYears = [];
        foreach ($this->settingsService->getAvailableSchoolYears($currentSchoolYearStart) as $startYear => $label) {
            $availableSchoolYears[] = [
                'start_year' => (int) $startYear,
                'label' => (string) $label,
            ];
        }

        $semesterLabel = $this->settingsService->getAvailableSemesters()[$currentSemester] ?? "Semester {$currentSemester}";

        return [
            'current_school_id' => $currentSchool?->id,
            'current_school' => $currentSchool instanceof School ? [
                'id' => $currentSchool->id,
                'name' => $currentSchool->name,
                'code' => $currentSchool->code,
                'is_active' => (bool) $currentSchool->is_active,
            ] : null,
            'accessible_schools' => $accessibleSchools->map(static fn (School $school): array => [
                'id' => $school->id,
                'name' => $school->name,
                'code' => $school->code,
                'is_active' => (bool) $school->is_active,
                'departments_count' => (int) ($school->departments_count ?? 0),
                'users_count' => (int) ($school->users_count ?? 0),
            ])->values()->all(),
            'semester' => $currentSemester,
            'semester_label' => $semesterLabel,
            'school_year_start' => $currentSchoolYearStart,
            'school_year_string' => $currentSchoolYearString,
            'institution_semester' => $institutionSemester,
            'institution_school_year_start' => $institutionStartYear,
            'is_historical_term' => $currentSemester !== $institutionSemester || $currentSchoolYearStart !== $institutionStartYear,
            'available_semesters' => $availableSemesters,
            'available_school_years' => $availableSchoolYears,
        ];
    }

    /**
     * @return array<string, int>
     */
    private function buildSidebarCounts(Request $request, User $user): array
    {
        $counts = $this->safeCall(fn (): ?array => $this->sidebarCounts->resolve($request), null) ?? [];
        $unreadNotifications = $this->safeCall(fn (): int => $this->notificationShare->getUnreadCount($user), 0);

        return [
            'students' => (int) ($counts['students'] ?? 0),
            'enrollments' => (int) ($counts['enrollments'] ?? 0),
            'faculties' => (int) ($counts['faculties'] ?? 0),
            'users' => (int) ($counts['users'] ?? 0),
            'classes' => (int) ($counts['classes'] ?? 0),
            'rooms' => (int) ($counts['rooms'] ?? 0),
            'departments' => (int) ($counts['departments'] ?? 0),
            'unread_notifications' => $unreadNotifications,
        ];
    }

    /**
     * @return list<string>
     */
    private function resolvePermissions(User $user): array
    {
        return $this->safeCall(
            static fn (): array => $user->getAllPermissions()->pluck('name')->sort()->values()->all(),
            [],
        );
    }

    private function isModuleAvailable(string $moduleName): bool
    {
        return $this->safeCall(fn (): bool => $this->moduleAccess->isAvailable($moduleName), false);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @param  T  $fallback
     * @return T
     */
    private function safeCall(callable $callback, mixed $fallback): mixed
    {
        try {
            return $callback();
        } catch (Throwable) {
            return $fallback;
        }
    }

    private function forbiddenResponse(): JsonResponse
    {
        return response()->json([
            'error' => true,
            'message' => 'Administrative portal access is required.',
            'code' => 'ADMIN_ACCESS_REQUIRED',
        ], 403);
    }
}
