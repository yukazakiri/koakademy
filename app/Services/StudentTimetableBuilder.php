<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Schedule;
use App\Models\Student;
use DateTimeInterface;
use Exception;
use Illuminate\Support\Collection;
use Throwable;

final class StudentTimetableBuilder
{
    /** @var list<string> */
    public const array DAYS = [
        'Monday',
        'Tuesday',
        'Wednesday',
        'Thursday',
        'Friday',
        'Saturday',
        'Sunday',
    ];

    /**
     * Build the shared view data used by every student timetable PDF surface.
     *
     * @return array{
     *     student: array<string, mixed>,
     *     classes: Collection<int, array<string, mixed>>,
     *     timetable: array<string, mixed>
     * }
     */
    public function build(Student $student, ?string $schoolYear = null, int|string|null $semester = null): array
    {
        $settings = app(GeneralSettingsService::class);
        $selectedSchoolYear = $schoolYear ?? $settings->getCurrentSchoolYearString();
        $selectedSemester = $semester !== null ? (int) $semester : $settings->getCurrentSemester();
        $schoolYearVariants = $this->schoolYearVariants($selectedSchoolYear);

        $enrollments = $student->classEnrollments()
            ->where('status', true)
            ->whereHas('class', function ($query) use ($schoolYearVariants, $selectedSemester): void {
                $query->whereIn('school_year', $schoolYearVariants)
                    ->where('semester', $selectedSemester);
            })
            ->with([
                'class.subject',
                'class.subjectByCodeFallback',
                'class.shsSubject',
                'class.faculty',
                'class.room',
            ])
            ->get();

        $classIds = $enrollments->pluck('class_id')->filter()->unique()->values();

        $schedules = Schedule::query()
            ->whereIn('class_id', $classIds)
            ->with([
                'class.subject',
                'class.subjectByCodeFallback',
                'class.shsSubject',
                'class.faculty',
                'class.room',
                'room',
            ])
            ->get()
            ->filter(static fn (Schedule $schedule): bool => ! in_array(
                mb_strtolower((string) ($schedule->status ?? 'published')),
                ['draft', 'cancelled'],
                true,
            ))
            ->sort(fn (Schedule $a, Schedule $b): int => $this->compareSchedules($a, $b))
            ->values();

        if ($schedules->isEmpty()) {
            throw new Exception('No schedules found for this student.');
        }

        $classes = $enrollments
            ->filter(static fn ($enrollment): bool => $enrollment->class !== null)
            ->unique('class_id')
            ->map(function ($enrollment): array {
                $class = $enrollment->class;
                $subject = $class->subject ?? $class->subjectByCodeFallback;
                $subjectCode = $subject?->code ?? $class->subject_code ?? 'N/A';
                $subjectTitle = $subject?->title
                    ?? $class->shsSubject?->title
                    ?? $class->subject_title
                    ?? $subjectCode;

                return [
                    'subject_code' => $subjectCode,
                    'subject_title' => $subjectTitle,
                    'section' => $class->section ?? 'N/A',
                    'instructor' => $class->faculty?->full_name ?? 'TBD',
                    'units' => $subject?->units ?? $class->shsSubject?->units ?? 0,
                    'classification' => ucfirst(mb_strtolower((string) ($class->classification ?: 'Lecture'))),
                ];
            })
            ->sortBy('subject_code')
            ->values();

        return [
            'student' => [
                'student_id' => $student->student_id,
                'full_name' => $student->full_name,
                'email' => $student->email ?? 'N/A',
                'phone' => $student->phone ?? 'N/A',
                'course' => $student->course?->code ?? 'N/A',
                'birth_date' => $student->birth_date?->format('M d, Y') ?? 'N/A',
                'gender' => $student->gender ?? 'N/A',
                'address' => $student->address ?? 'N/A',
            ],
            'classes' => $classes,
            'timetable' => $this->buildTimetable($schedules, $selectedSchoolYear, $selectedSemester),
        ];
    }

