<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\StudentStatus;
use App\Enums\StudentType;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Student;
use App\Models\StudentClearance;
use App\Models\StudentHold;
use App\Models\User;
use App\Services\BulkStudentPortalProvisioner;
use App\Services\GeneralSettingsService;
use App\Services\IdentifierGenerator;
use App\Services\StudentConfigurationService;
use App\Services\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

final class AdminStudentManagementApiController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly GeneralSettingsService $settings,
        private readonly IdentifierGenerator $identifierGenerator,
    ) {}

    public function options(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $schoolId = $this->tenantContext->getCurrentSchoolId() ?? $admin->school_id;
        $requestedType = StudentType::tryFrom((string) $request->query('student_type', 'college')) ?? StudentType::College;

        $suggestedId = null;
        try {
            $suggestedId = $this->identifierGenerator->previewStudentId($requestedType, $schoolId);
        } catch (Throwable) {
            $suggestedId = (string) now()->year.mb_str_pad((string) random_int(1000, 9999), 4, '0', STR_PAD_LEFT);
        }

        $courses = Course::query()
            ->orderBy('code')
            ->get(['id', 'code', 'title'])
            ->map(static fn (Course $course): array => [
                'id' => (string) $course->id,
                'code' => (string) $course->code,
                'title' => (string) ($course->title ?: $course->code),
            ])
            ->values()
            ->all();

        $statuses = array_map(static fn (StudentStatus $s): array => [
            'value' => $s->value,
            'label' => (string) ($s->getLabel() ?? Str::headline($s->value)),
        ], StudentStatus::cases());

        $types = array_map(static fn (StudentType $t): array => [
            'value' => $t->value,
            'label' => (string) ($t->getLabel() ?? Str::headline($t->value)),
        ], StudentType::cases());

        $holdOffices = [];
        foreach (StudentHold::OFFICES as $key => $label) {
            $holdOffices[] = ['key' => (string) $key, 'label' => (string) $label];
        }

        return response()->json([
            'data' => [
                'suggested_student_id' => $suggestedId,
                'courses' => $courses,
                'statuses' => $statuses,
                'student_types' => $types,
                'hold_offices' => $holdOffices,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $admin = $this->requireAcademicOrRegistrar($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Registrar or administrative permissions are required to create students.');
        }

        $schoolId = $this->tenantContext->getCurrentSchoolId() ?? $admin->school_id;
        $statusValues = array_map(static fn (StudentStatus $s): string => $s->value, StudentStatus::cases());
        $typeValues = array_map(static fn (StudentType $t): string => $t->value, StudentType::cases());

        $validated = $request->validate([
            'student_id' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('students', 'student_id')->where(static fn ($q) => $q->where('school_id', $schoolId)),
            ],
            'lrn' => ['nullable', 'string', 'max:32'],
            'first_name' => ['required', 'string', 'min:1', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'min:1', 'max:100'],
            'suffix' => ['nullable', 'string', 'max:20'],
            'student_type' => ['nullable', 'string', Rule::in($typeValues)],
            'status' => ['nullable', 'string', Rule::in($statusValues)],
            'course_id' => ['nullable', 'integer', 'exists:courses,id'],
            'academic_year' => ['nullable', 'integer', 'min:1', 'max:12'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'gender' => ['nullable', 'string', 'max:32'],
            'birth_date' => ['nullable', 'date'],
            'address' => ['nullable', 'string', 'max:500'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        $typeEnum = StudentType::tryFrom((string) ($validated['student_type'] ?? 'college')) ?? StudentType::College;

        $student = DB::transaction(function () use ($validated, $schoolId, $typeEnum): Student {
            $studentIdValue = isset($validated['student_id']) && mb_trim((string) $validated['student_id']) !== ''
                ? mb_trim((string) $validated['student_id'])
                : null;

            if ($studentIdValue === null) {
                try {
                    $studentIdValue = $this->identifierGenerator->generateStudentId($typeEnum, $schoolId);
                } catch (Throwable) {
                    $studentIdValue = (string) now()->year.mb_str_pad((string) random_int(10000, 99999), 5, '0', STR_PAD_LEFT);
                }
            }

            $birthDate = ! empty($validated['birth_date'])
                ? Carbon::parse((string) $validated['birth_date'])
                : now()->subYears(18);

            $attributes = [
                'institution_id' => $schoolId,
                'school_id' => $schoolId,
                'student_id' => $studentIdValue,
                'lrn' => isset($validated['lrn']) && mb_trim((string) $validated['lrn']) !== '' ? mb_trim((string) $validated['lrn']) : null,
                'student_type' => $typeEnum->value,
                'first_name' => mb_trim((string) $validated['first_name']),
                'middle_name' => isset($validated['middle_name']) && mb_trim((string) $validated['middle_name']) !== '' ? mb_trim((string) $validated['middle_name']) : null,
                'last_name' => mb_trim((string) $validated['last_name']),
                'suffix' => isset($validated['suffix']) && mb_trim((string) $validated['suffix']) !== '' ? mb_trim((string) $validated['suffix']) : null,
                'status' => (string) ($validated['status'] ?? StudentStatus::Enrolled->value),
                'course_id' => $validated['course_id'] ?? null,
                'academic_year' => (int) ($validated['academic_year'] ?? 1),
                'email' => isset($validated['email']) && mb_trim((string) $validated['email']) !== '' ? mb_strtolower(mb_trim((string) $validated['email'])) : null,
                'phone' => isset($validated['phone']) && mb_trim((string) $validated['phone']) !== '' ? mb_trim((string) $validated['phone']) : null,
                'gender' => (string) ($validated['gender'] ?? 'Male'),
                'birth_date' => $birthDate->toDateString(),
                'civil_status' => 'Single',
                'nationality' => 'Filipino',
                'address' => isset($validated['address']) && mb_trim((string) $validated['address']) !== '' ? mb_trim((string) $validated['address']) : null,
                'remarks' => isset($validated['remarks']) && mb_trim((string) $validated['remarks']) !== '' ? mb_trim((string) $validated['remarks']) : null,
            ];

            if (Schema::hasColumn('students', 'age')) {
                $attributes['age'] = $birthDate->age;
            }

            return Student::query()->create($attributes);
        });

        return response()->json([
            'message' => "Created student record for {$student->full_name}.",
            'data' => [
                'id' => (string) $student->id,
                'student_id' => (string) $student->student_id,
                'full_name' => (string) $student->full_name,
            ],
        ], 201);
    }

    public function manageClearance(Request $request, Student $student): JsonResponse
    {
        $admin = $this->requireAcademicOrRegistrar($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Registrar or administrative permissions are required to update clearances.');
        }

        $validated = $request->validate([
            'is_cleared' => ['required', 'boolean'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $schoolYear = $this->settings->getCurrentSchoolYearString();
        $semester = $this->settings->getCurrentSemester();

        $clearance = StudentClearance::query()->firstOrNew([
            'student_id' => $student->id,
            'academic_year' => $schoolYear,
            'semester' => $semester,
        ]);

        $remarks = isset($validated['remarks']) ? mb_trim((string) $validated['remarks']) : null;

        if ((bool) $validated['is_cleared']) {
            $clearance->markAsCleared($admin->name, $remarks);
        } else {
            $clearance->markAsNotCleared($remarks);
        }

        return response()->json([
            'message' => $clearance->is_cleared
                ? "{$student->full_name} marked as cleared."
                : "{$student->full_name} marked as not cleared.",
            'data' => [
                'id' => (string) $clearance->id,
                'is_cleared' => (bool) $clearance->is_cleared,
                'remarks' => $clearance->remarks,
                'academic_year' => $clearance->academic_year,
                'semester' => (int) $clearance->semester,
            ],
        ]);
    }

    public function updateStatus(Request $request, Student $student): JsonResponse
    {
        $admin = $this->requireAcademicOrRegistrar($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Registrar or administrative permissions are required to update student status.');
        }

        $statusValues = array_map(static fn (StudentStatus $s): string => $s->value, StudentStatus::cases());
        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in($statusValues)],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $updates = ['status' => (string) $validated['status']];
        if (array_key_exists('remarks', $validated) && $validated['remarks'] !== null) {
            $updates['remarks'] = mb_trim((string) $validated['remarks']);
        }

        $student->update($updates);
        $statusEnum = StudentStatus::tryFrom((string) $validated['status']);

        return response()->json([
            'message' => "Updated {$student->full_name} status to ".($statusEnum?->getLabel() ?? $validated['status']).'.',
            'data' => [
                'id' => (string) $student->id,
                'status_key' => (string) $validated['status'],
                'status' => (string) ($statusEnum?->getLabel() ?? Str::headline((string) $validated['status'])),
            ],
        ]);
    }

    public function destroy(Request $request, Student $student): JsonResponse
    {
        $admin = $this->requireAcademicOrRegistrar($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Registrar or administrative permissions are required to archive students.');
        }

        $name = (string) $student->full_name;
        $student->delete();

        return response()->json([
            'message' => "Archived {$name}.",
            'data' => ['id' => (string) $student->id],
        ]);
    }

    public function restore(Request $request, int $studentId): JsonResponse
    {
        $admin = $this->requireAcademicOrRegistrar($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Registrar or administrative permissions are required to restore students.');
        }

        $student = Student::onlyTrashed()->find($studentId);
        if (! $student instanceof Student) {
            return response()->json([
                'error' => true,
                'message' => 'Archived student record not found.',
            ], 404);
        }

        $student->restore();

        return response()->json([
            'message' => "Restored {$student->full_name}.",
            'data' => ['id' => (string) $student->id],
        ]);
    }

    public function provisionPortalAccount(Request $request, Student $student): JsonResponse
    {
        $admin = $this->requireAcademicOrRegistrar($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Registrar or administrative permissions are required to manage portal accounts.');
        }

        $student->loadMissing('user');
        if ($student->user instanceof User) {
            return response()->json([
                'message' => 'Student already has a linked portal account.',
                'data' => [
                    'user_id' => (string) $student->user->id,
                    'email' => (string) $student->user->email,
                    'created' => false,
                ],
            ]);
        }

        $email = mb_strtolower(mb_trim((string) ($request->input('email') ?: $student->email)));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return response()->json([
                'error' => true,
                'message' => 'A valid student email address is required to provision a portal account.',
            ], 422);
        }

        $existingUser = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        $created = false;

        if ($existingUser instanceof User) {
            $user = $existingUser;
        } else {
            $user = User::query()->create([
                'name' => (string) ($student->full_name ?: "{$student->first_name} {$student->last_name}"),
                'email' => $email,
                'password' => Hash::make(Str::password(20)),
                'role' => UserRole::Student,
                'school_id' => $student->school_id ?? $admin->school_id,
                'email_verified_at' => now(),
            ]);
            $created = true;
        }

        $student->forceFill([
            'user_id' => $user->id,
            'email' => $student->email ?: $email,
        ])->save();

        return response()->json([
            'message' => $created
                ? "Created and linked portal account for {$student->full_name}."
                : "Linked existing portal account ({$user->email}) to {$student->full_name}.",
            'data' => [
                'user_id' => (string) $user->id,
                'email' => (string) $user->email,
                'created' => $created,
            ],
        ], $created ? 201 : 200);
    }

    public function bulkAction(Request $request, StudentConfigurationService $configuration): JsonResponse
    {
        $admin = $this->requireAcademicOrRegistrar($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Registrar or administrative permissions are required for bulk student actions.');
        }

        if ($request->input('action') === 'provision_portal') {
            $schoolId = $this->tenantContext->getCurrentSchoolId();
            if ($schoolId === null) {
                return response()->json(['message' => 'Select a school before provisioning portal accounts.'], 422);
            }

            $validated = $request->validate([
                'student_ids' => ['required', 'array', 'min:1', 'max:'.BulkStudentPortalProvisioner::MAX_STUDENTS],
                'student_ids.*' => ['required', 'integer', 'min:1'],
            ], [
                'student_ids.max' => 'Select '.BulkStudentPortalProvisioner::MAX_STUDENTS.' or fewer students per portal account batch.',
            ]);

            $ids = array_values(array_unique(array_map('intval', $validated['student_ids'])));
            $receipt = app(BulkStudentPortalProvisioner::class)->provision($schoolId, $ids);

            return response()->json([
                'message' => sprintf(
                    'Created %d portal account(s). %d skipped, %d failed. No password setup emails were sent.',
                    $receipt['affected'],
                    $receipt['skipped'],
                    $receipt['failed'],
                ),
                'data' => ['action' => 'provision_portal', ...$receipt],
            ]);
        }

        $statusValues = array_map(static fn (StudentStatus $s): string => $s->value, StudentStatus::cases());

        $validated = $request->validate([
            'student_ids' => ['required', 'array', 'min:1', 'max:100'],
            'student_ids.*' => ['integer'],
            'action' => ['required', 'string', 'in:update_status,promote,clear,unclear,archive,restore'],
            'status' => ['required_if:action,update_status', 'nullable', 'string', Rule::in($statusValues)],
            'remarks' => ['nullable', 'string', 'max:500'],
            'target_year_level' => ['exclude_unless:action,promote', 'nullable', 'integer', 'min:1', 'max:99'],
        ]);

        $ids = array_values(array_unique(array_map('intval', $validated['student_ids'])));
        $action = (string) $validated['action'];
        $affected = 0;
        $skippedInvalidYearLevelCount = 0;
        $targetYearLevel = isset($validated['target_year_level']) ? (int) $validated['target_year_level'] : null;

        if ($action === 'restore') {
            $students = Student::onlyTrashed()->whereIn('id', $ids)->get();
            foreach ($students as $student) {
                $student->restore();
                $affected++;
            }
        } else {
            $students = Student::query()->whereIn('id', $ids)->get();
            $schoolYear = $this->settings->getCurrentSchoolYearString();
            $semester = $this->settings->getCurrentSemester();
            $remarks = isset($validated['remarks']) ? mb_trim((string) $validated['remarks']) : null;

            foreach ($students as $student) {
                if ($action === 'update_status' && isset($validated['status'])) {
                    $student->update(['status' => (string) $validated['status']]);
                    $affected++;
                } elseif ($action === 'promote') {
                    $resolvedYearLevel = $configuration->resolveBulkYearLevel($student, $targetYearLevel);
                    if ($resolvedYearLevel !== null) {
                        $student->update(['academic_year' => $resolvedYearLevel]);
                        $affected++;
                    } elseif ($targetYearLevel !== null) {
                        $skippedInvalidYearLevelCount++;
                    }
                } elseif ($action === 'clear' || $action === 'unclear') {
                    $clearance = StudentClearance::query()->firstOrNew([
                        'student_id' => $student->id,
                        'academic_year' => $schoolYear,
                        'semester' => $semester,
                    ]);
                    if ($action === 'clear') {
                        $clearance->markAsCleared($admin->name, $remarks);
                    } else {
                        $clearance->markAsNotCleared($remarks);
                    }
                    $affected++;
                } elseif ($action === 'archive') {
                    $student->delete();
                    $affected++;
                }
            }
        }

        if ($affected === 0 && $skippedInvalidYearLevelCount > 0) {
            throw ValidationException::withMessages([
                'target_year_level' => 'The selected year level is not configured for the selected student(s).',
            ]);
        }

        $message = "Bulk action '{$action}' applied to {$affected} student(s).";
        if ($skippedInvalidYearLevelCount > 0) {
            $message .= " Skipped {$skippedInvalidYearLevelCount} student(s) with incompatible configured year levels.";
        }

        return response()->json([
            'message' => $message,
            'data' => [
                'action' => $action,
                'affected' => $affected,
                'skipped_invalid_year_level' => $skippedInvalidYearLevelCount,
            ],
        ]);
    }

    private function requireAdmin(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User && $user->canAccessAdminPortal() ? $user : null;
    }

    private function requireAcademicOrRegistrar(Request $request): ?User
    {
        $user = $this->requireAdmin($request);
        if (! $user instanceof User) {
            return null;
        }

        if (
            ($user->role?->isAdministrative() ?? false)
            || in_array($user->role, [UserRole::Registrar, UserRole::AssistantRegistrar], true)
        ) {
            return $user;
        }

        return null;
    }

    private function forbidden(string $message = 'Administrator access is required.'): JsonResponse
    {
        return response()->json([
            'error' => true,
            'message' => $message,
            'code' => 'FORBIDDEN',
        ], 403);
    }
}
