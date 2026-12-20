<?php

declare(strict_types=1);

namespace App\Mcp\Servers;

use App\Mcp\Methods\AuthorizedCallTool;
use App\Mcp\Methods\AuthorizedGetPrompt;
use App\Mcp\Methods\AuthorizedReadResource;
use App\Mcp\ModuleMcpRegistry;
use App\Mcp\Prompts\Admin\ChedDataQualityAuditPrompt;
use App\Mcp\Prompts\Admin\FinancialReconciliationPrompt;
use App\Mcp\Prompts\Admin\GradeReleaseReadinessAuditPrompt;
use App\Mcp\Prompts\Admin\ScheduleConflictResolutionPrompt;
use App\Mcp\Prompts\Admin\TriagePendingOperationsPrompt;
use App\Mcp\Prompts\Faculty\FacultyAtRiskInterventionPrompt;
use App\Mcp\Prompts\Faculty\FacultyGradingWorkflowPrompt;
use App\Mcp\Prompts\Student\StudentAcademicAdvisorPrompt;
use App\Mcp\Resources\AdminPolicySnapshotResource;
use App\Mcp\Resources\Apps\AdminApprovalQueueApp;
use App\Mcp\Resources\Apps\ExecutiveAnalyticsApp;
use App\Mcp\Resources\Apps\FinanceAnalyticsApp;
use App\Mcp\Resources\Apps\SchedulingUtilizationApp;
use App\Mcp\Resources\Faculty\FacultyMyClassesResource;
use App\Mcp\Resources\SchoolAnalyticsSnapshotResource;
use App\Mcp\Resources\Student\StudentMySummaryResource;
use App\Mcp\Tools\Admin\AuditAndConfirmStagedImportTool;
use App\Mcp\Tools\Admin\ListAdminActionQueuesTool;
use App\Mcp\Tools\Admin\ManageCredentialRequestTool;
use App\Mcp\Tools\Admin\ManageEnrollmentLoadChangeTool;
use App\Mcp\Tools\Admin\ManageGradeReleaseTool;
use App\Mcp\Tools\Admin\ManageHelpTicketTool;
use App\Mcp\Tools\Admin\ManageStudentDocumentReviewTool;
use App\Mcp\Tools\Admin\ManageStudentHoldsTool;
use App\Mcp\Tools\Admin\ManageTuitionUpdateRequestTool;
use App\Mcp\Tools\Admin\PreviewAndApplyTuitionAdjustmentBatchTool;
use App\Mcp\Tools\Admin\PreviewAndMergeDuplicateStudentsTool;
use App\Mcp\Tools\Admin\QueryAuditLogsTool;
use App\Mcp\Tools\Admin\ResolveScheduleConflictTool;
use App\Mcp\Tools\AdvanceEnrollmentStepTool;
use App\Mcp\Tools\Analytics\GetCampusAnalyticsTool;
use App\Mcp\Tools\Analytics\GetConsolidatedMultiSchoolReportTool;
use App\Mcp\Tools\Analytics\GetFinanceAnalyticsReportTool;
use App\Mcp\Tools\Analytics\GetRegistrarAnalyticsTool;
use App\Mcp\Tools\Analytics\GetSchedulingAnalyticsTool;
use App\Mcp\Tools\ApplyApprovedCurriculumImportTool;
use App\Mcp\Tools\DropStudentSubjectEnrollmentTool;
use App\Mcp\Tools\EnrollStudentSubjectTool;
use App\Mcp\Tools\Faculty\EncodeAndSubmitClassGradesTool;
use App\Mcp\Tools\Faculty\GetClassAttendanceSummaryTool;
use App\Mcp\Tools\Faculty\GetClassGradesOverviewTool;
use App\Mcp\Tools\Faculty\GetClassPostsAndSubmissionsTool;
use App\Mcp\Tools\Faculty\GetClassRosterTool;
use App\Mcp\Tools\Faculty\GetFacultyAtRiskStudentsTool;
use App\Mcp\Tools\Faculty\GetFacultyDeadlinesTool;
use App\Mcp\Tools\Faculty\GetMyAssignedClassesTool;
use App\Mcp\Tools\Faculty\GradeAssignmentSubmissionTool;
use App\Mcp\Tools\Faculty\ManageClassPostTool;
use App\Mcp\Tools\Faculty\RecordClassAttendanceSessionTool;
use App\Mcp\Tools\GetAvailableSubjectsTool;
use App\Mcp\Tools\GetCourseCurriculumTool;
use App\Mcp\Tools\GetEnrollmentAuditTrailTool;
use App\Mcp\Tools\GetEnrollmentStatusTool;
use App\Mcp\Tools\GetMyContextTool;
use App\Mcp\Tools\GetSchoolDetailsTool;
use App\Mcp\Tools\GetSchoolMetricsTool;
use App\Mcp\Tools\GetStatementOfAccountTool;
use App\Mcp\Tools\GetStudentChecklistTool;
use App\Mcp\Tools\GetStudentFinancialSummaryTool;
use App\Mcp\Tools\GetStudentProfileTool;
use App\Mcp\Tools\GetStudentScheduleTool;
use App\Mcp\Tools\GetStudentSubjectEnrollmentsTool;
use App\Mcp\Tools\InspectCurriculumImportTool;
use App\Mcp\Tools\InvestigateStudentEnrollmentTool;
use App\Mcp\Tools\InvestigateStudentFinancesTool;
use App\Mcp\Tools\ListAcademicOfferingsTool;
use App\Mcp\Tools\ListPendingEnrollmentsTool;
use App\Mcp\Tools\ListStudentEnrollmentsTool;
use App\Mcp\Tools\ManageClassScheduleTool;
use App\Mcp\Tools\ManageCurriculumProgramTool;
use App\Mcp\Tools\ManageCurriculumSubjectTool;
use App\Mcp\Tools\ManageEnrollmentTool;
use App\Mcp\Tools\ManageRoomTool;
use App\Mcp\Tools\ManageStudentTool;
use App\Mcp\Tools\ManageSubjectEnrollmentTool;
use App\Mcp\Tools\QueryTimetableScheduleTool;
use App\Mcp\Tools\SearchFacultyTool;
use App\Mcp\Tools\SearchStudentsTool;
use App\Mcp\Tools\Student\GetStudentAttendanceTool;
use App\Mcp\Tools\Student\GetStudentClassPostsAndAssignmentsTool;
use App\Mcp\Tools\Student\GetStudentCredentialRequestsTool;
use App\Mcp\Tools\Student\GetStudentDashboardSummaryTool;
use App\Mcp\Tools\Student\GetStudentDocumentsStatusTool;
use App\Mcp\Tools\Student\GetStudentHoldsAndClearancesTool;
use App\Mcp\Tools\Student\GetStudentTuitionUpdateRequestsTool;
use App\Mcp\Tools\Student\ListCampusEventsTool;
use App\Mcp\Tools\Student\ListMyHelpTicketsTool;
use App\Mcp\Tools\Student\ManageMyCredentialRequestTool;
use App\Mcp\Tools\Student\ManageMyHelpTicketTool;
use App\Mcp\Tools\Student\PlanAndSubmitContinuingEnrollmentTool;
use App\Mcp\Tools\Student\ToggleCampusEventRsvpTool;
use App\Mcp\Tools\TransferStudentSectionTool;
use App\Mcp\Tools\UpdateEnrollmentRemarksTool;
use App\Mcp\Tools\UpdateSubjectEnrollmentGradeTool;
use App\Mcp\Tools\VerifyEnrollmentRequirementTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tools\ToolSearch;
use ReflectionClass;

