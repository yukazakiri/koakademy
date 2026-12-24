<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Enums\StudentStatus;
use App\Enums\StudentType;
use App\Models\Course;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentDataTransferService;
use App\Services\TenantContext;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;
use Throwable;

final class ManageStudentTool implements Approvable, Tool
{
    use InteractsWithApprovals;

    public function __construct(
        private ?StudentDataTransferService $transferService = null,
    ) {
        $this->transferService ??= app(StudentDataTransferService::class);
    }

    public function description(): Stringable|string
    {
        return 'Create, update, archive, soft-delete, restore, transfer records between students, or inspect student profiles. Modifications require administrator confirmation.';
    }

    public function handle(Request $request): Stringable|string
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return json_encode(['error' => true, 'message' => 'Authentication is required.']);
        }

        $action = is_scalar($request['action'] ?? null) ? mb_strtolower((string) $request['action']) : '';

        if ($action === 'get') {
            if (! $user->hasRole('super_admin') && ! $user->can('View:Student')) {
                return json_encode(['error' => true, 'message' => 'You are not permitted to view student records.']);
            }
        } elseif ($action === 'batch_upsert') {
            if (! $this->canCreateStudent($user) && ! $this->canUpdateStudent($user)) {
                return json_encode(['error' => true, 'message' => 'You are not permitted to insert or update student records.']);
            }
        } elseif ($action === 'create') {
            if (! $this->canCreateStudent($user)) {
                return json_encode(['error' => true, 'message' => 'You are not permitted to create student records.']);
            }
        } elseif ($action === 'archive' || $action === 'delete') {
            if (! $user->hasRole('super_admin') && ! $user->can('Delete:Student') && ! $user->can('Update:Student')) {
                return json_encode(['error' => true, 'message' => 'You are not permitted to archive or delete student records.']);
            }
        } elseif ($action === 'soft_delete') {
            if (! $user->hasRole('super_admin') && ! $user->can('Delete:Student')) {
                return json_encode(['error' => true, 'message' => 'You are not permitted to soft-delete student records.']);
            }
        } elseif ($action === 'restore') {
            if (! $user->hasRole('super_admin') && ! $user->can('Restore:Student') && ! $user->can('Delete:Student')) {
                return json_encode(['error' => true, 'message' => 'You are not permitted to restore student records.']);
            }
        } elseif ($action === 'transfer_records') {
            if (! $user->hasRole('super_admin') && ! $user->can('Update:Student')) {
                return json_encode(['error' => true, 'message' => 'You are not permitted to transfer records between students.']);
            }
        } elseif ($action === 'update') {
            if (! $this->canUpdateStudent($user)) {
                return json_encode(['error' => true, 'message' => 'You are not permitted to update student records.']);
            }
        }

        return match ($action) {
            'create' => $this->handleCreate($request),
            'update' => $this->handleUpdate($request),
            'batch_upsert' => $this->handleBatchUpsert($request, $user),
            'archive', 'delete' => $this->handleArchive($request),
            'soft_delete' => $this->handleSoftDelete($request),
            'restore' => $this->handleRestore($request),
            'transfer_records' => $this->handleTransferRecords($request, $user),
            'get' => $this->handleGet($request),
            default => json_encode(['error' => true, 'message' => "Unknown action '{$action}'. Supported actions: create, update, batch_upsert, archive, soft_delete, restore, transfer_records, get."]),
        };
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()
                ->enum(['create', 'update', 'batch_upsert', 'archive', 'soft_delete', 'restore', 'transfer_records', 'get'])
                ->required()
                ->description('The operation to perform on student records.'),
            'students' => $schema->array()
                ->description('Array of student records for batch_upsert. New students require first_name, last_name, email, and a verified birth_date (YYYY-MM-DD, before today); existing students may omit birth_date to keep their stored value.')
                ->items(
                    $schema->object(fn ($s) => [
                        'student_id' => $s->string()->description('Student ID, student number, or LRN to update if existing.'),
                        'lrn' => $s->string()->description('12-digit Learner Reference Number.'),
                        'first_name' => $s->string()->description('Student first name.'),
                        'last_name' => $s->string()->description('Student last name.'),
                        'middle_name' => $s->string()->description('Middle name.'),
                        'email' => $s->string()->description('Student email address.'),
                        'course_code' => $s->string()->description('Program code (e.g. BSIT, BSHM).'),
                        'academic_year' => $s->integer()->description('Year level 1-5.'),
                        'status' => $s->string()->description('Student status (enrolled, applicant, etc.).'),
                        'gender' => $s->string()->description('Gender: Male, Female, Other.'),
                        'student_type' => $s->string()->description('college, shs, tesda, or dhrt.'),
                        'birth_date' => $s->string()->description('Verified date of birth in YYYY-MM-DD format (before today). Required when creating a new student; optional when updating an existing student.'),
                    ])
                ),
            'student_id' => $schema->string()
                ->description('Database ID or official student number (e.g. "2024-0012" or "45") for update/archive/soft_delete/restore/transfer_records/get.'),
            'target_student_id' => $schema->string()
                ->description('Destination student ID or student number for transfer_records action.'),
            'enrollment_id' => $schema->integer()
                ->description('Optional specific enrollment ID to transfer during transfer_records. If omitted, transfers all records.'),
            'preview' => $schema->boolean()
                ->description('When true for transfer_records, simulates and reports affected records without committing.'),
            'include_trashed' => $schema->boolean()
                ->description('When true for get, includes soft-deleted student records.'),
            'first_name' => $schema->string()->description('Student first name for create/update.'),
            'last_name' => $schema->string()->description('Student last name for create/update.'),
            'middle_name' => $schema->string()->description('Optional middle name.'),
            'email' => $schema->string()->description('Student email address.'),
            'course_code' => $schema->string()->description('Academic program code (e.g. "BSCS", "BSIT", "BSA").'),
            'course_id' => $schema->integer()->description('Course database ID.'),
            'academic_year' => $schema->integer()->description('Configured year or grade level.'),
            'student_type' => $schema->string()->enum(['college', 'shs', 'tesda', 'dhrt'])->description('Supported school student category.'),
            'lrn' => $schema->string()->description('External identifier when enabled by the school.'),
            'status' => $schema->string()->enum(['enrolled', 'applicant', 'graduated', 'on_leave', 'dropped'])->description('Student status.'),
            'gender' => $schema->string()->enum(['Male', 'Female', 'Other'])->description('Student gender.'),
            'birth_date' => $schema->string()->description('Verified date of birth in YYYY-MM-DD format (before today). Required for create; optional for update (omitting preserves the existing birth_date and age).'),
            'reason' => $schema->string()->description('Reason for status change, archiving, soft delete, or transfer.'),
        ];
    }

    protected function needsApproval(Request $request): Approval|bool
    {
        $rawAction = $request['action'] ?? '';
        $action = is_scalar($rawAction) ? mb_trim(mb_strtolower((string) $rawAction)) : '';

        if ($action === 'get') {
            return false;
        }

        $isHighImpact = in_array($action, ['archive', 'delete', 'soft_delete', 'transfer_records'], true);
        if (! $isHighImpact && $this->mayAutoApproveNonDestructive()) {
            return false;
        }

        if ($action === 'create') {
            $name = mb_trim(($request['first_name'] ?? '').' '.($request['last_name'] ?? ''));
            $course = $request['course_code'] ?? ($request['course_id'] ?? 'unspecified course');

            return Approval::required("Create new official student record for '{$name}' in program {$course}?");
        }

        if ($action === 'batch_upsert') {
            $user = Auth::user();
            if ($user instanceof User && $user->isMcpAdmin() && ! $this->canCreateStudent($user) && ! $this->canUpdateStudent($user)) {
                return false;
            }

            $count = is_array($request['students'] ?? null) ? count($request['students']) : 0;

            return Approval::required("Batch insert or update {$count} student records in the student directory?");
        }

        if ($action === 'update') {
            $id = $request['student_id'] ?? 'unknown';

            return Approval::required("Apply updates to student record #{$id}?");
        }

        if ($action === 'archive' || $action === 'delete') {
            $id = $request['student_id'] ?? 'unknown';
            $reason = ! empty($request['reason']) ? " Reason: {$request['reason']}" : '';

            return Approval::required("Archive/deactivate student #{$id}?{$reason}");
        }

        if ($action === 'soft_delete') {
            $id = $request['student_id'] ?? 'unknown';
            $reason = ! empty($request['reason']) ? " Reason: {$request['reason']}" : '';

            return Approval::required("Soft-delete student #{$id}?{$reason} This moves the student record to the trash.");
        }

        if ($action === 'restore') {
            $id = $request['student_id'] ?? 'unknown';

            return Approval::required("Restore soft-deleted student record #{$id}?");
        }

        if ($action === 'transfer_records') {
            if ($this->isPreviewRequested($request)) {
                return false;
            }

            $sourceId = $request['student_id'] ?? 'unknown source';
            $targetId = $request['target_student_id'] ?? 'unknown target';
            $scope = ! empty($request['enrollment_id']) ? "enrollment record #{$request['enrollment_id']}" : 'ALL academic, enrollment, and financial records';

            return Approval::required("Permanently transfer {$scope} from student #{$sourceId} to student #{$targetId}?");
        }

        return false;
    }

    private function handleCreate(Request $request): string
    {
        $validated = $request->validate([
            'first_name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'middle_name' => 'nullable|string|max:100',
            'email' => 'required|email|max:150',
            'course_id' => 'nullable|integer',
            'course_code' => 'nullable|string|max:50',
            'academic_year' => 'nullable|integer|between:1,99',
            'student_type' => 'nullable|string|in:college,shs,tesda,dhrt',
            'lrn' => 'nullable|string|max:32',
            'gender' => 'nullable|string|in:Male,Female,Other',
            'birth_date' => 'required|date|before:today',
            'status' => 'nullable|string',
        ]);

        $schoolId = $this->resolveSchoolId(Auth::user());
        $courseId = $validated['course_id'] ?? null;
        if ($courseId !== null) {
            $course = $this->findScopedCourseById((int) $courseId, $schoolId);
            if (! $course instanceof Course) {
                return json_encode(['error' => true, 'message' => 'The specified course_id does not belong to the selected school.']);
            }
            $courseId = $course->id;
        } elseif (filled($validated['course_code'] ?? null)) {
            $course = $this->findScopedCourseByCode((string) $validated['course_code'], $schoolId);
            $courseId = $course?->id;
        }

        if (! $courseId) {
            $defaultCourse = $this->findDefaultScopedCourse($schoolId);
            $courseId = $defaultCourse?->id ?? 1;
        }

        $studentType = StudentType::from($validated['student_type'] ?? app(\App\Services\StudentConfigurationService::class)->get($schoolId)['default_type']);
        $birthDate = Carbon::parse((string) $validated['birth_date']);

        try {
            return DB::transaction(function () use ($validated, $courseId, $studentType, $schoolId, $birthDate) {
                $newStudentId = app(\App\Services\IdentifierGenerator::class)->assignForNewStudent([
                    ...$validated, 'student_type' => $studentType->value,
                    'academic_year' => $validated['academic_year'] ?? 1,
                ], $schoolId);

                $student = Student::query()->create([
                    'student_id' => $newStudentId,
                    'institution_id' => $schoolId,
                    'school_id' => $schoolId,
                    'student_type' => $studentType->value,
                    'lrn' => app(\App\Services\StudentConfigurationService::class)->externalFor($studentType->value, $schoolId)['enabled'] ? ($validated['lrn'] ?? null) : null,
                    'first_name' => $validated['first_name'],
                    'last_name' => $validated['last_name'],
                    'middle_name' => $validated['middle_name'] ?? null,
                    'email' => $validated['email'],
                    'course_id' => $courseId,
                    'academic_year' => $validated['academic_year'] ?? 1,
                    'gender' => $validated['gender'] ?? 'prefer_not_to_say',
                    'birth_date' => $birthDate->format('Y-m-d'),
                    'age' => $birthDate->age,
                    'status' => $validated['status'] ?? StudentStatus::Applicant->value,
                ]);

                return json_encode([
                    'success' => true,
                    'action' => 'create',
                    'message' => "Successfully created student {$student->full_name}.",
                    'student' => [
                        'id' => $student->id,
                        'student_number' => (string) $student->student_id,
                        'name' => $student->full_name,
                        'email' => $student->email,
                        'program_id' => $student->course_id,
                        'status' => $student->status,
                        'birth_date' => $student->birth_date?->format('Y-m-d'),
                        'age' => $student->age,
                    ],
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            });
        } catch (Throwable $e) {
            return json_encode(['error' => true, 'message' => "Failed to create student: {$e->getMessage()}"]);
        }
    }

    private function handleUpdate(Request $request): string
    {
        $validated = $request->validate([
            'student_id' => 'required',
            'first_name' => 'nullable|string|max:100',
            'last_name' => 'nullable|string|max:100',
            'middle_name' => 'nullable|string|max:100',
            'email' => 'nullable|email|max:150',
            'course_id' => 'nullable|integer',
            'course_code' => 'nullable|string|max:50',
            'academic_year' => 'nullable|integer|between:1,99',
            'status' => 'nullable|string',
            'gender' => 'nullable|string',
            'birth_date' => 'nullable|date|before:today',
        ]);

        $student = $this->resolveStudent((string) $validated['student_id']);
        if (! $student instanceof Student) {
            return json_encode(['error' => true, 'message' => "Student '{$validated['student_id']}' not found."]);
        }

        $schoolId = $this->resolveSchoolId(Auth::user());
        $courseId = $validated['course_id'] ?? null;
        if ($courseId !== null) {
            $course = $this->findScopedCourseById((int) $courseId, $schoolId);
            if (! $course instanceof Course) {
                return json_encode(['error' => true, 'message' => 'The specified course_id does not belong to the selected school.']);
            }
            $courseId = $course->id;
        } elseif (filled($validated['course_code'] ?? null)) {
            $course = $this->findScopedCourseByCode((string) $validated['course_code'], $schoolId);
            if ($course instanceof Course) {
                $courseId = $course->id;
            }
        }

        $birthDate = filled($validated['birth_date'] ?? null)
            ? Carbon::parse((string) $validated['birth_date'])
            : null;

        $updates = array_filter([
            'first_name' => $validated['first_name'] ?? null,
            'last_name' => $validated['last_name'] ?? null,
            'middle_name' => $validated['middle_name'] ?? null,
            'email' => $validated['email'] ?? null,
            'course_id' => $courseId,
            'academic_year' => $validated['academic_year'] ?? null,
            'status' => $validated['status'] ?? null,
            'gender' => $validated['gender'] ?? null,
            'birth_date' => $birthDate?->format('Y-m-d'),
            'age' => $birthDate?->age,
        ], fn ($val) => $val !== null);

        if (empty($updates)) {
            return json_encode(['error' => true, 'message' => 'No valid fields provided to update.']);
        }

        app(\App\Services\StudentConfigurationService::class)->validatePartialUpdate($updates, $student);
        $student->update($updates);
        $student->refresh();

        return json_encode([
            'success' => true,
            'action' => 'update',
            'message' => "Successfully updated student {$student->full_name}.",
            'updated_fields' => array_keys($updates),
            'student' => [
                'id' => $student->id,
                'student_number' => (string) $student->student_id,
                'name' => $student->full_name,
                'email' => $student->email,
                'status' => $student->status,
                'academic_year' => $student->academic_year,
                'birth_date' => $student->birth_date?->format('Y-m-d'),
                'age' => $student->age,
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    private function handleArchive(Request $request): string
    {
        $validated = $request->validate([
            'student_id' => 'required',
            'reason' => 'nullable|string|max:500',
        ]);

        $student = $this->resolveStudent((string) $validated['student_id']);
        if (! $student instanceof Student) {
            return json_encode(['error' => true, 'message' => "Student '{$validated['student_id']}' not found."]);
        }

        $student->update([
            'status' => StudentStatus::Dropped->value,
        ]);

        return json_encode([
            'success' => true,
            'action' => 'archive',
            'message' => "Student {$student->full_name} (ID: {$student->student_id}) marked as dropped/archived.",
            'reason' => $validated['reason'] ?? 'Archived via administrative copilot.',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    private function handleBatchUpsert(Request $request, User $user): string
    {
        $canCreate = $this->canCreateStudent($user);
        $canUpdate = $this->canUpdateStudent($user);

        if (! $canCreate && ! $canUpdate) {
            return json_encode(['error' => true, 'message' => 'You are not permitted to insert or update student records.']);
        }

        $validated = $request->validate([
            'students' => 'required|array|min:1',
            'students.*.first_name' => 'required|string|max:100',
            'students.*.last_name' => 'required|string|max:100',
            'students.*.middle_name' => 'nullable|string|max:100',
            'students.*.email' => 'required|email|max:150',
            'students.*.student_id' => 'nullable',
            'students.*.lrn' => 'nullable|string|max:32',
            'students.*.course_code' => 'nullable|string|max:50',
            'students.*.course_id' => 'nullable|integer',
            'students.*.academic_year' => 'nullable|integer|between:1,99',
            'students.*.student_type' => 'nullable|string|in:college,shs,tesda,dhrt',
            'students.*.gender' => 'nullable|string|in:Male,Female,Other',
            'students.*.birth_date' => 'nullable|date|before:today',
            'students.*.status' => 'nullable|string',
        ]);

        $created = [];
        $updated = [];
        $errors = [];

        $schoolId = $this->resolveSchoolId($user);

        try {
            // Authorize every row upfront before allocating identifiers or mutating any record.
            if (! $canCreate || ! $canUpdate) {
                foreach ($validated['students'] as $sData) {
                    $existing = $this->findExistingStudentForBatchUpsert($sData, $schoolId);
                    $this->authorizeBatchUpsertRow($existing, $canCreate, $canUpdate);
                }
            }

            $defaultCourse = $this->findDefaultScopedCourse($schoolId);

            DB::transaction(function () use ($validated, &$created, &$updated, &$errors, $defaultCourse, $schoolId, $canCreate, $canUpdate) {
                foreach ($validated['students'] as $idx => $sData) {
                    try {
                        $existing = $this->findExistingStudentForBatchUpsert($sData, $schoolId);
                        // Re-check inside the transaction to prevent TOCTOU or intra-batch collision bypasses.
                        $this->authorizeBatchUpsertRow($existing, $canCreate, $canUpdate);

                        $courseId = $sData['course_id'] ?? null;
                        if ($courseId !== null) {
                            $course = $this->findScopedCourseById((int) $courseId, $schoolId);
                            if (! $course instanceof Course) {
                                throw new InvalidArgumentException('Specified course does not belong to the selected school.');
                            }
                            $courseId = $course->id;
                        } elseif (filled($sData['course_code'] ?? null)) {
                            $c = $this->findScopedCourseByCode((string) $sData['course_code'], $schoolId);
                            $courseId = $c?->id;
                        }
                        if (! $courseId && ! $existing) {
                            $courseId = $defaultCourse?->id ?? 1;
                        }

                        $birthDate = filled($sData['birth_date'] ?? null)
                            ? Carbon::parse((string) $sData['birth_date'])
                            : null;

                        if ($existing instanceof Student) {
                            $updates = array_filter([
                                'first_name' => $sData['first_name'] ?? null,
                                'last_name' => $sData['last_name'] ?? null,
                                'middle_name' => $sData['middle_name'] ?? null,
                                'email' => $sData['email'] ?? null,
                                'course_id' => $courseId,
                                'academic_year' => $sData['academic_year'] ?? null,
                                'status' => $sData['status'] ?? null,
                                'gender' => $sData['gender'] ?? null,
                                'birth_date' => $birthDate?->format('Y-m-d'),
                                'age' => $birthDate?->age,
                            ], fn ($val) => $val !== null);

                            if (! empty($updates)) {
                                app(\App\Services\StudentConfigurationService::class)->validatePartialUpdate($updates, $existing);
                                $existing->update($updates);
                                $existing->refresh();
                            }

                            $updated[] = [
                                'id' => $existing->id,
                                'student_number' => (string) $existing->student_id,
                                'name' => $existing->full_name,
                                'email' => $existing->email,
                                'status' => $existing->status,
                                'birth_date' => $existing->birth_date?->format('Y-m-d'),
                                'age' => $existing->age,
                            ];
                        } else {
                            if (! $birthDate instanceof Carbon) {
                                throw new InvalidArgumentException('birth_date (YYYY-MM-DD, before today) is required when creating a new student.');
                            }

                            $studentType = StudentType::from($sData['student_type'] ?? app(\App\Services\StudentConfigurationService::class)->get($schoolId)['default_type']);

                            $newStudentId = app(\App\Services\IdentifierGenerator::class)->assignForNewStudent([
                                ...$sData, 'student_type' => $studentType->value,
                                'academic_year' => $sData['academic_year'] ?? 1,
                            ], $schoolId);

                            $newStudent = Student::query()->create([
                                'student_id' => $newStudentId,
                                'institution_id' => $schoolId,
                                'school_id' => $schoolId,
                                'student_type' => $studentType->value,
                                'lrn' => app(\App\Services\StudentConfigurationService::class)->externalFor($studentType->value, $schoolId)['enabled'] ? ($sData['lrn'] ?? null) : null,
                                'first_name' => $sData['first_name'],
                                'last_name' => $sData['last_name'],
                                'middle_name' => $sData['middle_name'] ?? null,
                                'email' => $sData['email'],
                                'course_id' => $courseId,
                                'academic_year' => $sData['academic_year'] ?? 1,
                                'gender' => $sData['gender'] ?? 'prefer_not_to_say',
                                'birth_date' => $birthDate->format('Y-m-d'),
                                'age' => $birthDate->age,
                                'status' => $sData['status'] ?? StudentStatus::Applicant->value,
                            ]);

                            $created[] = [
                                'id' => $newStudent->id,
                                'student_number' => (string) $newStudent->student_id,
                                'name' => $newStudent->full_name,
                                'email' => $newStudent->email,
                                'status' => $newStudent->status,
                                'birth_date' => $newStudent->birth_date?->format('Y-m-d'),
                                'age' => $newStudent->age,
                            ];
                        }
                    } catch (AuthorizationException $authEx) {
                        throw $authEx;
                    } catch (Throwable $rowEx) {
                        $errors[] = 'Row '.($idx + 1)." ({$sData['first_name']} {$sData['last_name']}): ".$rowEx->getMessage();
                    }
                }
            });
        } catch (AuthorizationException $authEx) {
            return json_encode(['error' => true, 'message' => $authEx->getMessage()]);
        }

        $totalProcessed = count($created) + count($updated);
        $errorCount = count($errors);
        $allFailed = $totalProcessed === 0 && $errorCount > 0;

        $payload = [
            'success' => ! $allFailed,
            'action' => 'batch_upsert',
            'created_count' => count($created),
            'updated_count' => count($updated),
            'error_count' => $errorCount,
            'total_processed' => $totalProcessed,
            'created' => $created,
            'updated' => $updated,
            'errors' => $errors,
        ];

        if ($allFailed) {
            $payload['error'] = true;
            $payload['message'] = 'Batch upsert failed: none of the requested student row(s) could be processed.';
        }

        return json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    private function handleSoftDelete(Request $request): string
    {
        $validated = $request->validate([
            'student_id' => 'required',
            'reason' => 'nullable|string|max:500',
        ]);

        $student = $this->resolveStudent((string) $validated['student_id']);
        if (! $student instanceof Student) {
            return json_encode(['error' => true, 'message' => "Student '{$validated['student_id']}' not found."]);
        }

        $studentName = $student->full_name;
        $studentNumber = (string) $student->student_id;
        $studentId = $student->id;

        $student->delete();

        return json_encode([
            'success' => true,
            'action' => 'soft_delete',
            'message' => "Student {$studentName} (ID: {$studentNumber}) was soft-deleted.",
            'student' => [
                'id' => $studentId,
                'student_number' => $studentNumber,
                'name' => $studentName,
            ],
            'reason' => $validated['reason'] ?? 'Soft-deleted via administrative copilot.',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    private function handleRestore(Request $request): string
    {
        $validated = $request->validate([
            'student_id' => 'required',
        ]);

        $student = $this->resolveStudent((string) $validated['student_id'], withTrashed: true);
        if (! $student instanceof Student) {
            return json_encode(['error' => true, 'message' => "Student '{$validated['student_id']}' not found (including trashed)."]);
        }

        if (! $student->trashed()) {
            return json_encode([
                'success' => true,
                'action' => 'restore',
                'message' => "Student {$student->full_name} (ID: {$student->student_id}) is not deleted.",
                'already_active' => true,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        }

        $student->restore();

        return json_encode([
            'success' => true,
            'action' => 'restore',
            'message' => "Student {$student->full_name} (ID: {$student->student_id}) restored successfully.",
            'student' => [
                'id' => $student->id,
                'student_number' => (string) $student->student_id,
                'name' => $student->full_name,
                'status' => $student->status,
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    private function handleTransferRecords(Request $request, User $actor): string
    {
        $validated = $request->validate([
            'student_id' => 'required',
            'target_student_id' => 'required',
            'enrollment_id' => 'nullable|integer',
            'reason' => 'nullable|string|max:500',
        ]);

        $isPreview = $this->isPreviewRequested($request);

        $source = $this->resolveStudent((string) $validated['student_id'], withTrashed: true);
        if (! $source instanceof Student) {
            return json_encode(['error' => true, 'message' => "Source student '{$validated['student_id']}' not found."]);
        }

        $target = $this->resolveStudent((string) $validated['target_student_id'], withTrashed: true);
        if (! $target instanceof Student) {
            return json_encode(['error' => true, 'message' => "Target student '{$validated['target_student_id']}' not found."]);
        }

        $options = [
            'enrollment_id' => $validated['enrollment_id'] ?? null,
            'reason' => $validated['reason'] ?? 'Reassigned via administrative assistant.',
        ];

        try {
            if ($isPreview) {
                $preview = $this->transferService->preview($source, $target, $options);

                return json_encode([
                    'success' => true,
                    'action' => 'transfer_records_preview',
                    ...$preview,
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            }

            $result = $this->transferService->transfer($source, $target, $actor, $options);

            return json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        } catch (Throwable $e) {
            return json_encode(['error' => true, 'message' => $e->getMessage()]);
        }
    }

    private function handleGet(Request $request): string
    {
        $id = $request['student_id'] ?? null;
        if (! $id) {
            return json_encode(['error' => true, 'message' => 'student_id is required to fetch details.']);
        }

        $includeTrashed = $this->parseBoolean($request['include_trashed'] ?? false);
        $student = $this->resolveStudent((string) $id, withTrashed: $includeTrashed);
        if (! $student instanceof Student) {
            return json_encode(['error' => true, 'message' => "Student '{$id}' not found."]);
        }

        return json_encode([
            'found' => true,
            'id' => $student->id,
            'student_number' => (string) $student->student_id,
            'name' => $student->full_name,
            'email' => $student->email,
            'status' => $student->status,
            'is_trashed' => $student->trashed(),
            'deleted_at' => $student->deleted_at?->toIso8601String(),
            'program' => $student->Course?->code ?? 'N/A',
            'year_level' => $student->academic_year,
            'gender' => $student->gender,
            'birth_date' => $student->birth_date?->format('Y-m-d'),
            'age' => $student->age,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    private function canCreateStudent(User $user): bool
    {
        return $user->hasRole('super_admin') || $user->can('Create:Student');
    }

    private function canUpdateStudent(User $user): bool
    {
        return $user->hasRole('super_admin') || $user->can('Update:Student');
    }

    private function authorizeBatchUpsertRow(?Student $existing, bool $canCreate, bool $canUpdate): void
    {
        if ($existing instanceof Student && ! $canUpdate) {
            throw new AuthorizationException('You are not permitted to update existing student records.');
        }

        if (! $existing instanceof Student && ! $canCreate) {
            throw new AuthorizationException('You are not permitted to create student records.');
        }
    }

    /**
     * Resolve an existing school-scoped student for a batch_upsert row using trimmed exact identifiers.
     *
     * @param  array<string, mixed>  $sData
     */
    private function findExistingStudentForBatchUpsert(array $sData, ?int $schoolId): ?Student
    {
        if (filled($sData['student_id'] ?? null)) {
            $existing = $this->resolveStudent(mb_trim((string) $sData['student_id']));
            if ($existing instanceof Student) {
                return $existing;
            }
        }

        if (filled($sData['email'] ?? null)) {
            $cleanEmail = mb_strtolower(mb_trim((string) $sData['email']));
            $emailQuery = Student::query()->whereRaw('LOWER(email) = ?', [$cleanEmail]);
            if ($schoolId !== null) {
                $emailQuery->where('school_id', $schoolId);
            }
            $existing = $emailQuery->first();
            if ($existing instanceof Student) {
                return $existing;
            }
        }

        if (filled($sData['lrn'] ?? null)) {
            $lrnQuery = Student::query()->where('lrn', mb_trim((string) $sData['lrn']));
            if ($schoolId !== null) {
                $lrnQuery->where('school_id', $schoolId);
            }
            $existing = $lrnQuery->first();
            if ($existing instanceof Student) {
                return $existing;
            }
        }

        return null;
    }

    private function resolveStudent(string $identifier, bool $withTrashed = false): ?Student
    {
        $schoolId = $this->resolveSchoolId(Auth::user());

        $query = $withTrashed ? Student::withTrashed() : Student::query();
        if ($schoolId !== null) {
            $query->where('school_id', $schoolId);
        }

        if (ctype_digit($identifier) && (string) (int) $identifier === $identifier) {
            $found = (clone $query)->find((int) $identifier);
            if ($found) {
                return $found;
            }
        }

        return $query->where(function ($q) use ($identifier): void {
            $q->where('student_id', $identifier)
                ->orWhere('email', $identifier);
        })->first();
    }

    private function resolveSchoolId(mixed $user): ?int
    {
        $tenantSchoolId = app()->bound(TenantContext::class)
            ? app(TenantContext::class)->getCurrentSchoolId()
            : null;

        return $tenantSchoolId ?? ($user instanceof User ? $user->school_id : null);
    }

    private function findScopedCourseById(int $courseId, ?int $schoolId): ?Course
    {
        $course = Course::query()->withoutSchoolScope()->find($courseId);
        if (! $course instanceof Course) {
            return null;
        }

        if ($schoolId !== null && $course->school_id !== null && (int) $course->school_id !== (int) $schoolId) {
            return null;
        }

        return $course;
    }

    private function findScopedCourseByCode(string $code, ?int $schoolId): ?Course
    {
        $query = Course::query()->withoutSchoolScope()->where('code', $code);

        if ($schoolId !== null) {
            return (clone $query)->where('school_id', $schoolId)->first()
                ?? (clone $query)->whereNull('school_id')->first();
        }

        return $query->first();
    }

    private function findDefaultScopedCourse(?int $schoolId): ?Course
    {
        if ($schoolId !== null) {
            return Course::query()->withoutSchoolScope()->where('school_id', $schoolId)->first()
                ?? Course::query()->withoutSchoolScope()->whereNull('school_id')->first();
        }

        return Course::query()->first();
    }

    private function isPreviewRequested(Request $request): bool
    {
        return $this->parseBoolean($request['preview'] ?? false);
    }

    private function parseBoolean(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_string($value)) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        return false;
    }

    private function mayAutoApproveNonDestructive(): bool
    {
        if (! (bool) config('ai.mcp.allow_non_destructive_auto_approve', false)) {
            return false;
        }

        $user = Auth::user();
        if (! $user instanceof User || ! $user->isMcpAdmin()) {
            return false;
        }

        return (bool) session('ai_auto_approve_actions', false)
            || request()->boolean('auto_approve', false);
    }
}
