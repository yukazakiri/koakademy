<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Enums\CredentialRequestStatus;
use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Student;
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

#[Description('List student credential requests (TOR, Diploma, Good Moral, COE, Honorable Dismissal) with clearance status, or advance request status with registrar notes, pickup instructions, and OR number.')]
#[IsIdempotent]
final class ManageCredentialRequestTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(private ?StudentCredentialRequestService $service = null)
    {
        $this->service ??= app(StudentCredentialRequestService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin(['ViewAny:Student', 'ViewAny:StudentEnrollment', 'Update:Student', 'Update:StudentEnrollment']);
    }

    public function handle(Request $request): ResponseFactory
    {
        $action = mb_strtolower((string) $request->get('action', 'list'));

        if ($action === 'list') {
            $user = $this->requireAdmin($request);
            $this->requireAnyPermission(
                $user,
                ['ViewAny:Student', 'ViewAny:StudentEnrollment'],
                'You are not permitted to view credential requests.'
            );
            $school = $this->school();

            $validated = $request->validate([
                'status' => ['nullable', 'string', 'max:40'],
                'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            ]);

            $schoolStudentIds = Student::query()->withoutSchoolScope()->where('school_id', $school->id)->select('id');
            $query = StudentCredentialRequest::query()
                ->whereIn('student_id', $schoolStudentIds)
                ->with(['student.Course', 'reviewer:id,name', 'user:id,name']);

            if (filled($validated['status'] ?? null) && $validated['status'] !== 'all') {
                $query->where('status', (string) $validated['status']);
            }

            $items = $query->latest('id')->limit((int) ($validated['limit'] ?? 25))->get()
                ->map(fn (StudentCredentialRequest $r): array => $this->service->serializeForAdmin($r))
                ->values()
                ->all();

            return Response::structured([
                'action' => 'list',
                'count' => count($items),
                'requests' => $items,
            ]);
        }

        $user = $this->requireAdminWrite($request);
        $this->requireAnyPermission(
            $user,
            ['Update:Student', 'Update:StudentEnrollment'],
            'You are not permitted to update student credential requests.'
        );

        if ($action !== 'update_status') {
            return Response::structured(['error' => true, 'message' => "Unsupported action '{$action}'."]);
        }

        $school = $this->school(forMutation: true);

        $statusValues = array_map(static fn (CredentialRequestStatus $s): string => $s->value, CredentialRequestStatus::cases());
        $validated = $request->validate([
            'request_id' => ['required', 'integer', 'min:1'],
            'status' => ['required', 'string', Rule::in($statusValues)],
            'registrar_notes' => ['nullable', 'string', 'max:1000'],
            'pickup_instructions' => ['nullable', 'string', 'max:1000'],
            'or_number' => ['nullable', 'string', 'max:80'],
            'fee_amount' => ['nullable', 'numeric', 'min:0'],
            'expected_release_at' => ['nullable', 'date'],
            'confirm' => ['nullable', 'boolean'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        $schoolStudentIds = Student::query()->withoutSchoolScope()->where('school_id', $school->id)->select('id');
        $item = StudentCredentialRequest::query()
            ->whereIn('student_id', $schoolStudentIds)
            ->with(['student.Course', 'reviewer:id,name', 'user:id,name'])
            ->findOrFail((int) $validated['request_id']);

        $isTerminal = in_array($validated['status'], [CredentialRequestStatus::Released->value, CredentialRequestStatus::Rejected->value], true);
        if ($isTerminal && ! (bool) ($validated['confirm'] ?? false)) {
            return Response::structured([
                'action' => 'update_status_preview',
                'requires_confirmation' => true,
                'message' => 'Re-run with confirm=true to mark this credential request as '.$validated['status'].'.',
                'request' => $this->service->serializeForAdmin($item),
                'clearance' => $item->student ? $this->service->clearanceSnapshot($item->student) : null,
            ]);
        }

        $cacheKey = "mcp:cred_req:update:{$school->id}:{$validated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $updated = $this->service->updateByStaff($item, $user, $validated);

        $payload = [
            'success' => true,
            'action' => 'update_status',
            'replayed' => false,
            'request' => $this->service->serializeForAdmin($updated),
        ];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list', 'update_status'])->required()->description('Operation to perform.'),
            'request_id' => $schema->integer()->min(1)->description('Credential request ID (required for update_status).'),
            'status' => $schema->string()->description('Target status (pending, processing, ready_for_pickup, released, rejected, cancelled) or filter for list.'),
            'registrar_notes' => $schema->string()->max(1000)->description('Registrar notes for update_status.'),
            'pickup_instructions' => $schema->string()->max(1000)->description('Pickup or delivery instructions.'),
            'or_number' => $schema->string()->max(80)->description('Official receipt number.'),
            'fee_amount' => $schema->number()->description('Assessed document fee amount.'),
            'expected_release_at' => $schema->string()->description('Expected release date (YYYY-MM-DD).'),
            'confirm' => $schema->boolean()->description('Must be true when setting terminal status (released or rejected).'),
            'idempotency_key' => $schema->string()->min(1)->max(96)->description('Idempotency key for mutations.'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Max rows for list.'),
        ];
    }
}
