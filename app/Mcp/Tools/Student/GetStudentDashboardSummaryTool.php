<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Student;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\GradeReleaseClearance;
use App\Services\GeneralSettingsService;
use App\Services\GradeReleaseService;
use App\Services\StudentDocumentService;
use App\Services\StudentHoldService;
use App\Services\StudentScheduleService;
use App\Services\StudentTermEnrollmentStateService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Schema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Get the authenticated student\'s authoritative current-term enrollment state, progress stepper, active blockers, active holds count, clearance status, document compliance summary, upcoming classes, and unread notifications count. Strictly self-scoped.')]
#[IsReadOnly]
final class GetStudentDashboardSummaryTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private ?StudentTermEnrollmentStateService $stateService = null,
        private ?StudentHoldService $holds = null,
        private ?GradeReleaseService $gradeRelease = null,
        private ?StudentDocumentService $documents = null,
        private ?StudentScheduleService $schedules = null,
        private ?GeneralSettingsService $settings = null,
    ) {
        $this->stateService ??= app(StudentTermEnrollmentStateService::class);
        $this->holds ??= app(StudentHoldService::class);
        $this->gradeRelease ??= app(GradeReleaseService::class);
        $this->documents ??= app(StudentDocumentService::class);
        $this->schedules ??= app(StudentScheduleService::class);
        $this->settings ??= app(GeneralSettingsService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForStudent();
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireRead($request);
        if (! $user->isStudentRole()) {
            throw new AuthorizationException('This tool is restricted to students.');
        }

        $student = $this->resolveStudentForCaller($user);
        $state = $this->stateService->resolve($student);

        $schoolYear = GeneralSettingsService::normalizeSchoolYear($this->settings->getCurrentSchoolYearString());
        $semester = $this->settings->getCurrentSemester();

        $activeHoldsCount = $this->holds->activeHoldsForStudent((int) $student->id)->count();

        $clearance = GradeReleaseClearance::query()
            ->where('student_id', $student->id)
            ->whereIn('school_year', $this->gradeRelease->yearVariants($schoolYear))
            ->where('semester', $semester)
            ->latest('id')
            ->first();

        $docSummary = $this->documents->rowSummaryFor($student);
        $schedule = $this->schedules->build($student);

        $upcomingClasses = array_map(
            static fn (array $class): array => [
                'class_id' => $class['id'],
                'subject_code' => $class['subject_code'],
                'subject_title' => $class['subject_title'],
                'section' => $class['section'],
                'faculty_name' => $class['faculty_name'],
                'delivery_mode' => $class['delivery_mode'],
                'schedules' => $class['schedules'],
            ],
            $schedule['classes'],
        );

        $unreadNotificationsCount = Schema::hasTable('notifications')
            ? $user->unreadNotifications()->count()
            : 0;

        return Response::structured([
            'student' => [
                'id' => $student->id,
                'student_number' => (string) $student->student_id,
                'name' => $student->full_name,
                'course' => $student->Course?->code,
                'year_level' => $student->academic_year,
                'status' => $student->status?->value ?? (string) $student->status,
            ],
            'term_state' => $state,
            'active_holds_count' => $activeHoldsCount,
            'clearance_status' => [
                'school_year' => $schoolYear,
                'semester' => $semester,
                'student_clearance_flag' => $student->clearance_status,
                'requires_clearance' => $this->gradeRelease->requiresClearance(),
                'is_cleared' => $clearance ? (bool) $clearance->is_cleared : null,
                'remarks' => $clearance?->remarks,
                'can_view_grades_for_period' => $this->gradeRelease->canViewPeriod($student, $schoolYear, $semester),
            ],
            'document_compliance' => [
                'required_total' => $docSummary['required_total'],
                'compliant_count' => $docSummary['compliant_count'],
                'verified_count' => $docSummary['verified_count'],
                'physical_count' => $docSummary['physical_count'],
                'waived_count' => $docSummary['waived_count'],
                'uploaded_count' => $docSummary['uploaded_count'],
                'pending_review_count' => $docSummary['pending_review_count'],
                'rejected_count' => $docSummary['rejected_count'],
                'missing_count' => $docSummary['missing_count'],
                'compliance_percent' => $docSummary['compliance_percent'],
                'is_complete' => $docSummary['is_complete'],
            ],
            'upcoming_classes' => $upcomingClasses,
            'unread_notifications_count' => $unreadNotificationsCount,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
