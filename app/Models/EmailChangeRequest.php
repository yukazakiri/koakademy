<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string $current_email
 * @property string $new_email
 * @property string $confirm_token_hash
 * @property string $cancel_token_hash
 * @property int $session_version
 * @property string|null $requested_ip
 * @property string|null $requested_user_agent
 * @property Carbon $expires_at
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $user
 */
final class EmailChangeRequest extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'current_email',
        'new_email',
        'confirm_token_hash',
        'cancel_token_hash',
        'session_version',
        'requested_ip',
        'requested_user_agent',
        'expires_at',
        'confirmed_at',
        'cancelled_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'confirm_token_hash',
        'cancel_token_hash',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isPending(): bool
    {
        return $this->confirmed_at === null
            && $this->cancelled_at === null
            && $this->expires_at->isFuture();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'session_version' => 'integer',
            'expires_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }
}
