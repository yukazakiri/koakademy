<?php

declare(strict_types=1);

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use App\Casts\GradeDecimalCast;
use App\Contracts\RecordsActivity;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasAcademicPeriodScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Laravel\Scout\Searchable;
use Override;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Class ClassEnrollment
 *
 * @property-read Classes|null $class
 * @property-read Student|null $student
 * @property-read User|null $verifier
 *
 * @method static Builder<static>|ClassEnrollment newModelQuery()
 * @method static Builder<static>|ClassEnrollment newQuery()
 * @method static Builder<static>|ClassEnrollment onlyTrashed()
 * @method static Builder<static>|ClassEnrollment query()
 * @method static Builder<static>|ClassEnrollment withTrashed(bool $withTrashed = true)
 * @method static Builder<static>|ClassEnrollment activeSeat()
 * @method static Builder<static>|ClassEnrollment currentAcademicPeriod()
 * @method static Builder<static>|ClassEnrollment forAcademicPeriod(string $schoolYear, int $semester)
 *
 * @mixin \Eloquent
 */
final class ClassEnrollment extends Model implements RecordsActivity
{
    use BelongsToSchool;
    use HasAcademicPeriodScope;
    use HasFactory;
    use LogsActivity;
    use Searchable;
    use SoftDeletes;

    public const string STATUS_ENROLLED = 'enrolled';

    public const string STATUS_DROPPED = 'dropped';

    public const string STATUS_WITHDRAWN = 'withdrawn';

    public const string STATUS_INCOMPLETE = 'incomplete';

    public const string STATUS_AUDIT = 'audit';

    /** @var list<string> */
    public const array ENROLLMENT_STATUSES = [
        self::STATUS_ENROLLED,
        self::STATUS_DROPPED,
        self::STATUS_WITHDRAWN,
        self::STATUS_INCOMPLETE,
        self::STATUS_AUDIT,
    ];

    /** @var list<string> */
    public const array ACTIVE_ENROLLMENT_STATUSES = [
        self::STATUS_ENROLLED,
        self::STATUS_INCOMPLETE,
        self::STATUS_AUDIT,
    ];

    /**
     * Grade value and derived evaluation columns locked after finalization or verification.
     *
     * @var list<string>
     */
    public const array GRADE_MUTATION_FIELDS = [
        'prelim_grade',
        'midterm_grade',
        'finals_grade',
        'total_average',
        'grading_policy_version_id',
        'grading_components',
        'grade_symbol',
        'grade_outcome',
        'grade_quality_points',
    ];

    /**
     * Finalization and verification workflow columns managed only by dedicated transitions.
     *
     * @var list<string>
     */
    public const array GRADE_WORKFLOW_FIELDS = [
        'is_grades_finalized',
        'is_grades_verified',
        'verified_by',
        'verified_at',
        'verification_notes',
        'is_prelim_submitted',
        'is_midterms_submitted',
        'is_finals_submitted',
    ];

    #[Override]
    protected $table = 'class_enrollments';

    #[Override]
    protected $fillable = [
        'class_id',
        'student_id',
        'completion_date',
        'status',
        'enrollment_status',
        'status_reason',
        'remarks',
        'prelim_grade',
        'midterm_grade',
        'finals_grade',
        'total_average',
        'grading_policy_version_id',
        'grading_components',
        'grade_symbol',
        'grade_outcome',
        'grade_quality_points',
        'is_grades_finalized',
        'is_grades_verified',
        'verified_by',
        'verified_at',
        'verification_notes',
        'school_id',
    ];

    public static function statusBooleanFor(string $enrollmentStatus): bool
    {
        return in_array($enrollmentStatus, self::ACTIVE_ENROLLMENT_STATUSES, true);
    }

    /**
     * Parse strict legacy boolean representations without casting arbitrary strings to true.
     */
    public static function parseLegacyStatusBoolean(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return match ($value) {
                1 => true,
                0 => false,
                default => null,
            };
        }

        if (is_string($value)) {
            return match (mb_strtolower(mb_trim($value))) {
                '1', 'true' => true,
                '0', 'false' => false,
                default => null,
            };
        }

