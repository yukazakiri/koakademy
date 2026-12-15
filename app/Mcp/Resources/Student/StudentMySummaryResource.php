<?php

declare(strict_types=1);

namespace App\Mcp\Resources\Student;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Services\StudentHoldService;
use App\Services\StudentTermEnrollmentStateService;
use Illuminate\Auth\Access\AuthorizationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('student-my-summary')]
#[Uri('student://my-summary')]
#[MimeType('application/json')]
#[Description('Compact read-only summary of the authenticated student\'s profile, current-term enrollment state, and active holds count. Strictly self-scoped.')]
final class StudentMySummaryResource extends Resource
{
    use AuthorizesMcpRequests;

    public function __construct(
        private ?StudentTermEnrollmentStateService $stateService = null,
        private ?StudentHoldService $holdService = null,
    ) {
        $this->stateService ??= app(StudentTermEnrollmentStateService::class);
        $this->holdService ??= app(StudentHoldService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForStudent();
    }

    public function handle(Request $request): Response
    {
        $user = $this->requireRead($request);
        if (! $user->isStudentRole()) {
            throw new AuthorizationException('This resource is restricted to students.');
        }

        $student = $this->resolveStudentForCaller($user);
        $school = $this->school();
        $state = $this->stateService->resolve($student);
        $activeHoldsCount = $this->holdService->activeHoldsForStudent((int) $student->id)->count();

        return Response::text(json_encode([
            'student' => [
                'id' => $student->id,
                'student_number' => (string) $student->student_id,
                'name' => $student->full_name,
                'course' => $student->Course?->code,
                'year_level' => $student->academic_year,
                'status' => $student->status?->value ?? (string) $student->status,
            ],
            'school' => [
                'id' => $school->id,
                'name' => $school->name,
                'code' => $school->code,
            ],
            'term_state' => $state['state'] ?? null,
            'current_term' => $state['current_term'] ?? null,
            'can_self_enroll' => (bool) ($state['can_self_enroll'] ?? false),
            'active_holds_count' => $activeHoldsCount,
            'blockers' => $state['blockers'] ?? [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
