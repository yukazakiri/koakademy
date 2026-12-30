<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

final class ClassPostSubmissionAttempt extends Model
{
    use LogsActivity;

    use HasFactory;

    #[Override]
    protected $fillable = [
        'submission_id',
        'attempt_number',
        'content',
        'attachments',
        'status',
        'is_late',
        'points',
        'feedback',
        'rubric_scores',
        'submitted_at',
        'unsubmitted_at',
        'graded_at',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'submission_id',
                'attempt_number',
                'status',
                'is_late',
                'points',
                'rubric_scores',
                'submitted_at',
                'unsubmitted_at',
                'graded_at',
                'content',
                'attachments',
                'feedback',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('class_submission_attempts');
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(ClassPostSubmission::class, 'submission_id');
    }

    protected function points(): Attribute
    {
        return Attribute::make(
            get: static function (mixed $value): int|float|null {
                if ($value === null || $value === '') {
                    return null;
                }

                $float = round((float) $value, 4);

                return abs($float - round($float)) < 0.00001
                    ? (int) round($float)
                    : $float;
            },
            set: static fn (mixed $value): ?string => $value === null || $value === ''
                ? null
                : number_format((float) $value, 4, '.', ''),
        );
    }

    protected function casts(): array
    {
        return [
            'submission_id' => 'int',
            'attempt_number' => 'int',
            'attachments' => 'array',
            'is_late' => 'boolean',
            'rubric_scores' => 'array',
            'submitted_at' => 'datetime',
            'unsubmitted_at' => 'datetime',
            'graded_at' => 'datetime',
        ];
    }
}
