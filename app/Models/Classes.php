<?php

declare(strict_types=1);

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasAcademicPeriodScope;
use App\Support\ScheduleDelivery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Laravel\Scout\Searchable;
use Override;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Class Class
 *
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property-read Collection<int, ClassEnrollment> $ClassStudents
 * @property-read int|null $class_students_count
 * @property-read Faculty|null $Faculty
 * @property-read Room|null $Room
 * @property-read Collection<int, Schedule> $Schedule
 * @property-read int|null $schedule_count
 * @property-read ShsStrand|null $ShsStrand
 * @property-read StrandSubject|null $ShsSubject
 * @property-read ShsTrack|null $ShsTrack
 * @property-read Subject|null $Subject
 * @property-read Subject|null $SubjectByCode
 * @property-read Subject|null $SubjectByCodeFallback
 * @property-read Subject|null $SubjectById
 * @property-read Collection<int, Subject> $subjects
 * @property-read Collection<int, ClassEnrollment> $class_enrollments
 * @property-read int|null $class_enrollments_count
 * @property-read Collection<int, ClassEnrollment> $enrollments
 * @property-read int|null $enrollments_count
 * @property-read mixed $active_subject
 * @property-read mixed $assigned_room_i_ds
 * @property-read mixed $assigned_rooms
 * @property-read mixed $class_subject_title
 * @property-read mixed $display_info
 * @property-read mixed $faculty_full_name
 * @property-read mixed $formatted_course_codes
 * @property-read mixed $formatted_track_strand
 * @property-read mixed[] $formatted_weekly_schedule
 * @property-read mixed $schedule_days
 * @property-read mixed $schedule_rooms
 * @property-read mixed $student_count
 * @property-read mixed $subject_title
 * @property-read mixed $subject_with_courses
 * @property-read mixed $subject_with_fallback
 * @property-read Collection<int, Schedule> $schedules
 * @property-read int|null $schedules_count
 *
 * @method static Builder<static>|Classes college()
 * @method static Builder<static>|Classes currentAcademicPeriod()
 * @method static Builder<static>|Classes forAcademicPeriod(string $schoolYear, int $semester)
 * @method static Builder<static>|Classes newModelQuery()
 * @method static Builder<static>|Classes newQuery()
 * @method static Builder<static>|Classes query()
 * @method static Builder<static>|Classes shs()
 *
 * @mixin \Eloquent
 */
final class Classes extends Model
{
    use BelongsToSchool;
    use HasAcademicPeriodScope;
    use HasFactory;
    use LogsActivity;
    use Searchable;
    use SoftDeletes;

    public const DELIVERY_FACE_TO_FACE = 'face_to_face';

    public const DELIVERY_ONLINE = 'online';

    public const DELIVERY_ONLINE_ASYNCHRONOUS = 'online';

    public const DELIVERY_ONLINE_SYNCHRONOUS = 'online_synchronous';

    #[Override]
    protected $table = 'classes';

    #[Override]
    protected $fillable = [
        'subject_id',
        'subject_code',
        'subject_ids',
        'faculty_id',
        'academic_year',
        'semester',
        'start_date',
        'schedule_id',
        'school_year',
        'course_codes',
        'section',
        'room_id',
        'delivery_mode',
        'classification',
        'maximum_slots',
        'shs_track_id',
        'shs_strand_id',
        'grade_level',
        'settings',
        'school_id',
    ];

    #[Override]
    protected $attributes = [
        'delivery_mode' => self::DELIVERY_FACE_TO_FACE,
    ];

    /**
     * Cached formatted course codes to avoid duplicate queries
     */
    private ?string $cachedFormattedCourseCodes = null;

