<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\Gender;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Repeatable post-cutover sweep to normalize any legacy student gender values
 * written by old application instances during rolling deployments.
 */
final class NormalizeStudentGenderCommand extends Command
{
    protected $signature = 'students:normalize-gender {--dry-run : Report rows that would be updated without modifying them}';

    protected $description = 'Normalize legacy student gender values to canonical Gender enum values';

    public function handle(): int
    {
        if (! Schema::hasTable('students') || ! Schema::hasColumn('students', 'gender')) {
            $this->warn('The students.gender column is not available.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $updated = 0;

        DB::table('students')
            ->select(['id', 'gender'])
            ->whereNotNull('gender')
            ->orderBy('id')
            ->chunkById(500, function ($students) use ($dryRun, &$updated): void {
                foreach ($students as $student) {
                    $normalized = Gender::tryFromInput($student->gender);

                    if ($normalized === null || $normalized->value === $student->gender) {
                        continue;
                    }

                    if ($dryRun) {
                        $updated++;

                        continue;
                    }

                    $affected = DB::table('students')
                        ->where('id', $student->id)
                        ->where('gender', $student->gender)
                        ->update(['gender' => $normalized->value]);
                    $updated += $affected;
                }
            });

        $verb = $dryRun ? 'Would normalize' : 'Normalized';
        $this->info("{$verb} {$updated} student gender row(s).");

        return self::SUCCESS;
    }
}
