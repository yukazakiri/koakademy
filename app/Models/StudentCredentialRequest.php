<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CredentialReleaseMethod;
use App\Enums\CredentialRequestStatus;
use App\Enums\CredentialType;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Override;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * First-class Registrar credential / official document request submitted by students or alumni.
 *
 * @property int $id
 * @property int|null $school_id
 * @property int $student_id
 * @property int|null $user_id
 * @property string $reference_number
 * @property CredentialType $credential_type
 * @property int $copies
 * @property string $purpose
 * @property CredentialReleaseMethod $release_method
 * @property string|null $student_notes
 * @property CredentialRequestStatus $status
 * @property string $clearance_status_snapshot
 * @property string $unpaid_balance_snapshot
 * @property int $active_holds_snapshot
 * @property string|null $fee_amount
 * @property string|null $or_number
 * @property int|null $reviewed_by_user_id
 * @property string|null $registrar_notes
 * @property string|null $pickup_instructions
 * @property Carbon|null $expected_release_at
 * @property Carbon|null $reviewed_at
 * @property Carbon|null $ready_at
 * @property Carbon|null $released_at
 * @property Carbon|null $cancelled_at
 * @property array<int, array<string, mixed>>|null $history
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Student|null $student
 * @property-read User|null $user
 * @property-read User|null $reviewer
 */
final class StudentCredentialRequest extends Model
{
    use BelongsToSchool;
    use LogsActivity;

    #[Override]
    protected $table = 'student_credential_requests';

    #[Override]
    protected $fillable = [
        'school_id',
        'student_id',
        'user_id',
        'reference_number',
        'credential_type',
        'copies',
        'purpose',
        'release_method',
        'student_notes',
        'status',
        'clearance_status_snapshot',
        'unpaid_balance_snapshot',
        'active_holds_snapshot',
        'fee_amount',
        'or_number',
        'reviewed_by_user_id',
        'registrar_notes',
        'pickup_instructions',
        'expected_release_at',
        'reviewed_at',
        'ready_at',
        'released_at',
        'cancelled_at',
        'history',
    ];

    protected $attributes = [
        'copies' => 1,
        'release_method' => 'campus_pickup',
        'status' => 'pending',
        'clearance_status_snapshot' => 'cleared',
        'unpaid_balance_snapshot' => 0,
        'active_holds_snapshot' => 0,
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'credential_type',
                'copies',
                'purpose',
                'release_method',
                'status',
                'fee_amount',
                'or_number',
                'registrar_notes',
                'pickup_instructions',
                'expected_release_at',
            ])
            ->logOnlyDirty()
            ->useLogName('student_credential_requests');
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    /** @param Builder<self> $query */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', CredentialRequestStatus::openValues());
    }

    protected function casts(): array
    {
        return [
            'school_id' => 'integer',
            'student_id' => 'integer',
            'user_id' => 'integer',
            'reviewed_by_user_id' => 'integer',
            'credential_type' => CredentialType::class,
            'status' => CredentialRequestStatus::class,
            'release_method' => CredentialReleaseMethod::class,
            'copies' => 'integer',
            'unpaid_balance_snapshot' => 'decimal:2',
            'active_holds_snapshot' => 'integer',
            'fee_amount' => 'decimal:2',
            'expected_release_at' => 'date',
            'reviewed_at' => 'datetime',
            'ready_at' => 'datetime',
            'released_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'history' => 'array',
        ];
    }
}
