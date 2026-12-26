<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enrollment\EnrollmentFeeCalculator;
use App\Enrollment\EnrollmentFeePolicy;
use App\Enums\StudentStatus;
use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Classes;
use App\Models\EnrollmentWorkflowEvent;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\ClassEnrollmentService;
use App\Services\EnrollmentBillingService;
use App\Services\GeneralSettingsService;
use BackedEnum;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Enroll a student in an academic subject (or batch of up to 25 subjects) under an enrollment record, optionally assigning scheduled class sections. Requires MCP write access, Update:StudentEnrollment permission, and an idempotency key.')]
#[IsIdempotent]
final class EnrollStudentSubjectTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(private ?ClassEnrollmentService $classEnrollments = null)
    {
        $this->classEnrollments ??= app(ClassEnrollmentService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin('Update:StudentEnrollment');
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireAdminWrite($request);
        $this->requirePermission($user, 'Update:StudentEnrollment', 'You are not permitted to enroll students in subjects.');

        $validated = $request->validate([
            'enrollment_id' => ['nullable', 'integer', 'min:1'],
            'student_id' => ['nullable'],
            'subject_id' => ['nullable', 'integer', 'min:1'],
            'subject_code' => ['nullable', 'string', 'max:50'],
            'class_id' => ['nullable', 'integer', 'min:1'],
            'section' => ['nullable', 'string', 'max:50'],
            'is_modular' => ['nullable', 'boolean'],
            'create_enrollment_if_missing' => ['nullable', 'boolean'],
            'confirm' => ['nullable', 'boolean'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
            'subjects' => ['nullable', 'array', 'max:25'],
            'subjects.*.subject_id' => ['nullable', 'integer', 'min:1'],
            'subjects.*.subject_code' => ['nullable', 'string', 'max:50'],
            'subjects.*.class_id' => ['nullable', 'integer', 'min:1'],
            'subjects.*.section' => ['nullable', 'string', 'max:50'],
            'subjects.*.is_modular' => ['nullable', 'boolean'],
        ], [
            'idempotency_key.required' => 'An idempotency key is required so subject enrollments can be safely retried.',
        ]);

        $school = $this->school(forMutation: true);
        $idempotencyKey = (string) $validated['idempotency_key'];

        $enrollment = null;
        $student = null;
        if (filled($validated['enrollment_id'] ?? null)) {
            $enrollment = StudentEnrollment::query()->find($validated['enrollment_id']);
            if ($enrollment instanceof StudentEnrollment) {
                $student = $enrollment->student;
            }
        } elseif (filled($validated['student_id'] ?? null)) {
            $student = $this->resolveSchoolStudent((string) $validated['student_id'], school: $school);
            if ($student instanceof Student) {
                $enrollment = $student->studentEnrollments()->where('school_id', $school->id)->latest('id')->first();
            }
        }

        if ($enrollment instanceof StudentEnrollment && ! $enrollment->belongsToCurrentSchool()) {
            throw new AuthorizationException('The enrollment record does not belong to the selected school.');
        }

        // Validate single subject before creating any enrollment
        $singleSubject = null;
        if (empty($validated['subjects'])) {
            $singleSubject = $this->resolveSubject(
                isset($validated['subject_id']) ? (int) $validated['subject_id'] : null,
                $validated['subject_code'] ?? null,
                $enrollment?->course_id ?? $student?->course_id,
            );

            $courseIdForCheck = $enrollment?->course_id ?? $student?->course_id;
            if ($singleSubject instanceof Subject && $courseIdForCheck !== null && (int) $singleSubject->course_id !== (int) $courseIdForCheck) {
                throw new AuthorizationException("Subject [{$singleSubject->code}] does not belong to the enrollment program.");
            }
        }

        if (! $enrollment instanceof StudentEnrollment && $student instanceof Student) {
            $allowAutoCreate = (bool) ($validated['create_enrollment_if_missing'] ?? false)
                || (bool) ($validated['confirm'] ?? false);

            if (! $allowAutoCreate) {
                throw ValidationException::withMessages([
                    'enrollment_id' => 'No active enrollment exists for this student. Pass create_enrollment_if_missing=true (with Create:StudentEnrollment permission) or create an enrollment first.',
                ]);
            }

            $this->requirePermission($user, 'Create:StudentEnrollment', 'You are not permitted to auto-create student enrollment records.');

            $settings = app(GeneralSettingsService::class);
            $currentSy = (string) ($settings->getCurrentSchoolYearString() ?: date('Y').' - '.(date('Y') + 1));
            $currentSem = (int) ($settings->getCurrentSemester() ?: 1);

            $enrollment = DB::transaction(function () use ($student, $school, $currentSem, $currentSy, $user): StudentEnrollment {
                $newEnrollment = StudentEnrollment::query()->create([
                    'student_id' => (string) $student->id,
                    'school_id' => $school->id,
                    'course_id' => $student->course_id,
                    'academic_year' => $student->academic_year ?: 1,
                    'semester' => $currentSem,
                    'school_year' => $currentSy,
                    'status' => 'enrolled',
                    'workflow_runtime' => StudentEnrollment::WorkflowRuntimePolicyV1,
                ]);

                if ($student->status === StudentStatus::Applicant || $student->status === 'applicant' || $student->status === null) {
                    $student->update(['status' => StudentStatus::Enrolled]);
                }

                EnrollmentWorkflowEvent::query()->create([
                    'student_enrollment_id' => $newEnrollment->id,
                    'actor_id' => $user->id,
                    'event_type' => 'enrollment_auto_created',
                    'reason' => 'Auto-created via EnrollStudentSubjectTool with explicit confirmation.',
                    'status' => 'enrolled',
                ]);

                return $newEnrollment;
            });
        }

        if (! $enrollment instanceof StudentEnrollment) {
            throw ValidationException::withMessages([
                'enrollment_id' => 'Could not find an enrollment record for the specified student. Create an enrollment first.',
            ]);
        }

        // Batch mode: run every subject through the exact same validated transactional pipeline
        if (! empty($validated['subjects'])) {
            $enrolledItems = [];
            $totalUnits = 0;

            foreach ($validated['subjects'] as $index => $subInput) {
                $subject = $this->resolveSubject(
                    isset($subInput['subject_id']) ? (int) $subInput['subject_id'] : null,
                    $subInput['subject_code'] ?? null,
                    $enrollment->course_id,
                );

                if (! $subject instanceof Subject) {
                    throw ValidationException::withMessages([
                        "subjects.{$index}" => 'Subject could not be resolved. Provide a valid subject_id or subject_code.',
                    ]);
                }

                [$record, $replayed] = $this->enrollSingleSubject(
                    enrollment: $enrollment,
                    subject: $subject,
                    classId: isset($subInput['class_id']) ? (int) $subInput['class_id'] : null,
                    classSection: $subInput['section'] ?? null,
                    isModular: (bool) ($subInput['is_modular'] ?? $validated['is_modular'] ?? false),
                    idempotencyKey: "{$idempotencyKey}:item:{$index}",
                    actor: $user,
                );

                $enrolledItems[] = [
                    'id' => $record->id,
                    'subject_id' => $subject->id,
                    'code' => $subject->code,
                    'title' => $subject->title,
                    'units' => $subject->units,
                    'class_id' => $record->class_id,
                    'section' => $record->section,
                    'replayed' => $replayed,
                ];
                $totalUnits += (int) ($subject->units ?? 0);
            }

            return Response::structured([
                'success' => true,
                'action' => 'batch_enroll',
                'enrollment_id' => $enrollment->id,
                'student_id' => $enrollment->student_id,
                'idempotency_key' => $idempotencyKey,
                'total_enrolled' => count($enrolledItems),
                'total_units' => $totalUnits,
                'subjects' => $enrolledItems,
            ]);
        }

        if (! $singleSubject instanceof Subject) {
            $studentName = $student instanceof Student
                ? "{$student->first_name} {$student->last_name}"
                : "Student ID {$enrollment->student_id}";

            return Response::structured([
                'success' => true,
                'action' => 'create_enrollment',
                'message' => "Successfully established official enrollment record for {$studentName} in School Year {$enrollment->school_year} (Semester {$enrollment->semester}).",
                'enrollment' => [
                    'id' => $enrollment->id,
                    'student_id' => $enrollment->student_id,
                    'course_id' => $enrollment->course_id,
                    'school_year' => $enrollment->school_year,
                    'semester' => $enrollment->semester,
                    'status' => $enrollment->status,
                ],
            ]);
        }

        [$subjectEnrollment, $replayed] = $this->enrollSingleSubject(
            enrollment: $enrollment,
            subject: $singleSubject,
            classId: isset($validated['class_id']) ? (int) $validated['class_id'] : null,
            classSection: $validated['section'] ?? null,
            isModular: (bool) ($validated['is_modular'] ?? false),
            idempotencyKey: $idempotencyKey,
            actor: $user,
        );

        return $this->buildResponse($subjectEnrollment, $idempotencyKey, $replayed);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'enrollment_id' => $schema->integer()->min(1)->description('Internal ID of the student enrollment (optional if student_id is provided).'),
            'student_id' => $schema->string()->description('Student ID or student number to resolve their active enrollment record.'),
            'subject_id' => $schema->integer()->min(1)->description('Subject ID to enroll in (optional if subject_code is provided).'),
            'subject_code' => $schema->string()->description('Subject code to enroll in (e.g. CS101, GE 1).'),
            'class_id' => $schema->integer()->min(1)->description('Optional scheduled class section ID.'),
            'section' => $schema->string()->max(50)->description('Optional section name override.'),
            'is_modular' => $schema->boolean()->description('Whether the subject is modular.'),
            'create_enrollment_if_missing' => $schema->boolean()->description('Must be true to explicitly auto-create a StudentEnrollment if none exists.'),
            'subjects' => $schema->array()->description('List of up to 25 subjects for batch enrollment.')->items(
                $schema->object(fn ($s) => [
                    'subject_id' => $s->integer()->description('Subject ID.'),
                    'subject_code' => $s->string()->description('Subject code.'),
                    'class_id' => $s->integer()->description('Class ID.'),
                    'section' => $s->string()->description('Section.'),
                    'is_modular' => $s->boolean()->description('Modular flag.'),
                ])
            ),
            'idempotency_key' => $schema->string()->min(1)->max(96)->required()->description('Unique idempotency key for safe retries.'),
        ];
    }

    private function resolveSubject(?int $subjectId, ?string $subjectCode, ?int $courseId): ?Subject
    {
        if ($subjectId !== null) {
            $subject = Subject::query()->find($subjectId);
            if (! $subject instanceof Subject) {
                throw ValidationException::withMessages([
                    'subject_id' => "Subject with ID [{$subjectId}] not found.",
                ]);
            }

            return $subject;
        }

        if (filled($subjectCode)) {
            $codeClean = mb_strtoupper(mb_trim((string) $subjectCode));
            $subject = Subject::query()->where('code', $codeClean)
                ->when($courseId, fn ($q) => $q->where('course_id', $courseId))
                ->first() ?? Subject::query()->where('code', $codeClean)->first();

            if (! $subject instanceof Subject) {
                throw ValidationException::withMessages([
                    'subject_code' => "Subject with code [{$subjectCode}] not found.",
                ]);
            }

            return $subject;
        }

        return null;
    }

    /**
     * Transactional single-subject enrollment pipeline used by both single and batch modes.
     *
     * @return array{0: SubjectEnrollment, 1: bool}
     */
    private function enrollSingleSubject(
        StudentEnrollment $enrollment,
        Subject $subject,
        ?int $classId,
        ?string $classSection,
        bool $isModular,
        string $idempotencyKey,
        User $actor,
    ): array {
        if ($enrollment->course_id !== null && (int) $subject->course_id !== (int) $enrollment->course_id) {
            throw new AuthorizationException("Subject [{$subject->code}] does not belong to the enrollment program.");
        }

        $school = $this->school(forMutation: true);
        $scopedKey = hash('sha256', "mcp:enroll-subject:{$school->id}:{$enrollment->id}:{$subject->id}:{$idempotencyKey}");

        $existingEvent = EnrollmentWorkflowEvent::query()->where('idempotency_key', $scopedKey)->first();
        if ($existingEvent instanceof EnrollmentWorkflowEvent) {
            $existingRecord = SubjectEnrollment::query()
                ->where('school_id', $school->id)
                ->find($existingEvent->result['subject_enrollment_id'] ?? null);
            if ($existingRecord instanceof SubjectEnrollment) {
                return [$existingRecord, true];
            }
        }

        $existing = SubjectEnrollment::query()
            ->where('enrollment_id', $enrollment->id)
            ->where('subject_id', $subject->id)
            ->first();

        if ($existing instanceof SubjectEnrollment) {
            return [$existing, true];
        }

        $created = DB::transaction(function () use ($enrollment, $subject, $classId, $classSection, $isModular, $scopedKey, $actor, $school): SubjectEnrollment {
            $resolvedSection = $classSection;

            if ($classId !== null) {
                $class = Classes::query()->lockForUpdate()->findOrFail($classId);

                if (! $class->belongsToCurrentSchool()) {
                    throw new AuthorizationException('The specified class does not belong to the selected school.');
                }

                $classMatchesPeriod = Classes::query()->whereKey($class->id)
                    ->forAcademicPeriod((string) $enrollment->school_year, (int) $enrollment->semester)
                    ->exists();

                if (! $classMatchesPeriod) {
                    throw ValidationException::withMessages([
                        'class_id' => "Class section [{$class->section}] is not scheduled for school year [{$enrollment->school_year}], semester [{$enrollment->semester}].",
                    ]);
                }

                $classCode = mb_trim((string) $class->subject_code);
                $subjectCode = mb_trim((string) $subject->code);
                $subjectMatches = (int) $class->subject_id === (int) $subject->id
                    || ($classCode !== '' && $subjectCode !== '' && $classCode === $subjectCode)
                    || in_array((int) $subject->id, array_map(intval(...), $class->subject_ids ?? []), true);

                if (! $subjectMatches) {
                    throw ValidationException::withMessages([
                        'class_id' => "Class section [{$class->section}] ({$class->subject_code}) does not match subject [{$subject->code}].",
                    ]);
                }

                $alreadyEnrolledInClass = $this->classEnrollments->hasActiveSeat(
                    (int) $class->id,
                    (int) $enrollment->student_id,
                    lockForUpdate: true,
                );
                $enrolledCount = $this->classEnrollments->activeSeatCount(
                    (int) $class->id,
                    excludeStudentId: (int) $enrollment->student_id,
                    lockForUpdate: true,
                );

                if (! $alreadyEnrolledInClass && $class->hasSeatLimit() && $enrolledCount >= (int) $class->maximum_slots) {
                    throw ValidationException::withMessages([
                        'class_id' => "Class section [{$class->section}] has no available seats ({$enrolledCount}/{$class->maximum_slots}).",
                    ]);
                }

                $resolvedSection ??= $class->section;
            }

            $fees = (new EnrollmentFeeCalculator)->subject(
                $subject->toArray(),
                (new EnrollmentFeePolicy)->forEnrollment($enrollment),
                $isModular,
            );

            $record = SubjectEnrollment::query()->create([
                'lecture_fee' => $fees['lecture_fee'],
                'laboratory_fee' => $fees['laboratory_fee'],
                'student_id' => $enrollment->student_id,
                'subject_id' => $subject->id,
                'enrollment_id' => $enrollment->id,
                'class_id' => $classId,
                'section' => $resolvedSection,
                'academic_year' => $enrollment->academic_year ?? $subject->academic_year ?? 1,
                'school_year' => $enrollment->school_year,
                'semester' => $enrollment->semester,
                'classification' => $subject->classification instanceof BackedEnum ? $subject->classification->value : 'internal',
                'is_modular' => $isModular,
                'enrolled_lecture_units' => $subject->lecture ?? 0,
                'enrolled_laboratory_units' => $subject->laboratory ?? 0,
                'school_id' => $school->id,
            ]);

            if ($classId !== null && $enrollment->student_id) {
                $this->classEnrollments->enrollOnce((int) $enrollment->student_id, $classId, [
                    'status' => true,
                    'school_id' => $school->id,
                ]);
            }

            if ($enrollment->studentTuition()->exists()) {
                app(EnrollmentBillingService::class)->recalculateEnrollmentTuition($enrollment);
            }

            EnrollmentWorkflowEvent::query()->create([
                'student_enrollment_id' => $enrollment->id,
                'actor_id' => $actor->id,
                'event_type' => 'subject_enrolled',
                'idempotency_key' => $scopedKey,
                'result' => [
                    'subject_enrollment_id' => $record->id,
                    'subject_code' => $subject->code,
                    'class_id' => $classId,
                ],
            ]);

            return $record;
        }, 3);

        return [$created, false];
    }

    private function buildResponse(SubjectEnrollment $se, string $idempotencyKey, bool $replayed): ResponseFactory
    {
        $se->loadMissing('subject');

        return Response::structured([
            'id' => $se->id,
            'enrollment_id' => $se->enrollment_id,
            'student_id' => $se->student_id,
            'subject' => [
                'id' => $se->subject_id,
                'code' => $se->subject?->code ?? $se->external_subject_code,
                'title' => $se->subject?->title ?? $se->external_subject_title,
                'units' => $se->subject?->units ?? 0,
            ],
            'class_id' => $se->class_id,
            'section' => $se->section,
            'is_modular' => (bool) $se->is_modular,
            'lecture_fee' => (float) $se->lecture_fee,
            'laboratory_fee' => (float) $se->laboratory_fee,
            'idempotency_key' => $idempotencyKey,
            'replayed' => $replayed,
        ]);
    }
}
