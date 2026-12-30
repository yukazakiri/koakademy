<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Database\Factories\DepartmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
/**
 * @property int $id
 * @property int $school_id
 * @property string $name
 * @property string $code
 * @property string|null $description
 * @property string|null $head_name
 * @property string|null $head_email
 * @property string|null $location
 * @property string|null $phone
 * @property string|null $email
 * @property bool $is_active
 * @property array|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read School $school
 * @property-read Collection<int, User> $users
 * @property-read int|null $users_count
 * @property-read Collection<int, Faculty> $faculty
 * @property-read int|null $faculty_count
 * @property-read Collection<int, Course> $courses
 * @property-read int|null $courses_count
 *
 * @method static DepartmentFactory factory($count = null, $state = [])
 * @method static Builder<static>|Department newModelQuery()
 * @method static Builder<static>|Department newQuery()
 * @method static Builder<static>|Department query()
 * @method static Builder<static>|Department whereCode($value)
 * @method static Builder<static>|Department whereCreatedAt($value)
 * @method static Builder<static>|Department whereDescription($value)
 * @method static Builder<static>|Department whereEmail($value)
 * @method static Builder<static>|Department whereHeadEmail($value)
 * @method static Builder<static>|Department whereHeadName($value)
 * @method static Builder<static>|Department whereId($value)
 * @method static Builder<static>|Department whereIsActive($value)
 * @method static Builder<static>|Department whereLocation($value)
 * @method static Builder<static>|Department whereMetadata($value)
 * @method static Builder<static>|Department whereName($value)
 * @method static Builder<static>|Department wherePhone($value)
 * @method static Builder<static>|Department whereSchoolId($value)
 * @method static Builder<static>|Department whereUpdatedAt($value)
 * @method static Builder<static>|Department active()
 * @method static Builder<static>|Department forSchool(School|int $school)
 *
 * @mixin \Eloquent
 */
use Illuminate\Support\Carbon;
use Override;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

final class Department extends Model
{
    use LogsActivity;

    use BelongsToSchool;
    use HasFactory;

    #[Override]
    protected $table = 'departments';

    #[Override]
    protected $fillable = [
        'school_id',
        'name',
        'code',
        'description',
        'head_name',
        'head_email',
        'location',
        'phone',
        'email',
        'is_active',
        'metadata',
    ];

    #[Override]
    protected $primaryKey = 'id';

    /**
     * Get the school that this department belongs to
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'school_id',
                'name',
                'code',
                'description',
                'head_name',
                'location',
                'is_active',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('departments');
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class, 'school_id', 'id');
    }

    /**
     * Get all users belonging to this department
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'department_id', 'id');
    }

    /**
     * Faculty belonging to this department, via the department_id foreign key.
     *
     * Backfilled from the legacy free-text `department` column by
     * 2026_10_01_120000_add_department_id_to_faculty_table. Rows whose string never matched a
     * department code or name keep a null department_id, so they are excluded here; they are
     * reachable by the string column until they are reassigned.
     */
    public function faculty(): HasMany
    {
        return $this->hasMany(Faculty::class, 'department_id', 'id');
    }

    /**
     * Get all courses belonging to this department
     */
    public function courses(): HasMany
    {
        return $this->hasMany(Course::class, 'department_id');
    }

    /**
     * Get the department head user if exists
     */
    public function head()
    {
        if (! $this->head_email) {
            return null;
        }

        return User::where('email', $this->head_email)
            ->where('department_id', $this->id)
            ->whereIn('role', ['department_head', 'program_chair'])
            ->first();
    }

    /**
     * Scope to get only active departments
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope to filter departments by school
     */
    public function scopeForSchool(Builder $query, School|int $school): Builder
    {
        $schoolId = $school instanceof School ? $school->id : $school;

        return $query->where('school_id', $schoolId);
    }

    /**
     * Get users count
     *
     * An aggregated `users_count` attribute (from `withCount()`) is preferred over
     * the live count so listings do not run a query per row.
     */
    public function getUsersCount(): int
    {
        if (array_key_exists('users_count', $this->attributes)) {
            return (int) $this->attributes['users_count'];
        }

        if ($this->relationLoaded('users')) {
            return $this->users->count();
        }

        return $this->users()->count();
    }

    /**
     * Get faculty count
     *
     * An aggregated `faculty_count` attribute (from `withCount()`) is preferred over
     * the live count so listings do not run a query per row.
     */
    public function getFacultyCount(): int
    {
        if (array_key_exists('faculty_count', $this->attributes)) {
            return (int) $this->attributes['faculty_count'];
        }

        if ($this->relationLoaded('faculty')) {
            return $this->faculty->count();
        }

        return $this->faculty()->count();
    }

    /**
     * Get courses count
     *
     * An aggregated `courses_count` attribute (from `withCount()`) is preferred over
     * the live count so listings do not run a query per row.
     */
    public function getCoursesCount(): int
    {
        if (array_key_exists('courses_count', $this->attributes)) {
            return (int) $this->attributes['courses_count'];
        }

        if ($this->relationLoaded('courses')) {
            return $this->courses->count();
        }

        return $this->courses()->count();
    }

    /**
     * Get full department name with code and school
     */
    public function getFullNameAttribute(): string
    {
        return "{$this->name} ({$this->code}) - {$this->school->name}";
    }

    /**
     * Get department name with code only
     */
    public function getNameWithCodeAttribute(): string
    {
        return "{$this->name} ({$this->code})";
    }

    /**
     * Get all administrative users for this department
     */
    public function administrators()
    {
        return $this->users()
            ->whereIn('role', [
                'department_head',
                'program_chair',
            ]);
    }

    /**
     * Get all faculty users for this department
     */
    public function facultyUsers()
    {
        return $this->users()
            ->whereIn('role', [
                'professor',
                'associate_professor',
                'assistant_professor',
                'instructor',
                'part_time_faculty',
            ]);
    }

    /**
     * Get all support staff users for this department
     */
    public function supportStaff()
    {
        return $this->users()
            ->whereIn('role', [
                'administrative_assistant',
                'it_support',
            ]);
    }

    /**
     * Check if department has any users
     */
    public function hasUsers(): bool
    {
        return $this->users()->exists();
    }

    /**
     * Check if department has any faculty
     */
    public function hasFaculty(): bool
    {
        return $this->faculty()->exists();
    }

    /**
     * Check if department has any courses
     */
    public function hasCourses(): bool
    {
        return $this->courses()->exists();
    }

    /**
     * Boot method for model events
     */
    protected static function boot(): void
    {
        parent::boot();

        // Ensure code is uppercase when creating/updating
        self::creating(function (Department $department): void {
            $department->code = mb_strtoupper($department->code);
        });

        self::updating(function (Department $department): void {
            $department->code = mb_strtoupper($department->code);
        });

        // When deleting a department, handle related records
        self::deleting(function (Department $department): void {
            // Set users' department_id to null instead of deleting users
            $department->users()->update(['department_id' => null]);

            // Unassign faculty through the foreign key. The legacy free-text column is cleared
            // too so it cannot keep matching a department that no longer exists.
            $faculty = $department->faculty()->get();

            if ($faculty->isNotEmpty()) {
                Faculty::whereIn('id', $faculty->modelKeys())->update([
                    'department_id' => null,
                    'department' => null,
                ]);
            }

            // Set courses' department_id to null instead of deleting courses
            $department->courses()->update(['department_id' => null]);
        });
    }

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'school_id' => 'integer',
            'is_active' => 'boolean',
            'metadata' => 'array',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
