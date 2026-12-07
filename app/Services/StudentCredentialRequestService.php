<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\CredentialReleaseMethod;
use App\Enums\CredentialRequestStatus;
use App\Enums\CredentialType;
use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Models\Event;
use App\Models\EventRsvp;
use App\Models\Student;
use App\Models\StudentCredentialRequest;
use App\Models\StudentTuition;
use App\Models\User;
use App\Notifications\StudentCredentialRequestStatusNotification;
use App\Notifications\StudentCredentialRequestSubmittedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class StudentCredentialRequestService
{
    public function __construct(
        private readonly GeneralSettingsService $generalSettings,
        private readonly StudentHoldService $holdService,
    ) {}

    public function resolveStudentForUser(User $user): ?Student
    {
        $student = Student::withoutSchoolScope()
            ->with([
                'Course' => static fn ($query) => $query->withoutSchoolScope(),
                'shsStrand',
            ])
            ->where('user_id', $user->id)
            ->first();

        if ($student instanceof Student) {
            return $student;
        }

        if (filled($user->email)) {
            $normalizedEmail = mb_strtolower(mb_trim((string) $user->email));
            $query = Student::withoutSchoolScope()
                ->with([
                    'Course' => static fn ($q) => $q->withoutSchoolScope(),
                    'shsStrand',
                ])
                ->whereNull('user_id')
                ->whereRaw('LOWER(email) = ?', [$normalizedEmail]);

            if ($user->school_id !== null) {
                $query->where(static function ($schoolScope) use ($user): void {
                    $schoolScope->where('school_id', $user->school_id)
                        ->orWhereNull('school_id');
                });
            }

            $unclaimed = $query->first();
            if ($unclaimed instanceof Student) {
                $unclaimed->forceFill(['user_id' => $user->id])->saveQuietly();

                return $unclaimed;
            }
        }

        return null;
    }

    public function isGraduatedStudent(?Student $student): bool
    {
        if (! $student instanceof Student) {
            return false;
        }

        $raw = $student->status instanceof StudentStatus
            ? $student->status->value
            : mb_strtolower(mb_trim((string) ($student->status ?? '')));

        return $raw === StudentStatus::Graduated->value;
    }

    public function currencySymbol(): string
    {
        $code = mb_strtoupper(mb_trim((string) ($this->generalSettings->getGlobalSettingsModel()?->currency ?? 'PHP')));

        return $code === 'USD' ? '$' : '₱';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function catalogForStudent(?Student $student): array
    {
        return array_map(
            static fn (CredentialType $type): array => $type->toCatalogArray(),
            CredentialType::orderedForStudent($this->isGraduatedStudent($student)),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function clearanceSnapshot(Student $student): array
    {
        $currency = $this->currencySymbol();
        $unpaidBalance = 0.0;
        try {
            $unpaidBalance = round((float) StudentTuition::query()
                ->where('student_id', $student->id)
                ->where('total_balance', '>', 0)
                ->sum('total_balance'), 2);
        } catch (Throwable) {
            $unpaidBalance = 0.0;
        }

        $activeHoldsCount = 0;
        try {
            $activeHoldsCount = $this->holdService->activeHoldsForStudent((int) $student->id)->count();
        } catch (Throwable) {
            $activeHoldsCount = 0;
        }

        $status = match (true) {
            $activeHoldsCount > 0 => 'hold_active',
            $unpaidBalance > 0.0 => 'balance_due',
            default => 'cleared',
        };

        $label = match ($status) {
            'hold_active' => $activeHoldsCount === 1 ? '1 Active Hold' : "{$activeHoldsCount} Active Holds",
            'balance_due' => 'Balance Due '.$currency.number_format($unpaidBalance, 2),
            default => 'Cleared for Release',
        };

        return [
            'status' => $status,
            'label' => $label,
            'is_cleared' => $status === 'cleared',
            'unpaid_balance' => $unpaidBalance,
            'unpaid_balance_formatted' => $unpaidBalance > 0.0 ? $currency.number_format($unpaidBalance, 2) : null,
            'active_holds_count' => $activeHoldsCount,
            'currency' => $currency,
        ];
    }

    /**
     * @param  array{credential_type: string, copies?: int|null, purpose: string, release_method?: string|null, student_notes?: string|null}  $data
     */
    public function submit(Student $student, User $user, array $data): StudentCredentialRequest
    {
        $type = CredentialType::from((string) $data['credential_type']);
        $releaseMethod = CredentialReleaseMethod::tryFrom((string) ($data['release_method'] ?? '')) ?? CredentialReleaseMethod::CampusPickup;
        $copies = max(1, min(10, (int) ($data['copies'] ?? 1)));
        $purpose = mb_trim((string) $data['purpose']);
        $studentNotes = filled($data['student_notes'] ?? null) ? mb_trim((string) $data['student_notes']) : null;

        $clearance = $this->clearanceSnapshot($student);

        $created = DB::transaction(function () use ($student, $user, $type, $releaseMethod, $copies, $purpose, $studentNotes, $clearance): StudentCredentialRequest {
            $referenceNumber = $this->generateReferenceNumber();
            $history = [
                [
                    'status' => CredentialRequestStatus::Pending->value,
                    'label' => 'Request Submitted',
                    'actor_name' => $user->name,
                    'note' => sprintf(
                        'Requested %d %s (%s).',
                        $copies,
                        $copies === 1 ? 'copy' : 'copies',
                        $releaseMethod->label(),
                    ),
                    'at' => now()->toIso8601String(),
                ],
            ];

            return StudentCredentialRequest::query()->create([
                'school_id' => $student->school_id ?? $user->school_id,
                'student_id' => $student->id,
                'user_id' => $user->id,
                'reference_number' => $referenceNumber,
                'credential_type' => $type,
                'copies' => $copies,
                'purpose' => $purpose,
                'release_method' => $releaseMethod,
                'student_notes' => $studentNotes,
                'status' => CredentialRequestStatus::Pending,
                'clearance_status_snapshot' => (string) $clearance['status'],
                'unpaid_balance_snapshot' => (float) $clearance['unpaid_balance'],
                'active_holds_snapshot' => (int) $clearance['active_holds_count'],
                'history' => $history,
            ]);
        });

        $this->notifyRegistrarsOfSubmission($created);

        return $created->fresh(['student', 'reviewer', 'user']) ?? $created;
    }

    public function cancel(StudentCredentialRequest $credentialRequest, User $user): StudentCredentialRequest
    {
        if (! $credentialRequest->status->canStudentCancel()) {
            throw ValidationException::withMessages([
                'status' => 'Only pending credential requests can be cancelled before Registrar review.',
            ]);
        }

        $history = is_array($credentialRequest->history) ? $credentialRequest->history : [];
        $history[] = [
            'status' => CredentialRequestStatus::Cancelled->value,
            'label' => 'Cancelled by Student',
            'actor_name' => $user->name,
            'note' => 'Request withdrawn before Registrar processing.',
            'at' => now()->toIso8601String(),
        ];

        $credentialRequest->forceFill([
            'status' => CredentialRequestStatus::Cancelled,
            'cancelled_at' => now(),
            'history' => $history,
        ])->save();

        return $credentialRequest->fresh(['student', 'reviewer', 'user']) ?? $credentialRequest;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateByStaff(
        StudentCredentialRequest $credentialRequest,
        User $reviewer,
        array $data,
    ): StudentCredentialRequest {
        $nextStatus = CredentialRequestStatus::from((string) $data['status']);
        $previousStatus = $credentialRequest->status;

        $registrarNotes = array_key_exists('registrar_notes', $data)
            ? (filled($data['registrar_notes']) ? mb_trim((string) $data['registrar_notes']) : null)
            : $credentialRequest->registrar_notes;

        $pickupInstructions = array_key_exists('pickup_instructions', $data)
            ? (filled($data['pickup_instructions']) ? mb_trim((string) $data['pickup_instructions']) : null)
            : $credentialRequest->pickup_instructions;

        $orNumber = array_key_exists('or_number', $data)
            ? (filled($data['or_number']) ? mb_trim((string) $data['or_number']) : null)
            : $credentialRequest->or_number;

        $feeAmount = array_key_exists('fee_amount', $data)
            ? (filled($data['fee_amount']) ? round((float) $data['fee_amount'], 2) : null)
            : $credentialRequest->fee_amount;

        $expectedReleaseAt = array_key_exists('expected_release_at', $data)
            ? (filled($data['expected_release_at']) ? (string) $data['expected_release_at'] : null)
            : $credentialRequest->expected_release_at?->toDateString();

        $now = now();
        $history = is_array($credentialRequest->history) ? $credentialRequest->history : [];
        $entryNote = $pickupInstructions
            ?: $registrarNotes
            ?: ($previousStatus !== $nextStatus
                ? "Status changed from {$previousStatus->label()} to {$nextStatus->label()}."
                : 'Registrar updated request details.');

        $history[] = [
            'status' => $nextStatus->value,
            'label' => $nextStatus->label(),
            'actor_name' => $reviewer->name,
            'note' => $entryNote,
            'at' => $now->toIso8601String(),
        ];

        $credentialRequest->forceFill([
            'status' => $nextStatus,
            'reviewed_by_user_id' => $reviewer->id,
            'registrar_notes' => $registrarNotes,
            'pickup_instructions' => $pickupInstructions,
            'fee_amount' => $feeAmount,
            'or_number' => $orNumber,
            'expected_release_at' => $expectedReleaseAt,
            'reviewed_at' => $credentialRequest->reviewed_at ?? $now,
            'ready_at' => $nextStatus === CredentialRequestStatus::ReadyForPickup
                ? ($credentialRequest->ready_at ?? $now)
                : $credentialRequest->ready_at,
            'released_at' => $nextStatus === CredentialRequestStatus::Released
                ? ($credentialRequest->released_at ?? $now)
                : $credentialRequest->released_at,
            'history' => $history,
        ])->save();

        $updated = $credentialRequest->fresh(['student', 'reviewer', 'user']) ?? $credentialRequest;

        if ($previousStatus !== $nextStatus || filled($pickupInstructions) || filled($registrarNotes)) {
            $this->notifyStudentOfUpdate($updated);
        }

        return $updated;
    }

    /**
     * @return array<string, mixed>
     */
    public function buildStudentPayload(Student $student): array
    {
        $currency = $this->currencySymbol();
        $requests = StudentCredentialRequest::withoutSchoolScope()
            ->with(['reviewer:id,name'])
            ->where('student_id', $student->id)
            ->latest('created_at')
            ->latest('id')
            ->limit(50)
            ->get();

        $serialized = $requests
            ->map(fn (StudentCredentialRequest $req): array => $this->serializeForStudent($req, $currency))
            ->values()
            ->all();

        $openCount = $requests->filter(static fn (StudentCredentialRequest $req): bool => $req->status->isOpen())->count();
        $readyCount = $requests->filter(static fn (StudentCredentialRequest $req): bool => $req->status === CredentialRequestStatus::ReadyForPickup)->count();
        $releasedCount = $requests->filter(static fn (StudentCredentialRequest $req): bool => $req->status === CredentialRequestStatus::Released)->count();

        return [
            'catalog' => $this->catalogForStudent($student),
            'release_methods' => CredentialReleaseMethod::options(),
            'clearance' => $this->clearanceSnapshot($student),
            'summary' => [
                'total' => $requests->count(),
                'open' => $openCount,
                'ready_for_pickup' => $readyCount,
                'released' => $releasedCount,
            ],
            'requests' => $serialized,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeForStudent(StudentCredentialRequest $req, ?string $currency = null): array
    {
        $currency ??= $this->currencySymbol();
        $fee = $req->fee_amount !== null ? (float) $req->fee_amount : null;
        $unpaidSnapshot = (float) ($req->unpaid_balance_snapshot ?? 0);

        return [
            'id' => (int) $req->id,
            'reference_number' => (string) $req->reference_number,
            'credential_type' => $req->credential_type->value,
            'credential_label' => $req->credential_type->label(),
            'credential_short_label' => $req->credential_type->shortLabel(),
            'estimated_turnaround' => $req->credential_type->estimatedTurnaround(),
            'copies' => (int) $req->copies,
            'purpose' => (string) $req->purpose,
            'release_method' => $req->release_method->value,
            'release_method_label' => $req->release_method->label(),
            'student_notes' => $req->student_notes,
            'status' => $req->status->value,
            'status_label' => $req->status->label(),
            'is_open' => $req->status->isOpen(),
            'can_cancel' => $req->status->canStudentCancel(),
            'clearance_status' => (string) $req->clearance_status_snapshot,
            'unpaid_balance_snapshot' => $unpaidSnapshot,
            'unpaid_balance_formatted' => $unpaidSnapshot > 0.0 ? $currency.number_format($unpaidSnapshot, 2) : null,
            'active_holds_snapshot' => (int) $req->active_holds_snapshot,
            'fee_amount' => $fee,
            'fee_amount_formatted' => $fee !== null && $fee > 0.0 ? $currency.number_format($fee, 2) : null,
            'or_number' => $req->or_number,
            'registrar_notes' => $req->registrar_notes,
            'pickup_instructions' => $req->pickup_instructions,
            'reviewer_name' => $req->reviewer?->name,
            'expected_release_at' => $req->expected_release_at?->toDateString(),
            'expected_release_label' => $req->expected_release_at?->format('M j, Y'),
            'ready_at' => $req->ready_at?->toIso8601String(),
            'released_at' => $req->released_at?->toIso8601String(),
            'created_at' => $req->created_at?->toIso8601String(),
            'created_at_label' => $req->created_at?->format('M j, Y · g:i A') ?? 'Recently',
            'updated_at' => $req->updated_at?->toIso8601String(),
            'history' => is_array($req->history) ? $req->history : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeForAdmin(StudentCredentialRequest $req, ?string $currency = null): array
    {
        $base = $this->serializeForStudent($req, $currency);
        $student = $req->student;
        $studentStatusRaw = $student?->status instanceof StudentStatus
            ? $student->status->value
            : (string) ($student?->status ?? '');

        return [
            ...$base,
            'student' => $student instanceof Student ? [
                'id' => (int) $student->id,
                'student_number' => (string) ($student->student_id ?? $student->id),
                'name' => (string) $student->full_name,
                'email' => $student->email,
                'program' => $student->Course?->code
                    ?? $student->Course?->title
                    ?? $student->shsStrand?->code
                    ?? $student->shsStrand?->name,
                'status' => $studentStatusRaw,
                'is_graduated' => $studentStatusRaw === StudentStatus::Graduated->value,
                'year_graduated' => $student->year_graduated !== null ? (int) $student->year_graduated : null,
            ] : null,
        ];
    }

    /**
     * Shared upcoming public/student/alumni events loader with per-user RSVP status.
     *
     * @return list<array<string, mixed>>
     */
    public function upcomingEventsForUser(User $user, int $limit = 12): array
    {
        try {
            if (! Schema::hasTable('events')) {
                return [];
            }

            $events = Event::query()
                ->whereIn('status', ['active', 'published', 'upcoming'])
                ->where(static function ($query): void {
                    $query->whereNull('visibility')
                        ->orWhereIn('visibility', ['public', 'students', 'alumni', 'all']);
                })
                ->where(static function ($query): void {
                    $todayStart = now()->startOfDay();
                    $query->where('end_datetime', '>=', $todayStart)
                        ->orWhere(static function ($fallback) use ($todayStart): void {
                            $fallback->whereNull('end_datetime')
                                ->where('start_datetime', '>=', $todayStart);
                        });
                })
                ->withCount(['attendingRsvps'])
                ->orderBy('start_datetime')
                ->limit($limit)
                ->get();

            if ($events->isEmpty()) {
                return [];
            }

            $rsvpByEventId = Schema::hasTable('event_rsvps')
                ? EventRsvp::query()
                    ->where('user_id', $user->id)
                    ->whereIn('event_id', $events->pluck('id')->all())
                    ->get()
                    ->keyBy('event_id')
                : collect();

            return $events->map(static function (Event $event) use ($rsvpByEventId): array {
                /** @var EventRsvp|null $rsvp */
                $rsvp = $rsvpByEventId->get($event->id);
                $start = $event->start_datetime;
                $end = $event->end_datetime;
                $dateLabel = $start !== null
                    ? ($end !== null && ! $start->isSameDay($end)
                        ? $start->format('M j').'–'.$end->format('M j, Y')
                        : $start->format('M j, Y'))
                    : 'Upcoming';
                $timeLabel = (bool) $event->is_all_day
                    ? 'All day'
                    : ($start !== null
                        ? ($end !== null
                            ? $start->format('g:i A').' – '.$end->format('g:i A')
                            : $start->format('g:i A'))
                        : 'TBA');

                $rsvpResponse = $rsvp?->response;

                return [
                    'id' => (int) $event->id,
                    'title' => (string) $event->title,
                    'description' => (string) ($event->description ?? ''),
                    'category' => ucfirst(str_replace('_', ' ', (string) ($event->category ?: $event->type ?: 'Campus Event'))),
                    'location' => (string) ($event->location ?: 'Campus Grounds'),
                    'start_at' => $start?->toIso8601String(),
                    'end_at' => $end?->toIso8601String(),
                    'date_label' => $dateLabel,
                    'time_label' => $timeLabel,
                    'requires_rsvp' => (bool) ($event->requires_rsvp ?? false),
                    'rsvp_status' => is_string($rsvpResponse) ? $rsvpResponse : null,
                    'is_attending' => $rsvpResponse === 'attending',
                    'attendees_count' => (int) ($event->attending_rsvps_count ?? 0),
                    'max_attendees' => $event->max_attendees !== null ? (int) $event->max_attendees : null,
                ];
            })->values()->all();
        } catch (Throwable) {
            return [];
        }
    }

    private function generateReferenceNumber(): string
    {
        $year = now()->format('Y');
        $prefix = "CR-{$year}-";

        $latest = StudentCredentialRequest::withoutSchoolScope()
            ->where('reference_number', 'like', $prefix.'%')
            ->orderByDesc('id')
            ->value('reference_number');

        $nextSeq = 1;
        if (is_string($latest) && preg_match('/^CR-\d{4}-(\d+)$/', $latest, $matches) === 1) {
            $nextSeq = ((int) $matches[1]) + 1;
        }

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $candidate = sprintf('%s%05d', $prefix, $nextSeq + $attempt);
            if (! StudentCredentialRequest::withoutSchoolScope()->where('reference_number', $candidate)->exists()) {
                return $candidate;
            }
        }

        return $prefix.mb_strtoupper(Str::random(6));
    }

    private function notifyRegistrarsOfSubmission(StudentCredentialRequest $credentialRequest): void
    {
        try {
            if (! Schema::hasTable('notifications')) {
                return;
            }

            $recipients = User::query()
                ->whereIn('role', [
                    UserRole::Registrar->value,
                    UserRole::AssistantRegistrar->value,
                    UserRole::Admin->value,
                ])
                ->when($credentialRequest->school_id !== null, static function ($query) use ($credentialRequest): void {
                    $query->where(static function ($nested) use ($credentialRequest): void {
                        $nested->where('school_id', $credentialRequest->school_id)
                            ->orWhereNull('school_id');
                    });
                })
                ->limit(25)
                ->get();

            if ($recipients->isNotEmpty()) {
                Notification::send($recipients, new StudentCredentialRequestSubmittedNotification($credentialRequest));
            }
        } catch (Throwable) {
            // Never fail credential submission if notification delivery encounters an issue.
        }
    }

    private function notifyStudentOfUpdate(StudentCredentialRequest $credentialRequest): void
    {
        try {
            if (! Schema::hasTable('notifications')) {
                return;
            }

            $recipient = $credentialRequest->user;
            if (! $recipient instanceof User && $credentialRequest->student?->user_id !== null) {
                $recipient = User::query()->find($credentialRequest->student->user_id);
            }

            if ($recipient instanceof User) {
                $recipient->notify(new StudentCredentialRequestStatusNotification($credentialRequest));
            }
        } catch (Throwable) {
            // Never fail status transition if notification delivery encounters an issue.
        }
    }
}
