<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;

final class GuardianAccessLink extends Model
{
    use HasFactory;

    #[Override]
    protected $fillable = [
        'school_id',
        'student_id',
        'guardian_name',
        'relationship',
        'token_hash',
        'created_by',
        'expires_at',
        'last_accessed_at',
        'revoked_at',
    ];

    public static function hashToken(string $plainToken): string
    {
        return hash('sha256', mb_trim($plainToken));
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function isActive(): bool
    {
        if ($this->revoked_at !== null) {
            return false;
        }

        return $this->expires_at === null || $this->expires_at->isFuture();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'last_accessed_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }
}
