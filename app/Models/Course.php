<?php

declare(strict_types=1);

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Scout\Searchable;
use Override;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Class Course
 *
 * @property int $id
 * @property string $code
 * @property string $title
 * @property string|null $description
 * @property string|null $tesda_program_type
 * @property string|null $duration_years
 * @property int|null $internship_hours
 * @property array<int, string>|null $bundled_qualifications
 * @property string|null $advanced_topics
 * @property int $units
 * @property string|null $lec_per_unit
 * @property string|null $lab_per_unit
 * @property int $year_level
 * @property int $semester
 * @property string|null $school_year
 * @property string|null $miscellaneous
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read string $course_code
 * @property-read Collection<int, Schedule> $schedules
 * @property-read int|null $schedules_count
 * @property-read Collection<int, Student> $students
 * @property-read int|null $students_count
 * @property-read Collection<int, Subject> $subjects
 * @property-read int|null $subjects_count
 *
 * @method static Builder<static>|Course newModelQuery()
 * @method static Builder<static>|Course newQuery()
 * @method static Builder<static>|Course query()
 * @method static Builder<static>|Course whereCode($value)
 * @method static Builder<static>|Course whereCreatedAt($value)
 * @method static Builder<static>|Course whereDescription($value)
 * @method static Builder<static>|Course whereId($value)
 * @method static Builder<static>|Course whereIsActive($value)
 * @method static Builder<static>|Course whereLabPerUnit($value)
 * @method static Builder<static>|Course whereLecPerUnit($value)
 * @method static Builder<static>|Course whereMiscellaneous($value)
 * @method static Builder<static>|Course whereSchoolYear($value)
 * @method static Builder<static>|Course whereSemester($value)
 * @method static Builder<static>|Course whereTitle($value)
 * @method static Builder<static>|Course whereUnits($value)
 * @method static Builder<static>|Course whereUpdatedAt($value)
 * @method static Builder<static>|Course whereYearLevel($value)
 *
 * @mixin \Eloquent
 */
final class Course extends Model
{
    use LogsActivity;

    use BelongsToSchool;
    use HasFactory;
    use Searchable;

    #[Override]
    protected $table = 'courses';

    #[Override]
    protected $fillable = [
        'code',
        'title',
        'description',
        // Legacy virtual attribute: `setDepartmentAttribute()` resolves it to
        // `department_id` and never stores it as a column.
        'department',
        'department_id',
        'course_type_id',
        'units',
        'lec_per_unit',
        'lab_per_unit',
        'year_level',
        'semester',
        'school_year',
        'curriculum_year',
        'miscellaneous',
        'miscelaneous',
        'remarks',
        'ched_program_code',
        'ched_major',
        'ched_major_code',
        'ched_reporting_level',
        'ched_other_delivery_mode',
        'ched_has_thesis',
        'ched_program_status',
        'ched_year_implemented',
        'ched_authority_category',
        'ched_authority_serial',
        'ched_authority_year',
        'ched_authority_other_program',
        'ched_delivery_mode',
        'ched_normal_length_years',
        'ched_program_credit_units',
        'ched_tuition_per_unit',
        'ched_program_fee',
        'is_active',
        'school_id',
        'school_curriculum_capability_id',
        'industry_course_code_id',
        'curriculum_kind',
        'curriculum_stage',
        'curriculum_framework',
        'catalog_reference',
        'duration_hours',
        'qualification_level',
        'tesda_program_type',
        'duration_years',
        'internship_hours',
        'bundled_qualifications',
        'advanced_topics',
    ];

