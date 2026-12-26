<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Finance\RecordFinancePayment;
use App\Http\Requests\Administrators\AdjustAndResolveStudentTuitionUpdatePaymentRequest;
use App\Http\Requests\Administrators\AdjustStudentTuitionUpdatePaymentRequest;
use App\Http\Requests\Administrators\ClaimStudentTuitionUpdateRequest;
use App\Http\Requests\Administrators\RecordAndResolveStudentTuitionUpdatePaymentRequest;
use App\Http\Requests\Administrators\RejectStudentTuitionUpdateRequest;
use App\Http\Requests\Administrators\ResolveStudentTuitionUpdateAdjustmentRequest;
use App\Http\Requests\Administrators\ResolveStudentTuitionUpdatePaymentRequest;
use App\Http\Requests\Administrators\ResolveStudentTuitionUpdateRequest;
use App\Models\StudentTuitionUpdateRequest;
use App\Models\Transaction;
use App\Models\TuitionAdjustment;
use App\Models\User;
use App\Services\EnrollmentBillingService;
use App\Services\StudentTuitionUpdateRequestService;
use App\Support\Database\SqlDialect;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class AdministratorTuitionUpdateRequestController extends Controller
{
    /**
     * Create a new controller instance.
     */
    public function __construct(private readonly EnrollmentBillingService $billing = new EnrollmentBillingService()) {}

    /**
     * Display a paginated listing of student tuition update requests.
     */
    public function index(Request $request): Response
    {
        abort_unless($request->user()?->can('view_tuition_fees'), 403);
        $search = mb_strtolower(mb_trim($request->string('search')->toString()));
        $query = StudentTuitionUpdateRequest::query()
            ->with(['student:id,student_id,first_name,middle_name,last_name', 'reviewer:id,name'])
            ->when($request->filled('status'), fn ($builder) => $builder->where('status', $request->string('status')->toString()))
            ->when($request->filled('concern_type'), fn ($builder) => $builder->where('concern_type', $request->string('concern_type')->toString()))
            ->when($request->filled('school_year'), fn ($builder) => $builder->where('school_year', $request->string('school_year')->toString()))
            ->when($request->filled('semester'), fn ($builder) => $builder->where('semester', $request->integer('semester')))
            ->when($search !== '', function ($builder) use ($search): void {
                $like = '%'.$search.'%';
                $builder->where(function ($nested) use ($like): void {
                    $nested->whereRaw('lower(receipt_number) like ?', [$like])
                        ->orWhereHas('student', function ($students) use ($like): void {
                            $students->whereRaw(sprintf('%s like ?', SqlDialect::textCast($students, 'student_id')), [$like])
                                ->orWhereRaw('lower(first_name) like ?', [$like])
                                ->orWhereRaw('lower(last_name) like ?', [$like]);
                        });
                });
            })
            ->latest('created_at')->latest('id');

        $requests = $query->paginate(20)->withQueryString();
        $requests->getCollection()->transform(fn (StudentTuitionUpdateRequest $tuitionRequest): array => $this->serialize($tuitionRequest));

        return Inertia::render('administrators/finance/tuition-update-requests/index', [
            'requests' => $requests,
            'filters' => $request->only(['status', 'concern_type', 'school_year', 'semester', 'search']),
            'can_manage' => $request->user()?->can('manage_tuition_fees') ?? false,
            'statuses' => [
                StudentTuitionUpdateRequest::StatusPending,
                StudentTuitionUpdateRequest::StatusInReview,
                StudentTuitionUpdateRequest::StatusResolved,
                StudentTuitionUpdateRequest::StatusRejected,
            ],
            'concerns' => StudentTuitionUpdateRequest::concernTypes(),
        ]);
    }

    /**
     * Display the specified tuition update request and matching transactions.
     */
    public function show(Request $request, StudentTuitionUpdateRequest $tuitionUpdateRequest): Response
    {
        abort_unless($request->user()?->can('view_tuition_fees'), 403);
        $tuitionUpdateRequest->load([
            'student:id,student_id,first_name,middle_name,last_name,email', 'enrollment:id,student_id,school_year,semester',
            'tuition:id,enrollment_id,overall_tuition,total_balance,discount,paid', 'reviewer:id,name',
            'resolvedTransaction:id,transaction_number,invoicenumber,status,transaction_date,settlements',
            'tuitionAdjustment:id,reason,created_at', 'events.actor:id,name', 'receipts',
        ]);

        $studentTransactions = Transaction::query()
            ->select(['id', 'transaction_number', 'invoicenumber', 'status', 'transaction_date', 'settlements', 'payment_method'])
            ->whereHas('studentTransactions', function ($transactions) use ($tuitionUpdateRequest): void {
                $transactions->where('student_id', $tuitionUpdateRequest->student_id);
            })
            ->latest('transaction_date')->latest('id')
            ->limit(30)
            ->get()
            ->map(fn (Transaction $transaction): array => [
                'id' => $transaction->id,
                'transaction_number' => $transaction->transaction_number,
                'receipt_number' => $transaction->invoicenumber,
                'status' => $transaction->status,
                'payment_method' => $transaction->payment_method ?? 'Cash',
                'amount' => (float) $transaction->raw_total_amount,
                'date' => $transaction->transaction_date?->toIso8601String(),
            ]);

        $matchingTransactions = Transaction::query()
            ->select(['id', 'transaction_number', 'invoicenumber', 'status', 'transaction_date', 'settlements', 'payment_method'])
            ->whereHas('studentTransactions', function ($transactions) use ($tuitionUpdateRequest): void {
                $transactions->where('student_id', $tuitionUpdateRequest->student_id)
                    ->when($tuitionUpdateRequest->student_enrollment_id !== null, fn ($query) => $query->where('student_enrollment_id', $tuitionUpdateRequest->student_enrollment_id));
            })
            ->when($tuitionUpdateRequest->receipt_number !== null, fn ($query) => $query->where('invoicenumber', $tuitionUpdateRequest->receipt_number))
            ->whereIn('status', ['Paid', 'Completed', 'paid', 'completed'])
            ->latest('transaction_date')->latest('id')
            ->get()
            ->map(fn (Transaction $transaction): array => [
                'id' => $transaction->id,
                'transaction_number' => $transaction->transaction_number,
                'receipt_number' => $transaction->invoicenumber,
                'status' => $transaction->status,
                'payment_method' => $transaction->payment_method ?? 'Cash',
                'amount' => (float) $transaction->raw_total_amount,
                'date' => $transaction->transaction_date?->toIso8601String(),
            ]);
        $matchingAdjustments = TuitionAdjustment::query()
            ->where('student_enrollment_id', $tuitionUpdateRequest->student_enrollment_id)
            ->where('student_tuition_id', $tuitionUpdateRequest->student_tuition_id)
            ->latest('created_at')->limit(20)->get()
            ->map(fn (TuitionAdjustment $adjustment): array => [
                'id' => $adjustment->id,
                'reason' => $adjustment->reason,
                'created_at' => $adjustment->created_at?->toIso8601String(),
            ]);

        $matchingIds = $matchingTransactions->pluck('id');
        $otherTransactions = Transaction::query()
            ->select(['id', 'transaction_number', 'invoicenumber', 'status', 'transaction_date', 'settlements', 'payment_method'])
            ->whereHas('studentTransactions', function ($transactions) use ($tuitionUpdateRequest): void {
                $transactions->where('student_id', $tuitionUpdateRequest->student_id);
            })
            ->whereNotIn('id', $matchingIds)
            ->whereIn('status', ['Paid', 'Completed', 'paid', 'completed'])
            ->latest('transaction_date')->latest('id')
            ->limit(10)
            ->get()
            ->map(fn (Transaction $transaction): array => [
                'id' => $transaction->id,
                'transaction_number' => $transaction->transaction_number,
                'receipt_number' => $transaction->invoicenumber,
                'status' => $transaction->status,
                'payment_method' => $transaction->payment_method ?? 'Cash',
                'amount' => (float) $transaction->raw_total_amount,
                'date' => $transaction->transaction_date?->toIso8601String(),
            ]);

        return Inertia::render('administrators/finance/tuition-update-requests/show', [
            'request' => $this->serialize($tuitionUpdateRequest, true),
            'student_transactions' => $studentTransactions,
            'matching_transactions' => $matchingTransactions,
            'other_transactions' => $otherTransactions,
            'matching_adjustments' => $matchingAdjustments,
            'payment_methods' => app(\App\Services\PaymentMethodSettingsService::class)->options(),
            'can_manage' => $request->user()?->can('manage_tuition_fees') ?? false,
            'is_current_reviewer' => $tuitionUpdateRequest->reviewed_by_user_id === $request->user()?->id,
        ]);
    }

    public function claim(ClaimStudentTuitionUpdateRequest $request, StudentTuitionUpdateRequest $tuitionUpdateRequest, StudentTuitionUpdateRequestService $requests): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $requests->claim($tuitionUpdateRequest, $user);

        return back()->with('flash', ['success' => 'Request claimed for review.']);
    }

    public function resolvePayment(ResolveStudentTuitionUpdatePaymentRequest $request, StudentTuitionUpdateRequest $tuitionUpdateRequest, StudentTuitionUpdateRequestService $requests): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $transaction = Transaction::query()->findOrFail($request->integer('transaction_id'));
        $allowMismatch = $request->boolean('allow_mismatch');
        $requests->resolveWithPayment(
            $tuitionUpdateRequest,
            $transaction,
            $user,
            $request->string('resolution_note')->toString(),
            $allowMismatch,
        );

        return back()->with('flash', ['success' => 'Request resolved and linked to the verified payment.']);
    }

    public function recordAndResolvePayment(
        RecordAndResolveStudentTuitionUpdatePaymentRequest $request,
        StudentTuitionUpdateRequest $tuitionUpdateRequest,
        StudentTuitionUpdateRequestService $requests,
        RecordFinancePayment $payments,
    ): RedirectResponse {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $requests->recordAndResolvePayment(
            $tuitionUpdateRequest,
            $user,
            $request->validated(),
            $request->string('resolution_note')->toString(),
            $payments,
        );

        return back()->with('flash', ['success' => 'Verified payment was recorded and request resolved successfully.']);
    }

    /**
     * Adjust an existing cashier payment transaction while keeping the request in review.
     */
    public function adjustPayment(
        AdjustStudentTuitionUpdatePaymentRequest $request,
        StudentTuitionUpdateRequest $tuitionUpdateRequest,
        StudentTuitionUpdateRequestService $requests,
        EnrollmentBillingService $billing,
    ): RedirectResponse {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $requests->adjustPayment(
            $tuitionUpdateRequest,
            $user,
            $request->validated(),
            $request->filled('note') ? $request->string('note')->toString() : null,
            $billing,
        );

        return back()->with('flash', ['success' => 'Payment transaction adjusted and balance recalculated. Request remains in review for further adjustments.']);
    }

    /**
     * Adjust an existing cashier payment transaction and resolve the request in one step.
     */
    public function adjustAndResolvePayment(
        AdjustAndResolveStudentTuitionUpdatePaymentRequest $request,
        StudentTuitionUpdateRequest $tuitionUpdateRequest,
        StudentTuitionUpdateRequestService $requests,
        EnrollmentBillingService $billing,
    ): RedirectResponse {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $requests->adjustAndResolvePayment(
            $tuitionUpdateRequest,
            $user,
            $request->validated(),
            $request->string('resolution_note')->toString(),
            $billing,
        );

        return back()->with('flash', ['success' => 'Payment transaction was adjusted and the request resolved successfully.']);
    }

    /**
     * Finalize and mark a claimed tuition update request as resolved.
     */
    public function resolve(
        ResolveStudentTuitionUpdateRequest $request,
        StudentTuitionUpdateRequest $tuitionUpdateRequest,
        StudentTuitionUpdateRequestService $requests,
    ): RedirectResponse {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $requests->resolve(
            $tuitionUpdateRequest,
            $user,
            $request->string('resolution_note')->toString(),
            $request->filled('transaction_id') ? $request->integer('transaction_id') : null,
            $request->filled('tuition_adjustment_id') ? $request->integer('tuition_adjustment_id') : null,
        );

        return back()->with('flash', ['success' => 'Request has been marked as resolved and the student was notified.']);
    }

    public function resolveAdjustment(ResolveStudentTuitionUpdateAdjustmentRequest $request, StudentTuitionUpdateRequest $tuitionUpdateRequest, StudentTuitionUpdateRequestService $requests): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $adjustment = TuitionAdjustment::query()->findOrFail($request->integer('tuition_adjustment_id'));
        $requests->resolveWithAdjustment($tuitionUpdateRequest, $adjustment, $user, $request->string('resolution_note')->toString());

        return back()->with('flash', ['success' => 'Request resolved and linked to the tuition adjustment.']);
    }

    public function reject(RejectStudentTuitionUpdateRequest $request, StudentTuitionUpdateRequest $tuitionUpdateRequest, StudentTuitionUpdateRequestService $requests): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $requests->reject($tuitionUpdateRequest, $user, $request->string('resolution_note')->toString());

        return back()->with('flash', ['success' => 'Request rejected and the student was notified.']);
    }

    public function resendEmail(
        Request $request,
        StudentTuitionUpdateRequest $tuitionUpdateRequest,
        StudentTuitionUpdateRequestService $requests,
    ): RedirectResponse {
        abort_unless($request->user()?->can('manage_tuition_fees'), 403);
        abort_unless(
            in_array($tuitionUpdateRequest->status, [
                StudentTuitionUpdateRequest::StatusResolved,
                StudentTuitionUpdateRequest::StatusRejected,
            ], true),
            422,
            'Only reviewed requests can have notifications resent.'
        );

        $tuitionUpdateRequest->loadMissing(['submitter', 'student', 'resolvedTransaction', 'tuitionAdjustment']);
        $recipientUser = $tuitionUpdateRequest->submitter;
        if (! $recipientUser instanceof User && $tuitionUpdateRequest->student?->user_id) {
            $recipientUser = User::query()->find($tuitionUpdateRequest->student->user_id);
        }

        $recipientEmail = $recipientUser?->email ?? $tuitionUpdateRequest->student?->email;

        abort_unless(filled($recipientEmail), 422, 'No student email address found for this request.');

        $requests->sendReviewedNotification($tuitionUpdateRequest);

        $tuitionUpdateRequest->events()->create([
            'actor_user_id' => $request->user()?->id,
            'event' => 'notification_email_resent',
            'from_status' => $tuitionUpdateRequest->status,
            'to_status' => $tuitionUpdateRequest->status,
            'note' => "Resent review notification email to {$recipientEmail}.",
            'metadata' => [
                'recipient_email' => $recipientEmail,
            ],
        ]);

        return back()->with('flash', [
            'success' => "Review notification email resent to {$recipientEmail}.",
        ]);
    }

    /**
     * Serialize a tuition update request model into array representation.
     *
     * @return array<string, mixed>
     */
    private function serialize(StudentTuitionUpdateRequest $request, bool $withTimeline = false): array
    {
        $data = [
            'id' => $request->id,
            'enrollment_id' => $request->student_enrollment_id,
            'student' => [
                'id' => $request->student?->id,
                'student_number' => (string) ($request->student?->student_id ?? ''),
                'name' => $request->student?->full_name,
                'email' => $request->student?->email,
            ],
            'school_year' => $request->school_year,
            'semester' => $request->semester,
            'concern_type' => $request->concern_type,
            'amount' => $request->amount !== null ? (float) $request->amount : null,
            'receipt_number' => $request->receipt_number,
            'details' => $request->details,
            'status' => $request->status,
            'resolution_note' => $request->resolution_note,
            'reviewer_name' => $request->reviewer?->name,
            'submitted_at' => $request->created_at?->toIso8601String(),
            'reviewed_at' => $request->reviewed_at?->toIso8601String(),
            'resolved_at' => $request->resolved_at?->toIso8601String(),
            'receipts' => $request->relationLoaded('receipts') ? $request->receipts->map(fn ($r): array => [
                'id' => $r->id,
                'receipt_number' => $r->receipt_number,
                'amount' => $r->amount !== null ? (float) $r->amount : null,
                'image_url' => $r->image_url,
                'file_name' => $r->file_name,
            ])->all() : [],
            'tuition' => $request->tuition ? [
                'overall_tuition' => (float) $request->tuition->overall_tuition,
                'balance' => $this->billing->balanceDue($request->tuition),
                'discount' => (int) $request->tuition->discount,
                'paid' => $this->billing->totalPaid($request->tuition),
            ] : null,
            'resolved_transaction' => $request->resolvedTransaction ? [
                'id' => $request->resolvedTransaction->id,
                'receipt_number' => $request->resolvedTransaction->invoicenumber,
            ] : null,
            'tuition_adjustment' => $request->tuitionAdjustment ? [
                'id' => $request->tuitionAdjustment->id,
                'reason' => $request->tuitionAdjustment->reason,
            ] : null,
        ];

        if ($withTimeline) {
            $data['events'] = $request->events->map(fn ($event): array => [
                'id' => $event->id,
                'event' => $event->event,
                'from_status' => $event->from_status,
                'to_status' => $event->to_status,
                'note' => $event->note,
                'actor_name' => $event->actor?->name,
                'created_at' => $event->created_at?->toIso8601String(),
            ])->all();
        }

        return $data;
    }
}
