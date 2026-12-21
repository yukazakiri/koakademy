<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\RecordsActivity;
use App\Enums\AttritionCategory;
use App\Enums\EmploymentStatus;
use App\Enums\ScholarshipType;
use App\Enums\StudentStatus;
use App\Enums\StudentType;
use App\Exceptions\FinancialAuditLockException;
use App\Exceptions\WaitlistAssignmentBlocked;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasAcademicPeriodScope;
use App\Services\GeneralSettingsService;
use App\Services\IdentifierGenerator;
use Exception;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\DatabaseNotificationCollection;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Laravel\Scout\Searchable;
use Override;
use Overtrue\LaravelVersionable\Versionable;
use Overtrue\LaravelVersionable\VersionStrategy;
use RuntimeException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property int $id
 * @property int $institution_id
 * @property string|null $student_id
 * @property string|null $lrn
 * @property string $student_type
 * @property string $first_name
 * @property string|null $middle_name
 * @property string $last_name
 * @property string|null $suffix
 * @property string|null $email
 * @property string|null $phone
 * @property Carbon $birth_date
 * @property string $gender
 * @property string $civil_status
 * @property string $nationality
 * @property string|null $religion
 * @property string|null $address
 * @property string|null $emergency_contact
 * @property string $status
 * @property Carbon|null $privacy_consent_at
 * @property bool $marketing_consent
 * @property Carbon|null $marketing_consent_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, ClassEnrollment> $Classes
 * @property-read int|null $classes_count
 * @property-read Course|null $Course
 * @property-read DocumentLocation|null $DocumentLocation
 * @property-read Collection<int, StudentTransaction> $StudentTransactions
 * @property-read int|null $student_transactions_count
 * @property-read Collection<int, StudentTuition> $StudentTuition
 * @property-read int|null $student_tuition_count
 * @property-read Collection<int, Transaction> $Transaction
 * @property-read int|null $transaction_count
 * @property-read Account|null $account
 * @property-read Collection<int, ClassEnrollment> $classEnrollments
 * @property-read int|null $class_enrollments_count
 * @property-read Collection<int, StudentClearance> $clearances
 * @property-read int|null $clearances_count
 * @property-read string $formatted_academic_year
 * @property-read mixed $full_name
 * @property-read mixed $picture1x1
 * @property-read mixed $student_picture
 * @property-read DatabaseNotificationCollection<int, DatabaseNotification> $notifications
 * @property-read int|null $notifications_count
 * @property-read StudentsPersonalInfo|null $personalInfo
 * @property-read Collection<int, resource> $resources
 * @property-read int|null $resources_count
 * @property-read StudentContact|null $studentContactsInfo
 * @property-read StudentEducationInfo|null $studentEducationInfo
 * @property-read StudentParentsInfo|null $studentParentInfo
 * @property-read Collection<int, SubjectEnrollment> $subjectEnrolled
 * @property-read int|null $subject_enrolled_count
 * @property-read Collection<int, SubjectEnrollment> $subjectEnrolledCurrent
 * @property-read int|null $subject_enrolled_current_count
 * @property-read Collection<int, Subject> $subjects
 * @property-read int|null $subjects_count
 * @property-read Collection<int, StudentTransaction> $transactions
 * @property-read int|null $transactions_count
 *
 * @method static Builder<static>|Student newModelQuery()
 * @method static Builder<static>|Student newQuery()
 * @method static Builder<static>|Student onlyTrashed()
 * @method static Builder<static>|Student query()
 * @method static Builder<static>|Student whereAddress($value)
 * @method static Builder<static>|Student whereBirthDate($value)
 * @method static Builder<static>|Student whereCivilStatus($value)
 * @method static Builder<static>|Student whereCreatedAt($value)
 * @method static Builder<static>|Student whereEmail($value)
 * @method static Builder<static>|Student whereEmergencyContact($value)
 * @method static Builder<static>|Student whereFirstName($value)
 * @method static Builder<static>|Student whereGender($value)
 * @method static Builder<static>|Student whereId($value)
 * @method static Builder<static>|Student whereInstitutionId($value)
 * @method static Builder<static>|Student whereLastName($value)
 * @method static Builder<static>|Student whereLrn($value)
 * @method static Builder<static>|Student whereMiddleName($value)
 * @method static Builder<static>|Student whereNationality($value)
 * @method static Builder<static>|Student wherePhone($value)
 * @method static Builder<static>|Student whereReligion($value)
 * @method static Builder<static>|Student whereStatus($value)
 * @method static Builder<static>|Student whereStudentId($value)
 * @method static Builder<static>|Student whereStudentType($value)
 * @method static Builder<static>|Student whereSuffix($value)
 * @method static Builder<static>|Student whereUpdatedAt($value)
 * @method static Builder<static>|Student withTrashed(bool $withTrashed = true)
 * @method static Builder<static>|Student withoutTrashed()
 *
 * @mixin \Eloquent
 */
final class Student extends Model implements RecordsActivity
{
    use BelongsToSchool;
    use HasAcademicPeriodScope;
    use HasFactory;
    use LogsActivity;
    use Notifiable;
    use Searchable;
    use SoftDeletes;
    use Versionable;

    #[Override]
    public $timestamps = true;

    #[Override]
    public $incrementing = true;

    protected $versionable = ['institution_id',
        'student_id',
        'lrn',
        'student_type',
        'first_name',
        'last_name',
        'middle_name',
        'suffix',
        'gender',
        'birth_date',
        'age',
        'address',
        'contacts',
        'profile_details',
        'privacy_consent_at',
        'marketing_consent',
        'marketing_consent_at',
        'profile_reporting_confirmed_at',
        'course_id',
        'academic_year',
        'email',
        'phone',
        'civil_status',
        'nationality',
        'religion',
        'emergency_contact',
        'remarks',
        'profile_url',
        'signature_path',
        'student_contact_id',
        'student_parent_info',
        'student_education_id',
        'student_personal_id',
        'document_location_id',
        'status',
        'clearance_status',
        'year_graduated',
        'graduation_school_year',
        'graduation_semester',
        'special_order',
        'issued_date',
        'subject_enrolled',
        'user_id',
        'ethnicity',
        'city_of_origin',
        'province_of_origin',
        'region_of_origin',
        'is_indigenous_person',
        'indigenous_group',
        'is_pwd',
        'pwd_type',
        'is_solo_parent',
        'is_solo_parent_dependent',
        'is_senior_citizen',
        'is_magna_carta',
        'is_underprivileged',
        'is_first_generation',
        'income_bracket_mode',
        'use_same_parent_income',
        'family_income_bracket',
        'father_income_bracket',
        'mother_income_bracket',
        'withdrawal_date',
        'withdrawal_reason',
        'attrition_category',
        'dropout_date',
        'employment_status',
        'employer_name',
        'job_position',
        'employment_date',
        'employed_by_institution',
        'scholarship_type',
        'scholarship_details'];

    #[Override]
    protected $table = 'students';

