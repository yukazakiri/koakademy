<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Course;
use App\Models\CourseType;
use App\Models\Department;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use App\Services\CurriculumCapabilityResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Manage academic degree programs / curriculum definitions: list or inspect programs, create new programs, update curriculum metadata (title, code, curriculum_year, department, tuition rates, CHED/TESDA fields), toggle active status, or recalculate program units from curriculum subjects.')]
#[IsDestructive]
#[IsIdempotent]
final class ManageCurriculumProgramTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(private ?CurriculumCapabilityResolver $resolver = null)
    {
        $this->resolver ??= app(CurriculumCapabilityResolver::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin(['ViewAny:Course', 'View:Course', 'Create:Course', 'Update:Course']);
    }

    public function handle(Request $request): ResponseFactory
    {
        $action = mb_strtolower((string) $request->get('action'));

        if ($action === 'list') {
            $user = $this->requireAdmin($request);
            $this->requireAnyPermission($user, ['ViewAny:Course', 'View:Course'], 'You are not permitted to list curriculum programs.');

            return $this->handleList($request, $user);
        }

        if ($action === 'get') {
            $user = $this->requireAdmin($request);
            $this->requirePermission($user, 'View:Course', 'You are not permitted to view curriculum program details.');

            return $this->handleGet($request, $user);
        }

        $user = $this->requireAdminWrite($request);

        if ($action === 'create') {
            $this->requirePermission($user, 'Create:Course', 'You are not permitted to create curriculum programs.');
        } else {
            $this->requirePermission($user, 'Update:Course', 'You are not permitted to modify curriculum programs.');
        }

        return match ($action) {
            'create' => $this->handleCreate($request, $user),
            'update' => $this->handleUpdate($request, $user),
            'toggle_status' => $this->handleToggleStatus($request, $user),
            'sync_units' => $this->handleSyncUnits($request, $user),
            default => Response::structured([
                'error' => true,
                'message' => "Unsupported action '{$action}'. Valid: list, get, create, update, toggle_status, sync_units.",
            ]),
        };
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list', 'get', 'create', 'update', 'toggle_status', 'sync_units'])->required()->description('Operation: list, get, create, update, toggle_status, sync_units.'),
            'course_id' => $schema->integer()->min(1)->description('Program database ID (for get, update, toggle_status, sync_units).'),
            'course_code' => $schema->string()->description('Program code in the active school (for get, update, toggle_status, sync_units).'),
            'code' => $schema->string()->description('Program code when creating a program (e.g. BSCS, BSIT).'),
            'new_code' => $schema->string()->description('New program code when renaming an existing program during update.'),
            'title' => $schema->string()->description('Full program title.'),
            'description' => $schema->string()->description('Program description.'),
            'department_id' => $schema->integer()->min(1)->description('Department database ID in the active school.'),
            'department_code' => $schema->string()->description('Department code in the active school (alternative to department_id).'),
            'course_type_id' => $schema->integer()->min(1)->description('Course type database ID.'),
            'curriculum_kind' => $schema->string()->enum(['program', 'tesda_qualification', 'grade_pathway', 'senior_high_pathway', 'legacy'])->description('Curriculum pathway kind.'),
            'curriculum_stage' => $schema->string()->description('Stage label for K-12 / SHS pathways.'),
            'curriculum_year' => $schema->string()->description('Curriculum revision year (e.g. "2024 - 2025").'),
            'units' => $schema->integer()->min(0)->description('Total curriculum credit units.'),
            'year_level' => $schema->integer()->min(1)->max(12)->description('Maximum year/grade level of the curriculum.'),
            'semester' => $schema->integer()->enum([1, 2, 3])->description('Default semester count/start.'),
            'lec_per_unit' => $schema->number()->min(0)->description('Tuition rate per lecture unit.'),
            'lab_per_unit' => $schema->number()->min(0)->description('Tuition rate per laboratory unit.'),
            'miscellaneous' => $schema->number()->min(0)->description('Program miscellaneous fee amount.'),
            'remarks' => $schema->string()->description('Administrative remarks on the curriculum.'),
            'ched_program_code' => $schema->string()->description('CHED program code for regulatory reporting.'),
            'ched_major' => $schema->string()->description('CHED major/specialization name.'),
            'duration_years' => $schema->number()->min(0.5)->max(10)->description('Normal program duration in years.'),
            'duration_hours' => $schema->integer()->min(1)->max(65535)->description('Total training hours (e.g. TESDA qualifications).'),
            'internship_hours' => $schema->integer()->min(0)->max(65535)->description('Required internship/OJT hours.'),
            'qualification_level' => $schema->string()->description('Qualification level (e.g. NC II, PQF Level 5).'),
            'tesda_program_type' => $schema->string()->enum(['national_certificate', 'diploma'])->description('TESDA program classification.'),
            'is_active' => $schema->boolean()->description('Active status (for create, update, or explicit target on toggle_status).'),
            'sync_units' => $schema->boolean()->description('When true on update, also recalculates total units and year_level from current curriculum subjects.'),
            'include_inactive' => $schema->boolean()->description('When true for list, includes inactive programs.'),
            'search' => $schema->string()->description('Optional search query by program code or title for list.'),
            'limit' => $schema->integer()->min(1)->max(100)->description('Maximum programs to return for list (default 50).'),
            'idempotency_key' => $schema->string()->description('Optional idempotency key for safe retries on create.'),
        ];
    }

    private function handleList(Request $request, User $user): ResponseFactory
    {
        $validated = $request->validate([
            'department_id' => ['nullable', 'integer', 'min:1'],
            'curriculum_kind' => ['nullable', 'string', 'in:program,tesda_qualification,grade_pathway,senior_high_pathway,legacy'],
            'search' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $school = $this->school();
        $departmentId = $this->resolveScopedDepartmentId($user, isset($validated['department_id']) ? (int) $validated['department_id'] : null);
        $includeInactive = $this->parseBoolean($request->get('include_inactive', false));
        $limit = (int) ($validated['limit'] ?? 50);

        $query = Course::query()
            ->withoutSchoolScope()
            ->with(['department:id,code,name', 'courseType:id,name'])
            ->withCount('subjects')
            ->withSum('subjects', 'units')
            ->where('school_id', $school->id)
            ->when(! $includeInactive, fn (Builder $q) => $q->where('is_active', true))
            ->when($departmentId !== null, fn (Builder $q) => $q->where('department_id', $departmentId))
            ->when(filled($validated['curriculum_kind'] ?? null), fn (Builder $q) => $q->where('curriculum_kind', $validated['curriculum_kind']))
            ->when(filled($validated['search'] ?? null), function (Builder $q) use ($validated): void {
                $escaped = addcslashes(mb_trim((string) $validated['search']), '%_\\');
                $term = '%'.$escaped.'%';
                $q->where(function (Builder $inner) use ($term): void {
                    $inner->where('code', 'like', $term)
                        ->orWhere('title', 'like', $term);
                });
            })
            ->orderBy('code')
            ->limit($limit);

        $programs = $query->get()->map(fn (Course $course): array => $this->formatCourse($course))->values()->all();

        return Response::structured([
            'action' => 'list',
            'school' => ['id' => $school->id, 'name' => $school->name],
            'count' => count($programs),
            'programs' => $programs,
        ]);
    }

    private function handleGet(Request $request, User $user): ResponseFactory
    {
        $school = $this->school();
        $course = $this->resolveCourse($request, $school, $user);

        if (! $course instanceof Course) {
            return Response::structured(['found' => false, 'message' => 'Program not found in the selected school.']);
        }

        $breakdown = Subject::query()
            ->withoutSchoolScope()
            ->where('course_id', $course->id)
            ->selectRaw('academic_year, semester, COUNT(*) as subjects_count, COALESCE(SUM(units), 0) as total_units')
            ->groupBy('academic_year', 'semester')
            ->orderBy('academic_year')
            ->orderBy('semester')
            ->get()
            ->map(static fn ($row): array => [
                'academic_year' => (int) $row->academic_year,
                'semester' => (int) $row->semester,
                'subjects_count' => (int) $row->subjects_count,
                'total_units' => (int) $row->total_units,
            ])
            ->values()
            ->all();

        return Response::structured([
            'found' => true,
            'action' => 'get',
            'program' => $this->formatCourse($course),
            'curriculum_summary' => $breakdown,
        ]);
    }

    private function handleCreate(Request $request, User $user): ResponseFactory
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:50'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'department_id' => ['nullable', 'integer', 'min:1'],
            'department_code' => ['nullable', 'string', 'max:50'],
            'course_type_id' => ['nullable', 'integer', 'min:1'],
            'curriculum_kind' => ['nullable', 'string', 'in:program,tesda_qualification,grade_pathway,senior_high_pathway,legacy'],
            'curriculum_stage' => ['nullable', 'string', 'max:50'],
            'curriculum_year' => ['nullable', 'string', 'max:100'],
            'units' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'year_level' => ['nullable', 'integer', 'min:1', 'max:12'],
            'semester' => ['nullable', 'integer', 'in:1,2,3'],
            'lec_per_unit' => ['nullable', 'numeric', 'between:0,9999999'],
            'lab_per_unit' => ['nullable', 'numeric', 'between:0,9999999'],
            'miscellaneous' => ['nullable', 'numeric', 'between:0,9999999'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'ched_program_code' => ['nullable', 'string', 'max:100'],
            'ched_major' => ['nullable', 'string', 'max:150'],
            'duration_years' => ['nullable', 'numeric', 'min:0.5', 'max:10'],
            'duration_hours' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'internship_hours' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'qualification_level' => ['nullable', 'string', 'max:50'],
            'tesda_program_type' => ['nullable', 'string', 'in:national_certificate,diploma'],
            'is_active' => ['nullable', 'boolean'],
            'idempotency_key' => ['nullable', 'string', 'max:96'],
        ]);

        $school = $this->school(forMutation: true);
        $idempotencyKey = $validated['idempotency_key'] ?? null;

        if (filled($idempotencyKey)) {
            $cacheKey = "mcp:create-course:{$school->id}:{$idempotencyKey}";
            $cachedCourseId = Cache::get($cacheKey);
            if ($cachedCourseId !== null) {
                $existingCourse = Course::query()
                    ->withoutSchoolScope()
                    ->with(['department:id,code,name', 'courseType:id,name'])
                    ->withCount('subjects')
                    ->withSum('subjects', 'units')
                    ->where('school_id', $school->id)
                    ->find((int) $cachedCourseId);

                if ($existingCourse instanceof Course) {
                    return Response::structured([
                        'success' => true,
                        'action' => 'create',
                        'replayed' => true,
                        'idempotency_key' => $idempotencyKey,
                        'program' => $this->formatCourse($existingCourse),
                    ]);
                }
            }
        }

        $code = mb_strtoupper(mb_trim($validated['code']));
        if (Course::query()->withoutSchoolScope()->where('school_id', $school->id)->whereRaw('UPPER(TRIM(code)) = ?', [$code])->exists()) {
            return Response::structured([
                'error' => true,
                'message' => "Program code {$code} already exists in this school.",
            ]);
        }

        try {
            $departmentId = $this->resolveDepartmentId($school, $user, $validated['department_id'] ?? null, $validated['department_code'] ?? null);
        } catch (InvalidArgumentException $e) {
            return Response::structured(['error' => true, 'message' => $e->getMessage()]);
        }

        $courseTypeId = $validated['course_type_id'] ?? null;
        if ($courseTypeId !== null && ! CourseType::query()->whereKey((int) $courseTypeId)->exists()) {
            return Response::structured(['error' => true, 'message' => "Course type {$courseTypeId} was not found."]);
        }

        $miscValue = isset($validated['miscellaneous']) ? (string) $validated['miscellaneous'] : null;

        $course = DB::transaction(function () use ($validated, $school, $code, $departmentId, $courseTypeId, $miscValue, $idempotencyKey): Course {
            $created = Course::query()->create([
                'school_id' => $school->id,
                'code' => $code,
                'title' => mb_trim($validated['title']),
                'description' => $validated['description'] ?? '',
                'department_id' => $departmentId,
                'course_type_id' => $courseTypeId,
                'curriculum_kind' => $validated['curriculum_kind'] ?? 'program',
                'curriculum_stage' => $validated['curriculum_stage'] ?? null,
                'curriculum_year' => $validated['curriculum_year'] ?? null,
                'units' => (int) ($validated['units'] ?? 0),
                'year_level' => (int) ($validated['year_level'] ?? 4),
                'semester' => (int) ($validated['semester'] ?? 1),
                'lec_per_unit' => isset($validated['lec_per_unit']) ? (string) $validated['lec_per_unit'] : null,
                'lab_per_unit' => isset($validated['lab_per_unit']) ? (string) $validated['lab_per_unit'] : null,
                'miscellaneous' => $miscValue,
                'miscelaneous' => $miscValue,
                'remarks' => $validated['remarks'] ?? null,
                'ched_program_code' => $validated['ched_program_code'] ?? null,
                'ched_major' => $validated['ched_major'] ?? null,
                'duration_years' => $validated['duration_years'] ?? null,
                'duration_hours' => $validated['duration_hours'] ?? null,
                'internship_hours' => $validated['internship_hours'] ?? null,
                'qualification_level' => $validated['qualification_level'] ?? null,
                'tesda_program_type' => $validated['tesda_program_type'] ?? null,
                'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true,
            ]);

            if (filled($idempotencyKey)) {
                Cache::put("mcp:create-course:{$school->id}:{$idempotencyKey}", $created->id, now()->addDays(7));
            }

            return $created;
        });

        $course->load(['department:id,code,name', 'courseType:id,name'])->loadCount('subjects')->loadSum('subjects', 'units');

        return Response::structured([
            'success' => true,
            'action' => 'create',
            'replayed' => false,
            'idempotency_key' => $idempotencyKey,
            'program' => $this->formatCourse($course),
        ]);
    }

    private function handleUpdate(Request $request, User $user): ResponseFactory
    {
        $school = $this->school(forMutation: true);
        $course = $this->resolveCourse($request, $school, $user);

        if (! $course instanceof Course) {
            return Response::structured(['error' => true, 'message' => 'Program not found in the selected school.']);
        }

        $validated = $request->validate([
            'new_code' => ['nullable', 'string', 'max:50'],
            'code' => ['nullable', 'string', 'max:50'],
            'title' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'department_id' => ['nullable', 'integer', 'min:1'],
            'department_code' => ['nullable', 'string', 'max:50'],
            'course_type_id' => ['nullable', 'integer', 'min:1'],
            'curriculum_kind' => ['nullable', 'string', 'in:program,tesda_qualification,grade_pathway,senior_high_pathway,legacy'],
            'curriculum_stage' => ['nullable', 'string', 'max:50'],
            'curriculum_year' => ['nullable', 'string', 'max:100'],
            'units' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'year_level' => ['nullable', 'integer', 'min:1', 'max:12'],
            'semester' => ['nullable', 'integer', 'in:1,2,3'],
            'lec_per_unit' => ['nullable', 'numeric', 'between:0,9999999'],
            'lab_per_unit' => ['nullable', 'numeric', 'between:0,9999999'],
            'miscellaneous' => ['nullable', 'numeric', 'between:0,9999999'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'ched_program_code' => ['nullable', 'string', 'max:100'],
            'ched_major' => ['nullable', 'string', 'max:150'],
            'duration_years' => ['nullable', 'numeric', 'min:0.5', 'max:10'],
            'duration_hours' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'internship_hours' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'qualification_level' => ['nullable', 'string', 'max:50'],
            'tesda_program_type' => ['nullable', 'string', 'in:national_certificate,diploma'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $newCode = null;
        if (filled($validated['new_code'] ?? null)) {
            $newCode = mb_strtoupper(mb_trim($validated['new_code']));
        } elseif ($request->get('course_id') !== null && filled($validated['code'] ?? null)) {
            $candidate = mb_strtoupper(mb_trim($validated['code']));
            if ($candidate !== mb_strtoupper(mb_trim((string) $course->code))) {
                $newCode = $candidate;
            }
        }

        if ($newCode !== null) {
            $conflict = Course::query()
                ->withoutSchoolScope()
                ->where('school_id', $school->id)
                ->whereRaw('UPPER(TRIM(code)) = ?', [$newCode])
                ->whereKeyNot($course->id)
                ->exists();

            if ($conflict) {
                return Response::structured(['error' => true, 'message' => "Program code {$newCode} already exists in this school."]);
            }
        }

        $departmentId = null;
        if (isset($validated['department_id']) || filled($validated['department_code'] ?? null)) {
            try {
                $departmentId = $this->resolveDepartmentId($school, $user, $validated['department_id'] ?? null, $validated['department_code'] ?? null);
            } catch (InvalidArgumentException $e) {
                return Response::structured(['error' => true, 'message' => $e->getMessage()]);
            }
        }

        if (isset($validated['course_type_id']) && ! CourseType::query()->whereKey((int) $validated['course_type_id'])->exists()) {
            return Response::structured(['error' => true, 'message' => "Course type {$validated['course_type_id']} was not found."]);
        }

        $updates = array_filter([
            'code' => $newCode,
            'title' => isset($validated['title']) ? mb_trim($validated['title']) : null,
            'description' => $validated['description'] ?? null,
            'department_id' => $departmentId,
            'course_type_id' => $validated['course_type_id'] ?? null,
            'curriculum_kind' => $validated['curriculum_kind'] ?? null,
            'curriculum_stage' => $validated['curriculum_stage'] ?? null,
            'curriculum_year' => $validated['curriculum_year'] ?? null,
            'units' => $validated['units'] ?? null,
            'year_level' => $validated['year_level'] ?? null,
            'semester' => $validated['semester'] ?? null,
            'lec_per_unit' => isset($validated['lec_per_unit']) ? (string) $validated['lec_per_unit'] : null,
            'lab_per_unit' => isset($validated['lab_per_unit']) ? (string) $validated['lab_per_unit'] : null,
            'miscellaneous' => isset($validated['miscellaneous']) ? (string) $validated['miscellaneous'] : null,
            'miscelaneous' => isset($validated['miscellaneous']) ? (string) $validated['miscellaneous'] : null,
            'remarks' => $validated['remarks'] ?? null,
            'ched_program_code' => $validated['ched_program_code'] ?? null,
            'ched_major' => $validated['ched_major'] ?? null,
            'duration_years' => $validated['duration_years'] ?? null,
            'duration_hours' => $validated['duration_hours'] ?? null,
            'internship_hours' => $validated['internship_hours'] ?? null,
            'qualification_level' => $validated['qualification_level'] ?? null,
            'tesda_program_type' => $validated['tesda_program_type'] ?? null,
        ], fn ($val) => $val !== null);

        if (array_key_exists('is_active', $validated) && $validated['is_active'] !== null) {
            $updates['is_active'] = (bool) $validated['is_active'];
        }

        if ($this->parseBoolean($request->get('sync_units', false))) {
            $stats = $this->computeSubjectTotals($course);
            $updates['units'] = $stats['total_units'];
            if ($stats['max_year'] > 0) {
                $updates['year_level'] = $stats['max_year'];
            }
        }

        if ($updates !== []) {
            $course->update($updates);
            $course->refresh();
        }

        $course->load(['department:id,code,name', 'courseType:id,name'])->loadCount('subjects')->loadSum('subjects', 'units');

        return Response::structured([
            'success' => true,
            'action' => 'update',
            'updated_fields' => array_keys($updates),
            'program' => $this->formatCourse($course),
        ]);
    }

    private function handleToggleStatus(Request $request, User $user): ResponseFactory
    {
        $school = $this->school(forMutation: true);
        $course = $this->resolveCourse($request, $school, $user);

        if (! $course instanceof Course) {
            return Response::structured(['error' => true, 'message' => 'Program not found in the selected school.']);
        }

        $targetActive = $request->get('is_active') !== null
            ? $this->parseBoolean($request->get('is_active'))
            : ! (bool) $course->is_active;

        $course->update(['is_active' => $targetActive]);
        $course->refresh()->load(['department:id,code,name', 'courseType:id,name'])->loadCount('subjects')->loadSum('subjects', 'units');

        return Response::structured([
            'success' => true,
            'action' => 'toggle_status',
            'message' => sprintf('Program %s is now %s.', $course->code, $course->is_active ? 'active' : 'inactive'),
            'program' => $this->formatCourse($course),
        ]);
    }

    private function handleSyncUnits(Request $request, User $user): ResponseFactory
    {
        $school = $this->school(forMutation: true);
        $course = $this->resolveCourse($request, $school, $user);

        if (! $course instanceof Course) {
            return Response::structured(['error' => true, 'message' => 'Program not found in the selected school.']);
        }

        $previousUnits = (int) $course->units;
        $previousYearLevel = (int) $course->year_level;
        $stats = $this->computeSubjectTotals($course);

        $updates = ['units' => $stats['total_units']];
        if ($stats['max_year'] > 0) {
            $updates['year_level'] = $stats['max_year'];
        }

        $course->update($updates);
        $course->refresh()->load(['department:id,code,name', 'courseType:id,name'])->loadCount('subjects')->loadSum('subjects', 'units');

        return Response::structured([
            'success' => true,
            'action' => 'sync_units',
            'previous_units' => $previousUnits,
            'previous_year_level' => $previousYearLevel,
            'subjects_count' => $stats['subjects_count'],
            'program' => $this->formatCourse($course),
        ]);
    }

    private function resolveCourse(Request $request, School $school, User $user): ?Course
    {
        $query = Course::query()
            ->withoutSchoolScope()
            ->with(['department:id,code,name', 'courseType:id,name'])
            ->withCount('subjects')
            ->withSum('subjects', 'units')
            ->where('school_id', $school->id);

        $course = null;
        $courseId = $request->get('course_id');
        if ($courseId !== null && is_numeric($courseId)) {
            $course = (clone $query)->find((int) $courseId);
        } elseif (filled($request->get('course_code'))) {
            $normalizedCode = mb_strtoupper(mb_trim((string) $request->get('course_code')));
            $course = (clone $query)->whereRaw('UPPER(TRIM(code)) = ?', [$normalizedCode])->first();
        }

        if (! $course instanceof Course) {
            return null;
        }

        if ($this->isDepartmentScopedRole($user)) {
            $scopedDepartmentId = $this->resolveScopedDepartmentId($user);
            if ((int) $course->department_id !== $scopedDepartmentId) {
                throw new AuthorizationException('You are only permitted to access programs in your assigned department.');
            }
        }

        return $course;
    }

    private function resolveDepartmentId(School $school, User $user, mixed $departmentId, mixed $departmentCode): ?int
    {
        if ($this->isDepartmentScopedRole($user)) {
            $pinned = $this->resolveScopedDepartmentId($user, $departmentId !== null ? (int) $departmentId : null);

            if (filled($departmentCode)) {
                $dept = Department::query()
                    ->withoutSchoolScope()
                    ->where('school_id', $school->id)
                    ->whereRaw('UPPER(TRIM(code)) = ?', [mb_strtoupper(mb_trim((string) $departmentCode))])
                    ->first();

                if (! $dept instanceof Department || (int) $dept->id !== $pinned) {
                    throw new AuthorizationException('You are only permitted to assign programs to your own department.');
                }
            }

            return $pinned;
        }

        if ($departmentId !== null) {
            $exists = Department::query()
                ->withoutSchoolScope()
                ->where('school_id', $school->id)
                ->whereKey((int) $departmentId)
                ->exists();

            if (! $exists) {
                throw new InvalidArgumentException("Department {$departmentId} does not belong to this school.");
            }

            return (int) $departmentId;
        }

        if (filled($departmentCode)) {
            $dept = Department::query()
                ->withoutSchoolScope()
                ->where('school_id', $school->id)
                ->whereRaw('UPPER(TRIM(code)) = ?', [mb_strtoupper(mb_trim((string) $departmentCode))])
                ->first();

            if (! $dept instanceof Department) {
                throw new InvalidArgumentException("Department code '{$departmentCode}' was not found in this school.");
            }

            return (int) $dept->id;
        }

        return null;
    }

    /** @return array{subjects_count: int, total_units: int, max_year: int} */
    private function computeSubjectTotals(Course $course): array
    {
        $row = Subject::query()
            ->withoutSchoolScope()
            ->where('course_id', $course->id)
            ->selectRaw('COUNT(*) as subjects_count, COALESCE(SUM(units), 0) as total_units, COALESCE(MAX(academic_year), 0) as max_year')
            ->first();

        return [
            'subjects_count' => (int) ($row?->subjects_count ?? 0),
            'total_units' => (int) ($row?->total_units ?? 0),
            'max_year' => (int) ($row?->max_year ?? 0),
        ];
    }

    /** @return array<string, mixed> */
    private function formatCourse(Course $course): array
    {
        return [
            'id' => $course->id,
            'code' => $course->code,
            'title' => $course->title,
            'description' => $course->description,
            'department_id' => $course->department_id,
            'department_code' => $course->department?->code,
            'department_name' => $course->department?->name,
            'course_type_id' => $course->course_type_id,
            'course_type' => $course->courseType?->name,
            'curriculum_kind' => $this->resolver->kindForCourse($course),
            'curriculum_stage' => $course->curriculum_stage,
            'curriculum_year' => $course->curriculum_year,
            'units' => (int) $course->units,
            'subjects_count' => (int) ($course->subjects_count ?? $course->subjects()->count()),
            'subjects_total_units' => (int) ($course->subjects_sum_units ?? 0),
            'year_level' => (int) $course->year_level,
            'semester' => (int) $course->semester,
            'lec_per_unit' => $course->lec_per_unit,
            'lab_per_unit' => $course->lab_per_unit,
            'miscellaneous' => $course->miscelaneous ?? $course->miscellaneous,
            'remarks' => $course->remarks,
            'ched_program_code' => $course->ched_program_code,
            'ched_major' => $course->ched_major,
            'duration_years' => $course->duration_years,
            'duration_hours' => $course->duration_hours,
            'internship_hours' => $course->internship_hours,
            'qualification_level' => $course->qualification_level,
            'tesda_program_type' => $course->tesda_program_type,
            'is_active' => (bool) $course->is_active,
        ];
    }
}
