<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Data\Enrollment\EnrollmentSubmissionData;
use App\Enrollment\EnrollmentWorkflowCoordinator;
use App\Enums\UserRole;
use App\Models\Course;
use App\Models\EnrollmentWorkflowEvent;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\EnrollmentPipelineService;
use App\Services\GeneralSettingsService;
use App\Services\StudentDataTransferService;
use App\Services\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;
use Throwable;

final class ManageEnrollmentTool implements Approvable, Tool
{
    use InteractsWithApprovals;

    public function __construct(
        private ?StudentDataTransferService $transferService = null,
        private ?GeneralSettingsService $settingsService = null,
    ) {
        $this->transferService ??= app(StudentDataTransferService::class);
        $this->settingsService ??= app(GeneralSettingsService::class);
    }

    public function description(): Stringable|string
    {
        return 'Create, update, cancel, soft-delete, restore, transfer between students, or inspect student enrollment records. Modifications require administrator approval.';
    }

    public function handle(Request $request): Stringable|string
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return json_encode(['error' => true, 'message' => 'Authentication is required.']);
        }

        $action = is_scalar($request['action'] ?? null) ? mb_strtolower((string) $request['action']) : '';

        if ($action === 'get') {
            if (! $this->isPlatformSuperAdmin($user) && ! $user->can('View:StudentEnrollment')) {
                return json_encode(['error' => true, 'message' => 'You are not permitted to view enrollment records.']);
            }

            return $this->handleGet($request);
        }

        if ($action === 'create') {
            if (! $this->isPlatformSuperAdmin($user) && ! $user->can('Create:StudentEnrollment')) {
                return json_encode(['error' => true, 'message' => 'You are not permitted to create enrollment records.']);
            }
        } elseif ($action === 'soft_delete' || $action === 'delete') {
            if (! $this->isPlatformSuperAdmin($user) && ! $user->can('Delete:StudentEnrollment')) {
                return json_encode(['error' => true, 'message' => 'You are not permitted to delete enrollment records.']);
            }
        } elseif ($action === 'restore') {
            if (! $this->isPlatformSuperAdmin($user) && ! $user->can('Restore:StudentEnrollment') && ! $user->can('Delete:StudentEnrollment')) {
                return json_encode(['error' => true, 'message' => 'You are not permitted to restore enrollment records.']);
            }
        } elseif (! $this->isPlatformSuperAdmin($user) && ! $user->can('Update:StudentEnrollment')) {
            return json_encode(['error' => true, 'message' => 'You are not permitted to manage enrollment records.']);
        }

        return match ($action) {
            'create' => $this->handleCreate($request, $user),
            'update' => $this->handleUpdate($request, $user),
            'update_status' => $this->handleUpdateStatus($request, $user),
            'soft_delete', 'delete' => $this->handleSoftDelete($request, $user),
            'restore' => $this->handleRestore($request, $user),
            'transfer_to_student' => $this->handleTransferToStudent($request, $user),
            default => json_encode(['error' => true, 'message' => "Unknown action '{$action}'. Supported: create, update, update_status, soft_delete, restore, transfer_to_student, get."]),
        };
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()
                ->enum(['create', 'update', 'update_status', 'soft_delete', 'restore', 'transfer_to_student', 'get'])
                ->required()
                ->description('Enrollment lifecycle operation to perform.'),
            'enrollment_id' => $schema->integer()
                ->description('Internal StudentEnrollment ID for update, status, delete, restore, transfer, or get.'),
            'student_id' => $schema->string()
                ->description('Student database ID or student number for create or get.'),
            'target_student_id' => $schema->string()
                ->description('Target student database ID or student number for transfer_to_student.'),
            'course_code' => $schema->string()
                ->description('Academic program code (e.g. BSIT, BSCS) for create or update.'),
            'course_id' => $schema->integer()
                ->description('Program database ID.'),
            'school_year' => $schema->string()
                ->description('School year string (e.g. "2025 - 2026"). Defaults to current active term.'),
            'semester' => $schema->integer()
                ->enum([1, 2, 3])
                ->description('Semester: 1 or 2.'),
            'academic_year' => $schema->integer()
                ->description('Student year level (1 to 5).'),
            'status' => $schema->string()
                ->enum(['enrolled', 'pending', 'cancelled', 'dropped', 'completed', 'transferred'])
                ->description('Enrollment status for create or update_status.'),
            'downpayment' => $schema->number()
                ->description('Assessed or received downpayment amount.'),
            'remarks' => $schema->string()
                ->description('Administrative remarks or explanatory notes.'),
            'reason' => $schema->string()
                ->description('Reason for status change, cancellation, soft delete, or transfer.'),
            'include_trashed' => $schema->boolean()
                ->description('When true for get, includes soft-deleted enrollments.'),
            'preview' => $schema->boolean()
                ->description('When true for transfer_to_student, previews the transfer impact without committing.'),
        ];
    }

    protected function needsApproval(Request $request): Approval|bool
    {
        $rawAction = $request['action'] ?? '';
        $action = is_scalar($rawAction) ? mb_trim(mb_strtolower((string) $rawAction)) : '';

        if ($action === 'get') {
            return false;
        }

        $isHighImpact = in_array($action, ['soft_delete', 'delete', 'transfer_to_student'], true);
        if (! $isHighImpact && $this->mayAutoApproveNonDestructive()) {
            return false;
        }

        if ($action === 'create') {
            $student = $request['student_id'] ?? 'student';
            $term = ($request['school_year'] ?? 'current year').' Sem '.($request['semester'] ?? 'current sem');

            return Approval::required("Create new official enrollment record for {$student} for {$term}?");
        }

        if ($action === 'update') {
            $id = $request['enrollment_id'] ?? 'unknown';

            return Approval::required("Update enrollment record #{$id}?");
        }

        if ($action === 'update_status') {
            $id = $request['enrollment_id'] ?? 'unknown';
            $status = $request['status'] ?? 'unknown';
            $reason = ! empty($request['reason']) ? " Reason: {$request['reason']}" : '';

            return Approval::required("Change enrollment #{$id} status to '{$status}'?{$reason}");
        }

        if ($action === 'soft_delete' || $action === 'delete') {
            $id = $request['enrollment_id'] ?? 'unknown';
            $reason = ! empty($request['reason']) ? " Reason: {$request['reason']}" : '';

            return Approval::required("Soft-delete enrollment record #{$id}?{$reason} This will move it to trash.");
        }

        if ($action === 'restore') {
            $id = $request['enrollment_id'] ?? 'unknown';

            return Approval::required("Restore soft-deleted enrollment record #{$id}?");
        }

        if ($action === 'transfer_to_student') {
            if ($this->isPreviewRequested($request)) {
                return false;
            }

            $id = $request['enrollment_id'] ?? 'unknown';
            $target = $request['target_student_id'] ?? 'target student';

            return Approval::required("Transfer enrollment #{$id} to student {$target}? This will permanently reassign the enrollment and associated records.");
        }

        return false;
    }

    private function handleGet(Request $request): string
    {
        $enrollmentId = ! empty($request['enrollment_id']) ? (int) $request['enrollment_id'] : null;
        $studentId = $request['student_id'] ?? null;
        $includeTrashed = $this->parseBoolean($request['include_trashed'] ?? false);

        $query = $this->scopedEnrollmentQuery(withTrashed: $includeTrashed);

        if ($enrollmentId !== null) {
            $enrollment = (clone $query)->with(['student', 'course', 'subjectsEnrolled.subject'])->find($enrollmentId);
            if (! $enrollment instanceof StudentEnrollment) {
                return json_encode(['found' => false, 'message' => "Enrollment ID #{$enrollmentId} not found."]);
            }

            return json_encode([
                'found' => true,
                'enrollment' => $this->formatEnrollment($enrollment),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        }

        if (filled($studentId)) {
            $student = $this->resolveStudent((string) $studentId, withTrashed: $includeTrashed);
            if (! $student instanceof Student) {
                return json_encode(['found' => false, 'message' => "Student '{$studentId}' not found."]);
            }

            $enrollments = (clone $query)
                ->where('student_id', (string) $student->id)
                ->with(['course', 'subjectsEnrolled.subject'])
                ->orderBy('id', 'desc')
                ->get()
                ->map(fn (StudentEnrollment $e) => $this->formatEnrollment($e))
                ->all();

            return json_encode([
                'found' => true,
                'student' => [
                    'id' => $student->id,
                    'student_number' => (string) $student->student_id,
                    'name' => $student->full_name,
                ],
                'count' => count($enrollments),
                'enrollments' => $enrollments,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        }

        return json_encode(['error' => true, 'message' => 'Either enrollment_id or student_id is required.']);
    }

    private function handleCreate(Request $request, User $actor): string
    {
        $studentId = $request['student_id'] ?? null;
        if (! $studentId) {
            return json_encode(['error' => true, 'message' => 'student_id is required to create an enrollment.']);
        }

        $student = $this->resolveStudent((string) $studentId);
        if (! $student instanceof Student) {
            return json_encode(['error' => true, 'message' => "Student '{$studentId}' not found."]);
        }

        $schoolYear = (string) (($request['school_year'] ?? null) ?: $this->settingsService->getCurrentSchoolYearString());
        $semester = (int) (($request['semester'] ?? null) ?: $this->settingsService->getCurrentSemester());

        $resolvedSchoolId = $this->resolveSchoolId($actor);
        $courseId = null;
        if (! empty($request['course_id'])) {
            $requestedCourse = $this->findScopedCourseById((int) $request['course_id'], $resolvedSchoolId);
            if (! $requestedCourse instanceof Course) {
                return json_encode(['error' => true, 'message' => 'The specified course_id does not belong to the selected school.']);
            }
            $courseId = $requestedCourse->id;
        } elseif (! empty($request['course_code'])) {
            $code = mb_strtoupper(mb_trim((string) $request['course_code']));
            $course = $this->findScopedCourseByCode($code, $resolvedSchoolId);
            if (! $course instanceof Course) {
                return json_encode(['error' => true, 'message' => "Course '{$code}' not found in the selected school."]);
            }
            $courseId = $course->id;
        } else {
            $courseId = $student->course_id;
        }

        $pendingStatus = app(EnrollmentPipelineService::class)->getPendingStatus();
        $academicYear = (int) (($request['academic_year'] ?? null) ?: ($student->academic_year ?: 1));
        $downpayment = 0.0;
        if ($request->has('downpayment') && ($request->all()['downpayment'] ?? null) !== null) {
            $rawDownpayment = $request->all()['downpayment'];
            if (! $this->isNonNegativeFiniteNumber($rawDownpayment)) {
                return json_encode(['error' => true, 'message' => 'downpayment must be a non-negative finite amount.']);
            }
            $downpayment = (float) $rawDownpayment;
            if ($downpayment > 0 && ! $this->canManageDownpayment($actor)) {
                return json_encode([
                    'error' => true,
                    'message' => 'You are not permitted to set or modify enrollment downpayment amounts.',
                ]);
            }
        }
        $remarks = (string) ($request['remarks'] ?? 'Created via AI ManageEnrollmentTool.');

        $schoolId = $student->school_id ?: ($student->institution_id ?: ($resolvedSchoolId ?: 1));

        $submission = new EnrollmentSubmissionData(
            enrollmentAttributes: [
                'student_id' => $student->id,
                'school_id' => $schoolId,
                'course_id' => $courseId,
                'school_year' => $schoolYear,
                'semester' => $semester,
                'academic_year' => $academicYear,
                'status' => $pendingStatus,
                'downpayment' => $downpayment,
                'remarks' => $remarks,
            ],
            billingOverrides: ['downpayment' => $downpayment],
            channel: 'administrator',
            idempotencyKey: 'ai-enrollment:'.$student->id.':'.$schoolYear.':'.$semester.':'.Str::uuid(),
            actor: $actor,
        );

        $enrollment = app(EnrollmentWorkflowCoordinator::class)->submit($submission);

        return json_encode([
            'success' => true,
            'action' => 'create',
            'message' => "Successfully created enrollment #{$enrollment->id} for {$student->full_name}.",
            'enrollment' => $this->formatEnrollment($enrollment->fresh(['course', 'student'])),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    private function handleUpdate(Request $request, User $actor): string
    {
        $enrollmentId = (int) ($request['enrollment_id'] ?? 0);
        $enrollment = $this->scopedEnrollmentQuery()->find($enrollmentId);
        if (! $enrollment instanceof StudentEnrollment) {
            return json_encode(['error' => true, 'message' => "Enrollment #{$enrollmentId} not found."]);
        }

        $resolvedSchoolId = $this->resolveSchoolId($actor);
        $fields = [];
        if (! empty($request['course_code'])) {
            $code = mb_strtoupper(mb_trim((string) $request['course_code']));
            $course = $this->findScopedCourseByCode($code, $resolvedSchoolId);
            if (! $course instanceof Course) {
                return json_encode(['error' => true, 'message' => "Course '{$code}' not found in the selected school."]);
            }
            $fields['course_id'] = $course->id;
        } elseif (! empty($request['course_id'])) {
            $course = $this->findScopedCourseById((int) $request['course_id'], $resolvedSchoolId);
            if (! $course instanceof Course) {
                return json_encode(['error' => true, 'message' => 'The specified course_id does not belong to the selected school.']);
            }
            $fields['course_id'] = $course->id;
        }

        if (isset($request['school_year'])) {
            $fields['school_year'] = (string) $request['school_year'];
        }
        if (isset($request['semester'])) {
            $fields['semester'] = (int) $request['semester'];
        }
        if (isset($request['academic_year'])) {
            $fields['academic_year'] = (int) $request['academic_year'];
        }
        if ($request->has('downpayment')) {
            if (! $this->canManageDownpayment($actor)) {
                return json_encode([
                    'error' => true,
                    'message' => 'You are not permitted to modify enrollment downpayment amounts.',
                ]);
            }
            $rawDownpayment = $request->all()['downpayment'] ?? null;
            if (! $this->isNonNegativeFiniteNumber($rawDownpayment)) {
                return json_encode(['error' => true, 'message' => 'downpayment must be a non-negative finite amount.']);
            }
            $fields['downpayment'] = (float) $rawDownpayment;
        }
        if (isset($request['remarks'])) {
            $fields['remarks'] = (string) $request['remarks'];
        }

        if ($fields === []) {
            return json_encode(['error' => true, 'message' => 'No updatable fields provided.']);
        }

        $enrollment->update($fields);

        EnrollmentWorkflowEvent::query()->create([
            'student_enrollment_id' => $enrollment->id,
            'actor_id' => $actor->id,
            'event_type' => 'enrollment_updated',
            'reason' => (string) ($request['reason'] ?? 'Enrollment details updated via AI copilot.'),
            'from_step_key' => $enrollment->current_step_key,
            'to_step_key' => $enrollment->current_step_key,
            'status' => $enrollment->status,
        ]);

        return json_encode([
            'success' => true,
            'action' => 'update',
            'message' => "Enrollment #{$enrollment->id} updated successfully.",
            'enrollment' => $this->formatEnrollment($enrollment->fresh(['course', 'student'])),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    private function handleUpdateStatus(Request $request, User $actor): string
    {
        $enrollmentId = (int) ($request['enrollment_id'] ?? 0);
        $newStatus = mb_strtolower((string) ($request['status'] ?? ''));
        $reason = (string) ($request['reason'] ?? 'Status updated via AI copilot.');

        $enrollment = $this->scopedEnrollmentQuery()->find($enrollmentId);
        if (! $enrollment instanceof StudentEnrollment) {
            return json_encode(['error' => true, 'message' => "Enrollment #{$enrollmentId} not found."]);
        }

        if ($enrollment->workflow_runtime === StudentEnrollment::WorkflowRuntimePolicyV1) {
            return json_encode([
                'error' => true,
                'message' => 'Policy-governed enrollment statuses cannot be overwritten directly. Advance or cancel the enrollment through the configured workflow transitions.',
            ]);
        }

        $oldStatus = $enrollment->status;
        $enrollment->update(['status' => $newStatus]);

        EnrollmentWorkflowEvent::query()->create([
            'student_enrollment_id' => $enrollment->id,
            'actor_id' => $actor->id,
            'event_type' => 'status_changed',
            'reason' => "Status changed from '{$oldStatus}' to '{$newStatus}': {$reason}",
            'from_step_key' => $enrollment->current_step_key,
            'to_step_key' => $enrollment->current_step_key,
            'status' => $newStatus,
        ]);

        return json_encode([
            'success' => true,
            'action' => 'update_status',
            'message' => "Enrollment #{$enrollment->id} status updated from '{$oldStatus}' to '{$newStatus}'.",
            'old_status' => $oldStatus,
            'new_status' => $newStatus,
            'enrollment_id' => $enrollment->id,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    private function handleSoftDelete(Request $request, User $actor): string
    {
        $enrollmentId = (int) ($request['enrollment_id'] ?? 0);
        $reason = (string) ($request['reason'] ?? 'Soft-deleted via AI copilot.');

        $enrollment = $this->scopedEnrollmentQuery()->find($enrollmentId);
        if (! $enrollment instanceof StudentEnrollment) {
            return json_encode(['error' => true, 'message' => "Enrollment #{$enrollmentId} not found."]);
        }

        EnrollmentWorkflowEvent::query()->create([
            'student_enrollment_id' => $enrollment->id,
            'actor_id' => $actor->id,
            'event_type' => 'enrollment_soft_deleted',
            'reason' => $reason,
            'from_step_key' => $enrollment->current_step_key,
            'to_step_key' => $enrollment->current_step_key,
            'status' => $enrollment->status,
        ]);

        $enrollment->delete();

        return json_encode([
            'success' => true,
            'action' => 'soft_delete',
            'message' => "Enrollment #{$enrollmentId} soft-deleted successfully.",
            'enrollment_id' => $enrollmentId,
            'reason' => $reason,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    private function handleRestore(Request $request, User $actor): string
    {
        $enrollmentId = (int) ($request['enrollment_id'] ?? 0);
        $enrollment = $this->scopedEnrollmentQuery(withTrashed: true)->find($enrollmentId);
        if (! $enrollment instanceof StudentEnrollment) {
            return json_encode(['error' => true, 'message' => "Enrollment #{$enrollmentId} not found (including trashed)."]);
        }

        if (! $enrollment->trashed()) {
            return json_encode([
                'success' => true,
                'action' => 'restore',
                'message' => "Enrollment #{$enrollmentId} is already active.",
                'already_active' => true,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        }

        $enrollment->restore();

        EnrollmentWorkflowEvent::query()->create([
            'student_enrollment_id' => $enrollment->id,
            'actor_id' => $actor->id,
            'event_type' => 'enrollment_restored',
            'reason' => (string) ($request['reason'] ?? 'Restored from trash via AI copilot.'),
            'from_step_key' => $enrollment->current_step_key,
            'to_step_key' => $enrollment->current_step_key,
            'status' => $enrollment->status,
        ]);

        return json_encode([
            'success' => true,
            'action' => 'restore',
            'message' => "Enrollment #{$enrollmentId} restored successfully.",
            'enrollment' => $this->formatEnrollment($enrollment->fresh(['course', 'student'])),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    private function handleTransferToStudent(Request $request, User $actor): string
    {
        $enrollmentId = (int) ($request['enrollment_id'] ?? 0);
        $targetId = (string) ($request['target_student_id'] ?? '');

        if (blank($targetId)) {
            return json_encode(['error' => true, 'message' => 'target_student_id is required.']);
        }

        $enrollment = $this->scopedEnrollmentQuery(withTrashed: true)->find($enrollmentId);
        if (! $enrollment instanceof StudentEnrollment) {
            return json_encode(['error' => true, 'message' => "Enrollment #{$enrollmentId} not found."]);
        }

        $resolvedSchoolId = $this->resolveSchoolId($actor);
        $sourceStudent = $enrollment->student;
        $sourceBelongsToSchool = $sourceStudent instanceof Student
            && $sourceStudent->exists
            && ($resolvedSchoolId === null
                || (int) $sourceStudent->school_id === (int) $resolvedSchoolId
                || ($sourceStudent->school_id === null && (int) $sourceStudent->institution_id === (int) $resolvedSchoolId));

        if (! $sourceBelongsToSchool) {
            $sourceStudent = null;

            if (is_numeric($enrollment->student_id)) {
                $query = Student::withTrashed()->withoutSchoolScope();
                if ($resolvedSchoolId !== null) {
                    $query->where(function ($scope) use ($resolvedSchoolId): void {
                        $scope->where('school_id', $resolvedSchoolId)
                            ->orWhere(function ($legacy) use ($resolvedSchoolId): void {
                                $legacy->whereNull('school_id')
                                    ->where('institution_id', $resolvedSchoolId);
                            });
                    });
                }
                $sourceStudent = $query->find((int) $enrollment->student_id);
            }

            if (! $sourceStudent instanceof Student && filled($enrollment->student_id)) {
                $sourceStudent = $this->resolveStudent((string) $enrollment->student_id, withTrashed: true);
            }
        }
        if (! $sourceStudent instanceof Student || ! $sourceStudent->exists) {
            return json_encode(['error' => true, 'message' => 'Source student record could not be resolved.']);
        }

        $targetStudent = $this->resolveStudent($targetId, withTrashed: true);
        if (! $targetStudent instanceof Student) {
            return json_encode(['error' => true, 'message' => "Target student '{$targetId}' not found."]);
        }

        $options = [
            'enrollment_id' => $enrollment->id,
            'reason' => (string) ($request['reason'] ?? "Transfer enrollment #{$enrollment->id} to {$targetStudent->full_name}."),
        ];

        try {
            if ($this->isPreviewRequested($request)) {
                $previewData = $this->transferService->preview($sourceStudent, $targetStudent, $options);

                return json_encode([
                    'success' => true,
                    'action' => 'transfer_enrollment_preview',
                    ...$previewData,
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            }

            $result = $this->transferService->transfer($sourceStudent, $targetStudent, $actor, $options);

            return json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        } catch (Throwable $e) {
            return json_encode(['error' => true, 'message' => $e->getMessage()]);
        }
    }

    /** @return array<string, mixed> */
    private function formatEnrollment(StudentEnrollment $enrollment): array
    {
        return [
            'id' => $enrollment->id,
            'student_id' => $enrollment->student_id,
            'student_name' => $enrollment->student?->full_name ?? 'N/A',
            'course' => $enrollment->course?->code ?? 'N/A',
            'school_year' => $enrollment->school_year,
            'semester' => $enrollment->semester,
            'academic_year' => $enrollment->academic_year,
            'status' => $enrollment->status,
            'current_step_key' => $enrollment->current_step_key,
            'downpayment' => (float) $enrollment->downpayment,
            'remarks' => $enrollment->remarks,
            'is_trashed' => $enrollment->trashed(),
            'deleted_at' => $enrollment->deleted_at?->toIso8601String(),
            'enrolled_subjects_count' => $enrollment->subjectsEnrolled->count(),
        ];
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

    /** @return \Illuminate\Database\Eloquent\Builder<StudentEnrollment> */
    private function scopedEnrollmentQuery(bool $withTrashed = false): \Illuminate\Database\Eloquent\Builder
    {
        $schoolId = $this->resolveSchoolId(Auth::user());
        $query = $withTrashed ? StudentEnrollment::withTrashed() : StudentEnrollment::query();

        if ($schoolId !== null) {
            $query->where('school_id', $schoolId);
        }

        return $query;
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

    private function isNonNegativeFiniteNumber(mixed $value): bool
    {
        return is_numeric($value) && is_finite((float) $value) && (float) $value >= 0.0;
    }

    private function isPlatformSuperAdmin(User $user): bool
    {
        $superAdminRole = (string) config('filament-shield.super_admin.name', UserRole::SuperAdmin->value);

        return $user->hasAnyRole([$superAdminRole, UserRole::SuperAdmin->value, UserRole::Developer->value])
            || in_array($user->role, [UserRole::SuperAdmin, UserRole::Developer], true);
    }

    private function canManageDownpayment(User $user): bool
    {
        return $this->isPlatformSuperAdmin($user)
            || $user->can('manage_tuition_fees')
            || $user->can('process_payments')
            || $user->can('View:Cashier');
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
