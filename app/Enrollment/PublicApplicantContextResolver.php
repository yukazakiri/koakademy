<?php

declare(strict_types=1);

namespace App\Enrollment;

use App\Data\Enrollment\EnrollmentContext;
use App\Models\Course;
use App\Models\School;
use App\Services\EnrollmentPipelineService;
use App\Services\GeneralSettingsService;

final readonly class PublicApplicantContextResolver
{
    public function __construct(
        private GeneralSettingsService $settings,
        private EnrollmentPipelineService $pipelineService,
    ) {}

    public function resolve(
        Course $course,
        string $studentType,
        ?int $submittedAcademicYear = null,
        ?bool $preferFirstYear = null,
    ): EnrollmentContext {
        $course->loadMissing([
            'department' => static fn ($query) => $query->withoutSchoolScope(),
        ]);

        $schoolId = $this->resolveSchoolId($course);
        $schoolYear = $this->settings->getSystemDefaultSchoolYearString();
        $semester = $this->settings->getSystemDefaultSemester();
        $yearLevel = $this->resolveYearLevel($submittedAcademicYear, $preferFirstYear);

        return new EnrollmentContext(
            schoolId: $schoolId,
            studentType: $studentType,
            courseId: (int) $course->id,
            schoolYear: $schoolYear,
            semester: $semester,
            yearLevel: $yearLevel,
            channel: 'public',
        );
    }

    public function resolveSchoolId(Course $course): ?int
    {
        if ($course->school_id !== null) {
            return (int) $course->school_id;
        }

        if ($course->department?->school_id !== null) {
            return (int) $course->department->school_id;
        }

        $schoolId = School::query()->active()->orderBy('id')->value('id')
            ?? School::query()->orderBy('id')->value('id');

        return $schoolId === null ? null : (int) $schoolId;
    }

    public function resolveYearLevel(?int $submittedAcademicYear, ?bool $preferFirstYear = null): int
    {
        $defaultToFirstYear = $preferFirstYear ?? $this->shouldDefaultApplicantToFirstYear();

        if ($defaultToFirstYear) {
            return 1;
        }

        return ($submittedAcademicYear !== null && $submittedAcademicYear > 0)
            ? $submittedAcademicYear
            : 1;
    }

    public function shouldDefaultApplicantToFirstYear(): bool
    {
        $automation = $this->pipelineService->getConfiguration()['automation'] ?? [];

        return (bool) ($automation['default_new_applicant_to_first_year'] ?? true);
    }
}
