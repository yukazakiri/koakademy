<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Student;
use App\Models\StudentHold;
use App\Services\StudentHoldService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Cache;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('List, place, release, or override student holds (registrar, finance, library, discipline) in the active school. Overriding an active hold requires confirm=true, reason, and idempotency_key.')]
#[IsDestructive]
#[IsIdempotent]
final class ManageStudentHoldsTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(private ?StudentHoldService $holds = null)
    {
        $this->holds ??= app(StudentHoldService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin(['View:Student', 'Update:Student']);
    }

    public function handle(Request $request): ResponseFactory
    {
        $action = mb_strtolower((string) $request->get('action', 'list'));

        if ($action === 'list') {
            $user = $this->requireAdmin($request);
            $this->requirePermission($user, 'View:Student', 'You are not permitted to view student holds.');
            $school = $this->school();

            $validated = $request->validate([
                'student_id' => ['nullable'],
                'status' => ['nullable', 'string', 'in:active,released,overridden,all'],
                'office' => ['nullable', 'string', 'max:40'],
                'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            ]);

            $schoolStudentIds = Student::query()->withoutSchoolScope()->where('school_id', $school->id)->select('id');
            $query = StudentHold::query()
                ->whereIn('student_id', $schoolStudentIds)
                ->with(['student:id,student_id,first_name,last_name', 'placedBy:id,name', 'releasedBy:id,name', 'overriddenBy:id,name']);

            if (filled($validated['student_id'] ?? null)) {
                $student = $this->resolveSchoolStudent($validated['student_id'], false, $school);
                if (! $student instanceof Student) {
                    throw new ModelNotFoundException('Student not found in the active school.');
                }
                $query->where('student_id', $student->id);
            }

            $status = (string) ($validated['status'] ?? 'active');
            if ($status !== 'all') {
                $query->where('status', $status);
            }

            if (filled($validated['office'] ?? null)) {
                $query->where('office', (string) $validated['office']);
            }

            $items = $query->orderByDesc('placed_at')->limit((int) ($validated['limit'] ?? 25))->get()
                ->map(fn (StudentHold $h): array => $this->serializeHold($h))
                ->values()
                ->all();

            return Response::structured([
                'action' => 'list',
                'count' => count($items),
                'holds' => $items,
            ]);
        }

        $user = $this->requireAdminWrite($request);
        $this->requirePermission($user, 'Update:Student', 'You are not permitted to manage student holds.');
        $school = $this->school(forMutation: true);

        return match ($action) {
            'place' => $this->place($request, $user, $school->id),
            'release' => $this->release($request, $user, $school->id),
            'override' => $this->override($request, $user, $school->id),
            default => Response::structured(['error' => true, 'message' => "Unsupported action '{$action}'."]),
        };
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list', 'place', 'release', 'override'])->required()->description('Operation to perform.'),
            'student_id' => $schema->string()->description('Student internal ID, student number, or name (required for place, optional filter for list).'),
            'hold_id' => $schema->integer()->min(1)->description('Hold ID (required for release or override).'),
            'office' => $schema->string()->description('Issuing office (registrar, finance, accounting, library, guidance, dean, osa, etc.).'),
            'hold_type' => $schema->string()->description('Hold category label (e.g. balance, missing_document, conduct).'),
            'severity' => $schema->string()->enum(['blocking', 'warning'])->description('Severity level. Defaults to blocking.'),
            'title' => $schema->string()->max(160)->description('Short title for the hold (required for place).'),
            'reason' => $schema->string()->max(1000)->description('Reason for placing, releasing, or overriding the hold.'),
            'blocks_enrollment' => $schema->boolean()->description('Whether this hold blocks enrollment. Defaults to true.'),
            'blocks_add_drop' => $schema->boolean()->description('Whether this hold blocks add/drop. Defaults to false.'),
            'blocks_grade_release' => $schema->boolean()->description('Whether this hold blocks grade release. Defaults to false.'),
            'status' => $schema->string()->enum(['active', 'released', 'overridden', 'all'])->description('Filter status for list.'),
            'confirm' => $schema->boolean()->description('Must be true to commit override (without confirm, returns preview).'),
            'idempotency_key' => $schema->string()->min(1)->max(96)->description('Idempotency key for safe mutation retries.'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Max rows for list.'),
        ];
    }

    private function place(Request $request, \App\Models\User $user, int $schoolId): ResponseFactory
    {
        $validated = $request->validate([
            'student_id' => ['required'],
            'title' => ['required', 'string', 'min:3', 'max:160'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'office' => ['nullable', 'string', 'max:40'],
            'hold_type' => ['nullable', 'string', 'max:40'],
            'severity' => ['nullable', 'string', 'in:blocking,warning'],
            'blocks_enrollment' => ['nullable', 'boolean'],
            'blocks_add_drop' => ['nullable', 'boolean'],
            'blocks_grade_release' => ['nullable', 'boolean'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        $cacheKey = "mcp:hold:place:{$schoolId}:{$validated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $student = $this->resolveSchoolStudent($validated['student_id']);
        if (! $student instanceof Student) {
            throw new ModelNotFoundException('Student not found in the active school.');
        }

        $hold = $this->holds->placeHold($student, $validated, $user);
        $hold->load(['student:id,student_id,first_name,last_name', 'placedBy:id,name']);

        $payload = [
            'success' => true,
            'action' => 'place',
            'replayed' => false,
            'hold' => $this->serializeHold($hold),
        ];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    private function release(Request $request, \App\Models\User $user, int $schoolId): ResponseFactory
    {
        $validated = $request->validate([
            'hold_id' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        $cacheKey = "mcp:hold:release:{$schoolId}:{$validated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $hold = $this->findSchoolHold((int) $validated['hold_id'], $schoolId);
        $released = $this->holds->releaseHold($hold, $user, $validated['reason'] ?? null);
        $released->load('student:id,student_id,first_name,last_name');

        $payload = [
            'success' => true,
            'action' => 'release',
            'replayed' => false,
            'hold' => $this->serializeHold($released),
        ];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    private function override(Request $request, \App\Models\User $user, int $schoolId): ResponseFactory
    {
        $validated = $request->validate([
            'hold_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'confirm' => ['nullable', 'boolean'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        $hold = $this->findSchoolHold((int) $validated['hold_id'], $schoolId);

        if (! (bool) ($validated['confirm'] ?? false)) {
            return Response::structured([
                'action' => 'override_preview',
                'requires_confirmation' => true,
                'message' => 'Re-run with confirm=true to override this active hold.',
                'hold' => $this->serializeHold($hold),
                'proposed_reason' => mb_trim((string) $validated['reason']),
            ]);
        }

        $cacheKey = "mcp:hold:override:{$schoolId}:{$validated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $overridden = $this->holds->overrideHold($hold, $user, (string) $validated['reason']);
        $overridden->load('student:id,student_id,first_name,last_name');

        $payload = [
            'success' => true,
            'action' => 'override',
            'replayed' => false,
            'hold' => $this->serializeHold($overridden),
        ];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    private function findSchoolHold(int $holdId, int $schoolId): StudentHold
    {
        $schoolStudentIds = Student::query()->withoutSchoolScope()->where('school_id', $schoolId)->select('id');

        return StudentHold::query()
            ->whereIn('student_id', $schoolStudentIds)
            ->with(['student:id,student_id,first_name,last_name', 'placedBy:id,name', 'releasedBy:id,name', 'overriddenBy:id,name'])
            ->findOrFail($holdId);
    }

    /** @return array<string, mixed> */
    private function serializeHold(StudentHold $hold): array
    {
        return [
            'id' => $hold->id,
            'student_id' => $hold->student_id,
            'student_number' => $hold->student?->student_id,
            'student_name' => $hold->student?->full_name,
            'office' => $hold->office,
            'hold_type' => $hold->hold_type,
            'severity' => $hold->severity,
            'title' => $hold->title,
            'reason' => $hold->reason,
            'status' => $hold->status,
            'blocks_enrollment' => (bool) $hold->blocks_enrollment,
            'blocks_add_drop' => (bool) $hold->blocks_add_drop,
            'blocks_grade_release' => (bool) $hold->blocks_grade_release,
            'placed_by' => $hold->placedBy?->name,
            'placed_at' => $hold->placed_at?->toIso8601String(),
            'released_by' => $hold->releasedBy?->name,
            'released_at' => $hold->released_at?->toIso8601String(),
            'overridden_by' => $hold->overriddenBy?->name,
            'overridden_at' => $hold->overridden_at?->toIso8601String(),
            'override_reason' => $hold->override_reason,
        ];
    }
}
