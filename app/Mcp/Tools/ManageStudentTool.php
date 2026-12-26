<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\Gender;
use App\Enums\StudentStatus;
use App\Enums\StudentType;
use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentConfigurationService;
use App\Services\StudentDataTransferService;
use App\Services\StudentProgramResolver;
use App\Support\RegistrarStudentProfileWorkbook;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Throwable;

#[Description('Manage student lifecycle: create, update, batch upsert, archive, soft-delete, restore, transfer records between students, or retrieve detailed profile and special equity fields. Requires MCP write key and appropriate registrar permissions.')]
#[IsDestructive]
#[IsIdempotent]
final class ManageStudentTool extends Tool
{
    use AuthorizesMcpRequests;

    /**
     * Special equity and origin fields this tool can read and write.
     *
     * Each key exists in RegistrarStudentProfileWorkbook::PROFILE_FIELDS, which owns the
     * authoritative option lists (CHED disability types, region codes, income brackets).
     * Rules and schema descriptions are derived from there so the two surfaces cannot drift.
     */
    private const array EQUITY_FIELDS = [
        'ethnicity',
        'region_of_origin',
        'province_of_origin',
        'city_of_origin',
        'is_indigenous_person',
        'indigenous_group',
        'is_pwd',
        'pwd_type',
        'is_solo_parent',
        'is_solo_parent_dependent',
        'is_senior_citizen',
        'is_magna_carta',
        'is_underprivileged',
        'is_first_generation',
        'family_income_bracket',
    ];

    /**
     * Equity fields where an explicit null clears the stored value.
     *
     * Booleans are excluded: they are never "cleared", a false simply records "not a member".
     */
    private const array NULLABLE_EQUITY_FIELDS = [
        'ethnicity',
        'region_of_origin',
        'province_of_origin',
        'city_of_origin',
        'indigenous_group',
        'pwd_type',
        'family_income_bracket',
    ];

