<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;

/**
 * Persistent campus gate entry/exit audit log supporting live & offline-replayed mobile scans.
 *
 * @property int $id
 * @property int|null $school_id
 * @property int|null $student_id
 * @property string|null $student_number
 * @property string|null $student_name
 * @property string|null $email
 * @property string $direction
 * @property string $gate_label
 * @property string $checkpoint_type
 * @property string $status
 * @property string|null $note
 * @property int|null $recorded_by
 * @property \Illuminate\Support\Carbon $scanned_at
 * @property \Illuminate\Support\Carbon|null $synced_at
 * @property string|null $client_scan_id
 * @property array<string, mixed>|null $metadata
 * @property-read Student|null $student
 * @property-read User|null $guardUser
 */
final class CampusGateLog extends Model
{
    use BelongsToSchool;

    #[Override]
    protected $table = 'campus_gate_logs';

    #[Override]
    protected $fillable = [
        'school_id',
        'student_id',
        'student_number',
        'student_name',
        'email',
        'direction',
        'gate_label',
        'checkpoint_type',
        'status',
        'note',
        'recorded_by',
        'scanned_at',
        'synced_at',
        'client_scan_id',
        'metadata',
    ];

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    /** @return BelongsTo<User, $this> */
    public function guardUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    protected function casts(): array
    {
        return [
            'scanned_at' => 'datetime',
            'synced_at' => 'datetime',
            'metadata' => 'array',
        ];
    }
}
