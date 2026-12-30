<?php

declare(strict_types=1);

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Override;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Class Room
 *
 * @property-read Collection<int, Classes> $classes
 * @property-read int|null $classes_count
 * @property-read Collection<int, Schedule> $schedules
 * @property-read int|null $schedules_count
 *
 * @method static Builder<static>|Room newModelQuery()
 * @method static Builder<static>|Room newQuery()
 * @method static Builder<static>|Room query()
 *
 * @mixin \Eloquent
 */
final class Room extends Model
{
    use LogsActivity;

    use BelongsToSchool;
    use HasFactory;

    #[Override]
    protected $table = 'rooms';

    #[Override]
    protected $fillable = [
        'name',
        'class_code',
        'capacity',
        'type',
        'building',
        'is_active',
        'school_id',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'name',
                'class_code',
                'capacity',
                'type',
                'building',
                'is_active',
                'school_id',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('rooms');
    }

    public function classes()
    {
        return $this->hasMany(Classes::class);
    }

    public function schedules()
    {
        return $this->hasMany(Schedule::class, 'room_id', 'id');
    }

    protected function getSchedulesAttribute()
    {
        return $this->schedules()->get();
    }

    /**
     * Scope a query to only include active rooms
     */
    protected function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
