<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class TransactionAcademicPeriodReconciliationService
{
    /**
     * Inspect historical unattributed transactions and optionally apply unambiguous
     * period attributions without modifying ambiguous rows or historical dates.
     *
     * @return array{
     *     scanned: int,
     *     reconciled: list<array<string, mixed>>,
     *     ambiguous: list<array<string, mixed>>,
     *     already_attributed: int,
     *     applied: bool
     * }
     */
    public function reconcile(bool $apply = false, ?User $actor = null): array
    {
        $alreadyAttributed = Transaction::query()
            ->where(static fn ($q) => $q->whereNotNull('school_year')->whereNotNull('semester'))
            ->count();

        $reconciled = [];
        $ambiguous = [];
        $scanned = 0;

        Transaction::query()
            ->unattributedPeriod()
            ->with([
                'studentTransactions' => static fn ($q) => $q->with([
                    'student' => static fn ($s) => $s->withoutSchoolScope()->select(['id', 'school_id']),
                ]),
                'paymentAllocations' => static fn ($q) => $q->with([
                    'enrollment' => static fn ($e) => $e->withoutSchoolScope()->withTrashed()->select(['id', 'school_year', 'semester']),
                    'tuition' => static fn ($t) => $t->withTrashed()->select(['id', 'school_year', 'semester']),
                ]),
                'tuitionUpdateRequests:id,resolved_transaction_id,school_year,semester',
            ])
            ->orderBy('id')
            ->chunkById(200, function ($transactions) use ($apply, $actor, &$reconciled, &$ambiguous, &$scanned): void {
                foreach ($transactions as $transaction) {
                    $scanned++;
                    $resolution = $this->resolveCandidatePeriod($transaction);

                    if ($resolution['status'] === 'unambiguous') {
                        $entry = [
                            'transaction_id' => $transaction->id,
                            'school_year' => $resolution['school_year'],
                            'semester' => $resolution['semester'],
                            'source' => $resolution['source'],
                            'note' => $resolution['note'],
                        ];

                        if ($apply) {
                            $updated = Transaction::query()
                                ->whereKey($transaction->id)
                                ->unattributedPeriod()
                                ->where(static fn ($q) => $q->whereNull('academic_period_source')->orWhere('academic_period_source', '!=', Transaction::PERIOD_SOURCE_MANUAL))
                                ->update([
                                    'school_year' => $resolution['school_year'],
                                    'semester' => $resolution['semester'],
                                    'academic_period_source' => $resolution['source'],
                                    'period_reconciled_at' => now(),
                                    'period_reconciled_by' => $actor?->id,
                                    'period_reconciliation_note' => $resolution['note'],
                                ]);

                            if ($updated === 0) {
                                continue;
                            }
                        }

                        $reconciled[] = $entry;
                    } else {
                        $entry = [
                            'transaction_id' => $transaction->id,
                            'reason' => $resolution['note'],
                            'candidates' => $resolution['candidates'],
                        ];

                        if ($apply) {
                            $updated = Transaction::query()
                                ->whereKey($transaction->id)
                                ->unattributedPeriod()
                                ->where(static fn ($q) => $q->whereNull('academic_period_source')->orWhere('academic_period_source', '!=', Transaction::PERIOD_SOURCE_MANUAL))
                                ->update([
                                    'academic_period_source' => Transaction::PERIOD_SOURCE_AMBIGUOUS,
                                    'period_reconciled_at' => now(),
                                    'period_reconciled_by' => $actor?->id,
                                    'period_reconciliation_note' => $resolution['note'],
                                ]);

                            if ($updated === 0) {
                                continue;
                            }
                        }

                        $ambiguous[] = $entry;
                    }
                }
            });

        return [
            'scanned' => $scanned,
            'reconciled' => $reconciled,
            'ambiguous' => $ambiguous,
            'already_attributed' => $alreadyAttributed,
            'applied' => $apply,
        ];
    }

    /**
     * Explicitly assign a verified academic period to a historical transaction with an audit note.
     */
    public function assignExplicitPeriod(
        Transaction $transaction,
        string $schoolYear,
        int $semester,
        User $actor,
        string $note,
        ?StudentEnrollment $enrollment = null,
        bool $forceOverwrite = false,
    ): Transaction {
        $normalized = GeneralSettingsService::normalizeSchoolYear($schoolYear);
        if (preg_match('/^(\d{4}) - (\d{4})$/', $normalized, $matches) !== 1 || (int) $matches[2] !== (int) $matches[1] + 1) {
            throw new InvalidArgumentException("Invalid school year [{$schoolYear}]. Expected consecutive YYYY - YYYY format.");
        }

        if (! \App\Support\AcademicTerm::isSupported($semester)) {
            throw new InvalidArgumentException("Invalid semester [{$semester}]. Supported values are 1, 2, or 3.");
        }

        $cleanNote = mb_trim($note);
        if ($cleanNote === '') {
            throw new InvalidArgumentException('An audit note is required when manually reconciling a transaction academic period.');
        }

        if (! $forceOverwrite && $transaction->school_year !== null && $transaction->semester !== null) {
            throw new InvalidArgumentException(sprintf(
                'Transaction #%d already has an explicit academic period (%s, Semester %d). Pass forceOverwrite to replace it.',
                $transaction->id,
                $transaction->school_year,
                $transaction->semester,
            ));
        }

        if ($enrollment instanceof StudentEnrollment) {
            $enrollmentYear = $enrollment->school_year !== null ? GeneralSettingsService::normalizeSchoolYear((string) $enrollment->school_year) : null;
            $enrollmentSem = $enrollment->semester !== null ? (int) $enrollment->semester : null;
            if ($enrollmentYear !== $normalized || $enrollmentSem !== $semester) {
                throw new InvalidArgumentException(sprintf(
                    'Supplied enrollment #%d belongs to (%s, Semester %s), which conflicts with requested period (%s, Semester %d).',
                    $enrollment->id,
                    $enrollmentYear ?? 'null',
                    $enrollmentSem ?? 'null',
                    $normalized,
                    $semester,
                ));
            }
        }

        $linkedPeriods = $this->collectLinkedPeriods($transaction);
        foreach ($linkedPeriods as $linkedPeriod) {
            if ($linkedPeriod['school_year'] !== $normalized || $linkedPeriod['semester'] !== $semester) {
                throw new InvalidArgumentException(sprintf(
                    'Transaction #%d is already linked to period (%s, Semester %d) via %s, which conflicts with requested period (%s, Semester %d).',
                    $transaction->id,
                    $linkedPeriod['school_year'],
                    $linkedPeriod['semester'],
                    $linkedPeriod['source'],
                    $normalized,
                    $semester,
                ));
            }
        }

        return DB::transaction(static function () use ($transaction, $normalized, $semester, $actor, $cleanNote, $enrollment): Transaction {
            $transaction->forceFill([
                'school_year' => $normalized,
                'semester' => $semester,
                'academic_period_source' => Transaction::PERIOD_SOURCE_MANUAL,
                'period_reconciled_at' => now(),
                'period_reconciled_by' => $actor->id,
                'period_reconciliation_note' => $cleanNote,
            ])->save();

            if ($enrollment instanceof StudentEnrollment) {
                $transaction->studentTransactions()
                    ->whereNull('student_enrollment_id')
                    ->where('student_id', $enrollment->student_id)
                    ->update(['student_enrollment_id' => $enrollment->id]);
            }

            return $transaction->refresh();
        });
    }

    /**
     * Collect all valid academic periods already linked to a transaction via enrollment,
     * payment allocations, or tuition update requests (including soft-deleted historical rows).
     *
     * @return list<array{school_year: string, semester: int, source: string}>
     */
    private function collectLinkedPeriods(Transaction $transaction): array
    {
        $periods = [];

        $enrollmentLinks = $transaction->studentTransactions()
            ->whereNotNull('student_enrollment_id')
            ->with(['enrollment' => static fn ($q) => $q->withoutSchoolScope()->withTrashed()->select(['id', 'school_year', 'semester'])])
            ->get();
        foreach ($enrollmentLinks as $st) {
            $enrollment = $st->enrollment;
            if ($enrollment?->school_year !== null && $enrollment->semester !== null && \App\Support\AcademicTerm::isSupported((int) $enrollment->semester)) {
                $sy = GeneralSettingsService::normalizeSchoolYear((string) $enrollment->school_year);
                $sem = (int) $enrollment->semester;
                $periods["{$sy}|{$sem}|enrollment"] = ['school_year' => $sy, 'semester' => $sem, 'source' => 'enrollment'];
            }
        }

        $allocations = $transaction->paymentAllocations()
            ->with([
                'enrollment' => static fn ($q) => $q->withoutSchoolScope()->withTrashed()->select(['id', 'school_year', 'semester']),
                'tuition' => static fn ($q) => $q->withTrashed()->select(['id', 'school_year', 'semester']),
            ])
            ->get();
        foreach ($allocations as $alloc) {
            $target = $alloc->enrollment ?? $alloc->tuition;
            if ($target?->school_year !== null && $target->semester !== null && \App\Support\AcademicTerm::isSupported((int) $target->semester)) {
                $sy = GeneralSettingsService::normalizeSchoolYear((string) $target->school_year);
                $sem = (int) $target->semester;
                $periods["{$sy}|{$sem}|allocation"] = ['school_year' => $sy, 'semester' => $sem, 'source' => 'allocation'];
            }
        }

        $requests = $transaction->tuitionUpdateRequests()
            ->whereNotNull('school_year')
            ->whereNotNull('semester')
            ->get(['id', 'resolved_transaction_id', 'school_year', 'semester']);
        foreach ($requests as $req) {
            if (\App\Support\AcademicTerm::isSupported((int) $req->semester)) {
                $sy = GeneralSettingsService::normalizeSchoolYear((string) $req->school_year);
                $sem = (int) $req->semester;
                $periods["{$sy}|{$sem}|tuition_request"] = ['school_year' => $sy, 'semester' => $sem, 'source' => 'tuition_request'];
            }
        }

        return array_values($periods);
    }

    /**
     * @return array{
     *     status: 'unambiguous'|'ambiguous',
     *     school_year: ?string,
     *     semester: ?int,
     *     source: ?string,
     *     note: string,
     *     candidates: list<array<string, mixed>>
     * }
     */
    private function resolveCandidatePeriod(Transaction $transaction): array
    {
        $studentIds = $transaction->studentTransactions
            ->pluck('student_id')
            ->filter()
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values();

        if ($studentIds->isEmpty()) {
            return [
                'status' => 'ambiguous',
                'school_year' => null,
                'semester' => null,
                'source' => null,
                'note' => 'No linked student, enrollment, allocation, or tuition update request found; manual review required.',
                'candidates' => [],
            ];
        }

        if ($studentIds->count() > 1) {
            return [
                'status' => 'ambiguous',
                'school_year' => null,
                'semester' => null,
                'source' => null,
                'note' => 'Transaction references multiple students without explicit period links; manual review required.',
                'candidates' => $studentIds->map(static fn (int $id): array => ['student_id' => $id])->all(),
            ];
        }

        $studentId = $studentIds->first();
        $enrollments = StudentEnrollment::withoutSchoolScope()
            ->withTrashed()
            ->where('student_id', $studentId)
            ->whereNotNull('school_year')
            ->whereNotNull('semester')
            ->orderBy('id')
            ->get(['id', 'school_year', 'semester', 'created_at']);

        $uniquePeriods = [];
        foreach ($enrollments as $enrollment) {
            $sy = GeneralSettingsService::normalizeSchoolYear((string) $enrollment->school_year);
            $sem = (int) $enrollment->semester;
            if (! \App\Support\AcademicTerm::isSupported($sem)) {
                continue;
            }
            $uniquePeriods["{$sy}|{$sem}"] = [
                'enrollment_id' => $enrollment->id,
                'school_year' => $sy,
                'semester' => $sem,
                'created_at' => $enrollment->created_at?->toDateString(),
            ];
        }

        $tuitions = StudentTuition::withTrashed()
            ->where('student_id', $studentId)
            ->whereNotNull('school_year')
            ->whereNotNull('semester')
            ->orderBy('id')
            ->get(['id', 'school_year', 'semester']);

        foreach ($tuitions as $tuition) {
            $sy = GeneralSettingsService::normalizeSchoolYear((string) $tuition->school_year);
            $sem = (int) $tuition->semester;
            if (! \App\Support\AcademicTerm::isSupported($sem)) {
                continue;
            }
            $uniquePeriods["{$sy}|{$sem}"] ??= [
                'tuition_id' => $tuition->id,
                'school_year' => $sy,
                'semester' => $sem,
            ];
        }

        $candidates = array_values($uniquePeriods);

        if (count($candidates) === 1) {
            $only = $candidates[0];

            return [
                'status' => 'unambiguous',
                'school_year' => $only['school_year'],
                'semester' => $only['semester'],
                'source' => Transaction::PERIOD_SOURCE_RECONCILED_ENROLLMENT,
                'note' => sprintf(
                    'Unambiguously attributed to the student\'s sole academic period (%s, Semester %d).',
                    $only['school_year'],
                    $only['semester'],
                ),
                'candidates' => $candidates,
            ];
        }

        if ($candidates === []) {
            return [
                'status' => 'ambiguous',
                'school_year' => null,
                'semester' => null,
                'source' => null,
                'note' => sprintf('Student #%d has no enrollments or tuitions with an explicit academic period.', $studentId),
                'candidates' => [],
            ];
        }

        $txDate = $transaction->transaction_date ?? $transaction->created_at;
        $dateHint = $txDate instanceof Carbon ? $txDate->toDateString() : 'unknown';

        return [
            'status' => 'ambiguous',
            'school_year' => null,
            'semester' => null,
            'source' => null,
            'note' => sprintf(
                'Student #%d has %d distinct academic periods (payment date %s); refusing to guess overlapping/multiple terms.',
                $studentId,
                count($candidates),
                $dateHint,
            ),
            'candidates' => $candidates,
        ];
    }
}
