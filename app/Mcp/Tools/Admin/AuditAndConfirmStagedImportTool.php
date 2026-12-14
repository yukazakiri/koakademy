<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\CodeAuthorityImport;
use App\Models\FacultyBulkImport;
use App\Models\RegistrarStudentProfileImport;
use App\Models\TuitionAdjustmentSpreadsheetImport;
use App\Services\CodeAuthorityImportService;
use App\Services\FacultyBulkImportService;
use App\Services\RegistrarStudentProfileImportService;
use App\Services\TuitionAdjustmentSpreadsheetImportService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Cache;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Inspect staged bulk workbook imports (registrar_student_profile, faculty_bulk, code_authority, tuition_adjustment) uploaded by the authenticated administrator in the active school, and confirm ready rows with confirm=true and idempotency_key.')]
#[IsDestructive]
#[IsIdempotent]
final class AuditAndConfirmStagedImportTool extends Tool
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin(['Update:Student', 'Update:Faculty', 'Create:Faculty', 'Update:Course', 'manage_tuition_fees']);
    }

    public function handle(Request $request): ResponseFactory
    {
        $action = mb_strtolower((string) $request->get('action', 'inspect'));
        $importType = mb_strtolower((string) $request->get('import_type', ''));

        $user = $action === 'inspect'
            ? $this->requireAdmin($request)
            : $this->requireAdminWrite($request);

        $validated = $request->validate([
            'action' => ['required', 'string', 'in:inspect,confirm'],
            'import_type' => ['required', 'string', 'in:registrar_student_profile,faculty_bulk,code_authority,tuition_adjustment'],
            'import_id' => ['required', 'uuid'],
            'row_ids' => ['nullable', 'array', 'max:500'],
            'row_ids.*' => ['integer', 'min:1'],
            'confirm' => ['nullable', 'boolean'],
            'idempotency_key' => ['nullable', 'string', 'min:1', 'max:96'],
        ]);

        $this->enforceImportPermission($user, $importType, $action === 'confirm');
        $school = $this->school(forMutation: $action === 'confirm');

        if ($action === 'inspect') {
            return Response::structured($this->inspectImport($importType, (string) $validated['import_id'], $school->id, $user->id));
        }

        if (! (bool) ($validated['confirm'] ?? false)) {
            $preview = $this->inspectImport($importType, (string) $validated['import_id'], $school->id, $user->id);

            return Response::structured([
                'action' => 'confirm_preview',
                'requires_confirmation' => true,
                'message' => 'Re-run with confirm=true and an idempotency_key to commit this staged import.',
                ...$preview,
            ]);
        }

        $request->validate(['idempotency_key' => ['required', 'string', 'min:1', 'max:96']]);
        $cacheKey = "mcp:staged_import:{$school->id}:{$importType}:{$validated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $rowIds = array_values(array_unique(array_map('intval', $validated['row_ids'] ?? [])));
        $result = $this->confirmImport($importType, (string) $validated['import_id'], $school->id, $user, $rowIds);

        $payload = [
            'success' => true,
            'action' => 'confirm',
            'replayed' => false,
            ...$result,
        ];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['inspect', 'confirm'])->required()->description('"inspect" audits staged rows without writing; "confirm" commits selected ready rows.'),
            'import_type' => $schema->string()->enum(['registrar_student_profile', 'faculty_bulk', 'code_authority', 'tuition_adjustment'])->required()->description('Type of staged workbook import.'),
            'import_id' => $schema->string()->required()->description('Public UUID of the staged import.'),
            'row_ids' => $schema->array()->items($schema->integer()->min(1))->description('Optional list of ready row IDs (or student IDs for registrar_student_profile) to confirm. Omit to confirm all ready rows.'),
            'confirm' => $schema->boolean()->description('Must be true to commit action="confirm".'),
            'idempotency_key' => $schema->string()->min(1)->max(96)->description('Required idempotency key for confirm.'),
        ];
    }

    private function enforceImportPermission(\App\Models\User $user, string $importType, bool $isWrite): void
    {
        match ($importType) {
            'registrar_student_profile' => $this->requirePermission(
                $user,
                $isWrite ? 'Update:Student' : 'View:Student',
                'You are not permitted to access registrar student profile imports.'
            ),
            'faculty_bulk' => $this->requireAnyPermission(
                $user,
                $isWrite ? ['Create:Faculty', 'Update:Faculty'] : ['ViewAny:Faculty', 'Update:Faculty'],
                'You are not permitted to access faculty bulk imports.'
            ),
            'code_authority' => $this->requireAnyPermission(
                $user,
                $isWrite ? ['Update:Course', 'Update:Subject'] : ['View:Course', 'View:Subject'],
                'You are not permitted to access code-authority imports.'
            ),
            'tuition_adjustment' => $this->requirePermission(
                $user,
                'manage_tuition_fees',
                'You are not permitted to access tuition adjustment spreadsheet imports.'
            ),
            default => null,
        };
    }

    /** @return array<string, mixed> */
    private function inspectImport(string $importType, string $publicId, int $schoolId, int $userId): array
    {
        $model = match ($importType) {
            'registrar_student_profile' => RegistrarStudentProfileImport::query()
                ->where('public_id', $publicId)
                ->where('school_id', $schoolId)
                ->where('uploaded_by_user_id', $userId)
                ->with('rows')
                ->firstOrFail(),
            'faculty_bulk' => FacultyBulkImport::query()
                ->where('public_id', $publicId)
                ->where('school_id', $schoolId)
                ->where('uploaded_by_user_id', $userId)
                ->with('rows')
                ->firstOrFail(),
            'code_authority' => CodeAuthorityImport::query()
                ->where('public_id', $publicId)
                ->where('school_id', $schoolId)
                ->where('uploaded_by_user_id', $userId)
                ->with('rows')
                ->firstOrFail(),
            'tuition_adjustment' => TuitionAdjustmentSpreadsheetImport::query()
                ->where('public_id', $publicId)
                ->where('school_id', $schoolId)
                ->where('uploaded_by_user_id', $userId)
                ->with('rows')
                ->firstOrFail(),
        };

        $rows = $model->rows;
        $statusCounts = $rows->countBy('status')->all();

        return [
            'action' => 'inspect',
            'import_type' => $importType,
            'import_id' => $model->public_id,
            'filename' => $model->original_filename ?? $model->filename ?? null,
            'status' => $model->status,
            'total_rows' => $rows->count(),
            'status_counts' => $statusCounts,
            'sample_rows' => $rows->take(25)->map(static fn ($row): array => [
                'id' => $row->id,
                'row_number' => $row->row_number ?? null,
                'status' => $row->status,
                'student_id' => $row->student_id ?? null,
                'errors' => $row->errors ?? $row->validation_errors ?? null,
            ])->values()->all(),
        ];
    }

    /** @param list<int> $rowIds @return array<string, mixed> */
    private function confirmImport(string $importType, string $publicId, int $schoolId, \App\Models\User $actor, array $rowIds): array
    {
        if ($importType === 'registrar_student_profile') {
            $import = RegistrarStudentProfileImport::query()
                ->where('public_id', $publicId)
                ->where('school_id', $schoolId)
                ->where('uploaded_by_user_id', $actor->id)
                ->with('rows')
                ->firstOrFail();

            $studentIds = $rowIds !== []
                ? $rowIds
                : $import->rows->where('status', 'ready')->pluck('student_id')->filter()->map(fn ($v): int => (int) $v)->values()->all();

            $confirmed = app(RegistrarStudentProfileImportService::class)->confirm($import, $actor, $studentIds);

            return ['import_type' => $importType, 'import_id' => $confirmed->public_id, 'status' => $confirmed->status];
        }

        if ($importType === 'faculty_bulk') {
            $import = FacultyBulkImport::query()
                ->where('public_id', $publicId)
                ->where('school_id', $schoolId)
                ->where('uploaded_by_user_id', $actor->id)
                ->with('rows')
                ->firstOrFail();

            $targetRows = $rowIds !== []
                ? $rowIds
                : $import->rows->where('status', 'ready')->pluck('id')->map(fn ($v): int => (int) $v)->values()->all();

            $confirmed = app(FacultyBulkImportService::class)->confirm($import, $actor, $targetRows);

            return ['import_type' => $importType, 'import_id' => $confirmed->public_id, 'status' => $confirmed->status];
        }

        if ($importType === 'code_authority') {
            $import = CodeAuthorityImport::query()
                ->where('public_id', $publicId)
                ->where('school_id', $schoolId)
                ->where('uploaded_by_user_id', $actor->id)
                ->with('rows')
                ->firstOrFail();

            $targetRows = $rowIds !== []
                ? $rowIds
                : $import->rows->where('status', 'ready')->pluck('id')->map(fn ($v): int => (int) $v)->values()->all();

            $confirmed = app(CodeAuthorityImportService::class)->confirm($import, $actor, $targetRows);

            return ['import_type' => $importType, 'import_id' => $confirmed->public_id, 'status' => $confirmed->status];
        }

        $import = TuitionAdjustmentSpreadsheetImport::query()
            ->where('public_id', $publicId)
            ->where('school_id', $schoolId)
            ->where('uploaded_by_user_id', $actor->id)
            ->firstOrFail();

        $confirmed = app(TuitionAdjustmentSpreadsheetImportService::class)->confirm($import, $actor);

        return ['import_type' => $importType, 'import_id' => $confirmed->public_id, 'status' => $confirmed->status];
    }
}
