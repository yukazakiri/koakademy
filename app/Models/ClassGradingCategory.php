<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Override;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

final class ClassGradingCategory extends Model
{
    use LogsActivity;

    use HasFactory;

    #[Override]
    protected $fillable = [
        'class_id',
        'key',
        'label',
        'weight',
        'drop_lowest_count',
        'sort_order',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'class_id',
                'key',
                'label',
                'weight',
                'drop_lowest_count',
                'sort_order',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('class_grading_categories');
    }

    public function class(): BelongsTo
    {
        return $this->belongsTo(Classes::class, 'class_id');
    }

    public function posts(): HasMany
    {
        return $this->hasMany(ClassPost::class, 'grading_category_id');
    }

    protected function casts(): array
    {
        return [
            'class_id' => 'int',
            'weight' => 'float',
            'drop_lowest_count' => 'int',
            'sort_order' => 'int',
        ];
    }
}
