<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Student;

use App\Enums\CredentialReleaseMethod;
use App\Enums\CredentialType;
use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\StudentCredentialRequest;
use App\Services\StudentCredentialRequestService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Submit a new credential request (TOR, Diploma, Good Moral, COE, etc.) or cancel a pending credential request belonging to the authenticated student. Opt-in student self-service gated by mcp_student_self_service_enabled and mcp:student-action scope.')]
#[IsIdempotent]
final class ManageMyCredentialRequestTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(private ?StudentCredentialRequestService $service = null)
    {
        $this->service ??= app(StudentCredentialRequestService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForStudent(requireSelfService: true);
    }

    public function handle(Request $request): ResponseFactory
    {
        ['user' => $user, 'student' => $student] = $this->requireStudentSelfService($request);
        $school = $this->school(forMutation: true);

        $typeValues = array_map(static fn (CredentialType $t): string => $t->value, CredentialType::cases());
        $releaseValues = array_map(static fn (CredentialReleaseMethod $m): string => $m->value, CredentialReleaseMethod::cases());

        $validated = $request->validate([
            'action' => ['required', 'string', 'in:submit,cancel'],
            'request_id' => ['nullable', 'integer', 'min:1'],
            'credential_type' => ['nullable', 'string', Rule::in($typeValues)],
            'copies' => ['nullable', 'integer', 'min:1', 'max:10'],
            'purpose' => ['nullable', 'string', 'min:3', 'max:500'],
            'release_method' => ['nullable', 'string', Rule::in($releaseValues)],
            'student_notes' => ['nullable', 'string', 'max:1000'],
            'confirm' => ['nullable', 'boolean'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        if ($validated['action'] === 'submit') {
            $request->validate([
                'credential_type' => ['required', 'string', Rule::in($typeValues)],
                'purpose' => ['required', 'string', 'min:3', 'max:500'],
            ]);

            if (! (bool) ($validated['confirm'] ?? false)) {
                return Response::structured([
                    'action' => 'submit_preview',
                    'requires_confirmation' => true,
                    'message' => 'Re-run with confirm=true to submit this credential request.',
                    'credential_type' => $validated['credential_type'],
                    'copies' => (int) ($validated['copies'] ?? 1),
                    'purpose' => mb_trim((string) $validated['purpose']),
                    'clearance' => $this->service->clearanceSnapshot($student),
                ]);
            }

            $cacheKey = "mcp:student_cred:submit:{$school->id}:{$student->id}:{$validated['idempotency_key']}";
            if (($cached = Cache::get($cacheKey)) !== null) {
                return Response::structured([...$cached, 'replayed' => true]);
            }

            $created = $this->service->submit($student, $user, [
                'credential_type' => (string) $validated['credential_type'],
                'copies' => (int) ($validated['copies'] ?? 1),
                'purpose' => mb_trim((string) $validated['purpose']),
                'release_method' => $validated['release_method'] ?? null,
                'student_notes' => $validated['student_notes'] ?? null,
            ]);

            $payload = [
                'success' => true,
                'action' => 'submit',
                'replayed' => false,
                'request' => $this->service->serializeForStudent($created),
            ];
            Cache::put($cacheKey, $payload, now()->addHours(24));

            return Response::structured($payload);
        }

        $request->validate(['request_id' => ['required', 'integer', 'min:1']]);
        $item = StudentCredentialRequest::query()
            ->where('student_id', $student->id)
            ->findOrFail((int) $validated['request_id']);

        if (! (bool) ($validated['confirm'] ?? false)) {
            return Response::structured([
                'action' => 'cancel_preview',
                'requires_confirmation' => true,
                'message' => 'Re-run with confirm=true to cancel this pending credential request.',
                'request' => $this->service->serializeForStudent($item),
            ]);
        }

        $cacheKey = "mcp:student_cred:cancel:{$school->id}:{$student->id}:{$validated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $cancelled = $this->service->cancel($item, $user);

        $payload = [
            'success' => true,
            'action' => 'cancel',
            'replayed' => false,
            'request' => $this->service->serializeForStudent($cancelled),
        ];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['submit', 'cancel'])->required()->description('Submit a new request or cancel a pending request.'),
            'request_id' => $schema->integer()->min(1)->description('Credential request ID to cancel.'),
            'credential_type' => $schema->string()->description('Credential type code from get-student-credential-requests-tool catalog.'),
            'copies' => $schema->integer()->min(1)->max(10)->description('Number of copies (1–10). Defaults to 1.'),
            'purpose' => $schema->string()->min(3)->max(500)->description('Purpose of the credential request.'),
            'release_method' => $schema->string()->description('Preferred release method (e.g. campus_pickup).'),
            'student_notes' => $schema->string()->max(1000)->description('Optional notes for the Registrar.'),
            'confirm' => $schema->boolean()->description('Must be true to commit submit or cancel.'),
            'idempotency_key' => $schema->string()->min(1)->max(96)->required()->description('Unique key for safe replay.'),
        ];
    }
}
