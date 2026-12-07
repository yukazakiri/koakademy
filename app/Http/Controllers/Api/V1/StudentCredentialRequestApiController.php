<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\CredentialReleaseMethod;
use App\Enums\CredentialType;
use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Models\StudentCredentialRequest;
use App\Models\User;
use App\Services\StudentCredentialRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class StudentCredentialRequestApiController extends Controller
{
    public function __construct(
        private readonly StudentCredentialRequestService $service,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403, 'Student access is required.');

        $student = $this->service->resolveStudentForUser($user);
        if (! $student instanceof Student) {
            return response()->json([
                'error' => true,
                'message' => 'Student record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        return response()->json([
            'data' => $this->service->buildStudentPayload($student),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403, 'Student access is required.');

        $student = $this->service->resolveStudentForUser($user);
        if (! $student instanceof Student) {
            return response()->json([
                'error' => true,
                'message' => 'Student record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $validated = $request->validate([
            'credential_type' => ['required', 'string', Rule::enum(CredentialType::class)],
            'copies' => ['nullable', 'integer', 'min:1', 'max:10'],
            'purpose' => ['required', 'string', 'min:3', 'max:255'],
            'release_method' => ['nullable', 'string', Rule::enum(CredentialReleaseMethod::class)],
            'student_notes' => ['nullable', 'string', 'max:1500'],
        ]);

        $created = $this->service->submit($student, $user, $validated);

        return response()->json([
            'message' => sprintf(
                'Credential request %s submitted to the Office of the Registrar.',
                $created->reference_number,
            ),
            'created_request' => $this->service->serializeForStudent($created),
            'data' => $this->service->buildStudentPayload($student),
        ], 201);
    }

    public function destroy(Request $request, int $credentialRequest): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403, 'Student access is required.');

        $student = $this->service->resolveStudentForUser($user);
        if (! $student instanceof Student) {
            return response()->json([
                'error' => true,
                'message' => 'Student record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $record = StudentCredentialRequest::withoutSchoolScope()->find($credentialRequest);
        if (! $record instanceof StudentCredentialRequest) {
            return response()->json([
                'error' => true,
                'message' => 'Credential request not found.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $isOwner = (int) $record->student_id === (int) $student->id
            || ($record->user_id !== null && (int) $record->user_id === (int) $user->id);
        abort_unless($isOwner, 403, 'You can only cancel your own credential requests.');

        if (! $record->status->canStudentCancel()) {
            return response()->json([
                'error' => true,
                'message' => 'Only pending credential requests can be cancelled.',
                'code' => 'REQUEST_LOCKED',
            ], 409);
        }

        $cancelled = $this->service->cancel($record, $user);

        return response()->json([
            'message' => sprintf('Credential request %s has been cancelled.', $cancelled->reference_number),
            'request' => $this->service->serializeForStudent($cancelled),
            'data' => $this->service->buildStudentPayload($student),
        ]);
    }
}
