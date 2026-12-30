<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enrollment\EnrollmentFeeCalculator;
use App\Enrollment\EnrollmentFeePolicy;
use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\EnrollmentWorkflowEvent;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\EnrollmentBillingService;
use App\Services\GeneralSettingsService;
use App\Services\GradeEvaluationService;
use App\Services\GradeReleaseService;
use App\Services\GradingSystemService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Manage the complete subject enrollment lifecycle: enroll student into subjects, drop subjects, update grades, update details (modular, credited, fees), transfer subject enrollment to another student, delete, or inspect records. Requires MCP write key and appropriate registrar permissions.')]
#[IsDestructive]
#[IsIdempotent]
final class ManageSubjectEnrollmentTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private ?EnrollmentBillingService $billingService = null,
    ) {
        $this->billingService ??= app(EnrollmentBillingService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin([
            'View:StudentEnrollment',
            'Update:StudentEnrollment',
            'Delete:StudentEnrollment',
        ]);
    }

    public function handle(Request $request): ResponseFactory
    {
        $action = mb_strtolower((string) $request->get('action'));

        if ($action === 'get') {
            $user = $this->requireAdmin($request);
            $this->requirePermission($user, 'View:StudentEnrollment', 'You are not permitted to view subject enrollments.');

            return $this->handleGet($request);
        }

        $user = $this->requireAdminWrite($request);

        if ($action === 'delete') {
            $this->requirePermission($user, 'Delete:StudentEnrollment', 'You are not permitted to delete subject enrollments.');
        } else {
            $this->requirePermission($user, 'Update:StudentEnrollment', 'You are not permitted to modify subject enrollments.');
        }

        return match ($action) {
            'enroll' => $this->handleEnroll($request, $user),
            'drop' => $this->handleDrop($request, $user),
            'update_grade' => $this->handleUpdateGrade($request, $user),
            'update_details' => $this->handleUpdateDetails($request, $user),
            'transfer_to_student' => $this->handleTransferToStudent($request, $user),
            'delete' => $this->handleDelete($request, $user),
            default => Response::structured([
                'error' => true,
                'message' => "Unsupported action '{$action}'. Valid: enroll, drop, update_grade, update_details, transfer_to_student, delete, get.",
            ]),
        };
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()
                ->enum(['enroll', 'drop', 'update_grade', 'update_details', 'transfer_to_student', 'delete', 'get'])
                ->required()
                ->description('Subject enrollment operation to perform.'),
            'subject_enrollment_id' => $schema->integer()
                ->description('Database ID of the subject_enrollments record.'),
            'enrollment_id' => $schema->integer()
                ->description('Target StudentEnrollment record ID.'),
            'student_id' => $schema->string()
                ->description('Student database ID or student number.'),
            'target_student_id' => $schema->string()
                ->description('Destination student ID or student number when transferring subject enrollment.'),
            'target_enrollment_id' => $schema->integer()
                ->description('Optional destination enrollment ID on target student when transferring.'),
            'subject_id' => $schema->integer()
                ->description('Subject database ID to enroll.'),
            'subject_code' => $schema->string()
                ->description('Subject code (e.g. "CS101", "MATH-1") to resolve.'),
            'class_id' => $schema->integer()
                ->description('Class section ID to link with this subject enrollment.'),
            'grade' => $schema->number()
                ->description('Numerical grade (e.g. 1.25, 88.5, 3.0).'),
            'grade_symbol' => $schema->string()
                ->description('Grade symbol or letter (e.g. "1.00", "A", "INC", "DRP").'),
            'remarks' => $schema->string()
                ->description('Academic remarks (e.g. "Passed", "Failed", "Incomplete").'),
            'is_modular' => $schema->boolean()
                ->description('Whether the subject enrollment is modular.'),
            'is_credited' => $schema->boolean()
                ->description('Whether this subject was credited from prior institution.'),
            'exclude_from_tuition' => $schema->boolean()
                ->description('When true, excludes subject units/fees from student tuition assessment (requires finance permission).'),
            'lecture_fee' => $schema->number()
                ->description('Custom lecture fee amount for this subject enrollment (requires finance permission).'),
            'laboratory_fee' => $schema->number()
                ->description('Custom laboratory fee amount for this subject enrollment (requires finance permission).'),
            'reason' => $schema->string()
                ->description('Reason for dropping, deleting, fee override, or transferring subject enrollment.'),
            'confirm' => $schema->boolean()
                ->description('Confirmation flag for destructive or transfer operations.'),
        ];
    }

    private function handleGet(Request $request): ResponseFactory
    {
        $school = $this->school();
        $id = $request->get('subject_enrollment_id') ? (int) $request->get('subject_enrollment_id') : null;
        $studentId = $request->get('student_id');

        if ($id !== null) {
            $record = SubjectEnrollment::query()
                ->where('school_id', $school->id)
                ->with(['student', 'enrollment', 'subject', 'class'])
                ->find($id);
            if (! $record instanceof SubjectEnrollment) {
                return Response::structured(['found' => false, 'message' => "Subject enrollment #{$id} not found."]);
            }

            return Response::structured([
                'found' => true,
                'subject_enrollment' => $this->formatSubjectEnrollment($record),
            ]);
        }

        if (filled($studentId)) {
            $student = $this->resolveSchoolStudent((string) $studentId, withTrashed: true, school: $school);
            if (! $student instanceof Student) {
                return Response::structured(['found' => false, 'message' => "Student '{$studentId}' not found."]);
            }

            $records = SubjectEnrollment::query()
                ->where('school_id', $school->id)
                ->where('student_id', $student->id)
                ->with(['subject', 'class', 'enrollment'])
                ->orderBy('id', 'desc')
                ->get()
                ->map(fn (SubjectEnrollment $se): array => $this->formatSubjectEnrollment($se))
                ->all();

            return Response::structured([
                'found' => true,
                'student' => [
                    'id' => $student->id,
                    'student_number' => (string) $student->student_id,
                    'name' => $student->full_name,
                ],
                'count' => count($records),
                'subjects' => $records,
            ]);
        }

        return Response::structured(['error' => true, 'message' => 'Either subject_enrollment_id or student_id is required.']);
    }

    private function handleEnroll(Request $request, User $actor): ResponseFactory
    {
        $school = $this->school(forMutation: true);
        $studentId = $request->get('student_id');
        $enrollmentId = $request->get('enrollment_id') ? (int) $request->get('enrollment_id') : null;

        $student = null;
        $enrollment = null;

        if ($enrollmentId !== null) {
            $enrollment = StudentEnrollment::query()->where('school_id', $school->id)->find($enrollmentId);
            if ($enrollment instanceof StudentEnrollment) {
                $student = $enrollment->student;
            }
        } elseif (filled($studentId)) {
            $student = $this->resolveSchoolStudent((string) $studentId, school: $school);
            if ($student instanceof Student) {
                $enrollment = $student->studentEnrollments()->where('school_id', $school->id)->latest('id')->first();
            }
        }

        if (! $student instanceof Student || ! $student->exists) {
            return Response::structured(['error' => true, 'message' => 'Valid student or enrollment record required.']);
        }

        $excludeFromTuition = $this->parseBoolean($request->get('exclude_from_tuition', false));
        $isModular = $this->parseBoolean($request->get('is_modular', false));
        $isCredited = $this->parseBoolean($request->get('is_credited', false));

        $hasFeeOverride = ($request->has('lecture_fee') && $request->get('lecture_fee') !== null)
            || ($request->has('laboratory_fee') && $request->get('laboratory_fee') !== null)
            || $excludeFromTuition;

        if ($hasFeeOverride) {
            $this->requireAnyPermission(
                $actor,
                ['manage_tuition_fees', 'process_payments'],
                'You are not permitted to override subject fees or exclude subjects from tuition.'
            );

            foreach (['lecture_fee', 'laboratory_fee'] as $feeField) {
                if ($request->has($feeField) && $request->get($feeField) !== null && ! $this->isNonNegativeFiniteNumber($request->get($feeField))) {
                    return Response::structured(['error' => true, 'message' => "{$feeField} must be a non-negative amount."]);
                }
            }
        }

        $classId = $request->get('class_id') ? (int) $request->get('class_id') : null;
        if ($classId !== null) {
            $class = Classes::query()->withoutSchoolScope()->find($classId);
            if (! $class instanceof Classes || ($class->school_id !== null && (int) $class->school_id !== (int) $school->id)) {
                return Response::structured(['error' => true, 'message' => "Class #{$classId} does not belong to the selected school."]);
            }
        }

        $subject = null;
        if ($request->get('subject_id')) {
            $subject = Subject::query()->find((int) $request->get('subject_id'));
        } elseif ($request->get('subject_code')) {
            $code = mb_strtoupper(mb_trim((string) $request->get('subject_code')));
            $subject = Subject::query()->where('code', $code)->first();
        }

        if (! $subject instanceof Subject) {
            return Response::structured(['error' => true, 'message' => 'Valid subject_id or subject_code is required.']);
        }

        $createdRecord = DB::transaction(function () use ($student, $enrollment, $subject, $classId, $school, $request, $actor, $hasFeeOverride, $isModular, $isCredited, $excludeFromTuition): SubjectEnrollment {
            if (! $enrollment instanceof StudentEnrollment) {
                $settings = app(GeneralSettingsService::class);
                $currentSy = (string) ($settings->getCurrentSchoolYearString() ?: date('Y').' - '.(date('Y') + 1));
                $currentSem = (int) ($settings->getCurrentSemester() ?: 1);

                $enrollment = StudentEnrollment::query()->create([
                    'student_id' => (string) $student->id,
                    'school_id' => $school->id,
                    'course_id' => $student->course_id,
                    'academic_year' => $student->academic_year ?: 1,
                    'semester' => $currentSem,
                    'school_year' => $currentSy,
                    'status' => 'enrolled',
                    'workflow_runtime' => StudentEnrollment::WorkflowRuntimePolicyV1,
                ]);
            }

            $overrides = [];
            if ($hasFeeOverride) {
                foreach (['lecture_fee', 'laboratory_fee'] as $key) {
                    if ($request->has($key) && $request->get($key) !== null) {
                        $overrides[$key] = max(0.0, (float) $request->get($key));
                    }
                }
            }

            $fees = (new EnrollmentFeeCalculator)->subject(
                $subject->toArray(),
                (new EnrollmentFeePolicy)->forEnrollment($enrollment),
                $isModular,
                $overrides,
            );

            $record = SubjectEnrollment::query()->create([
                'student_id' => $student->id,
                'enrollment_id' => $enrollment->id,
                'subject_id' => $subject->id,
                'class_id' => $classId,
                'school_id' => $school->id,
                'school_year' => $enrollment->school_year ?? 'Current',
                'semester' => $enrollment->semester ?? 1,
                'academic_year' => $enrollment->academic_year ?? $student->academic_year ?? 1,
                'is_modular' => $isModular,
                'is_credited' => $isCredited,
                'exclude_from_tuition' => $hasFeeOverride && $excludeFromTuition,
                'lecture_fee' => $fees['lecture_fee'],
                'laboratory_fee' => $fees['laboratory_fee'],
            ]);

            if ($classId !== null) {
                ClassEnrollment::query()->firstOrCreate([
                    'student_id' => $student->id,
                    'class_id' => $classId,
                ], [
                    'school_id' => $school->id,
                    'status' => true,
                ]);
            }

            $this->billingService->recalculateEnrollmentTuition($enrollment);

            EnrollmentWorkflowEvent::query()->create([
                'student_enrollment_id' => $enrollment->id,
                'actor_id' => $actor->id,
                'event_type' => $hasFeeOverride ? 'subject_enrolled_with_fee_override' : 'subject_enrolled',
                'reason' => (string) ($request->get('reason') ?? "Enrolled into {$subject->code} via MCP ManageSubjectEnrollmentTool."),
                'result' => [
                    'subject_id' => $subject->id,
                    'class_id' => $classId,
                    'lecture_fee' => $fees['lecture_fee'],
                    'laboratory_fee' => $fees['laboratory_fee'],
                    'exclude_from_tuition' => (bool) $record->exclude_from_tuition,
                ],
            ]);

            return $record;
        });

        return Response::structured([
            'success' => true,
            'action' => 'enroll',
            'message' => "Enrolled {$student->full_name} into {$subject->code} successfully.",
            'subject_enrollment' => $this->formatSubjectEnrollment($createdRecord->fresh(['subject', 'class'])),
        ]);
    }

    private function handleDrop(Request $request, User $actor): ResponseFactory
    {
        $school = $this->school(forMutation: true);
        $id = (int) $request->get('subject_enrollment_id');
        $reason = (string) ($request->get('reason') ?? 'Subject dropped via administrative MCP.');

        $record = SubjectEnrollment::query()->where('school_id', $school->id)->find($id);
        if (! $record instanceof SubjectEnrollment) {
            return Response::structured(['error' => true, 'message' => "Subject enrollment #{$id} not found."]);
        }

        $enrollment = $record->enrollment;
        $classId = $record->class_id;
        $studentId = $record->student_id;
        $subjectCode = $record->subject?->code ?? 'N/A';

        DB::transaction(function () use ($record, $enrollment, $classId, $studentId, $reason, $actor): void {
            if ($classId !== null) {
                ClassEnrollment::query()
                    ->where('student_id', $studentId)
                    ->where('class_id', $classId)
                    ->lockForUpdate()->get()->each(fn (ClassEnrollment $item) => $item->delete());
            }

            $record->delete();

            if ($enrollment instanceof StudentEnrollment) {
                $this->billingService->recalculateEnrollmentTuition($enrollment);
            }

            EnrollmentWorkflowEvent::query()->create([
                'student_enrollment_id' => $enrollment?->id ?? 0,
                'actor_id' => $actor->id,
                'event_type' => 'subject_dropped',
                'reason' => $reason,
            ]);
        });

        return Response::structured([
            'success' => true,
            'action' => 'drop',
            'message' => "Subject {$subjectCode} (enrollment #{$id}) dropped successfully.",
            'reason' => $reason,
        ]);
    }

    private function handleUpdateGrade(Request $request, User $actor): ResponseFactory
    {
        $school = $this->school(forMutation: true);
        $id = (int) $request->get('subject_enrollment_id');
        $record = SubjectEnrollment::query()
            ->where('school_id', $school->id)
            ->with(['student', 'enrollment'])
            ->find($id);

        if (! $record instanceof SubjectEnrollment) {
            return Response::structured(['error' => true, 'message' => "Subject enrollment #{$id} not found."]);
        }

        // Respect published grade-release lock unless caller holds Manage:GradeRelease,
        // including when the student or parent enrollment has been soft-deleted.
        $enrollment = $record->enrollment
            ?? ($record->enrollment_id !== null
                ? StudentEnrollment::withTrashed()->withoutSchoolScope()->find($record->enrollment_id)
                : null);
        $student = $record->student;
        if (! $student instanceof Student || ! $student->exists) {
            $studentLookupId = $record->student_id ?? $enrollment?->student_id;
            $student = $studentLookupId !== null
                ? Student::withTrashed()->withoutSchoolScope()->find($studentLookupId)
                : null;
        }
        $schoolYear = filled($record->school_year) ? $record->school_year : $enrollment?->school_year;
        $semester = $record->semester ?: $enrollment?->semester;
        if ($student instanceof Student && $student->exists && filled($schoolYear) && $semester !== null) {
            $gradeRelease = app(GradeReleaseService::class);
            $releases = $gradeRelease->releases($student);
            $periodKey = $gradeRelease->key($schoolYear, $semester);

            if ($releases->has($periodKey) && ! $this->isPlatformSuperAdmin($actor) && ! $actor->can('Manage:GradeRelease')) {
                return Response::structured([
                    'error' => true,
                    'message' => 'Grades for this term have already been published and locked. Unpublish or obtain Manage:GradeRelease permission before modifying.',
                ]);
            }
        }

        $hasGrade = $request->has('grade') && $request->get('grade') !== null;
        $hasSymbol = $request->has('grade_symbol');
        $hasRemarks = $request->has('remarks');

        if (! $hasGrade && ! $hasSymbol && ! $hasRemarks) {
            return Response::structured(['error' => true, 'message' => 'No grade fields provided to update.']);
        }

        if ($hasGrade && ! $this->isNonNegativeFiniteNumber($request->get('grade'))) {
            return Response::structured(['error' => true, 'message' => 'grade must be a non-negative finite numeric value.']);
        }

        $gradingSystem = app(GradingSystemService::class);
        $gradeEvaluation = app(GradeEvaluationService::class);
        $policy = $gradingSystem->ensureConfig($school);

        DB::transaction(function () use ($record, $request, $actor, $hasGrade, $hasSymbol, $hasRemarks, $gradeEvaluation, $policy): void {
            $evaluation = null;

            if ($hasGrade) {
                $numeric = (float) $request->get('grade');
                $evaluation = $gradeEvaluation->evaluate($numeric, $policy, [
                    'classification' => $record->classification,
                ]);
                $record->grade = $numeric;
                $record->grade_symbol = $hasSymbol ? (string) $request->get('grade_symbol') : $evaluation['symbol'];
                $record->grade_outcome = $evaluation['outcome'];
                $record->grade_quality_points = $evaluation['quality_points'];
                $record->grading_policy_version_id = $policy['policy_version_id'] ?? null;
            } elseif ($hasSymbol) {
                $record->grade_symbol = (string) $request->get('grade_symbol');
            }

            if ($hasRemarks) {
                $record->remarks = (string) $request->get('remarks');
            } elseif ($evaluation !== null && $evaluation['outcome'] !== 'incomplete') {
                $record->remarks ??= ucfirst((string) $evaluation['outcome']);
            }

            $record->save();

            if ($record->class_id !== null) {
                $classEnrollment = ClassEnrollment::query()
                    ->where('student_id', $record->student_id)
                    ->where('class_id', $record->class_id)
                    ->first();

                if ($classEnrollment instanceof ClassEnrollment) {
                    if ($hasGrade) {
                        $classEnrollment->total_average = $record->grade;
                    }
                    if ($evaluation !== null) {
                        $classEnrollment->grade_symbol = $record->grade_symbol;
                        $classEnrollment->grade_outcome = $record->grade_outcome;
                        $classEnrollment->grade_quality_points = $record->grade_quality_points;
                        $classEnrollment->grading_policy_version_id = $record->grading_policy_version_id;
                    }
                    if ($hasRemarks) {
                        $classEnrollment->remarks = $record->remarks;
                    }
                    $classEnrollment->save();
                }
            }

            EnrollmentWorkflowEvent::query()->create([
                'student_enrollment_id' => $record->enrollment_id ?? 0,
                'actor_id' => $actor->id,
                'event_type' => 'subject_grade_updated',
                'reason' => (string) ($request->get('reason') ?? 'Grade updated via MCP ManageSubjectEnrollmentTool.'),
                'result' => [
                    'subject_enrollment_id' => $record->id,
                    'grade' => $record->grade !== null ? (float) $record->grade : null,
                    'grade_symbol' => $record->grade_symbol,
                    'grade_outcome' => $record->grade_outcome,
                    'remarks' => $record->remarks,
                ],
            ]);
        });

        return Response::structured([
            'success' => true,
            'action' => 'update_grade',
            'message' => "Grades for subject enrollment #{$id} updated successfully.",
            'subject_enrollment' => $this->formatSubjectEnrollment($record->fresh(['subject', 'class'])),
        ]);
    }

    private function handleUpdateDetails(Request $request, User $actor): ResponseFactory
    {
        $school = $this->school(forMutation: true);
        $id = (int) $request->get('subject_enrollment_id');
        $record = SubjectEnrollment::query()->where('school_id', $school->id)->find($id);
        if (! $record instanceof SubjectEnrollment) {
            return Response::structured(['error' => true, 'message' => "Subject enrollment #{$id} not found."]);
        }

        $touchesFinance = $request->has('exclude_from_tuition')
            || $request->has('lecture_fee')
            || $request->has('laboratory_fee');

        if ($touchesFinance) {
            $this->requireAnyPermission(
                $actor,
                ['manage_tuition_fees', 'process_payments'],
                'You are not permitted to override subject fees or exclude subjects from tuition.'
            );
        }

        $fields = [];
        if ($request->has('is_modular')) {
            $fields['is_modular'] = $this->parseBoolean($request->get('is_modular'));
        }
        if ($request->has('is_credited')) {
            $fields['is_credited'] = $this->parseBoolean($request->get('is_credited'));
        }
        if ($request->has('exclude_from_tuition')) {
            $fields['exclude_from_tuition'] = $this->parseBoolean($request->get('exclude_from_tuition'));
        }
        if ($request->has('lecture_fee')) {
            $rawLectureFee = $request->get('lecture_fee');
            if (! $this->isNonNegativeFiniteNumber($rawLectureFee)) {
                return Response::structured(['error' => true, 'message' => 'lecture_fee must be a non-negative amount.']);
            }
            $fields['lecture_fee'] = (float) $rawLectureFee;
        }
        if ($request->has('laboratory_fee')) {
            $rawLabFee = $request->get('laboratory_fee');
            if (! $this->isNonNegativeFiniteNumber($rawLabFee)) {
                return Response::structured(['error' => true, 'message' => 'laboratory_fee must be a non-negative amount.']);
            }
            $fields['laboratory_fee'] = (float) $rawLabFee;
        }

        if ($fields === []) {
            return Response::structured(['error' => true, 'message' => 'No detail fields provided to update.']);
        }

        DB::transaction(function () use ($record, $fields, $actor, $request): void {
            $record->update($fields);

            if ($record->enrollment instanceof StudentEnrollment) {
                $this->billingService->recalculateEnrollmentTuition($record->enrollment);
            }

            EnrollmentWorkflowEvent::query()->create([
                'student_enrollment_id' => $record->enrollment_id ?? 0,
                'actor_id' => $actor->id,
                'event_type' => 'subject_enrollment_details_updated',
                'reason' => (string) ($request->get('reason') ?? 'Subject enrollment details updated via MCP.'),
                'result' => [
                    'subject_enrollment_id' => $record->id,
                    'updated_fields' => $fields,
                ],
            ]);
        });

        return Response::structured([
            'success' => true,
            'action' => 'update_details',
            'message' => "Subject enrollment #{$id} details updated successfully.",
            'subject_enrollment' => $this->formatSubjectEnrollment($record->fresh(['subject', 'class'])),
        ]);
    }

    private function handleTransferToStudent(Request $request, User $actor): ResponseFactory
    {
        $school = $this->school(forMutation: true);
        $id = (int) $request->get('subject_enrollment_id');
        $targetId = (string) $request->get('target_student_id');
        $targetEnrollmentId = $request->get('target_enrollment_id') ? (int) $request->get('target_enrollment_id') : null;

        if (blank($targetId)) {
            return Response::structured(['error' => true, 'message' => 'target_student_id is required.']);
        }

        $record = SubjectEnrollment::query()->where('school_id', $school->id)->find($id);
        if (! $record instanceof SubjectEnrollment) {
            return Response::structured(['error' => true, 'message' => "Subject enrollment #{$id} not found."]);
        }

        $target = $this->resolveSchoolStudent($targetId, withTrashed: true, school: $school);
        if (! $target instanceof Student) {
            return Response::structured(['error' => true, 'message' => "Target student '{$targetId}' not found."]);
        }

        // Read-only resolution of existing destination enrollment (NEVER create rows during preview!)
        $targetEnrollment = null;
        if ($targetEnrollmentId !== null) {
            $targetEnrollment = StudentEnrollment::query()
                ->where('school_id', $school->id)
                ->where('id', $targetEnrollmentId)
                ->where('student_id', (string) $target->id)
                ->first();

            if (! $targetEnrollment instanceof StudentEnrollment) {
                return Response::structured([
                    'error' => true,
                    'message' => "Target enrollment #{$targetEnrollmentId} does not belong to target student #{$target->student_id}.",
                ]);
            }
        } else {
            $targetEnrollment = StudentEnrollment::query()
                ->where('school_id', $school->id)
                ->where('student_id', (string) $target->id)
                ->where('school_year', $record->school_year)
                ->where('semester', $record->semester)
                ->first()
                ?? StudentEnrollment::query()
                    ->where('school_id', $school->id)
                    ->where('student_id', (string) $target->id)
                    ->latest('id')
                    ->first();
        }

        $confirm = $this->parseBoolean($request->get('confirm', false));
        if (! $confirm) {
            return Response::structured([
                'success' => true,
                'action' => 'transfer_subject_preview',
                'confirmation_required' => true,
                'will_create_target_enrollment' => ! $targetEnrollment instanceof StudentEnrollment,
                'message' => "Preview only: transfer subject {$record->subject?->code} from student #{$record->student_id} to student {$target->full_name} (#{$target->student_id}). Set confirm=true to commit.",
                'subject' => $record->subject?->code,
                'current_student_id' => $record->student_id,
                'target_student_id' => $target->id,
                'target_enrollment_id' => $targetEnrollment?->id,
            ]);
        }

        $oldStudentId = $record->student_id;
        $oldEnrollment = $record->enrollment;

        DB::transaction(function () use ($record, $target, $targetEnrollment, $oldEnrollment, $oldStudentId, $school, $actor, $request): void {
            if (! $targetEnrollment instanceof StudentEnrollment) {
                $targetEnrollment = StudentEnrollment::query()->create([
                    'student_id' => (string) $target->id,
                    'school_id' => $school->id,
                    'course_id' => $target->course_id,
                    'academic_year' => $target->academic_year ?: 1,
                    'semester' => $record->semester ?: 1,
                    'school_year' => $record->school_year ?: 'Current',
                    'status' => 'enrolled',
                    'workflow_runtime' => StudentEnrollment::WorkflowRuntimePolicyV1,
                ]);
            }

            $classId = $record->class_id;

            $record->student_id = $target->id;
            $record->enrollment_id = $targetEnrollment->id;
            $record->save();

            if ($classId !== null) {
                ClassEnrollment::query()
                    ->where('student_id', $oldStudentId)
                    ->where('class_id', $classId)
                    ->lockForUpdate()->get()->each(fn (ClassEnrollment $item) => $item->update(['student_id' => $target->id]));
            }

            if ($oldEnrollment instanceof StudentEnrollment) {
                $this->billingService->recalculateEnrollmentTuition($oldEnrollment);
            }

            if ($targetEnrollment->id !== $oldEnrollment?->id) {
                $this->billingService->recalculateEnrollmentTuition($targetEnrollment);
            }

            EnrollmentWorkflowEvent::query()->create([
                'student_enrollment_id' => $targetEnrollment->id,
                'actor_id' => $actor->id,
                'event_type' => 'subject_enrollment_transferred',
                'reason' => (string) ($request->get('reason') ?? "Transferred subject enrollment #{$record->id} from student #{$oldStudentId} to #{$target->id}."),
                'result' => [
                    'subject_enrollment_id' => $record->id,
                    'from_student_id' => $oldStudentId,
                    'to_student_id' => $target->id,
                ],
            ]);
        });

        return Response::structured([
            'success' => true,
            'action' => 'transfer_to_student',
            'message' => "Subject enrollment #{$id} transferred successfully to {$target->full_name}.",
            'subject_enrollment' => $this->formatSubjectEnrollment($record->fresh(['subject', 'class'])),
        ]);
    }

    private function handleDelete(Request $request, User $actor): ResponseFactory
    {
        $school = $this->school(forMutation: true);
        $id = (int) $request->get('subject_enrollment_id');
        $record = SubjectEnrollment::query()
            ->where('school_id', $school->id)
            ->with(['subject', 'class', 'enrollment'])
            ->find($id);
        if (! $record instanceof SubjectEnrollment) {
            return Response::structured(['error' => true, 'message' => "Subject enrollment #{$id} not found."]);
        }

        if (! $this->parseBoolean($request->get('confirm', false))) {
            return Response::structured([
                'success' => true,
                'action' => 'delete_preview',
                'confirmation_required' => true,
                'message' => "Preview only: set confirm=true to permanently remove subject enrollment #{$id}.",
                'subject_enrollment' => $this->formatSubjectEnrollment($record),
            ]);
        }

        $enrollment = $record->enrollment;
        $classId = $record->class_id;
        $studentId = $record->student_id;
        $reason = (string) ($request->get('reason') ?? 'Subject enrollment permanently deleted via MCP.');

        DB::transaction(function () use ($record, $enrollment, $classId, $studentId, $actor, $reason): void {
            if ($classId !== null) {
                ClassEnrollment::query()
                    ->where('student_id', $studentId)
                    ->where('class_id', $classId)
                    ->lockForUpdate()->get()->each(fn (ClassEnrollment $item) => $item->delete());
            }

            $recordId = $record->id;
            $record->delete();

            if ($enrollment instanceof StudentEnrollment) {
                $this->billingService->recalculateEnrollmentTuition($enrollment);
            }

            EnrollmentWorkflowEvent::query()->create([
                'student_enrollment_id' => $enrollment?->id ?? 0,
                'actor_id' => $actor->id,
                'event_type' => 'subject_enrollment_deleted',
                'reason' => $reason,
                'result' => ['subject_enrollment_id' => $recordId],
            ]);
        });

        return Response::structured([
            'success' => true,
            'action' => 'delete',
            'message' => "Subject enrollment #{$id} permanently removed.",
        ]);
    }

    /** @return array<string, mixed> */
    private function formatSubjectEnrollment(SubjectEnrollment $record): array
    {
        return [
            'id' => $record->id,
            'student_id' => $record->student_id,
            'enrollment_id' => $record->enrollment_id,
            'subject_code' => $record->subject?->code ?? $record->external_subject_code ?? 'N/A',
            'subject_title' => $record->subject?->title ?? $record->external_subject_title ?? 'N/A',
            'section' => $record->class?->section ?? $record->section,
            'class_id' => $record->class_id,
            'grade' => $record->grade !== null ? (float) $record->grade : null,
            'grade_symbol' => $record->grade_symbol,
            'remarks' => $record->remarks,
            'is_modular' => (bool) $record->is_modular,
            'is_credited' => (bool) $record->is_credited,
            'exclude_from_tuition' => (bool) $record->exclude_from_tuition,
            'lecture_fee' => (float) $record->lecture_fee,
            'laboratory_fee' => (float) $record->laboratory_fee,
        ];
    }
}
