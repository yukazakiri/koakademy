<?php

declare(strict_types=1);

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use App\Models\Concerns\HasAcademicPeriodScope;
use App\Services\GeneralSettingsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Override;

/**
 * Class Transaction
 *
 * @property-read Collection<int, AdminTransaction> $adminTransactions
 * @property-read int|null $admin_transactions_count
 * @property-read array $academic_period
 * @property-read float $raw_total_amount
 * @property-read string $student_course
 * @property-read mixed $student_email
 * @property-read mixed $student_full_name
 * @property-read mixed $student_id
 * @property-read mixed $student_personal_contact
 * @property-read string|float $total_amount
 * @property-read string $transaction_type_string
 * @property-read Collection<int, Student> $student
 * @property-read int|null $student_count
 * @property-read Collection<int, StudentTransaction> $studentTransactions
 * @property-read int|null $student_transactions_count
 *
 * @method static Builder<static>|Transaction dateRange($startDate = null, $endDate = null)
 * @method static Builder<static>|Transaction forAcademicPeriod(string $schoolYear, int $semester)
 * @method static Builder<static>|Transaction forCampusAcademicPeriod(string $schoolYear, int $semester, ?int $schoolId)
 * @method static Builder<static>|Transaction newModelQuery()
 * @method static Builder<static>|Transaction newQuery()
 * @method static Builder<static>|Transaction query()
 * @method static Builder<static>|Transaction sort($field = 'created_at', $direction = 'desc')
 * @method static Builder<static>|Transaction status($status = null)
 *
 * @mixin \Eloquent
 */
final class Transaction extends Model
{
    public const string PERIOD_SOURCE_EXPLICIT = 'explicit';

    public const string PERIOD_SOURCE_ENROLLMENT = 'enrollment';

    public const string PERIOD_SOURCE_ALLOCATION = 'allocation';

    public const string PERIOD_SOURCE_TUITION_REQUEST = 'tuition_request';

    public const string PERIOD_SOURCE_RECONCILED_ENROLLMENT = 'reconciled_enrollment';

    public const string PERIOD_SOURCE_MANUAL = 'manual_reconciliation';

    public const string PERIOD_SOURCE_AMBIGUOUS = 'ambiguous';

    #[Override]
    protected $table = 'transactions';

    #[Override]
    protected $fillable = [
        'description',
        'payment_method',
        'status',
        'transaction_date',
        'school_year',
        'semester',
        'academic_period_source',
        'period_reconciled_at',
        'period_reconciled_by',
        'period_reconciliation_note',
        'transaction_number',
        'transaction_type',
        'settlements',
        'invoicenumber',
        'signature',
        'user_id',
        'receipt_email_status',
        'receipt_email_delivery_id',
        'receipt_email_recipient',
        'receipt_emailed_at',
        'receipt_email_failed_at',
        'receipt_email_error',
    ];

    public function student()
    {
        return $this->belongsToMany(Student::class, 'student_transactions', 'transaction_id', 'student_id');
    }

    /** @return HasMany<StudentTransaction, $this> */
    public function studentTransactions(): HasMany
    {
        return $this->hasMany(StudentTransaction::class, 'transaction_id');
    }

    /** @return HasMany<FinancialDocumentIssuance, $this> */
    public function financialDocuments(): HasMany
    {
        return $this->hasMany(FinancialDocumentIssuance::class);
    }

    public function adminTransactions()
    {
        return $this->hasMany(AdminTransaction::class, 'transaction_id');
    }