    /**
     * @param  Collection<int, Schedule>  $schedules
     * @return array<string, mixed>
     */
    private function buildTimetable(Collection $schedules, string $schoolYear, int $semester): array
    {
        $candidates = [];
        $unplacedMeetings = [];
        $usedDays = [];
        $boundaryMinutes = [];

        foreach ($schedules as $schedule) {
            $normalizedDay = $this->normalizeDay($schedule->day_of_week);
            $startTime = $this->normalizeTime($schedule->start_time);
            $endTime = $this->normalizeTime($schedule->end_time);
            $startMinutes = $startTime !== null ? $this->timeToMinutes($startTime) : null;
            $endMinutes = $endTime !== null ? $this->timeToMinutes($endTime) : null;

            if ($normalizedDay === null || $startMinutes === null || $endMinutes === null || $endMinutes <= $startMinutes) {
                $meeting = $this->buildMeeting(
                    $schedule,
                    $normalizedDay ?? (string) ($schedule->day_of_week ?? 'Unknown'),
                );
                $meeting['note'] = 'This meeting has an invalid day or time and could not be placed in the weekly grid.';
                $unplacedMeetings[] = $meeting;

                continue;
            }

            $candidates[] = [
                'schedule' => $schedule,
                'day' => $normalizedDay,
                'day_index' => (int) array_search($normalizedDay, self::DAYS, true),
                'start_minutes' => $startMinutes,
                'end_minutes' => $endMinutes,
            ];
            $usedDays[$normalizedDay] = true;
            $boundaryMinutes[$startMinutes] = true;
            $boundaryMinutes[$endMinutes] = true;
        }

        usort($candidates, static function (array $a, array $b): int {
            return [$a['day_index'], $a['start_minutes'], $a['end_minutes'], $a['schedule']->id]
                <=> [$b['day_index'], $b['start_minutes'], $b['end_minutes'], $b['schedule']->id];
        });

        $days = array_values(array_filter(
            self::DAYS,
            static fn (string $day): bool => isset($usedDays[$day]),
        ));

        $grid = [];
        $rowByStartMinutes = [];
        $boundaries = array_keys($boundaryMinutes);
        sort($boundaries, SORT_NUMERIC);

        if ($boundaries !== []) {
            $boundaryIndex = array_flip($boundaries);

            for ($index = 0; $index < count($boundaries) - 1; $index++) {
                $startMinutes = $boundaries[$index];
                $endMinutes = $boundaries[$index + 1];
                $startLabel = $this->minutesToTime($startMinutes);
                $endLabel = $this->minutesToTime($endMinutes);

                $rowByStartMinutes[$startMinutes] = $boundaryIndex[$startMinutes];
                $row = [
                    'time' => $startLabel,
                    'end_time' => $endLabel,
                    'time_range' => $startLabel.' - '.$endLabel,
                    'formatted_start' => $this->formatTime12($startMinutes),
                    'formatted_range' => $this->formatTime12($startMinutes).' - '.$this->formatTime12($endMinutes),
                ];

                foreach ($days as $day) {
                    $row[$day] = null;
                }

                $grid[] = $row;
            }

            if ($boundaries !== []) {
                $lastBoundary = $boundaries[count($boundaries) - 1];
                $rowByStartMinutes[$lastBoundary] = $boundaryIndex[$lastBoundary];
            }
        }

        $occupied = [];

        foreach ($candidates as $candidate) {
            /** @var Schedule $schedule */
            $schedule = $candidate['schedule'];
            $startRow = $rowByStartMinutes[$candidate['start_minutes']] ?? null;
            $endRow = $rowByStartMinutes[$candidate['end_minutes']] ?? null;

            if ($startRow === null || $endRow === null || $endRow <= $startRow) {
                $meeting = $this->buildMeeting($schedule, $candidate['day']);
                $meeting['note'] = 'This meeting could not be placed in the weekly grid.';
                $unplacedMeetings[] = $meeting;

                continue;
            }

            $hasConflict = false;
            for ($rowIndex = $startRow; $rowIndex < $endRow; $rowIndex++) {
                if (isset($occupied[$rowIndex.'|'.$candidate['day']])) {
                    $hasConflict = true;
                    break;
                }
            }

            if ($hasConflict) {
                $meeting = $this->buildMeeting($schedule, $candidate['day']);
                $meeting['note'] = 'This meeting overlaps another meeting in the weekly grid.';
                $unplacedMeetings[] = $meeting;

                continue;
            }

            for ($rowIndex = $startRow; $rowIndex < $endRow; $rowIndex++) {
                $occupied[$rowIndex.'|'.$candidate['day']] = true;
            }

            $block = $this->buildMeeting($schedule, $candidate['day']);
            $block['span'] = $endRow - $startRow;
            $grid[$startRow][$candidate['day']] = $block;
        }

        return [
            'school_year' => GeneralSettingsService::normalizeSchoolYear($schoolYear),
            'semester' => $semester,
            'days' => $days,
            'grid' => $grid,
            'unplaced' => $unplacedMeetings,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildMeeting(Schedule $schedule, string $day): array
    {
        $class = $schedule->class;
        $subject = $class?->subject ?? $class?->subjectByCodeFallback;
        $subjectCode = $subject?->code ?? $class?->subject_code ?? 'N/A';
        $subjectTitle = $subject?->title
            ?? $class?->shsSubject?->title
            ?? $class?->subject_title
            ?? $subjectCode;
        $normalizedStart = $this->normalizeTime($schedule->start_time);
        $normalizedEnd = $this->normalizeTime($schedule->end_time);
        $startTime = $normalizedStart ?? 'TBA';
        $endTime = $normalizedEnd ?? 'TBA';
        $formattedRange = $normalizedStart !== null && $normalizedEnd !== null
            ? $this->formatTime12($this->timeToMinutes($normalizedStart))
                .' - '
                .$this->formatTime12($this->timeToMinutes($normalizedEnd))
            : null;

        return [
            'schedule_id' => $schedule->id,
            'class_id' => $schedule->class_id,
            'day' => $day,
            'subject_code' => $subjectCode,
            'subject_title' => $subjectTitle,
            'section' => $class?->section ?? 'N/A',
            'instructor' => $class?->faculty?->full_name ?? 'TBD',
            'room' => $schedule->room?->name ?? $class?->room?->name ?? 'TBD',
            'start_time' => $startTime,
            'end_time' => $endTime,
            'time_range' => ($startTime === 'TBA' && $endTime === 'TBA')
                ? 'TBA'
                : $startTime.' - '.$endTime,
            'formatted_range' => $formattedRange,
            'color' => $this->generateClassColor($schedule->class_id),
        ];
    }

    private function compareSchedules(Schedule $a, Schedule $b): int
    {
        $aDay = $this->normalizeDay($a->day_of_week);
        $bDay = $this->normalizeDay($b->day_of_week);
        $aDayIndex = $aDay !== null ? (int) array_search($aDay, self::DAYS, true) : 99;
        $bDayIndex = $bDay !== null ? (int) array_search($bDay, self::DAYS, true) : 99;

        $aStart = $this->normalizeTime($a->start_time);
        $bStart = $this->normalizeTime($b->start_time);
        $aStartMinutes = $aStart !== null ? $this->timeToMinutes($aStart) : 9999;
        $bStartMinutes = $bStart !== null ? $this->timeToMinutes($bStart) : 9999;

        $aEnd = $this->normalizeTime($a->end_time);
        $bEnd = $this->normalizeTime($b->end_time);
        $aEndMinutes = $aEnd !== null ? $this->timeToMinutes($aEnd) : 9999;
        $bEndMinutes = $bEnd !== null ? $this->timeToMinutes($bEnd) : 9999;

        return [$aDayIndex, $aStartMinutes, $aEndMinutes, $a->id]
            <=> [$bDayIndex, $bStartMinutes, $bEndMinutes, $b->id];
    }

    /**
     * @return list<string>
     */
    private function schoolYearVariants(string $schoolYear): array
    {
        $normalized = GeneralSettingsService::normalizeSchoolYear($schoolYear);
        $compact = str_replace(' ', '', $normalized);

        return array_values(array_unique([$schoolYear, $normalized, $compact]));
    }

    private function normalizeDay(int|string|null $day): ?string
    {
        if ($day === null) {
            return null;
        }

        $value = mb_trim((string) $day);
        if ($value === '') {
            return null;
        }

        if (ctype_digit($value)) {
            return match ((int) $value) {
                1 => 'Monday',
                2 => 'Tuesday',
                3 => 'Wednesday',
                4 => 'Thursday',
                5 => 'Friday',
                6 => 'Saturday',
                7 => 'Sunday',
                default => null,
            };
        }

        $normalized = mb_strtolower($value);
        foreach (self::DAYS as $canonicalDay) {
            if (mb_strtolower($canonicalDay) === $normalized) {
                return $canonicalDay;
            }
        }

        return [
            'mon' => 'Monday',
            'tue' => 'Tuesday',
            'wed' => 'Wednesday',
            'thu' => 'Thursday',
            'fri' => 'Friday',
            'sat' => 'Saturday',
            'sun' => 'Sunday',
        ][$normalized] ?? null;
    }

    private function normalizeTime(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('H:i');
        }

        if ($value === null) {
            return null;
        }

        $time = mb_trim((string) $value);
        if ($time === '') {
            return null;
        }

        if (preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $time, $matches) === 1) {
            $hour = (int) $matches[1];
            $minute = (int) $matches[2];

            if ($hour > 23 || $minute > 59) {
                return null;
            }

            return sprintf('%02d:%02d', $hour, $minute);
        }

        try {
            return \Carbon\Carbon::parse($time)->format('H:i');
        } catch (Throwable) {
            return null;
        }
    }

    private function timeToMinutes(string $time): int
    {
        [$hour, $minute] = array_map('intval', explode(':', $time));

        return ($hour * 60) + $minute;
    }

    private function minutesToTime(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    private function formatTime12(int $minutes): string
    {
        $hour = intdiv($minutes, 60);
        $minute = $minutes % 60;
        $period = $hour >= 12 ? 'PM' : 'AM';
        $displayHour = $hour % 12 === 0 ? 12 : $hour % 12;

        return sprintf('%d:%02d %s', $displayHour, $minute, $period);
    }

    private function generateClassColor(int|string|null $classId): string
    {
        $colors = [
            '#3b82f6', '#ef4444', '#10b981', '#f59e0b', '#8b5cf6',
            '#ec4899', '#14b8a6', '#f97316', '#6366f1', '#84cc16',
            '#06b6d4', '#a855f7', '#f43f5e', '#22c55e', '#eab308',
        ];

        return $colors[abs(crc32((string) $classId)) % count($colors)];
    }
}