    #[Override]
    protected $primaryKey = 'id';

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'code',
                'title',
                'department_id',
                'course_type_id',
                'units',
                'lec_per_unit',
                'lab_per_unit',
                'year_level',
                'semester',
                'school_year',
                'curriculum_year',
                'ched_program_code',
                'ched_major',
                'ched_major_code',
                'ched_program_status',
                'ched_year_implemented',
                'ched_delivery_mode',
                'ched_normal_length_years',
                'ched_program_credit_units',
                'ched_tuition_per_unit',
                'ched_program_fee',
                'is_active',
                'school_id',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('curriculum_programs');
    }

    public static function getCourseDetails($courseId): string
    {
        $course = self::query()->with('department')->find($courseId);

        return $course ? sprintf('%s (Code: %s, Department: %s)', $course->title, $course->code, $course->department?->code ?? 'N/A') : 'Course details not available';
    }

    /**
     * Get all courses with their student counts
     */
    public static function getCoursesWithStudentCount()
    {
        return self::query()->select([
            'courses.id',
            'courses.code',
            'courses.title',
            'courses.department_id',
            DB::raw('COUNT(students.id) as student_count'),
        ])
            ->leftJoin('students', function ($join): void {
                $join->on('courses.id', '=', 'students.course_id')
                    ->whereNull('students.deleted_at');
            })
            ->groupBy('courses.id', 'courses.code', 'courses.title', 'courses.department_id')
            ->orderBy('courses.code')
            ->get();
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
                'id' => (int) $this->id,
                'code' => $this->code,
                'title' => $this->title,
            ];
        }

        return [
            'id' => (int) $this->id,
            'school_id' => $this->school_id !== null ? (int) $this->school_id : null,
            'code' => $this->code,
            'title' => $this->title,
        ];
    }

    /**
     * Related records whose columns global search should match as well.
     *
     * Only real columns belong in `toSearchableArray()` — the engine searches
     * those keys as columns. A program is also looked up by its department code,
     * which lives on another table.
     *
     * @return array<string, list<string>>
     */
    public function searchableRelations(): array
    {
        return [
            'department' => ['code', 'name'],
        ];
    }

    /**
     * Get the department this course belongs to
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function courseType(): BelongsTo
    {
        return $this->belongsTo(CourseType::class);
    }

    public function schoolCurriculumCapability(): BelongsTo
    {
        return $this->belongsTo(SchoolCurriculumCapability::class);
    }

    public function industryCourseCode(): BelongsTo
    {
        return $this->belongsTo(IndustryCourseCode::class, 'industry_course_code_id');
    }

    /**
     * Official authority code for regulatory exports. Prefers the linked
     * industry code registry entry, falls back to the legacy free-text
     * CHED program code, then the local program code.
     */
    public function officialAuthorityCode(): ?string
    {
        return $this->industryCourseCode?->code
            ?? $this->ched_program_code
            ?? $this->code;
    }

    /**
     * Official CHED program code specifically for CHED Form B/C exports.
     * Prefers linked industry code only if its authority is CHED-aligned.
     * Otherwise preserves legacy ched_program_code or local course code.
     */
    public function officialChedProgramCode(): string
    {
        $code = $this->industryCourseCode;

        if ($code instanceof IndustryCourseCode && $this->isChedAuthority($code->authority)) {
            return (string) $code->code;
        }

        if (filled($this->ched_program_code)) {
            return (string) $this->ched_program_code;
        }

        return (string) $this->code;
    }

    public function subjects()
    {
        return $this->hasMany(Subject::class, 'course_id', 'id');
    }

    public function schedules()
    {
        return $this->hasMany(Schedule::class, 'course_id', 'id');
    }

    /**
     * Get all students enrolled in this course
     */
    public function students()
    {
        return $this->hasMany(Student::class, 'course_id', 'id');
    }

    /**
     * Get the count of students enrolled in this course
     */
    public function studentCount()
    {
        return $this->hasMany(Student::class, 'course_id', 'id')
            ->whereNull('deleted_at')
            ->count();
    }

    /**
     * Get the explicitly configured miscellaneous fee for this course, or null when unset.
     */
    public function getMiscellaneousFee(): ?float
    {
        if ($this->miscelaneous !== null) {
            return round((float) $this->miscelaneous, 2);
        }

        return null;
    }

    /**
     * Legacy curriculum-year fee lookup.
     *
     * Monetary fees are no longer inferred from curriculum-year text; callers must
     * require an explicit course fee or applicable enrollment policy value.
     */
    public function getMiscellaneousFeeBasedOnCurriculumYear(): ?int
    {
        return null;
    }

    protected static function boot(): void
    {
        parent::boot();

        self::creating(function ($model): void {
            $model->code = mb_strtoupper((string) $model->code);
        });

        self::deleting(function ($model): void {
            $model->subjects()->delete();
        });
    }

    protected function setDepartmentAttribute(mixed $value): void
    {
        $resolvedDepartmentId = $this->resolveDepartmentIdFromLegacyValue($value);

        if ($resolvedDepartmentId !== null) {
            $this->attributes['department_id'] = $resolvedDepartmentId;
        }

        unset($this->attributes['department']);
    }

    protected function courseCode(): Attribute
    {
        return Attribute::make(get: fn (): string => mb_strtoupper((string) $this->attributes['code']));
    }

    protected function casts(): array
    {
        return [
            'units' => 'integer',
            'year_level' => 'integer',
            'semester' => 'integer',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'ched_has_thesis' => 'boolean',
            'ched_year_implemented' => 'integer',
            'ched_authority_year' => 'integer',
            'ched_normal_length_years' => 'decimal:1',
            'ched_program_credit_units' => 'integer',
            'ched_tuition_per_unit' => 'decimal:2',
            'ched_program_fee' => 'decimal:2',
            'duration_hours' => 'integer',
            'duration_years' => 'decimal:1',
            'internship_hours' => 'integer',
            'bundled_qualifications' => 'array',
        ];
    }

    private function isChedAuthority(?CodeAuthority $authority): bool
    {
        if (! $authority instanceof CodeAuthority) {
            return false;
        }

        $key = mb_strtolower((string) $authority->key);
        $framework = mb_strtolower((string) $authority->curriculum_framework);
        $name = mb_strtolower((string) $authority->name);

        return $key === 'ched'
            || $framework === 'ched_psg'
            || str_contains($name, 'ched')
            || str_contains($name, 'commission on higher education');
    }

    private function resolveDepartmentIdFromLegacyValue(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (! is_string($value)) {
            return null;
        }

        $normalizedCode = mb_strtoupper(mb_trim($value));

        if ($normalizedCode === '') {
            return null;
        }

        $existingDepartmentId = Department::query()
            ->whereRaw('UPPER(TRIM(code)) = ?', [$normalizedCode])
            ->value('id');

        if ($existingDepartmentId !== null) {
            return (int) $existingDepartmentId;
        }

        $schoolId = $this->school_id;

        if (! is_int($schoolId)) {
            $schoolId = School::query()->value('id');
        }

        if (! is_int($schoolId)) {
            $defaultSchool = School::query()->firstOrCreate(
                ['code' => 'DEFAULT'],
                ['name' => 'Default School', 'is_active' => true],
            );

            $schoolId = $defaultSchool->id;
        }

        $department = Department::query()->firstOrCreate(
            ['school_id' => $schoolId, 'code' => $normalizedCode],
            ['name' => $normalizedCode, 'is_active' => true],
        );

        return (int) $department->id;
    }
}