        return null;
    }

    /**
     * Resolve incoming status and/or enrollment_status inputs into one consistent column pair.
     *
     * @return array{}|array{enrollment_status: string, status: bool}
     */
    public static function resolveStatusAttributes(
        mixed $enrollmentStatusInput,
        bool $hasEnrollmentStatus,
        mixed $statusInput,
        bool $hasStatus,
        ?self $existing = null,
    ): array {
        $hasExplicitEnrollmentStatus = $hasEnrollmentStatus && $enrollmentStatusInput !== null;
        $hasExplicitStatus = $hasStatus && $statusInput !== null;

        if (! $hasExplicitEnrollmentStatus && ! $hasExplicitStatus) {
            return [];
        }

        $resolvedEnrollmentStatus = null;
        if ($hasExplicitEnrollmentStatus) {
            if (! is_string($enrollmentStatusInput) || ! in_array($enrollmentStatusInput, self::ENROLLMENT_STATUSES, true)) {
                throw new InvalidArgumentException(sprintf(
                    'The selected enrollment status is invalid. Must be one of: %s.',
                    implode(', ', self::ENROLLMENT_STATUSES),
                ));
            }

            $resolvedEnrollmentStatus = $enrollmentStatusInput;
        }

        $legacyBool = null;
        $statusString = null;
        if ($hasExplicitStatus) {
            if (is_string($statusInput) && in_array($statusInput, self::ENROLLMENT_STATUSES, true)) {
                $statusString = $statusInput;
            } else {
                $legacyBool = self::parseLegacyStatusBoolean($statusInput);
                if ($legacyBool === null) {
                    throw new InvalidArgumentException(sprintf(
                        'The selected status is invalid. Must be one of: %s, or a boolean.',
                        implode(', ', self::ENROLLMENT_STATUSES),
                    ));
                }
            }
        }

        if ($resolvedEnrollmentStatus !== null && $statusString !== null && $resolvedEnrollmentStatus !== $statusString) {
            throw new InvalidArgumentException('The status and enrollment_status fields conflict.');
        }

        $canonicalStatus = $resolvedEnrollmentStatus ?? $statusString;
        if ($canonicalStatus !== null) {
            $canonicalBoolean = self::statusBooleanFor($canonicalStatus);
            if ($legacyBool !== null && $legacyBool !== $canonicalBoolean) {
                throw new InvalidArgumentException('The status and enrollment_status fields conflict.');
            }

            return [
                'enrollment_status' => $canonicalStatus,
                'status' => $canonicalBoolean,
            ];
        }

        $existingResolved = $existing?->resolvedEnrollmentStatus();
        if ($legacyBool) {
            $derived = ($existingResolved !== null && in_array($existingResolved, self::ACTIVE_ENROLLMENT_STATUSES, true))
                ? $existingResolved
                : self::STATUS_ENROLLED;

            return [
                'enrollment_status' => $derived,
                'status' => true,
            ];
        }

        $derived = $existingResolved === self::STATUS_WITHDRAWN
            ? self::STATUS_WITHDRAWN
            : self::STATUS_DROPPED;

        return [
            'enrollment_status' => $derived,
            'status' => false,
        ];
    }

    /** Match resolvedEnrollmentStatus() for records eligible to receive schedule notices. */
    public static function applyActiveForNotices(Builder|QueryBuilder $query): Builder|QueryBuilder
    {
        return $query->where(function ($active): void {
            $active->where(function ($explicit): void {
                $explicit->whereIn('class_enrollments.enrollment_status', self::ACTIVE_ENROLLMENT_STATUSES)
                    ->where(function ($status): void {
                        $status->whereNull('class_enrollments.status')
                            ->orWhere('class_enrollments.status', true);
                    });
            })->orWhere(function ($legacy): void {
                $legacy->where(function ($status): void {
                    $status->whereNull('class_enrollments.enrollment_status')
                        ->orWhereNotIn('class_enrollments.enrollment_status', self::ENROLLMENT_STATUSES);
                })->where('class_enrollments.status', true);
            });
        });
    }

    /** Match resolvedEnrollmentStatus() for active/inactive boolean filters across PostgreSQL and SQLite. */
    public static function applyLegacyActiveFilter(Builder|QueryBuilder $query, bool $isActive): Builder|QueryBuilder
    {
        if ($isActive) {
            return self::applyActiveForNotices($query);
        }

        return $query->where(function ($inactive): void {
            $inactive->whereIn('class_enrollments.enrollment_status', [self::STATUS_DROPPED, self::STATUS_WITHDRAWN])
                ->orWhere('class_enrollments.status', false)
                ->orWhere(function ($legacyNull): void {
                    $legacyNull->whereNull('class_enrollments.status')
                        ->where(function ($enrollmentStatus): void {
                            $enrollmentStatus->whereNull('class_enrollments.enrollment_status')
                                ->orWhereNotIn('class_enrollments.enrollment_status', self::ENROLLMENT_STATUSES);
                        });
                });
        });
    }

    /** Match resolvedEnrollmentStatus() for a specific canonical enrollment status without comparing text to boolean columns. */
    public static function applyResolvedStatusFilter(Builder|QueryBuilder $query, string $enrollmentStatus): Builder|QueryBuilder
    {
        if (! in_array($enrollmentStatus, self::ENROLLMENT_STATUSES, true)) {
            throw new InvalidArgumentException(sprintf(
                'The selected enrollment status is invalid. Must be one of: %s.',
                implode(', ', self::ENROLLMENT_STATUSES),
            ));
        }

        return match ($enrollmentStatus) {
            self::STATUS_WITHDRAWN => $query->where('class_enrollments.enrollment_status', self::STATUS_WITHDRAWN),
            self::STATUS_AUDIT, self::STATUS_INCOMPLETE => $query
                ->where('class_enrollments.enrollment_status', $enrollmentStatus)
                ->where(function ($status): void {
                    $status->whereNull('class_enrollments.status')
                        ->orWhere('class_enrollments.status', true);
                }),
            self::STATUS_ENROLLED => $query->where(function ($enrolled): void {
                $enrolled->where(function ($explicit): void {
                    $explicit->where('class_enrollments.enrollment_status', self::STATUS_ENROLLED)
                        ->where(function ($status): void {
                            $status->whereNull('class_enrollments.status')
                                ->orWhere('class_enrollments.status', true);
                        });
                })->orWhere(function ($legacy): void {
                    $legacy->where(function ($status): void {
                        $status->whereNull('class_enrollments.enrollment_status')
                            ->orWhereNotIn('class_enrollments.enrollment_status', self::ENROLLMENT_STATUSES);
                    })->where('class_enrollments.status', true);
                });
            }),
            self::STATUS_DROPPED => $query->where(function ($dropped): void {
                $dropped->where('class_enrollments.enrollment_status', self::STATUS_DROPPED)
                    ->orWhere(function ($legacyFalse): void {
                        $legacyFalse->where('class_enrollments.status', false)
                            ->where(function ($status): void {
                                $status->whereNull('class_enrollments.enrollment_status')
                                    ->orWhere('class_enrollments.enrollment_status', '!=', self::STATUS_WITHDRAWN);
                            });
                    })->orWhere(function ($legacyNull): void {
                        $legacyNull->whereNull('class_enrollments.status')
                            ->where(function ($status): void {
                                $status->whereNull('class_enrollments.enrollment_status')
                                    ->orWhereNotIn('class_enrollments.enrollment_status', self::ENROLLMENT_STATUSES);
                            });
                    });
            }),
        };
    }

    /** Match resolvedEnrollmentStatus() for records that consume a class seat. */
    public static function applyActiveSeatFilter(Builder|QueryBuilder $query): Builder|QueryBuilder
    {
        return self::applyActiveForNotices($query);
    }

    /**
     * Upgrade SQLite transactions to a write lock before reading grade lock flags.
     *
     * PostgreSQL, MySQL, and MariaDB enforce row-level locks via lockForUpdate().
     * SQLite ignores FOR UPDATE, so a no-op write inside the active transaction
     * prevents concurrent finalization/verification from racing with grade edits.
     */
    public static function acquireGradeWriteLock(): void
    {
        $connection = DB::connection((new self)->getConnectionName());

        if ($connection->getDriverName() !== 'sqlite') {
            return;
        }

        $firstMigrationId = $connection->table('migrations')->min('id');

        if ($firstMigrationId !== null) {
            $connection->table('migrations')
                ->where('id', $firstMigrationId)
                ->update(['migration' => DB::raw('migration')]);
        }
    }

    public function resolvedEnrollmentStatus(): string
    {
        $status = $this->enrollment_status;

        if ($this->status === false) {
            return $status === self::STATUS_WITHDRAWN
                ? self::STATUS_WITHDRAWN
                : self::STATUS_DROPPED;
        }

        if (is_string($status) && in_array($status, self::ENROLLMENT_STATUSES, true)) {
            return $status;
        }

        return $this->status ? self::STATUS_ENROLLED : self::STATUS_DROPPED;
    }

    public function scopeActiveForNotices(Builder $query): Builder
    {
        self::applyActiveForNotices($query);

        return $query;
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActiveSeat(Builder $query): Builder
    {
        self::applyActiveSeatFilter($query);

        return $query;
    }

    public function isGradeProtected(): bool
    {
        return (bool) $this->is_grades_verified
            || (bool) $this->is_grades_finalized
            || $this->prelim_grade !== null
            || $this->midterm_grade !== null
            || $this->finals_grade !== null
            || $this->total_average !== null;
    }

    public function isGradeLocked(): bool
    {
        return (bool) $this->is_grades_finalized || (bool) $this->is_grades_verified;
    }

    /**
     * Return the API error code and message when this enrollment's grades are locked.
     *
     * @return array{code: string, message: string}|null
     */
    public function gradeLockError(): ?array
    {
        if ((bool) $this->is_grades_finalized && (bool) $this->is_grades_verified) {
            return [
                'code' => 'GRADES_FINALIZED',
                'message' => 'Grades for this enrollment are already finalized and verified and cannot be modified. Unlock and unverify them through the registrar workflow first.',
            ];
        }

        if ((bool) $this->is_grades_finalized) {
            return [
                'code' => 'GRADES_FINALIZED',
                'message' => 'Grades for this enrollment are already finalized and cannot be modified.',
            ];
        }

        if ((bool) $this->is_grades_verified) {
            return [
                'code' => 'GRADES_VERIFIED',
                'message' => 'Grades for this enrollment are already verified and cannot be modified. Unverify them through the registrar workflow first.',
            ];
        }

        return null;
    }

    /**
     * Get the indexable data array for the model.
     *
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        return [
            'id' => (int) $this->id,
            'student_id' => $this->student_id,
            'class_id' => $this->class_id,
            'remarks' => $this->remarks,
        ];
    }

    /**
     * Configure activity logging options for this model
     * Tracks: new enrollments, class changes (section moves), and grade updates
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'deleted_at',
                'class_id',       // Track when student moves to different class/section
                'student_id',     // Track which student
                'prelim_grade',
                'midterm_grade',
                'finals_grade',
                'is_grades_finalized',
                'status',
                'enrollment_status',
                'status_reason',
                'total_average',
                'grading_policy_version_id',
                'grading_components',
                'grade_symbol',
                'grade_outcome',
                'grade_quality_points',
                'is_grades_verified',
                'verified_by',
                'verified_at',
                'verification_notes',
                'is_prelim_submitted',
                'is_midterms_submitted',
                'is_finals_submitted',
                'completion_date',
                'remarks',
                'school_id',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $eventName): string => "Enrollment was {$eventName}")
            ->useLogName('class_enrollments');
    }

    public function class()
    {
        return $this->belongsTo(Classes::class, 'class_id', 'id');
    }

    /**
     * Override: ClassEnrollment has no school_year/semester columns of its own.
     * Scope via the related class instead.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeCurrentAcademicPeriod(Builder $query): Builder
    {
        /** @var \App\Services\GeneralSettingsService $service */
        $service = app(\App\Services\GeneralSettingsService::class);

        return $this->scopeForAcademicPeriod(
            $query,
            $service->getCurrentSchoolYearString(),
            $service->getCurrentSemester(),
        );
    }

    /**
     * Override: scope via the related class's school_year and semester columns.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeForAcademicPeriod(Builder $query, string $schoolYear, int $semester): Builder
    {
        $variants = $this->resolveSchoolYearVariants($schoolYear);

        return $query->whereHas('class', function (Builder $classQuery) use ($variants, $semester): void {
            $classQuery->whereIn('school_year', $variants)
                ->where('semester', $semester);
        });
    }

    public function student()
    {
        return $this->belongsTo(Student::class, 'student_id', 'id');
    }

    /**
     * The staff member who verified this enrollment's grades.
     *
     * @return BelongsTo<User, $this>
     */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /** @return BelongsTo<GradingPolicyVersion, $this> */
    public function gradingPolicyVersion(): BelongsTo
    {
        return $this->belongsTo(GradingPolicyVersion::class);
    }

    protected function casts(): array
    {
        return [
            'class_id' => 'int',
            'student_id' => 'int',
            'completion_date' => 'datetime',
            'status' => 'bool',
            'prelim_grade' => GradeDecimalCast::class,
            'midterm_grade' => GradeDecimalCast::class,
            'finals_grade' => GradeDecimalCast::class,
            'total_average' => GradeDecimalCast::class,
            'grading_policy_version_id' => 'integer',
            'grading_components' => 'array',
            'grade_quality_points' => GradeDecimalCast::class,
            'is_grades_finalized' => 'boolean',
            'is_grades_verified' => 'boolean',
            'verified_by' => 'integer',
            'verified_at' => 'datetime',
        ];
    }
}