    /** @return HasMany<PaymentAllocation, $this> */
    public function paymentAllocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class, 'transaction_id');
    }

    /** @return HasMany<StudentTuitionUpdateRequest, $this> */
    public function tuitionUpdateRequests(): HasMany
    {
        return $this->hasMany(StudentTuitionUpdateRequest::class, 'resolved_transaction_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function periodReconciledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'period_reconciled_by');
    }

    protected static function boot(): void
    {
        parent::boot();

        self::creating(function ($transaction): void {
            $transaction->transaction_number = null; // Set to null initially
        });

        self::created(function ($transaction): void {
            $randomNumber = mt_rand(1000000000, 9999999999); // 10 digit random number
            $transaction->update(['transaction_number' => $randomNumber]);
        });

        self::deleting(function ($transaction): void {
            $transaction->studentTransactions()->delete();
            $transaction->adminTransactions()->delete();
        });
    }

    protected function transactionTypeString(): Attribute
    {
        return Attribute::make(get: fn (): string => ucwords(str_replace('_', ' ', $this->transaction_type)));
    }

    protected function studentFullName(): Attribute
    {
        return Attribute::make(get: function () {
            $student = $this->student()->first();

            return $student->full_name ?? 'No Name Found';
        });
    }

    protected function studentCourse(): Attribute
    {
        return Attribute::make(get: function (): string {
            $student = $this->student()->first();

            return $student->course->code.' '.$student->academic_year;
        });
    }

    protected function studentEmail(): Attribute
    {
        return Attribute::make(get: function () {
            $student = $this->student()->first();

            return $student->email;
        });
    }

    protected function studentPersonalContact(): Attribute
    {
        return Attribute::make(get: function () {
            $student = $this->student()->first();

            return $student->studentContactsInfo->personal_contact ?? '';
        });
    }

    protected function studentId(): Attribute
    {
        return Attribute::make(get: function () {
            $student = $this->student()->first();

            return $student->id ?? 'No ID Found';
        });
    }

    protected function totalAmount(): Attribute
    {
        return Attribute::make(get: function (): float|string {
            $settlements = $this->settlements;
            if (is_string($settlements)) {
                $settlements = json_decode($settlements, true);
            }

            if (! is_array($settlements)) {
                return 0.00;
            }

            $total = array_reduce(array_values($settlements), fn ($carry, $value): float => $carry + (float) $value, 0.0);

            return number_format($total, 2);
        });
    }

    /**
     * Scope a query to sort transactions by a specific field.
     *
     * @param  Builder  $query
     * @param  string  $field
     * @param  string  $direction
     * @return Builder
     */
    protected function scopeSort($query, $field = 'created_at', $direction = 'desc')
    {
        $allowedFields = [
            'invoicenumber',
            'description',
            'transaction_date',
            'created_at',
            'status',
            'transaction_number',
        ];

        $field = in_array($field, $allowedFields) ? $field : 'created_at';
        $direction = in_array(mb_strtolower($direction), ['asc', 'desc']) ? $direction : 'desc';

        // Qualify created_at to avoid ambiguity in joins
        if ($field === 'created_at') {
            $field = 'transactions.created_at';
        }

        return $query->orderBy($field, $direction);
    }

    /**
     * Scope a query to filter transactions by date range.
     *
     * @param  Builder  $query
     * @param  string|null  $startDate
     * @param  string|null  $endDate
     * @return Builder
     */
    protected function scopeDateRange($query, $startDate = null, $endDate = null)
    {
        if ($startDate) {
            $query->whereDate('transactions.created_at', '>=', $startDate);
        }

        if ($endDate) {
            $query->whereDate('transactions.created_at', '<=', $endDate);
        }

        return $query;
    }

    /**
     * Scope a query to filter transactions by status.
     *
     * @param  Builder  $query
     * @param  string  $status
     * @return Builder
     */
    protected function scopeStatus($query, $status = null)
    {
        if ($status) {
            return $query->where('status', $status);
        }

        return $query;
    }

    protected function tuitionAmount(): Attribute
    {
        return Attribute::make(get: function (): float {
            $settlements = $this->settlements;
            if (is_string($settlements)) {
                $settlements = json_decode($settlements, true);
            }

            if (! is_array($settlements)) {
                return 0.00;
            }

            // Only count if it's explicitly for tuition_fee
            return isset($settlements['tuition_fee']) ? (float) $settlements['tuition_fee'] : 0.00;
        });
    }

    /**
     * Get the raw numeric value of the total amount.
     */
    protected function rawTotalAmount(): Attribute
    {
        return Attribute::make(get: function (): float {
            $settlements = $this->settlements;
            if (is_string($settlements)) {
                $settlements = json_decode($settlements, true);
            }

            if (! is_array($settlements)) {
                return 0.00;
            }

            return array_reduce(array_values($settlements), fn ($carry, $value): float => $carry + (float) $value, 0.0);
        });
    }

    /**
     * Resolve the explicit academic period this transaction belongs to.
     *
     * Precedence:
     * 1. Linked student_transactions -> enrollment
     * 2. Linked payment_allocations -> enrollment / tuition
     * 3. Linked student_tuition_update_requests
     * 4. Explicit transactions.school_year + transactions.semester columns
     *
     * Never guesses a semester from created_at calendar months.
     */
    protected function academicPeriod(): Attribute
    {
        return Attribute::make(get: function (): array {
            $enrollmentPeriods = $this->collectUniquePeriods(
                $this->relationLoaded('studentTransactions')
                    ? $this->studentTransactions->map(fn (StudentTransaction $st): ?array => $st->enrollment ? [
                        'school_year' => $st->enrollment->school_year,
                        'semester' => $st->enrollment->semester,
                    ] : null)
                    : $this->studentTransactions()
                        ->whereNotNull('student_enrollment_id')
                        ->with(['enrollment' => static fn ($q) => $q->withoutSchoolScope()->withTrashed()->select(['id', 'school_year', 'semester'])])
                        ->get()
                        ->map(fn (StudentTransaction $st): ?array => $st->enrollment ? [
                            'school_year' => $st->enrollment->school_year,
                            'semester' => $st->enrollment->semester,
                        ] : null)
            );
            if ($enrollmentPeriods !== []) {
                return $this->finalizeResolvedPeriods($enrollmentPeriods, self::PERIOD_SOURCE_ENROLLMENT);
            }

            $allocationRows = $this->relationLoaded('paymentAllocations')
                ? $this->paymentAllocations
                : $this->paymentAllocations()
                    ->with([
                        'enrollment' => static fn ($q) => $q->withoutSchoolScope()->withTrashed()->select(['id', 'school_year', 'semester']),
                        'tuition' => static fn ($q) => $q->withTrashed()->select(['id', 'school_year', 'semester']),
                    ])
                    ->get();
            $allocationPeriods = $this->collectUniquePeriods(
                $allocationRows->map(static function (PaymentAllocation $allocation): ?array {
                    if ($allocation->enrollment) {
                        return [
                            'school_year' => $allocation->enrollment->school_year,
                            'semester' => $allocation->enrollment->semester,
                        ];
                    }
                    if ($allocation->tuition) {
                        return [
                            'school_year' => $allocation->tuition->school_year,
                            'semester' => $allocation->tuition->semester,
                        ];
                    }

                    return null;
                })
            );
            if ($allocationPeriods !== []) {
                return $this->finalizeResolvedPeriods($allocationPeriods, self::PERIOD_SOURCE_ALLOCATION);
            }

            $requestRows = $this->relationLoaded('tuitionUpdateRequests')
                ? $this->tuitionUpdateRequests
                : $this->tuitionUpdateRequests()->select(['id', 'resolved_transaction_id', 'school_year', 'semester'])->get();
            $requestPeriods = $this->collectUniquePeriods(
                $requestRows->map(static fn (StudentTuitionUpdateRequest $req): array => [
                    'school_year' => $req->school_year,
                    'semester' => $req->semester,
                ])
            );
            if ($requestPeriods !== []) {
                return $this->finalizeResolvedPeriods($requestPeriods, self::PERIOD_SOURCE_TUITION_REQUEST);
            }

            if ($this->school_year !== null && $this->semester !== null) {
                $parsed = $this->parseSchoolYearRange((string) $this->school_year);
                $sem = (int) $this->semester;
                if ($parsed !== null && \App\Support\AcademicTerm::isSupported($sem)) {
                    return [
                        'school_year' => GeneralSettingsService::normalizeSchoolYear($parsed[0].' - '.$parsed[1]),
                        'semester' => $sem,
                        'source' => (string) ($this->academic_period_source ?: self::PERIOD_SOURCE_EXPLICIT),
                        'ambiguous' => false,
                    ];
                }
            }

            $source = $this->academic_period_source === self::PERIOD_SOURCE_AMBIGUOUS
                ? self::PERIOD_SOURCE_AMBIGUOUS
                : 'unattributed';

            return [
                'school_year' => null,
                'semester' => null,
                'source' => $source,
                'ambiguous' => $source === self::PERIOD_SOURCE_AMBIGUOUS,
            ];
        });
    }

    /**
     * Scope transactions strictly by explicit academic period attribution (enrollment,
     * payment allocation, tuition update request, or explicit school_year/semester columns).
     * Mirrors academicPeriod precedence and includes archived enrollments/tuitions.
     * Never infers overlapping calendar-month windows from created_at.
     */
    protected function scopeForAcademicPeriod(Builder $query, string $schoolYear, int $semester): Builder
    {
        $parsedSchoolYear = $this->parseSchoolYearRange($schoolYear);

        if ($parsedSchoolYear === null || ! \App\Support\AcademicTerm::isSupported($semester)) {
            return $query->whereNull('transactions.id');
        }

        $canonicalSchoolYear = $parsedSchoolYear[0].' - '.$parsedSchoolYear[1];
        $variants = HasAcademicPeriodScope::schoolYearVariants($canonicalSchoolYear);

        return $query->where(static function (Builder $period) use ($canonicalSchoolYear, $semester, $variants): void {
            $hasEnrollmentAttribution = static fn (Builder $q): Builder => $q->whereHas(
                'studentTransactions.enrollment',
                static fn (Builder $e): Builder => $e->withoutSchoolScope()->withTrashed()->whereNotNull('school_year')->whereIn('semester', [1, 2, 3]),
            );
            $hasAllocationAttribution = static fn (Builder $q): Builder => $q->whereHas(
                'paymentAllocations',
                static fn (Builder $pa): Builder => $pa->where(static function (Builder $target): void {
                    $target->whereHas('enrollment', static fn (Builder $e): Builder => $e->withoutSchoolScope()->withTrashed()->whereNotNull('school_year')->whereIn('semester', [1, 2, 3]))
                        ->orWhereHas('tuition', static fn (Builder $t): Builder => $t->withTrashed()->whereNotNull('school_year')->whereIn('semester', [1, 2, 3]));
                }),
            );

            $period->whereHas('studentTransactions.enrollment', static function (Builder $enrollment) use ($canonicalSchoolYear, $semester): void {
                $enrollment->withoutSchoolScope()->withTrashed()->forAcademicPeriod($canonicalSchoolYear, $semester);
            })->orWhere(static function (Builder $allocBranch) use ($canonicalSchoolYear, $semester, $variants, $hasEnrollmentAttribution): void {
                $allocBranch->whereNot($hasEnrollmentAttribution)
                    ->whereHas('paymentAllocations', static function (Builder $alloc) use ($canonicalSchoolYear, $semester, $variants): void {
                        $alloc->where(static function (Builder $target) use ($canonicalSchoolYear, $semester, $variants): void {
                            $target->whereHas('enrollment', static function (Builder $enrollment) use ($canonicalSchoolYear, $semester): void {
                                $enrollment->withoutSchoolScope()->withTrashed()->forAcademicPeriod($canonicalSchoolYear, $semester);
                            })->orWhereHas('tuition', static function (Builder $tuition) use ($variants, $semester): void {
                                $tuition->withTrashed()->whereIn('school_year', $variants)->where('semester', $semester);
                            });
                        });
                    });
            })->orWhere(static function (Builder $requestBranch) use ($variants, $semester, $hasEnrollmentAttribution, $hasAllocationAttribution): void {
                $requestBranch->whereNot($hasEnrollmentAttribution)
                    ->whereNot($hasAllocationAttribution)
                    ->whereHas('tuitionUpdateRequests', static function (Builder $request) use ($variants, $semester): void {
                        $request->whereIn('school_year', $variants)->where('semester', $semester);
                    });
            })->orWhere(static function (Builder $explicit) use ($variants, $semester): void {
                $explicit->whereIn('transactions.school_year', $variants)
                    ->where('transactions.semester', $semester)
                    ->whereDoesntHave('studentTransactions', static fn (Builder $st): Builder => $st->whereNotNull('student_enrollment_id'))
                    ->whereDoesntHave('paymentAllocations', static fn (Builder $pa): Builder => $pa->where(static function (Builder $linked): void {
                        $linked->whereNotNull('student_enrollment_id')->orWhereNotNull('student_tuition_id');
                    }))
                    ->whereDoesntHave('tuitionUpdateRequests', static fn (Builder $req): Builder => $req->whereNotNull('school_year')->whereNotNull('semester'));
            });
        });
    }

    protected function scopeForCampusAcademicPeriod(Builder $query, string $schoolYear, int $semester, ?int $schoolId): Builder
    {
        if ($schoolId === null) {
            return $this->scopeForAcademicPeriod($query, $schoolYear, $semester);
        }

        $parsedSchoolYear = $this->parseSchoolYearRange($schoolYear);

        if ($parsedSchoolYear === null || ! \App\Support\AcademicTerm::isSupported($semester)) {
            return $query->whereNull('transactions.id');
        }

        $canonicalSchoolYear = $parsedSchoolYear[0].' - '.$parsedSchoolYear[1];
        $variants = HasAcademicPeriodScope::schoolYearVariants($canonicalSchoolYear);

        return $query->where(static function (Builder $period) use ($canonicalSchoolYear, $semester, $variants, $schoolId): void {
            $hasEnrollmentAttribution = static fn (Builder $q): Builder => $q->whereHas(
                'studentTransactions.enrollment',
                static fn (Builder $e): Builder => $e->withoutSchoolScope()->withTrashed()->whereNotNull('school_year')->whereIn('semester', [1, 2, 3]),
            );
            $hasAllocationAttribution = static fn (Builder $q): Builder => $q->whereHas(
                'paymentAllocations',
                static fn (Builder $pa): Builder => $pa->where(static function (Builder $target): void {
                    $target->whereHas('enrollment', static fn (Builder $e): Builder => $e->withoutSchoolScope()->withTrashed()->whereNotNull('school_year')->whereIn('semester', [1, 2, 3]))
                        ->orWhereHas('tuition', static fn (Builder $t): Builder => $t->withTrashed()->whereNotNull('school_year')->whereIn('semester', [1, 2, 3]));
                }),
            );

            $period->whereHas('studentTransactions.enrollment', static function (Builder $enrollment) use ($canonicalSchoolYear, $semester, $schoolId): void {
                $enrollment->withoutSchoolScope()->withTrashed()
                    ->forAcademicPeriod($canonicalSchoolYear, $semester)
                    ->where('school_id', $schoolId);
            })->orWhere(static function (Builder $allocBranch) use ($canonicalSchoolYear, $semester, $variants, $schoolId, $hasEnrollmentAttribution): void {
                $allocBranch->whereNot($hasEnrollmentAttribution)
                    ->whereHas('paymentAllocations', static function (Builder $alloc) use ($canonicalSchoolYear, $semester, $variants, $schoolId): void {
                        $alloc->where(static function (Builder $target) use ($canonicalSchoolYear, $semester, $variants, $schoolId): void {
                            $target->whereHas('enrollment', static function (Builder $enrollment) use ($canonicalSchoolYear, $semester, $schoolId): void {
                                $enrollment->withoutSchoolScope()->withTrashed()
                                    ->forAcademicPeriod($canonicalSchoolYear, $semester)
                                    ->where('school_id', $schoolId);
                            })->orWhereHas('tuition', static function (Builder $tuition) use ($variants, $semester, $schoolId): void {
                                $tuition->withTrashed()->whereIn('school_year', $variants)
                                    ->where('semester', $semester)
                                    ->whereHas('student', static fn (Builder $s): Builder => $s->withoutSchoolScope()->where('school_id', $schoolId));
                            });
                        });
                    });
            })->orWhere(static function (Builder $requestBranch) use ($variants, $semester, $schoolId, $hasEnrollmentAttribution, $hasAllocationAttribution): void {
                $requestBranch->whereNot($hasEnrollmentAttribution)
                    ->whereNot($hasAllocationAttribution)
                    ->whereHas('tuitionUpdateRequests', static function (Builder $request) use ($variants, $semester, $schoolId): void {
                        $request->whereIn('school_year', $variants)
                            ->where('semester', $semester)
                            ->whereHas('student', static fn (Builder $s): Builder => $s->withoutSchoolScope()->where('school_id', $schoolId));
                    });
            })->orWhere(static function (Builder $explicit) use ($variants, $semester, $schoolId): void {
                $explicit->whereIn('transactions.school_year', $variants)
                    ->where('transactions.semester', $semester)
                    ->whereDoesntHave('studentTransactions', static fn (Builder $st): Builder => $st->whereNotNull('student_enrollment_id'))
                    ->whereDoesntHave('paymentAllocations', static fn (Builder $pa): Builder => $pa->where(static function (Builder $linked): void {
                        $linked->whereNotNull('student_enrollment_id')->orWhereNotNull('student_tuition_id');
                    }))
                    ->whereDoesntHave('tuitionUpdateRequests', static fn (Builder $req): Builder => $req->whereNotNull('school_year')->whereNotNull('semester'))
                    ->where(static function (Builder $school) use ($schoolId): void {
                        $school->whereHas('studentTransactions.student', static fn (Builder $s): Builder => $s->withoutSchoolScope()->where('school_id', $schoolId))
                            ->orWhere(static function (Builder $nonStudent) use ($schoolId): void {
                                $nonStudent->whereDoesntHave('studentTransactions')
                                    ->whereHas('user', static fn (Builder $u): Builder => $u->where('school_id', $schoolId));
                            });
                    });
            });
        });
    }

    /**
     * Scope to historical transactions lacking any explicit enrollment, allocation,
     * tuition-update-request, or column-level academic period attribution.
     */
    protected function scopeUnattributedPeriod(Builder $query): Builder
    {
        return $query
            ->where(static function (Builder $q): void {
                $q->whereNull('transactions.school_year')->orWhereNull('transactions.semester');
            })
            ->whereDoesntHave('studentTransactions', static fn (Builder $st): Builder => $st->whereNotNull('student_enrollment_id'))
            ->whereDoesntHave('paymentAllocations', static fn (Builder $pa): Builder => $pa->where(static function (Builder $linked): void {
                $linked->whereNotNull('student_enrollment_id')->orWhereNotNull('student_tuition_id');
            }))
            ->whereDoesntHave('tuitionUpdateRequests', static fn (Builder $req): Builder => $req->whereNotNull('school_year')->whereNotNull('semester'));
    }

    protected function casts(): array
    {
        return [
            'semester' => 'integer',
            'period_reconciled_at' => 'datetime',
            'period_reconciled_by' => 'integer',
            'settlements' => 'array',
            'transaction_date' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'receipt_emailed_at' => 'datetime',
            'receipt_email_failed_at' => 'datetime',
        ];
    }

    /**
     * @param  iterable<int, array{school_year: mixed, semester: mixed}|null>  $items
     * @return list<array{school_year: string, semester: int}>
     */
    private function collectUniquePeriods(iterable $items): array
    {
        $seen = [];
        $periods = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $sy = $item['school_year'] ?? null;
            $sem = $item['semester'] ?? null;
            if (! is_string($sy) || $sy === '' || ! is_numeric($sem)) {
                continue;
            }
            $parsed = $this->parseSchoolYearRange($sy);
            $semInt = (int) $sem;
            if ($parsed === null || ! in_array($semInt, [1, 2, 3], true)) {
                continue;
            }
            $canonical = $parsed[0].' - '.$parsed[1];
            $key = "{$canonical}|{$semInt}";
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $periods[] = [
                'school_year' => $canonical,
                'semester' => $semInt,
            ];
        }

        return $periods;
    }

    /**
     * @param  list<array{school_year: string, semester: int}>  $periods
     * @return array{school_year: ?string, semester: ?int, source: string, ambiguous: bool}
     */
    private function finalizeResolvedPeriods(array $periods, string $source): array
    {
        if (count($periods) === 1) {
            return [
                'school_year' => $periods[0]['school_year'],
                'semester' => $periods[0]['semester'],
                'source' => $source,
                'ambiguous' => false,
            ];
        }

        return [
            'school_year' => null,
            'semester' => null,
            'source' => 'multi_period',
            'ambiguous' => true,
        ];
    }

    /**
     * Parse and validate a school year string into [startYear, endYear].
     *
     * @return array{0: int, 1: int}|null
     */
    private function parseSchoolYearRange(string $schoolYear): ?array
    {
        $normalizedSchoolYear = str_replace([' ', '–', '—'], ['', '-', '-'], $schoolYear);

        if (preg_match('/^(\d{4})-(\d{4})$/', $normalizedSchoolYear, $matches) !== 1) {
            return null;
        }

        $startYear = (int) $matches[1];
        $endYear = (int) $matches[2];

        if ($endYear !== $startYear + 1) {
            return null;
        }

        return [$startYear, $endYear];
    }
}
