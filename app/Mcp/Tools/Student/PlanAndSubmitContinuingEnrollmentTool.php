<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Student;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Services\StudentContinuingEnrollmentService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Cache;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Preview eligible continuing-enrollment subjects and fees for the authenticated student, or submit a pending continuing enrollment request for Registrar/Admin review. Opt-in student self-service gated by mcp_student_self_service_enabled and mcp:student-action scope. Requires confirm=true and idempotency_key to submit.')]
#[IsIdempotent]
final class PlanAndSubmitContinuingEnrollmentTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(private ?StudentContinuingEnrollmentService $service = null)
    {
        $this->service ??= app(StudentContinuingEnrollmentService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForStudent(requireSelfService: true);
    }

    public function handle(Request $request): ResponseFactory
    {
        ['user' => $user, 'student' => $student] = $this->requireStudentSelfService($request);
        $school = $this->school(forMutation: true);

        $validated = $request->validate([
            'action' => ['required', 'string', 'in:preview,submit'],
            'subject_ids' => ['nullable', 'array', 'min:1', 'max:15'],
            'subject_ids.*' => ['integer', 'min:1'],
            'academic_year' => ['nullable', 'integer', 'between:1,6'],
            'remarks' => ['nullable', 'string', 'max:500'],
            'confirm' => ['nullable', 'boolean'],
            'idempotency_key' => ['nullable', 'string', 'min:1', 'max:96'],
        ]);

        if ($validated['action'] === 'preview') {
            $options = $this->service->options($student);

            return Response::structured([
                'action' => 'preview',
                'student_id' => $student->id,
                'options' => $options,
            ]);
        }

        $request->validate([
            'subject_ids' => ['required', 'array', 'min:1', 'max:15'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        $subjectIds = array_values(array_unique(array_map('intval', $validated['subject_ids'])));

        if (! (bool) ($validated['confirm'] ?? false)) {
            $options = $this->service->options($student);

            return Response::structured([
                'action' => 'submit_preview',
                'requires_confirmation' => true,
                'message' => 'Re-run with confirm=true to submit this pending continuing enrollment request for review.',
                'selected_subject_ids' => $subjectIds,
                'can_self_enroll' => (bool) ($options['can_self_enroll'] ?? false),
            ]);
        }

        $cacheKey = "mcp:student_enroll:{$school->id}:{$student->id}:{$validated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $submitted = $this->service->submit(
            student: $student,
            actor: $user,
            subjectIds: $subjectIds,
            academicYear: isset($validated['academic_year']) ? (int) $validated['academic_year'] : null,
            remarks: $validated['remarks'] ?? null,
        );

        $payload = [
            'success' => true,
            'action' => 'submit',
            'replayed' => false,
            'enrollment' => $submitted,
        ];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['preview', 'submit'])->required()->description('"preview" lists eligible subjects and fees; "submit" creates a pending continuing enrollment request.'),
            'subject_ids' => $schema->array()->items($schema->integer()->min(1))->description('Curriculum subject IDs to request (required for submit).'),
            'academic_year' => $schema->integer()->min(1)->max(6)->description('Optional target year level.'),
            'remarks' => $schema->string()->max(500)->description('Optional note to the Registrar.'),
            'confirm' => $schema->boolean()->description('Must be true to submit.'),
            'idempotency_key' => $schema->string()->min(1)->max(96)->description('Required idempotency key for submit.'),
        ];
    }
}
