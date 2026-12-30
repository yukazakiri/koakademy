<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Services\BulkActivityLogger;
use Illuminate\Support\Facades\DB;

final readonly class AuditedGradeFinalization
{
    public function __construct(private BulkActivityLogger $logger) {}

    public function finalize(Classes $class, bool $excludeVerified): int
    {
        return DB::transaction(function () use ($class, $excludeVerified): int {
            ClassEnrollment::acquireGradeWriteLock();
            $count = 0;
            $query = $class->class_enrollments()
                ->whereNotNull('grading_policy_version_id')
                ->where('is_grades_finalized', false);
            if ($excludeVerified) {
                $query->where('is_grades_verified', false);
            }

            $query->lockForUpdate()->chunkById(200, function ($enrollments) use ($class, &$count): void {
                $count += $class->class_enrollments()->whereKey($enrollments->modelKeys())
                    ->update(['is_grades_finalized' => true]);

                foreach ($enrollments as $enrollment) {
                    $old = $enrollment->getRawOriginal();
                    $this->logger->updated($enrollment, $old, [...$old, 'is_grades_finalized' => true]);
                }
            });

            return $count;
        });
    }
}