#[Name('KoAkademy')]
#[Version('2.0.0')]
#[Instructions(<<<'MARKDOWN'
    KoAkademy exposes persona-scoped, school-isolated academic administration, faculty, and student capabilities to AI clients.

    1. Always call `get-my-context-tool` first to inspect the authenticated account's persona (`admin`, `faculty`, or `student`), selected school, academic period, and active token capabilities (`can_write`, `can_student_action`).
    2. Every tool operates strictly within the caller's authorized school. Department heads and program chairs are pinned to their assigned department; faculty are restricted to their own assigned classes; students are strictly self-scoped and read-only by default.
    3. Never fabricate or extrapolate student, grade, enrollment, financial, or analytics numbers. Report unavailable metrics transparently.
    4. High-impact administrative, faculty grading, and opt-in student self-service mutations enforce preview-before-commit: always run the read-only `preview` / `suggest` / `inspect` action first, present exact counts/deltas/blockers, and only commit after explicit user confirmation with `confirm=true` and an `idempotency_key`.
    5. Student medical records are intentionally excluded from MCP and must never be requested or inferred.
    6. When a tool denies access, explain that the connected account lacks the required permission or scope rather than probing other schools or accounts.
    MARKDOWN)]
final class KoAkademyServer extends Server
{
    public int $maxPaginationLength = 250;

