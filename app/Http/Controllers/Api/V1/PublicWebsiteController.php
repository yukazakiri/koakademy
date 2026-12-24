<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Features\Toggles\OnlineCollegeEnrollment;
use App\Features\Toggles\OnlineTesdaEnrollment;
use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\EnrollmentDiscount;
use App\Models\Event;
use App\Models\GeneralSetting;
use App\Services\CurriculumCapabilityResolver;
use App\Services\GeneralSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Pennant\Feature;
use Modules\Announcement\Models\Announcement;
use Modules\Announcement\Services\AnnouncementDataService;

final class PublicWebsiteController extends Controller
{
    public function __construct(
        private readonly GeneralSettingsService $settingsService,
    ) {}

    public function enrollmentStatus(CurriculumCapabilityResolver $capabilityResolver): JsonResponse
    {
        if (! $this->isPublicApiEnabled()) {
            return response()->json([
                'message' => 'Public website API is disabled',
                'data' => null,
            ], 404);
        }

        $generalSettings = $this->settingsService->getGlobalSettingsModel();
        $onlineEnrollmentEnabled = (bool) ($generalSettings?->online_enrollment_enabled ?? false);
        $collegeFeatureEnabled = Feature::active(OnlineCollegeEnrollment::class);
        $tesdaFeatureEnabled = Feature::active(OnlineTesdaEnrollment::class);
        $portalMaintenance = (bool) ($generalSettings?->school_portal_maintenance ?? false);

        $configuredEnrollmentCourseIds = collect($generalSettings?->enrollment_courses ?? [])
            ->map(fn (mixed $courseId): int => (int) $courseId)
            ->filter(fn (int $courseId): bool => $courseId > 0)
            ->unique()
            ->values();

        $tesdaCourseFilter = function ($query): void {
            $query->where(function ($query): void {
                $query->where('curriculum_kind', 'tesda_qualification')
                    ->orWhere(function ($legacyQuery): void {
                        $legacyQuery
                            ->where(function ($kindQuery): void {
                                $kindQuery->whereIn('curriculum_kind', ['legacy', ''])->orWhereNull('curriculum_kind');
                            })
                            ->whereHas('department', fn ($departmentQuery) => $departmentQuery->whereRaw('UPPER(TRIM(code)) = ?', ['TESDA']));
                    });
            });
        };

        $collegeCourseFilter = function ($query): void {
            $query->where(function ($query): void {
                $query->where('curriculum_kind', 'program')
                    ->orWhere(function ($legacyQuery): void {
                        $legacyQuery
                            ->where(function ($kindQuery): void {
                                $kindQuery->whereIn('curriculum_kind', ['legacy', ''])->orWhereNull('curriculum_kind');
                            })
                            ->where(function ($departmentQuery): void {
                                $departmentQuery
                                    ->whereNull('department_id')
                                    ->orWhereHas('department', fn ($departmentQuery) => $departmentQuery->whereRaw('UPPER(TRIM(code)) != ?', ['TESDA']));
                            });
                    });
            });
        };

        $effectiveCollegeOpen = $onlineEnrollmentEnabled && $collegeFeatureEnabled && ! $portalMaintenance;
        $effectiveTesdaOpen = $onlineEnrollmentEnabled && $tesdaFeatureEnabled && ! $portalMaintenance;

        $openCourses = collect();

        if ($effectiveCollegeOpen || $effectiveTesdaOpen) {
            $openCourses = Course::query()
                ->where('is_active', true)
                ->with('department')
                ->when(
                    $configuredEnrollmentCourseIds->isNotEmpty(),
                    fn ($query) => $query->whereIn('id', $configuredEnrollmentCourseIds)
                )
                ->where(function ($query) use ($collegeCourseFilter, $tesdaCourseFilter): void {
                    $collegeCourseFilter($query);
                    $query->orWhere(fn ($query) => $tesdaCourseFilter($query));
                })
                ->when(! $effectiveTesdaOpen, fn ($query) => $query->where(fn ($query) => $collegeCourseFilter($query)))
                ->when(! $effectiveCollegeOpen, fn ($query) => $query->where(fn ($query) => $tesdaCourseFilter($query)))
                ->orderBy('title')
                ->get();
        }

        $discounts = EnrollmentDiscount::query()
            ->orderBy('name')
            ->get(['id', 'name', 'percentage'])
            ->map(fn (EnrollmentDiscount $discount): array => [
                'id' => $discount->id,
                'name' => $discount->name,
                'percentage' => (int) $discount->percentage,
            ])
            ->values()
            ->all();

        $mappedCourses = $openCourses->map(fn (Course $course): array => [
            'id' => $course->id,
            'code' => $course->code,
            'title' => $course->title,
            'curriculum_kind' => $capabilityResolver->kindForCourse($course),
            'department_code' => $course->department?->code,
            'department_name' => $course->department?->name,
            'tuition_per_unit' => $course->ched_tuition_per_unit !== null
                ? (float) $course->ched_tuition_per_unit
                : ($course->lec_per_unit !== null ? (float) $course->lec_per_unit : null),
            'lab_per_unit' => $course->lab_per_unit !== null ? (float) $course->lab_per_unit : null,
            'program_fee' => $course->ched_program_fee !== null ? (float) $course->ched_program_fee : null,
            'miscellaneous_fee' => $course->getMiscellaneousFee(),
            'miscellaneous_fee_configured' => $course->getMiscellaneousFee() !== null,
            'duration_years' => $course->duration_years !== null ? (float) $course->duration_years : null,
            'duration_hours' => $course->duration_hours,
        ])->values()->all();

        return response()->json([
            'message' => 'Public enrollment status retrieved successfully',
            'data' => [
                'online_enrollment_enabled' => $onlineEnrollmentEnabled,
                'college_enrollment_enabled' => $effectiveCollegeOpen,
                'tesda_enrollment_enabled' => $effectiveTesdaOpen,
                'shs_online_enrollment_enabled' => false,
                'shs_enrollment_mode' => 'custom_inquiry',
                'portal_maintenance' => $portalMaintenance,
                'portal_url' => $generalSettings instanceof GeneralSetting && $generalSettings->school_portal_url
                    ? mb_rtrim($generalSettings->school_portal_url, '/')
                    : mb_rtrim((string) config('app.portal_url', 'https://portal.dccp.edu.ph'), '/'),
                'school_year' => $this->settingsService->getCurrentSchoolYearString(),
                'semester' => $generalSettings instanceof GeneralSetting
                    ? $generalSettings->getSemester()
                    : ($this->settingsService->getCurrentSemester() === 2 ? '2nd Semester' : '1st Semester'),
                'semester_number' => $this->settingsService->getCurrentSemester(),
                'open_course_codes' => array_values(array_map(
                    static fn (array $course): string => (string) $course['code'],
                    $mappedCourses,
                )),
                'open_courses' => $mappedCourses,
                'discounts' => $discounts,
            ],
        ]);
    }

