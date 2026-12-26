<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\GeneralSetting;
use App\Models\User;
use App\Models\UserSetting;
use App\Modules\ModuleManifestRepository;
use App\Support\ScheduleDelivery;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class GeneralSettingsService
{
    private const string API_MANAGEMENT_CONFIG_KEY = 'api_management';

    private const string SCHEDULING_CONFIG_KEY = 'scheduling';

    /**
     * @var array<string, array{label: string, description: string, input: string, editable: bool}>
     */
    private const array PUBLIC_API_FIELD_DEFINITIONS = [
        'site_name' => [
            'label' => 'Site name',
            'description' => 'Primary website title shown in headers and browser tabs.',
            'input' => 'text',
            'editable' => true,
        ],
        'site_description' => [
            'label' => 'Site description',
            'description' => 'Short introductory copy for the public website.',
            'input' => 'textarea',
            'editable' => true,
        ],
        'theme_color' => [
            'label' => 'Theme color',
            'description' => 'Brand accent color that frontend clients can reuse.',
            'input' => 'text',
            'editable' => true,
        ],
        'support_email' => [
            'label' => 'Support email',
            'description' => 'Public contact email for help and inquiries.',
            'input' => 'email',
            'editable' => true,
        ],
        'support_phone' => [
            'label' => 'Support phone',
            'description' => 'Public phone number for general support.',
            'input' => 'text',
            'editable' => true,
        ],
        'social_network' => [
            'label' => 'Social links',
            'description' => 'Configured public social media profiles.',
            'input' => 'social_links',
            'editable' => true,
        ],
        'school_portal_url' => [
            'label' => 'School portal URL',
            'description' => 'Login or portal URL that the website can link to.',
            'input' => 'url',
            'editable' => true,
        ],
        'school_portal_enabled' => [
            'label' => 'Portal enabled flag',
            'description' => 'Lets the website know whether the portal should be promoted.',
            'input' => 'boolean',
            'editable' => true,
        ],
        'online_enrollment_enabled' => [
            'label' => 'Online enrollment enabled',
            'description' => 'Signals whether enrollment calls-to-action should be visible.',
            'input' => 'boolean',
            'editable' => true,
        ],
        'school_portal_maintenance' => [
            'label' => 'Portal maintenance mode',
            'description' => 'Useful for showing maintenance banners on the website.',
            'input' => 'boolean',
            'editable' => true,
        ],
        'school_portal_title' => [
            'label' => 'Portal title',
            'description' => 'Friendly public label for the student portal.',
            'input' => 'text',
            'editable' => true,
        ],
        'school_portal_description' => [
            'label' => 'Portal description',
            'description' => 'Short helper text describing the portal.',
            'input' => 'textarea',
            'editable' => true,
        ],
        'school_year_string' => [
            'label' => 'School year string',
            'description' => 'Computed school year in a human-readable format.',
            'input' => 'computed',
            'editable' => false,
        ],
        'semester_name' => [
            'label' => 'Semester name',
            'description' => 'Computed current semester label.',
            'input' => 'computed',
            'editable' => false,
        ],
    ];

    /**
     * @var list<string>
     */
    private const array DEFAULT_PUBLIC_API_FIELDS = [
        'site_name',
        'site_description',
        'theme_color',
        'support_email',
        'support_phone',
        'social_network',
        'school_portal_url',
        'school_portal_enabled',
        'online_enrollment_enabled',
        'school_portal_maintenance',
        'school_portal_title',
        'school_portal_description',
    ];

    private ?GeneralSetting $generalSetting = null;

    private bool $generalSettingLoaded = false;

    private ?UserSetting $userSetting = null;

    private bool $userSettingLoaded = false;

    /**
     * @var array<int, UserSetting|null>
     */
    private array $userSettingsByUserId = [];

    public function __construct() {}

    /**
     * Flush the memoized global setting instance.
     */
    public static function flushGlobalSetting(): void
    {
        if (app()->resolved(self::class)) {
            $service = app(self::class);
            $service->generalSetting = null;
            $service->generalSettingLoaded = false;
        }
    }

    /**
     * @return array<string, array{label: string, description: string, input: string, editable: bool}>
     */
    public static function publicApiFieldDefinitions(): array
    {
        return self::PUBLIC_API_FIELD_DEFINITIONS;
    }

    /**
     * @return list<string>
     */
    public static function editablePublicApiFields(): array
    {
        return array_keys(array_filter(
            self::PUBLIC_API_FIELD_DEFINITIONS,
            static fn (array $definition): bool => $definition['editable'] === true
        ));
    }

    /**
     * Normalize a school year string to the canonical spaced format.
     * Accepts both "2024-2025" and "2024 - 2025" and returns "2024 - 2025".
     */
    public static function normalizeSchoolYear(string $schoolYear): string
    {
        // Strip all spaces then re-insert around the dash
        $compact = str_replace(' ', '', $schoolYear);

        if (str_contains($compact, '-')) {
            [$start, $end] = explode('-', $compact, 2);

            return $start.' - '.$end;
        }

        return $schoolYear;
    }

    /**
     * Get the effective current semester.
     * Prioritizes the given user's setting, then the authenticated user's,
     * then the global setting, then a default.
     */
    public function getCurrentSemester(?User $user = null): int
    {
        $userSetting = $this->getUserSetting($user);

        if ($userSetting && ! is_null($userSetting->semester)) {
            return (int) $userSetting->semester;
        }

        $globalSetting = $this->getGlobalSettingsModel();

        if (
            $globalSetting &&
            ! is_null($globalSetting->semester)
        ) {
            return (int) $globalSetting->semester;
        }

        return 1; // Default semester
    }

    /**
     * Get the effective current school year start.
     * Prioritizes the given user's setting, then the authenticated user's,
     * then the global setting, then a default.
     */
    public function getCurrentSchoolYearStart(?User $user = null): int
    {
        $userSetting = $this->getUserSetting($user);

        if (
            $userSetting &&
            ! is_null($userSetting->school_year_start)
        ) {
            return (int) $userSetting->school_year_start;
        }

        $globalSetting = $this->getGlobalSettingsModel();

        if (
            $globalSetting &&
            $globalSetting->school_starting_date
        ) {
            $year = $globalSetting->getSchoolYearStarting();

            return $year !== 'N/A' ? (int) $year : (int) date('Y');
        }

        return (int) date('Y'); // Default to current year
    }

    /**
     * Get the display string for the current school year.
     * e.g., "2023 - 2024"
     */
    public function getCurrentSchoolYearString(?User $user = null): string
    {
        $startYear = $this->getCurrentSchoolYearStart($user);

        return $startYear.' - '.($startYear + 1);
    }

    /**
     * Get the global school starting date.
     */
    public function getGlobalSchoolStartingDate()
    {
        return $this->getGlobalSettingsModel()?->school_starting_date;
    }

    /**
     * Get the global school ending date.
     */
    public function getGlobalSchoolEndingDate()
    {
        return $this->getGlobalSettingsModel()?->school_ending_date;
    }

    /**
     * Resolve the current academic period's date range from the configured school calendar.
     *
     * The school year is split at the calendar year boundary: the first semester runs
     * from the configured school starting date through December 31, and the second
     * semester runs from January 1 through the configured school ending date.
     *
     * Returns null boundaries when the school calendar is incomplete instead of
     * guessing dates the institution has not configured.
     *
     * When a school year is provided, the configured calendar is shifted to
     * that year so callers can bound classes to their own academic period
     * instead of the global one.
     *
     * @return array{starts_at: CarbonImmutable|null, ends_at: CarbonImmutable|null}
     */
    public function getCurrentAcademicPeriodDates(?string $schoolYear = null, ?int $semester = null): array
    {
        $settings = $this->getGlobalSettingsModel();
        $schoolStart = $settings?->school_starting_date;
        $schoolEnd = $settings?->school_ending_date;

        if (! $schoolStart instanceof DateTimeInterface || ! $schoolEnd instanceof DateTimeInterface) {
            return ['starts_at' => null, 'ends_at' => null];
        }

        $start = CarbonImmutable::instance($schoolStart)->startOfDay();
        $end = CarbonImmutable::instance($schoolEnd)->endOfDay();

        if ($schoolYear !== null && preg_match('/^(\d{4})\s*-\s*\d{4}$/D', $schoolYear, $years) === 1) {
            $shift = (int) $years[1] - $start->year;
            $start = $start->addYearsNoOverflow($shift);
            $end = $end->addYearsNoOverflow($shift);
        }

        if (($semester ?? $this->getCurrentSemester()) === 1) {
            $semesterEnd = $start->setDate($start->year, 12, 31)->endOfDay();

            if ($semesterEnd->lessThan($end)) {
                $end = $semesterEnd;
            }
        } else {
            $semesterStart = $end->setDate($end->year, 1, 1)->startOfDay();

            if ($semesterStart->greaterThan($start)) {
                $start = $semesterStart;
            }
        }

        return ['starts_at' => $start, 'ends_at' => $end];
    }

    /**
     * Update the user's preferred semester.
     */
    public function updateUserSemester(int $semester): bool
    {
        try {
            $userSetting = $this->getUserSetting();

            if (Auth::check() && $userSetting) {
                $userSetting->semester = $semester;
                $result = $userSetting->save();

                Log::info('User semester updated', [
                    'user_id' => Auth::id(),
                    'semester' => $semester,
                    'success' => $result,
                ]);

                return $result;
            }

            Log::warning('Failed to update user semester: User not authenticated');

            return false;
        } catch (Exception $exception) {
            Log::error('Error updating user semester', [
                'user_id' => Auth::id(),
                'semester' => $semester,
                'error' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
            ]);

            return false;
        }
    }

    /**
     * Update the user's preferred school year start.
     */
    public function updateUserSchoolYear(int $startYear): bool
    {
        try {
            $userSetting = $this->getUserSetting();

            if (Auth::check() && $userSetting) {
                $userSetting->school_year_start = $startYear;
                $result = $userSetting->save();

                Log::info('User school year updated', [
                    'user_id' => Auth::id(),
                    'school_year_start' => $startYear,
                    'success' => $result,
                ]);

                return $result;
            }

            Log::warning('Failed to update user school year: User not authenticated');

            return false;
        } catch (Exception $exception) {
            Log::error('Error updating user school year', [
                'user_id' => Auth::id(),
                'school_year_start' => $startYear,
                'error' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
            ]);

            return false;
        }
    }

    /**
     * Get the effective active school ID.
     * Prioritizes user's setting, then user's primary school_id.
     */
    public function getActiveSchoolId(): ?int
    {
        $userSetting = $this->getUserSetting();

        if ($userSetting && ! is_null($userSetting->active_school_id)) {
            $activeSchoolId = (int) $userSetting->active_school_id;

            if (! app()->bound(TenantContext::class) || app(TenantContext::class)->canAccessOrganization($activeSchoolId)) {
                return $activeSchoolId;
            }
        }

        $user = Auth::user();
        if ($user instanceof User && ! is_null($user->school_id)) {
            $primarySchoolId = (int) $user->school_id;

            if (! app()->bound(TenantContext::class) || app(TenantContext::class)->canAccessOrganization($primarySchoolId)) {
                return $primarySchoolId;
            }
        }

        return null;
    }

    /**
     * Update the user's preferred active school.
     */
    public function updateActiveSchoolId(?int $schoolId): bool
    {
        try {
            $userSetting = $this->getUserSetting();

            if (Auth::check() && $userSetting) {
                $userSetting->active_school_id = $schoolId;
                $result = $userSetting->save();

                Log::info('User active school updated', [
                    'user_id' => Auth::id(),
                    'active_school_id' => $schoolId,
                    'success' => $result,
                ]);

                return $result;
            }

            Log::warning('Failed to update user active school: User not authenticated');

            return false;
        } catch (Exception $exception) {
            Log::error('Error updating user active school', [
                'user_id' => Auth::id(),
                'active_school_id' => $schoolId,
                'error' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
            ]);

            return false;
        }
    }

    /**
     * Update the global academic calendar settings.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateGlobalAcademicCalendar(array $data): ?GeneralSetting
    {
        $settings = $this->getGlobalSettingsModel();

        if (! $settings instanceof GeneralSetting) {
            $settings = GeneralSetting::firstOrCreateGlobal();

            $this->generalSetting = $settings;
        }

        $updates = [];

        if (array_key_exists('semester', $data)) {
            $updates['semester'] = (int) $data['semester'];
        }

        if (array_key_exists('school_starting_date', $data) && $data['school_starting_date'] !== null) {
            $updates['school_starting_date'] = $data['school_starting_date'];
        }

        if (array_key_exists('school_ending_date', $data) && $data['school_ending_date'] !== null) {
            $updates['school_ending_date'] = $data['school_ending_date'];
        }

        if ($updates !== []) {
            $settings->update($updates);
            $this->generalSetting = $settings->fresh();
            GeneralSetting::clearCache();
        }

        return $this->generalSetting;
    }

    /**
     * Get the system default semester (from global settings).
     */
    public function getSystemDefaultSemester(): int
    {
        $globalSetting = $this->getGlobalSettingsModel();

        if (
            $globalSetting &&
            ! is_null($globalSetting->semester)
        ) {
            return (int) $globalSetting->semester;
        }

        return 1; // Default semester
    }

    /**
     * Get the system default school year start (from global settings).
     */
    public function getSystemDefaultSchoolYearStart(): int
    {
        $globalSetting = $this->getGlobalSettingsModel();

        if (
            $globalSetting &&
            $globalSetting->school_starting_date
        ) {
            $year = $globalSetting->getSchoolYearStarting();

            return $year !== 'N/A' ? (int) $year : (int) date('Y');
        }

        return (int) date('Y'); // Default to current year
    }

    /**
     * Get the system default school year display string (from global settings).
     * e.g., "2025 - 2026"
     */
    public function getSystemDefaultSchoolYearString(): string
    {
        $startYear = $this->getSystemDefaultSchoolYearStart();

        return $startYear.' - '.($startYear + 1);
    }

    /**
     * Get available semesters (can be extended if semesters become dynamic).
     *
     * @return array<int, string>
     */
    public function getAvailableSemesters(): array
    {
        return \App\Support\AcademicTerm::options();
    }

    /**
     * Populate available school years based on a range around a given start year.
     * If no start year is provided, it uses the effective current school year start.
     */
    public function getAvailableSchoolYears(
        ?int $referenceStartYear = null,
        int $range = 3
    ): array {
        $effectiveStartYear =
            $referenceStartYear ?? $this->getCurrentSchoolYearStart();
        $startYearRange = $effectiveStartYear - $range;
        $endYearRange = $effectiveStartYear + $range;
        $availableSchoolYears = [];

        for ($year = $startYearRange; $year <= $endYearRange; $year++) {
            $displayYear = $year.' - '.($year + 1);
            $availableSchoolYears[$year] = $displayYear;
        }

        // Ensure the effective start year is in the list
        if (! array_key_exists($effectiveStartYear, $availableSchoolYears)) {
            $availableSchoolYears[$effectiveStartYear] =
                $effectiveStartYear.' - '.($effectiveStartYear + 1);
            ksort($availableSchoolYears);
        }

        return $availableSchoolYears;
    }

    /**
     * Get a specific global setting by key.
     */
    public function getGlobalSetting(string $key, mixed $default = null): mixed
    {
        $globalSetting = $this->getGlobalSettingsModel();

        if (! $globalSetting instanceof GeneralSetting) {
            return $default;
        }

        if (! $this->hasSettingKey($key)) {
            return $default;
        }

        return $this->resolveSettingValue($key);
    }

    /**
     * Get the entire global settings model instance.
     */
    public function getGlobalSettingsModel(): ?GeneralSetting
    {
        if ($this->generalSettingLoaded) {
            return $this->generalSetting;
        }

        try {
            $loadedDuringCacheFill = null;
            $globalSettingsId = Cache::rememberForever(
                'general_settings_id',
                function () use (&$loadedDuringCacheFill) {
                    $loadedDuringCacheFill = GeneralSetting::query()->first();

                    return $loadedDuringCacheFill?->id;
                }
            );

            if ($loadedDuringCacheFill instanceof GeneralSetting) {
                $this->generalSetting = $loadedDuringCacheFill;
                $this->generalSettingLoaded = true;

                return $this->generalSetting;
            }

            $cachedSetting = $globalSettingsId ? GeneralSetting::query()->find($globalSettingsId) : null;

            if ($cachedSetting !== null) {
                $this->generalSetting = $cachedSetting;
                $this->generalSettingLoaded = true;

                return $this->generalSetting;
            }

            $freshSetting = GeneralSetting::query()->first();

            if ($freshSetting !== null) {
                Cache::forever('general_settings_id', $freshSetting->id);
            } else {
                Cache::forget('general_settings_id');
            }

            $this->generalSetting = $freshSetting;
            $this->generalSettingLoaded = true;

            return $this->generalSetting;
        } catch (Exception $exception) {
            Log::error('Failed to load global settings in GeneralSettingsService', [
                'error' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
            ]);

            throw $exception;
        }
    }

    public function replaceGlobalSettings(?GeneralSetting $generalSetting): void
    {
        $this->generalSetting = $generalSetting;
        $this->generalSettingLoaded = true;
    }

    /**
     * Get the entire user settings model instance for the current user.
     */
    public function getUserSettingsModel(): ?UserSetting
    {
        return $this->getUserSetting();
    }

    /**
     * Get the student portal URL from global settings.
     */
    public function getStudentPortalUrl(): ?string
    {
        return $this->getGlobalSetting('school_portal_url');
    }

    /**
     * Get the currency from site/global settings.
     */
    public function getCurrency(): string
    {
        $siteCurrency = app(\App\Settings\SiteSettings::class)->currency;
        if (is_string($siteCurrency) && mb_trim($siteCurrency) !== '') {
            return \App\Support\Currency::normalize($siteCurrency);
        }

        return \App\Support\Currency::normalize((string) $this->getGlobalSetting('currency', \App\Support\Currency::DEFAULT_CODE));
    }

    /**
     * Synchronize the effective currency across both SiteSettings and GeneralSetting.
     */
    public function syncCurrency(string $currency, ?GeneralSetting $generalSetting = null, bool $saveSiteSettings = true): string
    {
        $normalized = \App\Support\Currency::normalize($currency);

        if ($saveSiteSettings) {
            $siteSettings = app(\App\Settings\SiteSettings::class);
            $siteSettings->currency = $normalized;
            $siteSettings->save();
        }

        $target = $generalSetting ?? GeneralSetting::query()->first();
        if ($target instanceof GeneralSetting && $target->currency !== $normalized) {
            $target->currency = $normalized;
            $target->save();
        }

        $this->replaceGlobalSettings($target ?? $this->generalSetting);

        return $normalized;
    }

    /**
     * Get the current school year in the canonical spaced format.
     * e.g., "2024 - 2025"
     */
    public function getCurrentSchoolYearSpaced(): string
    {
        $startYear = $this->getCurrentSchoolYearStart();

        return $startYear.' - '.($startYear + 1);
    }

    /**
     * Get the current school year in the compact dash-only format.
     * e.g., "2024-2025"
     */
    public function getCurrentSchoolYearCompact(): string
    {
        $startYear = $this->getCurrentSchoolYearStart();

        return $startYear.'-'.($startYear + 1);
    }

    /**
     * Get both school year formats as an array for use in whereIn() clauses.
     * Handles the inconsistency where some records were seeded with "2024-2025"
     * and others with "2024 - 2025".
     *
     * @return array{string, string}
     */
    public function getCurrentSchoolYearVariants(): array
    {
        $spaced = $this->getCurrentSchoolYearSpaced();
        $compact = $this->getCurrentSchoolYearCompact();

        return array_unique([$spaced, $compact]);
    }

    /**
     * @return array{
     *     public_api_enabled: bool,
     *     public_settings_enabled: bool,
     *     public_settings_fields: list<string>,
     *     mcp_enabled: bool,
     *     mcp_write_enabled: bool,
     *     mcp_student_self_service_enabled: bool,
     *     mcp_modules: array<string, bool>
     * }
     */
    public function getApiManagementConfig(): array
    {
        $savedConfig = data_get(
            $this->getGlobalSettingsModel()?->more_configs,
            self::API_MANAGEMENT_CONFIG_KEY,
            []
        );

        $config = array_merge([
            'public_api_enabled' => true,
            'public_settings_enabled' => true,
            'public_settings_fields' => self::DEFAULT_PUBLIC_API_FIELDS,
            'mcp_enabled' => (bool) config('api.mcp.enabled', true),
            'mcp_write_enabled' => true,
            'mcp_student_self_service_enabled' => (bool) config('api.mcp.student_self_service_enabled', false),
            'mcp_modules' => [],
        ], is_array($savedConfig) ? $savedConfig : []);

        $config['public_api_enabled'] = (bool) ($config['public_api_enabled'] ?? true);
        $config['public_settings_enabled'] = (bool) ($config['public_settings_enabled'] ?? true);
        $config['public_settings_fields'] = $this->sanitizePublicApiFields($config['public_settings_fields'] ?? []);
        $config['mcp_enabled'] = (bool) ($config['mcp_enabled'] ?? config('api.mcp.enabled', true));
        $config['mcp_write_enabled'] = (bool) ($config['mcp_write_enabled'] ?? true);
        $config['mcp_student_self_service_enabled'] = (bool) ($config['mcp_student_self_service_enabled'] ?? config('api.mcp.student_self_service_enabled', false));
        $config['mcp_modules'] = $this->sanitizeMcpModules($config['mcp_modules'] ?? []);

        return $config;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{
     *     public_api_enabled: bool,
     *     public_settings_enabled: bool,
     *     public_settings_fields: list<string>,
     *     mcp_enabled: bool,
     *     mcp_write_enabled: bool,
     *     mcp_student_self_service_enabled: bool,
     *     mcp_modules: array<string, bool>
     * }
     */
    public function updateApiManagementConfig(array $attributes): array
    {
        $settings = $this->getGlobalSettingsModel();

        if (! $settings instanceof GeneralSetting) {
            $settings = GeneralSetting::firstOrCreateGlobal();

            $this->generalSetting = $settings;
        }

        $existing = $this->getApiManagementConfig();

        $config = [
            'public_api_enabled' => (bool) ($attributes['public_api_enabled'] ?? true),
            'public_settings_enabled' => (bool) ($attributes['public_settings_enabled'] ?? true),
            'public_settings_fields' => $this->sanitizePublicApiFields($attributes['public_settings_fields'] ?? []),
            'mcp_enabled' => array_key_exists('mcp_enabled', $attributes)
                ? (bool) $attributes['mcp_enabled']
                : (bool) ($existing['mcp_enabled'] ?? true),
            'mcp_write_enabled' => array_key_exists('mcp_write_enabled', $attributes)
                ? (bool) $attributes['mcp_write_enabled']
                : (bool) ($existing['mcp_write_enabled'] ?? true),
            'mcp_student_self_service_enabled' => array_key_exists('mcp_student_self_service_enabled', $attributes)
                ? (bool) $attributes['mcp_student_self_service_enabled']
                : (bool) ($existing['mcp_student_self_service_enabled'] ?? false),
            'mcp_modules' => array_key_exists('mcp_modules', $attributes)
                ? $this->sanitizeMcpModules($attributes['mcp_modules'])
                : $existing['mcp_modules'],
        ];

        $moreConfigs = is_array($settings->more_configs) ? $settings->more_configs : [];
        $moreConfigs[self::API_MANAGEMENT_CONFIG_KEY] = $config;

        $settings->update([
            'more_configs' => $moreConfigs,
        ]);

        $this->generalSetting = $settings->fresh();

        return $this->getApiManagementConfig();
    }

    /**
     * @return array{
     *     default_online_delivery_mode: string,
     *     check_room_conflicts: bool,
     *     check_faculty_conflicts: bool,
     *     check_student_cohort_conflicts: bool,
     *     check_synchronous_online_conflicts: bool,
     *     check_asynchronous_online_conflicts: bool
     * }
     */
    public function getSchedulingConfig(): array
    {
        $savedConfig = data_get(
            $this->getGlobalSettingsModel()?->more_configs,
            self::SCHEDULING_CONFIG_KEY,
            []
        );

        return ScheduleDelivery::sanitizePolicy(
            is_array($savedConfig) ? $savedConfig : []
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{
     *     default_online_delivery_mode: string,
     *     check_room_conflicts: bool,
     *     check_faculty_conflicts: bool,
     *     check_student_cohort_conflicts: bool,
     *     check_synchronous_online_conflicts: bool,
     *     check_asynchronous_online_conflicts: bool
     * }
     */
    public function updateSchedulingConfig(array $attributes): array
    {
        $settings = $this->getGlobalSettingsModel();

        if (! $settings instanceof GeneralSetting) {
            $settings = GeneralSetting::firstOrCreateGlobal();

            $this->generalSetting = $settings;
        }

        $existing = $this->getSchedulingConfig();
        $config = ScheduleDelivery::sanitizePolicy(array_merge($existing, $attributes));

        $moreConfigs = is_array($settings->more_configs) ? $settings->more_configs : [];
        $moreConfigs[self::SCHEDULING_CONFIG_KEY] = $config;

        $settings->update([
            'more_configs' => $moreConfigs,
        ]);

        $this->generalSetting = $settings->fresh();
        app(TimetableConflictService::class)->clearConflictCache();

        return $this->getSchedulingConfig();
    }

    public function isMcpEnabled(): bool
    {
        if (! config('api.mcp.enabled', true)) {
            return false;
        }

        return (bool) ($this->getApiManagementConfig()['mcp_enabled'] ?? true);
    }

    public function isMcpWriteEnabled(): bool
    {
        if (! $this->isMcpEnabled()) {
            return false;
        }

        return (bool) ($this->getApiManagementConfig()['mcp_write_enabled'] ?? true);
    }

    public function isMcpStudentSelfServiceEnabled(): bool
    {
        if (! $this->isMcpEnabled()) {
            return false;
        }

        return (bool) ($this->getApiManagementConfig()['mcp_student_self_service_enabled'] ?? false);
    }

    public function isModuleMcpEnabled(string $moduleName, bool $default = true): bool
    {
        if (! $this->isMcpEnabled() || ! (bool) config('api.mcp.modules_enabled', true)) {
            return false;
        }

        $modules = $this->getApiManagementConfig()['mcp_modules'];

        if (array_key_exists($moduleName, $modules)) {
            return $modules[$moduleName];
        }

        foreach ($modules as $configuredName => $enabled) {
            if (strcasecmp($configuredName, $moduleName) === 0) {
                return $enabled;
            }
        }

        return $default;
    }

    public function setModuleMcpEnabled(string $moduleName, bool $enabled): void
    {
        $settings = $this->getGlobalSettingsModel();

        if (! $settings instanceof GeneralSetting) {
            $settings = GeneralSetting::firstOrCreateGlobal();

            $this->generalSetting = $settings;
        }

        $existing = $this->getApiManagementConfig();
        $modules = $existing['mcp_modules'];

        foreach (array_keys($modules) as $configuredName) {
            if (strcasecmp($configuredName, $moduleName) === 0 && $configuredName !== $moduleName) {
                unset($modules[$configuredName]);
            }
        }

        $modules[$moduleName] = $enabled;

        $this->updateApiManagementConfig([
            ...$existing,
            'mcp_modules' => $modules,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updatePublicWebsiteSettings(array $attributes): ?GeneralSetting
    {
        $settings = $this->getGlobalSettingsModel();

        if (! $settings instanceof GeneralSetting) {
            $settings = GeneralSetting::firstOrCreateGlobal();

            $this->generalSetting = $settings;
        }

        $editableFields = self::editablePublicApiFields();
        $updates = [];

        foreach ($editableFields as $field) {
            if (array_key_exists($field, $attributes)) {
                $updates[$field] = $attributes[$field];
            }
        }

        if ($updates !== []) {
            $settings->update($updates);
            $this->generalSetting = $settings->fresh();
        }

        return $this->generalSetting;
    }

    public function isPublicWebsiteSettingsApiEnabled(): bool
    {
        $config = $this->getApiManagementConfig();

        return $config['public_api_enabled'] && $config['public_settings_enabled'];
    }

    /**
     * @return array<string, mixed>
     */
    public function getPublicWebsiteSettings(): array
    {
        if (! $this->isPublicWebsiteSettingsApiEnabled()) {
            return [];
        }

        $payload = [];

        foreach ($this->getApiManagementConfig()['public_settings_fields'] as $field) {
            $payload[$field] = $this->resolveSettingValue($field);
        }

        return $payload;
    }

    public function hasSettingKey(string $key): bool
    {
        $setting = $this->getGlobalSettingsModel();

        if (! $setting instanceof GeneralSetting) {
            return false;
        }

        if (array_key_exists($key, self::PUBLIC_API_FIELD_DEFINITIONS)) {
            return true;
        }

        return array_key_exists($key, $setting->getAttributes());
    }

    public function resolveSettingValue(string $key): mixed
    {
        $setting = $this->getGlobalSettingsModel();

        if (! $setting instanceof GeneralSetting) {
            return null;
        }

        return match ($key) {
            'school_year' => $setting->getSchoolYear(),
            'school_year_string' => $setting->getSchoolYearString(),
            'semester_name' => $setting->getSemester(),
            default => data_get($setting->toArray(), $key),
        };
    }

    /**
     * Get the user setting for the given user, or the currently authenticated user.
     * Loads lazily since the service might be instantiated before Auth.
     */
    private function getUserSetting(?User $user = null): ?UserSetting
    {
        if ($user instanceof User) {
            $userId = (int) $user->getKey();

            if (array_key_exists($userId, $this->userSettingsByUserId)) {
                return $this->userSettingsByUserId[$userId];
            }

            return $this->userSettingsByUserId[$userId] = UserSetting::query()
                ->where('user_id', $userId)
                ->first();
        }

        if ($this->userSettingLoaded) {
            return $this->userSetting;
        }

        $this->userSettingLoaded = true;

        if (Auth::check()) {
            $this->userSetting = UserSetting::query()->firstOrNew([
                'user_id' => Auth::id(),
            ]);
        }

        return $this->userSetting;
    }

    /**
     * @return list<string>
     */
    private function sanitizePublicApiFields(mixed $fields): array
    {
        if (! is_array($fields)) {
            return self::DEFAULT_PUBLIC_API_FIELDS;
        }

        $supportedFields = array_keys(self::PUBLIC_API_FIELD_DEFINITIONS);

        $sanitizedFields = array_values(array_intersect(
            array_map(static fn (mixed $field): string => (string) $field, $fields),
            $supportedFields
        ));

        return array_values(array_unique($sanitizedFields));
    }

    /**
     * @return array<string, bool>
     */
    private function sanitizeMcpModules(mixed $modules): array
    {
        if (! is_array($modules)) {
            return [];
        }

        $manifests = app()->bound(ModuleManifestRepository::class)
            ? app(ModuleManifestRepository::class)
            : null;

        $sanitized = [];

        foreach ($modules as $moduleName => $enabled) {
            if (! is_string($moduleName) || mb_trim($moduleName) === '') {
                continue;
            }

            $trimmed = mb_trim($moduleName);
            $canonical = $manifests?->find($trimmed)?->manifest->name ?? $trimmed;

            foreach (array_keys($sanitized) as $existingKey) {
                if (strcasecmp($existingKey, $canonical) === 0 && $existingKey !== $canonical) {
                    unset($sanitized[$existingKey]);
                }
            }

            $sanitized[$canonical] = (bool) $enabled;
        }

        return $sanitized;
    }
}
