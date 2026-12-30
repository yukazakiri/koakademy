<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Services\Audit\SensitiveAccess;
use App\Services\StudentScheduleService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Get the current schedule and detected schedule conflicts for a student in the selected school (students automatically resolve their own schedule).')]
#[IsReadOnly]
final class GetStudentScheduleTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(private ?StudentScheduleService $schedules = null)
    {
        $this->schedules ??= app(StudentScheduleService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForPersonas(admin: true, student: true, adminAnyPermission: 'View:Student');
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireRead($request);

        if (! $user->isStudentRole()) {
            if (! $user->isMcpAdmin()) {
                throw new AuthorizationException('You are not permitted to view student schedules.');
            }

            $this->authorizeBeforeStudentResolve($user, 'View:Student', 'You are not permitted to view student schedules.');
            $validated = $request->validate(['student_id' => ['required', 'integer', 'min:1']]);
            $studentId = (int) $validated['student_id'];
        } else {
            $validated = $request->validate(['student_id' => ['nullable', 'integer', 'min:1']]);
            $studentId = isset($validated['student_id']) ? (int) $validated['student_id'] : null;
        }

        $student = $this->resolveStudentForCaller($user, $studentId);
        $schedule = $this->schedules->build($student);

        SensitiveAccess::record($user, 'student_schedule_viewed', $student, ['tool_name' => 'get-student-schedule-tool']);

        return Response::structured([
            'student' => [
                'id' => $student->id,
                'student_number' => (string) $student->student_id,
                'name' => $student->full_name,
            ],
            ...$schedule,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'student_id' => $schema->integer()->min(1)->description('The internal student ID. Optional for student callers (defaults to their own schedule).'),
        ];
    }
}
