<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Override;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

final class ClassPostSubmission extends Model
{
    use LogsActivity;

    use HasFactory;

    #[Override]
    protected $fillable = [
        'class_post_id',
        'student_id',
        'content',
        'attachments',
        'points',
        'feedback',
        'rubric_scores',
        'quiz_answers',
        'status',
        'attempt_number',
        'is_late',
        'is_excused',
        'submitted_at',
        'unsubmitted_at',
        'graded_at',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'class_post_id',
                'student_id',
                'points',
                'rubric_scores',
                'status',
                'attempt_number',
                'is_late',
                'is_excused',
                'submitted_at',
                'unsubmitted_at',
                'graded_at',
                'content',
                'attachments',
                'feedback',
                'quiz_answers',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('class_submissions');
    }

    public function classPost(): BelongsTo
    {
        return $this->belongsTo(ClassPost::class, 'class_post_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(ClassPostSubmissionAttempt::class, 'submission_id')
            ->orderByDesc('attempt_number');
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
            'attachments' => 'array',
            'rubric_scores' => 'array',
            'quiz_answers' => 'array',
            'attempt_number' => 'int',
            'is_late' => 'boolean',
            'is_excused' => 'boolean',
            'submitted_at' => 'datetime',
            'unsubmitted_at' => 'datetime',
            'graded_at' => 'datetime',
        ];
    }
}
