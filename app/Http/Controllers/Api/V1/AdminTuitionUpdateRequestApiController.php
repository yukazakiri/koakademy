<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Finance\RecordFinancePayment;
use App\Http\Controllers\Controller;
use App\Models\StudentTuition;
use App\Models\StudentTuitionUpdateRequest;
use App\Models\StudentTuitionUpdateRequestReceipt;
use App\Models\User;
use App\Services\EnrollmentBillingService;
use App\Services\GeneralSettingsService;
use App\Services\StudentTuitionUpdateRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminTuitionUpdateRequestApiController extends Controller
{
    public function __construct(
        private readonly StudentTuitionUpdateRequestService $requestService,
        private readonly EnrollmentBillingService $billing,
        private readonly GeneralSettingsService $settings,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request, readOnly: true);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $status = mb_trim($request->string('status')->toString());
        $q = mb_trim($request->string('q')->toString());
        $perPage = max(10, min(100, (int) $request->query('per_page', 30)));
        $page = max(1, (int) $request->query('page', 1));

        $query = StudentTuitionUpdateRequest::query()
            ->with([
                'student:id,student_id,first_name,middle_name,last_name,email',
                'tuition',
                'receipts',
                'reviewer:id,name',
            ])
            ->when($status !== '' && $status !== 'all', static function ($builder) use ($status): void {
                if ($status === 'open') {
                    $builder->whereIn('status', StudentTuitionUpdateRequest::openStatuses());
                } else {
                    $builder->where('status', $status);
                }
            })
            ->when($q !== '', static function ($builder) use ($q): void {
                $like = "%{$q}%";
                $builder->where(static function ($nested) use ($like): void {
                    $nested->where('receipt_number', 'like', $like)
                        ->orWhere('details', 'like', $like)
                        ->orWhere('concern_type', 'like', $like)
                        ->orWhereHas('student', static function ($s) use ($like): void {
                            $s->where('first_name', 'like', $like)
                                ->orWhere('last_name', 'like', $like)
                                ->orWhere('student_id', 'like', $like)
                                ->orWhere('email', 'like', $like);
                        });
                });
            })
            ->latest('created_at')
            ->latest('id');

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $rows = $paginator->getCollection();
        $serialized = $rows->map(fn (StudentTuitionUpdateRequest $row): array => $this->serializeRequest($row))->values()->all();

        $currency = mb_strtoupper((string) ($this->settings->getGlobalSettingsModel()?->currency ?? 'PHP')) === 'USD' ? '$' : '₱';

        return response()->json([
            'data' => [
                'currency' => $currency,
                'summary' => [
                    'total' => StudentTuitionUpdateRequest::query()->count(),
                    'open' => StudentTuitionUpdateRequest::query()->whereIn('status', StudentTuitionUpdateRequest::openStatuses())->count(),
                    'pending' => StudentTuitionUpdateRequest::query()->where('status', StudentTuitionUpdateRequest::StatusPending)->count(),
                    'in_review' => StudentTuitionUpdateRequest::query()->where('status', StudentTuitionUpdateRequest::StatusInReview)->count(),
                    'resolved' => StudentTuitionUpdateRequest::query()->where('status', StudentTuitionUpdateRequest::StatusResolved)->count(),
                    'rejected' => StudentTuitionUpdateRequest::query()->where('status', StudentTuitionUpdateRequest::StatusRejected)->count(),
                ],
                'requests' => $serialized,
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

    public function approve(
        Request $request,
        StudentTuitionUpdateRequest $tuitionUpdateRequest,
        RecordFinancePayment $payments,
    ): JsonResponse {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $validated = $request->validate([
            'approved_amount' => ['nullable', 'numeric', 'min:0.01', 'max:9999999.99'],
            'payment_method' => ['nullable', 'string', 'max:50'],
            'reference_number' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $outcome = $this->requestService->approveAndDeduct(
            request: $tuitionUpdateRequest,
            actor: $admin,
            approvedAmount: isset($validated['approved_amount']) ? round((float) $validated['approved_amount'], 2) : null,
            paymentMethod: isset($validated['payment_method']) ? (string) $validated['payment_method'] : null,
            referenceNumber: isset($validated['reference_number']) ? (string) $validated['reference_number'] : null,
            note: isset($validated['note']) ? (string) $validated['note'] : null,
            payments: $payments,
            billing: $this->billing,
        );

        $updated = $outcome['request']->loadMissing([
            'student:id,student_id,first_name,middle_name,last_name,email',
            'tuition',
            'receipts',
            'reviewer:id,name',
        ]);

        return response()->json([
            'message' => $outcome['deducted_amount'] > 0.0
                ? 'Approved and deducted ₱'.number_format($outcome['deducted_amount'], 2).' from overall tuition balance.'
                : 'Tuition update request resolved.',
            'data' => [
                'request' => $this->serializeRequest($updated),
                'deducted_amount' => $outcome['deducted_amount'],
                'overall_tuition' => $outcome['overall_tuition'],
                'paid_before' => $outcome['paid_before'],
                'paid_after' => $outcome['paid_after'],
                'balance_before' => $outcome['balance_before'],
                'balance_after' => $outcome['balance_after'],
                'transaction_number' => $outcome['transaction_number'],
            ],
        ]);
    }

    public function reject(Request $request, StudentTuitionUpdateRequest $tuitionUpdateRequest): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $validated = $request->validate([
            'note' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        $updated = $this->requestService->rejectDirect(
            request: $tuitionUpdateRequest,
            actor: $admin,
            note: (string) $validated['note'],
        );
        $updated->loadMissing([
            'student:id,student_id,first_name,middle_name,last_name,email',
            'tuition',
            'receipts',
            'reviewer:id,name',
        ]);

        return response()->json([
            'message' => 'Tuition update request returned to student.',
            'data' => [
                'request' => $this->serializeRequest($updated),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeRequest(StudentTuitionUpdateRequest $req): array
    {
        $tuition = $req->tuition;
        if (! $tuition instanceof StudentTuition && $req->student_id) {
            $tuition = StudentTuition::query()
                ->where('student_id', $req->student_id)
                ->where('school_year', $req->school_year)
                ->where('semester', (int) $req->semester)
                ->latest('id')
                ->first();
        }

        $overallTuition = $tuition instanceof StudentTuition
            ? (float) ($tuition->overall_tuition > 0 ? $tuition->overall_tuition : $tuition->total_tuition)
            : null;
        $paidBefore = $tuition instanceof StudentTuition ? $this->billing->totalPaid($tuition) : null;
        $balanceBefore = $tuition instanceof StudentTuition ? $this->billing->balanceDue($tuition) : null;

        return [
            'id' => (int) $req->id,
            'approval_id' => 'TUR-'.$req->id,
            'student_name' => (string) ($req->student?->full_name ?? 'Student #'.$req->student_id),
            'student_id' => (string) ($req->student?->student_id ?? $req->student_id),
            'school_year' => (string) $req->school_year,
            'semester' => (int) $req->semester,
            'concern_type' => (string) $req->concern_type,
            'amount' => $req->amount !== null ? (float) $req->amount : null,
            'receipt_number' => $req->receipt_number,
            'details' => (string) $req->details,
            'status' => (string) $req->status,
            'resolution_note' => $req->resolution_note,
            'reviewer_name' => $req->reviewer?->name,
            'submitted_at' => $req->created_at?->diffForHumans() ?? 'Recently',
            'overall_tuition' => $overallTuition,
            'paid_before' => $paidBefore,
            'balance_before' => $balanceBefore,
            'receipts' => $req->receipts->map(static fn (StudentTuitionUpdateRequestReceipt $r): array => [
                'id' => (int) $r->id,
                'receipt_number' => (string) $r->receipt_number,
                'amount' => $r->amount !== null ? (float) $r->amount : null,
                'file_name' => $r->file_name,
                'mime_type' => $r->mime_type,
                'image_url' => filled($r->image_path)
                    ? route('api.v1.student.tuition-update-requests.receipts.show', ['receipt' => $r->id])
                    : null,
            ])->values()->all(),
        ];
    }

    private function requireAdmin(Request $request, bool $readOnly = false): ?User
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return null;
        }
        if (
            ($user->role?->isFinance() ?? false)
            || in_array($user->role, [
                UserRole::Developer,
                UserRole::SuperAdmin,
                UserRole::Admin,
                UserRole::President,
                UserRole::VicePresident,
            ], true)
            || $user->can('manage_tuition_fees')
            || ($readOnly && $user->can('view_tuition_fees'))
        ) {
            return $user;
        }

        return null;
    }

    private function forbidden(): JsonResponse
    {
        return response()->json([
            'error' => true,
            'message' => 'Administrator or Finance access is required.',
            'code' => 'FORBIDDEN',
        ], 403);
    }
}
