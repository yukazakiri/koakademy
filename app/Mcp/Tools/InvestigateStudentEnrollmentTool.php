<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Student;
use App\Services\Audit\SensitiveAccess;
use App\Services\StudentInvestigationService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Investigate a student\'s enrollment records for mistakes, policy violations, prerequisite gaps, duplicate enrollments, schedule clashes, orphaned records, or unit overloads.')]
#[IsReadOnly]
final class InvestigateStudentEnrollmentTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private ?StudentInvestigationService $investigationService = null,
    ) {
        $this->investigationService ??= app(StudentInvestigationService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin('View:StudentEnrollment');
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireAdmin($request);
        $this->requirePermission($user, 'View:StudentEnrollment', 'You are not permitted to investigate student enrollment records.');

        $studentId = $request->get('student_id');
        if (blank($studentId)) {
            return Response::structured(['error' => true, 'message' => 'student_id is required for investigation.']);
        }

        $student = $this->resolveSchoolStudent((string) $studentId, withTrashed: true);
        if (! $student instanceof Student) {
            return Response::structured(['error' => true, 'message' => "Student '{$studentId}' not found."]);
        }

        $schoolYear = $request->get('school_year') ? (string) $request->get('school_year') : null;
        $semester = $request->get('semester') ? (int) $request->get('semester') : null;

        $report = $this->investigationService->investigateEnrollment($student, $schoolYear, $semester);

        SensitiveAccess::record($user, 'student_enrollment_viewed', $student, ['tool_name' => 'investigate-student-enrollment-tool']);

        return Response::structured($report);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'student_id' => $schema->string()
                ->required()
                ->description('Student database ID or student number to investigate.'),
            'school_year' => $schema->string()
                ->description('Optional school year (e.g. "2025 - 2026") to limit scope.'),
            'semester' => $schema->integer()
                ->enum([1, 2, 3])
                ->description('Optional semester (1, 2, or 3) to limit scope.'),
        ];
    }
}
