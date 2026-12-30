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

final class GradingPolicy extends Model
{
    use LogsActivity;

    use HasFactory;

    #[Override]
    protected $fillable = [
        'school_id',
        'name',
        'active_version_id',
        'created_by',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'school_id',
                'name',
                'active_version_id',
                'created_by',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('grading_policies');
    }

    /** @return BelongsTo<School, $this> */
    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    /** @return BelongsTo<GradingPolicyVersion, $this> */
    public function activeVersion(): BelongsTo
    {
        return $this->belongsTo(GradingPolicyVersion::class, 'active_version_id');
    }

    /** @return HasMany<GradingPolicyVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(GradingPolicyVersion::class);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
