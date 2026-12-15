<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Services\EnrollmentPeriodService;
use App\Services\EnrollmentPipelineService;
use App\Services\GeneralSettingsService;
use App\Services\GradeReleaseService;
use App\Services\GradingSystemService;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('admin-policy-snapshot')]
#[Uri('school://policies/active')]
#[MimeType('application/json')]
#[Description('Read-only snapshot of active institutional policies: academic period, enrollment pipeline & add/drop windows, grading scale, grade-release gates, scheduling policy, and MCP governance switches. Restricted to administrators.')]
final class AdminPolicySnapshotResource extends Resource
{
    use AuthorizesMcpRequests;

    public function __construct(
        private ?GeneralSettingsService $settings = null,
        private ?EnrollmentPipelineService $pipeline = null,
        private ?EnrollmentPeriodService $periodService = null,
        private ?GradingSystemService $gradingSystem = null,
        private ?GradeReleaseService $gradeRelease = null,
    ) {
        $this->settings ??= app(GeneralSettingsService::class);
        $this->pipeline ??= app(EnrollmentPipelineService::class);
        $this->periodService ??= app(EnrollmentPeriodService::class);
        $this->gradingSystem ??= app(GradingSystemService::class);
        $this->gradeRelease ??= app(GradeReleaseService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin();
    }

    public function handle(Request $request): Response
    {
        $this->requireAdmin($request);
        $school = $this->school();
        $schoolYear = $this->settings->getCurrentSchoolYearString();
        $semester = $this->settings->getCurrentSemester();

        $payload = [
            'generated_at' => now()->toIso8601String(),
            'school' => [
                'id' => $school->id,
                'name' => $school->name,
                'code' => $school->code,
            ],
            'academic_period' => [
                'school_year' => $schoolYear,
                'semester' => $semester,
                'enrollment_window' => $this->periodService->describe($schoolYear, $semester),
            ],
            'enrollment_pipeline' => [
                'pending_status' => $this->pipeline->getPendingStatus(),
                'cashier_verified_status' => $this->pipeline->getCashierVerifiedStatus(),
                'enrolled_statuses' => $this->pipeline->getEnrolledStatuses(),
                'steps' => $this->pipeline->getSteps(),
            ],
            'grading_policy' => $this->gradingSystem->getConfig(),
            'grade_release_policy' => [
                'requires_publish' => $this->gradeRelease->requiresPublish(),
                'requires_clearance' => $this->gradeRelease->requiresClearance(),
            ],
            'scheduling_policy' => $this->settings->getSchedulingConfig(),
            'mcp_governance' => [
                'mcp_enabled' => $this->settings->isMcpEnabled(),
                'mcp_write_enabled' => $this->settings->isMcpWriteEnabled(),
                'mcp_student_self_service_enabled' => $this->settings->isMcpStudentSelfServiceEnabled(),
            ],
        ];

        return Response::text(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
