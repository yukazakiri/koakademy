<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Override;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

final class ClassTopic extends Model
{
    use LogsActivity;

    use HasFactory;
    use SoftDeletes;

    #[Override]
    protected $fillable = [
        'class_id',
        'title',
        'description',
        'sort_order',
        'is_collapsed',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'class_id',
                'title',
                'description',
                'sort_order',
                'is_collapsed',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('class_topics');
    }

    public function class(): BelongsTo
    {
        return $this->belongsTo(Classes::class, 'class_id');
    }

    public function posts(): HasMany
    {
        return $this->hasMany(ClassPost::class, 'topic_id');
    }

    protected function casts(): array
    {
        return [
            'class_id' => 'int',
            'sort_order' => 'int',
            'is_collapsed' => 'boolean',
        ];
    }
}