    #[Override]
    protected $hidden = [
        'signature_path',
    ];

    protected $versionStrategy = VersionStrategy::SNAPSHOT;

    #[Override]
    protected $fillable = [
        'institution_id',
        'student_id',
        'lrn',
        'student_type',
        'first_name',
        'last_name',
        'middle_name',
        'suffix',
        'gender',
        'birth_date',
        'age',
        'address',
        'contacts',
        'profile_details',
        'privacy_consent_at',
        'marketing_consent',
        'marketing_consent_at',
        'profile_reporting_confirmed_at',
        'course_id',
        'academic_year',
        'email',
        'phone',
        'civil_status',
        'nationality',
        'religion',
        'emergency_contact',
        'remarks',
        'profile_url',
        'signature_path',
        'student_contact_id',
        'student_parent_info',
        'student_education_id',
        'student_personal_id',
        'document_location_id',
        'status',
        'clearance_status',
        'year_graduated',
        'graduation_school_year',
        'graduation_semester',
        'special_order',
        'issued_date',
        'subject_enrolled',
        'user_id',
        'ethnicity',
        'city_of_origin',
        'province_of_origin',
        'region_of_origin',
        'is_indigenous_person',
        'indigenous_group',
        'is_pwd',
        'pwd_type',
        'is_solo_parent',
        'is_solo_parent_dependent',
        'is_senior_citizen',
        'is_magna_carta',
        'is_underprivileged',
        'is_first_generation',
        'income_bracket_mode',
        'use_same_parent_income',
        'family_income_bracket',
        'father_income_bracket',
        'mother_income_bracket',
        'withdrawal_date',
        'withdrawal_reason',
        'attrition_category',
        'dropout_date',
        'employment_status',
        'employer_name',
        'job_position',
        'employment_date',
        'employed_by_institution',
        'scholarship_type',
        'scholarship_details',
        'shs_strand_id',
        'shs_track_id',
        'school_id',
    ];

    private static int $cacheFor = 3600; // Cache for 1 hour

    private static array $cacheKeys = [
        'id',
        'full_name',
        'course_id',
        'academic_year',
    ];

    /**
     * Generate the next available configured student ID.
     */
    public static function generateNextId(?StudentType $studentType = null): string
    {
        return app(IdentifierGenerator::class)->generateStudentId($studentType);
    }

    /**
     * Get the indexable data array for the model.
     *
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        if (config('scout.driver') === 'database') {
            return [
                'id' => $this->id,
                'student_id' => $this->student_id,
                'first_name' => $this->first_name,
                'last_name' => $this->last_name,
                'middle_name' => $this->middle_name,
                'email' => $this->email,
                'lrn' => $this->lrn,
            ];
        }

        return [
            'id' => $this->id,
            'school_id' => $this->school_id !== null ? (int) $this->school_id : null,
            'student_id' => $this->student_id,
            'full_name' => $this->full_name,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'middle_name' => $this->middle_name,
            'email' => $this->email,
            'lrn' => $this->lrn,
            'course_code' => $this->Course?->code,
            'course_title' => $this->Course?->title,
            'academic_year' => $this->formatted_academic_year,
            'status' => $this->status,
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->setDescriptionForEvent(fn (string $eventName): string => "Student {$this->full_name} ({$this->student_id}) was {$eventName}")
            ->useLogName('student');
    }

    /**
     * Get the clearances for the student.
     */
    public function clearances()
    {
        return $this->hasMany(StudentClearance::class);
    }

    public function gradeReleaseClearances()
    {
        return $this->hasMany(GradeReleaseClearance::class);
    }

    /**
     * Get the current semester clearance for the student.
     */
    public function currentClearance()
    {
        $period = $this->getCurrentAcademicPeriod();

        return $this->clearances()
            ->whereIn('academic_year', $period['school_year_variants'])
            ->where('semester', $period['semester']);
    }

    /**
     * Get the current clearance record as a relationship.
     * This method returns a relationship instance for use with Filament forms.
     */
    public function getCurrentClearanceRecord()
    {
        $period = $this->getCurrentAcademicPeriod();

        return $this->hasOne(StudentClearance::class)
            ->whereIn('academic_year', $period['school_year_variants'])
            ->where('semester', $period['semester']);
    }

    /**
     * Get the current clearance record as a model instance.
     *
     * @return StudentClearance|null
     */
    public function getCurrentClearanceModel()
    {
        return $this->getCurrentClearanceRecord()->first();
    }

    /**
     * Check if student has cleared their clearance for current semester.
     */
    public function hasCurrentClearance(): bool
    {
        $clearance = $this->getCurrentClearanceModel();

        return $clearance && $clearance->is_cleared;
    }

    /**
     * Get or create clearance for current semester.
     */
    public function getOrCreateCurrentClearance()
    {
        $clearance = $this->getCurrentClearanceModel();

        if (! $clearance) {
            return StudentClearance::createForCurrentSemester($this);
        }

        return $clearance;
    }

    /**
     * Mark student clearance as cleared for the current semester.
     *
     * @param  string|null  $clearedBy
     * @param  string|null  $remarks
     */
    public function markClearanceAsCleared(
        $clearedBy = null,
        $remarks = null
    ): bool {
        $clearance = $this->getOrCreateCurrentClearance();

        return $clearance->markAsCleared($clearedBy, $remarks);
    }

    /**
     * Mark student clearance as not cleared for the current semester.
     *
     * @param  string|null  $remarks
     */
    public function markClearanceAsNotCleared($remarks = null): bool
    {
        $clearance = $this->getOrCreateCurrentClearance();

        return $clearance->markAsNotCleared($remarks);
    }

    /**
     * Undo the last clearance action.
     */
    public function undoClearance(?string $remarks = null): bool
    {
        $clearance = $this->getCurrentClearanceModel();

        if (! $clearance) {
            return false;
        }

        // If clearance was marked as cleared, mark it as not cleared
        if ($clearance->is_cleared) {
            return $clearance->markAsNotCleared($remarks);
        }

        // If clearance was already marked as not cleared, mark it as cleared
        return $clearance->markAsCleared(null, $remarks);
    }

    /**
     * Calculate the previous academic period (school year and semester).
     *
     * @return array{academic_year: string, semester: int}
     */
    public function getPreviousAcademicPeriod(?string $currentYear = null, ?int $currentSemester = null): array
    {
        $settings = app(GeneralSettingsService::class);

        // Use provided values or get current from settings
        $currentYear ??= $settings->getCurrentSchoolYearString();
        $currentSemester ??= $settings->getCurrentSemester();

        // If current semester is 2nd, previous is 1st of the same year
        if ($currentSemester === 2) {
            return [
                'academic_year' => $currentYear,
                'semester' => 1,
            ];
        }

        // If current semester is 1st, previous is 2nd of the previous year
        // Parse "2024 - 2025" format
        $years = explode(' - ', $currentYear);
        $startYear = (int) mb_trim($years[0]);
        $previousStartYear = $startYear - 1;
        $previousYear = "{$previousStartYear} - {$startYear}";

        return [
            'academic_year' => $previousYear,
            'semester' => 2,
        ];
    }

