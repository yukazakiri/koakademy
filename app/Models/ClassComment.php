<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Override;

final class ClassComment extends Model
{
    use HasFactory;
    use SoftDeletes;

    #[Override]
    protected $fillable = [
        'class_id',
        'class_post_id',
        'user_id',
        'student_id',
        'visibility',
        'body',
    ];

    public function class(): BelongsTo
    {
        return $this->belongsTo(Classes::class, 'class_id');
    }

    public function classPost(): BelongsTo
    {
        return $this->belongsTo(ClassPost::class, 'class_post_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    protected function casts(): array
    {
        return [
            'class_id' => 'int',
            'class_post_id' => 'int',
            'user_id' => 'int',
            'student_id' => 'int',
            'visibility' => 'string',
        ];
    }
}
