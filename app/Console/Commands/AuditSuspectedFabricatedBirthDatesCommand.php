<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\School;
use App\Models\Student;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Override;

final class AuditSuspectedFabricatedBirthDatesCommand extends Command
{
    private const string REVIEW_NOTE = 'Read-only audit for registrar review. Real 18-year-old students created on or near their birthday will also match this heuristic and must not be changed automatically; verify against official birth records before making any edits.';

    #[Override]
    protected $signature = 'students:audit-fabricated-birth-dates
        {--school= : Filter by school ID or school code}
        {--window-days=1 : Maximum day difference between birth_date and (created_at - 18 years)}
        {--json : Output machine-readable JSON instead of a table}';

    #[Override]
    protected $description = 'Identify student records whose birth_date matches (created_at - 18 years) for manual registrar review without modifying any data.';

    public function handle(): int
    {
        $windowOption = $this->option('window-days');
        $windowDays = filter_var($windowOption, FILTER_VALIDATE_INT);

        if ($windowDays === false || $windowDays < 0) {
            return $this->emitFailure('The --window-days option must be a non-negative integer.');
        }

        $schoolId = $this->resolveSchoolFilter($this->option('school'));
        if ($schoolId === false) {
            return self::FAILURE;
        }

        $query = Student::query()
            ->withoutSchoolScope()
            ->whereNotNull('birth_date')
            ->whereNotNull('created_at')
            ->select([
                'id',
                'school_id',
                'institution_id',
                'student_id',
                'first_name',
                'middle_name',
                'last_name',
                'suffix',
                'email',
                'birth_date',
                'age',
                'created_at',
            ]);

        if ($schoolId !== null) {
            $query->where(static function (Builder $scope) use ($schoolId): void {
                $scope->where('school_id', $schoolId)
                    ->orWhere(static function (Builder $legacy) use ($schoolId): void {
                        $legacy->whereNull('school_id')
                            ->where('institution_id', $schoolId);
                    });
            });
        }

        $scannedCount = 0;
        $candidates = [];

        $query->orderBy('id')->chunkById(500, function ($students) use (&$scannedCount, &$candidates, $windowDays): void {
            foreach ($students as $student) {
                $scannedCount++;

                if ($student->birth_date === null || $student->created_at === null) {
                    continue;
                }

                $expectedFabricated = $student->created_at->copy()->subYears(18)->startOfDay();
                $birthDate = $student->birth_date->copy()->startOfDay();
                $dayDelta = (int) round(abs($expectedFabricated->diffInDays($birthDate)));

                if ($dayDelta > $windowDays) {
                    continue;
                }

                $candidates[] = [
                    'id' => $student->id,
                    'school_id' => $student->school_id ?? $student->institution_id,
                    'student_number' => (string) $student->student_id,
                    'name' => $student->full_name,
                    'email' => $student->email,
                    'birth_date' => $student->birth_date->format('Y-m-d'),
                    'age' => $student->age,
                    'created_at' => $student->created_at->toIso8601String(),
                    'expected_fabricated_birth_date' => $expectedFabricated->format('Y-m-d'),
                    'day_delta' => $dayDelta,
                ];
            }
        });

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'read_only' => true,
                'school_id' => $schoolId,
                'window_days' => $windowDays,
                'scanned_count' => $scannedCount,
                'candidate_count' => count($candidates),
                'note' => self::REVIEW_NOTE,
                'candidates' => $candidates,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->warn(self::REVIEW_NOTE);

        if ($candidates === []) {
            $this->info("Scanned {$scannedCount} student record(s). No suspected fabricated birth dates found within ±{$windowDays} day(s).");

            return self::SUCCESS;
        }

        $rows = array_map(
            static fn (array $candidate): array => [
                (string) $candidate['id'],
                $candidate['school_id'] !== null ? (string) $candidate['school_id'] : 'N/A',
                $candidate['student_number'],
                (string) $candidate['name'],
                (string) ($candidate['email'] ?? ''),
                $candidate['birth_date'],
                $candidate['age'] !== null ? (string) $candidate['age'] : 'N/A',
                $candidate['created_at'],
                $candidate['expected_fabricated_birth_date'],
                (string) $candidate['day_delta'],
            ],
            $candidates,
        );

        $this->table(
            ['ID', 'School ID', 'Student #', 'Name', 'Email', 'Birth Date', 'Age', 'Created At', 'Expected (-18y)', 'Delta (d)'],
            $rows,
        );

        $candidateCount = count($candidates);
        $this->info("Found {$candidateCount} candidate student record(s) out of {$scannedCount} scanned within ±{$windowDays} day(s).");

        return self::SUCCESS;
    }

    private function resolveSchoolFilter(mixed $schoolOption): int|false|null
    {
        if (! is_string($schoolOption) || mb_trim($schoolOption) === '') {
            return null;
        }

        $trimmed = mb_trim($schoolOption);

        if (ctype_digit($trimmed)) {
            return (int) $trimmed;
        }

        $school = School::query()
            ->whereRaw('LOWER(code) = ?', [mb_strtolower($trimmed)])
            ->first();

        if (! $school instanceof School) {
            $this->emitFailure("No school matched [{$trimmed}].");

            return false;
        }

        return (int) $school->id;
    }

    private function emitFailure(string $message): int
    {
        if ($this->option('json')) {
            $this->line((string) json_encode([
                'error' => true,
                'message' => $message,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->error($message);
        }

        return self::FAILURE;
    }
}
