<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Override;

/**
 * @property int $id
 * @property string $scope
 * @property int|null $school_id
 * @property array<string, mixed> $configuration
 * @property string $content_sha256
 * @property int $revision
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read School|null $school
 * @property-read User|null $updatedBy
 */
final class LegalNoticeConfiguration extends Model
{
    #[Override]
    protected $table = 'legal_notice_configurations';

    #[Override]
    protected $fillable = [
        'scope',
        'school_id',
        'configuration',
        'content_sha256',
        'revision',
        'updated_by',
    ];

    /**
     * @return BelongsTo<School, $this>
     */
    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class, 'school_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'configuration' => 'array',
            'revision' => 'integer',
        ];
    }
}
