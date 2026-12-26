<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Classes;
use App\Models\EnrollmentClassWaitlist;
use App\Models\EnrollmentLoadChange;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\BatchCohortEnrollmentService;
use App\Services\EnrollmentLoadChangeService;
use App\Services\EnrollmentPeriodService;
use App\Services\EnrollmentTransferService;
use App\Services\EnrollmentWaitlistService;
use App\Services\StudentHoldService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class AdminEnrollmentOperationsApiController extends Controller
{
    public function __construct(
        private readonly EnrollmentPeriodService $periodService,
        private readonly EnrollmentLoadChangeService $loadChangeService,
        private readonly EnrollmentTransferService $transferService,
        private readonly EnrollmentWaitlistService $waitlistService,
        private readonly BatchCohortEnrollmentService $batchService,
        private readonly StudentHoldService $holdService,
    ) {}

    // --- 1. Enrollment Period Window ---

    public function showPeriod(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        return response()->json([
            'data' => $this->periodService->describe(),
        ]);
    }

    public function updatePeriod(Request $request): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Registrar or administrative permissions are required to update enrollment windows.');
        }

        $validated = $request->validate([
            'regular_starts_at' => ['nullable', 'date'],
            'regular_ends_at' => ['nullable', 'date', 'after_or_equal:regular_starts_at'],
            'late_starts_at' => ['nullable', 'date', 'after_or_equal:regular_starts_at'],
            'late_ends_at' => ['nullable', 'date', 'after_or_equal:late_starts_at'],
            'add_drop_deadline_at' => ['nullable', 'date'],
            'late_fee_amount' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'late_fee_label' => ['nullable', 'string', 'max:120'],
            'auto_apply_late_fee' => ['sometimes', 'boolean'],
            'enforce_windows' => ['sometimes', 'boolean'],
            'is_manually_closed' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->periodService->upsertForTerm($validated, $admin);

        return response()->json([
            'message' => 'Enrollment period window saved.',
            'data' => $this->periodService->describe(),
        ]);
    }

    // --- 2. Change of Load (Add / Drop / Swap) ---

    public function loadChangesIndex(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $enrollment->loadMissing(['course', 'subjectsEnrolled.subject', 'subjectsEnrolled.class', 'studentTuition']);

        $history = EnrollmentLoadChange::query()
            ->with(['requestedBy:id,name', 'approvedBy:id,name', 'rejectedBy:id,name', 'addedClass:id,section,subject_code'])
            ->where('student_enrollment_id', $enrollment->id)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (EnrollmentLoadChange $item): array => $this->loadChangeService->serialize($item))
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
                ->limit(120)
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

        $period = $this->periodService->describe($enrollment->school_year, $enrollment->semester);
        $blockingHolds = $enrollment->student_id
            ? $this->holdService->blockingAddDropHoldsForStudent((int) $enrollment->student_id)->count()
            : 0;

        return response()->json([
            'data' => [
                'course_id' => $enrollment->course_id ? (string) $enrollment->course_id : '',
                'load_changes' => $history,
                'enrolled_subjects' => $enrollment->subjectsEnrolled->map(static fn (SubjectEnrollment $se): array => [
                    'id' => (string) $se->id,
                    'subject_id' => (string) ($se->subject_id ?? ''),
                    'code' => (string) ($se->subject?->code ?? $se->external_subject_code ?? 'Subject'),
                    'title' => (string) ($se->subject?->title ?? $se->external_subject_title ?? 'Untitled'),
                    'section' => (string) ($se->class?->section ?? $se->section ?? ''),
                    'units' => (float) ((int) ($se->enrolled_lecture_units ?? $se->subject?->lecture ?? 0) + (int) ($se->enrolled_laboratory_units ?? $se->subject?->laboratory ?? 0)),
                ])->values()->all(),
                'available_subjects' => $availableSubjects,
                'add_drop_open' => (bool) ($period['add_drop_open'] ?? true),
                'enforce_windows' => (bool) ($period['enforce_windows'] ?? false),
                'blocking_holds_count' => $blockingHolds,
            ],
        ]);
    }

    public function loadChangesPreview(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $validated = $this->validateLoadChangePayload($request);

        try {
            return response()->json([
                'data' => $this->loadChangeService->preview($enrollment, $validated),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        }
    }

    public function loadChangesStore(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $validated = $this->validateLoadChangePayload($request);
        if (blank($validated['reason'] ?? null)) {
            return response()->json(['error' => true, 'message' => 'A reason is required for a Change-of-Load request.'], 422);
        }

        try {
            $change = $this->loadChangeService->submit($enrollment, $validated, $admin);

            return response()->json([
                'message' => $change->status === EnrollmentLoadChange::StatusApproved
                    ? sprintf('Change-of-Load %s approved and applied.', $change->reference_number)
                    : sprintf('Change-of-Load %s queued for approval.', $change->reference_number),
                'data' => $this->loadChangeService->serialize($change),
            ], 201);
        } catch (RuntimeException $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        }
    }

    public function loadChangesApprove(Request $request, StudentEnrollment $enrollment, EnrollmentLoadChange $loadChange): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        if ((int) $loadChange->student_enrollment_id !== (int) $enrollment->id) {
            return response()->json(['error' => true, 'message' => 'Load change does not belong to this enrollment.'], 404);
        }

        try {
            $updated = $this->loadChangeService->approve(
                $loadChange,
                $admin,
                $request->boolean('force_overload', false),
                $request->boolean('confirm_grade_loss', false),
            );

            return response()->json([
                'message' => sprintf('Change-of-Load %s approved and tuition updated.', $updated->reference_number),
                'data' => $this->loadChangeService->serialize($updated),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        }
    }

    public function loadChangesReject(Request $request, StudentEnrollment $enrollment, EnrollmentLoadChange $loadChange): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        if ((int) $loadChange->student_enrollment_id !== (int) $enrollment->id) {
            return response()->json(['error' => true, 'message' => 'Load change does not belong to this enrollment.'], 404);
        }

        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        try {
            $updated = $this->loadChangeService->reject($loadChange, $admin, (string) $validated['rejection_reason']);

            return response()->json([
                'message' => sprintf('Change-of-Load %s rejected.', $updated->reference_number),
                'data' => $this->loadChangeService->serialize($updated),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        }
    }

    // --- 3. Section Transfer & Program Shift ---

    public function transfersIndex(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        return response()->json([
            'data' => $this->transferService->options($enrollment),
        ]);
    }

    public function transfersPreview(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $validated = $request->validate([
            'transfer_type' => ['required', 'string', Rule::in(['section_transfer', 'program_shift'])],
            'target_section' => ['required_if:transfer_type,section_transfer', 'nullable', 'string', 'max:80'],
            'target_course_id' => ['required_if:transfer_type,program_shift', 'nullable', 'integer', 'exists:courses,id'],
            'target_year_level' => ['nullable', 'integer', 'min:1', 'max:12'],
            'reconcile_curriculum' => ['sometimes', 'boolean'],
            'fee_schedule_version_id' => ['nullable', 'integer', 'exists:fee_schedule_versions,id'],
            'approved_miscellaneous_fee' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'approved_overall_total' => ['nullable', 'numeric', 'min:0', 'max:9999999.99'],
            'force_overload' => ['sometimes', 'boolean'],
        ]);

        try {
            $preview = $validated['transfer_type'] === 'section_transfer'
                ? $this->transferService->previewSectionTransfer(
                    $enrollment,
                    (string) $validated['target_section'],
                    (bool) ($validated['force_overload'] ?? false),
                )
                : $this->transferService->previewProgramShift(
                    enrollment: $enrollment,
                    targetCourseId: (int) $validated['target_course_id'],
                    targetYearLevel: isset($validated['target_year_level']) ? (int) $validated['target_year_level'] : null,
                    reconcileCurriculum: (bool) ($validated['reconcile_curriculum'] ?? true),
                    feeScheduleVersionId: isset($validated['fee_schedule_version_id']) ? (int) $validated['fee_schedule_version_id'] : null,
                    approvedMiscellaneousFee: array_key_exists('approved_miscellaneous_fee', $validated) && $validated['approved_miscellaneous_fee'] !== null
                        ? (float) $validated['approved_miscellaneous_fee']
                        : null,
                    approvedOverallTotal: array_key_exists('approved_overall_total', $validated) && $validated['approved_overall_total'] !== null
                        ? (float) $validated['approved_overall_total']
                        : null,
                );

            return response()->json(['data' => $preview]);
        } catch (RuntimeException $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        }
    }

    public function transferSection(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $validated = $request->validate([
            'target_section' => ['required', 'string', 'max:80'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'force_overload' => ['sometimes', 'boolean'],
        ]);

        try {
            $log = $this->transferService->executeSectionTransfer(
                enrollment: $enrollment,
                targetSection: (string) $validated['target_section'],
                reason: (string) $validated['reason'],
                actor: $admin,
                forceOverload: (bool) ($validated['force_overload'] ?? false),
            );
            $log->load(['fromCourse:id,code,title', 'toCourse:id,code,title', 'performedBy:id,name']);

            return response()->json([
                'message' => sprintf(
                    'Transferred student to Section %s (%d class%s reassigned).',
                    $log->to_section,
                    $log->reassigned_classes_count,
                    $log->reassigned_classes_count === 1 ? '' : 'es',
                ),
                'data' => $this->transferService->serialize($log),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        }
    }

    public function shiftProgram(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $validated = $request->validate([
            'target_course_id' => ['required', 'integer', 'exists:courses,id'],
            'target_year_level' => ['nullable', 'integer', 'min:1', 'max:12'],
            'target_section' => ['nullable', 'string', 'max:80'],
            'reconcile_curriculum' => ['sometimes', 'boolean'],
            'force_overload' => ['sometimes', 'boolean'],
            'confirm_grade_loss' => ['sometimes', 'boolean'],
            'fee_schedule_version_id' => ['nullable', 'integer', 'exists:fee_schedule_versions,id'],
            'approved_miscellaneous_fee' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'approved_overall_total' => ['nullable', 'numeric', 'min:0', 'max:9999999.99'],
            'expected_new_tuition_total' => ['nullable', 'numeric', 'min:0', 'max:9999999.99'],
            'confirm_fee_change' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        try {
            $log = $this->transferService->executeProgramShift(
                enrollment: $enrollment,
                targetCourseId: (int) $validated['target_course_id'],
                reason: (string) $validated['reason'],
                actor: $admin,
                targetYearLevel: isset($validated['target_year_level']) ? (int) $validated['target_year_level'] : null,
                targetSection: isset($validated['target_section']) ? (string) $validated['target_section'] : null,
                reconcileCurriculum: (bool) ($validated['reconcile_curriculum'] ?? true),
                forceOverload: (bool) ($validated['force_overload'] ?? false),
                confirmGradeLoss: (bool) ($validated['confirm_grade_loss'] ?? false),
                feeScheduleVersionId: isset($validated['fee_schedule_version_id']) ? (int) $validated['fee_schedule_version_id'] : null,
                approvedMiscellaneousFee: array_key_exists('approved_miscellaneous_fee', $validated) && $validated['approved_miscellaneous_fee'] !== null
                    ? (float) $validated['approved_miscellaneous_fee']
                    : null,
                approvedOverallTotal: array_key_exists('approved_overall_total', $validated) && $validated['approved_overall_total'] !== null
                    ? (float) $validated['approved_overall_total']
                    : null,
                expectedNewTuitionTotal: array_key_exists('expected_new_tuition_total', $validated) && $validated['expected_new_tuition_total'] !== null
                    ? (float) $validated['expected_new_tuition_total']
                    : null,
                confirmFeeChange: (bool) ($validated['confirm_fee_change'] ?? false),
            );
            $log->load(['fromCourse:id,code,title', 'toCourse:id,code,title', 'performedBy:id,name']);

            return response()->json([
                'message' => sprintf(
                    'Program shifted from %s to %s (%d subject%s credited).',
                    $log->fromCourse?->code ?? 'previous',
                    $log->toCourse?->code ?? 'target',
                    $log->credited_subjects_count,
                    $log->credited_subjects_count === 1 ? '' : 's',
                ),
                'data' => $this->transferService->serialize($log),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        }
    }

    // --- 4. Class Waitlists & Unassigned Seats ---

    public function waitlistsIndex(Request $request): JsonResponse
    {
        $admin = $this->requireWaitlistView($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Enrollment view permission is required to inspect the waitlist queue.');
        }

        $search = mb_trim((string) $request->query('q', $request->query('search', '')));
        $courseId = $request->filled('course_id') && is_numeric($request->query('course_id'))
            ? (int) $request->query('course_id')
            : null;
        $unassignedPage = max(1, (int) $request->query('unassigned_page', $request->query('page', 1)));
        $waitlistPage = max(1, (int) $request->query('waitlist_page', $request->query('page', 1)));
        $perPage = max(1, min(
            EnrollmentWaitlistService::MAX_PER_PAGE,
            (int) $request->query('per_page', EnrollmentWaitlistService::DEFAULT_PER_PAGE),
        ));

        return response()->json([
            'data' => $this->waitlistService->queueSnapshot(
                search: $search !== '' ? $search : null,
                courseId: $courseId,
                unassignedPage: $unassignedPage,
                waitlistPage: $waitlistPage,
                perPage: $perPage,
            ),
        ]);
    }

    public function waitlistsStore(Request $request): JsonResponse
    {
        $admin = $this->requireWaitlistManage($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Enrollment update permission is required to manage the waitlist queue.');
        }

        $validated = $request->validate([
            'subject_enrollment_id' => ['required', 'integer', 'exists:subject_enrollments,id'],
            'preferred_class_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var SubjectEnrollment $subjectEnrollment */
        $subjectEnrollment = SubjectEnrollment::query()->findOrFail((int) $validated['subject_enrollment_id']);

        try {
            $waitlist = $this->waitlistService->addToWaitlist(
                subjectEnrollment: $subjectEnrollment,
                actor: $admin,
                preferredClassId: isset($validated['preferred_class_id']) ? (int) $validated['preferred_class_id'] : null,
                notes: isset($validated['notes']) ? (string) $validated['notes'] : null,
            );

            return response()->json([
                'message' => "Added student to waitlist (Position #{$waitlist->position}).",
                'data' => [
                    'id' => $waitlist->id,
                    'position' => $waitlist->position,
                    'status' => $waitlist->status,
                ],
            ], 201);
        } catch (RuntimeException $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        }
    }

    public function waitlistsAutoAssign(Request $request): JsonResponse
    {
        $admin = $this->requireWaitlistManage($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Enrollment update permission is required to manage the waitlist queue.');
        }

        $validated = $request->validate([
            'school_year' => ['nullable', 'required_with:semester', 'string', 'max:32'],
            'semester' => ['nullable', 'required_with:school_year', 'integer', 'in:1,2,3'],
            'scope' => ['nullable', Rule::in(['filtered', 'selected', 'term'])],
            'subject_enrollment_ids' => ['nullable', 'array'],
            'subject_enrollment_ids.*' => ['integer'],
            'search' => ['nullable', 'string', 'max:255'],
            'course_id' => ['nullable'],
            'waitlist_when_full' => ['sometimes', 'boolean'],
            'confirm_entire_term' => ['sometimes', 'boolean'],
        ]);

        $search = mb_trim((string) ($validated['search'] ?? ''));
        $search = $search !== '' ? $search : null;
        $courseRaw = $validated['course_id'] ?? null;
        $courseId = $courseRaw !== null && $courseRaw !== '' && $courseRaw !== 'all' && is_numeric($courseRaw)
            ? (int) $courseRaw
            : null;
        $ids = isset($validated['subject_enrollment_ids']) && is_array($validated['subject_enrollment_ids'])
            ? array_values(array_map('intval', $validated['subject_enrollment_ids']))
            : null;
        $hasFilters = $search !== null || $courseId !== null;
        $scope = (string) ($validated['scope'] ?? ($ids !== null && $ids !== [] ? 'selected' : ($hasFilters ? 'filtered' : 'term')));

        if ($scope === 'selected' && ($ids === null || $ids === [])) {
            throw ValidationException::withMessages([
                'subject_enrollment_ids' => 'Select at least one subject enrollment for a selected-records auto-assign.',
            ]);
        }

        $isTermWide = $scope === 'term' || ($scope === 'filtered' && ! $hasFilters);

        if ($scope === 'selected') {
            $search = null;
            $courseId = null;
        } else {
            $ids = null;
            if ($scope === 'term') {
                $search = null;
                $courseId = null;
            }
        }

        if ($isTermWide && ! (bool) ($validated['confirm_entire_term'] ?? false)) {
            return response()->json([
                'error' => true,
                'message' => 'Confirm that you want to auto-assign unassigned students across the entire term.',
            ], 422);
        }

        if (! isset($validated['school_year'], $validated['semester'])) {
            throw ValidationException::withMessages([
                'school_year' => 'Refresh the waitlist and confirm the enrollment term before auto-assigning.',
            ]);
        }

        $term = $this->waitlistService->checkedBulkTerm((string) $validated['school_year'], (int) $validated['semester']);

        $summary = $this->waitlistService->bulkAutoAssign(
            actor: $admin,
            subjectEnrollmentIds: $scope === 'selected' ? $ids : null,
            waitlistWhenFull: (bool) ($validated['waitlist_when_full'] ?? true),
            schoolYear: $term['school_year'],
            semester: $term['semester'],
            search: $scope === 'filtered' ? $search : null,
            courseId: $scope === 'filtered' ? $courseId : null,
        );

        return response()->json([
            'message' => sprintf(
                $summary['database_error']
                    ? 'Auto-assign stopped after a database error. Changes already saved: %d assigned, %d added to waitlist.'
                    : 'Auto-assign completed: %d assigned, %d added to waitlist.',
                $summary['assigned_count'],
                $summary['waitlisted_count'],
            ),
            'data' => $summary,
        ], $summary['database_error'] ? 500 : 200);
    }

    public function waitlistsAssign(Request $request, SubjectEnrollment $subjectEnrollment): JsonResponse
    {
        $admin = $this->requireWaitlistManage($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Enrollment update permission is required to manage the waitlist queue.');
        }

        $validated = $request->validate([
            'class_id' => ['required', 'integer'],
            'force_overload' => ['sometimes', 'boolean'],
        ]);

        $class = Classes::query()->find((int) $validated['class_id']);
        if (! $class instanceof Classes) {
            return response()->json([
                'error' => true,
                'message' => EnrollmentWaitlistService::INCOMPATIBLE_CLASS_MESSAGE,
            ], 422);
        }

        try {
            $this->waitlistService->assignClass(
                $subjectEnrollment,
                $class,
                $admin,
                (bool) ($validated['force_overload'] ?? false),
            );

            return response()->json([
                'message' => "Assigned student to Section {$class->section}.",
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        }
    }

    public function waitlistsPromote(Request $request, EnrollmentClassWaitlist $waitlist): JsonResponse
    {
        $admin = $this->requireWaitlistManage($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Enrollment update permission is required to manage the waitlist queue.');
        }

        $validated = $request->validate([
            'target_class_id' => ['nullable', 'integer'],
            'force_overload' => ['sometimes', 'boolean'],
            'fifo_override_reason' => ['nullable', 'string', 'min:5', 'max:500'],
        ]);

        if (! empty($validated['fifo_override_reason']) && ! $this->waitlistService->canOverrideFifo($admin)) {
            return $this->forbidden('You are not authorized to override the waitlist FIFO order.');
        }

        try {
            $this->waitlistService->promoteWaitlist(
                $waitlist,
                $admin,
                isset($validated['target_class_id']) ? (int) $validated['target_class_id'] : null,
                (bool) ($validated['force_overload'] ?? false),
                isset($validated['fifo_override_reason']) ? (string) $validated['fifo_override_reason'] : null,
            );

            return response()->json(['message' => 'Waitlisted student promoted to open section.']);
        } catch (RuntimeException $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        }
    }

    public function waitlistsDestroy(Request $request, EnrollmentClassWaitlist $waitlist): JsonResponse
    {
        $admin = $this->requireWaitlistManage($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Enrollment update permission is required to manage the waitlist queue.');
        }

        $this->waitlistService->cancelWaitlist($waitlist);

        return response()->json(['message' => 'Waitlist entry cancelled.']);
    }

    // --- 5. Batch / Block Cohort Enrollment ---

    public function batchPreview(Request $request): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $validated = $request->validate([
            'course_id' => ['required', 'integer', 'exists:courses,id'],
            'source_year_level' => ['required', 'integer', 'min:1', 'max:5'],
            'target_year_level' => ['required', 'integer', 'min:1', 'max:5'],
            'target_semester' => ['required', 'integer', 'in:1,2,3'],
            'school_year' => ['nullable', 'string', 'max:32'],
        ]);

        return response()->json([
            'data' => $this->batchService->preview(
                courseId: (int) $validated['course_id'],
                sourceYearLevel: (int) $validated['source_year_level'],
                targetYearLevel: (int) $validated['target_year_level'],
                targetSemester: (int) $validated['target_semester'],
                schoolYear: isset($validated['school_year']) ? (string) $validated['school_year'] : null,
            ),
        ]);
    }

    public function batchStore(Request $request): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $validated = $request->validate([
            'course_id' => ['required', 'integer', 'exists:courses,id'],
            'target_year_level' => ['required', 'integer', 'min:1', 'max:5'],
            'target_semester' => ['required', 'integer', 'in:1,2,3'],
            'school_year' => ['nullable', 'string', 'max:32'],
            'student_ids' => ['required', 'array', 'min:1', 'max:200'],
            'student_ids.*' => ['required', 'integer', 'exists:students,id'],
            'subject_ids' => ['required', 'array', 'min:1'],
            'subject_ids.*' => ['required', 'integer', 'exists:subject,id'],
            'block_section' => ['nullable', 'string', 'max:100'],
            'auto_assign_classes' => ['sometimes', 'boolean'],
            'force_overload' => ['sometimes', 'boolean'],
            'promote_student_year_level' => ['sometimes', 'boolean'],
            'miscellaneous_fee' => ['nullable', 'numeric', 'min:0'],
            'downpayment' => ['nullable', 'numeric', 'min:0'],
            'override_window' => ['sometimes', 'boolean'],
            'override_holds' => ['sometimes', 'boolean'],
            'override_holds_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $summary = $this->batchService->execute($validated, $admin);

            return response()->json([
                'message' => sprintf(
                    'Batch enrollment finished: %d enrolled, %d skipped.',
                    (int) ($summary['enrolled_count'] ?? $summary['created_count'] ?? 0),
                    (int) ($summary['skipped_count'] ?? 0),
                ),
                'data' => $summary,
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validateLoadChangePayload(Request $request): array
    {
        return $request->validate([
            'change_type' => ['required', 'string', Rule::in([
                EnrollmentLoadChange::TypeAdd,
                EnrollmentLoadChange::TypeDrop,
                EnrollmentLoadChange::TypeSwap,
            ])],
            'added_subject_id' => ['nullable', 'integer', 'exists:subject,id'],
            'added_class_id' => ['nullable', 'integer', 'exists:classes,id'],
            'dropped_subject_enrollment_id' => ['nullable', 'integer', 'exists:subject_enrollments,id'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'apply_immediately' => ['sometimes', 'boolean'],
            'force_overload' => ['sometimes', 'boolean'],
            'confirm_grade_loss' => ['sometimes', 'boolean'],
            'override_window' => ['sometimes', 'boolean'],
            'override_holds' => ['sometimes', 'boolean'],
            'override_holds_reason' => ['nullable', 'string', 'max:500'],
        ]);
    }

    private function requireAdmin(Request $request): ?User
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->canAccessAdminPortal()) {
            return null;
        }

        if (
            ($user->role?->isAdministrative() ?? false)
            || in_array($user->role, [
                UserRole::Registrar,
                UserRole::AssistantRegistrar,
                UserRole::Dean,
                UserRole::AssociateDean,
                UserRole::DepartmentHead,
                UserRole::ProgramChair,
                UserRole::Cashier,
                UserRole::AccountingOfficer,
                UserRole::BursarOfficer,
            ], true)
            || $user->can('View:StudentEnrollment')
        ) {
            return $user;
        }

        return null;
    }

    private function requireEnrollmentStaff(Request $request): ?User
    {
        $user = $this->requireAdmin($request);
        if (! $user instanceof User) {
            return null;
        }

        if (
            ($user->role?->isAdministrative() ?? false)
            || in_array($user->role, [
                UserRole::Registrar,
                UserRole::AssistantRegistrar,
                UserRole::Dean,
                UserRole::AssociateDean,
                UserRole::DepartmentHead,
                UserRole::ProgramChair,
                UserRole::Cashier,
                UserRole::AccountingOfficer,
                UserRole::BursarOfficer,
            ], true)
            || $user->can('Update:StudentEnrollment')
        ) {
            return $user;
        }

        return null;
    }

    private function requireWaitlistView(Request $request): ?User
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->canAccessAdminPortal()) {
            return null;
        }

        return $user->can('viewWaitlist', StudentEnrollment::class) ? $user : null;
    }

    private function requireWaitlistManage(Request $request): ?User
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->canAccessAdminPortal()) {
            return null;
        }

        return $user->can('manageWaitlist', StudentEnrollment::class) ? $user : null;
    }

    private function forbidden(string $message = 'Administrator access required.'): JsonResponse
    {
        return response()->json(['error' => true, 'message' => $message], 403);
    }
}
