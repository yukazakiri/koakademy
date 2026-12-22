<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;
use Override;

/**
 * Append-only audit record capturing the server-resolved legal notice shown
 * when an applicant or continuing student submitted enrollment consent.
 *
 * @property int $id
 * @property int|null $school_id
 * @property int|null $student_id
 * @property int|null $student_enrollment_id
 * @property string $flow
 * @property bool $privacy_consented
 * @property bool $marketing_consented
 * @property Carbon $consented_at
 * @property string $notice_scope
 * @property int|null $notice_configuration_id
 * @property string $notice_mode
 * @property string $notice_version
 * @property Carbon|null $notice_effective_date
 * @property string|null $notice_url
 * @property string $notice_content_sha256
 * @property array<string, mixed> $notice_snapshot
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read School|null $school
 * @property-read Student|null $student
 * @property-read StudentEnrollment|null $studentEnrollment
 * @property-read LegalNoticeConfiguration|null $noticeConfiguration
 */
final class EnrollmentConsentRecord extends Model
{
    public const string FLOW_PUBLIC_APPLICANT = 'public_applicant';

    public const string FLOW_CONTINUING_ENROLLMENT = 'continuing_enrollment';

    #[Override]
    protected $table = 'enrollment_consent_records';

    #[Override]
    protected $fillable = [
        'school_id',
        'student_id',
        'student_enrollment_id',
        'flow',
        'privacy_consented',
        'marketing_consented',
        'consented_at',
        'notice_scope',
        'notice_configuration_id',
        'notice_mode',
        'notice_version',
        'notice_effective_date',
        'notice_url',
        'notice_content_sha256',
        'notice_snapshot',
    ];

    /**
     * @return BelongsTo<School, $this>
     */
    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class, 'school_id');
    }

    /**
     * @return BelongsTo<Student, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    /**
     * @return BelongsTo<StudentEnrollment, $this>
     */
    public function studentEnrollment(): BelongsTo
    {
        return $this->belongsTo(StudentEnrollment::class, 'student_enrollment_id');
    }

    /**
     * @return BelongsTo<LegalNoticeConfiguration, $this>
     */
    public function noticeConfiguration(): BelongsTo
    {
        return $this->belongsTo(LegalNoticeConfiguration::class, 'notice_configuration_id');
    }

    #[Override]
    protected static function booted(): void
    {
        self::updating(static function (): never {
            throw new LogicException('Enrollment consent records are append-only and cannot be modified.');
        });

        self::deleting(static function (): never {
            throw new LogicException('Enrollment consent records are append-only and cannot be deleted.');
        });
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'privacy_consented' => 'boolean',
            'marketing_consented' => 'boolean',
            'consented_at' => 'datetime',
            'notice_effective_date' => 'date:Y-m-d',
            'notice_snapshot' => 'array',
        ];
    }
}
