<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Faculty;
use App\Models\Student;
use App\Services\StudentChecklistService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Investigate and analyze a student\'s complete curriculum checklist, grades, earned units, GWA, remaining deficiencies, failed retakes, and prerequisite blockers.')]
#[IsReadOnly]
final class GetStudentChecklistTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private ?StudentChecklistService $checklistService = null,
    ) {
        $this->checklistService ??= app(StudentChecklistService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForPersonas(admin: true, faculty: true, student: true, adminAnyPermission: 'View:Student');
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireRead($request);
        $studentId = $request->get('student_id') !== null ? (int) $request->get('student_id') : null;

        $facultyCaller = null;
        if ($user->isFaculty()) {
            $facultyCaller = $this->resolveFacultyForCaller($user, $this->school());
            if (! $facultyCaller instanceof Faculty) {
                throw new AuthorizationException('No faculty profile is associated with your account in this school.');
            }
        } elseif (! $user->isStudentRole()) {
            if (! $user->isMcpAdmin()) {
                throw new AuthorizationException('You are not permitted to view student curriculum checklists.');
            }

            $this->authorizeBeforeStudentResolve($user, 'View:Student', 'You are not permitted to view student curriculum checklists.');
        }

        if ($facultyCaller instanceof Faculty) {
            if ($studentId === null) {
                throw new InvalidArgumentException('A student_id is required.');
            }

            $student = $this->resolveSchoolStudent($studentId, withTrashed: false, school: $this->school());

            if (! $student instanceof Student || ! $this->facultyTeachesStudent($facultyCaller, $student, $this->school())) {
                throw new AuthorizationException('Faculty members may only view curriculum progress for students enrolled in their assigned classes.');
            }
        } else {
            $student = $this->resolveStudentForCaller($user, $studentId);
        }

        $options = [
            'year_level' => $request->get('year_level') ? (int) $request->get('year_level') : null,
            'semester' => $request->get('semester') ? (int) $request->get('semester') : null,
            'status' => $request->get('status') ? (string) $request->get('status') : null,
        ];

        $analysis = $this->checklistService->analyze($student, $options, studentView: $user->isStudentRole() || $user->isFaculty());

        return Response::structured($analysis);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'student_id' => $schema->integer()->min(1)->description('The student database ID, or an unpadded numeric student number. Optional for student callers.'),
            'year_level' => $schema->integer()->min(1)->max(6)->description('Optional filter by curriculum year level (1 to 5).'),
            'semester' => $schema->integer()->enum([1, 2, 3])->description('Optional filter by semester (1, 2, or 3).'),
            'status' => $schema->string()->enum(['all', 'completed', 'in_progress', 'failed', 'deficient'])->description('Optional filter by subject checklist status.'),
        ];
    }
}