    /**
     * Get the clearance record for the previous academic period.
     *
     * The relation is resolved from an already loaded `clearances` collection when
     * one is present, so listings that eager load the relation do not run a query
     * per row.
     */
    public function getPreviousSemesterClearance(?string $currentYear = null, ?int $currentSemester = null): ?StudentClearance
    {
        $previous = $this->getPreviousAcademicPeriod($currentYear, $currentSemester);

        if ($this->relationLoaded('clearances')) {
            return $this->clearances->firstWhere(
                fn (StudentClearance $clearance): bool => (string) $clearance->academic_year === (string) $previous['academic_year']
                    && (int) $clearance->semester === (int) $previous['semester'],
            );
        }

        return $this->clearances()
            ->where('academic_year', $previous['academic_year'])
            ->where('semester', $previous['semester'])
            ->first();
    }

    /**
     * Check if student has cleared their clearance for the previous semester.
     */
    public function hasPreviousSemesterClearance(?string $currentYear = null, ?int $currentSemester = null): bool
    {
        $clearance = $this->getPreviousSemesterClearance($currentYear, $currentSemester);

        return $clearance && $clearance->is_cleared;
    }

    public function statusRecords(): HasMany
    {
        return $this->hasMany(StudentStatusRecord::class);
    }

    public function getStatusForPeriod(string $academicYear, int $semester): ?StudentStatusRecord
    {
        return $this->statusRecords()
            ->where('academic_year', $academicYear)
            ->where('semester', $semester)
            ->first();
    }

    public function getCurrentStatusRecord(): ?StudentStatusRecord
    {
        $settings = app(GeneralSettingsService::class);

        return $this->getStatusForPeriod(
            $settings->getCurrentSchoolYearString(),
            $settings->getCurrentSemester()
        );
    }

    /**
     * Get detailed clearance validation result for enrollment.
     *
     * @return array{allowed: bool, message: string, clearance: StudentClearance|null}
     */
    public function validateEnrollmentClearance(?string $currentYear = null, ?int $currentSemester = null): array
    {
        return [
            'allowed' => true,
            'message' => 'Enrollment clearance checking has been retired. Grade-release clearance does not affect enrollment.',
            'clearance' => null,
        ];
    }

    public function DocumentLocation()
    {
        return $this->belongsTo(
            DocumentLocation::class,
            'document_location_id'
        );
    }

    public function Course()
    {
        return $this->belongsTo(Course::class, 'course_id');
    }

    public function subjects()
    {
        return $this->hasManyThrough(
            Subject::class,
            Course::class,
            'id', // Foreign key on Course table
            'course_id', // Foreign key on Subject table
            'course_id', // Local key on Students table
            'id' // Local key on Course table
        );
    }

    public function personalInfo()
    {
        return $this->belongsTo(
            StudentsPersonalInfo::class,
            'student_personal_id',
            'id'
        );
    }

    public function studentEducationInfo()
    {
        return $this->belongsTo(
            StudentEducationInfo::class,
            'student_education_id',
            'id'
        );
    }

    public function studentContactsInfo()
    {
        return $this->belongsTo(
            StudentContact::class,
            'student_contact_id',
            'id'
        );
    }

    public function studentParentInfo()
    {
        return $this->belongsTo(
            StudentParentsInfo::class,
            'student_parent_info',
            'id'
        );
    }

    public function classEnrollments()
    {
        return $this->hasMany(ClassEnrollment::class, 'student_id', 'id');
    }

    public function subjectEnrolled()
    {
        return $this->hasMany(SubjectEnrollment::class, 'student_id', 'id');
    }

    public function subjectEnrolledCurrent()
    {
        $period = $this->getCurrentAcademicPeriod();

        return $this->hasMany(SubjectEnrollment::class, 'student_id', 'id')
            ->whereIn('school_year', $period['school_year_variants'])
            ->where('semester', $period['semester']);
    }

    public function Classes()
    {
        return $this->hasMany(ClassEnrollment::class, 'student_id', 'id');
    }

    /**
     * Get current classes for the student based on current academic period
     */
    public function getCurrentClasses()
    {
        $period = $this->getCurrentAcademicPeriod();

        return $this->classEnrollments()
            ->whereHas('class', function ($query) use ($period): void {
                $query->whereIn('school_year', $period['school_year_variants'])
                    ->where('semester', $period['semester']);
            })
            ->with([
                'class.subject',
                'class.subjectByCode',
                'class.subjectByCodeFallback',
                'class.shsSubject',
                'class.faculty',
                'class.schedules',
                'class.room',
            ])
            ->get();
    }

