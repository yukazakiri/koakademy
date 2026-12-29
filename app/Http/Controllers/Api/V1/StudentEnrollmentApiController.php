<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\EnrollmentClassWaitlist;
use App\Models\EnrollmentLoadChange;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\EnrollmentLoadChangeService;
use App\Services\EnrollmentPeriodService;
use App\Services\GeneralSettingsService;
use App\Services\StudentContinuingEnrollmentService;
use App\Services\StudentHoldService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

final class StudentEnrollmentApiController extends Controller
{
    public function options(
        Request $request,
        StudentContinuingEnrollmentService $service,
    ): JsonResponse {
        $student = $this->resolveAuthenticatedStudent($request);
        if (! $student instanceof Student) {
            return response()->json([
                'error' => true,
                'message' => 'Student record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        return response()->json([
            'data' => $service->options($student),
        ]);
    }

    public function submit(
        Request $request,
        StudentContinuingEnrollmentService $service,
    ): JsonResponse {
        /** @var User|null $user */
        $user = $request->user();
        $student = $this->resolveAuthenticatedStudent($request);
        if (! $student instanceof Student || ! $user instanceof User) {
            return response()->json([
                'error' => true,
                'message' => 'Student record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $validated = $request->validate([
            'subject_ids' => ['required', 'array', 'min:1', 'max:20'],
            'subject_ids.*' => ['required', 'integer', 'distinct'],
            'academic_year' => ['nullable', 'integer', 'in:1,2,3,4,5,6,11,12'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $result = $service->submit(
                student: $student,
                actor: $user,
                subjectIds: array_values(array_map(static fn (mixed $id): int => (int) $id, (array) $validated['subject_ids'])),
                academicYear: isset($validated['academic_year']) ? (int) $validated['academic_year'] : null,
                remarks: isset($validated['remarks']) ? (string) $validated['remarks'] : null,
            );

            return response()->json([
                'message' => 'Enrollment request submitted for advising.',
                'data' => $result,
            ], 201);
        } catch (DomainException $exception) {
            return response()->json([
                'error' => true,
                'code' => 'ENROLLMENT_REJECTED',
                'message' => $exception->getMessage(),
            ], 422);
        }
    }

    /**
     * GET /api/v1/student/enrollments/load-changes
     *
     * Student self-service Add / Drop / Swap workspace + live waitlist queue tracker.
     */
    public function loadChangesIndex(
        Request $request,
        GeneralSettingsService $settings,
        EnrollmentPeriodService $periodService,
        EnrollmentLoadChangeService $loadChangeService,
        StudentHoldService $holdService,
    ): JsonResponse {
        $student = $this->resolveAuthenticatedStudent($request);
        if (! $student instanceof Student) {
            return response()->json(['error' => true, 'message' => 'Student record not found.'], 404);
        }

        $enrollment = $this->resolveActiveEnrollment($student, $settings);
        if (! $enrollment instanceof StudentEnrollment) {
            return response()->json([
                'data' => [
                    'enrollment_id' => null,
                    'add_drop_open' => false,
                    'blocking_holds_count' => 0,
                    'enrolled_subjects' => [],
                    'available_subjects' => [],
                    'load_changes' => [],
                    'waitlists' => $this->serializeStudentWaitlists($student),
                ],
            ]);
        }

        $enrollment->loadMissing(['course', 'subjectsEnrolled.subject', 'subjectsEnrolled.class', 'studentTuition']);

        $history = EnrollmentLoadChange::query()
            ->with(['requestedBy:id,name', 'approvedBy:id,name', 'rejectedBy:id,name', 'addedClass:id,section,subject_code'])
            ->where('student_enrollment_id', $enrollment->id)
            ->orderByDesc('created_at')
            ->get()
            ->map(static fn (EnrollmentLoadChange $item): array => $loadChangeService->serialize($item))
            ->values()
            ->all();

        $enrolledSubjectIds = $enrollment->subjectsEnrolled->pluck('subject_id')->filter()->all();
        $availableSubjects = $enrollment->course_id
            ? Subject::query()
                ->where('course_id', $enrollment->course_id)
                ->when($enrolledSubjectIds !== [], static fn ($q) => $q->whereNotIn('id', $enrolledSubjectIds))
                ->orderBy('academic_year')
                ->orderBy('semester')
                ->orderBy('code')
                ->limit(100)
                ->get(['id', 'code', 'title', 'lecture', 'laboratory'])
                ->map(static fn (Subject $s): array => [
                    'id' => (string) $s->id,
                    'code' => (string) $s->code,
                    'title' => (string) $s->title,
                    'units' => (float) ((int) ($s->lecture ?? 0) + (int) ($s->laboratory ?? 0)),
                ])
                ->values()
                ->all()
            : [];

        $period = $periodService->describe($enrollment->school_year, $enrollment->semester);
        $blockingHolds = $holdService->blockingAddDropHoldsForStudent((int) $student->id)->count();

        return response()->json([
            'data' => [
                'enrollment_id' => (int) $enrollment->id,
                'school_year' => (string) $enrollment->school_year,
                'semester' => (int) $enrollment->semester,
                'add_drop_open' => (bool) ($period['add_drop_open'] ?? true),
                'add_drop_deadline_at' => $period['add_drop_deadline_at'] ?? null,
                'blocking_holds_count' => $blockingHolds,
                'enrolled_subjects' => $enrollment->subjectsEnrolled->map(static fn (SubjectEnrollment $se): array => [
                    'id' => (string) $se->id,
                    'subject_id' => (string) ($se->subject_id ?? ''),
                    'code' => (string) ($se->subject?->code ?? $se->external_subject_code ?? 'Subject'),
                    'title' => (string) ($se->subject?->title ?? $se->external_subject_title ?? 'Untitled'),
                    'section' => (string) ($se->class?->section ?? $se->section ?? ''),
                    'units' => (float) ((int) ($se->enrolled_lecture_units ?? $se->subject?->lecture ?? 0) + (int) ($se->enrolled_laboratory_units ?? $se->subject?->laboratory ?? 0)),
                ])->values()->all(),
                'available_subjects' => $availableSubjects,
                'load_changes' => $history,
                'waitlists' => $this->serializeStudentWaitlists($student),
            ],
        ]);
    }

    /**
     * POST /api/v1/student/enrollments/load-changes/preview
     */
    public function loadChangesPreview(
        Request $request,
        GeneralSettingsService $settings,
        EnrollmentLoadChangeService $loadChangeService,
    ): JsonResponse {
        $student = $this->resolveAuthenticatedStudent($request);
        if (! $student instanceof Student) {
            return response()->json(['error' => true, 'message' => 'Student record not found.'], 404);
        }

        $enrollment = $this->resolveActiveEnrollment($student, $settings);
        if (! $enrollment instanceof StudentEnrollment) {
            return response()->json(['error' => true, 'message' => 'No active enrollment found for the current term.'], 404);
        }

        $validated = $request->validate([
            'change_type' => ['required', 'string', Rule::in([EnrollmentLoadChange::TypeAdd, EnrollmentLoadChange::TypeDrop, EnrollmentLoadChange::TypeSwap])],
            'added_subject_id' => ['nullable', 'integer'],
            'dropped_subject_enrollment_id' => ['nullable', 'integer'],
        ]);

        try {
            return response()->json([
                'data' => $loadChangeService->preview($enrollment, $validated),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * POST /api/v1/student/enrollments/load-changes
     */
    public function loadChangesStore(
        Request $request,
        GeneralSettingsService $settings,
        EnrollmentPeriodService $periodService,
        EnrollmentLoadChangeService $loadChangeService,
        StudentHoldService $holdService,
    ): JsonResponse {
        /** @var User|null $user */
        $user = $request->user();
        $student = $this->resolveAuthenticatedStudent($request);
        if (! $student instanceof Student || ! $user instanceof User) {
            return response()->json(['error' => true, 'message' => 'Student record not found.'], 404);
        }

        $enrollment = $this->resolveActiveEnrollment($student, $settings);
        if (! $enrollment instanceof StudentEnrollment) {
            return response()->json(['error' => true, 'message' => 'No active enrollment found for the current term.'], 404);
        }

        $period = $periodService->describe($enrollment->school_year, $enrollment->semester);
        if ((bool) ($period['enforce_windows'] ?? false) && ! (bool) ($period['add_drop_open'] ?? true)) {
            return response()->json(['error' => true, 'message' => 'The Add/Drop period for this term is currently closed.'], 422);
        }

        if ($holdService->blockingAddDropHoldsForStudent((int) $student->id)->isNotEmpty()) {
            return response()->json(['error' => true, 'message' => 'You have an active administrative hold preventing load changes.'], 422);
        }

        $validated = $request->validate([
            'change_type' => ['required', 'string', Rule::in([EnrollmentLoadChange::TypeAdd, EnrollmentLoadChange::TypeDrop, EnrollmentLoadChange::TypeSwap])],
            'added_subject_id' => ['nullable', 'integer'],
            'dropped_subject_enrollment_id' => ['nullable', 'integer'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        // Students always submit for registrar approval (never auto-apply)
        $payload = array_merge($validated, ['auto_apply' => false]);

        try {
            $change = $loadChangeService->submit($enrollment, $payload, $user);

            return response()->json([
                'message' => 'Change-of-Load request submitted for registrar review.',
                'data' => $loadChangeService->serialize($change),
            ], 201);
        } catch (RuntimeException $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * GET /api/v1/student/enrollments/waitlists
     */
    public function waitlists(Request $request): JsonResponse
    {
        $student = $this->resolveAuthenticatedStudent($request);
        if (! $student instanceof Student) {
            return response()->json(['error' => true, 'message' => 'Student record not found.'], 404);
        }

        return response()->json([
            'data' => $this->serializeStudentWaitlists($student),
        ]);
    }

    private function resolveActiveEnrollment(Student $student, GeneralSettingsService $settings): ?StudentEnrollment
    {
        $variants = $settings->getCurrentSchoolYearVariants();
        $semester = $settings->getCurrentSemester();

        $current = StudentEnrollment::query()
            ->where('student_id', $student->id)
            ->whereIn('school_year', $variants)
            ->where('semester', $semester)
            ->latest('id')
            ->first();

        return $current ?? StudentEnrollment::query()
            ->where('student_id', $student->id)
            ->latest('id')
            ->first();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serializeStudentWaitlists(Student $student): array
    {
        $entries = EnrollmentClassWaitlist::query()
            ->where('student_id', $student->id)
            ->with([
                'preferredClass:id,subject_code,section,maximum_slots',
                'promotedClass:id,subject_code,section,maximum_slots',
                'subject:id,code,title',
            ])
            ->orderByDesc('created_at')
            ->limit(25)
            ->get();

        return $entries->map(static function (EnrollmentClassWaitlist $wl): array {
            $queuePosition = $wl->status === EnrollmentClassWaitlist::StatusWaiting
                ? EnrollmentClassWaitlist::query()
                    ->where('subject_id', $wl->subject_id)
                    ->where('school_year', $wl->school_year)
                    ->where('semester', $wl->semester)
                    ->where('status', EnrollmentClassWaitlist::StatusWaiting)
                    ->when(
                        $wl->preferred_class_id !== null,
                        static fn ($q) => $q->where('preferred_class_id', $wl->preferred_class_id),
                    )
                    ->where(static function ($q) use ($wl): void {
                        $q->where('position', '<', $wl->position)
                            ->orWhere(static fn ($tie) => $tie->where('position', $wl->position)->where('id', '<=', $wl->id));
                    })
                    ->count()
                : null;

            $classModel = $wl->promotedClass ?? $wl->preferredClass;

            return [
                'id' => (int) $wl->id,
                'class_id' => $classModel !== null ? (int) $classModel->id : ($wl->preferred_class_id !== null ? (int) $wl->preferred_class_id : null),
                'subject_id' => (int) $wl->subject_id,
                'subject_code' => (string) ($wl->subject?->code ?? $classModel?->subject_code ?? 'Subject'),
                'subject_title' => (string) ($wl->subject?->title ?? ''),
                'section' => (string) ($classModel?->section ?? ''),
                'status' => (string) ($wl->status ?? EnrollmentClassWaitlist::StatusWaiting),
                'position' => $queuePosition !== null && $queuePosition > 0 ? $queuePosition : (int) ($wl->position ?? 1),
                'created_at' => $wl->created_at?->toIso8601String(),
            ];
        })->values()->all();
    }

    private function resolveAuthenticatedStudent(Request $request): ?Student
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403);

        return Student::withoutSchoolScope()
            ->with([
                'Course' => static fn ($query) => $query->withoutSchoolScope(),
                'shsStrand',
            ])
            ->where(function ($query) use ($user): void {
                $query->where('user_id', $user->id)
                    ->orWhere(function ($unclaimed) use ($user): void {
                        $unclaimed->whereNull('user_id')
                            ->when($user->school_id !== null, static fn ($q) => $q->where('school_id', $user->school_id))
                            ->whereRaw('LOWER(email) = ?', [mb_strtolower(mb_trim((string) $user->email))]);
                    });
            })
            ->orderByRaw('CASE WHEN user_id = ? THEN 0 ELSE 1 END', [$user->id])
            ->first();
    }
}
