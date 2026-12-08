<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\PaymentMethod;
use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Finance\RecordFinancePayment;
use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentHold;
use App\Models\StudentTuition;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\EnrollmentBillingService;
use App\Services\EnrollmentPipelineService;
use App\Services\GeneralSettingsService;
use App\Services\TenantContext;
use App\Services\TransactionOriginResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class AdminEnrollmentManagementApiController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly GeneralSettingsService $settings,
        private readonly EnrollmentPipelineService $pipeline,
        private readonly EnrollmentBillingService $billing,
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

        // Analytics snapshot across current term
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

        // Filtered query
        $query = StudentEnrollment::query()
            ->when($isTrashedView, static fn ($b) => $b->onlyTrashed())
            ->when($schoolYear !== '', static fn ($b) => $b->where('school_year', $schoolYear))
            ->where('semester', $semester)
            ->with([
                'student:id,student_id,first_name,middle_name,last_name,email,phone',
                'course:id,code,title',
                'studentTuition',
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

        $studentIds = $paginator->getCollection()->pluck('student_id')->filter()->unique()->values()->all();
        $holdsByStudent = [];
        if ($studentIds !== [] && Schema::hasTable('student_holds')) {
            $holdsByStudent = StudentHold::query()
                ->whereIn('student_id', $studentIds)
                ->active()
                ->selectRaw('student_id, count(*) as cnt')
                ->groupBy('student_id')
                ->pluck('cnt', 'student_id')
                ->all();
        }

        $rows = $paginator->getCollection()
            ->map(fn (StudentEnrollment $enr): array => $this->serializeListRow(
                $enr,
                $steps,
                $completionStatuses,
                (int) ($holdsByStudent[$enr->student_id] ?? 0),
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

        return response()->json([
            'data' => [
                'school_year' => $this->settings->getCurrentSchoolYearString(),
                'semester' => $this->settings->getCurrentSemester(),
                'courses' => $courses,
                'students' => $students,
                'pipeline_steps' => $this->resolvePipelineSteps(),
                'payment_methods' => $paymentMethods,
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
                'studentTuition',
                'subjectsEnrolled.subject:id,code,title,units',
                'subjectsEnrolled.class:id,section,subject_code',
            ])
            ->find($enrollmentId);

        if (! $enrollment instanceof StudentEnrollment) {
            return response()->json(['error' => true, 'message' => 'Enrollment record not found.'], 404);
        }

        return response()->json([
            'data' => $this->serializeDetail($enrollment),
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
            'downpayment' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'overall_tuition' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var Student $student */
        $student = Student::query()->findOrFail((int) $validated['student_id']);
        $schoolYear = mb_trim((string) ($validated['school_year'] ?? '')) ?: $defaultSchoolYear;
        $semester = (int) ($validated['semester'] ?? $defaultSemester);
        $courseId = isset($validated['course_id']) ? (int) $validated['course_id'] : $student->course_id;
        $academicYear = (int) ($validated['academic_year'] ?? $student->academic_year ?? 1);
        $status = mb_trim((string) ($validated['status'] ?? '')) ?: $defaultStatus;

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
            return response()->json([
                'error' => true,
                'message' => "{$student->full_name} already has an active enrollment for SY {$schoolYear} (Sem {$semester}).",
            ], 422);
        }

        $enrollment = DB::transaction(function () use ($student, $courseId, $academicYear, $schoolYear, $semester, $status, $validated, $schoolId): StudentEnrollment {
            $enr = StudentEnrollment::query()->create([
                'student_id' => $student->id,
                'course_id' => $courseId,
                'academic_year' => $academicYear,
                'school_year' => $schoolYear,
                'semester' => $semester,
                'status' => $status,
                'downpayment' => isset($validated['downpayment']) ? (float) $validated['downpayment'] : 0.0,
                'remarks' => $validated['remarks'] ?? null,
                'school_id' => $schoolId,
                'submission_channel' => 'desktop_admin',
            ]);

            $overall = isset($validated['overall_tuition']) ? (float) $validated['overall_tuition'] : 0.0;
            $downpayment = isset($validated['downpayment']) ? (float) $validated['downpayment'] : 0.0;

            if ($overall > 0 || $downpayment > 0) {
                $total = max($overall, $downpayment);
                StudentTuition::query()->create([
                    'enrollment_id' => $enr->id,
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

            return $enr;
        });

        $enrollment->load(['student', 'course', 'studentTuition', 'subjectsEnrolled.subject', 'subjectsEnrolled.class']);

        return response()->json([
            'message' => "Enrollment created for {$student->full_name}.",
            'data' => $this->serializeDetail($enrollment),
        ], 201);
    }

    public function advance(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Registrar or administrative permissions are required to advance enrollments.');
        }

        if ($this->isCancelled($enrollment)) {
            return response()->json(['error' => true, 'message' => 'Cancelled enrollments must be reopened before advancing.'], 422);
        }

        $validated = $request->validate([
            'target_status' => ['nullable', 'string', 'max:64'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $steps = $this->resolvePipelineSteps();
        $completionStatuses = $this->resolveCompletionStatuses($steps);
        $target = mb_trim((string) ($validated['target_status'] ?? ''));

        if ($target === '') {
            $nextStep = $this->findNextStep($enrollment->status, $steps);
            if ($nextStep === null) {
                return response()->json(['error' => true, 'message' => 'This enrollment is already at the final pipeline stage.'], 422);
            }
            $target = $nextStep['status'];
        }

        $enrollment->status = $target;
        if (! empty($validated['remarks'])) {
            $enrollment->remarks = mb_trim((string) $validated['remarks']);
        }
        $enrollment->save();

        if ($this->isCompletedStatus($target, $completionStatuses) && $enrollment->student instanceof Student) {
            $enrollment->student->status = StudentStatus::Enrolled;
            $enrollment->student->save();
        }

        $enrollment->load(['student', 'course', 'studentTuition', 'subjectsEnrolled.subject', 'subjectsEnrolled.class']);

        return response()->json([
            'message' => "Enrollment moved to {$target}.",
            'data' => $this->serializeDetail($enrollment),
        ]);
    }

    public function verifyPayment(
        Request $request,
        StudentEnrollment $enrollment,
        RecordFinancePayment $payments,
    ): JsonResponse {
        $admin = $this->requireFinanceOrAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Cashier, finance, or administrator permissions are required to verify enrollment payments.');
        }

        if ($this->isCancelled($enrollment)) {
            return response()->json(['error' => true, 'message' => 'Cannot record payment on a cancelled enrollment.'], 422);
        }

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999.99'],
            'payment_method' => ['required', 'string', 'max:50'],
            'invoice_number' => ['nullable', 'string', 'max:100'],
            'remarks' => ['nullable', 'string', 'max:500'],
            'mark_enrolled' => ['nullable', 'boolean'],
        ]);

        $student = $enrollment->student;
        if (! $student instanceof Student || ! $student->exists) {
            return response()->json(['error' => true, 'message' => 'Associated student record not found.'], 404);
        }

        $amount = round((float) $validated['amount'], 2);
        $method = PaymentMethod::tryFrom((string) $validated['payment_method']) ?? PaymentMethod::Cash;
        $invoiceNumber = isset($validated['invoice_number']) && mb_trim((string) $validated['invoice_number']) !== ''
            ? mb_trim((string) $validated['invoice_number'])
            : null;
        $remarks = isset($validated['remarks']) && mb_trim((string) $validated['remarks']) !== ''
            ? mb_trim((string) $validated['remarks'])
            : 'Enrollment cashier verification via KoAkademy Desktop';

        $tuition = $enrollment->studentTuition;
        if (! $tuition instanceof StudentTuition) {
            $tuition = StudentTuition::query()->create([
                'enrollment_id' => $enrollment->id,
                'student_id' => $student->id,
                'school_year' => (string) $enrollment->school_year,
                'semester' => (int) $enrollment->semester,
                'academic_year' => (int) ($enrollment->academic_year ?? 1),
                'total_tuition' => max($amount, (float) ($enrollment->downpayment ?? 0)),
                'overall_tuition' => max($amount, (float) ($enrollment->downpayment ?? 0)),
                'downpayment' => (float) ($enrollment->downpayment ?? 0),
                'paid' => 0.0,
                'total_balance' => max($amount, (float) ($enrollment->downpayment ?? 0)),
                'status' => 'unpaid',
            ]);
        }

        $payments->record($admin, [
            'student_id' => $student->id,
            'payment_method' => $method->value,
            'source' => TransactionOriginResolver::OriginMobileAdmin,
            'reference_number' => $invoiceNumber,
            'remarks' => $remarks,
            'items' => [
                [
                    'type' => 'tuition',
                    'tuition_id' => $tuition->id,
                    'amount' => $amount,
                ],
            ],
        ]);

        $shouldComplete = (bool) ($validated['mark_enrolled'] ?? true);
        if ($shouldComplete) {
            $enrollment->status = $this->pipeline->getCashierVerifiedStatus();
            $enrollment->save();

            $student->status = StudentStatus::Enrolled;
            $student->save();
        }

        $enrollment->refresh()->load(['student', 'course', 'studentTuition', 'subjectsEnrolled.subject', 'subjectsEnrolled.class']);

        return response()->json([
            'message' => 'Recorded ₱'.number_format($amount, 2).' payment'.($shouldComplete ? " and updated status to {$enrollment->status}." : '.'),
            'data' => $this->serializeDetail($enrollment),
        ]);
    }

    public function cancel(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Registrar or administrative permissions are required to cancel enrollments.');
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $enrollment->terminal_outcome = 'cancelled';
        $reason = mb_trim((string) $validated['reason']);
        $enrollment->remarks = $enrollment->remarks
            ? mb_trim($enrollment->remarks)."\nCancelled: {$reason}"
            : "Cancelled: {$reason}";
        $enrollment->save();

        $enrollment->load(['student', 'course', 'studentTuition', 'subjectsEnrolled.subject', 'subjectsEnrolled.class']);

        return response()->json([
            'message' => 'Enrollment cancelled.',
            'data' => $this->serializeDetail($enrollment),
        ]);
    }

    public function reopen(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $admin = $this->requireEnrollmentStaff($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Registrar or administrative permissions are required to reopen enrollments.');
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $enrollment->terminal_outcome = null;
        if (! empty($validated['reason'])) {
            $reason = mb_trim((string) $validated['reason']);
            $enrollment->remarks = $enrollment->remarks
                ? mb_trim($enrollment->remarks)."\nReopened: {$reason}"
                : "Reopened: {$reason}";
        }
        $enrollment->save();

        $enrollment->load(['student', 'course', 'studentTuition', 'subjectsEnrolled.subject', 'subjectsEnrolled.class']);

        return response()->json([
            'message' => 'Enrollment reopened to active pipeline.',
            'data' => $this->serializeDetail($enrollment),
        ]);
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
        $steps = $this->resolvePipelineSteps();
        $completionStatuses = $this->resolveCompletionStatuses($steps);
        $affected = 0;

        DB::transaction(function () use ($action, $ids, $steps, $completionStatuses, $validated, &$affected): void {
            if ($action === 'restore') {
                $affected = StudentEnrollment::query()->onlyTrashed()->whereIn('id', $ids)->restore();

                return;
            }

            $records = StudentEnrollment::query()->with('student')->whereIn('id', $ids)->get();
            foreach ($records as $enr) {
                if ($action === 'advance') {
                    if ($this->isCancelled($enr)) {
                        continue;
                    }
                    $next = $this->findNextStep($enr->status, $steps);
                    if ($next !== null) {
                        $enr->status = $next['status'];
                        $enr->save();
                        if ($this->isCompletedStatus($enr->status, $completionStatuses) && $enr->student instanceof Student) {
                            $enr->student->status = StudentStatus::Enrolled;
                            $enr->student->save();
                        }
                        $affected++;
                    }
                } elseif ($action === 'cancel') {
                    $enr->terminal_outcome = 'cancelled';
                    if (! empty($validated['reason'])) {
                        $enr->remarks = mb_trim((string) $validated['reason']);
                    }
                    $enr->save();
                    $affected++;
                } elseif ($action === 'delete') {
                    $enr->delete();
                    $affected++;
                }
            }
        });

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
     * @param  list<array{key: string, status: string, label: string, color: string, is_completion: bool}>  $steps
     * @return array{key: string, status: string, label: string, color: string, is_completion: bool}|null
     */
    private function findNextStep(?string $currentStatus, array $steps): ?array
    {
        foreach ($steps as $idx => $step) {
            if (strcasecmp($step['status'], (string) $currentStatus) === 0) {
                return $steps[$idx + 1] ?? null;
            }
        }

        return $steps[1] ?? $steps[0] ?? null;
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
        array $steps,
        array $completionStatuses,
        int $activeHoldsCount,
    ): array {
        $tuition = $enr->studentTuition;
        $overall = $tuition instanceof StudentTuition ? (float) ($tuition->overall_tuition ?? $tuition->total_tuition ?? 0) : 0.0;
        $balance = $this->resolveBalance($enr);
        $paid = max(0.0, $overall - $balance);
        $next = $this->isCancelled($enr) ? null : $this->findNextStep($enr->status, $steps);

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
            'terminal_outcome' => (string) ($enr->terminal_outcome ?? ''),
            'is_cancelled' => $this->isCancelled($enr),
            'is_trashed' => $enr->trashed(),
            'is_completed' => $this->isCompletedStatus($enr->status, $completionStatuses),
            'overall_tuition' => round($overall, 2),
            'total_paid' => round($paid, 2),
            'balance' => round($balance, 2),
            'downpayment' => round((float) ($enr->downpayment ?? 0), 2),
            'subjects_count' => (int) ($enr->subjects_enrolled_count ?? 0),
            'active_holds_count' => $activeHoldsCount,
            'next_stage_status' => (string) ($next['status'] ?? ''),
            'next_stage_label' => (string) ($next['label'] ?? ''),
            'remarks' => (string) ($enr->remarks ?? ''),
            'created_at' => $enr->created_at?->diffForHumans() ?? 'Recently',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeDetail(StudentEnrollment $enr): array
    {
        $steps = $this->resolvePipelineSteps();
        $completionStatuses = $this->resolveCompletionStatuses($steps);

        $activeHolds = [];
        if (Schema::hasTable('student_holds') && $enr->student_id) {
            $activeHolds = StudentHold::query()
                ->where('student_id', $enr->student_id)
                ->active()
                ->latest('id')
                ->get()
                ->map(static fn (StudentHold $h): array => [
                    'id' => (string) $h->id,
                    'title' => (string) $h->title,
                    'office' => (string) ($h->office ?? 'registrar'),
                    'severity' => (string) ($h->severity ?? 'blocking'),
                    'reason' => (string) ($h->reason ?? ''),
                ])
                ->values()
                ->all();
        }

        $tuition = $enr->studentTuition;
        $overall = $tuition instanceof StudentTuition ? (float) ($tuition->overall_tuition ?? $tuition->total_tuition ?? 0) : 0.0;
        $balance = $this->resolveBalance($enr);
        $paid = max(0.0, $overall - $balance);

        $subjects = $enr->subjectsEnrolled
            ->map(static fn (SubjectEnrollment $se): array => [
                'id' => (string) $se->id,
                'subject_code' => (string) ($se->subject?->code ?? $se->external_subject_code ?? 'SUBJ'),
                'subject_title' => (string) ($se->subject?->title ?? $se->external_subject_title ?? 'Subject'),
                'units' => (float) ($se->subject?->units ?? $se->external_subject_units ?? 3),
                'section' => (string) ($se->section ?? $se->class?->section ?? '—'),
                'instructor' => (string) ($se->instructor ?? 'TBA'),
            ])
            ->values()
            ->all();

        $next = $this->isCancelled($enr) ? null : $this->findNextStep($enr->status, $steps);
        $stageIndex = 0;
        foreach ($steps as $idx => $step) {
            if (strcasecmp($step['status'], (string) $enr->status) === 0) {
                $stageIndex = $idx;
                break;
            }
        }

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
            'terminal_outcome' => (string) ($enr->terminal_outcome ?? ''),
            'is_cancelled' => $this->isCancelled($enr),
            'is_trashed' => $enr->trashed(),
            'is_completed' => $this->isCompletedStatus($enr->status, $completionStatuses),
            'stage_index' => $stageIndex,
            'stage_total' => count($steps),
            'next_stage_status' => (string) ($next['status'] ?? ''),
            'next_stage_label' => (string) ($next['label'] ?? ''),
            'pipeline_steps' => $steps,
            'overall_tuition' => round($overall, 2),
            'total_paid' => round($paid, 2),
            'balance' => round($balance, 2),
            'downpayment' => round((float) ($enr->downpayment ?? 0), 2),
            'discount' => round((float) ($tuition?->discount ?? 0), 2),
            'remarks' => (string) ($enr->remarks ?? ''),
            'created_at' => $enr->created_at?->diffForHumans() ?? 'Recently',
            'subjects' => $subjects,
            'active_holds' => $activeHolds,
        ];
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

    private function forbidden(string $message = 'Administrator access required.'): JsonResponse
    {
        return response()->json(['error' => true, 'message' => $message], 403);
    }
}
