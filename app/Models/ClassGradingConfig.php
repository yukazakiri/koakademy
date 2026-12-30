<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ClassGradingScoreMode;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

final class ClassGradingConfig extends Model
{
    use LogsActivity;

    use HasFactory;

    #[Override]
    protected $fillable = [
        'class_id',
        'preset_key',
        'score_entry_mode',
        'transmutation_enabled',
        'transmutation_table',
        'drop_lowest_enabled',
        'treat_missing_as_zero',
        'allow_excused',
        'updated_by',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'class_id',
                'preset_key',
                'score_entry_mode',
                'transmutation_enabled',
                'transmutation_table',
                'drop_lowest_enabled',
                'treat_missing_as_zero',
                'allow_excused',
                'updated_by',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('class_grading_config');
    }

    public function class(): BelongsTo
    {
        return $this->belongsTo(Classes::class, 'class_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    protected function casts(): array
    {
        return [
            'class_id' => 'int',
            'score_entry_mode' => ClassGradingScoreMode::class,
            'transmutation_enabled' => 'boolean',
            'transmutation_table' => 'array',
            'drop_lowest_enabled' => 'boolean',
            'treat_missing_as_zero' => 'boolean',
            'allow_excused' => 'boolean',
            'updated_by' => 'int',
        ];
    }
}