    public function announcements(Request $request, AnnouncementDataService $announcementDataService): JsonResponse
    {
        if (! $this->isPublicApiEnabled()) {
            return response()->json([
                'message' => 'Public website API is disabled',
                'data' => null,
            ], 404);
        }

        $requestedLocation = mb_strtolower(mb_trim((string) $request->query('location', 'website')));
        $allowedLocations = array_values(array_unique([
            ...Announcement::LOCATION_OPTIONS,
            'website',
        ]));
        $location = in_array($requestedLocation, $allowedLocations, true)
            ? $requestedLocation
            : 'website';

        // Always resolve announcements as an unauthenticated public guest (user = null)
        // so internal/authenticated-only portal notices are never exposed on the public site.
        $items = $announcementDataService->getSharedBannerAnnouncements(null, $location);

        return response()->json([
            'message' => 'Public website announcements retrieved successfully',
            'data' => array_values($items),
        ]);
    }

    public function events(Request $request): JsonResponse
    {
        if (! $this->isPublicApiEnabled()) {
            return response()->json([
                'message' => 'Public website API is disabled',
                'data' => null,
            ], 404);
        }

        $limit = max(1, min(30, $request->integer('limit', 10)));
        $includePast = $request->boolean('include_past', false);

        $query = Event::query()
            ->active()
            ->public()
            ->when(
                ! $includePast,
                fn ($builder) => $builder->where('start_datetime', '>=', now()->startOfDay())
            )
            ->orderBy('start_datetime')
            ->limit($limit);

        $events = $query->get()->map(fn (Event $event): array => [
            'id' => $event->id,
            'title' => $event->title,
            'description' => $event->description,
            'type' => $event->type,
            'category' => $event->category,
            'location' => $event->location,
            'start_datetime' => $event->start_datetime?->toIso8601String(),
            'end_datetime' => $event->end_datetime?->toIso8601String(),
            'is_all_day' => (bool) $event->is_all_day,
            'requires_rsvp' => (bool) $event->requires_rsvp,
            'max_attendees' => $event->max_attendees,
            'available_spots' => $event->max_attendees ? $event->availableSpots() : null,
            'has_available_spots' => $event->hasAvailableSpots(),
        ])->values()->all();

        return response()->json([
            'message' => 'Public website events retrieved successfully',
            'data' => $events,
        ]);
    }

    private function isPublicApiEnabled(): bool
    {
        $config = $this->settingsService->getApiManagementConfig();

        return (bool) ($config['public_api_enabled'] ?? true);
    }
}
