<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ClassPostPublicationStatus;
use App\Enums\ClassPostType;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Override;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

final class ClassPost extends Model
{
    use HasFactory;
    use LogsActivity;
    use SoftDeletes;

    private const array WORKFLOW_STATUSES = [
        'backlog',
        'in_progress',
        'review',
        'done',
        'blocked',
    ];

    #[Override]
    protected $fillable = [
        'class_id',
        'topic_id',
        'title',
        'content',
        'instruction',
        'type',
        'publication_status',
        'published_at',
        'status',
        'priority',
        'start_date',
        'due_date',
        'due_at',
        'late_policy',
        'allow_unsubmit',
        'progress_percent',
        'total_points',
        'grading_category_id',
        'term_period_key',
        'audience_mode',
        'assigned_student_ids',
        'rubric',
        'quiz_questions',
        'assigned_faculty_id',
        'attachments',
    ];

    /**
     * Configure activity logging options for this model
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'class_id', 'topic_id', 'title', 'content', 'instruction', 'type',
                'publication_status', 'published_at', 'status', 'priority', 'start_date',
                'due_date', 'due_at', 'late_policy', 'allow_unsubmit', 'progress_percent',
                'total_points', 'grading_category_id', 'term_period_key', 'audience_mode',
                'assigned_student_ids', 'rubric', 'quiz_questions', 'assigned_faculty_id', 'attachments',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $eventName): string => "Post '{$this->title}' was {$eventName}")
            ->useLogName('class_posts');
    }

    public function class(): BelongsTo
    {
        return $this->belongsTo(Classes::class, 'class_id');
    }

    public function topic(): BelongsTo
    {
        return $this->belongsTo(ClassTopic::class, 'topic_id');
    }

    public function gradingCategory(): BelongsTo
    {
        return $this->belongsTo(ClassGradingCategory::class, 'grading_category_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(ClassComment::class, 'class_post_id');
    }

    public function assignedFaculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class, 'assigned_faculty_id', 'id');
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(ClassPostSubmission::class, 'class_post_id');
    }

    #[Override]
    protected static function booted(): void
    {
        self::saving(static function (self $post): void {
            $publicationStatuses = ClassPostPublicationStatus::values();
            $rawStatus = $post->getAttribute('status');
            $rawPubStatus = $post->getAttribute('publication_status');

            if (is_string($rawStatus) && in_array($rawStatus, $publicationStatuses, true)) {
                if (! $post->isDirty('publication_status') || $rawPubStatus === null || $rawPubStatus === '') {
                    $post->publication_status = $rawStatus;
                }

                $originalStatus = $post->getOriginal('status');
                $post->status = is_string($originalStatus) && in_array($originalStatus, self::WORKFLOW_STATUSES, true)
                    ? $originalStatus
                    : 'backlog';
            }

            if ($post->publication_status === null || $post->publication_status === '') {
                $post->publication_status = ClassPostPublicationStatus::Published->value;
            }

            if ($post->status === null || $post->status === '') {
                $post->status = 'backlog';
            }

            if ($post->getAttribute('allow_unsubmit') === null) {
                $post->allow_unsubmit = true;
            }

            $timezone = (string) config('app.timezone', 'UTC');
            $rawDueAt = $post->getAttribute('due_at');
            $rawDueDate = $post->getAttribute('due_date');

            if ($rawDueAt !== null && ($rawDueDate === null || ($post->isDirty('due_at') && ! $post->isDirty('due_date')))) {
                $dueAtCarbon = $rawDueAt instanceof DateTimeInterface
                    ? Carbon::instance($rawDueAt)
                    : Carbon::parse((string) $rawDueAt, $timezone);
                $post->due_date = $dueAtCarbon->copy()->timezone($timezone)->toDateString();
            } elseif ($rawDueDate !== null && ($rawDueAt === null || ($post->isDirty('due_date') && ! $post->isDirty('due_at')))) {
                $dateString = $rawDueDate instanceof DateTimeInterface
                    ? Carbon::instance($rawDueDate)->toDateString()
                    : Carbon::parse((string) $rawDueDate, $timezone)->toDateString();
                $post->due_at = Carbon::parse($dateString, $timezone)->endOfDay();
            } elseif ($post->isDirty('due_at') && $rawDueAt === null && ! $post->isDirty('due_date')) {
                $post->due_date = null;
            } elseif ($post->isDirty('due_date') && $rawDueDate === null && ! $post->isDirty('due_at')) {
                $post->due_at = null;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'class_id' => 'int',
            'topic_id' => 'int',
            'type' => ClassPostType::class,
            'publication_status' => 'string',
            'published_at' => 'datetime',
            'status' => 'string',
            'priority' => 'string',
            'instruction' => 'string',
            'start_date' => 'date',
            'due_date' => 'date',
            'due_at' => 'datetime',
            'late_policy' => 'string',
            'allow_unsubmit' => 'boolean',
            'progress_percent' => 'int',
            'total_points' => 'int',
            'grading_category_id' => 'int',
            'term_period_key' => 'string',
            'audience_mode' => 'string',
            'assigned_student_ids' => 'array',
            'rubric' => 'array',
            'quiz_questions' => 'array',
            'assigned_faculty_id' => 'string',
            'attachments' => 'array',
        ];
    }
}