    public int $defaultPaginationLength = 250;

    /** @var array<int|string, Server\Tool|class-string<Server\Tool>|array<int, Server\Tool|class-string<Server\Tool>>> */
    protected array $tools = [
        // Core & Shared Context
        GetMyContextTool::class,
        GetSchoolDetailsTool::class,
        GetCourseCurriculumTool::class,
        GetStudentProfileTool::class,
        GetStudentScheduleTool::class,
        GetStudentChecklistTool::class,
        GetAvailableSubjectsTool::class,
        GetStudentSubjectEnrollmentsTool::class,
        ListStudentEnrollmentsTool::class,
        GetStatementOfAccountTool::class,
        GetStudentFinancialSummaryTool::class,

        // Admin-Only Institutional Analytics
        GetSchoolMetricsTool::class,
        GetCampusAnalyticsTool::class,
        GetRegistrarAnalyticsTool::class,
        GetFinanceAnalyticsReportTool::class,
        GetSchedulingAnalyticsTool::class,
        GetConsolidatedMultiSchoolReportTool::class,

        // Admin Operations, Triage & Governance
        ListAdminActionQueuesTool::class,
        ManageStudentHoldsTool::class,
        ManageGradeReleaseTool::class,
        ManageTuitionUpdateRequestTool::class,
        PreviewAndApplyTuitionAdjustmentBatchTool::class,
        ManageEnrollmentLoadChangeTool::class,
        ManageStudentDocumentReviewTool::class,
        ManageCredentialRequestTool::class,
        ResolveScheduleConflictTool::class,
        PreviewAndMergeDuplicateStudentsTool::class,
        AuditAndConfirmStagedImportTool::class,
        ManageHelpTicketTool::class,
        QueryAuditLogsTool::class,

        // Core Admin Student, Enrollment, Curriculum & Scheduling Tools
        SearchStudentsTool::class,
        SearchFacultyTool::class,
        GetEnrollmentStatusTool::class,
        ListPendingEnrollmentsTool::class,
        GetEnrollmentAuditTrailTool::class,
        InspectCurriculumImportTool::class,
        ApplyApprovedCurriculumImportTool::class,
        ListAcademicOfferingsTool::class,
        AdvanceEnrollmentStepTool::class,
        VerifyEnrollmentRequirementTool::class,
        UpdateEnrollmentRemarksTool::class,
        EnrollStudentSubjectTool::class,
        UpdateSubjectEnrollmentGradeTool::class,
        DropStudentSubjectEnrollmentTool::class,
        TransferStudentSectionTool::class,
        QueryTimetableScheduleTool::class,
        ManageStudentTool::class,
        ManageCurriculumProgramTool::class,
        ManageCurriculumSubjectTool::class,
        ManageClassScheduleTool::class,
        ManageRoomTool::class,
        ManageEnrollmentTool::class,
        ManageSubjectEnrollmentTool::class,
        InvestigateStudentEnrollmentTool::class,
        InvestigateStudentFinancesTool::class,

        // Faculty Scoped Read Tools
        GetMyAssignedClassesTool::class,
        GetClassRosterTool::class,
        GetClassAttendanceSummaryTool::class,
        GetClassGradesOverviewTool::class,
        GetFacultyAtRiskStudentsTool::class,
        GetClassPostsAndSubmissionsTool::class,
        GetFacultyDeadlinesTool::class,

        // Faculty Scoped Write Tools
        RecordClassAttendanceSessionTool::class,
        ManageClassPostTool::class,
        GradeAssignmentSubmissionTool::class,
        EncodeAndSubmitClassGradesTool::class,

        // Student Self-Scoped Read Tools
        GetStudentDashboardSummaryTool::class,
        GetStudentAttendanceTool::class,
        GetStudentClassPostsAndAssignmentsTool::class,
        GetStudentHoldsAndClearancesTool::class,
        GetStudentDocumentsStatusTool::class,
        GetStudentCredentialRequestsTool::class,
        GetStudentTuitionUpdateRequestsTool::class,
        ListCampusEventsTool::class,
        ListMyHelpTicketsTool::class,

        // Student Opt-In Safe Self-Service Tools (mcp_student_self_service_enabled + mcp:student-action)
        PlanAndSubmitContinuingEnrollmentTool::class,
        ManageMyCredentialRequestTool::class,
        ManageMyHelpTicketTool::class,
        ToggleCampusEventRsvpTool::class,
    ];

