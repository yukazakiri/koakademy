<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\DocumentLocation;
use App\Models\Student;
use App\Models\StudentDocumentRecord;
use App\Models\User;
use App\Services\StudentDocumentService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('List pending student document submissions, inspect a student document dossier (including file_revision tokens), compute cohort compliance statistics (cohort_stats), review a document slot (verify, reject, physical, waive, reset), or preview and send bulk missing-document reminders (bulk_remind with confirm=true and idempotency_key).')]
#[IsIdempotent]
final class ManageStudentDocumentReviewTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(private ?StudentDocumentService $documents = null)
    {
        $this->documents ??= app(StudentDocumentService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin(['ViewAny:Student', 'View:Student', 'Update:Student']);
    }

    public function handle(Request $request): ResponseFactory
    {
        $action = mb_strtolower((string) $request->get('action', 'list'));

        if ($action === 'list' || $action === 'dossier' || $action === 'cohort_stats') {
            $user = $this->requireAdmin($request);
            $this->requireAnyPermission(
                $user,
                ['ViewAny:Student', 'View:Student'],
                'You are not permitted to view student document dossiers or compliance statistics.'
            );

            return match ($action) {
                'list' => $this->list($request, $user),
                'dossier' => $this->dossier($request),
                'cohort_stats' => $this->cohortStats($request, $user),
            };
        }

        if ($action === 'bulk_remind') {
            $user = $this->requireAdminWrite($request);
            $this->requirePermission($user, 'Update:Student', 'You are not permitted to send student document reminders.');

            return $this->bulkRemind($request, $user);
        }

        $user = $this->requireAdminWrite($request);
        $this->requirePermission($user, 'Update:Student', 'You are not permitted to review student documents.');

        if ($action !== 'review') {
            return Response::structured(['error' => true, 'message' => "Unsupported action '{$action}'."]);
        }

        $school = $this->school(forMutation: true);

        $validated = $request->validate([
            'student_id' => ['required'],
            'document_type' => ['nullable', 'string', Rule::in(DocumentLocation::DOCUMENT_FIELDS), 'required_without:document_key'],
            'document_key' => ['nullable', 'string', Rule::in(DocumentLocation::DOCUMENT_FIELDS), 'required_without:document_type'],
            'review_action' => ['required', 'string', 'in:verify,reject,physical,waive,reset'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'expected_file_revision' => ['nullable', 'string', 'max:64'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        $documentKey = (string) ($validated['document_key'] ?? $validated['document_type']);

        $cacheKey = "mcp:doc_review:{$school->id}:{$validated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $student = $this->resolveSchoolStudent($validated['student_id'], false, $school);
        if (! $student instanceof Student) {
            throw new ModelNotFoundException('Student not found in the active school.');
        }

        $notified = false;
        $record = $this->documents->review(
            student: $student,
            documentKey: $documentKey,
            action: (string) $validated['review_action'],
            actor: $user,
            reason: $validated['reason'] ?? null,
            notes: $validated['notes'] ?? null,
            notifyStudent: true,
            notified: $notified,
            expectedFileRevision: $validated['expected_file_revision'] ?? null,
        );

        $payload = [
            'success' => true,
            'action' => 'review',
            'replayed' => false,
            'student_id' => $student->id,
            'document_key' => $record->document_key,
            'document_type' => $record->document_key,
            'status' => $record->status,
            'file_revision' => $this->documents->fileRevision($record),
            'student_notified' => $notified,
        ];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list', 'dossier', 'cohort_stats', 'review', 'bulk_remind'])->required()->description('Operation to perform.'),
            'student_id' => $schema->string()->description('Student ID or student number (required for dossier and review).'),
            'student_ids' => $schema->array()->items($schema->integer()->min(1))->description('Optional explicit student IDs for bulk_remind.'),
            'document_key' => $schema->string()->description('Document slot key (e.g. birth_certificate, form_138, form_137, good_moral_cert, picture_1x1, transfer_credentials, transcript_records).'),
            'document_type' => $schema->string()->description('Alias for document_key.'),
            'review_action' => $schema->string()->enum(['verify', 'reject', 'physical', 'waive', 'reset'])->description('Review decision for action="review".'),
            'reason' => $schema->string()->max(1000)->description('Rejection or waiver reason.'),
            'notes' => $schema->string()->max(1000)->description('Internal registrar review notes.'),
            'expected_file_revision' => $schema->string()->max(64)->description('File revision token from dossier to prevent verifying a replaced file.'),
            'student_type' => $schema->string()->max(64)->description('Optional student type filter (e.g. college, shs, tesda) for cohort_stats or bulk_remind.'),
            'course_id' => $schema->integer()->min(1)->description('Optional course/program ID filter for cohort_stats or bulk_remind.'),
            'year_level' => $schema->integer()->min(1)->max(12)->description('Optional year level filter for cohort_stats or bulk_remind.'),
            'missing_status_only' => $schema->boolean()->description('When true for bulk_remind, only remind students whose targeted slot is strictly missing (excludes rejected/pending).'),
            'message' => $schema->string()->max(1000)->description('Optional custom reminder message for bulk_remind.'),
            'confirm' => $schema->boolean()->description('Must be true to send reminders in action="bulk_remind".'),
            'idempotency_key' => $schema->string()->min(1)->max(96)->description('Idempotency key for review and confirmed bulk_remind mutations.'),
            'limit' => $schema->integer()->min(1)->max(200)->description('Max rows for list (up to 50) or candidate cap for bulk_remind (up to 200).'),
        ];
    }

    /**
     * @return Builder<Student>
     */
    private function scopedStudentsQuery(
        int $schoolId,
        User $user,
        ?string $studentType = null,
        ?int $courseId = null,
        ?int $yearLevel = null,
    ): Builder {
        $departmentId = $this->isDepartmentScopedRole($user)
            ? $this->resolveScopedDepartmentId($user)
            : null;

        return Student::query()
            ->withoutSchoolScope()
            ->where('students.school_id', $schoolId)
            ->when(filled($studentType), fn (Builder $q) => $q->where('students.student_type', $studentType))
            ->when($courseId !== null, fn (Builder $q) => $q->where('students.course_id', $courseId))
            ->when($yearLevel !== null, fn (Builder $q) => $q->where('students.academic_year', $yearLevel))
            ->when($departmentId !== null, fn (Builder $q) => $q->whereHas(
                'Course',
                fn (Builder $c) => $c->withoutSchoolScope()->where('department_id', $departmentId),
            ));
    }

    private function list(Request $request, User $user): ResponseFactory
    {
        $school = $this->school();
        $validated = $request->validate(['limit' => ['nullable', 'integer', 'min:1', 'max:50']]);
        $departmentId = $this->isDepartmentScopedRole($user)
            ? $this->resolveScopedDepartmentId($user)
            : null;

        $items = StudentDocumentRecord::query()
            ->where('school_id', $school->id)
            ->where('status', StudentDocumentRecord::StatusPendingReview)
            ->when($departmentId !== null, fn (Builder $q) => $q->whereHas(
                'student.Course',
                fn (Builder $c) => $c->withoutSchoolScope()->where('department_id', $departmentId),
            ))
            ->with('student:id,student_id,first_name,last_name')
            ->latest('updated_at')
            ->limit((int) ($validated['limit'] ?? 25))
            ->get()
            ->map(fn (StudentDocumentRecord $r): array => [
                'id' => $r->id,
                'student_id' => $r->student_id,
                'student_number' => $r->student?->student_id,
                'student_name' => $r->student?->full_name,
                'document_key' => $r->document_key,
                'document_type' => $r->document_key,
                'status' => $r->status,
                'file_revision' => $this->documents->fileRevision($r),
                'uploaded_at' => $r->uploaded_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return Response::structured(['action' => 'list', 'count' => count($items), 'pending_documents' => $items]);
    }

    private function dossier(Request $request): ResponseFactory
    {
        $school = $this->school();
        $validated = $request->validate(['student_id' => ['required']]);
        $student = $this->resolveSchoolStudent($validated['student_id'], false, $school);
        if (! $student instanceof Student) {
            throw new ModelNotFoundException('Student not found in the active school.');
        }

        return Response::structured([
            'action' => 'dossier',
            'student' => ['id' => $student->id, 'student_number' => $student->student_id, 'name' => $student->full_name],
            'dossier' => $this->documents->dossierFor($student, forStudentPortal: false, forAdminApi: true),
        ]);
    }

    private function cohortStats(Request $request, User $user): ResponseFactory
    {
        $school = $this->school();
        $validated = $request->validate([
            'student_type' => ['nullable', 'string', 'max:64'],
            'course_id' => ['nullable', 'integer', 'min:1'],
            'year_level' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);

        $studentType = filled($validated['student_type'] ?? null) ? mb_trim((string) $validated['student_type']) : null;
        $courseId = isset($validated['course_id']) ? (int) $validated['course_id'] : null;
        $yearLevel = isset($validated['year_level']) ? (int) $validated['year_level'] : null;

        $scopeQuery = $this->scopedStudentsQuery($school->id, $user, $studentType, $courseId, $yearLevel);
        $matrixColumns = $this->documents->matrixColumnsForSchool($school->id, $studentType);
        $cohortGroups = $this->documents->resolveCohortGroups($scopeQuery);
        $stats = $this->documents->cohortComplianceStats($scopeQuery, $cohortGroups, $matrixColumns);

        return Response::structured([
            'action' => 'cohort_stats',
            'school_id' => $school->id,
            'filters' => [
                'student_type' => $studentType,
                'course_id' => $courseId,
                'year_level' => $yearLevel,
            ],
            'kpis' => $stats['kpis'],
            'column_stats' => array_values($stats['column_stats']),
        ]);
    }

    private function bulkRemind(Request $request, User $user): ResponseFactory
    {
        $school = $this->school(forMutation: true);
        $validated = $request->validate([
            'student_ids' => ['nullable', 'array', 'max:200'],
            'student_ids.*' => ['integer', 'min:1'],
            'document_key' => ['nullable', 'string', Rule::in(DocumentLocation::DOCUMENT_FIELDS)],
            'document_type' => ['nullable', 'string', Rule::in(DocumentLocation::DOCUMENT_FIELDS)],
            'student_type' => ['nullable', 'string', 'max:64'],
            'course_id' => ['nullable', 'integer', 'min:1'],
            'year_level' => ['nullable', 'integer', 'min:1', 'max:12'],
            'missing_status_only' => ['nullable', 'boolean'],
            'message' => ['nullable', 'string', 'max:1000'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'confirm' => ['nullable', 'boolean'],
            'idempotency_key' => ['nullable', 'string', 'min:1', 'max:96'],
        ]);

        $documentKey = filled($validated['document_key'] ?? null)
            ? (string) $validated['document_key']
            : (filled($validated['document_type'] ?? null) ? (string) $validated['document_type'] : null);
        $specificKeys = $documentKey !== null ? [$documentKey] : null;
        $studentIds = is_array($validated['student_ids'] ?? null)
            ? array_values(array_unique(array_map('intval', $validated['student_ids'])))
            : [];
        $studentType = filled($validated['student_type'] ?? null) ? mb_trim((string) $validated['student_type']) : null;
        $courseId = isset($validated['course_id']) ? (int) $validated['course_id'] : null;
        $yearLevel = isset($validated['year_level']) ? (int) $validated['year_level'] : null;
        $missingStatusOnly = (bool) ($validated['missing_status_only'] ?? ($studentIds === [] && $documentKey !== null));
        $limit = (int) ($validated['limit'] ?? 100);

        $scopeQuery = $this->scopedStudentsQuery($school->id, $user, $studentType, $courseId, $yearLevel);
        if ($studentIds !== []) {
            $scopeQuery->whereIn('students.id', $studentIds);
        } elseif ($missingStatusOnly && $documentKey !== null) {
            $cohortGroups = $this->documents->resolveCohortGroups($scopeQuery);
            $this->documents->applyStrictMissingSlotFilter($scopeQuery, $cohortGroups, $documentKey);
        }

        $relations = ['DocumentLocation', 'user:id,email'];
        if (Schema::hasTable('student_document_records')) {
            $relations[] = 'documentRecords';
        }

        $candidates = $scopeQuery
            ->with($relations)
            ->orderBy('students.id')
            ->limit($limit)
            ->get();

        $eligible = $candidates
            ->filter(fn (Student $student): bool => $this->documents->canReceiveMissingReminder(
                $student,
                $specificKeys,
                missingStatusOnly: $missingStatusOnly,
            ))
            ->values();

        if (! (bool) ($validated['confirm'] ?? false)) {
            return Response::structured([
                'action' => 'bulk_remind_preview',
                'requires_confirmation' => true,
                'message' => 'Re-run with confirm=true and an idempotency_key to send missing-document reminders to eligible students.',
                'document_key' => $documentKey,
                'examined_count' => $candidates->count(),
                'eligible_count' => $eligible->count(),
                'sample_students' => $eligible->take(20)->map(fn (Student $s): array => [
                    'id' => $s->id,
                    'student_number' => $s->student_id,
                    'name' => $s->full_name,
                ])->values()->all(),
            ]);
        }

        $confirmValidated = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        $cacheKey = "mcp:doc_bulk_remind:{$school->id}:{$confirmValidated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $sent = 0;
        foreach ($eligible as $student) {
            if ($this->documents->remindMissing(
                $student,
                $specificKeys,
                $validated['message'] ?? null,
                missingStatusOnly: $missingStatusOnly,
            )) {
                $sent++;
            }
        }

        $payload = [
            'success' => true,
            'action' => 'bulk_remind',
            'replayed' => false,
            'document_key' => $documentKey,
            'examined_count' => $candidates->count(),
            'eligible_count' => $eligible->count(),
            'sent_count' => $sent,
        ];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }
}
