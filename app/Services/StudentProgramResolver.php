<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\StudentType;
use App\Models\Course;
use App\Models\School;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

final class StudentProgramResolver
{
    public function __construct(
        private ?CurriculumCapabilityResolver $capabilityResolver = null,
    ) {
        $this->capabilityResolver ??= app(CurriculumCapabilityResolver::class);
    }

    /**
     * Resolve and validate a student program assignment against the authorized
     * school's active programs and applicable student category.
     *
     * Returns null only when neither course_id nor course_code was provided and
     * $required is false.
     */
    public function resolveId(
        School|int|null $school,
        mixed $rawCourseId,
        mixed $rawCourseCode,
        StudentType|string|null $studentType,
        bool $required,
    ): ?int {
        $course = $this->resolveCourse($school, $rawCourseId, $rawCourseCode, $studentType, $required);

        return $course instanceof Course ? (int) $course->id : null;
    }

    public function resolveCourse(
        School|int|null $school,
        mixed $rawCourseId,
        mixed $rawCourseCode,
        StudentType|string|null $studentType,
        bool $required,
    ): ?Course {
        $schoolId = $school instanceof School ? $school->id : $school;
        $courseId = $this->parseCourseId($rawCourseId);
        $courseCode = $this->parseCourseCode($rawCourseCode);

        if ($courseId === null && $courseCode === null) {
            if ($required) {
                throw new InvalidArgumentException('A valid program (course_id or course_code) is required to create a student.');
            }

            return null;
        }

        $courseById = null;
        if ($courseId !== null) {
            $courseById = $this->activeScopedCourseQuery($schoolId)->find($courseId);
            if (! $courseById instanceof Course) {
                throw new InvalidArgumentException('The specified program could not be found or is inactive in the selected school.');
            }
        }

        $courseByCode = null;
        if ($courseCode !== null) {
            $courseByCode = $this->findUniqueActiveCourseByCode($schoolId, $courseCode);
        }

        if ($courseById instanceof Course && $courseByCode instanceof Course && (int) $courseById->id !== (int) $courseByCode->id) {
            throw new InvalidArgumentException('The specified course_id and course_code refer to different programs.');
        }

        $resolved = $courseById ?? $courseByCode;
        $this->assertCompatibleWithStudentType($resolved, $studentType);

        return $resolved;
    }

    public function assertExistingCourseCompatible(
        School|int|null $school,
        ?int $courseId,
        StudentType|string|null $studentType,
    ): void {
        if ($courseId === null) {
            return;
        }

        $schoolId = $school instanceof School ? $school->id : $school;
        $course = $this->scopedCourseQuery($schoolId)->find($courseId);
        if (! $course instanceof Course) {
            return;
        }

        $this->assertCompatibleWithStudentType($course, $studentType);
    }

    public function assertCompatibleWithStudentType(Course $course, StudentType|string|null $studentType): void
    {
        $type = $studentType instanceof StudentType
            ? $studentType
            : (is_string($studentType) ? StudentType::tryFrom(mb_strtolower(mb_trim($studentType))) : null);

        if ($type === StudentType::TESDA && ! $this->capabilityResolver->isTesdaCourse($course)) {
            throw new InvalidArgumentException('Select a TESDA qualification for a TESDA student.');
        }

        if ($type === StudentType::College && ! $this->capabilityResolver->isCollegeCourse($course)) {
            throw new InvalidArgumentException('Select a college program for a college student.');
        }
    }

    private function findUniqueActiveCourseByCode(?int $schoolId, string $courseCode): Course
    {
        $normalizedCode = mb_strtoupper($courseCode);

        $matches = $this->activeScopedCourseQuery($schoolId)
            ->whereRaw('UPPER(TRIM(code)) = ?', [$normalizedCode])
            ->limit(2)
            ->get();

        if ($matches->isEmpty()) {
            throw new InvalidArgumentException("Program code '{$courseCode}' was not found or is inactive in the selected school.");
        }

        if ($matches->count() > 1) {
            throw new InvalidArgumentException("Program code '{$courseCode}' is ambiguous in the selected school. Please specify a unique course_id.");
        }

        return $matches->first();
    }

    /**
     * @return Builder<Course>
     */
    private function activeScopedCourseQuery(?int $schoolId): Builder
    {
        return $this->scopedCourseQuery($schoolId)->where('is_active', true);
    }

    /**
     * @return Builder<Course>
     */
    private function scopedCourseQuery(?int $schoolId): Builder
    {
        $query = Course::query()
            ->withoutSchoolScope()
            ->with([
                'department' => fn ($departmentQuery) => $departmentQuery
                    ->withoutSchoolScope()
                    ->select(['id', 'code', 'school_id']),
            ]);

        if ($schoolId !== null) {
            return $query->where('school_id', $schoolId);
        }

        return $query->whereNull('school_id');
    }

    private function parseCourseId(mixed $rawCourseId): ?int
    {
        if ($rawCourseId === null) {
            return null;
        }

        if (is_int($rawCourseId)) {
            if ($rawCourseId < 1) {
                throw new InvalidArgumentException('The specified program could not be found or is inactive in the selected school.');
            }

            return $rawCourseId;
        }

        if (is_string($rawCourseId)) {
            $trimmed = mb_trim($rawCourseId);
            if (preg_match('/\A[1-9][0-9]*\z/', $trimmed) !== 1) {
                throw new InvalidArgumentException('The specified program could not be found or is inactive in the selected school.');
            }

            $parsed = filter_var($trimmed, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($parsed === false) {
                throw new InvalidArgumentException('The specified program could not be found or is inactive in the selected school.');
            }

            return $parsed;
        }

        throw new InvalidArgumentException('The specified program could not be found or is inactive in the selected school.');
    }

    private function parseCourseCode(mixed $rawCourseCode): ?string
    {
        if ($rawCourseCode === null) {
            return null;
        }

        if (! is_string($rawCourseCode)) {
            throw new InvalidArgumentException('The specified program code is invalid.');
        }

        $trimmed = mb_trim($rawCourseCode);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Program code cannot be empty.');
        }

        return $trimmed;
    }
}
