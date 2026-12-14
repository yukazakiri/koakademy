<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\SubjectEnrolledEnum;
use App\Exceptions\AmbiguousSubjectException;
use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Course;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use BackedEnum;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Manage curriculum subjects: create subjects under degree programs, update metadata/hours/credits/prerequisites with DAG cycle detection, batch upsert with preview and idempotency, preview/delete unassigned subjects, or inspect details.')]
#[IsDestructive]
#[IsIdempotent]
final class ManageCurriculumSubjectTool extends Tool
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin(['View:Subject', 'Create:Subject', 'Update:Subject', 'Delete:Subject']);
    }

    public function handle(Request $request): ResponseFactory
    {
        try {
            return $this->dispatch($request);
        } catch (AmbiguousSubjectException $exception) {
            return Response::structured(['error' => true, 'message' => $exception->getMessage()]);
        }
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        $classifications = array_map(static fn (SubjectEnrolledEnum $case): string => $case->value, SubjectEnrolledEnum::cases());

        return [
            'action' => $schema->string()->enum(['create', 'update', 'batch_upsert', 'delete', 'get'])->required()->description('Operation: create, update, batch_upsert, delete, get.'),
            'subjects' => $schema->array()->description('List of up to 100 subjects for batch_upsert. Supports creating new subjects (requires code, title, units) and partial updates on existing subjects in the same program.')->items(
                $schema->object(fn ($s) => [
                    'code' => $s->string()->required()->description('Subject code (e.g. CS101).'),
                    'title' => $s->string()->description('Subject title (required when creating a new subject).'),
                    'units' => $s->integer()->description('Credit units 0-12 (required when creating a new subject).'),
                    'lecture' => $s->integer()->description('Weekly lecture hours 0-40.'),
                    'laboratory' => $s->integer()->description('Weekly lab hours 0-40.'),
                    'academic_year' => $s->integer()->description('Year level 1-6.'),
                    'semester' => $s->integer()->enum([1, 2, 3])->description('Semester: 1, 2, or 3 (summer).'),
                    'course_id' => $s->integer()->description('Program database ID in the active school (overrides top-level course_id/course_code).'),
                    'course_code' => $s->string()->description('Program code in the active school (overrides top-level course_id/course_code).'),
                    'classification' => $s->string()->enum($classifications)->description('Subject classification.'),
                    'is_credited' => $s->boolean()->description('Whether the subject counts toward credited units.'),
                    'group' => $s->string()->description('Optional subject grouping / elective category.'),
                    'prerequisites' => $s->array()->items($s->string())->description('Prerequisite subject codes or IDs within the same program (e.g. ["CS101", "MATH101"]). Pass [] to clear.'),
                ])
            ),
            'subject_id' => $schema->integer()->description('Subject database ID.'),
            'code' => $schema->string()->description('Subject code (e.g. CS101).'),
            'new_code' => $schema->string()->description('New subject code when renaming an existing subject during update.'),
            'title' => $schema->string()->description('Subject title.'),
            'units' => $schema->integer()->description('Credit units (0-12).'),
            'lecture' => $schema->integer()->description('Weekly lecture hours (0-40).'),
            'laboratory' => $schema->integer()->description('Weekly lab hours (0-40).'),
            'academic_year' => $schema->integer()->description('Year level (1-6).'),
            'semester' => $schema->integer()->enum([1, 2, 3])->description('Semester (1, 2, or 3 for summer).'),
            'course_id' => $schema->integer()->description('Program database ID in the active school.'),
            'course_code' => $schema->string()->description('Program code in the active school (e.g. BSCS).'),
            'target_course_id' => $schema->integer()->description('Optional destination program ID when moving an existing subject during update.'),
            'target_course_code' => $schema->string()->description('Optional destination program code when moving an existing subject during update.'),
            'classification' => $schema->string()->enum($classifications)->description('Subject classification.'),
            'is_credited' => $schema->boolean()->description('Whether the subject counts toward credited units.'),
            'group' => $schema->string()->description('Optional subject grouping / elective category.'),
            'prerequisites' => $schema->array()->items($schema->string())->description('Prerequisite subject codes or IDs belonging to the same program. Pass [] to clear.'),
            'preview' => $schema->boolean()->description('When true for batch_upsert, validates and previews changes without modifying the database.'),
            'confirm' => $schema->boolean()->description('Must be true to permanently delete a subject when action="delete".'),
            'idempotency_key' => $schema->string()->description('Optional idempotency key for safe retries on batch_upsert.'),
        ];
    }

    private function dispatch(Request $request): ResponseFactory
    {
        $action = mb_strtolower((string) $request->get('action'));

        if ($action === 'get') {
            $user = $this->requireAdmin($request);
            $this->requirePermission($user, 'View:Subject', 'You are not permitted to view curriculum subjects.');

            $subject = $this->resolveSubject($request, $user);
            if (! $subject instanceof Subject) {
                return Response::structured(['found' => false, 'message' => 'Subject not found.']);
            }

            return Response::structured([
                'found' => true,
                ...$this->formatSubject($subject),
            ]);
        }

        $user = $this->requireAdminWrite($request);

        if ($action === 'create') {
            $this->requirePermission($user, 'Create:Subject', 'You are not permitted to create curriculum subjects.');
        } elseif ($action === 'delete') {
            $this->requirePermission($user, 'Delete:Subject', 'You are not permitted to delete curriculum subjects.');
        } elseif ($action === 'batch_upsert') {
            $this->requireAnyPermission($user, ['Create:Subject', 'Update:Subject'], 'You are not permitted to create or modify curriculum subjects.');
        } else {
            $this->requirePermission($user, 'Update:Subject', 'You are not permitted to modify curriculum subjects.');
        }

        return match ($action) {
            'create' => $this->handleCreate($request, $user),
            'update' => $this->handleUpdate($request, $user),
            'batch_upsert' => $this->handleBatchUpsert($request, $user),
            'delete' => $this->handleDelete($request, $user),
            default => Response::structured(['error' => true, 'message' => "Unsupported action '{$action}'."]),
        };
    }

    private function handleCreate(Request $request, User $user): ResponseFactory
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:50'],
            'title' => ['required', 'string', 'max:150'],
            'units' => ['required', 'integer', 'between:0,12'],
            'lecture' => ['nullable', 'integer', 'between:0,40'],
            'laboratory' => ['nullable', 'integer', 'between:0,40'],
            'academic_year' => ['required', 'integer', 'between:1,6'],
            'semester' => ['required', 'integer', 'in:1,2,3'],
            'course_id' => ['nullable', 'integer'],
            'course_code' => ['nullable', 'string', 'max:50'],
            'classification' => ['nullable', Rule::enum(SubjectEnrolledEnum::class)],
            'is_credited' => ['nullable', 'boolean'],
            'group' => ['nullable', 'string', 'max:255'],
            'prerequisites' => ['nullable', 'array'],
            'prerequisites.*' => ['required'],
        ]);

        $school = $this->school(forMutation: true);

        try {
            $course = $this->resolveCourseForOperation(
                $school,
                $user,
                $validated['course_id'] ?? null,
                $validated['course_code'] ?? null,
                allowDefault: true,
            );
        } catch (InvalidArgumentException $e) {
            return Response::structured(['error' => true, 'message' => $e->getMessage()]);
        }

        $code = mb_strtoupper(mb_trim($validated['code']));

        // A subject code is unique inside the program it belongs to.
        if (Subject::query()->withoutSchoolScope()->where('course_id', $course->id)->where('code', $code)->exists()) {
            return Response::structured([
                'error' => true,
                'message' => "Subject code {$code} already exists in this program.",
            ]);
        }

        $prereqIds = [];
        if (array_key_exists('prerequisites', $validated) && is_array($validated['prerequisites'])) {
            try {
                $prereqIds = $this->resolvePrerequisiteIds($course, $validated['prerequisites'], selfSubjectCode: $code);
            } catch (InvalidArgumentException $e) {
                return Response::structured(['error' => true, 'message' => $e->getMessage()]);
            }
        }

        $subject = Subject::query()->create([
            'school_id' => $school->id,
            'code' => $code,
            'title' => mb_trim($validated['title']),
            'units' => (int) $validated['units'],
            'lecture' => (int) ($validated['lecture'] ?? $validated['units']),
            'laboratory' => (int) ($validated['laboratory'] ?? 0),
            'academic_year' => (int) $validated['academic_year'],
            'semester' => (int) $validated['semester'],
            'course_id' => $course->id,
            'classification' => $validated['classification'] ?? SubjectEnrolledEnum::INTERNAL->value,
            'is_credited' => array_key_exists('is_credited', $validated) ? (bool) $validated['is_credited'] : true,
            'group' => $validated['group'] ?? null,
            'pre_riquisite' => $prereqIds,
        ]);

        $subject->setRelation('course', $course);

        return Response::structured([
            'success' => true,
            'action' => 'create',
            'subject' => $this->formatSubject($subject),
        ]);
    }

    private function handleBatchUpsert(Request $request, User $user): ResponseFactory
    {
        $validated = $request->validate([
            'course_id' => ['nullable', 'integer'],
            'course_code' => ['nullable', 'string', 'max:50'],
            'idempotency_key' => ['nullable', 'string', 'max:96'],
            'subjects' => ['required', 'array', 'min:1', 'max:100'],
            'subjects.*.code' => ['required', 'string', 'max:50'],
            'subjects.*.title' => ['nullable', 'string', 'max:150'],
            'subjects.*.units' => ['nullable', 'integer', 'between:0,12'],
            'subjects.*.lecture' => ['nullable', 'integer', 'between:0,40'],
            'subjects.*.laboratory' => ['nullable', 'integer', 'between:0,40'],
            'subjects.*.academic_year' => ['nullable', 'integer', 'between:1,6'],
            'subjects.*.semester' => ['nullable', 'integer', 'in:1,2,3'],
            'subjects.*.course_id' => ['nullable', 'integer'],
            'subjects.*.course_code' => ['nullable', 'string', 'max:50'],
            'subjects.*.classification' => ['nullable', Rule::enum(SubjectEnrolledEnum::class)],
            'subjects.*.is_credited' => ['nullable', 'boolean'],
            'subjects.*.group' => ['nullable', 'string', 'max:255'],
            'subjects.*.prerequisites' => ['nullable', 'array'],
            'subjects.*.prerequisites.*' => ['required'],
        ]);

        $school = $this->school(forMutation: true);
        $previewOnly = $this->parseBoolean($request->get('preview', false));
        $idempotencyKey = $validated['idempotency_key'] ?? null;

        if (! $previewOnly && filled($idempotencyKey)) {
            $cacheKey = "mcp:batch-upsert-subjects:{$school->id}:{$idempotencyKey}";
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return Response::structured([...$cached, 'replayed' => true]);
            }
        }

        // Resolve optional top-level default course first.
        $batchDefaultCourse = null;
        if (isset($validated['course_id']) || filled($validated['course_code'] ?? null)) {
            try {
                $batchDefaultCourse = $this->resolveCourseForOperation(
                    $school,
                    $user,
                    $validated['course_id'] ?? null,
                    $validated['course_code'] ?? null,
                    allowDefault: false,
                );
            } catch (InvalidArgumentException $e) {
                return Response::structured(['error' => true, 'message' => $e->getMessage()]);
            }
        }

        // Pre-validate every row and plan creates vs updates before mutating.
        $planned = [];
        $seenKeys = [];
        $needsCreate = false;
        $needsUpdate = false;

        foreach ($validated['subjects'] as $idx => $sData) {
            $rowNum = $idx + 1;
            $code = mb_strtoupper(mb_trim((string) $sData['code']));

            try {
                if (isset($sData['course_id']) || filled($sData['course_code'] ?? null)) {
                    $course = $this->resolveCourseForOperation(
                        $school,
                        $user,
                        $sData['course_id'] ?? null,
                        $sData['course_code'] ?? null,
                        allowDefault: false,
                    );
                } elseif ($batchDefaultCourse instanceof Course) {
                    $course = $batchDefaultCourse;
                } else {
                    $course = $this->resolveCourseForOperation($school, $user, null, null, allowDefault: true);
                }
            } catch (InvalidArgumentException $e) {
                return Response::structured(['error' => true, 'message' => "Row {$rowNum} ({$code}): {$e->getMessage()}"]);
            }

            $dedupeKey = "{$course->id}:{$code}";
            if (isset($seenKeys[$dedupeKey])) {
                return Response::structured([
                    'error' => true,
                    'message' => "Duplicate subject code {$code} for program {$course->code} at row {$rowNum}.",
                ]);
            }
            $seenKeys[$dedupeKey] = true;

            $existing = Subject::query()
                ->withoutSchoolScope()
                ->where('course_id', $course->id)
                ->where('code', $code)
                ->first();

            if ($existing instanceof Subject) {
                $needsUpdate = true;
            } else {
                $needsCreate = true;
                if (blank($sData['title'] ?? null) || ! array_key_exists('units', $sData) || $sData['units'] === null) {
                    return Response::structured([
                        'error' => true,
                        'message' => "Row {$rowNum} ({$code}): title and units are required when creating a new subject.",
                    ]);
                }
            }

            $planned[] = [
                'row' => $rowNum,
                'code' => $code,
                'course' => $course,
                'existing' => $existing,
                'data' => $sData,
            ];
        }

        if ($needsCreate) {
            $this->requirePermission($user, 'Create:Subject', 'You are not permitted to create curriculum subjects.');
        }
        if ($needsUpdate) {
            $this->requirePermission($user, 'Update:Subject', 'You are not permitted to modify curriculum subjects.');
        }

        if ($previewOnly) {
            try {
                $previewResult = $this->simulateBatchUpsert($planned);
            } catch (InvalidArgumentException $e) {
                return Response::structured(['error' => true, 'message' => $e->getMessage()]);
            }

            return Response::structured([
                'success' => true,
                'action' => 'batch_upsert_preview',
                'preview' => true,
                'replayed' => false,
                'idempotency_key' => $idempotencyKey,
                ...$previewResult,
            ]);
        }

        $created = [];
        $updated = [];

        try {
            DB::transaction(function () use ($planned, $school, &$created, &$updated): void {
                /** @var array<int, array<int, Subject>> $touchedByCourse */
                $touchedByCourse = [];
                /** @var array<int, array<int, list<mixed>>> $pendingPrereqsByCourse */
                $pendingPrereqsByCourse = [];
                /** @var array<int, Course> $coursesById */
                $coursesById = [];
                /** @var array<int, bool> $createdIds */
                $createdIds = [];

                // Pass 1: Create/update subject metadata so newly created prerequisites get real IDs.
                foreach ($planned as $item) {
                    /** @var Course $course */
                    $course = $item['course'];
                    $coursesById[$course->id] = $course;
                    $sData = $item['data'];
                    $code = $item['code'];
                    $existing = $item['existing'];

                    if ($existing instanceof Subject) {
                        $updates = [];
                        if (array_key_exists('title', $sData) && $sData['title'] !== null) {
                            $updates['title'] = mb_trim((string) $sData['title']);
                        }
                        if (array_key_exists('units', $sData) && $sData['units'] !== null) {
                            $updates['units'] = (int) $sData['units'];
                        }
                        if (array_key_exists('lecture', $sData) && $sData['lecture'] !== null) {
                            $updates['lecture'] = (int) $sData['lecture'];
                        }
                        if (array_key_exists('laboratory', $sData) && $sData['laboratory'] !== null) {
                            $updates['laboratory'] = (int) $sData['laboratory'];
                        }
                        if (array_key_exists('academic_year', $sData) && $sData['academic_year'] !== null) {
                            $updates['academic_year'] = (int) $sData['academic_year'];
                        }
                        if (array_key_exists('semester', $sData) && $sData['semester'] !== null) {
                            $updates['semester'] = (int) $sData['semester'];
                        }
                        if (array_key_exists('classification', $sData) && $sData['classification'] !== null) {
                            $updates['classification'] = (string) $sData['classification'];
                        }
                        if (array_key_exists('is_credited', $sData) && $sData['is_credited'] !== null) {
                            $updates['is_credited'] = (bool) $sData['is_credited'];
                        }
                        if (array_key_exists('group', $sData)) {
                            $updates['group'] = $sData['group'];
                        }

                        if ($updates !== []) {
                            $existing->update($updates);
                        }
                        $subject = $existing->refresh();
                    } else {
                        $units = (int) $sData['units'];
                        $subject = Subject::query()->create([
                            'school_id' => $school->id,
                            'code' => $code,
                            'title' => mb_trim((string) $sData['title']),
                            'units' => $units,
                            'lecture' => (int) ($sData['lecture'] ?? $units),
                            'laboratory' => (int) ($sData['laboratory'] ?? 0),
                            'academic_year' => (int) ($sData['academic_year'] ?? 1),
                            'semester' => (int) ($sData['semester'] ?? 1),
                            'course_id' => $course->id,
                            'classification' => $sData['classification'] ?? SubjectEnrolledEnum::INTERNAL->value,
                            'is_credited' => array_key_exists('is_credited', $sData) ? (bool) $sData['is_credited'] : true,
                            'group' => $sData['group'] ?? null,
                            'pre_riquisite' => [],
                        ]);
                        $createdIds[$subject->id] = true;
                    }

                    $subject->setRelation('course', $course);
                    $touchedByCourse[$course->id][$subject->id] = $subject;

                    if (array_key_exists('prerequisites', $sData) && is_array($sData['prerequisites'])) {
                        $pendingPrereqsByCourse[$course->id][$subject->id] = $sData['prerequisites'];
                    }
                }

                // Pass 2: Resolve prerequisite codes/IDs to canonical integer IDs and verify DAG per course.
                foreach ($pendingPrereqsByCourse as $courseId => $subjectPrereqs) {
                    $course = $coursesById[$courseId];
                    $overrides = [];

                    foreach ($subjectPrereqs as $subjectId => $tokens) {
                        $subject = $touchedByCourse[$courseId][$subjectId];
                        $resolvedIds = $this->resolvePrerequisiteIds(
                            $course,
                            $tokens,
                            selfSubjectId: $subjectId,
                            selfSubjectCode: $subject->code,
                        );
                        $overrides[$subjectId] = $resolvedIds;
                    }

                    $this->assertNoPrerequisiteCycle($courseId, $overrides);

                    foreach ($overrides as $subjectId => $resolvedIds) {
                        $subject = $touchedByCourse[$courseId][$subjectId];
                        $subject->update(['pre_riquisite' => $resolvedIds]);
                        $subject->refresh();
                        $subject->setRelation('course', $course);
                    }
                }

                foreach ($touchedByCourse as $courseId => $subjects) {
                    $codeMap = $this->courseSubjectCodeMap($courseId);
                    foreach ($subjects as $subject) {
                        $formatted = $this->formatSubject($subject, $codeMap);
                        if (isset($createdIds[$subject->id])) {
                            $created[] = $formatted;
                        } else {
                            $updated[] = $formatted;
                        }
                    }
                }
            });
        } catch (InvalidArgumentException $e) {
            return Response::structured(['error' => true, 'message' => $e->getMessage()]);
        }

        $payload = [
            'success' => true,
            'action' => 'batch_upsert',
            'preview' => false,
            'replayed' => false,
            'idempotency_key' => $idempotencyKey,
            'created_count' => count($created),
            'updated_count' => count($updated),
            'created' => $created,
            'updated' => $updated,
            'subjects' => array_merge($created, $updated),
        ];

        if (filled($idempotencyKey)) {
            Cache::put("mcp:batch-upsert-subjects:{$school->id}:{$idempotencyKey}", $payload, now()->addHours(24));
        }

        return Response::structured($payload);
    }

    private function handleUpdate(Request $request, User $user): ResponseFactory
    {
        $subject = $this->resolveSubject($request, $user);
        if (! $subject instanceof Subject) {
            return Response::structured(['error' => true, 'message' => 'Subject not found.']);
        }

        $validated = $request->validate([
            'new_code' => ['nullable', 'string', 'max:50'],
            'code' => ['nullable', 'string', 'max:50'],
            'title' => ['nullable', 'string', 'max:150'],
            'units' => ['nullable', 'integer', 'between:0,12'],
            'lecture' => ['nullable', 'integer', 'between:0,40'],
            'laboratory' => ['nullable', 'integer', 'between:0,40'],
            'academic_year' => ['nullable', 'integer', 'between:1,6'],
            'semester' => ['nullable', 'integer', 'in:1,2,3'],
            'target_course_id' => ['nullable', 'integer'],
            'target_course_code' => ['nullable', 'string', 'max:50'],
            'classification' => ['nullable', Rule::enum(SubjectEnrolledEnum::class)],
            'is_credited' => ['nullable', 'boolean'],
            'group' => ['nullable', 'string', 'max:255'],
            'prerequisites' => ['nullable', 'array'],
            'prerequisites.*' => ['required'],
        ]);

        $school = $this->school(forMutation: true);
        $targetCourse = $subject->course ?? Course::query()->withoutSchoolScope()->find($subject->course_id);

        if (isset($validated['target_course_id']) || filled($validated['target_course_code'] ?? null)) {
            try {
                $targetCourse = $this->resolveCourseForOperation(
                    $school,
                    $user,
                    $validated['target_course_id'] ?? null,
                    $validated['target_course_code'] ?? null,
                    allowDefault: false,
                );
            } catch (InvalidArgumentException $e) {
                return Response::structured(['error' => true, 'message' => $e->getMessage()]);
            }
        }

        if (! $targetCourse instanceof Course) {
            return Response::structured(['error' => true, 'message' => 'Subject program could not be resolved.']);
        }

        // Determine if subject code is being renamed: explicit new_code, or code passed alongside subject_id.
        $newCode = null;
        if (filled($validated['new_code'] ?? null)) {
            $newCode = mb_strtoupper(mb_trim((string) $validated['new_code']));
        } elseif ($request->get('subject_id') !== null && filled($validated['code'] ?? null)) {
            $candidateCode = mb_strtoupper(mb_trim((string) $validated['code']));
            if ($candidateCode !== mb_strtoupper(mb_trim((string) $subject->code))) {
                $newCode = $candidateCode;
            }
        }

        $effectiveCode = $newCode ?? mb_strtoupper(mb_trim((string) $subject->code));

        // Enforce code uniqueness within the target program when renaming or moving program.
        if ($newCode !== null || (int) $targetCourse->id !== (int) $subject->course_id) {
            $conflict = Subject::query()
                ->withoutSchoolScope()
                ->where('course_id', $targetCourse->id)
                ->where('code', $effectiveCode)
                ->whereKeyNot($subject->id)
                ->exists();

            if ($conflict) {
                return Response::structured([
                    'error' => true,
                    'message' => "Subject code {$effectiveCode} already exists in program {$targetCourse->code}.",
                ]);
            }
        }

        $updates = array_filter([
            'code' => $newCode,
            'title' => isset($validated['title']) ? mb_trim($validated['title']) : null,
            'units' => $validated['units'] ?? null,
            'lecture' => $validated['lecture'] ?? null,
            'laboratory' => $validated['laboratory'] ?? null,
            'academic_year' => $validated['academic_year'] ?? null,
            'semester' => $validated['semester'] ?? null,
            'course_id' => (int) $targetCourse->id !== (int) $subject->course_id ? $targetCourse->id : null,
            'classification' => $validated['classification'] ?? null,
        ], fn ($val) => $val !== null);

        if (array_key_exists('is_credited', $validated) && $validated['is_credited'] !== null) {
            $updates['is_credited'] = (bool) $validated['is_credited'];
        }
        if (array_key_exists('group', $validated)) {
            $updates['group'] = $validated['group'];
        }

        if (array_key_exists('prerequisites', $validated) && is_array($validated['prerequisites'])) {
            try {
                $resolvedPrereqs = $this->resolvePrerequisiteIds(
                    $targetCourse,
                    $validated['prerequisites'],
                    selfSubjectId: $subject->id,
                    selfSubjectCode: $effectiveCode,
                );
                $this->assertNoPrerequisiteCycle($targetCourse->id, [$subject->id => $resolvedPrereqs]);
                $updates['pre_riquisite'] = $resolvedPrereqs;
            } catch (InvalidArgumentException $e) {
                return Response::structured(['error' => true, 'message' => $e->getMessage()]);
            }
        } elseif ((int) $targetCourse->id !== (int) $subject->course_id && ! empty($subject->pre_riquisite)) {
            // Moving a subject to another program invalidates old-program prerequisite IDs unless explicitly supplied.
            $updates['pre_riquisite'] = [];
        }

        if ($updates !== []) {
            $subject->update($updates);
            $subject->refresh();
        }
        $subject->setRelation('course', $targetCourse);

        return Response::structured([
            'success' => true,
            'action' => 'update',
            'updated_fields' => array_keys($updates),
            'subject' => $this->formatSubject($subject),
        ]);
    }

    private function handleDelete(Request $request, User $user): ResponseFactory
    {
        $subject = $this->resolveSubject($request, $user);
        if (! $subject instanceof Subject) {
            return Response::structured(['error' => true, 'message' => 'Subject not found.']);
        }

        $classesCount = $subject->classes()->count();
        if ($classesCount > 0) {
            return Response::structured([
                'error' => true,
                'message' => "Cannot delete {$subject->code}; {$classesCount} active class section(s) depend on it.",
            ]);
        }

        $enrollmentsCount = $subject->subjectEnrolleds()->count();
        if ($enrollmentsCount > 0) {
            return Response::structured([
                'error' => true,
                'message' => "Cannot delete {$subject->code}; {$enrollmentsCount} student subject enrollment record(s) reference it.",
            ]);
        }

        $dependents = Subject::query()
            ->withoutSchoolScope()
            ->where('course_id', $subject->course_id)
            ->whereKeyNot($subject->id)
            ->whereNotNull('pre_riquisite')
            ->get(['id', 'code', 'pre_riquisite'])
            ->filter(function (Subject $candidate) use ($subject): bool {
                $prereqs = is_array($candidate->pre_riquisite) ? $candidate->pre_riquisite : [];
                foreach ($prereqs as $entry) {
                    if ((is_int($entry) || (is_string($entry) && ctype_digit($entry))) && (int) $entry === (int) $subject->id) {
                        return true;
                    }
                    if (is_string($entry) && strcasecmp(mb_trim($entry), (string) $subject->code) === 0) {
                        return true;
                    }
                }

                return false;
            })
            ->pluck('code')
            ->values()
            ->all();

        if ($dependents !== []) {
            return Response::structured([
                'error' => true,
                'message' => "Cannot delete {$subject->code}; it is listed as a prerequisite for: ".implode(', ', $dependents).'. Remove those prerequisite links first.',
                'dependent_subjects' => $dependents,
            ]);
        }

        if (! $this->parseBoolean($request->get('confirm', false))) {
            return Response::structured([
                'success' => true,
                'action' => 'delete_preview',
                'confirmation_required' => true,
                'message' => "Preview only: set confirm=true to permanently delete subject {$subject->code} ({$subject->title}).",
                'subject' => $this->formatSubject($subject),
            ]);
        }

        $code = $subject->code;
        $subject->delete();

        return Response::structured([
            'success' => true,
            'action' => 'delete',
            'message' => "Subject {$code} deleted.",
        ]);
    }

    private function resolveSubject(Request $request, User $user): ?Subject
    {
        $school = $this->school();
        $scopedDepartmentId = $this->isDepartmentScopedRole($user)
            ? $this->resolveScopedDepartmentId($user)
            : null;

        $scopeToDepartment = function (?Subject $subject) use ($scopedDepartmentId): ?Subject {
            if (! $subject instanceof Subject) {
                return null;
            }
            if ($scopedDepartmentId !== null && (int) ($subject->course?->department_id ?? 0) !== $scopedDepartmentId) {
                throw new AuthorizationException('You are only permitted to access curriculum subjects in your assigned department.');
            }

            return $subject;
        };

        $id = $request->get('subject_id');
        if ($id && is_numeric($id)) {
            $found = Subject::query()->withoutSchoolScope()->with('course')->where('school_id', $school->id)->find((int) $id);
            if ($found instanceof Subject) {
                return $scopeToDepartment($found);
            }
        }

        $code = $request->get('code');
        if ($code) {
            $query = Subject::query()->withoutSchoolScope()->with('course')->where('school_id', $school->id);

            // A subject code is unique inside the program it belongs to, so
            // a lookup by code is scoped to the program when the request
            // names one.
            $courseId = $request->get('course_id');
            if ($courseId === null && filled($request->get('course_code'))) {
                $courseId = Course::query()
                    ->withoutSchoolScope()
                    ->where('school_id', $school->id)
                    ->whereRaw('UPPER(TRIM(code)) = ?', [mb_strtoupper(mb_trim((string) $request->get('course_code')))])
                    ->value('id');

                // A program that does not resolve cannot narrow the lookup.
                // Falling back to a school wide search would let the request
                // reach a subject of a different program.
                if ($courseId === null) {
                    return null;
                }
            }

            if ($courseId !== null) {
                $query->where('course_id', (int) $courseId);
            }

            $cleanCode = mb_trim((string) $code);
            $matches = $query->whereRaw('UPPER(TRIM(code)) = ?', [mb_strtoupper($cleanCode)])->limit(2)->get();

            if ($matches->count() > 1) {
                throw AmbiguousSubjectException::forCode($cleanCode);
            }

            return $scopeToDepartment($matches->first());
        }

        return null;
    }

    private function resolveCourseForOperation(
        School $school,
        User $user,
        mixed $courseId,
        mixed $courseCode,
        bool $allowDefault,
    ): Course {
        $scopedDepartmentId = $this->isDepartmentScopedRole($user)
            ? $this->resolveScopedDepartmentId($user)
            : null;

        $course = null;

        if ($courseId !== null) {
            $course = Course::query()
                ->withoutSchoolScope()
                ->where('school_id', $school->id)
                ->find((int) $courseId);

            if (! $course instanceof Course) {
                throw new InvalidArgumentException("Program {$courseId} does not belong to this school.");
            }
        } elseif (filled($courseCode)) {
            $normalizedCode = mb_strtoupper(mb_trim((string) $courseCode));
            $course = Course::query()
                ->withoutSchoolScope()
                ->where('school_id', $school->id)
                ->whereRaw('UPPER(TRIM(code)) = ?', [$normalizedCode])
                ->first();

            if (! $course instanceof Course) {
                throw new InvalidArgumentException("Program code '{$courseCode}' was not found in this school.");
            }
        } elseif ($allowDefault) {
            $query = Course::query()->withoutSchoolScope()->where('school_id', $school->id);
            if ($scopedDepartmentId !== null) {
                $query->where('department_id', $scopedDepartmentId);
            }
            $course = $query->orderBy('id')->first();

            if (! $course instanceof Course) {
                throw new InvalidArgumentException('No valid program belonging to this school was found.');
            }
        } else {
            throw new InvalidArgumentException('A valid course_id or course_code belonging to this school is required.');
        }

        if ($scopedDepartmentId !== null && (int) $course->department_id !== $scopedDepartmentId) {
            throw new AuthorizationException('You are only permitted to manage curriculum subjects in your assigned department.');
        }

        return $course;
    }

    /**
     * Resolve prerequisite tokens (subject codes or integer IDs) within the same program to canonical integer subject IDs.
     *
     * @param  array<int, mixed>  $tokens
     * @param  array<string, int>  $extraCodeToId
     * @return list<int>
     */
    private function resolvePrerequisiteIds(
        Course $course,
        array $tokens,
        ?int $selfSubjectId = null,
        ?string $selfSubjectCode = null,
        array $extraCodeToId = [],
    ): array {
        if ($tokens === []) {
            return [];
        }

        $courseSubjects = Subject::query()
            ->withoutSchoolScope()
            ->where('course_id', $course->id)
            ->get(['id', 'code']);

        $byId = [];
        $byCode = $extraCodeToId;
        foreach ($courseSubjects as $sub) {
            $byId[(int) $sub->id] = (int) $sub->id;
            $byCode[mb_strtoupper(mb_trim((string) $sub->code))] = (int) $sub->id;
        }
        foreach ($extraCodeToId as $virtualId) {
            $byId[$virtualId] = $virtualId;
        }

        $resolved = [];
        $normalizedSelfCode = $selfSubjectCode !== null ? mb_strtoupper(mb_trim($selfSubjectCode)) : null;

        foreach ($tokens as $token) {
            $raw = is_scalar($token) ? mb_trim((string) $token) : '';
            if ($raw === '' || in_array(mb_strtolower($raw), ['none', 'n/a', 'na', '-'], true)) {
                continue;
            }

            $upper = mb_strtoupper($raw);
            if ($normalizedSelfCode !== null && $upper === $normalizedSelfCode) {
                throw new InvalidArgumentException("Subject {$normalizedSelfCode} cannot be its own prerequisite.");
            }

            $matchedId = null;
            if ((is_int($token) || ctype_digit($raw)) && isset($byId[(int) $raw])) {
                $matchedId = $byId[(int) $raw];
            } elseif (isset($byCode[$upper])) {
                $matchedId = $byCode[$upper];
            }

            if ($matchedId === null) {
                throw new InvalidArgumentException("Prerequisite '{$raw}' was not found in program {$course->code}.");
            }

            if ($selfSubjectId !== null && $matchedId === $selfSubjectId) {
                throw new InvalidArgumentException('A subject cannot be its own prerequisite.');
            }

            $resolved[] = $matchedId;
        }

        return array_values(array_unique($resolved));
    }

    /**
     * Validate that the prerequisite graph for a program remains acyclic (DAG).
     *
     * @param  array<int, list<int>>  $overridesBySubjectId
     * @param  array<int, string>  $virtualLabels
     */
    private function assertNoPrerequisiteCycle(int $courseId, array $overridesBySubjectId, array $virtualLabels = []): void
    {
        $subjects = Subject::query()
            ->withoutSchoolScope()
            ->where('course_id', $courseId)
            ->get(['id', 'code', 'pre_riquisite']);

        $codeToId = [];
        $labels = $virtualLabels;
        foreach ($subjects as $sub) {
            $codeToId[mb_strtoupper(mb_trim((string) $sub->code))] = (int) $sub->id;
            $labels[(int) $sub->id] = (string) $sub->code;
        }

        /** @var array<int, list<int>> $edges */
        $edges = [];
        foreach ($subjects as $sub) {
            $prereqs = is_array($sub->pre_riquisite) ? $sub->pre_riquisite : [];
            $normalized = [];
            foreach ($prereqs as $entry) {
                if ((is_int($entry) || (is_string($entry) && ctype_digit($entry))) && (int) $entry > 0) {
                    $normalized[] = (int) $entry;
                } elseif (is_string($entry) && isset($codeToId[mb_strtoupper(mb_trim($entry))])) {
                    $normalized[] = $codeToId[mb_strtoupper(mb_trim($entry))];
                }
            }
            $edges[(int) $sub->id] = array_values(array_unique($normalized));
        }

        foreach ($overridesBySubjectId as $subjectId => $prereqIds) {
            $edges[$subjectId] = $prereqIds;
        }

        $visited = [];
        $inPath = [];

        $visit = function (int $node) use (&$visit, &$visited, &$inPath, $edges, $labels): void {
            if (isset($inPath[$node])) {
                $label = $labels[$node] ?? (string) $node;
                throw new InvalidArgumentException("Prerequisite cycle detected involving subject {$label}.");
            }
            if (isset($visited[$node])) {
                return;
            }
            $inPath[$node] = true;
            foreach ($edges[$node] ?? [] as $next) {
                if (isset($edges[$next])) {
                    $visit($next);
                }
            }
            unset($inPath[$node]);
            $visited[$node] = true;
        };

        foreach (array_keys($overridesBySubjectId) as $startNode) {
            $visit($startNode);
        }
    }

    /**
     * Dry-run validation for batch_upsert including cross-row prerequisite & cycle validation without writing to DB.
     *
     * @param  list<array{row: int, code: string, course: Course, existing: ?Subject, data: array<string, mixed>}>  $planned
     * @return array<string, mixed>
     */
    private function simulateBatchUpsert(array $planned): array
    {
        $wouldCreate = [];
        $wouldUpdate = [];
        $virtualIdCounter = -1;
        /** @var array<int, array<string, int>> $virtualCodeToIdByCourse */
        $virtualCodeToIdByCourse = [];
        /** @var array<int, array<int, string>> $virtualLabelsByCourse */
        $virtualLabelsByCourse = [];
        /** @var array<int, array<int, array{course: Course, code: string, tokens: list<mixed>}>> $prereqChecksByCourse */
        $prereqChecksByCourse = [];

        foreach ($planned as $item) {
            $course = $item['course'];
            $code = $item['code'];
            $existing = $item['existing'];
            $sData = $item['data'];

            if ($existing instanceof Subject) {
                $subjectId = (int) $existing->id;
                $wouldUpdate[] = [
                    'id' => $existing->id,
                    'code' => $code,
                    'program' => $course->code,
                    'title' => isset($sData['title']) ? mb_trim((string) $sData['title']) : $existing->title,
                    'units' => isset($sData['units']) ? (int) $sData['units'] : $existing->units,
                ];
            } else {
                $subjectId = $virtualIdCounter--;
                $virtualCodeToIdByCourse[$course->id][$code] = $subjectId;
                $virtualLabelsByCourse[$course->id][$subjectId] = $code;
                $wouldCreate[] = [
                    'code' => $code,
                    'program' => $course->code,
                    'title' => mb_trim((string) $sData['title']),
                    'units' => (int) $sData['units'],
                    'academic_year' => (int) ($sData['academic_year'] ?? 1),
                    'semester' => (int) ($sData['semester'] ?? 1),
                ];
            }

            if (array_key_exists('prerequisites', $sData) && is_array($sData['prerequisites'])) {
                $prereqChecksByCourse[$course->id][$subjectId] = [
                    'course' => $course,
                    'code' => $code,
                    'tokens' => $sData['prerequisites'],
                ];
            }
        }

        foreach ($prereqChecksByCourse as $courseId => $checks) {
            $overrides = [];
            foreach ($checks as $subjectId => $check) {
                $overrides[$subjectId] = $this->resolvePrerequisiteIds(
                    $check['course'],
                    $check['tokens'],
                    selfSubjectId: $subjectId,
                    selfSubjectCode: $check['code'],
                    extraCodeToId: $virtualCodeToIdByCourse[$courseId] ?? [],
                );
            }
            $this->assertNoPrerequisiteCycle($courseId, $overrides, $virtualLabelsByCourse[$courseId] ?? []);
        }

        return [
            'created_count' => count($wouldCreate),
            'updated_count' => count($wouldUpdate),
            'created' => $wouldCreate,
            'updated' => $wouldUpdate,
            'subjects' => array_merge($wouldCreate, $wouldUpdate),
        ];
    }

    /** @return array<int, string> */
    private function courseSubjectCodeMap(int $courseId): array
    {
        return Subject::query()
            ->withoutSchoolScope()
            ->where('course_id', $courseId)
            ->pluck('code', 'id')
            ->mapWithKeys(static fn ($code, $id): array => [(int) $id => (string) $code])
            ->all();
    }

    /**
     * @param  array<int, string>|null  $courseCodeMap
     * @return array<string, mixed>
     */
    private function formatSubject(Subject $subject, ?array $courseCodeMap = null): array
    {
        $rawPrereqs = is_array($subject->pre_riquisite) ? $subject->pre_riquisite : [];
        $codeMap = $courseCodeMap ?? ($subject->course_id ? $this->courseSubjectCodeMap((int) $subject->course_id) : []);

        $prereqIds = [];
        $prereqCodes = [];
        foreach ($rawPrereqs as $entry) {
            if ((is_int($entry) || (is_string($entry) && ctype_digit($entry))) && (int) $entry > 0) {
                $id = (int) $entry;
                $prereqIds[] = $id;
                $prereqCodes[] = $codeMap[$id] ?? (string) $id;
            } elseif (is_string($entry) && mb_trim($entry) !== '') {
                $prereqCodes[] = mb_trim($entry);
            }
        }

        return [
            'id' => $subject->id,
            'code' => $subject->code,
            'title' => $subject->title,
            'units' => $subject->units,
            'lecture' => $subject->lecture,
            'laboratory' => $subject->laboratory,
            'academic_year' => $subject->academic_year,
            'year_level' => $subject->academic_year,
            'semester' => $subject->semester,
            'classification' => $subject->classification instanceof BackedEnum ? $subject->classification->value : $subject->classification,
            'is_credited' => (bool) $subject->is_credited,
            'group' => $subject->group,
            'course_id' => $subject->course_id,
            'program' => $subject->course?->code,
            'prerequisite_ids' => $prereqIds,
            'prerequisites' => $prereqCodes,
        ];
    }
}
