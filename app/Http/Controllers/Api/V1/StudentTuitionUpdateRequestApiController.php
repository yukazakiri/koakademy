<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreStudentTuitionUpdateRequest;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Models\StudentTuitionUpdateRequest;
use App\Models\StudentTuitionUpdateRequestEvent;
use App\Models\StudentTuitionUpdateRequestReceipt;
use App\Models\User;
use App\Services\EnrollmentBillingService;
use App\Services\GeneralSettingsService;
use App\Services\StudentFinanceAccessService;
use App\Services\StudentTuitionUpdateRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class StudentTuitionUpdateRequestApiController extends Controller
{
    public function __construct(
        private readonly StudentTuitionUpdateRequestService $requestService,
        private readonly GeneralSettingsService $settings,
        private readonly EnrollmentBillingService $billing,
        private readonly StudentFinanceAccessService $studentFinanceAccess,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403, 'Student access is required.');

        if (! $this->studentFinanceAccess->isEnabledForUser($user)) {
            return $this->studentFinanceAccess->disabledResponse();
        }

        $student = $this->resolveStudent($user);
        if (! $student instanceof Student) {
            return response()->json([
                'error' => true,
                'message' => 'Student record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        return response()->json([
            'data' => $this->buildPayload($student),
        ]);
    }

    public function store(StoreStudentTuitionUpdateRequest $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403, 'Student access is required.');

        if (! $this->studentFinanceAccess->isEnabledForUser($user)) {
            return $this->studentFinanceAccess->disabledResponse();
        }

        $student = $this->resolveStudent($user);
        if (! $student instanceof Student) {
            return response()->json([
                'error' => true,
                'message' => 'Student record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $created = $this->requestService->submit($user, $request->validated(), $request->allFiles());
        $created->loadMissing(['reviewer:id,name', 'receipts', 'events.actor:id,name']);

        return response()->json([
            'message' => 'Your tuition update request was submitted to Finance.',
            'created_request' => $this->serializeRequest($created),
            'data' => $this->buildPayload($student),
        ], 201);
    }

    public function destroy(Request $request, StudentTuitionUpdateRequest $tuitionUpdateRequest): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403, 'Student access is required.');

        if (! $this->studentFinanceAccess->isEnabledForUser($user)) {
            return $this->studentFinanceAccess->disabledResponse();
        }

        $student = $this->resolveStudent($user);
        if (! $student instanceof Student) {
            return response()->json([
                'error' => true,
                'message' => 'Student record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $isOwner = (int) $tuitionUpdateRequest->submitted_by_user_id === (int) $user->id
            || (int) $tuitionUpdateRequest->student_id === (int) $student->id;
        abort_unless($isOwner, 403, 'You can only withdraw your own tuition update requests.');

        if ($tuitionUpdateRequest->status !== StudentTuitionUpdateRequest::StatusPending) {
            return response()->json([
                'error' => true,
                'message' => 'Only pending requests that have not yet been claimed by Finance can be withdrawn.',
                'code' => 'REQUEST_LOCKED',
            ], 409);
        }

        DB::transaction(function () use ($tuitionUpdateRequest): void {
            $tuitionUpdateRequest->loadMissing('receipts');
            $privateDisk = (string) config('filesystems.private_disk', 'private');
            foreach ($tuitionUpdateRequest->receipts as $receipt) {
                if (is_string($receipt->image_path) && $receipt->image_path !== '' && ! str_contains($receipt->image_path, '..')) {
                    if (Storage::disk($privateDisk)->exists($receipt->image_path)) {
                        Storage::disk($privateDisk)->delete($receipt->image_path);
                    }
                }
            }
            $tuitionUpdateRequest->delete();
        });

        return response()->json([
            'message' => 'Tuition update request withdrawn.',
            'data' => $this->buildPayload($student),
        ]);
    }

    public function showReceipt(Request $request, StudentTuitionUpdateRequestReceipt $receipt): StreamedResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $receipt->loadMissing('request.student');
        $tuitionRequest = $receipt->request;
        abort_unless($tuitionRequest instanceof StudentTuitionUpdateRequest, 404);

        $canViewAsStaff = $user->can('view_tuition_fees')
            || $user->can('manage_tuition_fees')
            || (bool) $user->role?->canAccessAdminPortal();
        if (! $canViewAsStaff && ! $this->studentFinanceAccess->isEnabledForUser($user)) {
            abort(403, 'Student Finance is currently disabled by your institution.');
        }
        $student = $canViewAsStaff ? null : $this->resolveStudent($user);
        $isOwner = (int) $tuitionRequest->submitted_by_user_id === (int) $user->id
            || ($student instanceof Student && (int) $tuitionRequest->student_id === (int) $student->id);

        abort_unless($canViewAsStaff || $isOwner, 403);

        $path = $receipt->image_path;
        if (! is_string($path) || $path === '' || str_contains($path, '..') || str_starts_with($path, '/')) {
            abort(404);
        }

        $privateDisk = (string) config('filesystems.private_disk', 'private');
        $disk = null;

        if (Storage::disk($privateDisk)->exists($path)) {
            $disk = $privateDisk;
        } elseif (Storage::disk('public')->exists($path)) {
            $disk = 'public';
        }

        abort_if($disk === null, 404);

        return Storage::disk($disk)->response($path, $receipt->file_name ?: basename($path), [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPayload(Student $student): array
    {
        $tuitions = StudentTuition::query()
            ->where('student_id', $student->id)
            ->orderByDesc('school_year')
            ->orderByDesc('semester')
            ->orderByDesc('id')
            ->get();

        $enrollments = StudentEnrollment::query()
            ->where('student_id', $student->id)
            ->select(['school_year', 'semester'])
            ->get();

        $tuitionByPeriod = [];
        foreach ($tuitions as $row) {
            $key = $row->school_year.'|'.(int) $row->semester;
            if (! isset($tuitionByPeriod[$key])) {
                $tuitionByPeriod[$key] = $row;
            }
        }

        $periods = $enrollments->toBase()
            ->concat($tuitions->map(static fn (StudentTuition $row): object => (object) [
                'school_year' => $row->school_year,
                'semester' => (int) $row->semester,
            ]))
            ->filter(static fn (object $row): bool => filled($row->school_year ?? null))
            ->unique(static fn (object $row): string => $row->school_year.'|'.(int) $row->semester)
            ->sortByDesc(static fn (object $row): string => $row->school_year.'|'.(int) $row->semester)
            ->values()
            ->map(function (object $record) use ($tuitionByPeriod): array {
                $sy = (string) $record->school_year;
                $sem = (int) $record->semester;
                $tuition = $tuitionByPeriod[$sy.'|'.$sem] ?? null;

                return [
                    'school_year' => $sy,
                    'semester' => $sem,
                    'label' => $sy.' · '.$this->semesterLabel($sem),
                    'tuition_summary' => $tuition instanceof StudentTuition ? [
                        'overall_tuition' => (float) ($tuition->overall_tuition > 0 ? $tuition->overall_tuition : $tuition->total_tuition),
                        'paid' => $this->billing->totalPaid($tuition),
                        'total_balance' => $this->billing->balanceDue($tuition),
                        'discount' => (float) ($tuition->discount ?? 0),
                        'status' => $this->billing->paymentStatus($tuition),
                    ] : null,
                ];
            })
            ->all();

        $requests = StudentTuitionUpdateRequest::query()
            ->where('student_id', $student->id)
            ->with(['reviewer:id,name', 'receipts', 'events.actor:id,name'])
            ->latest('created_at')
            ->latest('id')
            ->get()
            ->map(fn (StudentTuitionUpdateRequest $row): array => $this->serializeRequest($row))
            ->values()
            ->all();

        $pendingCount = 0;
        $inReviewCount = 0;
        $resolvedCount = 0;
        $rejectedCount = 0;
        foreach ($requests as $item) {
            match ($item['status']) {
                StudentTuitionUpdateRequest::StatusPending => $pendingCount++,
                StudentTuitionUpdateRequest::StatusInReview => $inReviewCount++,
                StudentTuitionUpdateRequest::StatusResolved => $resolvedCount++,
                StudentTuitionUpdateRequest::StatusRejected => $rejectedCount++,
                default => null,
            };
        }

        $currency = mb_strtoupper((string) ($this->settings->getGlobalSettingsModel()?->currency ?? 'PHP')) === 'USD' ? '$' : '₱';

        return [
            'currency' => $currency,
            'summary' => [
                'total' => count($requests),
                'open' => $pendingCount + $inReviewCount,
                'pending' => $pendingCount,
                'in_review' => $inReviewCount,
                'resolved' => $resolvedCount,
                'rejected' => $rejectedCount,
            ],
            'periods' => $periods,
            'concerns' => $this->concerns(),
            'requests' => $requests,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeRequest(StudentTuitionUpdateRequest $request): array
    {
        return [
            'id' => (int) $request->id,
            'school_year' => (string) $request->school_year,
            'semester' => (int) $request->semester,
            'period_label' => $request->school_year.' · '.$this->semesterLabel((int) $request->semester),
            'concern_type' => (string) $request->concern_type,
            'amount' => $request->amount !== null ? (float) $request->amount : null,
            'receipt_number' => $request->receipt_number,
            'details' => (string) $request->details,
            'status' => (string) $request->status,
            'can_withdraw' => $request->status === StudentTuitionUpdateRequest::StatusPending,
            'resolution_note' => $request->resolution_note,
            'reviewer_name' => $request->reviewer?->name,
            'submitted_at' => $request->created_at?->toIso8601String(),
            'submitted_at_label' => $request->created_at?->format('M j, Y · g:i A'),
            'reviewed_at' => $request->reviewed_at?->toIso8601String(),
            'resolved_at' => $request->resolved_at?->toIso8601String(),
            'resolved_at_label' => $request->resolved_at?->format('M j, Y · g:i A'),
            'receipts' => $request->relationLoaded('receipts')
                ? $request->receipts->map(static fn (StudentTuitionUpdateRequestReceipt $r): array => [
                    'id' => (int) $r->id,
                    'receipt_number' => (string) $r->receipt_number,
                    'amount' => $r->amount !== null ? (float) $r->amount : null,
                    'file_name' => $r->file_name,
                    'mime_type' => $r->mime_type,
                    'file_size' => $r->file_size !== null ? (int) $r->file_size : null,
                    'has_image' => filled($r->image_path),
                    'image_url' => filled($r->image_path)
                        ? route('api.v1.student.tuition-update-requests.receipts.show', ['receipt' => $r->id])
                        : null,
                ])->values()->all()
                : [],
            'events' => $request->relationLoaded('events')
                ? $request->events->map(static fn (StudentTuitionUpdateRequestEvent $ev): array => [
                    'id' => (int) $ev->id,
                    'event' => (string) $ev->event,
                    'from_status' => $ev->from_status,
                    'to_status' => $ev->to_status,
                    'note' => $ev->note,
                    'actor_name' => $ev->actor?->name,
                    'created_at' => $ev->created_at?->toIso8601String(),
                    'created_at_label' => $ev->created_at?->format('M j, Y · g:i A'),
                ])->values()->all()
                : [],
        ];
    }

    /**
     * @return list<array{value: string, label: string, description: string}>
     */
    private function concerns(): array
    {
        return [
            [
                'value' => StudentTuitionUpdateRequest::ConcernMissingPayment,
                'label' => 'Payment not reflected',
                'description' => 'You paid an installment or downpayment, but it is not yet reflected.',
            ],
            [
                'value' => StudentTuitionUpdateRequest::ConcernDiscount,
                'label' => 'Discount concern',
                'description' => 'A scholarship or discount is missing or displayed incorrectly.',
            ],
            [
                'value' => StudentTuitionUpdateRequest::ConcernSubjectChange,
                'label' => 'Subject enrollment change',
                'description' => 'A subject was added or dropped and your assessment needs updating.',
            ],
            [
                'value' => StudentTuitionUpdateRequest::ConcernOther,
                'label' => 'Other tuition concern',
                'description' => 'Tell Finance about another tuition or assessment discrepancy.',
            ],
        ];
    }

    private function semesterLabel(int $semester): string
    {
        return match ($semester) {
            1 => '1st Semester',
            2 => '2nd Semester',
            3 => 'Summer Term',
            default => "Semester {$semester}",
        };
    }

    private function resolveStudent(User $user): ?Student
    {
        $email = mb_strtolower(mb_trim((string) $user->email));

        return Student::withoutSchoolScope()
            ->where(static function ($scope) use ($user, $email): void {
                $scope->where('user_id', $user->id);

                if ($email !== '') {
                    $scope->orWhere(static function ($unclaimed) use ($user, $email): void {
                        $unclaimed->whereNull('user_id')
                            ->whereRaw('LOWER(email) = ?', [$email]);

                        if ($user->school_id !== null) {
                            $unclaimed->where(static function ($schoolScope) use ($user): void {
                                $schoolScope->where('school_id', $user->school_id)
                                    ->orWhereNull('school_id');
                            });
                        }
                    });
                }
            })
            ->orderByRaw('CASE WHEN user_id = ? THEN 0 ELSE 1 END', [$user->id])
            ->first();
    }
}
