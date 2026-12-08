<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Data\Enrollment\EnrollmentContext;
use App\Data\Enrollment\EnrollmentSubmissionData;
use App\Enrollment\EnrollmentFeeCalculator;
use App\Enrollment\EnrollmentFeePolicy;
use App\Enrollment\EnrollmentPolicyResolver;
use App\Enrollment\EnrollmentTransitionEngine;
use App\Enrollment\EnrollmentWorkflowCoordinator;
use App\Enrollment\Exceptions\EnrollmentTransitionException;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Features\DynamicEnrollmentPolicies;
use App\Http\Controllers\Controller;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\EnrollmentDiscount;
use App\Models\EnrollmentRequirement;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentHold;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\EnrollmentBillingService;
use App\Services\EnrollmentPeriodService;
use App\Services\EnrollmentPipelineService;
use App\Services\EnrollmentService;
use App\Services\GeneralSettingsService;
use App\Services\Scheduling\ScheduleConflictService;
use App\Services\StudentChecklistService;
use App\Services\StudentHoldService;
use App\Services\TenantContext;
use App\Support\ScheduleDelivery;
use BackedEnum;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Laravel\Pennant\Feature;
use RuntimeException;
use Throwable;

final class AdminEnrollmentManagementApiController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly GeneralSettingsService $settings,
        private readonly EnrollmentPipelineService $pipeline,
        private readonly EnrollmentBillingService $billing,
        private readonly EnrollmentWorkflowCoordinator $workflowCoordinator,
        private readonly EnrollmentTransitionEngine $transitionEngine,
        private readonly EnrollmentPeriodService $periodService,
        private readonly StudentHoldService $holdService,
        private readonly EnrollmentFeeCalculator $feeCalculator,
        private readonly EnrollmentFeePolicy $feePolicy,
        private readonly EnrollmentPolicyResolver $policyResolver,
        private readonly EnrollmentService $enrollmentService,
        private readonly StudentChecklistService $checklistService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $q = mb_trim($request->string('q')->toString());
        $status = mb_trim($request->string('status')->toString());
        $courseId = mb_trim($request->string('course_id')->toString());
        $payment = mb_trim($request->string('payment')->toString());
        $perPage = max(10, min(100, (int) $request->query('per_page', 40)));
        $page = max(1, (int) $request->query('page', 1));

        $schoolYear = $this->settings->getCurrentSchoolYearString();
        $semester = $this->settings->getCurrentSemester();
        $steps = $this->resolvePipelineSteps();
        $completionStatuses = $this->resolveCompletionStatuses($steps);

        $isTrashedView = $status === 'trashed';
        $isCancelledView = $status === 'cancelled';

        $baseScope = StudentEnrollment::query()
            ->when($schoolYear !== '', static fn ($b) => $b->where('school_year', $schoolYear))
            ->where('semester', $semester);

        $activeAll = (clone $baseScope)->with('studentTuition')->get();
        $trashedCount = (clone $baseScope)->onlyTrashed()->count();
        $cancelledCount = $activeAll->filter(fn (StudentEnrollment $e): bool => $this->isCancelled($e))->count();
        $nonCancelled = $activeAll->reject(fn (StudentEnrollment $e): bool => $this->isCancelled($e));

        $statusCounts = [];
        $completedCount = 0;
        $unpaidCount = 0;
        $unpaidBalanceTotal = 0.0;

        foreach ($nonCancelled as $enr) {
            $st = (string) ($enr->status ?: 'Pending');
            $statusCounts[$st] = ($statusCounts[$st] ?? 0) + 1;

            if ($this->isCompletedStatus($st, $completionStatuses)) {
                $completedCount++;
            }

            $bal = $this->resolveBalance($enr);
            if ($bal > 0) {
                $unpaidCount++;
                $unpaidBalanceTotal += $bal;
            }
        }

        $byStatus = [];
        foreach ($statusCounts as $st => $cnt) {
            $byStatus[] = ['status' => $st, 'count' => $cnt];
        }

        $query = StudentEnrollment::query()
            ->when($isTrashedView, static fn ($b) => $b->onlyTrashed())
            ->when($schoolYear !== '', static fn ($b) => $b->where('school_year', $schoolYear))
            ->where('semester', $semester)
            ->with([
                'student:id,student_id,first_name,middle_name,last_name,email,phone',
                'course:id,code,title',
                'studentTuition',
                'policySnapshot',
            ])
            ->withCount('subjectsEnrolled');

        if ($isCancelledView) {
            $query->whereIn('terminal_outcome', ['cancelled', 'rejected']);
        } elseif (! $isTrashedView) {
            $query->where(static function ($b): void {
                $b->whereNull('terminal_outcome')
                    ->orWhereNotIn('terminal_outcome', ['cancelled', 'rejected']);
            });

            if ($status !== '' && $status !== 'all') {
                $query->where('status', $status);
            }
        }

        if ($courseId !== '' && $courseId !== 'all' && is_numeric($courseId)) {
            $query->where('course_id', (int) $courseId);
        }

        if ($payment === 'unpaid') {
            $query->whereHas('studentTuition', static fn ($t) => $t->where('total_balance', '>', 0));
        } elseif ($payment === 'paid') {
            $query->where(static function ($b): void {
                $b->whereDoesntHave('studentTuition')
                    ->orWhereHas('studentTuition', static fn ($t) => $t->where('total_balance', '<=', 0));
            });
        }

        if ($q !== '') {
            $like = "%{$q}%";
            $query->where(static function ($b) use ($like): void {
                $b->where('status', 'like', $like)
                    ->orWhereHas('student', static function ($s) use ($like): void {
                        $s->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like)
                            ->orWhere('student_id', 'like', $like)
                            ->orWhere('email', 'like', $like);
                    })
                    ->orWhereHas('course', static function ($c) use ($like): void {
                        $c->where('code', 'like', $like)
                            ->orWhere('title', 'like', $like);
                    });
            });
        }

        $paginator = $query->latest('id')->paginate($perPage, ['*'], 'page', $page);

        $studentIds = $paginator->getCollection()->pluck('student_id')->filter()->map(static fn ($id): int => (int) $id)->unique()->values()->all();
        $holdSummaries = $this->holdService->summariesForStudents($studentIds);

        $rows = $paginator->getCollection()
            ->map(fn (StudentEnrollment $enr): array => $this->serializeListRow(
                $enr,
                $admin,
                $steps,
                $completionStatuses,
                (int) ($holdSummaries[(int) $enr->student_id]['active_count'] ?? 0),
            ))
            ->values()
            ->all();

        return response()->json([
            'data' => $rows,
            'pipeline' => [
                'steps' => $steps,
                'pending_status' => $this->pipeline->getPendingStatus(),
                'verified_status' => $this->pipeline->getDepartmentVerifiedStatus(),
                'completed_status' => $this->pipeline->getCashierVerifiedStatus(),
            ],
            'enrollment_period' => $this->periodService->describe($schoolYear, $semester),
            'analytics' => [
                'active_count' => $nonCancelled->count(),
                'completed_count' => $completedCount,
                'in_pipeline_count' => max(0, $nonCancelled->count() - $completedCount),
                'cancelled_count' => $cancelledCount,
                'trashed_count' => $trashedCount,
                'unpaid_count' => $unpaidCount,
                'unpaid_balance_total' => round($unpaidBalanceTotal, 2),
                'by_status' => $byStatus,
            ],
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function options(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $schoolYear = $this->settings->getCurrentSchoolYearString();
        $semester = $this->settings->getCurrentSemester();

        $courses = Course::query()
            ->orderBy('code')
            ->get(['id', 'code', 'title'])
            ->map(static fn (Course $c): array => [
                'id' => (string) $c->id,
                'code' => (string) $c->code,
                'title' => (string) ($c->title ?: $c->code),
            ])
            ->values()
            ->all();

        $students = Student::query()
            ->with('course:id,code')
            ->latest('id')
            ->limit(150)
            ->get(['id', 'student_id', 'first_name', 'middle_name', 'last_name', 'course_id', 'academic_year'])
            ->map(static fn (Student $s): array => [
                'id' => (string) $s->id,
                'student_id' => (string) ($s->student_id ?? $s->id),
                'full_name' => (string) $s->full_name,
                'course_id' => $s->course_id ? (string) $s->course_id : '',
                'course_code' => (string) ($s->course?->code ?? ''),
                'academic_year' => (int) ($s->academic_year ?? 1),
            ])
            ->values()
            ->all();

        $paymentMethods = array_map(
            static fn (PaymentMethod $m): array => [
                'value' => $m->value,
                'label' => Str::headline($m->value),
            ],
            PaymentMethod::cases()
        );

        $discounts = Schema::hasTable('enrollment_discounts')
            ? EnrollmentDiscount::query()
                ->orderBy('name')
                ->get(['id', 'name', 'percentage'])
                ->map(static fn (EnrollmentDiscount $d): array => [
                    'id' => (string) $d->id,
                    'name' => (string) $d->name,
                    'percentage' => (int) $d->percentage,
                ])
                ->values()
                ->all()
            : [];

        return response()->json([
            'data' => [
                'school_year' => $schoolYear,
                'semester' => $semester,
                'courses' => $courses,
                'students' => $students,
                'pipeline_steps' => $this->resolvePipelineSteps(),
                'payment_methods' => $paymentMethods,
                'discounts' => $discounts,
                'hold_offices' => $this->holdService->officeOptions(),
                'enrollment_period' => $this->periodService->describe($schoolYear, $semester),
            ],
        ]);
    }

    public function show(Request $request, int $enrollmentId): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $enrollment = StudentEnrollment::query()
            ->withTrashed()
            ->with([
                'student:id,student_id,first_name,middle_name,last_name,email,phone,status',
                'course:id,code,title',
                'studentTuition.installments',
                'additionalFees',
                'requirements',
                'resources',
                'policySnapshot',
                'subjectsEnrolled.subject:id,code,title,units,lecture,laboratory',
                'subjectsEnrolled.class:id,section,subject_code,delivery_mode,faculty_id',
                'subjectsEnrolled.class.Faculty',
                'subjectsEnrolled.class.schedules.room',
                'workflowEvents' => static fn ($q) => $q->latest()->limit(15),
            ])
            ->find($enrollmentId);

        if (! $enrollment instanceof StudentEnrollment) {
            return response()->json(['error' => true, 'message' => 'Enrollment record not found.'], 404);
        }

        return response()->json([
            'data' => $this->serializeDetail($enrollment, $admin),
        ]);
    }

    // --- Authentic KoAkademy Intake Endpoints ---

    public function intakeStudents(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $q = mb_trim((string) $request->query('q', ''));
        $limit = max(1, min(100, (int) $request->query('limit', 50)));

        $query = Student::query()
            ->with('Course:id,code')
            ->orderByDesc('id');

        if ($q !== '') {
            $like = '%'.$q.'%';
            $query->where(static function ($b) use ($like): void {
                $b->where('student_id', 'like', $like)
                    ->orWhere('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhereRaw("CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, '')) LIKE ?", [$like])
                    ->orWhereHas('Course', static fn ($cq) => $cq->where('code', 'like', $like)->orWhere('title', 'like', $like));
            });
        }

        $students = $query
            ->limit($limit)
            ->get(['id', 'student_id', 'first_name', 'middle_name', 'last_name', 'course_id', 'academic_year'])
            ->map(static fn (Student $s): array => [
                'id' => (string) $s->id,
                'student_id' => (string) ($s->student_id ?? $s->id),
                'full_name' => (string) $s->full_name,
                'course_id' => $s->course_id ? (string) $s->course_id : '',
                'course_code' => (string) ($s->Course?->code ?? ''),
                'academic_year' => (int) ($s->academic_year ?? 1),
            ])
            ->values()
            ->all();

        return response()->json(['data' => $students]);
    }

    public function intakeStudentContext(Request $request, Student $student): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $student->loadMissing('Course');
        $schoolYear = filled($request->query('school_year'))
            ? (string) $request->query('school_year')
            : $this->settings->getCurrentSchoolYearString();
        $semester = $request->filled('semester')
            ? (int) $request->query('semester')
            : $this->settings->getCurrentSemester();

        $feeConfig = $this->resolveStudentFeeConfiguration($student, $schoolYear, $semester, $admin);

        $existing = StudentEnrollment::query()
            ->where('student_id', $student->id)
            ->where('school_year', $schoolYear)
            ->where('semester', $semester)
            ->where(static function ($b): void {
                $b->whereNull('terminal_outcome')
                    ->orWhereNotIn('terminal_outcome', ['cancelled', 'rejected']);
            })
            ->first();

        $checklistSummary = null;
        if ($student->course_id) {
            try {
                $analysis = $this->checklistService->analyze($student);
                if (isset($analysis['academic_summary'])) {
                    $checklistSummary = [
                        'progress_percentage' => (float) ($analysis['academic_summary']['progress_percentage'] ?? 0),
                        'failed_retakes_count' => (int) ($analysis['academic_summary']['failed_subjects_count'] ?? 0),
                        'completed_subjects_count' => (int) ($analysis['academic_summary']['completed_subjects_count'] ?? 0),
                    ];
                }
            } catch (Throwable) {
                $checklistSummary = null;
            }
        }

        $activeHolds = $this->holdService->activeHoldsForStudent((int) $student->id)
            ->map(fn (StudentHold $h): array => $this->holdService->serializeHold($h))
            ->values()
            ->all();
        $blockingCount = $this->holdService->blockingEnrollmentHoldsForStudent((int) $student->id)->count();

        $discounts = Schema::hasTable('enrollment_discounts')
            ? EnrollmentDiscount::query()
                ->orderBy('name')
                ->get(['id', 'name', 'percentage'])
                ->map(static fn (EnrollmentDiscount $d): array => [
                    'id' => (string) $d->id,
                    'name' => (string) $d->name,
                    'percentage' => (int) $d->percentage,
                ])
                ->values()
                ->all()
            : [];

        return response()->json([
            'data' => [
                'id' => (string) $student->id,
                'student_id' => (string) ($student->student_id ?? $student->id),
                'full_name' => (string) $student->full_name,
                'email' => (string) ($student->email ?? ''),
                'course_id' => $student->course_id ? (string) $student->course_id : '',
                'course_code' => (string) ($student->Course?->code ?? ''),
                'course_name' => (string) ($student->Course?->title ?? ''),
                'academic_year' => (int) ($student->academic_year ?? 1),
                'miscellaneous_fee' => (float) ($feeConfig['miscellaneous_fee_override'] ?? $student->Course?->getMiscellaneousFee() ?? EnrollmentFeeCalculator::Defaults['miscellaneous_fee_fallback']),
                'default_downpayment' => (float) ($feeConfig['default_downpayment'] ?? EnrollmentFeeCalculator::Defaults['default_downpayment']),
                'recommended_unit_cap' => 24,
                'existing_enrollment' => $existing ? [
                    'id' => (string) $existing->id,
                    'status' => (string) $existing->status,
                    'school_year' => (string) $existing->school_year,
                    'semester' => (int) $existing->semester,
                ] : null,
                'checklist_summary' => $checklistSummary,
                'active_holds' => $activeHolds,
                'blocking_holds_count' => $blockingCount,
                'enrollment_period' => $this->periodService->describe($schoolYear, $semester),
                'discounts' => $discounts,
            ],
        ]);
    }

    public function intakeSubjects(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $courseId = (int) $request->query('course_id', 0);
        if ($courseId <= 0) {
            return response()->json(['data' => []]);
        }

        $search = mb_trim((string) $request->query('search', ''));
        $schoolYear = filled($request->query('school_year'))
            ? (string) $request->query('school_year')
            : $this->settings->getCurrentSchoolYearString();
        $semester = $request->filled('semester')
            ? (int) $request->query('semester')
            : $this->settings->getCurrentSemester();

        $classesWithSubjects = Classes::query()
            ->forAcademicPeriod($schoolYear, $semester)
            ->get();

        $matchingClasses = $classesWithSubjects->filter(static function (Classes $class) use ($courseId): bool {
            if (empty($class->course_codes) || ! is_array($class->course_codes)) {
                return false;
            }

            return in_array((string) $courseId, array_map(strval(...), $class->course_codes), true);
        });

        $allClassSubjectIds = $matchingClasses
            ->flatMap(static fn (Classes $class): array => is_array($class->subject_ids) ? $class->subject_ids : [])
            ->map(static fn (mixed $id): int => (int) $id)
            ->filter()
            ->unique()
            ->values();

        $subjectsWithClasses = $allClassSubjectIds->isNotEmpty()
            ? Subject::query()->whereIn('id', $allClassSubjectIds)->pluck('code')
            : collect();

        foreach ($matchingClasses as $class) {
            if (! empty($class->subject_code)) {
                foreach (array_map(trim(...), explode(',', (string) $class->subject_code)) as $code) {
                    if ($code !== '') {
                        $subjectsWithClasses->push($code);
                    }
                }
            }
        }
        $subjectsWithClasses = $subjectsWithClasses->unique();

        $subjectsQuery = Subject::query()
            ->with('course')
            ->where('course_id', $courseId);

        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $subjectsQuery->where(static function ($query) use ($like): void {
                $query->whereRaw('LOWER(code) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(title) LIKE ?', [$like]);
            });
        }

        $targetAcademicYear = $request->filled('academic_year') ? (int) $request->query('academic_year') : null;
        $checklistBySubjectId = collect();
        if ($request->filled('student_id')) {
            $studentForChecklist = Student::with('Course')->find((int) $request->query('student_id'));
            if ($studentForChecklist instanceof Student && $studentForChecklist->course_id) {
                try {
                    $analysis = $this->checklistService->analyze($studentForChecklist);
                    $checklistBySubjectId = collect($analysis['checklist'] ?? [])->keyBy('id');
                } catch (Throwable) {
                    $checklistBySubjectId = collect();
                }
                $targetAcademicYear ??= (int) ($studentForChecklist->academic_year ?? 1);
            }
        }

        $subjects = $subjectsQuery
            ->orderBy('academic_year')
            ->orderBy('semester')
            ->orderBy('code')
            ->limit(100)
            ->get()
            ->map(static function (Subject $subject) use ($subjectsWithClasses, $checklistBySubjectId, $targetAcademicYear, $semester): array {
                $checkItem = $checklistBySubjectId->get($subject->id);
                $alreadyPassed = is_array($checkItem) && (bool) ($checkItem['is_completed'] ?? false);
                $isFailedRetake = is_array($checkItem) && (($checkItem['status'] ?? null) === 'Failed');
                $prereqSatisfied = ! is_array($checkItem) || (bool) ($checkItem['prerequisite_satisfied'] ?? true);
                $missingPrereq = is_array($checkItem) ? ($checkItem['missing_prerequisite'] ?? null) : null;
                $recommended = ! $alreadyPassed
                    && $prereqSatisfied
                    && (
                        $isFailedRetake
                        || ($targetAcademicYear !== null
                            && (int) $subject->academic_year === $targetAcademicYear
                            && (int) $subject->semester === $semester)
                    );

                $lec = (float) ($subject->lecture ?? 0);
                $lab = (float) ($subject->laboratory ?? 0);

                return [
                    'id' => (string) $subject->id,
                    'code' => (string) $subject->code,
                    'title' => (string) $subject->title,
                    'academic_year' => (int) ($subject->academic_year ?? 1),
                    'semester' => (int) ($subject->semester ?? 1),
                    'lecture' => $lec,
                    'laboratory' => $lab,
                    'units' => (float) ($subject->units ?? ($lec + $lab)),
                    'lec_per_unit' => (float) ($subject->course?->lec_per_unit ?? 0),
                    'lab_per_unit' => (float) ($subject->course?->lab_per_unit ?? 0),
                    'has_classes' => $subjectsWithClasses->contains($subject->code),
                    'already_passed' => $alreadyPassed,
                    'is_failed_retake' => $isFailedRetake,
                    'prerequisite_satisfied' => $prereqSatisfied,
                    'missing_prerequisite' => is_string($missingPrereq) ? $missingPrereq : '',
                    'recommended' => $recommended,
                ];
            })
            ->values()
            ->all();

        return response()->json(['data' => $subjects]);
    }

    public function intakeSubjectSections(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $subjectId = (int) $request->query('subject_id', 0);
        $courseId = (int) $request->query('course_id', 0);
        if ($subjectId <= 0 || $courseId <= 0) {
            return response()->json(['data' => []]);
        }

        $subject = Subject::query()->find($subjectId);
        if (! $subject instanceof Subject) {
            return response()->json(['data' => []]);
        }

        $schoolYear = filled($request->query('school_year'))
            ? (string) $request->query('school_year')
            : $this->settings->getCurrentSchoolYearString();
        $semester = $request->filled('semester')
            ? (int) $request->query('semester')
            : $this->settings->getCurrentSemester();

        $classes = Classes::query()
            ->forAcademicPeriod($schoolYear, $semester)
            ->where(static function ($query) use ($subject): void {
                $query->whereJsonContains('subject_ids', $subject->id)
                    ->orWhereJsonContains('subject_ids', (string) $subject->id)
                    ->orWhereRaw('LOWER(TRIM(subject_code)) = LOWER(TRIM(?))', [$subject->code]);
            })
            ->where(static function ($query) use ($courseId): void {
                $query->whereJsonContains('course_codes', $courseId)
                    ->orWhereJsonContains('course_codes', (string) $courseId);
            })
            ->with(['Faculty', 'schedules.room'])
            ->withCount(['class_enrollments' => static fn ($query) => $query->where('status', true)])
            ->get();

        $sections = $classes->map(function (Classes $class): array {
            $enrolledCount = (int) ($class->class_enrollments_count ?? 0);
            $maxSlots = (int) ($class->maximum_slots ?: 0);
            $availableSlots = $maxSlots > 0 ? max(0, $maxSlots - $enrolledCount) : null;
            $classDeliveryMode = ScheduleDelivery::canonicalize($class->delivery_mode);

            $scheduleStr = $this->formatClassScheduleSummary($class);
            $schedules = $this->serializeClassSchedules($class);

            $isFull = $maxSlots > 0 && $enrolledCount >= $maxSlots;
            $slotsPart = $maxSlots > 0 ? "{$enrolledCount}/{$maxSlots} slots" : 'Unlimited';

            return [
                'id' => (string) $class->id,
                'section' => (string) $class->section,
                'faculty' => (string) ($class->Faculty?->full_name ?? 'TBA'),
                'enrolled_count' => $enrolledCount,
                'max_slots' => $maxSlots,
                'available_slots' => $availableSlots,
                'is_full' => $isFull,
                'delivery_mode' => $classDeliveryMode,
                'schedule' => $scheduleStr ?: 'TBA',
                'schedules' => $schedules,
                'label' => 'Section '.$class->section." · {$slotsPart}"
                    .($class->Faculty ? ' · '.$class->Faculty->full_name : '')
                    .($scheduleStr ? ' · '.$scheduleStr : '')
                    .($isFull ? ' [FULL]' : ''),
            ];
        })->values()->all();

        return response()->json(['data' => $sections]);
    }

    public function intakeCalculateFees(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $validated = $request->validate([
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'subjects' => ['nullable', 'array'],
            'subjects.*.subject_id' => ['required', 'integer', 'exists:subject,id'],
            'subjects.*.is_modular' => ['sometimes', 'boolean'],
            'subjects.*.exclude_from_tuition' => ['sometimes', 'boolean'],
            'discount_id' => ['nullable', 'integer'],
            'discount' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'miscellaneous_fee' => ['nullable', 'numeric', 'min:0'],
            'additional_fees' => ['nullable', 'array'],
            'additional_fees.*.fee_name' => ['required', 'string', 'max:120'],
            'additional_fees.*.amount' => ['required', 'numeric', 'min:0'],
            'school_year' => ['nullable', 'string', 'max:32'],
            'semester' => ['nullable', 'integer', 'in:1,2,3'],
        ]);

        /** @var Student $student */
        $student = Student::with('Course')->findOrFail((int) $validated['student_id']);
        $schoolYear = filled($validated['school_year'] ?? null)
            ? (string) $validated['school_year']
            : $this->settings->getCurrentSchoolYearString();
        $semester = isset($validated['semester']) ? (int) $validated['semester'] : $this->settings->getCurrentSemester();

        $feeConfig = $this->resolveStudentFeeConfiguration($student, $schoolYear, $semester, $admin);
        $subjectRows = $validated['subjects'] ?? [];
        $subjectModels = $subjectRows !== []
            ? Subject::with('course')->whereIn('id', collect($subjectRows)->pluck('subject_id')->all())->get()->keyBy('id')
            : collect();

        $lectureUnits = 0.0;
        $labUnits = 0.0;
        $lectureFee = 0.0;
        $labFee = 0.0;

        foreach ($subjectRows as $item) {
            $sub = $subjectModels->get((int) $item['subject_id']);
            if (! $sub instanceof Subject) {
                continue;
            }
            $lectureUnits += (float) ($sub->lecture ?? 0);
            $labUnits += (float) ($sub->laboratory ?? 0);

            if ((bool) ($item['exclude_from_tuition'] ?? false)) {
                continue;
            }

            $fees = $this->feeCalculator->subject($sub->toArray(), $feeConfig, (bool) ($item['is_modular'] ?? false));
            $lectureFee += $fees['lecture_fee'] + $fees['modular_fee'];
            $labFee += $fees['laboratory_fee'];
        }

        $miscFee = isset($validated['miscellaneous_fee'])
            ? (float) $validated['miscellaneous_fee']
            : (float) ($feeConfig['miscellaneous_fee_override'] ?? $student->Course?->getMiscellaneousFee() ?? EnrollmentFeeCalculator::Defaults['miscellaneous_fee_fallback']);

        $discountPct = (float) ($validated['discount'] ?? 0);
        if (! empty($validated['discount_id']) && Schema::hasTable('enrollment_discounts')) {
            $discountModel = EnrollmentDiscount::query()->find((int) $validated['discount_id']);
            if ($discountModel instanceof EnrollmentDiscount) {
                $discountPct = (float) $discountModel->percentage;
            }
        }
        $discountAmount = round($lectureFee * ($discountPct / 100.0), 2);

        $periodStatus = $this->periodService->describe($schoolYear, $semester);
        $additionalFees = $this->periodService->appendLateFeeIfApplicable($validated['additional_fees'] ?? [], $periodStatus);
        $additionalTotal = (float) collect($additionalFees)->sum(static fn (array $f): float => (float) ($f['amount'] ?? 0));
        $lateFee = (bool) ($periodStatus['is_late'] ?? false) && (bool) ($periodStatus['auto_apply_late_fee'] ?? false)
            ? (float) ($periodStatus['late_fee_amount'] ?? 0)
            : 0.0;

        $overall = max(0.0, round(($lectureFee - $discountAmount) + $labFee + $miscFee + $additionalTotal, 2));
        $recommendedDownpayment = min($overall, (float) ($feeConfig['default_downpayment'] ?? EnrollmentFeeCalculator::Defaults['default_downpayment']));

        return response()->json([
            'data' => [
                'lecture_units' => round($lectureUnits, 2),
                'laboratory_units' => round($labUnits, 2),
                'lecture_fee' => round($lectureFee, 2),
                'laboratory_fee' => round($labFee, 2),
                'miscellaneous_fee' => round($miscFee, 2),
                'additional_fees_total' => round($additionalTotal, 2),
                'late_fee' => round($lateFee, 2),
                'discount_percentage' => round($discountPct, 2),
                'discount_amount' => $discountAmount,
                'overall_tuition' => $overall,
                'recommended_downpayment' => round($recommendedDownpayment, 2),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Registrar or administrative permissions are required to create enrollments.');
        }

        $schoolId = $this->tenantContext->getCurrentSchoolId() ?? $admin->school_id;
        $defaultSchoolYear = $this->settings->getCurrentSchoolYearString();
        $defaultSemester = $this->settings->getCurrentSemester();
        $defaultStatus = $this->pipeline->getPendingStatus();

        $validated = $request->validate([
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'course_id' => ['nullable', 'integer', 'exists:courses,id'],
            'academic_year' => ['nullable', 'integer', 'min:1', 'max:12'],
            'school_year' => ['nullable', 'string', 'max:32'],
            'semester' => ['nullable', 'integer', 'in:1,2,3'],
            'status' => ['nullable', 'string', 'max:64'],
            'subjects' => ['nullable', 'array'],
            'subjects.*.subject_id' => ['required', 'integer', 'exists:subject,id'],
            'subjects.*.class_id' => ['nullable', 'integer', 'exists:classes,id'],
            'subjects.*.is_modular' => ['sometimes', 'boolean'],
            'subjects.*.exclude_from_tuition' => ['sometimes', 'boolean'],
            'discount_id' => ['nullable', 'integer'],
            'discount' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'miscellaneous_fee' => ['nullable', 'numeric', 'min:0'],
            'additional_fees' => ['nullable', 'array'],
            'additional_fees.*.fee_name' => ['required', 'string', 'max:120'],
            'additional_fees.*.amount' => ['required', 'numeric', 'min:0'],
            'downpayment' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'overall_tuition' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'remarks' => ['nullable', 'string', 'max:500'],
            'override_window' => ['sometimes', 'boolean'],
            'override_holds' => ['sometimes', 'boolean'],
            'override_holds_reason' => ['nullable', 'string', 'max:500'],
            'force_overload' => ['sometimes', 'boolean'],
            'override_schedule_conflicts' => ['sometimes', 'boolean'],
        ]);

        $canManageFees = $this->canManageTuitionFees($admin);
        if (! $canManageFees) {
            unset($validated['discount'], $validated['discount_id'], $validated['miscellaneous_fee'], $validated['additional_fees'], $validated['overall_tuition']);
        }

        /** @var Student $student */
        $student = Student::with('Course')->findOrFail((int) $validated['student_id']);
        $schoolYear = mb_trim((string) ($validated['school_year'] ?? '')) ?: $defaultSchoolYear;
        $semester = (int) ($validated['semester'] ?? $defaultSemester);
        $courseId = isset($validated['course_id']) ? (int) $validated['course_id'] : $student->course_id;
        $academicYear = (int) ($validated['academic_year'] ?? $student->academic_year ?? 1);
        $status = mb_trim((string) ($validated['status'] ?? '')) ?: $defaultStatus;

        try {
            $enrollment = DB::transaction(function () use (
                $student,
                $courseId,
                $academicYear,
                $schoolYear,
                $semester,
                $status,
                $validated,
                $schoolId,
                $admin,
                $canManageFees
            ): StudentEnrollment {
                $periodStatus = $this->periodService->assertEnrollmentAllowed(
                    overrideWindow: (bool) ($validated['override_window'] ?? false),
                    schoolYear: $schoolYear,
                    semester: $semester,
                );
                $additionalFees = $this->periodService->appendLateFeeIfApplicable(
                    $validated['additional_fees'] ?? [],
                    $periodStatus,
                );

                $this->holdService->assertNoBlockingEnrollmentHolds(
                    student: $student,
                    actor: $admin,
                    overrideHolds: (bool) ($validated['override_holds'] ?? false),
                    overrideReason: isset($validated['override_holds_reason']) ? (string) $validated['override_holds_reason'] : null,
                );

                $duplicate = StudentEnrollment::query()
                    ->where('student_id', $student->id)
                    ->where('school_year', $schoolYear)
                    ->where('semester', $semester)
                    ->where(static function ($b): void {
                        $b->whereNull('terminal_outcome')
                            ->orWhereNotIn('terminal_outcome', ['cancelled', 'rejected']);
                    })
                    ->exists();

                if ($duplicate) {
                    throw new RuntimeException("{$student->full_name} already has an active enrollment for SY {$schoolYear} (Sem {$semester}).");
                }

                $feeConfig = $this->resolveStudentFeeConfiguration($student, $schoolYear, $semester, $admin);
                $rawSubjects = collect($validated['subjects'] ?? [])
                    ->unique(static fn (array $item): int => (int) $item['subject_id'])
                    ->values()
                    ->all();
                $normalizedSubjects = [];
                if ($rawSubjects !== []) {
                    $subjectModels = Subject::with('course')
                        ->whereIn('id', collect($rawSubjects)->pluck('subject_id')->all())
                        ->get()
                        ->keyBy('id');

                    foreach ($rawSubjects as $item) {
                        $sub = $subjectModels->get((int) $item['subject_id']);
                        if (! $sub instanceof Subject) {
                            continue;
                        }
                        $isModular = (bool) ($item['is_modular'] ?? false);
                        $exclude = $canManageFees && (bool) ($item['exclude_from_tuition'] ?? false);
                        $fees = $this->feeCalculator->subject($sub->toArray(), $feeConfig, $isModular);
                        $normalizedSubjects[] = [
                            'subject_id' => $sub->id,
                            'class_id' => ! empty($item['class_id']) ? (int) $item['class_id'] : null,
                            'is_modular' => $isModular,
                            'exclude_from_tuition' => $exclude,
                            'lecture' => $exclude ? 0.0 : $fees['lecture_fee'],
                            'laboratory' => $exclude ? 0.0 : $fees['laboratory_fee'],
                            'lecture_fee' => $exclude ? 0.0 : $fees['lecture_fee'],
                            'laboratory_fee' => $exclude ? 0.0 : $fees['laboratory_fee'],
                            'enrolled_lecture_units' => (float) ($sub->lecture ?? 0),
                            'enrolled_laboratory_units' => (float) ($sub->laboratory ?? 0),
                        ];
                    }
                }

                $forceOverload = (bool) ($validated['force_overload'] ?? false);
                $overrideScheduleConflicts = (bool) ($validated['override_schedule_conflicts'] ?? false);

                // Enforce class capacity (with row lock) & server-side schedule conflict detection
                $selectedClassIds = collect($normalizedSubjects)
                    ->pluck('class_id')
                    ->filter()
                    ->unique()
                    ->values();
                if ($selectedClassIds->isNotEmpty()) {
                    $lockedClasses = Classes::query()
                        ->with('schedules')
                        ->whereIn('id', $selectedClassIds)
                        ->lockForUpdate()
                        ->get()
                        ->values();

                    foreach ($lockedClasses as $lockedClass) {
                        if (! $forceOverload && $lockedClass->maximum_slots > 0) {
                            $enrolledCount = ClassEnrollment::query()
                                ->where('class_id', $lockedClass->id)
                                ->where('student_id', '!=', $student->id)
                                ->where('status', true)
                                ->count();
                            if ($enrolledCount >= $lockedClass->maximum_slots) {
                                throw new RuntimeException(sprintf(
                                    'Section %s (%s) is at full capacity (%d/%d). Enable force overload to override.',
                                    (string) $lockedClass->section,
                                    (string) $lockedClass->subject_code,
                                    $enrolledCount,
                                    (int) $lockedClass->maximum_slots,
                                ));
                            }
                        }
                    }

                    if (! $overrideScheduleConflicts && $lockedClasses->count() > 1) {
                        $conflictService = app(ScheduleConflictService::class);
                        $classCount = $lockedClasses->count();
                        for ($i = 0; $i < $classCount; $i++) {
                            for ($j = $i + 1; $j < $classCount; $j++) {
                                /** @var Classes $classA */
                                $classA = $lockedClasses[$i];
                                /** @var Classes $classB */
                                $classB = $lockedClasses[$j];
                                if ($conflictService->hasScheduleConflict($classA, $classB)) {
                                    throw new RuntimeException(sprintf(
                                        'Schedule conflict detected between %s (%s) and %s (%s).',
                                        (string) $classA->subject_code,
                                        (string) $classA->section,
                                        (string) $classB->subject_code,
                                        (string) $classB->section,
                                    ));
                                }
                            }
                        }
                    }
                }

                $discountPct = (float) ($validated['discount'] ?? 0);
                $discountId = ! empty($validated['discount_id']) ? (int) $validated['discount_id'] : null;
                if ($discountId !== null && Schema::hasTable('enrollment_discounts')) {
                    $dModel = EnrollmentDiscount::query()->find($discountId);
                    if ($dModel instanceof EnrollmentDiscount) {
                        $discountPct = (float) $dModel->percentage;
                    }
                }

                $miscFee = isset($validated['miscellaneous_fee'])
                    ? (float) $validated['miscellaneous_fee']
                    : (float) ($feeConfig['miscellaneous_fee_override'] ?? $student->Course?->getMiscellaneousFee() ?? EnrollmentFeeCalculator::Defaults['miscellaneous_fee_fallback']);
                $downpayment = isset($validated['downpayment']) ? (float) $validated['downpayment'] : 0.0;

                $classAssignments = collect($normalizedSubjects)
                    ->filter(static fn (array $s): bool => ! empty($s['class_id']))
                    ->map(static fn (array $s): array => ['subject_id' => (int) $s['subject_id'], 'class_id' => (int) $s['class_id']])
                    ->values()
                    ->all();

                $submission = new EnrollmentSubmissionData(
                    enrollmentAttributes: [
                        'student_id' => $student->id,
                        'course_id' => $courseId,
                        'status' => $status,
                        'semester' => $semester,
                        'academic_year' => $academicYear,
                        'school_year' => $schoolYear,
                        'downpayment' => $downpayment,
                        'remarks' => $validated['remarks'] ?? null,
                        'school_id' => $schoolId,
                    ],
                    subjects: $normalizedSubjects,
                    classAssignments: $classAssignments,
                    additionalFees: $additionalFees,
                    billingOverrides: [
                        'discount_percentage' => $discountPct,
                        'discount_id' => $discountId,
                        'miscellaneous_fee' => $miscFee,
                        'downpayment' => $downpayment,
                    ],
                    channel: 'administrator',
                    idempotencyKey: (string) Str::uuid(),
                    actor: $admin,
                    facts: ['force_overload' => $forceOverload],
                );

                return $this->workflowCoordinator->submit(
                    $submission,
                    function (StudentEnrollment $legacyEnrollment) use (
                        $normalizedSubjects,
                        $additionalFees,
                        $student,
                        $academicYear,
                        $schoolYear,
                        $semester,
                        $discountPct,
                        $discountId,
                        $miscFee,
                        $downpayment,
                        $validated
                    ): void {
                        $classIds = collect($normalizedSubjects)->pluck('class_id')->filter()->unique();
                        $classesById = $classIds->isNotEmpty()
                            ? Classes::query()->whereIn('id', $classIds)->get()->keyBy('id')
                            : collect();

                        foreach ($normalizedSubjects as $sData) {
                            $cId = $sData['class_id'];
                            $cModel = $cId ? $classesById->get($cId) : null;
                            $legacyEnrollment->subjectsEnrolled()->create([
                                'subject_id' => $sData['subject_id'],
                                'class_id' => $cId,
                                'section' => $cModel instanceof Classes ? $cModel->section : null,
                                'is_modular' => $sData['is_modular'],
                                'exclude_from_tuition' => $sData['exclude_from_tuition'],
                                'lecture_fee' => $sData['lecture_fee'],
                                'laboratory_fee' => $sData['laboratory_fee'],
                                'enrolled_lecture_units' => $sData['enrolled_lecture_units'],
                                'enrolled_laboratory_units' => $sData['enrolled_laboratory_units'],
                                'student_id' => $student->id,
                                'academic_year' => $academicYear,
                                'school_year' => $schoolYear,
                                'semester' => $semester,
                            ]);

                            if ($cId) {
                                $ce = ClassEnrollment::query()->withTrashed()->firstOrNew([
                                    'student_id' => $student->id,
                                    'class_id' => $cId,
                                ]);
                                if ($ce->trashed()) {
                                    $ce->restore();
                                }
                                $ce->status = true;
                                $ce->save();
                            }
                        }

                        foreach ($additionalFees as $fee) {
                            $legacyEnrollment->additionalFees()->create([
                                'fee_name' => $fee['fee_name'],
                                'amount' => $fee['amount'],
                            ]);
                        }

                        if ($normalizedSubjects !== []) {
                            $this->enrollmentService->createStudentTuition($legacyEnrollment, [
                                'subjectsEnrolled' => $normalizedSubjects,
                                'discount' => $discountPct,
                                'discount_id' => $discountId,
                                'miscellaneous_fee' => $miscFee,
                                'downpayment' => $downpayment,
                                'additionalFees' => $additionalFees,
                            ]);
                        } elseif (isset($validated['overall_tuition']) || $downpayment > 0) {
                            $total = max((float) ($validated['overall_tuition'] ?? 0), $downpayment);
                            StudentTuition::query()->create([
                                'enrollment_id' => $legacyEnrollment->id,
                                'student_id' => $student->id,
                                'school_year' => $schoolYear,
                                'semester' => $semester,
                                'academic_year' => $academicYear,
                                'total_tuition' => $total,
                                'overall_tuition' => $total,
                                'downpayment' => $downpayment,
                                'paid' => 0.0,
                                'total_balance' => $total,
                                'status' => 'unpaid',
                            ]);
                        }
                    },
                );
            });
        } catch (AuthorizationException $e) {
            return $this->forbidden($e->getMessage());
        } catch (EnrollmentTransitionException|RuntimeException $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        }

        $enrollment->load(['student', 'course', 'studentTuition.installments', 'additionalFees', 'requirements', 'resources', 'policySnapshot', 'subjectsEnrolled.subject', 'subjectsEnrolled.class', 'workflowEvents']);

        return response()->json([
            'message' => "Enrollment created for {$student->full_name}.",
            'data' => $this->serializeDetail($enrollment, $admin),
        ], 201);
    }

    // --- Authentic Workflow Transitions, Cashier Verification, Undo, Cancel, Reopen ---

    public function transition(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Registrar or administrative permissions are required to transition enrollments.');
        }

        $validated = $request->validate([
            'transition_key' => ['nullable', 'string', 'max:255'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
        ]);

        $idempotencyKey = (string) ($validated['idempotency_key'] ?? $request->header('Idempotency-Key') ?: Str::uuid());
        $payload = [];
        $reason = mb_trim((string) ($validated['reason'] ?? $validated['remarks'] ?? ''));
        if ($reason !== '') {
            $payload['reason'] = $reason;
        }

        try {
            $result = $this->workflowCoordinator->transition(
                $enrollment,
                $admin,
                $validated['transition_key'] ?? null,
                $payload,
                $idempotencyKey,
            );

            $enrollment->refresh()->load(['student', 'course', 'studentTuition', 'additionalFees', 'requirements', 'policySnapshot', 'subjectsEnrolled.subject', 'subjectsEnrolled.class', 'workflowEvents']);

            return response()->json([
                'message' => $result->message ?: "Enrollment moved to {$enrollment->status}.",
                'data' => $this->serializeDetail($enrollment, $admin),
            ]);
        } catch (AuthorizationException $e) {
            return $this->forbidden($e->getMessage());
        } catch (EnrollmentTransitionException|RuntimeException $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        }
    }

    public function advance(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        return $this->transition($request, $enrollment);
    }

    public function verifyPayment(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $admin = $this->requireFinanceOrAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Cashier, finance, or administrator permissions are required to verify enrollment payments.');
        }

        $withoutReceipt = $request->boolean('without_receipt', false);

        $validated = $request->validate([
            'without_receipt' => ['sometimes', 'boolean'],
            'invoicenumber' => ['nullable', 'string', 'max:255'],
            'invoice_number' => ['nullable', 'string', 'max:255'],
            'payment_method' => ['nullable', 'string', 'max:64'],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:9999999.99'],
            'settlements' => ['nullable', 'array'],
            'settlements.registration_fee' => ['nullable', 'numeric', 'min:0'],
            'settlements.tuition_fee' => ['nullable', 'numeric', 'min:0'],
            'settlements.miscelanous_fee' => ['nullable', 'numeric', 'min:0'],
            'settlements.others' => ['nullable', 'numeric', 'min:0'],
            'separate_fee_transactions' => ['nullable', 'array'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'transition_key' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
        ]);

        $invoiceNumber = mb_trim((string) ($validated['invoicenumber'] ?? $validated['invoice_number'] ?? ''));
        $reason = mb_trim((string) ($validated['reason'] ?? $validated['remarks'] ?? ''));
        $paymentMethod = (string) ($validated['payment_method'] ?? PaymentMethod::Cash->value);

        $settlements = is_array($validated['settlements'] ?? null)
            ? [
                'registration_fee' => (float) ($validated['settlements']['registration_fee'] ?? 0),
                'tuition_fee' => (float) ($validated['settlements']['tuition_fee'] ?? 0),
                'miscelanous_fee' => (float) ($validated['settlements']['miscelanous_fee'] ?? 0),
                'others' => (float) ($validated['settlements']['others'] ?? 0),
            ]
            : [
                'registration_fee' => 0.0,
                'tuition_fee' => (float) ($validated['amount'] ?? 0),
                'miscelanous_fee' => 0.0,
                'others' => 0.0,
            ];

        if (! $withoutReceipt && $invoiceNumber === '' && $enrollment->workflow_runtime === StudentEnrollment::WorkflowRuntimeLegacy) {
            return response()->json(['error' => true, 'message' => 'Official Receipt / Invoice number is required.'], 422);
        }

        if ($withoutReceipt && $reason === '') {
            return response()->json(['error' => true, 'message' => 'A reason is required for payment verification without a receipt.'], 422);
        }

        $payload = [
            'without_receipt' => $withoutReceipt,
            'invoicenumber' => $invoiceNumber !== '' ? $invoiceNumber : null,
            'payment_method' => $paymentMethod,
            'settlements' => $settlements,
            'reason' => $reason !== '' ? $reason : null,
            'remarks' => $reason !== '' ? $reason : null,
        ];

        foreach ((array) ($validated['separate_fee_transactions'] ?? []) as $feeId => $txNo) {
            $payload["separate_fee_{$feeId}_transaction"] = (string) $txNo;
        }

        $idempotencyKey = (string) ($validated['idempotency_key'] ?? $request->header('Idempotency-Key') ?: Str::uuid());

        try {
            $result = $this->workflowCoordinator->verifyPayment(
                $enrollment,
                $admin,
                $payload,
                $idempotencyKey,
                $validated['transition_key'] ?? null,
            );

            $enrollment->refresh()->load(['student', 'course', 'studentTuition', 'additionalFees', 'requirements', 'policySnapshot', 'subjectsEnrolled.subject', 'subjectsEnrolled.class', 'workflowEvents']);

            return response()->json([
                'message' => $result->message ?: "Cashier verification completed ({$enrollment->status}).",
                'data' => $this->serializeDetail($enrollment, $admin),
            ]);
        } catch (AuthorizationException $e) {
            return $this->forbidden($e->getMessage());
        } catch (EnrollmentTransitionException|RuntimeException $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        }
    }

    public function undoAcademic(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $reason = mb_trim((string) $request->input('reason', 'Academic verification correction.')) ?: 'Academic verification correction.';

        try {
            $this->workflowCoordinator->undoAcademicVerification($enrollment, $admin, $reason);
            $enrollment->refresh()->load(['student', 'course', 'studentTuition', 'additionalFees', 'requirements', 'policySnapshot', 'subjectsEnrolled.subject', 'subjectsEnrolled.class', 'workflowEvents']);

            return response()->json([
                'message' => 'Department / academic verification undone.',
                'data' => $this->serializeDetail($enrollment, $admin),
            ]);
        } catch (AuthorizationException $e) {
            return $this->forbidden($e->getMessage());
        } catch (EnrollmentTransitionException|RuntimeException $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        }
    }

    public function undoCashier(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $admin = $this->requireFinanceOrAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $reason = mb_trim((string) $request->input('reason', 'Cashier verification correction.')) ?: 'Cashier verification correction.';

        try {
            $this->workflowCoordinator->reopen($enrollment, $admin, null, $reason);
            $enrollment->refresh()->load(['student', 'course', 'studentTuition', 'additionalFees', 'requirements', 'policySnapshot', 'subjectsEnrolled.subject', 'subjectsEnrolled.class', 'workflowEvents']);

            return response()->json([
                'message' => 'Cashier verification undone.',
                'data' => $this->serializeDetail($enrollment, $admin),
            ]);
        } catch (AuthorizationException $e) {
            return $this->forbidden($e->getMessage());
        } catch (EnrollmentTransitionException|RuntimeException $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        }
    }

    public function cancel(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Registrar or administrative permissions are required to cancel enrollments.');
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
            'acknowledge_outstanding_payments' => ['sometimes', 'boolean'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
        ]);

        $idempotencyKey = (string) ($validated['idempotency_key'] ?? $request->header('Idempotency-Key') ?: Str::uuid());

        try {
            $result = $this->workflowCoordinator->cancel(
                $enrollment,
                $admin,
                (string) $validated['reason'],
                $idempotencyKey,
                (bool) ($validated['acknowledge_outstanding_payments'] ?? false),
            );

            $enrollment->refresh()->load(['student', 'course', 'studentTuition', 'additionalFees', 'requirements', 'policySnapshot', 'subjectsEnrolled.subject', 'subjectsEnrolled.class', 'workflowEvents']);

            return response()->json([
                'message' => $result->message ?: 'Enrollment cancelled.',
                'data' => $this->serializeDetail($enrollment, $admin),
            ]);
        } catch (AuthorizationException $e) {
            return $this->forbidden($e->getMessage());
        } catch (EnrollmentTransitionException|RuntimeException $e) {
            $needsAck = str_contains(mb_strtolower($e->getMessage()), 'recorded payment');

            return response()->json([
                'error' => true,
                'message' => $e->getMessage(),
                'requires_payment_acknowledgment' => $needsAck,
            ], 422);
        }
    }

    public function reopen(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Registrar or administrative permissions are required to reopen enrollments.');
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:2000'],
            'target_step_key' => ['nullable', 'string', 'max:100'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
        ]);

        $reason = mb_trim((string) ($validated['reason'] ?? '')) ?: 'Reopened via KoAkademy Desktop.';
        $idempotencyKey = (string) ($validated['idempotency_key'] ?? $request->header('Idempotency-Key') ?: Str::uuid());

        try {
            $result = $this->workflowCoordinator->reopen(
                $enrollment,
                $admin,
                $validated['target_step_key'] ?? null,
                $reason,
                $idempotencyKey,
            );

            $enrollment->refresh()->load(['student', 'course', 'studentTuition', 'additionalFees', 'requirements', 'policySnapshot', 'subjectsEnrolled.subject', 'subjectsEnrolled.class', 'workflowEvents']);

            return response()->json([
                'message' => $result->message ?: 'Enrollment reopened.',
                'data' => $this->serializeDetail($enrollment, $admin),
            ]);
        } catch (AuthorizationException $e) {
            return $this->forbidden($e->getMessage());
        } catch (EnrollmentTransitionException|RuntimeException $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        }
    }

    // --- Requirements Checklist & Holds Management ---

    public function reviewRequirement(Request $request, StudentEnrollment $enrollment, EnrollmentRequirement $requirement): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        if ((int) $requirement->student_enrollment_id !== (int) $enrollment->id) {
            return response()->json(['error' => true, 'message' => 'Requirement does not belong to this enrollment.'], 404);
        }

        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in(['verify', 'waive', 'reset'])],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $reason = mb_trim((string) ($validated['reason'] ?? ''));

        try {
            match ($validated['action']) {
                'verify' => $this->workflowCoordinator->verifyRequirement($requirement, $admin),
                'waive' => $this->workflowCoordinator->waiveRequirement($requirement, $admin, $reason !== '' ? $reason : 'Waived via KoAkademy Desktop'),
                'reset' => $this->workflowCoordinator->resetRequirement($requirement, $admin, $reason !== '' ? $reason : 'Reset via KoAkademy Desktop'),
            };

            $enrollment->refresh()->load(['student', 'course', 'studentTuition', 'additionalFees', 'requirements', 'policySnapshot', 'subjectsEnrolled.subject', 'subjectsEnrolled.class', 'workflowEvents']);

            return response()->json([
                'message' => 'Requirement updated.',
                'data' => $this->serializeDetail($enrollment, $admin),
            ]);
        } catch (AuthorizationException $e) {
            return $this->forbidden($e->getMessage());
        } catch (EnrollmentTransitionException|RuntimeException $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        }
    }

    public function placeHold(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $student = $enrollment->student;
        if (! $student instanceof Student || ! $student->exists) {
            return response()->json(['error' => true, 'message' => 'Associated student not found.'], 404);
        }

        $validated = $request->validate([
            'office' => ['required', 'string', 'max:64'],
            'severity' => ['required', 'string', Rule::in([StudentHold::SeverityBlocking, StudentHold::SeverityWarning])],
            'title' => ['required', 'string', 'max:180'],
            'reason' => ['required', 'string', 'max:1000'],
            'blocks_enrollment' => ['sometimes', 'boolean'],
            'blocks_add_drop' => ['sometimes', 'boolean'],
            'blocks_grade_release' => ['sometimes', 'boolean'],
        ]);

        $this->holdService->placeHold($student, $validated, $admin);
        $enrollment->refresh()->load(['student', 'course', 'studentTuition', 'additionalFees', 'requirements', 'policySnapshot', 'subjectsEnrolled.subject', 'subjectsEnrolled.class', 'workflowEvents']);

        return response()->json([
            'message' => 'Hold placed on student record.',
            'data' => $this->serializeDetail($enrollment, $admin),
        ], 201);
    }

    public function releaseHold(Request $request, StudentEnrollment $enrollment, StudentHold $hold): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        if ((int) $hold->student_id !== (int) $enrollment->student_id) {
            return response()->json(['error' => true, 'message' => 'Hold does not belong to this student.'], 404);
        }

        try {
            $notes = mb_trim((string) $request->input('notes', 'Released via KoAkademy Desktop'));
            $this->holdService->releaseHold($hold, $admin, $notes);
            $enrollment->refresh()->load(['student', 'course', 'studentTuition', 'additionalFees', 'requirements', 'policySnapshot', 'subjectsEnrolled.subject', 'subjectsEnrolled.class', 'workflowEvents']);

            return response()->json([
                'message' => 'Hold released.',
                'data' => $this->serializeDetail($enrollment, $admin),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        }
    }

    public function overrideHold(Request $request, StudentEnrollment $enrollment, StudentHold $hold): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        if ((int) $hold->student_id !== (int) $enrollment->student_id) {
            return response()->json(['error' => true, 'message' => 'Hold does not belong to this student.'], 404);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        try {
            $this->holdService->overrideHold($hold, $admin, (string) $validated['reason']);
            $enrollment->refresh()->load(['student', 'course', 'studentTuition', 'additionalFees', 'requirements', 'policySnapshot', 'subjectsEnrolled.subject', 'subjectsEnrolled.class', 'workflowEvents']);

            return response()->json([
                'message' => 'Hold overridden with audit reason.',
                'data' => $this->serializeDetail($enrollment, $admin),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        }
    }

    public function resendAssessment(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        try {
            $result = $this->enrollmentService->resendAssessmentNotification($enrollment);
            $ok = (bool) ($result['success'] ?? true);

            return response()->json([
                'message' => (string) ($result['message'] ?? 'Assessment notification queued for delivery.'),
            ], $ok ? 200 : 422);
        } catch (Throwable $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        }
    }

    public function destroy(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Registrar or administrative permissions are required to archive enrollments.');
        }

        $enrollment->delete();

        return response()->json([
            'message' => 'Enrollment moved to trash.',
        ]);
    }

    public function restore(Request $request, int $enrollmentId): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Registrar or administrative permissions are required to restore enrollments.');
        }

        $enrollment = StudentEnrollment::query()->withTrashed()->find($enrollmentId);
        if (! $enrollment instanceof StudentEnrollment) {
            return response()->json(['error' => true, 'message' => 'Enrollment record not found.'], 404);
        }

        if ($enrollment->trashed()) {
            $enrollment->restore();
        }

        return response()->json([
            'message' => 'Enrollment restored from trash.',
        ]);
    }

    public function bulkAction(Request $request): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Registrar or administrative permissions are required for bulk enrollment actions.');
        }

        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in(['advance', 'cancel', 'delete', 'restore'])],
            'enrollment_ids' => ['required', 'array', 'min:1', 'max:100'],
            'enrollment_ids.*' => ['integer'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $action = (string) $validated['action'];
        $ids = array_values(array_unique(array_map('intval', $validated['enrollment_ids'])));
        $affected = 0;

        if ($action === 'restore') {
            $affected = StudentEnrollment::query()->onlyTrashed()->whereIn('id', $ids)->restore();
        } else {
            $records = StudentEnrollment::query()->whereIn('id', $ids)->get();
            foreach ($records as $enr) {
                try {
                    if ($action === 'advance') {
                        if ($this->isCancelled($enr)) {
                            continue;
                        }
                        $this->workflowCoordinator->transition($enr, $admin, null);
                        $affected++;
                    } elseif ($action === 'cancel') {
                        $reason = mb_trim((string) ($validated['reason'] ?? '')) ?: 'Bulk cancelled via KoAkademy Desktop.';
                        $this->workflowCoordinator->cancel($enr, $admin, $reason);
                        $affected++;
                    } elseif ($action === 'delete') {
                        $enr->delete();
                        $affected++;
                    }
                } catch (Throwable) {
                    continue;
                }
            }
        }

        return response()->json([
            'message' => match ($action) {
                'advance' => "Advanced {$affected} enrollment(s) to the next stage.",
                'cancel' => "Cancelled {$affected} enrollment(s).",
                'delete' => "Moved {$affected} enrollment(s) to trash.",
                'restore' => "Restored {$affected} enrollment(s).",
                default => "Updated {$affected} enrollment(s).",
            },
            'affected' => $affected,
        ]);
    }

    // --- Serialization & Domain Helpers ---

    /**
     * @return array<string, mixed>
     */
    private function resolveStudentFeeConfiguration(Student $student, string $schoolYear, int $semester, User $actor): array
    {
        $policyConfig = [];
        if (Feature::active(DynamicEnrollmentPolicies::class)) {
            try {
                $ctx = new EnrollmentContext(
                    schoolId: $student->school_id !== null ? (int) $student->school_id : null,
                    studentType: $student->student_type instanceof BackedEnum ? (string) $student->student_type->value : (is_string($student->student_type) ? $student->student_type : null),
                    courseId: $student->course_id !== null ? (int) $student->course_id : null,
                    schoolYear: $schoolYear,
                    semester: $semester,
                    yearLevel: (int) ($student->academic_year ?? 1),
                    channel: 'administrator',
                    student: $student,
                    actor: $actor,
                );
                $policyConfig = data_get($this->policyResolver->resolve($ctx)->configuration, 'billing.configuration', []);
            } catch (Throwable) {
                $policyConfig = [];
            }
        }

        return array_merge(
            EnrollmentFeeCalculator::Defaults,
            is_array($policyConfig) ? array_filter($policyConfig, static fn (mixed $v): bool => $v !== null) : [],
            [
                'course_lecture_rate_per_unit' => data_get($policyConfig, 'course_lecture_rate_per_unit') ?? (float) ($student->Course?->lec_per_unit ?? 0),
                'course_laboratory_rate_per_unit' => data_get($policyConfig, 'course_laboratory_rate_per_unit') ?? (float) ($student->Course?->lab_per_unit ?? 0),
            ],
        );
    }

    /**
     * @return list<array{key: string, status: string, label: string, color: string, is_completion: bool}>
     */
    private function resolvePipelineSteps(): array
    {
        $rawSteps = $this->pipeline->getSteps();
        $steps = [];
        $seen = [];

        foreach ($rawSteps as $idx => $step) {
            $status = (string) ($step['status'] ?? '');
            if ($status === '' || isset($seen[$status])) {
                continue;
            }
            $seen[$status] = true;
            $isCompletion = (bool) ($step['is_completion'] ?? ($idx === count($rawSteps) - 1));
            $steps[] = [
                'key' => (string) ($step['key'] ?? 'step_'.$idx),
                'status' => $status,
                'label' => (string) ($step['label'] ?? $status),
                'color' => (string) ($step['color'] ?? ($isCompletion ? 'green' : ($idx === 0 ? 'amber' : 'blue'))),
                'is_completion' => $isCompletion,
            ];
        }

        if ($steps === []) {
            return [
                ['key' => 'pending', 'status' => 'Pending', 'label' => 'Pending', 'color' => 'amber', 'is_completion' => false],
                ['key' => 'verified', 'status' => 'Verified', 'label' => 'Verified', 'color' => 'blue', 'is_completion' => false],
                ['key' => 'enrolled', 'status' => 'Enrolled', 'label' => 'Enrolled', 'color' => 'green', 'is_completion' => true],
            ];
        }

        return $steps;
    }

    /**
     * @param  list<array{key: string, status: string, label: string, color: string, is_completion: bool}>  $steps
     * @return list<string>
     */
    private function resolveCompletionStatuses(array $steps): array
    {
        $list = ['Enrolled', 'Completed', $this->pipeline->getCashierVerifiedStatus()];
        foreach ($steps as $step) {
            if ($step['is_completion']) {
                $list[] = $step['status'];
            }
        }

        return array_values(array_unique(array_filter($list, static fn (string $v): bool => $v !== '')));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function resolveAllowedTransitions(StudentEnrollment $enr, User $actor): array
    {
        if ($enr->trashed() || $this->isCancelled($enr)) {
            return [];
        }

        if ($enr->workflow_runtime === StudentEnrollment::WorkflowRuntimePolicyV1 && $enr->policySnapshot !== null) {
            $steps = collect(data_get($enr->policySnapshot->configuration, 'workflow.steps', []));
            $available = $this->transitionEngine->availableTransitions($enr, $actor);

            return collect($available)->map(static function (array $transition) use ($steps): array {
                $target = $steps->firstWhere('key', $transition['to'] ?? null);
                $handlers = is_array($target) ? collect($target['actions'] ?? [])->pluck('handler') : collect();
                $needsPayment = $handlers->contains('enrollment.verify_payment');
                $actionType = match (true) {
                    $needsPayment => 'cashier_verification',
                    $handlers->contains('enrollment.verify_academic') => 'department_verification',
                    default => 'standard',
                };
                $toStatus = is_array($target)
                    ? (string) ($target['status'] ?? $target['label'] ?? $target['key'])
                    : (string) ($transition['to'] ?? '');

                return [
                    'key' => (string) $transition['key'],
                    'label' => (string) ($transition['label'] ?? $toStatus),
                    'to' => (string) ($transition['to'] ?? ''),
                    'to_status' => $toStatus,
                    'action_type' => $actionType,
                    'requires_reason' => (bool) ($transition['requires_reason'] ?? false),
                    'needs_payment' => $needsPayment,
                ];
            })->values()->all();
        }

        $nextStep = $this->pipeline->getNextStep($enr->status);
        if ($nextStep === null || ! $this->pipeline->canUserPerformStep($actor, $nextStep)) {
            return [];
        }

        $actionType = (string) ($nextStep['action_type'] ?? 'standard');
        $needsPayment = $actionType === 'cashier_verification';

        return [[
            'key' => (string) ($nextStep['key'] ?? 'advance'),
            'label' => $needsPayment
                ? 'Cashier Verify'
                : (string) ($nextStep['label'] ?? $nextStep['status'] ?? 'Advance'),
            'to' => (string) ($nextStep['key'] ?? ''),
            'to_status' => (string) ($nextStep['status'] ?? ''),
            'action_type' => $actionType,
            'requires_reason' => false,
            'needs_payment' => $needsPayment,
        ]];
    }

    /**
     * @param  list<string>  $completionStatuses
     */
    private function isCompletedStatus(?string $status, array $completionStatuses): bool
    {
        foreach ($completionStatuses as $target) {
            if (strcasecmp((string) $status, $target) === 0) {
                return true;
            }
        }

        return false;
    }

    private function isCancelled(StudentEnrollment $enr): bool
    {
        return in_array(mb_strtolower((string) ($enr->terminal_outcome ?? '')), ['cancelled', 'rejected'], true);
    }

    private function resolveBalance(StudentEnrollment $enr): float
    {
        if (! $enr->studentTuition instanceof StudentTuition) {
            return 0.0;
        }

        return max(0.0, (float) $this->billing->balanceDue($enr->studentTuition));
    }

    /**
     * @param  list<array{key: string, status: string, label: string, color: string, is_completion: bool}>  $steps
     * @param  list<string>  $completionStatuses
     * @return array<string, mixed>
     */
    private function serializeListRow(
        StudentEnrollment $enr,
        User $actor,
        array $steps,
        array $completionStatuses,
        int $activeHoldsCount,
    ): array {
        $tuition = $enr->studentTuition;
        $overall = $tuition instanceof StudentTuition ? (float) ($tuition->overall_tuition ?? $tuition->total_tuition ?? 0) : 0.0;
        $balance = $this->resolveBalance($enr);
        $paid = max(0.0, $overall - $balance);
        $transitions = $this->resolveAllowedTransitions($enr, $actor);
        $primary = $transitions[0] ?? null;

        return [
            'id' => (string) $enr->id,
            'student_record_id' => (string) $enr->student_id,
            'student_name' => (string) ($enr->student?->full_name ?? 'Student #'.$enr->student_id),
            'student_id' => (string) ($enr->student?->student_id ?? $enr->student_id),
            'email' => (string) ($enr->student?->email ?? ''),
            'program' => (string) ($enr->course?->code ?? 'Program'),
            'program_title' => (string) ($enr->course?->title ?? $enr->course?->code ?? 'Program'),
            'course_id' => $enr->course_id ? (string) $enr->course_id : '',
            'school_year' => (string) ($enr->school_year ?? ''),
            'semester' => (int) ($enr->semester ?? 1),
            'year_level' => (int) ($enr->academic_year ?? 1),
            'status' => (string) ($enr->status ?? 'Pending'),
            'workflow_runtime' => (string) ($enr->workflow_runtime ?? StudentEnrollment::WorkflowRuntimeLegacy),
            'current_step_key' => (string) ($enr->current_step_key ?? ''),
            'terminal_outcome' => (string) ($enr->terminal_outcome ?? ''),
            'is_cancelled' => $this->isCancelled($enr),
            'is_trashed' => $enr->trashed(),
            'is_completed' => $enr->terminal_outcome === 'completed' || $this->isCompletedStatus($enr->status, $completionStatuses),
            'allows_no_receipt_transition' => $enr->allowsConfiguredNoReceiptTransition(),
            'overall_tuition' => round($overall, 2),
            'total_paid' => round($paid, 2),
            'balance' => round($balance, 2),
            'downpayment' => round((float) ($enr->downpayment ?? 0), 2),
            'subjects_count' => (int) ($enr->subjects_enrolled_count ?? 0),
            'active_holds_count' => $activeHoldsCount,
            'next_stage_status' => (string) ($primary['to_status'] ?? ''),
            'next_stage_label' => (string) ($primary['label'] ?? ''),
            'allowed_transitions' => $transitions,
            'remarks' => (string) ($enr->remarks ?? ''),
            'created_at' => $enr->created_at?->diffForHumans() ?? 'Recently',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeDetail(StudentEnrollment $enr, User $actor): array
    {
        $isPolicyRuntime = $enr->workflow_runtime === StudentEnrollment::WorkflowRuntimePolicyV1 && $enr->policySnapshot !== null;
        if ($isPolicyRuntime) {
            $projected = $this->pipeline->getConfigurationFor($enr);
            $steps = collect($projected['steps'] ?? [])->map(static fn (array $step): array => [
                'key' => (string) ($step['key'] ?? ''),
                'status' => (string) ($step['status'] ?? ''),
                'label' => (string) ($step['label'] ?? $step['status'] ?? ''),
                'color' => (string) ($step['color'] ?? 'blue'),
                'is_completion' => ($projected['completion_step_key'] ?? null) === ($step['key'] ?? null),
            ])->values()->all();
        } else {
            $steps = $this->resolvePipelineSteps();
        }

        $completionStatuses = $this->resolveCompletionStatuses($steps);
        $transitions = $this->resolveAllowedTransitions($enr, $actor);
        $primary = $transitions[0] ?? null;

        $activeClassEnrollments = $enr->student instanceof Student && $enr->student->exists
            ? $enr->student->classEnrollments()
                ->with(['class'])
                ->where('status', true)
                ->whereHas('class', static function ($query) use ($enr): void {
                    $query->where('school_year', $enr->school_year)
                        ->where('semester', $enr->semester);
                })
                ->get()
            : collect();

        $enrolledClassIds = $activeClassEnrollments->pluck('class_id')->all();
        $enrolledSubjectCodes = $activeClassEnrollments
            ->pluck('class.subject_code')
            ->filter()
            ->flatMap(static fn ($code): array => array_map(trim(...), explode(',', (string) $code)))
            ->map(static fn (string $code): string => mb_strtolower($code))
            ->unique()
            ->all();

        $missingClassesCount = 0;
        $subjects = $enr->subjectsEnrolled
            ->map(function (SubjectEnrollment $se) use ($enrolledClassIds, $enrolledSubjectCodes, &$missingClassesCount): array {
                $code = (string) ($se->subject?->code ?? $se->external_subject_code ?? 'SUBJ');
                $hasSeat = ($se->class_id !== null && in_array($se->class_id, $enrolledClassIds, true))
                    || in_array(mb_strtolower(mb_trim($code)), $enrolledSubjectCodes, true);
                if (! $hasSeat) {
                    $missingClassesCount++;
                }

                $classModel = $se->class;
                $instructor = filled($se->instructor)
                    ? (string) $se->instructor
                    : (string) ($classModel?->Faculty?->full_name ?? 'TBA');
                $scheduleSummary = $classModel instanceof Classes ? ($this->formatClassScheduleSummary($classModel) ?: 'TBA') : 'TBA';
                $scheduleSlots = $classModel instanceof Classes ? $this->serializeClassSchedules($classModel) : [];

                return [
                    'id' => (string) $se->id,
                    'subject_id' => (string) ($se->subject_id ?? ''),
                    'class_id' => $se->class_id ? (string) $se->class_id : '',
                    'subject_code' => $code,
                    'subject_title' => (string) ($se->subject?->title ?? $se->external_subject_title ?? 'Subject'),
                    'units' => (float) ($se->subject?->units ?? (($se->subject?->lecture ?? 0) + ($se->subject?->laboratory ?? 0)) ?: 3),
                    'section' => (string) ($se->section ?? $classModel?->section ?? 'Unassigned'),
                    'instructor' => $instructor,
                    'has_class_seat' => $hasSeat,
                    'schedule' => $scheduleSummary,
                    'schedules' => $scheduleSlots,
                ];
            })
            ->values()
            ->all();

        $additionalFees = $enr->additionalFees
            ->map(static fn ($fee): array => [
                'id' => (string) $fee->id,
                'fee_name' => (string) $fee->fee_name,
                'amount' => round((float) $fee->amount, 2),
                'is_separate_transaction' => (bool) ($fee->is_separate_transaction ?? false),
                'transaction_number' => (string) ($fee->transaction_number ?? ''),
            ])
            ->values()
            ->all();

        $requirements = $enr->requirements
            ->map(static fn (EnrollmentRequirement $req): array => [
                'id' => (string) $req->id,
                'key' => (string) $req->requirement_key,
                'label' => (string) $req->label,
                'status' => (string) $req->status,
                'required' => (bool) $req->is_required,
                'verified_at' => $req->verified_at?->format('M j, Y') ?? '',
                'waived_at' => $req->waived_at?->format('M j, Y') ?? '',
                'has_document' => filled($req->evidence_path),
                'file_name' => filled($req->evidence_path) ? basename((string) $req->evidence_path) : '',
                'waiver_reason' => (string) ($req->waiver_reason ?? ''),
            ])
            ->values()
            ->all();

        $holds = $enr->student_id
            ? $this->holdService->allHoldsForStudent((int) $enr->student_id)
                ->map(fn (StudentHold $h): array => [
                    'id' => (string) $h->id,
                    'title' => (string) $h->title,
                    'office' => (string) $h->office,
                    'office_label' => $h->officeLabel(),
                    'severity' => (string) $h->severity,
                    'status' => (string) $h->status,
                    'reason' => (string) ($h->reason ?? ''),
                    'blocks_enrollment' => (bool) $h->blocks_enrollment,
                    'blocks_add_drop' => (bool) $h->blocks_add_drop,
                    'blocks_grade_release' => (bool) $h->blocks_grade_release,
                    'placed_by' => (string) ($h->placedBy?->name ?? 'Administrator'),
                    'override_reason' => (string) ($h->override_reason ?? ''),
                    'release_notes' => (string) ($h->release_notes ?? ''),
                ])
                ->values()
                ->all()
            : [];

        $enrollmentTransactions = $enr->enrollmentTransactions()->with('transaction')->latest()->limit(8)->get();
        $transactions = $enrollmentTransactions
            ->map(static function ($st): ?array {
                $tx = $st->transaction;
                if (! $tx) {
                    return null;
                }

                return [
                    'id' => (string) $tx->id,
                    'invoicenumber' => (string) ($tx->invoicenumber ?: $tx->transaction_number ?: '#'.$tx->id),
                    'payment_method' => (string) ($tx->payment_method ?? 'Cash'),
                    'description' => (string) ($tx->description ?? ''),
                    'status' => (string) ($tx->status ?? 'Settled'),
                    'amount' => round((float) ($st->amount ?? $tx->raw_total_amount ?? $tx->total_amount ?? 0), 2),
                    'date_label' => $tx->created_at instanceof Carbon ? $tx->created_at->format('M j, Y · g:i A') : '—',
                    'has_receipt' => true,
                ];
            })
            ->filter()
            ->values()
            ->all();

        // Build chronological audit timeline
        $timeline = collect();
        if ($enr->created_at !== null) {
            $timeline->push([
                'id' => 'created-'.$enr->id,
                'type' => 'created',
                'title' => 'Enrollment record created',
                'description' => sprintf('%s · SY %s (Sem %d)', $enr->course?->code ?? 'Program', (string) $enr->school_year, (int) $enr->semester),
                'timestamp' => $enr->created_at->toIso8601String(),
                'date_label' => $enr->created_at->format('M j, Y · g:i A'),
                'tone' => 'info',
            ]);
        }
        foreach ($enr->workflowEvents as $event) {
            $toLabel = $event->status ?: ($event->to_step_key ? Str::headline((string) $event->to_step_key) : Str::headline((string) $event->event_type));
            $timeline->push([
                'id' => 'wf-'.$event->id,
                'type' => 'workflow',
                'title' => match ($event->event_type) {
                    'cancelled' => 'Enrollment cancelled',
                    'reopened' => 'Enrollment reopened',
                    'requirement_verified' => 'Requirement verified',
                    'requirement_waived' => 'Requirement waived',
                    'requirement_reset' => 'Requirement reset',
                    default => "Moved to {$toLabel}",
                },
                'description' => (string) ($event->reason ?: ($event->from_step_key ? 'From '.Str::headline((string) $event->from_step_key) : 'Pipeline event recorded')),
                'timestamp' => $event->created_at?->toIso8601String() ?? '',
                'date_label' => $event->created_at?->format('M j, Y · g:i A') ?? '—',
                'tone' => $event->terminal_outcome === 'cancelled' || $event->event_type === 'transition_failed' ? 'danger' : 'success',
            ]);
        }
        foreach ($enrollmentTransactions as $st) {
            $tx = $st->transaction;
            if (! $tx) {
                continue;
            }
            $amt = (float) ($st->amount ?? $tx->raw_total_amount ?? $tx->total_amount ?? 0);
            $timeline->push([
                'id' => 'tx-'.$tx->id,
                'type' => 'payment',
                'title' => sprintf('Payment recorded (%s)', $tx->invoicenumber ?: $tx->transaction_number ?: '#'.$tx->id),
                'description' => '₱'.number_format($amt, 2).' · '.($tx->payment_method ?? 'Cash'),
                'timestamp' => $tx->created_at?->toIso8601String() ?? '',
                'date_label' => $tx->created_at?->format('M j, Y · g:i A') ?? '—',
                'tone' => 'success',
            ]);
        }
        if ($enr->deleted_at !== null) {
            $timeline->push([
                'id' => 'deleted-'.$enr->id,
                'type' => 'deleted',
                'title' => 'Moved to trash',
                'description' => 'Soft-deleted enrollment record.',
                'timestamp' => $enr->deleted_at->toIso8601String(),
                'date_label' => $enr->deleted_at->format('M j, Y · g:i A'),
                'tone' => 'danger',
            ]);
        }

        $sortedTimeline = $timeline
            ->sortByDesc(static fn (array $item): string => (string) ($item['timestamp'] ?? ''))
            ->values()
            ->take(15)
            ->all();

        $tuition = $enr->studentTuition;
        $overall = $tuition instanceof StudentTuition ? (float) ($tuition->overall_tuition ?? $tuition->total_tuition ?? 0) : 0.0;
        $balance = $this->resolveBalance($enr);
        $paid = max(0.0, $overall - $balance);
        $isCompleted = $enr->terminal_outcome === 'completed' || $this->isCompletedStatus($enr->status, $completionStatuses);

        $stageIndex = 0;
        foreach ($steps as $idx => $step) {
            if (strcasecmp($step['status'], (string) $enr->status) === 0) {
                $stageIndex = $idx;
                break;
            }
        }

        $canUndoAcademic = ! $enr->trashed()
            && ! $this->isCancelled($enr)
            && ! $isCompleted
            && ($this->pipeline->isDepartmentVerified($enr->status) || $stageIndex > 0);
        $canUndoCashier = ! $enr->trashed()
            && ! $this->isCancelled($enr)
            && $isCompleted;

        $assessmentResources = $enr->resources
            ->where('type', 'assessment')
            ->sortByDesc('id')
            ->map(static fn ($res): array => [
                'id' => (string) $res->id,
                'file_name' => basename((string) ($res->file_name ?: $res->file_path ?: 'assessment.pdf')),
                'created_at' => $res->created_at instanceof Carbon ? $res->created_at->format('M j, Y · g:i A') : '',
            ])
            ->values()
            ->all();

        $installments = ($tuition?->installments ?? collect())
            ->sortBy('sequence')
            ->map(static fn ($inst): array => [
                'term' => (string) ($inst->term ?? ''),
                'sequence' => (int) ($inst->sequence ?? 0),
                'percentage' => round((float) ($inst->percentage ?? 0), 2),
                'amount' => round((float) ($inst->amount ?? 0), 2),
            ])
            ->values()
            ->all();

        return [
            'id' => (string) $enr->id,
            'student_record_id' => (string) $enr->student_id,
            'student_name' => (string) ($enr->student?->full_name ?? 'Student #'.$enr->student_id),
            'student_id' => (string) ($enr->student?->student_id ?? $enr->student_id),
            'email' => (string) ($enr->student?->email ?? ''),
            'phone' => (string) ($enr->student?->phone ?? ''),
            'program' => (string) ($enr->course?->code ?? 'Program'),
            'program_title' => (string) ($enr->course?->title ?? $enr->course?->code ?? 'Program'),
            'course_id' => $enr->course_id ? (string) $enr->course_id : '',
            'school_year' => (string) ($enr->school_year ?? ''),
            'semester' => (int) ($enr->semester ?? 1),
            'year_level' => (int) ($enr->academic_year ?? 1),
            'status' => (string) ($enr->status ?? 'Pending'),
            'workflow_runtime' => (string) ($enr->workflow_runtime ?? StudentEnrollment::WorkflowRuntimeLegacy),
            'current_step_key' => (string) ($enr->current_step_key ?? ''),
            'terminal_outcome' => (string) ($enr->terminal_outcome ?? ''),
            'is_cancelled' => $this->isCancelled($enr),
            'is_trashed' => $enr->trashed(),
            'is_completed' => $isCompleted,
            'allows_no_receipt_transition' => $enr->allowsConfiguredNoReceiptTransition(),
            'can_undo_academic' => $canUndoAcademic,
            'can_undo_cashier' => $canUndoCashier,
            'stage_index' => $stageIndex,
            'stage_total' => count($steps),
            'next_stage_status' => (string) ($primary['to_status'] ?? ''),
            'next_stage_label' => (string) ($primary['label'] ?? ''),
            'allowed_transitions' => $transitions,
            'pipeline_steps' => $steps,
            'overall_tuition' => round($overall, 2),
            'total_paid' => round($paid, 2),
            'balance' => round($balance, 2),
            'downpayment' => round((float) ($enr->downpayment ?? 0), 2),
            'discount' => round((float) ($tuition?->discount ?? 0), 2),
            'missing_classes_count' => $missingClassesCount,
            'remarks' => (string) ($enr->remarks ?? ''),
            'created_at' => $enr->created_at?->diffForHumans() ?? 'Recently',
            'subjects' => $subjects,
            'additional_fees' => $additionalFees,
            'requirements' => $requirements,
            'active_holds' => $holds,
            'transactions' => $transactions,
            'timeline' => $sortedTimeline,
            'documents' => [
                'assessment_resources' => $assessmentResources,
                'can_download_cor' => $isCompleted && ! $this->isCancelled($enr) && ! $enr->trashed(),
                'can_download_registration_form' => ! $enr->trashed(),
                'can_download_grade_report' => ! $enr->trashed(),
            ],
            'installments' => $installments,
        ];
    }

    private function canManageTuitionFees(User $user): bool
    {
        if ($user->can('manage_tuition_fees')) {
            return true;
        }

        $role = $user->role instanceof UserRole ? $user->role : UserRole::tryFrom((string) $user->role);

        return in_array($role, [
            UserRole::Developer,
            UserRole::SuperAdmin,
            UserRole::Admin,
            UserRole::Registrar,
            UserRole::AssistantRegistrar,
            UserRole::Cashier,
            UserRole::AccountingOfficer,
            UserRole::BursarOfficer,
        ], true);
    }

    private function requireAdmin(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User && $user->canAccessAdminPortal() ? $user : null;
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
                UserRole::DepartmentHead,
                UserRole::Cashier,
                UserRole::Accounting,
            ], true)
        ) {
            return $user;
        }

        return null;
    }

    private function requireFinanceOrAdmin(Request $request): ?User
    {
        $user = $this->requireAdmin($request);
        if (! $user instanceof User) {
            return null;
        }

        if (
            ($user->role?->isAdministrative() ?? false)
            || in_array($user->role, [
                UserRole::Cashier,
                UserRole::Accounting,
                UserRole::Registrar,
                UserRole::AssistantRegistrar,
            ], true)
        ) {
            return $user;
        }

        return null;
    }

    private function formatClassScheduleSummary(Classes $class): string
    {
        $classDeliveryMode = ScheduleDelivery::canonicalize($class->delivery_mode);

        return $class->schedules
            ->map(static function ($s) use ($classDeliveryMode): string {
                $mode = ScheduleDelivery::canonicalize($s->delivery_mode ?? $classDeliveryMode);
                $location = ScheduleDelivery::isOnline($mode)
                    ? ' · '.ScheduleDelivery::shortLabel($mode)
                    : ($s->room ? ' ('.$s->room->name.')' : '');

                return sprintf('%s %s%s', mb_substr((string) $s->day_of_week, 0, 3), $s->time_range, $location);
            })
            ->implode(', ');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function serializeClassSchedules(Classes $class): array
    {
        $classDeliveryMode = ScheduleDelivery::canonicalize($class->delivery_mode);

        return $class->schedules
            ->map(static function ($s) use ($classDeliveryMode): array {
                $mode = ScheduleDelivery::canonicalize($s->delivery_mode ?? $classDeliveryMode);
                $startTime = $s->start_time instanceof DateTimeInterface
                    ? $s->start_time->format('H:i')
                    : (string) $s->start_time;
                $endTime = $s->end_time instanceof DateTimeInterface
                    ? $s->end_time->format('H:i')
                    : (string) $s->end_time;

                return [
                    'day' => (string) $s->day_of_week,
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                    'time_range' => (string) $s->time_range,
                    'room' => $s->room?->name ? (string) $s->room->name : null,
                    'delivery_mode' => $mode,
                    'delivery_label' => ScheduleDelivery::shortLabel($mode),
                    'is_online' => ScheduleDelivery::isOnline($mode),
                    'checks_time_conflicts' => $s->checksTimeConflicts(),
                ];
            })
            ->values()
            ->all();
    }

    private function forbidden(string $message = 'Administrator access required.'): JsonResponse
    {
        return response()->json(['error' => true, 'message' => $message], 403);
    }
}