    /**
     * Get default settings for a new class
     *
     * @return array<string, mixed>
     */
    public static function getDefaultSettings(): array
    {
        return [
            // Visual Customization
            'background_color' => '#ffffff',
            'accent_color' => '#3b82f6',
            'banner_image' => null,
            'theme' => 'default',

            // Feature Toggles
            'enable_announcements' => true,
            'enable_grade_visibility' => true,
            'enable_attendance_tracking' => false,
            'enable_online_resources' => true,
            'allow_late_submissions' => false,
            'enable_discussion_board' => false,
            'notify_students_on_schedule_changes' => true,

            // Custom Preferences
            'custom' => [],
        ];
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
                'subject_code' => $this->subject_code,
                'section' => $this->section,
                'school_year' => $this->school_year,
                'semester' => (string) $this->semester,
                'classification' => $this->classification,
            ];
        }

        return [
            'id' => $this->id,
            'school_id' => $this->school_id !== null ? (int) $this->school_id : null,
            'record_title' => $this->record_title,
            'subject_code' => $this->subject_code,
            'subject_title' => $this->subject_title,
            'section' => $this->section,
            'school_year' => $this->school_year,
            'semester' => (string) $this->semester,
            'classification' => $this->classification,
            'faculty' => $this->faculty_full_name,
        ];
    }

    /**
     * Related records whose columns global search should match as well.
     *
     * A class is normally looked up by its subject ("capstone"), not by its
     * section code, so the engines search the subject code and title too.
     *
     * @return array<string, list<string>>
     */
    public function searchableRelations(): array
    {
        return [
            'Subject' => ['code', 'title'],
            'SubjectByCodeFallback' => ['code', 'title'],
            'ShsSubject' => ['code', 'title'],
        ];
    }

    /**
     * Configure activity logging options for this model
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'deleted_at',
                'faculty_id',
                'section',
                'semester',
                'school_year',
                'maximum_slots',
                'subject_code',
                'subject_id',
                'subject_ids',
                'course_codes',
                'room_id',
                'delivery_mode',
                'classification',
                'academic_year',
                'grade_level',
                'shs_track_id',
                'shs_strand_id',
                'start_date',
                'schedule_id',
                'settings',
                'school_id',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $eventName): string => "Class {$this->record_title} was {$eventName}")
            ->useLogName('classes');
    }

    public function class_enrollments()
    {
        return $this->hasMany(ClassEnrollment::class, 'class_id', 'id');
    }

    public function scheduleChanges()
    {
        return $this->hasMany(ClassScheduleChange::class, 'class_id', 'id');
    }

    /**
     * Get class enrollments scoped to the current academic period.
     * Delegates to ClassEnrollment's currentAcademicPeriod scope.
     */
    public function currentEnrollments()
    {
        return $this->hasMany(ClassEnrollment::class, 'class_id', 'id')
            ->currentAcademicPeriod();
    }

    public function Subject(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        // Use subject_id relationship if available, otherwise fallback to code
        return $this->belongsTo(Subject::class, 'subject_id', 'id');
    }

    public function SubjectByCodeFallback(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Subject::class, 'subject_code', 'code');
    }

    public function SubjectById()
    {
        return $this->belongsTo(Subject::class, 'subject_id', 'id');
    }

    public function SubjectByCode()
    {
        return $this->belongsTo(Subject::class, 'subject_code', 'code');
    }

    public function ShsSubject(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(StrandSubject::class, 'subject_code', 'code');
    }

    public function ShsTrack()
    {
        return $this->belongsTo(ShsTrack::class, 'shs_track_id', 'id');
    }

    public function ShsStrand()
    {
        return $this->belongsTo(ShsStrand::class, 'shs_strand_id', 'id');
    }

    public function Faculty(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Faculty::class, 'faculty_id', 'id');
    }

    public function Room()
    {
        return $this->belongsTo(Room::class, 'room_id', 'id');
    }

    public function Schedule()
    {
        return $this->hasMany(Schedule::class, 'class_id', 'id');
    }

    public function ClassStudents()
    {
        return $this->hasMany(ClassEnrollment::class, 'class_id', 'id');
    }

    public function enrollments()
    {
        return $this->hasMany(ClassEnrollment::class, 'class_id', 'id');
    }

    public function schedules()
    {
        return $this->hasMany(Schedule::class, 'class_id');
    }

    public function attendanceSessions()
    {
        return $this->hasMany(ClassAttendanceSession::class, 'class_id');
    }

    public function classPosts(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ClassPost::class, 'class_id');
    }

    public function topics(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ClassTopic::class, 'class_id')->orderBy('sort_order')->orderBy('id');
    }

    public function gradingConfig(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(ClassGradingConfig::class, 'class_id');
    }

    public function gradingCategories(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ClassGradingCategory::class, 'class_id')->orderBy('sort_order')->orderBy('id');
    }

    /**
     * The courses this class belongs to
     */
    public function courses(): Relations\ArrayBasedRelation
    {
        return new Relations\ArrayBasedRelation($this, Course::class, 'course_codes', 'id');
    }

    /**
     * The subjects associated with this class.
     */
    public function subjects(): Relations\ArrayBasedRelation
    {
        return new Relations\ArrayBasedRelation($this, Subject::class, 'subject_ids', 'id');
    }

    /**
     * Get a display title for this class (used in global search and record title)
     */
    public function getRecordTitleAttribute(): string
    {
        $subjects = $this->subjects;

        if (! $subjects->isEmpty()) {
            // Multiple subjects: show all unique subject codes
            $codes = $subjects->pluck('code')->filter()->unique()->implode(', ');
            if ($codes) {
                return $codes.' - '.$this->section;
            }
        }

        // Fallback to subject_code field
        if ($this->subject_code) {
            return $this->subject_code.' - '.$this->section;
        }

        // Last resort: use section only
        return $this->section ?? 'Class #'.$this->id;
    }

    /**
     * Check if this class is for College students
     */
    public function isCollege(): bool
    {
        return $this->classification === 'college' || empty($this->classification);
    }

    /**
     * Check if this class is for SHS students
     */
    public function isShs(): bool
    {
        return $this->classification === 'shs';
    }

    public function getActiveSubjectAttribute()
    {
        if ($this->isShs()) {
            return $this->ShsSubject;
        }

        // Use subject_id relationship if available, otherwise fallback to code
        if ($this->subject_id) {
            return $this->Subject;
        }

        return $this->SubjectByCodeFallback;
    }

    public function getScheduleDetails($seletedCourse, $selectedAcademicYear)
    {
        return Schedule::query()->whereHas('class', function ($query) use (
            $seletedCourse,
            $selectedAcademicYear
        ): void {
            $query
                ->where('academic_year', $selectedAcademicYear)
                ->whereHas('subject', function ($subQuery) use (
                    $seletedCourse
                ): void {
                    $subQuery->where('course_id', $seletedCourse->id);
                });
        })->get();
    }

    /**
     * Get a specific setting value with optional default
     */
    public function getSetting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings, $key, $default);
    }

    public function isOnline(): bool
    {
        return ScheduleDelivery::isOnline($this->delivery_mode);
    }

    public function isAsynchronousOnline(): bool
    {
        return ScheduleDelivery::isAsynchronousOnline($this->delivery_mode);
    }

    public function isSynchronousOnline(): bool
    {
        return ScheduleDelivery::isSynchronousOnline($this->delivery_mode);
    }

    public function isFaceToFace(): bool
    {
        return ScheduleDelivery::isFaceToFace($this->delivery_mode);
    }

    public function deliverySummary(): string
    {
        $schedules = $this->relationLoaded('Schedule') ? $this->Schedule : $this->schedules;
        $modes = $schedules
            ->pluck('delivery_mode')
            ->filter()
            ->map(fn (mixed $mode): string => ScheduleDelivery::canonicalize($mode))
            ->unique()
            ->values();

        return $modes->count() > 1
            ? 'mixed'
            : ($modes->first() ?? ScheduleDelivery::canonicalize($this->delivery_mode));
    }

    /**
     * Return normalized positive integer course IDs assigned to this class.
     *
     * @return list<int>
     */
    public function normalizedCourseIds(): array
    {
        return self::normalizePositiveIntList($this->course_codes);
    }

    /**
     * Return normalized positive integer subject IDs assigned to this class.
     *
     * @return list<int>
     */
    public function normalizedSubjectIds(): array
    {
        return self::normalizePositiveIntList($this->subject_ids);
    }

    /**
     * Parse the comma-separated subject_code string into trimmed, unique tokens.
     *
     * @return list<string>
     */
    public function parsedSubjectCodes(): array
    {
        $rawCode = mb_trim((string) ($this->subject_code ?? ''));
        if ($rawCode === '') {
            return [];
        }

        $tokens = [];
        foreach (explode(',', $rawCode) as $part) {
            $trimmed = mb_trim($part);
            if ($trimmed !== '') {
                $tokens[] = $trimmed;
            }
        }

        return array_values(array_unique($tokens));
    }

    /**
     * Determine whether this class belongs to the given course/program ID.
     */
    public function matchesCourse(int $courseId): bool
    {
        if ($courseId <= 0) {
            return false;
        }

        return in_array($courseId, $this->normalizedCourseIds(), true);
    }

    /**
     * Determine whether this class teaches the given subject via authoritative
     * subject_ids, direct subject_id match, or exact comma-separated subject_code token membership.
     */
    public function matchesSubject(Subject $subject): bool
    {
        $subjectId = (int) $subject->id;
        $subjectIds = $this->normalizedSubjectIds();

        if ($subjectIds !== []) {
            return in_array($subjectId, $subjectIds, true);
        }

        if ($this->subject_id !== null && (int) $this->subject_id === $subjectId) {
            return true;
        }

        $normalizedCode = mb_strtolower(mb_trim((string) ($subject->code ?? '')));
        if ($normalizedCode === '') {
            return false;
        }

        foreach ($this->parsedSubjectCodes() as $candidateCode) {
            if (mb_strtolower($candidateCode) === $normalizedCode) {
                return true;
            }
        }

        return false;
    }

    public function hasSeatLimit(): bool
    {
        return (int) ($this->maximum_slots ?? 0) > 0;
    }

    public function activeSeatCount(?int $excludeStudentId = null): int
    {
        return ClassEnrollment::withoutSchoolScope()
            ->where('class_id', $this->id)
            ->when(
                $excludeStudentId !== null,
                static fn (Builder $query): Builder => $query->where('student_id', '!=', $excludeStudentId),
            )
            ->activeSeat()
            ->count();
    }

    protected static function boot(): void
    {
        parent::boot();

        // Auto-populate subject_code when it's null
        self::saving(function ($model): void {
            if (empty($model->subject_code)) {
                $model->subject_code = $model->getSubjectCodeFromRelationships();
            }

            $model->delivery_mode = ScheduleDelivery::canonicalize($model->delivery_mode ?? self::DELIVERY_FACE_TO_FACE);

            // This is the default room for new meetings; existing meetings keep their own mode and room.
            if ($model->isOnline()) {
                $model->room_id = null;
                $model->unsetRelation('Room');
                $model->unsetRelation('room');
            }
        });

        // Also ensure it's populated after relationships are loaded
        self::retrieved(function ($model): void {
            if (empty($model->subject_code)) {
                $subjectCode = $model->getSubjectCodeFromRelationships();
                if ($subjectCode && $subjectCode !== 'N/A') {
                    $model->subject_code = $subjectCode;
                    $model->saveQuietly(); // Save without triggering events
                }
            }
        });

        self::deleting(function ($model): void {
            if ($model->isForceDeleting()) {
                // Some children are removed by database cascades before the
                // forceDeleted callback. Retain their identities first.
                activity('class-lifecycle')->performedOn($model)->event('class_dependents_force_deleted')
                    ->withChanges(['old' => [
                        'schedule_ids' => $model->Schedule()->withTrashed()->pluck('id')->all(),
                        'class_enrollment_ids' => $model->ClassStudents()->withTrashed()->pluck('id')->all(),
                    ]])->log('Class dependent record identities captured before permanent deletion');
            }

            $model->Schedule()->eachById(fn (Schedule $schedule) => $schedule->delete(), 200);
            $model->ClassStudents()->eachById(fn (ClassEnrollment $enrollment) => $enrollment->delete(), 200);
        });

        // Restore the archived children individually to preserve their events.
        self::restored(function ($model): void {
            $model->Schedule()->onlyTrashed()->eachById(fn (Schedule $schedule) => $schedule->restore(), 200);
            $model->ClassStudents()->onlyTrashed()->eachById(fn (ClassEnrollment $enrollment) => $enrollment->restore(), 200);
        });

        // A permanent delete has to remove the archived dependents as well. The
        // `deleting` hook only soft-deletes them, so they would survive as
        // orphans pointing at a class that no longer exists.
        self::forceDeleted(function ($model): void {
            $model->Schedule()->withTrashed()->forceDelete();
            $model->ClassStudents()->withTrashed()->forceDelete();
        });
    }

    /**
     * Get the subject with fallback to code-based lookup
     */
    protected function subjectWithFallback(): Attribute
    {
        return Attribute::make(get: function () {
            // First try the direct relationship
            if ($this->subject_id) {
                $subject = $this->belongsTo(Subject::class, 'subject_id', 'id')->first();
                if ($subject) {
                    return $subject;
                }
            }

            // Fallback to code-based lookup
            if ($this->subject_code) {
                return Subject::query()->where('code', $this->subject_code)->first();
            }

            return null;
        });
    }

    protected function scheduleDays(): Attribute
    {
        return Attribute::make(get: fn () => $this->Schedule->pluck('day_of_week')->toArray());
    }

    protected function scheduleRooms(): Attribute
    {
        return Attribute::make(get: fn () => $this->Schedule->pluck('rooms')->toArray());
    }

    protected function classSubjectTitle(): Attribute
    {
        return Attribute::make(get: fn () => $this->Subject?->title ?? $this->shsSubject?->title ?? $this->subject_code);
    }

    protected function facultyFullName(): Attribute
    {
        return Attribute::make(get: fn () => $this->Faculty->full_name ?? 'N/A');
    }

    protected function assignedRoomIDs(): Attribute
    {
        return Attribute::make(get: fn () => $this->Schedule->pluck('room_id')->toArray());
    }

    protected function assignedRooms(): Attribute
    {
        return Attribute::make(get: fn () => Room::query()->whereIn('id', $this->assigned_room_ids)
            ->pluck('name')
            ->toArray());
    }

    protected function studentCount(): Attribute
    {
        return Attribute::make(get: fn () => $this->ClassStudents->count());
    }

    /**
     * Get the formatted course codes for display
     */
    protected function formattedCourseCodes(): Attribute
    {
        return Attribute::make(get: function () {
            if (empty($this->course_codes)) {
                return 'N/A';
            }

            // Return cached value if available
            if ($this->cachedFormattedCourseCodes !== null) {
                return $this->cachedFormattedCourseCodes;
            }

            $result = $this->courses()->map(function ($course): string {
                // Extract just the course abbreviation from the code
                // e.g., "BSBA (2018 - 2019) NON-ABM" becomes "BSBA"
                $parts = explode('(', (string) $course->code);

                return mb_trim($parts[0]);
            })->unique()->join(', ');

            $this->cachedFormattedCourseCodes = $result;

            return $result;
        });
    }

    /**
     * Get the subject title with course codes for display
     */
    protected function subjectWithCourses(): Attribute
    {
        return Attribute::make(get: function () {
            $subjectTitle = $this->Subject?->title ?? $this->subject_code;
            $courseCodes = $this->formatted_course_codes;

            return ($courseCodes && $courseCodes !== 'N/A') ? sprintf('%s (%s)', $subjectTitle, $courseCodes) : $subjectTitle;
        });
    }

    /**
     * Get the appropriate subject based on classification
     */
    protected function activeSubject(): Attribute
    {
        return Attribute::make(get: function () {
            if ($this->isShs()) {
                return $this->ShsSubject;
            }

            // Use subject_id relationship if available, otherwise fallback to code
            if ($this->subject_id) {
                return $this->Subject;
            }

            return $this->SubjectByCodeFallback;
        });
    }

    /**
     * Get the subject title for both College and SHS
     */
    protected function subjectTitle(): Attribute
    {
        return Attribute::make(get: function () {
            if ($this->isShs()) {
                return $this->ShsSubject?->title ?? $this->subject_code;
            }

            // Use the active subject which handles the fallback logic
            return $this->getActiveSubjectAttribute()?->title ?? $this->subject_code;
        });
    }

    /**
     * Get formatted track/strand information for SHS classes
     */
    protected function formattedTrackStrand(): Attribute
    {
        return Attribute::make(get: function () {
            if (! $this->isShs()) {
                return null;
            }

            $track = $this->ShsTrack?->track_name;
            $strand = $this->ShsStrand?->strand_name;
            if ($track && $strand) {
                return sprintf('%s - %s', $track, $strand);
            }

            if ($track) {
                return $track;
            }

            return 'N/A';
        });
    }

    /**
     * Get display information based on class type (College courses or SHS track/strand)
     */
    protected function displayInfo(): Attribute
    {
        return Attribute::make(get: function () {
            if ($this->isShs()) {
                return $this->formatted_track_strand;
            }

            return $this->formatted_course_codes;
        });
    }

    /**
     * Scope a query to only include College classes
     */
    protected function scopeCollege(Builder $builder): Builder
    {
        return $builder->where(function ($q): void {
            $q->where('classification', 'college')
                ->orWhereNull('classification');
        });
    }

    /**
     * Scope a query to only include SHS classes
     */
    protected function scopeShs(Builder $builder): Builder
    {
        return $builder->where('classification', 'shs');
    }

    protected function formattedWeeklySchedule(): Attribute
    {
        return Attribute::make(get: function (): array {
            $days = [
                'monday',
                'tuesday',
                'wednesday',
                'thursday',
                'friday',
                'saturday',
            ];
            $scheduleByDay = $this->schedules->groupBy(fn ($schedule): string => mb_strtolower((string) $schedule->day_of_week));
            $formattedSchedule = [];
            foreach ($days as $day) {
                $formattedSchedule[$day] = $scheduleByDay
                    ->get($day, collect())
                    ->map(fn ($schedule): array => [
                        'start_time' => $schedule->formatted_start_time,
                        'end_time' => $schedule->formatted_end_time,
                        'time_range' => $schedule->time_range,
                        'delivery_mode' => $schedule->delivery_mode,
                        'room' => [
                            'id' => $schedule->room_id,
                            'name' => ScheduleDelivery::locationLabel($schedule->delivery_mode, $schedule->room?->name, 'TBA'),
                        ],
                        'has_conflict' => false, // You could calculate this if needed
                    ]);
            }

            return $formattedSchedule;
        });
    }

    protected function casts(): array
    {
        return [
            'subject_id' => 'int',
            'subject_ids' => 'array',
            'faculty_id' => 'string',
            'schedule_id' => 'int',
            'room_id' => 'int',
            'maximum_slots' => 'int',
            'course_codes' => 'array',
            'shs_track_id' => 'int',
            'shs_strand_id' => 'int',
            'settings' => 'array',
            'start_date' => 'date',
        ];
    }

    /**
     * Normalize an array of integer or numeric-string IDs into a unique list of positive ints.
     *
     * @return list<int>
     */
    private static function normalizePositiveIntList(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        $ids = [];
        foreach ($values as $value) {
            if (is_int($value)) {
                $id = $value;
            } elseif (is_string($value) && ctype_digit(mb_trim($value))) {
                $id = (int) mb_trim($value);
            } else {
                continue;
            }

            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Get subject code from relationships when subject_code field is null
     */
    private function getSubjectCodeFromRelationships(): ?string
    {
        // For SHS classes
        if ($this->isShs() && $this->ShsSubject) {
            return $this->ShsSubject->code;
        }

        // Try to get from subject_ids (multiple subjects) - return all codes
        if (! empty($this->subject_ids) && is_array($this->subject_ids)) {
            $subjects = $this->subjects;
            if (! $subjects->isEmpty()) {
                $codes = $subjects->pluck('code')->filter()->unique()->toArray();
                if (! empty($codes)) {
                    return implode(', ', $codes);
                }
            }
        }

        // Try to get from single subject relationship
        if ($this->subject_id && $this->Subject) {
            return $this->Subject->code;
        }

        return null;
    }
}