    public function __construct(
        private ?StudentDataTransferService $transferService = null,
        private ?StudentProgramResolver $programResolver = null,
    ) {
        $this->transferService ??= app(StudentDataTransferService::class);
        $this->programResolver ??= app(StudentProgramResolver::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin(['View:Student', 'Create:Student', 'Update:Student', 'Delete:Student', 'Restore:Student']);
    }

    public function handle(Request $request): ResponseFactory
    {
        $action = mb_strtolower((string) $request->get('action'));

        if ($action === 'get') {
            $user = $this->requireAdmin($request);
            $this->requirePermission($user, 'View:Student', 'You are not permitted to view student records.');

            $studentId = $request->get('student_id');
            $includeTrashed = $this->parseBoolean($request->get('include_trashed', false));
            $student = $this->resolveSchoolStudent((string) $studentId, withTrashed: $includeTrashed);

            if (! $student instanceof Student) {
                return Response::structured(['found' => false, 'message' => "Student '{$studentId}' not found."]);
            }

            $canViewEquity = $this->canViewEquity($user);

            $payload = [
                'found' => true,
                'id' => $student->id,
                'student_number' => (string) $student->student_id,
                'name' => $student->full_name,
                'email' => $student->email,
                'status' => $student->status,
                'is_trashed' => $student->trashed(),
                'deleted_at' => $student->deleted_at?->toIso8601String(),
                'year_level' => $student->academic_year,
                'program' => $student->Course?->code,
                'birth_date' => $student->birth_date?->format('Y-m-d'),
                'age' => $student->age,
            ];

            if ($canViewEquity) {
                $payload['equity'] = $this->equityPayload($student);
            } else {
                $payload['equity_redacted'] = true;
            }

            return Response::structured($payload);
        }

        $user = $this->requireAdminWrite($request);
        if ($action === 'create') {
            $this->requirePermission($user, 'Create:Student', 'You are not permitted to create student records.');
        } elseif ($action === 'batch_upsert') {
            $this->requireAnyPermission($user, ['Create:Student', 'Update:Student'], 'You are not permitted to create or modify student records.');
        } elseif ($action === 'archive' || $action === 'delete') {
            $this->requirePermission($user, 'Update:Student', 'You are not permitted to archive student records.');
        } elseif ($action === 'soft_delete') {
            $this->requirePermission($user, 'Delete:Student', 'You are not permitted to soft-delete student records.');
        } elseif ($action === 'restore') {
            $this->requirePermission($user, 'Restore:Student', 'You are not permitted to restore student records.');
        } elseif ($action === 'transfer_records') {
            $this->requirePermission($user, 'Update:Student', 'You are not permitted to transfer records between students.');
        } else {
            $this->requirePermission($user, 'Update:Student', 'You are not permitted to modify student records.');
        }

        return match ($action) {
            'create' => $this->handleCreate($request, $user),
            'update' => $this->handleUpdate($request, $user),
            'batch_upsert' => $this->handleBatchUpsert($request, $user),
            'archive', 'delete' => $this->handleArchive($request),
            'soft_delete' => $this->handleSoftDelete($request),
            'restore' => $this->handleRestore($request),
            'transfer_records' => $this->handleTransferRecords($request, $user),
            default => Response::structured(['error' => true, 'message' => "Unsupported action '{$action}'. Valid: create, update, batch_upsert, archive, soft_delete, restore, transfer_records, get."]),
        };
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['create', 'update', 'batch_upsert', 'archive', 'soft_delete', 'restore', 'transfer_records', 'get'])->required()->description('Operation: create, update, batch_upsert, archive, soft_delete, restore, transfer_records, get.'),
            'students' => $schema->array()->description('List of up to 100 student rows for batch_upsert. Supports creating new students (requires first_name, last_name, email, and a verified birth_date in YYYY-MM-DD format before today) and partial updates on existing students matched by student_id, email, or lrn (birth_date is optional on updates).')->items(
                $schema->object(fn ($s) => [
                    'student_id' => $s->string()->description('Existing student database ID or student number to match for update.'),
                    'lrn' => $s->string()->description('External identifier / 12-digit Learner Reference Number.'),
                    'first_name' => $s->string()->description('Student first name (required when creating a new student).'),
                    'last_name' => $s->string()->description('Student last name (required when creating a new student).'),
                    'middle_name' => $s->string()->description('Student middle name.'),
                    'email' => $s->string()->description('Student email address (required when creating a new student; also used to match existing students).'),
                    'phone' => $s->string()->description('Contact phone number.'),
                    'address' => $s->string()->description('Mailing / residential address.'),
                    'birth_date' => $s->string()->description('Verified date of birth in YYYY-MM-DD format (before today). Required when creating a new student; optional when updating an existing student.'),
                    'course_id' => $s->integer()->description('Degree program database ID in the active school.'),
                    'course_code' => $s->string()->description('Program code in the active school (e.g. BSCS, BSHM).'),
                    'academic_year' => $s->integer()->description('Configured year or grade level.'),
                    'student_type' => $s->string()->enum(['college', 'shs', 'tesda', 'dhrt'])->description('Supported school student category.'),
                    'status' => $s->string()->description('Status: enrolled, applicant, graduated, on_leave, dropped.'),
                    'gender' => $s->string()->enum(Gender::values())->description('Gender: male, female, other, or prefer_not_to_say (case-insensitive legacy values such as Male, Female, M, F, Other, and Prefer not to say are normalized).'),
                    ...$this->equitySchemaFields($s),
                ])
            ),
            'student_id' => $schema->string()->description('Student database ID or student number.'),
            'target_student_id' => $schema->string()->description('Target student database ID or student number for transfer_records action.'),
            'enrollment_id' => $schema->integer()->description('Optional specific enrollment ID to move during transfer_records. If omitted, all records are transferred.'),
            'preview' => $schema->boolean()->description('When true for transfer_records or batch_upsert, previews affected records without modifying the database.'),
            'confirm' => $schema->boolean()->description('Confirmation flag for destructive or high-impact actions like transfer_records or soft_delete.'),
            'include_trashed' => $schema->boolean()->description('When true for get, includes soft-deleted student records.'),
            'first_name' => $schema->string()->description('Student first name.'),
            'last_name' => $schema->string()->description('Student last name.'),
            'middle_name' => $schema->string()->description('Student middle name.'),
            'email' => $schema->string()->description('Student email address.'),
            'phone' => $schema->string()->description('Contact phone number.'),
            'address' => $schema->string()->description('Mailing / residential address.'),
            'birth_date' => $schema->string()->description('Verified date of birth in YYYY-MM-DD format (before today). Required for create; optional for update (omitting preserves the existing birth_date and age).'),
            'gender' => $schema->string()->enum(Gender::values())->description('Gender: male, female, other, or prefer_not_to_say (case-insensitive legacy values such as Male, Female, M, F, Other, and Prefer not to say are normalized).'),
            'course_code' => $schema->string()->description('Degree program code in the active school (e.g. BSCS).'),
            'course_id' => $schema->integer()->description('Degree program database ID in the active school.'),
            'academic_year' => $schema->integer()->description('Configured year or grade level.'),
            'student_type' => $schema->string()->enum(['college', 'shs', 'tesda', 'dhrt'])->description('Supported school student category.'),
            'lrn' => $schema->string()->description('External identifier when enabled by the school.'),
            'status' => $schema->string()->description('Status: enrolled, applicant, graduated, on_leave, dropped.'),
            'reason' => $schema->string()->description('Reason for archiving, soft-deleting, or transferring records.'),
            'idempotency_key' => $schema->string()->description('Unique idempotency key for safe retries on create and batch_upsert.'),
            ...$this->equitySchemaFields($schema),
        ];
    }

    /** @return array<string, Type> */
    private function equitySchemaFields(JsonSchema $schema): array
    {
        return [
            'ethnicity' => $schema->string()->description('Ethnicity / ethnolinguistic group, e.g. Ilocano, Kankanaey, Ibaloi.'),
            'region_of_origin' => $this->choiceField($schema, 'region_of_origin', 'Region of origin. Accepts "CAR - Cordillera Administrative Region" style values and normalizes them.'),
            'province_of_origin' => $schema->string()->description('Province of origin.'),
            'city_of_origin' => $schema->string()->description('City / municipality of origin.'),
            'is_indigenous_person' => $schema->boolean()->description('Member of an Indigenous Peoples (IP) community.'),
            'indigenous_group' => $schema->string()->description('Indigenous group name when is_indigenous_person is true, e.g. Kankanaey, Ibaloi, Ifugao.'),
            'is_pwd' => $schema->boolean()->description('Person with Disability (PWD).'),
            'pwd_type' => $this->choiceField($schema, 'pwd_type', 'CHED disability type. Required when is_pwd is true.'),
            'is_solo_parent' => $schema->boolean()->description('Solo parent student.'),
            'is_solo_parent_dependent' => $schema->boolean()->description('Dependent of a solo parent.'),
            'is_senior_citizen' => $schema->boolean()->description('Senior citizen student.'),
            'is_magna_carta' => $schema->boolean()->description('Magna Carta of the Poor beneficiary.'),
            'is_underprivileged' => $schema->boolean()->description('Classified as underprivileged / low-income assistance.'),
            'is_first_generation' => $schema->boolean()->description('First-generation college student.'),
            'family_income_bracket' => $this->choiceField($schema, 'family_income_bracket', 'Annual household income bracket. Accepts the label form e.g. "₱250,000 and below" and normalizes to the stored key.'),
        ];
    }

    /**
     * Build a schema string field whose enum comes from the registrar workbook, so the
     * advertised options always match what the write path will accept.
     */
    private function choiceField(JsonSchema $schema, string $key, string $description): Type
    {
        $field = $this->workbookField($key);
        $options = array_keys($field['options'] ?? []);

        $type = $schema->string();

        if ($options !== []) {
            $type = $type->enum($options);
        }

        return $type->description($description.($options !== [] ? ' One of: '.implode(', ', $options).'.' : ''));
    }

    private function handleCreate(Request $request, User $user): ResponseFactory
    {
        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:500'],
            'course_id' => ['nullable', 'integer'],
            'course_code' => ['nullable', 'string', 'max:50'],
            'academic_year' => ['nullable', 'integer', 'between:1,99'],
            'student_type' => ['nullable', 'string', 'in:college,shs,tesda,dhrt'],
            'lrn' => ['nullable', 'string', 'max:32'],
            'gender' => ['nullable', 'string', 'max:32'],
            'birth_date' => ['required', 'date', 'before:today'],
            'status' => ['nullable', 'string'],
            'idempotency_key' => ['nullable', 'string', 'max:96'],
            ...$this->equityRules(),
        ]);

        try {
            $gender = $this->normalizeGender($validated['gender'] ?? null);
        } catch (InvalidArgumentException $e) {
            return Response::structured(['error' => true, 'message' => $e->getMessage()]);
        }

        $equity = $this->normalizeEquity($validated);
        if (isset($equity['__error'])) {
            return $this->equityErrorResponse('create', $equity['__error']);
        }

        $idempotencyKey = $validated['idempotency_key'] ?? null;
        if ($idempotencyKey) {
            $school = $this->school();
            $cacheKey = "mcp:create-student:{$school->id}:{$idempotencyKey}";
            $cachedStudentId = Cache::get($cacheKey);

            if ($cachedStudentId) {
                $existingStudent = Student::query()->withoutSchoolScope()->where('school_id', $school->id)->find($cachedStudentId);
                if ($existingStudent instanceof Student) {
                    return Response::structured([
                        'success' => true,
                        'action' => 'create',
                        'replayed' => true,
                        'idempotency_key' => $idempotencyKey,
                        'student' => [
                            'id' => $existingStudent->id,
                            'student_number' => (string) $existingStudent->student_id,
                            'name' => $existingStudent->full_name,
                            'email' => $existingStudent->email,
                            'status' => $existingStudent->status,
                            'birth_date' => $existingStudent->birth_date?->format('Y-m-d'),
                            'age' => $existingStudent->age,
                        ],
                    ]);
                }
            }
        }

        $school = $this->school(forMutation: true);
        $studentConfig = app(StudentConfigurationService::class);
        $studentType = StudentType::from($validated['student_type'] ?? ($studentConfig->get($school->id)['default_type'] ?? StudentType::College->value));

        try {
            $courseId = $this->programResolver->resolveId(
                $school,
                $validated['course_id'] ?? null,
                $validated['course_code'] ?? null,
                $studentType,
                required: $studentType !== StudentType::SeniorHighSchool,
            );
        } catch (InvalidArgumentException $e) {
            return Response::structured(['error' => true, 'message' => $e->getMessage()]);
        }

        $birthDate = Carbon::parse((string) $validated['birth_date']);
        $student = DB::transaction(function () use ($validated, $courseId, $studentType, $school, $idempotencyKey, $equity, $gender, $studentConfig, $birthDate) {
            $newStudentId = app(\App\Services\IdentifierGenerator::class)->assignForNewStudent([
                ...$validated, 'student_type' => $studentType->value,
                'academic_year' => $validated['academic_year'] ?? 1,
            ], $school->id);

            $newStudent = Student::query()->create([
                'student_id' => $newStudentId,
                'institution_id' => $school->id,
                'school_id' => $school->id,
                'student_type' => $studentType->value,
                'lrn' => $studentConfig->externalFor($studentType->value, $school->id)['enabled'] ? ($validated['lrn'] ?? null) : null,
                'first_name' => $validated['first_name'],
                'last_name' => $validated['last_name'],
                'middle_name' => $validated['middle_name'] ?? null,
                'email' => $validated['email'],
                'phone' => $validated['phone'] ?? null,
                'address' => $validated['address'] ?? null,
                'course_id' => $courseId,
                'academic_year' => $validated['academic_year'] ?? 1,
                'gender' => $gender ?? Gender::PreferNotToSay->value,
                'birth_date' => $birthDate->format('Y-m-d'),
                'age' => $birthDate->age,
                'status' => $validated['status'] ?? StudentStatus::Applicant->value,
                ...$equity,
            ]);

            if ($idempotencyKey) {
                Cache::put("mcp:create-student:{$school->id}:{$idempotencyKey}", $newStudent->id, now()->addDays(7));
            }

            return $newStudent;
        });

        $response = [
            'success' => true,
            'action' => 'create',
            'replayed' => false,
            'idempotency_key' => $idempotencyKey,
            'student' => [
                'id' => $student->id,
                'student_number' => (string) $student->student_id,
                'name' => $student->full_name,
                'email' => $student->email,
                'status' => $student->status,
                'birth_date' => $student->birth_date?->format('Y-m-d'),
                'age' => $student->age,
            ],
        ];

        if ($this->canViewEquity($user)) {
            $response['equity'] = $this->equityPayload($student);
        } else {
            $response['equity_redacted'] = true;
        }

        return Response::structured($response);
    }

    private function handleUpdate(Request $request, User $user): ResponseFactory
    {
        $validated = $request->validate([
            'student_id' => ['required'],
            'first_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:500'],
            'birth_date' => ['nullable', 'date', 'before:today'],
            'gender' => ['nullable', 'string', 'max:32'],
            'course_id' => ['nullable', 'integer'],
            'course_code' => ['nullable', 'string', 'max:50'],
            'student_type' => ['nullable', 'string', 'in:college,shs,tesda,dhrt'],
            'lrn' => ['nullable', 'string', 'max:32'],
            'academic_year' => ['nullable', 'integer', 'between:1,99'],
            'status' => ['nullable', 'string'],
            ...$this->equityRules(),
        ]);

        $school = $this->school(forMutation: true);
        $student = $this->resolveSchoolStudent((string) $validated['student_id'], school: $school);
        if (! $student instanceof Student) {
            return Response::structured(['error' => true, 'message' => "Student '{$validated['student_id']}' not found."]);
        }

        $studentConfig = app(StudentConfigurationService::class);
        $currentType = $student->student_type instanceof StudentType ? $student->student_type->value : (string) ($student->student_type ?? StudentType::College->value);
        $effectiveType = $validated['student_type'] ?? $currentType;

        try {
            $gender = array_key_exists('gender', $validated) && $validated['gender'] !== null
                ? $this->normalizeGender($validated['gender'])
                : null;
            $courseId = $this->programResolver->resolveId(
                $school,
                $validated['course_id'] ?? null,
                $validated['course_code'] ?? null,
                $effectiveType,
                required: false,
            );
            if ($courseId === null && $effectiveType !== $currentType) {
                if ($student->course_id === null && in_array(mb_strtolower(mb_trim((string) $effectiveType)), ['college', 'tesda'], true)) {
                    throw new InvalidArgumentException("A valid program is required when changing student_type to '{$effectiveType}'.");
                }
                $this->programResolver->assertExistingCourseCompatible($school, $student->course_id, $effectiveType);
            }
        } catch (InvalidArgumentException $e) {
            return Response::structured(['error' => true, 'message' => $e->getMessage()]);
        }

        $equity = $this->normalizeEquity($validated);
        if (isset($equity['__error'])) {
            return $this->equityErrorResponse('update', $equity['__error']);
        }

        $birthDate = filled($validated['birth_date'] ?? null)
            ? Carbon::parse((string) $validated['birth_date'])
            : null;

        $lrnValue = null;
        if (array_key_exists('lrn', $validated) && $validated['lrn'] !== null && ($studentConfig->externalFor($effectiveType, $school->id)['enabled'] ?? false)) {
            $lrnValue = mb_trim((string) $validated['lrn']);
        }

        $updates = array_filter([
            'first_name' => $validated['first_name'] ?? null,
            'last_name' => $validated['last_name'] ?? null,
            'middle_name' => $validated['middle_name'] ?? null,
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'address' => $validated['address'] ?? null,
            'birth_date' => $birthDate?->format('Y-m-d'),
            'age' => $birthDate?->age,
            'gender' => $gender,
            'course_id' => $courseId,
            'student_type' => $validated['student_type'] ?? null,
            'lrn' => $lrnValue,
            'academic_year' => $validated['academic_year'] ?? null,
            'status' => $validated['status'] ?? null,
        ], fn ($val) => $val !== null);

        // Equity values already carry their own presence semantics: booleans keep a
        // literal false, and a nullable field sent as null is an intentional clear.
        $updates += $equity;

        $studentConfig->validatePartialUpdate($updates, $student);
        $student->update($updates);
        $student->refresh();

        $response = [
            'success' => true,
            'action' => 'update',
            'updated_fields' => array_keys($updates),
            'student' => [
                'id' => $student->id,
                'student_number' => (string) $student->student_id,
                'name' => $student->full_name,
                'email' => $student->email,
                'course_id' => $student->course_id,
                'program' => $student->Course?->code,
                'year_level' => $student->academic_year,
                'status' => $student->status,
                'birth_date' => $student->birth_date?->format('Y-m-d'),
                'age' => $student->age,
            ],
        ];

        if ($this->canViewEquity($user)) {
            $response['equity'] = $this->equityPayload($student);
        } else {
            $response['equity_redacted'] = true;
        }

        return Response::structured($response);
    }

    private function handleBatchUpsert(Request $request, User $user): ResponseFactory
    {
        $prefixedEquityRules = [];
        foreach ($this->equityRules() as $field => $rules) {
            $prefixedEquityRules["students.*.{$field}"] = $rules;
        }

        $validated = $request->validate([
            'students' => ['required', 'array', 'min:1', 'max:100'],
            'students.*.first_name' => ['nullable', 'string', 'max:100'],
            'students.*.last_name' => ['nullable', 'string', 'max:100'],
            'students.*.middle_name' => ['nullable', 'string', 'max:100'],
            'students.*.email' => ['nullable', 'email', 'max:150'],
            'students.*.phone' => ['nullable', 'string', 'max:30'],
            'students.*.address' => ['nullable', 'string', 'max:500'],
            'students.*.birth_date' => ['nullable', 'date', 'before:today'],
            'students.*.student_id' => ['nullable'],
            'students.*.lrn' => ['nullable', 'string', 'max:32'],
            'students.*.course_code' => ['nullable', 'string', 'max:50'],
            'students.*.course_id' => ['nullable', 'integer'],
            'students.*.academic_year' => ['nullable', 'integer', 'between:1,99'],
            'students.*.student_type' => ['nullable', 'string', 'in:college,shs,tesda,dhrt'],
            'students.*.gender' => ['nullable'],
            'students.*.status' => ['nullable', 'string', 'max:50'],
            'idempotency_key' => ['nullable', 'string', 'max:96'],
            ...$prefixedEquityRules,
        ]);

        $school = $this->school(forMutation: true);
        $previewOnly = $this->parseBoolean($request->get('preview', false));
        $idempotencyKey = $validated['idempotency_key'] ?? null;

        if (! $previewOnly && filled($idempotencyKey)) {
            $cacheKey = "mcp:batch-upsert-students:{$school->id}:{$idempotencyKey}";
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return Response::structured([...$cached, 'replayed' => true]);
            }
        }

        $studentConfig = app(StudentConfigurationService::class);
        $defaultStudentType = (string) ($studentConfig->get($school->id)['default_type'] ?? StudentType::College->value);
        // Laravel's wildcard validation populates nested arrays in rule-evaluation order,
        // so sparse rows (e.g. partial updates missing first_name) can arrive out of index order.
        $rows = $validated['students'];
        ksort($rows);
        $created = [];
        $updated = [];
        $results = [];
        $errors = [];
        $projectedStates = [];

        foreach ($rows as $idx => $sData) {
            $rowNumber = $idx + 1;
            $rowLabel = match (true) {
                filled($sData['student_id'] ?? null) => mb_trim((string) $sData['student_id']),
                filled($sData['email'] ?? null) => mb_trim((string) $sData['email']),
                filled($sData['lrn'] ?? null) => mb_trim((string) $sData['lrn']),
                default => mb_trim(($sData['first_name'] ?? '').' '.($sData['last_name'] ?? '')),
            };
            if ($rowLabel === '') {
                $rowLabel = 'row '.$rowNumber;
            }

            try {
                $existing = $this->findExactSchoolStudentForUpsert($sData, $school);

                if ($existing instanceof Student) {
                    $this->requirePermission($user, 'Update:Student', 'You are not permitted to modify existing student records.');
                } else {
                    $this->requirePermission($user, 'Create:Student', 'You are not permitted to create student records.');
                }

                $gender = array_key_exists('gender', $sData) && $sData['gender'] !== null
                    ? $this->normalizeGender($sData['gender'])
                    : null;

                $equity = $this->normalizeEquity($sData);
                if (isset($equity['__error'])) {
                    $detail = implode('; ', array_map(
                        static fn (array $err): string => "{$err['field']}: {$err['message']}",
                        $equity['__error'],
                    ));
                    throw new InvalidArgumentException("Invalid equity values ({$detail}).");
                }

                $birthDate = filled($sData['birth_date'] ?? null)
                    ? Carbon::parse((string) $sData['birth_date'])
                    : null;

                if ($existing instanceof Student) {
                    $projected = $previewOnly ? ($projectedStates[$existing->id] ?? null) : null;
                    $currentType = $projected['student_type']
                        ?? ($existing->student_type instanceof StudentType ? $existing->student_type->value : (string) ($existing->student_type ?? $defaultStudentType));
                    $currentCourseId = $projected !== null && array_key_exists('course_id', $projected)
                        ? $projected['course_id']
                        : $existing->course_id;
                    $effectiveType = $sData['student_type'] ?? $currentType;
                    $courseId = $this->programResolver->resolveId(
                        $school,
                        $sData['course_id'] ?? null,
                        $sData['course_code'] ?? null,
                        $effectiveType,
                        required: false,
                    );
                    if ($courseId === null && $effectiveType !== $currentType) {
                        if ($currentCourseId === null && in_array(mb_strtolower(mb_trim((string) $effectiveType)), ['college', 'tesda'], true)) {
                            throw new InvalidArgumentException("A valid program is required when changing student_type to '{$effectiveType}'.");
                        }
                        $this->programResolver->assertExistingCourseCompatible($school, $currentCourseId, $effectiveType);
                    }
                    $lrnEnabled = (bool) ($studentConfig->externalFor($effectiveType, $school->id)['enabled'] ?? false);

                    $updates = array_filter([
                        'first_name' => $sData['first_name'] ?? null,
                        'last_name' => $sData['last_name'] ?? null,
                        'middle_name' => $sData['middle_name'] ?? null,
                        'email' => $sData['email'] ?? null,
                        'phone' => $sData['phone'] ?? null,
                        'address' => $sData['address'] ?? null,
                        'birth_date' => $birthDate?->format('Y-m-d'),
                        'age' => $birthDate?->age,
                        'course_id' => $courseId,
                        'academic_year' => $sData['academic_year'] ?? null,
                        'student_type' => $sData['student_type'] ?? null,
                        'lrn' => $lrnEnabled && filled($sData['lrn'] ?? null) ? mb_trim((string) $sData['lrn']) : null,
                        'status' => $sData['status'] ?? null,
                        'gender' => $gender,
                    ], fn ($val) => $val !== null);

                    $updates += $equity;

                    if ($updates !== []) {
                        $studentConfig->validatePartialUpdate($updates, $existing);
                    }

                    if ($previewOnly) {
                        $projectedStates[$existing->id] = [
                            'student_type' => $effectiveType,
                            'course_id' => $courseId ?? $currentCourseId,
                        ];
                        $updated[] = [
                            'id' => $existing->id,
                            'student_number' => (string) $existing->student_id,
                            'name' => $existing->full_name,
                            'email' => $updates['email'] ?? $existing->email,
                            'status' => $updates['status'] ?? $existing->status,
                            'birth_date' => $updates['birth_date'] ?? $existing->birth_date?->format('Y-m-d'),
                            'age' => $updates['age'] ?? $existing->age,
                            'would_update_fields' => array_keys($updates),
                        ];
                        $results[] = [
                            'row' => $rowNumber,
                            'identifier' => $rowLabel,
                            'status' => 'would_update',
                            'id' => $existing->id,
                            'student_number' => (string) $existing->student_id,
                            'email' => $updates['email'] ?? $existing->email,
                        ];
                    } else {
                        DB::transaction(function () use ($existing, $updates): void {
                            if ($updates !== []) {
                                $existing->update($updates);
                            }
                        });
                        $existing->refresh();

                        $updated[] = [
                            'id' => $existing->id,
                            'student_number' => (string) $existing->student_id,
                            'name' => $existing->full_name,
                            'email' => $existing->email,
                            'status' => $existing->status,
                            'birth_date' => $existing->birth_date?->format('Y-m-d'),
                            'age' => $existing->age,
                            'updated_fields' => array_keys($updates),
                        ];
                        $results[] = [
                            'row' => $rowNumber,
                            'identifier' => $rowLabel,
                            'status' => 'updated',
                            'id' => $existing->id,
                            'student_number' => (string) $existing->student_id,
                            'email' => $existing->email,
                            'updated_fields' => array_keys($updates),
                        ];
                    }
                } else {
                    if (blank($sData['first_name'] ?? null) || blank($sData['last_name'] ?? null) || blank($sData['email'] ?? null)) {
                        throw new InvalidArgumentException('first_name, last_name, email, and birth_date are required when creating a new student (no existing student matched student_id/email/lrn in this school).');
                    }

                    if (! $birthDate instanceof Carbon) {
                        throw new InvalidArgumentException('birth_date (YYYY-MM-DD, before today) is required when creating a new student (no existing student matched student_id/email/lrn in this school).');
                    }

                    $studentType = StudentType::from($sData['student_type'] ?? $defaultStudentType);
                    $courseId = $this->programResolver->resolveId(
                        $school,
                        $sData['course_id'] ?? null,
                        $sData['course_code'] ?? null,
                        $studentType,
                        required: $studentType !== StudentType::SeniorHighSchool,
                    );

                    if ($previewOnly) {
                        $lrnEnabled = (bool) ($studentConfig->externalFor($studentType->value, $school->id)['enabled'] ?? false);
                        $normalizedLrn = $lrnEnabled && filled($sData['lrn'] ?? null)
                            ? mb_trim((string) $sData['lrn'])
                            : null;
                        Validator::make(
                            ['lrn' => $normalizedLrn],
                            ['lrn' => $studentConfig->rules([], $studentType->value, schoolId: $school->id)['lrn']],
                        )->validate();

                        $created[] = [
                            'name' => mb_trim((string) $sData['first_name']).' '.mb_trim((string) $sData['last_name']),
                            'email' => (string) $sData['email'],
                            'course_id' => $courseId,
                            'academic_year' => (int) ($sData['academic_year'] ?? 1),
                            'status' => $sData['status'] ?? StudentStatus::Applicant->value,
                            'birth_date' => $birthDate->format('Y-m-d'),
                            'age' => $birthDate->age,
                        ];
                        $results[] = [
                            'row' => $rowNumber,
                            'identifier' => $rowLabel,
                            'status' => 'would_create',
                            'email' => (string) $sData['email'],
                        ];
                    } else {
                        $newStudent = DB::transaction(function () use ($sData, $school, $studentType, $courseId, $gender, $birthDate, $equity): Student {
                            $studentAttributes = [
                                ...$sData,
                                'student_type' => $studentType->value,
                                'academic_year' => $sData['academic_year'] ?? 1,
                            ];

                            $assigned = app(\App\Services\IdentifierGenerator::class)->assignForNewStudentWithExternal($studentAttributes, $school->id);

                            return Student::query()->create([
                                'student_id' => $assigned['student_id'],
                                'school_id' => $school->id,
                                'institution_id' => $school->id,
                                'student_type' => $studentType->value,
                                'lrn' => $assigned['lrn'],
                                'first_name' => $sData['first_name'],
                                'last_name' => $sData['last_name'],
                                'middle_name' => $sData['middle_name'] ?? null,
                                'email' => $sData['email'],
                                'phone' => $sData['phone'] ?? null,
                                'address' => $sData['address'] ?? null,
                                'course_id' => $courseId,
                                'academic_year' => $sData['academic_year'] ?? 1,
                                'gender' => $gender ?? Gender::PreferNotToSay->value,
                                'birth_date' => $birthDate->format('Y-m-d'),
                                'age' => $birthDate->age,
                                'status' => $sData['status'] ?? StudentStatus::Applicant->value,
                                ...$equity,
                            ]);
                        });

                        $created[] = [
                            'id' => $newStudent->id,
                            'student_number' => (string) $newStudent->student_id,
                            'name' => $newStudent->full_name,
                            'email' => $newStudent->email,
                            'status' => $newStudent->status,
                            'birth_date' => $newStudent->birth_date?->format('Y-m-d'),
                            'age' => $newStudent->age,
                        ];
                        $results[] = [
                            'row' => $rowNumber,
                            'identifier' => $rowLabel,
                            'status' => 'created',
                            'id' => $newStudent->id,
                            'student_number' => (string) $newStudent->student_id,
                            'email' => $newStudent->email,
                        ];
                    }
                }
            } catch (AuthorizationException|\Illuminate\Validation\ValidationException|InvalidArgumentException $rowEx) {
                $errorMessage = $rowEx->getMessage();
                $errors[] = "Row {$rowNumber} ({$rowLabel}): {$errorMessage}";
                $results[] = [
                    'row' => $rowNumber,
                    'identifier' => $rowLabel,
                    'status' => 'failed',
                    'error' => $errorMessage,
                ];
            } catch (Throwable) {
                $errorMessage = 'Unable to save student record due to a constraint or data error.';
                $errors[] = "Row {$rowNumber} ({$rowLabel}): {$errorMessage}";
                $results[] = [
                    'row' => $rowNumber,
                    'identifier' => $rowLabel,
                    'status' => 'failed',
                    'error' => $errorMessage,
                ];
            }
        }

        $createdCount = count($created);
        $updatedCount = count($updated);
        $errorCount = count($errors);
        $totalRequested = count($validated['students']);
        $totalProcessed = $createdCount + $updatedCount;
        $allFailed = $totalProcessed === 0 && $errorCount > 0;
        $isPartial = $totalProcessed > 0 && $errorCount > 0;
        $status = $allFailed ? 'failed' : ($isPartial ? 'partial' : 'completed');

        $payload = [
            'success' => ! $allFailed,
            'status' => $status,
            'partial' => $isPartial,
            'action' => $previewOnly ? 'batch_upsert_preview' : 'batch_upsert',
            'preview' => $previewOnly,
            'replayed' => false,
            'idempotency_key' => $idempotencyKey,
            'total_requested' => $totalRequested,
            'created_count' => $createdCount,
            'updated_count' => $updatedCount,
            'error_count' => $errorCount,
            'failed_count' => $errorCount,
            'total_processed' => $totalProcessed,
            'created' => $created,
            'updated' => $updated,
            'results' => $results,
            'errors' => $errors,
        ];

        if ($allFailed) {
            $payload['error'] = true;
            $payload['message'] = "Batch upsert failed: none of the {$totalRequested} requested student row(s) could be processed.";
        }

        if (! $previewOnly && filled($idempotencyKey) && $totalProcessed > 0) {
            Cache::put("mcp:batch-upsert-students:{$school->id}:{$idempotencyKey}", $payload, now()->addHours(24));
        }

        if ($allFailed) {
            $previewErrors = array_slice($errors, 0, 5);
            $extraErrorCount = $errorCount - count($previewErrors);
            $errorSummary = $payload['message']
                .' '.implode(' | ', $previewErrors)
                .($extraErrorCount > 0 ? " (+{$extraErrorCount} more)." : '');

            return Response::make(Response::error($errorSummary))->withStructuredContent($payload);
        }

        return Response::structured($payload);
    }

    /**
     * Exact, school-scoped student match for bulk upsert rows (never fuzzy LIKE matching).
     *
     * @param  array<string, mixed>  $row
     */
    private function findExactSchoolStudentForUpsert(array $row, School $school): ?Student
    {
        $baseQuery = static fn (): Builder => Student::query()
            ->withoutSchoolScope()
            ->where(function (Builder $scope) use ($school): void {
                $scope->where('school_id', $school->id)
                    ->orWhere(function (Builder $legacy) use ($school): void {
                        $legacy->whereNull('school_id')
                            ->where('institution_id', $school->id);
                    });
            });

        if (filled($row['student_id'] ?? null)) {
            $cleanId = mb_trim((string) $row['student_id']);
            $match = $baseQuery()->where(function (Builder $q) use ($cleanId): void {
                if (ctype_digit($cleanId)) {
                    $q->where('id', (int) $cleanId)->orWhere('student_id', $cleanId);
                } else {
                    $q->where('student_id', $cleanId);
                }
            })->first();

            if ($match instanceof Student) {
                return $match;
            }
        }

        if (filled($row['email'] ?? null)) {
            $cleanEmail = mb_strtolower(mb_trim((string) $row['email']));
            $match = $baseQuery()->whereRaw('LOWER(email) = ?', [$cleanEmail])->first();
            if ($match instanceof Student) {
                return $match;
            }
        }

        if (filled($row['lrn'] ?? null)) {
            $cleanLrn = mb_trim((string) $row['lrn']);
            $match = $baseQuery()->where('lrn', $cleanLrn)->first();
            if ($match instanceof Student) {
                return $match;
            }
        }

        return null;
    }

    private function normalizeGender(mixed $value): ?string
    {
        return Gender::normalizeInput($value);
    }

    private function handleArchive(Request $request): ResponseFactory
    {
        $student = $this->resolveSchoolStudent((string) $request->get('student_id'));
        if (! $student instanceof Student) {
            return Response::structured(['error' => true, 'message' => 'Student not found.']);
        }

        $student->update(['status' => StudentStatus::Dropped->value]);

        return Response::structured([
            'success' => true,
            'action' => 'archive',
            'message' => "Student {$student->full_name} marked as dropped.",
        ]);
    }

    private function handleSoftDelete(Request $request): ResponseFactory
    {
        $student = $this->resolveSchoolStudent((string) $request->get('student_id'));
        if (! $student instanceof Student) {
            return Response::structured(['error' => true, 'message' => 'Student not found.']);
        }

        if (! $this->parseBoolean($request->get('confirm', false))) {
            return Response::structured([
                'success' => true,
                'action' => 'soft_delete_preview',
                'confirmation_required' => true,
                'message' => "Preview only: set confirm=true to soft-delete student {$student->full_name} (ID: {$student->student_id}).",
                'student' => [
                    'id' => $student->id,
                    'student_number' => (string) $student->student_id,
                    'name' => $student->full_name,
                ],
            ]);
        }

        $studentName = $student->full_name;
        $studentNumber = (string) $student->student_id;
        $studentId = $student->id;

        $student->delete();

        return Response::structured([
            'success' => true,
            'action' => 'soft_delete',
            'message' => "Student {$studentName} (ID: {$studentNumber}) was soft-deleted.",
            'student' => [
                'id' => $studentId,
                'student_number' => $studentNumber,
                'name' => $studentName,
            ],
            'reason' => (string) ($request->get('reason') ?? 'Soft-deleted via MCP ManageStudentTool.'),
        ]);
    }

    private function handleRestore(Request $request): ResponseFactory
    {
        $student = $this->resolveSchoolStudent((string) $request->get('student_id'), withTrashed: true);
        if (! $student instanceof Student) {
            return Response::structured(['error' => true, 'message' => 'Student not found (including trashed records).']);
        }

        if (! $student->trashed()) {
            return Response::structured([
                'success' => true,
                'action' => 'restore',
                'message' => "Student {$student->full_name} is already active.",
                'already_active' => true,
            ]);
        }

        $student->restore();

        return Response::structured([
            'success' => true,
            'action' => 'restore',
            'message' => "Student {$student->full_name} (ID: {$student->student_id}) restored successfully.",
            'student' => [
                'id' => $student->id,
                'student_number' => (string) $student->student_id,
                'name' => $student->full_name,
                'status' => $student->status,
            ],
        ]);
    }

    private function handleTransferRecords(Request $request, User $actor): ResponseFactory
    {
        $sourceId = (string) $request->get('student_id');
        $targetId = (string) $request->get('target_student_id');

        if (blank($targetId)) {
            return Response::structured(['error' => true, 'message' => 'target_student_id is required to transfer records.']);
        }

        $source = $this->resolveSchoolStudent($sourceId, withTrashed: true);
        if (! $source instanceof Student) {
            return Response::structured(['error' => true, 'message' => "Source student '{$sourceId}' not found."]);
        }

        $target = $this->resolveSchoolStudent($targetId, withTrashed: true);
        if (! $target instanceof Student) {
            return Response::structured(['error' => true, 'message' => "Target student '{$targetId}' not found."]);
        }

        $options = [
            'enrollment_id' => $request->get('enrollment_id') ? (int) $request->get('enrollment_id') : null,
            'reason' => (string) ($request->get('reason') ?? 'Reassigned via MCP ManageStudentTool.'),
        ];

        try {
            $previewOnly = $this->parseBoolean($request->get('preview', false));
            $confirmed = $this->parseBoolean($request->get('confirm', false));

            if ($previewOnly || ! $confirmed) {
                $preview = $this->transferService->preview($source, $target, $options);

                return Response::structured([
                    'success' => true,
                    'action' => 'transfer_records_preview',
                    'confirmation_required' => ! $confirmed,
                    'message' => 'Review the affected records below. Set confirm=true to commit this permanent reassignment.',
                    ...$preview,
                ]);
            }

            $result = $this->transferService->transfer($source, $target, $actor, $options);

            return Response::structured($result);
        } catch (Throwable $e) {
            return Response::structured(['error' => true, 'message' => $e->getMessage()]);
        }
    }

    /** @return array<string, mixed>|null */
    private function workbookField(string $key): ?array
    {
        return app(RegistrarStudentProfileWorkbook::class)->field($key);
    }

    /**
     * Structural validation rules for the equity fields.
     *
     * These deliberately stay lenient about *content* (any string of a sane length) and
     * let normalizeEquity() reject bad values afterwards. That way a caller may send a
     * human label like "₱250,000 and below" and get it canonicalized, rather than being
     * handed a raw rule violation with no hint of the accepted set.
     *
     * @return array<string, list<string>>
     */
    private function equityRules(): array
    {
        $rules = [];

        foreach (self::EQUITY_FIELDS as $key) {
            $field = $this->workbookField($key);
            $max = (int) ($field['max'] ?? 255);

            $rules[$key] = ($field['type'] ?? 'string') === 'boolean'
                ? ['nullable', 'boolean']
                : ['nullable', 'string', 'max:'.$max];
        }

        return $rules;
    }

    /**
     * Canonicalize equity input, mirroring the registrar import's normalization.
     *
     * Returns either the values ready to persist, or ['__error' => [...]] listing the
     * fields that could not be normalized. Only fields the caller actually supplied are
     * returned, so an absent field never overwrites a stored value.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function normalizeEquity(array $validated): array
    {
        $workbook = app(RegistrarStudentProfileWorkbook::class);
        $values = [];
        $errors = [];

        foreach (self::EQUITY_FIELDS as $key) {
            if (! array_key_exists($key, $validated)) {
                continue;
            }

            $raw = $validated[$key];

            // Booleans arrive as real booleans. (string) false is '' in PHP, which the
            // workbook would read as "blank", so they must bypass normalizeInput().
            if (($this->workbookField($key)['type'] ?? null) === 'boolean') {
                $values[$key] = (bool) $raw;

                continue;
            }

            if ($raw === null) {
                if (in_array($key, self::NULLABLE_EQUITY_FIELDS, true)) {
                    $values[$key] = null;
                }

                continue;
            }

            [$normalized, $error] = $workbook->normalizeInput($key, $raw);

            if ($error !== null) {
                $errors[] = ['field' => $key, 'message' => $error];

                continue;
            }

            if ($normalized !== null) {
                $values[$key] = $normalized;
            }
        }

        if ($errors !== []) {
            return ['__error' => $errors];
        }

        return $values;
    }

    /** @param array<int, array{field: string, message: string}> $errors */
    private function equityErrorResponse(string $action, array $errors): ResponseFactory
    {
        return Response::structured([
            'error' => true,
            'action' => $action,
            'message' => 'One or more special equity values are not valid.',
            'invalid_fields' => $errors,
        ]);
    }

    private function canViewEquity(User $user): bool
    {
        return $this->isPlatformSuperAdmin($user)
            || $user->isStudentServices()
            || $user->can('Update:Student')
            || $user->can('manage_enrollments')
            || $user->can('view_student_equity');
    }

    /** @return array<string, mixed> */
    private function equityPayload(Student $student): array
    {
        return [
            'ethnicity' => $student->ethnicity,
            'region_of_origin' => $student->region_of_origin,
            'province_of_origin' => $student->province_of_origin,
            'city_of_origin' => $student->city_of_origin,
            'is_indigenous_person' => (bool) $student->is_indigenous_person,
            'indigenous_group' => $student->indigenous_group,
            'is_pwd' => (bool) $student->is_pwd,
            'pwd_type' => $student->pwd_type,
            'is_solo_parent' => (bool) $student->is_solo_parent,
            'is_solo_parent_dependent' => (bool) $student->is_solo_parent_dependent,
            'is_senior_citizen' => (bool) $student->is_senior_citizen,
            'is_magna_carta' => (bool) $student->is_magna_carta,
            'is_underprivileged' => (bool) $student->is_underprivileged,
            'is_first_generation' => (bool) $student->is_first_generation,
            'family_income_bracket' => $student->family_income_bracket,
        ];
    }
}