    /**
     * Automatically enrolls a student in classes based on their subject enrollments
     *
     * Process:
     * 1. Gets all subject enrollments for the student based on the enrollment_id
     * 2. For each subject enrollment:
     *    - Gets the associated subject details
     *    - Finds matching classes based on:
     *      * Subject code
     *      * Course codes (JSON array containing the subject's course ID)
     *      * School year on the linked enrollment
     *      * Academic year from subject
     *      * Semester on the linked enrollment
     * 3. For each matching class:
     *    - Checks if student is already enrolled
     *    - If not enrolled, creates a new class enrollment record
     *    - If already enrolled, skips creation
     * 4. Logs the enrollment process at key points
     *
     * @return array{status: 'completed'|'incomplete', subject_count: int, unresolved_count: int, waitlist_handoffs: list<array{subject_enrollment_id: int, subject_code: string, status: 'waitlist_promotion_required'}>, message: string}
     */
    public function autoEnrollInClasses($enrollment_id = null, ?bool $forceEnrollWhenFull = null): array
    {
        $subjectEnrollments = $this->subjectEnrolled->where(
            'enrollment_id',
            $enrollment_id
        );

        $notificationData = [];
        $errors = [];
        $waitlistHandoffs = [];

        // Flag to allow enrollment even when class appears full (override maximum_slots check)
        $forceEnrollWhenFull ??= (bool) config(
            'enrollment.force_enroll_when_full',
            false
        );

        foreach ($subjectEnrollments as $subjectEnrollment) {
            $subject = $subjectEnrollment->subject;

            Log::info(
                sprintf('Attempting to enroll student %d in classes for subject: %s', $this->id, $subject->code),
                [
                    'student_id' => $this->id,
                    'subject_code' => $subject->code,
                    'course_id' => $subject->course_id,
                    'subject_academic_year' => $subject->academic_year,
                    'enrollment_academic_year' => $subjectEnrollment->academic_year,
                ]
            );

            try {
                $period = $this->autoEnrollmentAcademicPeriod($subjectEnrollment);

                // Only the selected enrollment's period can satisfy this subject retry.
                $existingEnrollment = ClassEnrollment::query()->whereHas('class', function ($query) use ($subject, $period): void {
                    $query->where('subject_code', $subject->code)
                        ->forAcademicPeriod($period['school_year'], $period['semester']);
                })
                    ->where('student_id', $this->id)
                    ->first();

                if ($existingEnrollment) {
                    Log::info(
                        sprintf('Student %d is already enrolled in a class for subject %s in the selected period', $this->id, $subject->code),
                        [
                            'class_id' => $existingEnrollment->class_id,
                            'school_year' => $period['school_year'],
                            'semester' => $period['semester'],
                        ]
                    );
                    $notificationData[] = [
                        'subject' => $subject->code,
                        'section' => $existingEnrollment->class->section ?? 'Unknown',
                        'status' => 'Already enrolled',
                    ];

                    continue; // Skip to next subject
                }

                // Report waitlist ownership even when no section is available or all sections are full.
                // Check again inside the seat write transaction because the queue can change meanwhile.
                DB::transaction(fn () => $this->assertAutoEnrollmentAllowed($subjectEnrollment, $period));

                // Find all potential classes for this subject
                $query = Classes::query()
                    ->forAcademicPeriod($period['school_year'], $period['semester'])
                    ->whereJsonContains(
                        'course_codes',
                        $subject->course_id  // Don't cast to string - let Laravel handle the JSON type
                    )
                    ->where(function ($query) use ($subject): void {
                        // Match classes where subject_ids contains this subject (for new JSON structure)
                        $query->whereJsonContains('subject_ids', $subject->id)
                            // OR where subject_code matches exactly (for backward compatibility)
                            ->orWhereRaw('LOWER(TRIM(subject_code)) = LOWER(TRIM(?))', [$subject->code])
                            // OR where subject_code contains this subject code (for comma-separated codes)
                            ->orWhereRaw('LOWER(subject_code) LIKE LOWER(?)', ['%'.$subject->code.'%']);
                    });

                // Handle academic_year filtering flexibly
                // Try to match classes based on the subject enrollment's academic year OR the subject's academic year
                // Also accept classes with NULL academic_year (open to all year levels)
                $enrollmentAcademicYear = $subjectEnrollment->academic_year;
                $subjectAcademicYear = $subject->academic_year;

                // REMOVED: Academic Year constraint was too strict and prevented irregular students from enrolling
                // in classes that didn't match their current year level, even if the subject matched.
                // Since we already filter by course_codes and subject_ids, the class is guaranteed to be
                // for the correct subject and course.
                /*
                $query->where(function ($academicYearQuery) use ($enrollmentAcademicYear, $subjectAcademicYear): void {
                    // Accept classes with NULL academic_year (available to all year levels)
                    $academicYearQuery->whereNull('academic_year');

                    // OR accept classes matching the enrollment's academic year
                    if ($enrollmentAcademicYear !== null) {
                        $academicYearQuery->orWhere('academic_year', $enrollmentAcademicYear);
                    }

                    // OR accept classes matching the subject's academic year (if different from enrollment)
                    if ($subjectAcademicYear !== null && $subjectAcademicYear !== $enrollmentAcademicYear) {
                        $academicYearQuery->orWhere('academic_year', $subjectAcademicYear);
                    }
                });
                */

                // Log the full query with all details for debugging
                Log::info('Query for classes: '.$query->toSql(), [
                    'bindings' => $query->getBindings(),
                    'subject_code' => $subject->code,
                    'subject_academic_year' => $subject->academic_year,
                    'enrollment_academic_year' => $subjectEnrollment->academic_year,
                    'course_id' => $subject->course_id,
                    'school_year' => $period['school_year'],
                    'semester' => $period['semester'],
                ]);

                // Also log a simpler query without academic_year filter to see if classes exist at all
                $debugClassCount = Classes::query()
                    ->forAcademicPeriod($period['school_year'], $period['semester'])
                    ->whereJsonContains('course_codes', $subject->course_id)  // Don't cast to string
                    ->where(function ($query) use ($subject): void {
                        // Match classes where subject_ids contains this subject (for new JSON structure)
                        $query->whereJsonContains('subject_ids', $subject->id)
                            // OR where subject_code matches exactly (for backward compatibility)
                            ->orWhereRaw('LOWER(TRIM(subject_code)) = LOWER(TRIM(?))', [$subject->code])
                            // OR where subject_code contains this subject code (for comma-separated codes)
                            ->orWhereRaw('LOWER(subject_code) LIKE LOWER(?)', ['%'.$subject->code.'%']);
                    })
                    ->count();

                Log::info('Debug: Total classes for subject without academic_year filter', [
                    'subject_code' => $subject->code,
                    'subject_id' => $subject->id,
                    'course_id' => $subject->course_id,
                    'count' => $debugClassCount,
                ]);

                // Temporarily disable JSON contains for debugging - test simple LIKE
                $debugClassCountNoJson = Classes::query()
                    ->forAcademicPeriod($period['school_year'], $period['semester'])
                    ->whereJsonContains('course_codes', $subject->course_id)  // Test without casting
                    ->where('subject_code', 'LIKE', '%'.$subject->code.'%')  // Use actual subject code
                    ->count();

                Log::info('Debug: Simple LIKE query without JSON contains', [
                    'subject_code' => $subject->code,
                    'course_id' => $subject->course_id,
                    'count' => $debugClassCountNoJson,
                ]);

                // Additional debugging - check if there are any classes for this course/period
                $anyClassCount = Classes::query()
                    ->forAcademicPeriod($period['school_year'], $period['semester'])
                    ->whereJsonContains('course_codes', $subject->course_id)  // Don't cast to string
                    ->count();

                Log::info('Debug: Any classes for this course/period', [
                    'course_id' => $subject->course_id,
                    'school_year' => $period['school_year'],
                    'semester' => $period['semester'],
                    'count' => $anyClassCount,
                ]);

                $classes = $query->get();

                if ($classes->isEmpty()) {
                    $errorMessage = 'No classes found for subject '.$subject->code;
                    Log::warning($errorMessage, [
                        'student_id' => $this->id,
                        'subject_code' => $subject->code,
                        'course_id' => $subject->course_id,
                    ]);
                    $errors[] = $errorMessage;

                    continue;
                }

                Log::info(
                    sprintf('Found %s classes for subject %s', $classes->count(), $subject->code)
                );

                // Sort classes by available slots (least full first)
                $availableClasses = $classes->sortBy(function ($class): int|float {
                    // Check if maximum_slots is set and not zero to avoid division by zero
                    if (empty($class->maximum_slots)) {
                        return PHP_INT_MAX; // Sort classes with no maximum to the end
                    }

                    $enrolledCount = ClassEnrollment::query()->where('class_id', $class->id)->where('status', true)->count();

                    // Calculate fill percentage
                    return ($enrolledCount / $class->maximum_slots) * 100;
                });

                $enrolled = false;
                $fullClasses = 0;

                foreach ($availableClasses as $availableClass) {
                    $enrolledCount = ClassEnrollment::query()->where('class_id', $availableClass->id)->where('status', true)->count();
                    $maxSlots = $availableClass->maximum_slots ?: 0;

                    // Log detailed class information
                    Log::info(
                        sprintf('Checking class section %s for subject %s', $availableClass->section, $subject->code),
                        [
                            'class_id' => $availableClass->id,
                            'enrolled_count' => $enrolledCount,
                            'maximum_slots' => $maxSlots,
                            'is_full' => $maxSlots > 0 && $enrolledCount >= $maxSlots,
                        ]
                    );

                    // If class is full and we're not forcing enrollment, skip to next class
                    if (
                        $maxSlots > 0 &&
                        $enrolledCount >= $maxSlots &&
                        ! $forceEnrollWhenFull
                    ) {
                        Log::info(
                            sprintf('Class %s (Section %s) is full, trying next section', $availableClass->id, $availableClass->section)
                        );
                        $fullClasses++;

                        continue;
                    }

                    // Try to enroll the student in this class
                    try {
                        // Check if already enrolled before creating
                        $alreadyEnrolled = ClassEnrollment::query()
                            ->where('class_id', $availableClass->id)
                            ->where('student_id', $this->id)
                            ->exists();

                        if ($alreadyEnrolled) {
                            Log::info(
                                sprintf('Student %d is already enrolled in class %s (Section %s)', $this->id, $availableClass->id, $availableClass->section)
                            );
                            $notificationData[] = [
                                'subject' => $subject->code,
                                'section' => $availableClass->section,
                                'status' => 'Already enrolled',
                            ];
                            $enrolled = true;
                            break;
                        }

                        DB::transaction(function () use ($subjectEnrollment, $availableClass, $period): void {
                            $this->assertAutoEnrollmentAllowed($subjectEnrollment, $period);

                            // Re-read after the FIFO subject scope is locked. An enrollment edit
                            // must not transfer this attempt to another subject or term.
                            $currentSubject = SubjectEnrollment::query()->findOrFail($subjectEnrollment->id);
                            if ($currentSubject->enrollment_id !== $subjectEnrollment->enrollment_id
                                || $currentSubject->student_id !== (int) $this->id
                                || $currentSubject->subject_id !== $subjectEnrollment->subject_id
                                || $this->autoEnrollmentAcademicPeriod($currentSubject) !== $period) {
                                throw new RuntimeException('The subject enrollment changed. Refresh before retrying.');
                            }

                            $lockedClass = Classes::query()
                                ->forAcademicPeriod($period['school_year'], $period['semester'])
                                ->whereKey($availableClass->id)
                                ->lockForUpdate()
                                ->firstOrFail();

                            app(\App\Services\ClassEnrollmentService::class)->enrollOnce(
                                (int) $this->id,
                                (int) $lockedClass->id,
                            );
                        });

                        // If we got here, enrollment was successful
                        $remainingSlots = $maxSlots
                            ? $maxSlots - $enrolledCount - 1
                            : 'unlimited';
                        $notificationData[] = [
                            'subject' => $subject->code,
                            'section' => $availableClass->section,
                            'slots' => $maxSlots > 0
                                ? $remainingSlots.' remaining'
                                : 'no slot limit',
                        ];

                        Log::info(
                            sprintf('Successfully enrolled student %d in class %s (Section %s)', $this->id, $availableClass->id, $availableClass->section),
                            [
                                'remaining_slots' => $remainingSlots,
                            ]
                        );
                        $enrolled = true;
                        break;
                    } catch (WaitlistAssignmentBlocked $exception) {
                        throw $exception;
                    } catch (Exception $e) {
                        $errorMessage =
                            sprintf('Failed to enroll in %s Section %s: ', $subject->code, $availableClass->section).
                            $e->getMessage();
                        Log::error($errorMessage, ['exception' => $e]);
                        // Continue trying other classes rather than failing immediately
                    }
                }

                if (! $enrolled) {
                    $errorMessage = 'No available slots in any section for subject '.$subject->code;
                    // Add more diagnostic info
                    if ($fullClasses > 0) {
                        $errorMessage .= sprintf(' (%d classes found but all are full)', $fullClasses);
                    }

                    Log::warning($errorMessage);
                    $errors[] = $errorMessage;
                }
            } catch (WaitlistAssignmentBlocked $exception) {
                $waitlistHandoffs[] = [
                    'subject_enrollment_id' => (int) $subjectEnrollment->id,
                    'subject_code' => $subject->code,
                    'status' => 'waitlist_promotion_required',
                ];
                $errors[] = $subject->code.': '.$exception->getMessage();
            } catch (Exception $e) {
                $errorMessage =
                    sprintf('Error processing subject %s: ', $subject->code).
                    $e->getMessage();
                Log::error($errorMessage, ['exception' => $e]);
                $errors[] = $errorMessage;
            }
        }

        // Create Filament notification
        $status = $errors === [] && $subjectEnrollments->isNotEmpty() ? 'completed' : 'incomplete';
        $notificationTitle = $status === 'completed'
            ? 'Enrollment Successful'
            : 'Enrollment Completed with Issues';
        $notificationColor = $status === 'completed' ? 'success' : 'warning';

        // Build notification content
        $content = '';
        foreach ($notificationData as $data) {
            $content .=
                sprintf('Subject: %s - Section: %s', $data['subject'], $data['section']).
                (isset($data['slots']) ? sprintf(' (%s)', $data['slots']) : '').
                (isset($data['status']) ? sprintf(' (%s)', $data['status']) : '').
                "\n";
        }

        if ($errors !== []) {
            $content .= "\nIssues:\n".implode("\n", $errors);
        } elseif ($subjectEnrollments->isEmpty()) {
            $content = 'No subjects were eligible for this enrollment retry.';
        }

        // Send notification
        Notification::make()
            ->title($notificationTitle)
            ->body($content)
            ->color($notificationColor)
            ->persistent()
            ->send();

        $message = match (true) {
            $waitlistHandoffs !== [] => 'Class enrollment is still pending for '.implode(', ', array_column($waitlistHandoffs, 'subject_code')).'. Use the waitlist promotion workflow.',
            $subjectEnrollments->isEmpty() => 'No subjects were eligible for this enrollment retry.',
            $status === 'incomplete' => 'Some subjects could not be assigned to a class.',
            default => 'Class auto-enrollment retry completed.',
        };

        return [
            'status' => $status,
            'subject_count' => $subjectEnrollments->count(),
            'unresolved_count' => count($errors),
            'waitlist_handoffs' => $waitlistHandoffs,
            'message' => $message,
        ];
    }