    /** @var array<int, class-string<Server\Resource>> */
    protected array $resources = [
        SchoolAnalyticsSnapshotResource::class,
        AdminPolicySnapshotResource::class,
        FacultyMyClassesResource::class,
        StudentMySummaryResource::class,
        ExecutiveAnalyticsApp::class,
        FinanceAnalyticsApp::class,
        SchedulingUtilizationApp::class,
        AdminApprovalQueueApp::class,
    ];

    /** @var array<int, class-string<Server\Prompt>> */
    protected array $prompts = [
        TriagePendingOperationsPrompt::class,
        GradeReleaseReadinessAuditPrompt::class,
        FinancialReconciliationPrompt::class,
        ScheduleConflictResolutionPrompt::class,
        ChedDataQualityAuditPrompt::class,
        FacultyAtRiskInterventionPrompt::class,
        FacultyGradingWorkflowPrompt::class,
        StudentAcademicAdvisorPrompt::class,
    ];

    /**
     * @return list<class-string<Server\Tool>>
     */
    public static function coreTools(): array
    {
        $tools = (new ReflectionClass(self::class))->getDefaultProperties()['tools'] ?? [];

        return array_values(array_filter(
            is_array($tools) ? $tools : [],
            static fn (mixed $tool): bool => is_string($tool) && is_subclass_of($tool, Server\Tool::class),
        ));
    }

    /**
     * @return list<class-string<Server\Resource>>
     */
    public static function coreResources(): array
    {
        $resources = (new ReflectionClass(self::class))->getDefaultProperties()['resources'] ?? [];

        return array_values(array_filter(
            is_array($resources) ? $resources : [],
            static fn (mixed $resource): bool => is_string($resource) && is_subclass_of($resource, Server\Resource::class),
        ));
    }

    /**
     * @return list<class-string<Server\Prompt>>
     */
    public static function corePrompts(): array
    {
        $prompts = (new ReflectionClass(self::class))->getDefaultProperties()['prompts'] ?? [];

        return array_values(array_filter(
            is_array($prompts) ? $prompts : [],
            static fn (mixed $prompt): bool => is_string($prompt) && is_subclass_of($prompt, Server\Prompt::class),
        ));
    }

    public function createContext(): ServerContext
    {
        $context = parent::createContext();
        $moduleInstructions = app(ModuleMcpRegistry::class)->activeInstructions();

        if ($moduleInstructions !== []) {
            $context->instructions = mb_trim($context->instructions)."\n\n## Active Module Extensions\n".implode("\n", $moduleInstructions);
        }

        return $context;
    }

    protected function boot(): void
    {
        $this->addMethod('tools/call', AuthorizedCallTool::class);
        $this->addMethod('resources/read', AuthorizedReadResource::class);
        $this->addMethod('prompts/get', AuthorizedGetPrompt::class);

        $registry = app(ModuleMcpRegistry::class);

        $moduleTools = $registry->tools();
        if ($moduleTools !== []) {
            $this->tools[ToolSearch::class] = $moduleTools;
        }

        foreach ($registry->resources() as $resource) {
            $this->resources[] = $resource;
        }

        foreach ($registry->prompts() as $prompt) {
            $this->prompts[] = $prompt;
        }

        foreach ($registry->skills() as $skillPath) {
            $this->skills[] = $skillPath;
        }
    }
}
