<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class EventReminder extends Model
{
    /** @use HasFactory<\Database\Factories\EventReminderFactory> */
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * Listed explicitly because the model is guarded application-wide: an
     * empty allowlist would reject every column.
     *
     * @var list<string>
     */
    protected $fillable = [
        'event_id',
        'user_id',
        'reminder_type',
        'minutes_before',
        'status',
        'scheduled_at',
        'sent_at',
        'message',
        'delivery_data',
        'failure_reason',
        'retry_count',
    ];

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    protected function casts(): array
    {
        return [
            'minutes_before' => 'integer',
            'retry_count' => 'integer',
            'scheduled_at' => 'datetime',
            'sent_at' => 'datetime',
            'delivery_data' => 'array',
        ];
    }
}