    public function subjectsByYear($academicYear)
    {
        return $this->subjects()
            ->where('academic_year', $academicYear)
            ->get()
            ->map(fn ($subject): string => sprintf('%s (Code: %s, Units: %s)', $subject->title, $subject->code, $subject->units))
            ->join(', ');
    }

    public function StudentTuition()
    {
        return $this->hasMany(StudentTuition::class, 'student_id', 'id');
    }

    public function studentEnrollments(): HasMany
    {
        return $this->hasMany(StudentEnrollment::class, 'student_id', 'id');
    }

    /**
     * Get the current semester tuition record as a relationship.
     * This method returns a relationship instance for use with Filament forms.
     */
    public function getCurrentTuitionRecord()
    {
        $period = $this->getCurrentAcademicPeriod();

        return $this->hasOne(StudentTuition::class)
            ->whereIn('school_year', $period['school_year_variants'])
            ->where('semester', $period['semester']);
    }

    /**
     * Get the current semester tuition record as a model instance.
     *
     * @return StudentTuition|null
     */
    public function getCurrentTuitionModel()
    {
        return $this->getCurrentTuitionRecord()->first();
    }

    /**
     * Get or create tuition record for current semester.
     */
    public function getOrCreateCurrentTuition()
    {
        $tuition = $this->getCurrentTuitionModel();

        if (! $tuition) {
            $period = $this->getCurrentAcademicPeriod();
            $course = $this->Course;

            $tuition = StudentTuition::query()->create([
                'student_id' => $this->id,
                'academic_year' => $this->academic_year,
                'semester' => $period['semester'],
                'school_year' => $period['school_year'],
                'total_tuition' => 0,
                'total_lectures' => 0,
                'total_laboratory' => 0,
                'total_miscelaneous_fees' => $course ? $course->getMiscellaneousFee() : 3500,
                'overall_tuition' => 0,
                'total_balance' => 0,
                'downpayment' => 0,
                'discount' => 0,
                'status' => 'pending',
            ]);
        }

        return $tuition;
    }

