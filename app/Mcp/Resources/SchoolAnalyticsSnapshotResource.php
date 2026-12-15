<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Enums\StudentStatus;
use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Classes;
use App\Models\Faculty;
use App\Models\GradeReleaseClearance;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentHold;
use App\Services\EnrollmentPipelineService;
use App\Services\GeneralSettingsService;
use Illuminate\Support\Facades\Schema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('school-analytics-snapshot')]
#[Uri('school://analytics/snapshot')]
#[MimeType('application/json')]
#[Description('Compact read-only JSON snapshot of the active school headline operational and enrollment analytics for administrators.')]
final class SchoolAnalyticsSnapshotResource extends Resource
{
    use AuthorizesMcpRequests;

    public function __construct(
        private ?GeneralSettingsService $settings = null,
        private ?EnrollmentPipelineService $pipeline = null,
    ) {
        $this->settings ??= app(GeneralSettingsService::class);
        $this->pipeline ??= app(EnrollmentPipelineService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin();
    }

    public function handle(Request $request): Response
    {
        $user = $this->requireAdmin($request);
        $school = $this->school();
        $schoolYear = $this->settings->getCurrentSchoolYearString();
        $semester = $this->settings->getCurrentSemester();
        $scopedDepartmentId = $this->isDepartmentScopedRole($user) ? $this->resolveScopedDepartmentId($user) : null;

        $studentBase = Student::query()
            ->withoutSchoolScope()
            ->where('school_id', $school->id);

        if ($scopedDepartmentId !== null) {
            $studentBase->whereHas('Course', fn ($q) => $q->withoutSchoolScope()->where('department_id', $scopedDepartmentId));
        }

        $studentIdsSubquery = (clone $studentBase)->select('id');

        $enrollmentBase = StudentEnrollment::query()
            ->withoutSchoolScope()
            ->where('school_id', $school->id)
            ->forAcademicPeriod($schoolYear, $semester);

        if ($scopedDepartmentId !== null) {
            $enrollmentBase->whereHas('course', fn ($q) => $q->withoutSchoolScope()->where('department_id', $scopedDepartmentId));
        }

        $activeHolds = Schema::hasTable('student_holds')
            ? StudentHold::query()
                ->whereIn('student_id', $studentIdsSubquery)
                ->active()
                ->count()
            : 0;

        $pendingClearances = GradeReleaseClearance::query()
            ->where('school_year', GeneralSettingsService::normalizeSchoolYear($schoolYear))
            ->where('semester', $semester)
            ->where('is_cleared', false)
            ->whereIn('student_id', $studentIdsSubquery)
            ->count();

        $payload = [
            'generated_at' => now()->toIso8601String(),
            'school' => [
                'id' => $school->id,
                'name' => $school->name,
                'code' => $school->code,
            ],
            'department_scope_id' => $scopedDepartmentId,
            'academic_period' => [
                'school_year' => $schoolYear,
                'semester' => $semester,
            ],
            'metrics' => [
                'total_students' => (clone $studentBase)->count(),
                'enrolled_students' => (clone $studentBase)->where('status', StudentStatus::Enrolled->value)->count(),
                'applicants' => (clone $studentBase)->where('status', StudentStatus::Applicant->value)->count(),
                'graduated_students' => (clone $studentBase)->where('status', StudentStatus::Graduated->value)->count(),
                'term_enrollments' => (clone $enrollmentBase)->count(),
                'pending_enrollments' => (clone $enrollmentBase)->where('status', $this->pipeline->getPendingStatus())->count(),
                'active_classes' => Classes::query()
                    ->withoutSchoolScope()
                    ->where('school_id', $school->id)
                    ->forAcademicPeriod($schoolYear, $semester)
                    ->count(),
                'faculty_count' => Faculty::query()
                    ->withoutSchoolScope()
                    ->where('school_id', $school->id)
                    ->count(),
                'active_student_holds' => $activeHolds,
                'pending_grade_clearances' => $pendingClearances,
            ],
        ];

        return Response::text(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