    public function StudentTransactions()
    {
        return $this->hasMany(StudentTransaction::class, 'student_id', 'id');
    }

    public function StudentTransact($type, $amount, $description): void
    {
        $transaction = Transaction::query()->create([
            'description' => (string) $description,
            'status' => (string) $type,
            'transaction_date' => now(),
        ]);

        StudentTransaction::query()->create([
            'student_id' => $this->id,
            'transaction_id' => $transaction->id,
            'amount' => $amount,
            'status' => $type,
        ]);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function account()
    {
        return $this->hasOne(Account::class, 'person_id', 'id');
    }

    /**
     * Get the SHS student record associated with this student (if student type is SHS).
     */
    public function shsStudent()
    {
        return $this->hasOne(ShsStudent::class, 'student_lrn', 'lrn');
    }

    /**
     * Get the SHS strand that this student belongs to.
     */
    public function shsStrand(): BelongsTo
    {
        return $this->belongsTo(ShsStrand::class, 'shs_strand_id');
    }

    /**
     * Get the SHS track that this student belongs to.
     */
    public function shsTrack(): BelongsTo
    {
        return $this->belongsTo(ShsTrack::class, 'shs_track_id');
    }

    //    transaction for students
    public function Transaction()
    {
        return $this->belongsToMany(
            Transaction::class,
            'student_transactions',
            'student_id',
            'transaction_id'
        );
    }

    // Add this relationship to the Students class
    public function resources()
    {
        return $this->morphMany(Resource::class, 'resourceable');
    }

    public function documents()
    {
        return $this->resources()->whereIn('type', [
            'assessment',
            'certificate',
        ]);
    }

    public function assessmentDocuments()
    {
        return $this->resources()->where('type', 'assessment');
    }

    public function certificateDocuments()
    {
        return $this->resources()->where('type', 'certificate');
    }

    public function withoutGraduatesScope()
    {
        return $this->where('academic_year', '!=', '5');
    }

    public function transactions()
    {
        return $this->hasMany(StudentTransaction::class, 'student_id', 'id');
    }

    /**
     * Get the medical records for the student.
     */
    public function medicalRecords()
    {
        return $this->hasMany(\Modules\StudentMedicalRecords\Models\MedicalRecord::class, 'student_id', 'id');
    }

    public function statementOfAccountIssuances(): HasMany
    {
        return $this->hasMany(StatementOfAccountIssuance::class);
    }

    public function paymentAllocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    public function tuitionUpdateRequests(): HasMany
    {
        return $this->hasMany(StudentTuitionUpdateRequest::class);
    }

    public function hasFinancialRecords(): bool
    {
        return $this->statementOfAccountIssuances()->exists()
            || $this->paymentAllocations()->exists()
            || $this->StudentTransactions()->exists()
            // Any tuition ledger row counts, even one with zero amounts:
            // the DB-level RESTRICT on student_tuition.enrollment_id would
            // block the delete anyway, so the message must stay consistent.
            || $this->StudentTuition()->exists()
            || $this->tuitionUpdateRequests()->exists();
    }

    // Query Scopes for Statistical Reporting

    /**
     * Scope a query to only include enrolled students
     */
    public function scopeEnrolled(Builder $query): Builder
    {
        return $query->where('status', StudentStatus::Enrolled);
    }

    /**
     * Scope a query to only include applicants
     */
    public function scopeApplicants(Builder $query): Builder
    {
        return $query->where('status', StudentStatus::Applicant);
    }

    /**
     * Scope a query to only include graduates
     */
    public function scopeGraduates(Builder $query): Builder
    {
        return $query->where('status', StudentStatus::Graduated);
    }

    /**
     * Scope a query to only include indigenous students
     */
    public function scopeIndigenous(Builder $query): Builder
    {
        return $query->where('is_indigenous_person', true);
    }

    /**
     * Scope a query to only include students with scholarships
     */
    public function scopeScholars(Builder $query): Builder
    {
        return $query->whereNotNull('scholarship_type')
            ->where('scholarship_type', '!=', ScholarshipType::None);
    }

    /**
     * Scope a query to only include employed graduates
     */
    public function scopeEmployed(Builder $query): Builder
    {
        return $query->where('status', StudentStatus::Graduated)
            ->whereIn('employment_status', [
                EmploymentStatus::Employed,
                EmploymentStatus::SelfEmployed,
                EmploymentStatus::Underemployed,
            ]);
    }

    /**
     * Scope a query to only include withdrawn students
     */
    public function scopeWithdrawn(Builder $query): Builder
    {
        return $query->where('status', StudentStatus::Withdrawn);
    }

    /**
     * Scope a query to only include dropped out students
     */
    public function scopeDropped(Builder $query): Builder
    {
        return $query->where('status', StudentStatus::Dropped);
    }

    /**
     * Scope a query to filter by region
     */
    public function scopeByRegion(Builder $query, string $region): Builder
    {
        return $query->where('region_of_origin', $region);
    }

    /**
     * Scope a query to filter by scholarship type
     */
    public function scopeByScholarship(Builder $query, ScholarshipType $type): Builder
    {
        return $query->where('scholarship_type', $type);
    }

    // Helper Methods for Status Checks

    /**
     * Check if student is an applicant
     */
    public function isApplicant(): bool
    {
        return $this->status === StudentStatus::Applicant;
    }

    /**
     * Check if student is currently enrolled
     */
    public function isEnrolled(): bool
    {
        return $this->status === StudentStatus::Enrolled;
    }

    /**
     * Check if student is a graduate
     */
    public function isGraduate(): bool
    {
        return $this->status === StudentStatus::Graduated;
    }

    /**
     * Check if student has withdrawn
     */
    public function isWithdrawn(): bool
    {
        return $this->status === StudentStatus::Withdrawn;
    }

    /**
     * Check if student has dropped out
     */
    public function isDropped(): bool
    {
        return $this->status === StudentStatus::Dropped;
    }

    /**
     * Check if student has any scholarship
     */
    public function hasScholarship(): bool
    {
        return $this->scholarship_type !== null && $this->scholarship_type !== ScholarshipType::None;
    }

    /**
     * Check if student is an indigenous person
     */
    public function isIndigenousPerson(): bool
    {
        return $this->is_indigenous_person === true;
    }

    /**
     * Check if student is employed
     */
    public function isEmployed(): bool
    {
        return $this->employment_status !== null && $this->employment_status->isEmployed();
    }

    /**
     * Check if student is employed by the institution
     */
    public function isEmployedByInstitution(): bool
    {
        return $this->employed_by_institution === true;
    }

    /** @return HasMany<StudentHold, $this> */
    public function holds(): HasMany
    {
        return $this->hasMany(StudentHold::class, 'student_id');
    }

    /** @return HasMany<StudentDocumentRecord, $this> */
    public function documentRecords(): HasMany
    {
        return $this->hasMany(StudentDocumentRecord::class, 'student_id');
    }

    protected static function boot(): void
    {
        parent::boot();

        self::saving(function (Student $student): void {
            if (! $student->exists && $student->school_id === null) {
                $student->school_id = app(\App\Services\TenantContext::class)->getCurrentSchoolId();
            }
            if ($student->isDirty(['student_id', 'school_id']) || ! $student->exists) {
                $student->identifier_key = filled($student->student_id)
                    ? \App\Services\StudentConfigurationService::scope($student->school_id).':'.$student->student_id
                    : null;
            }
        });

        self::created(function (Student $student): void {
            // Sync to ShsStudent model if student type is SHS
            if ($student->student_type === StudentType::SeniorHighSchool) {
                self::syncToShsStudent($student);
            }
        });

        self::updated(function (Student $student): void {
            // Check if student type changed to or from SHS
            if ($student->wasChanged('student_type')) {
                if ($student->student_type === StudentType::SeniorHighSchool) {
                    // Changed to SHS - create or update ShsStudent record
                    self::syncToShsStudent($student);
                } else {
                    // Changed from SHS - delete ShsStudent record if exists
                    ShsStudent::where('student_lrn', $student->lrn)->where('school_id', $student->school_id)->delete();
                }
            } elseif ($student->student_type === StudentType::SeniorHighSchool) {
                // Student is SHS and other fields were updated - sync to ShsStudent
                self::syncToShsStudent($student);
            }
        });

        self::saving(function (Student $student): void {
            if ($student->relationLoaded('studentContactsInfo') && $student->studentContactsInfo !== null && ($student->studentContactsInfo->isDirty() || ! $student->studentContactsInfo->exists)) {
                $student->studentContactsInfo->save();
                $student->student_contact_id = $student->studentContactsInfo->id;
            }

            if ($student->relationLoaded('studentParentInfo') && $student->studentParentInfo !== null && ($student->studentParentInfo->isDirty() || ! $student->studentParentInfo->exists)) {
                $student->studentParentInfo->save();
                $student->student_parent_info = $student->studentParentInfo->id;
            }

            if ($student->relationLoaded('studentEducationInfo') && $student->studentEducationInfo !== null && ($student->studentEducationInfo->isDirty() || ! $student->studentEducationInfo->exists)) {
                $student->studentEducationInfo->save();
                $student->student_education_id = $student->studentEducationInfo->id;
            }

            if ($student->relationLoaded('personalInfo') && $student->personalInfo !== null && ($student->personalInfo->isDirty() || ! $student->personalInfo->exists)) {
                $student->personalInfo->save();
                $student->student_personal_id = $student->personalInfo->id;
            }

            if ($student->relationLoaded('DocumentLocation') && $student->DocumentLocation !== null && ($student->DocumentLocation->isDirty() || ! $student->DocumentLocation->exists)) {
                $student->DocumentLocation->save();
                $student->document_location_id = $student->DocumentLocation->id;
            }
        });
        self::forceDeleting(function ($student): void {
            if ($student->hasFinancialRecords()) {
                throw FinancialAuditLockException::studentHasFinancialRecords($student->id);
            }

            $student->StudentTransactions()->delete();
            $student->StudentTuition()->forceDelete();
            $student->StudentParentInfo()->delete();
            $student->StudentEducationInfo()->delete();
            $student->StudentContactsInfo()->delete();
            $student->personalInfo()->delete();
            $student->subjectEnrolled()->delete();
            if ($student->document_location_id) {
                $student->DocumentLocation()->delete();
            }
            if (Schema::hasTable('student_document_records')) {
                $student->documentRecords()->delete();
            }
            if (Schema::hasTable('student_holds')) {
                $student->holds()->delete();
            }
            $student->resources()->delete();
            $student->account()->delete();
            $student->classEnrollments()->delete();
            $student->statusRecords()->delete();
            $student->clearances()->delete();

            if ($student->lrn && Schema::hasTable('shs_students')) {
                ShsStudent::where('student_lrn', $student->lrn)->forceDelete();
            }
        });
        // Note: Student ID updates are handled by StudentIdUpdateService
        // to ensure proper transaction management and data integrity
    }

    protected function studentPicture(): Attribute
    {
        return Attribute::make(get: function (): string {
            $documentLocation = $this->DocumentLocation;
            $raw = $documentLocation?->picture_1x1;

            if (! is_string($raw) || mb_trim($raw) === '') {
                return '';
            }

            if (filter_var($raw, FILTER_VALIDATE_URL) || str_starts_with($raw, '/')) {
                return $raw;
            }

            return route('administrators.students.documents.fixed.show', [
                'student' => $this->id,
                'documentType' => 'picture_1x1',
                'preview' => 1,
            ]);
        });
    }

    protected function fullName(): Attribute
    {
        return Attribute::make(get: function (): string {
            $middle = mb_trim((string) $this->middle_name);

            return $middle !== ''
                ? sprintf('%s, %s %s', (string) $this->last_name, (string) $this->first_name, $middle)
                : sprintf('%s, %s', (string) $this->last_name, (string) $this->first_name);
        });
    }

    protected function firstName(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value): ?string => $value !== null ? strip_tags($value) : null
        );
    }

    protected function middleName(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value): ?string => $value !== null ? strip_tags($value) : null
        );
    }

    protected function lastName(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value): ?string => $value !== null ? strip_tags($value) : null
        );
    }

    protected function suffix(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value): ?string => $value !== null ? strip_tags($value) : null
        );
    }

    protected function picture1x1(): Attribute
    {
        return Attribute::make(get: function (): string {
            $documentLocation = $this->DocumentLocation;
            $raw = $documentLocation?->picture_1x1;

            if (! is_string($raw) || mb_trim($raw) === '') {
                return '';
            }

            if (filter_var($raw, FILTER_VALIDATE_URL) || str_starts_with($raw, '/')) {
                return $raw;
            }

            return route('administrators.students.documents.fixed.show', [
                'student' => $this->id,
                'documentType' => 'picture_1x1',
                'preview' => 1,
            ]);
        });
    }

    protected function formattedAcademicYear(): Attribute
    {
        return Attribute::make(get: function (): string {
            $levels = app(\App\Services\StudentConfigurationService::class)->get($this->school_id)['year_levels'][$this->student_type?->value ?? 'college'] ?? [];

            return collect($levels)->firstWhere('value', $this->academic_year)['label'] ?? 'Year '.$this->academic_year;
        });
    }

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'institution_id' => 'integer',
            'student_id' => 'string',
            'age' => 'integer',
            'course_id' => 'integer',
            'academic_year' => 'integer',
            'student_contact_id' => 'integer',
            'student_parent_info' => 'integer',
            'student_education_id' => 'integer',
            'student_personal_id' => 'integer',
            'document_location_id' => 'integer',
            'year_graduated' => 'integer',
            'graduation_semester' => 'integer',
            'birth_date' => 'date',
            'issued_date' => 'date',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
            'contacts' => 'array',
            'profile_details' => 'array',
            'privacy_consent_at' => 'datetime',
            'marketing_consent' => 'boolean',
            'marketing_consent_at' => 'datetime',
            'profile_reporting_confirmed_at' => 'datetime',
            'subject_enrolled' => 'array',
            'user_id' => 'integer',
            'student_type' => StudentType::class,
            'is_indigenous_person' => 'boolean',
            'is_pwd' => 'boolean',
            'is_solo_parent' => 'boolean',
            'is_solo_parent_dependent' => 'boolean',
            'is_senior_citizen' => 'boolean',
            'is_magna_carta' => 'boolean',
            'is_underprivileged' => 'boolean',
            'is_first_generation' => 'boolean',
            'use_same_parent_income' => 'boolean',
            'employed_by_institution' => 'boolean',
            'withdrawal_date' => 'date',
            'dropout_date' => 'date',
            'employment_date' => 'date',
            'status' => StudentStatus::class,
            'scholarship_type' => ScholarshipType::class,
            'employment_status' => EmploymentStatus::class,
            'attrition_category' => AttritionCategory::class,
            'shs_strand_id' => 'integer',
            'shs_track_id' => 'integer',
            'signature_path' => 'encrypted',
        ];
    }

    /**
     * Sync student data to ShsStudent model.
     * This ensures that SHS students have records in both tables.
     */
    private static function syncToShsStudent(self $student): void
    {
        if (blank($student->lrn) || ! app(\App\Services\StudentConfigurationService::class)->get($student->school_id)['philippine_reporting']) {
            return;
        }
        try {
            $fullName = mb_trim(sprintf(
                '%s %s %s',
                $student->first_name,
                $student->middle_name ?? '',
                $student->last_name
            ));

            $guardianContact = $student->studentContactsInfo?->emergency_contact_phone;
            $studentContact = $student->studentContactsInfo?->personal_contact;

            $contacts = is_array($student->contacts) ? $student->contacts : [];
            $guardianContact ??= $contacts['emergency_contact_phone'] ?? null;
            $studentContact ??= $contacts['personal_contact'] ?? $contacts['phone'] ?? null;

            $completeAddress = $student->personalInfo?->current_adress ?? $student->address;

            $gradeLevel = match ($student->academic_year) {
                11 => 'Grade 11',
                12 => 'Grade 12',
                default => (string) $student->academic_year,
            };

            // Prepare data for ShsStudent
            $shsStudentData = [
                'school_id' => $student->school_id,
                'student_lrn' => $student->lrn,
                'fullname' => $fullName,
                'civil_status' => $student->civil_status ?? $student->personalInfo?->civil_status,
                'religion' => $student->religion ?? $student->personalInfo?->religion,
                'nationality' => $student->nationality,
                'birthdate' => $student->birth_date?->format('Y-m-d'),
                'guardian_name' => $student->studentContactsInfo?->emergency_contact_name,
                'guardian_contact' => $guardianContact,
                'student_contact' => $studentContact,
                'complete_address' => $completeAddress,
                'grade_level' => $gradeLevel,
                'gender' => $student->gender,
                'email' => $student->email,
                'remarks' => $student->remarks,
                'strand_id' => $student->shs_strand_id,
                'track_id' => $student->shs_track_id,
            ];

            $shsStudentData = array_filter($shsStudentData, static fn ($value): bool => $value !== null);

            // Update or create ShsStudent record based on LRN
            ShsStudent::updateOrCreate(
                ['student_lrn' => $student->lrn, 'school_id' => $student->school_id],
                $shsStudentData
            );

            Log::info('Successfully synced SHS student to ShsStudent model', [
                'student_id' => $student->id,
                'lrn' => $student->lrn,
                'strand_id' => $student->shs_strand_id,
                'track_id' => $student->shs_track_id,
            ]);
        } catch (Exception $e) {
            Log::error('Failed to sync SHS student to ShsStudent model', [
                'student_id' => $student->id,
                'lrn' => $student->lrn,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return array{school_year: string, semester: int}
     */
    private function autoEnrollmentAcademicPeriod(SubjectEnrollment $subjectEnrollment): array
    {
        $enrollment = $subjectEnrollment->studentEnrollment;
        $schoolYear = GeneralSettingsService::normalizeSchoolYear((string) $subjectEnrollment->school_year);
        $semester = (int) $subjectEnrollment->semester;

        if (! $enrollment instanceof StudentEnrollment
            || preg_match('/\A\d{4} - \d{4}\z/', $schoolYear) !== 1
            || $semester < 1
            || GeneralSettingsService::normalizeSchoolYear((string) $enrollment->school_year) !== $schoolYear
            || (int) $enrollment->semester !== $semester) {
            throw new RuntimeException('The subject has no matching enrollment term. Review it before retrying.');
        }

        return ['school_year' => $schoolYear, 'semester' => $semester];
    }

    /**
     * @param  array{school_year: string, semester: int}  $period
     */
    private function assertAutoEnrollmentAllowed(SubjectEnrollment $subjectEnrollment, array $period): void
    {
        $hasWaitingEntry = app(\App\Services\EnrollmentWaitlistService::class)->assertWaitlistAssignmentAllowed(
            $subjectEnrollment->subject_id,
            $subjectEnrollment->enrollment_id,
            schoolYear: $period['school_year'],
            semester: $period['semester'],
        );

        if ($hasWaitingEntry) {
            throw new WaitlistAssignmentBlocked('Use the waitlist promotion action to assign this student.');
        }
    }
}
