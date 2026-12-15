<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Faculty;

use App\Enums\AttendanceStatus;
use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\ClassAttendanceRecord;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Services\GeneralSettingsService;
use App\Services\GradeEvaluationService;
use App\Services\GradingSystemService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Detect at-risk students across the authenticated faculty member\'s own assigned classes using official attendance and academic thresholds (absences >= 3, lates >= 4, or failing term grades).')]
#[IsReadOnly]
final class GetFacultyAtRiskStudentsTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private ?GeneralSettingsService $settings = null,
        private ?GradingSystemService $gradingSystem = null,
        private ?GradeEvaluationService $gradeEvaluation = null,
    ) {
        $this->settings ??= app(GeneralSettingsService::class);
        $this->gradingSystem ??= app(GradingSystemService::class);
        $this->gradeEvaluation ??= app(GradeEvaluationService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForFaculty();
    }

    public function handle(Request $request): ResponseFactory
    {
        ['faculty' => $faculty] = $this->requireFaculty($request);
        $school = $this->school();

        $validated = $request->validate([
            'class_id' => ['nullable', 'integer', 'min:1'],
            'risk_level' => ['nullable', 'string', 'in:high,medium,all'],
        ]);

        $schoolYear = $this->settings->getCurrentSchoolYearString();
        $semester = $this->settings->getCurrentSemester();
        $policy = $this->gradingSystem->getConfig();

        $classesQuery = Classes::query()
            ->withoutSchoolScope()
            ->where('school_id', $school->id)
            ->where('faculty_id', (string) $faculty->id);

        if (isset($validated['class_id'])) {
            $class = (clone $classesQuery)->findOrFail((int) $validated['class_id']);
            $classes = collect([$class]);
        } else {
            $classes = $classesQuery->forAcademicPeriod($schoolYear, $semester)->get();
        }

        $classIds = $classes->pluck('id')->all();
        if ($classIds === []) {
            return Response::structured([
                'academic_period' => ['school_year' => $schoolYear, 'semester' => $semester],
                'alerts_count' => 0,
                'alerts' => [],
            ]);
        }

        $classesById = $classes->keyBy('id');
        $enrollments = ClassEnrollment::query()
            ->withoutSchoolScope()
            ->whereIn('class_id', $classIds)
            ->where('status', true)
            ->with(['student' => fn ($q) => $q->withoutSchoolScope()->select('id', 'student_id', 'first_name', 'middle_name', 'last_name', 'suffix', 'email')])
            ->get();

        $attendanceRows = ClassAttendanceRecord::query()
            ->whereIn('class_id', $classIds)
            ->whereIn('status', [AttendanceStatus::Absent->value, AttendanceStatus::Late->value])
            ->selectRaw('class_id, student_id, class_enrollment_id, status, COUNT(*) as total')
            ->groupBy('class_id', 'student_id', 'class_enrollment_id', 'status')
            ->get();

        $attByEnrollment = [];
        $attByPair = [];
        foreach ($attendanceRows as $row) {
            $statusKey = $row->status instanceof AttendanceStatus ? $row->status->value : (string) $row->status;
            $count = (int) $row->total;
            if ($row->class_enrollment_id !== null) {
                $attByEnrollment[(int) $row->class_enrollment_id][$statusKey] = ($attByEnrollment[(int) $row->class_enrollment_id][$statusKey] ?? 0) + $count;
            }
            if ($row->student_id !== null) {
                $pair = "{$row->class_id}:{$row->student_id}";
                $attByPair[$pair][$statusKey] = ($attByPair[$pair][$statusKey] ?? 0) + $count;
            }
        }

        $riskFilter = (string) ($validated['risk_level'] ?? 'all');
        $alerts = [];

        foreach ($enrollments as $ce) {
            /** @var Classes|null $class */
            $class = $classesById->get($ce->class_id);
            if (! $class instanceof Classes) {
                continue;
            }

            $counts = $attByEnrollment[(int) $ce->id] ?? $attByPair["{$ce->class_id}:{$ce->student_id}"] ?? [];
            $absences = (int) ($counts[AttendanceStatus::Absent->value] ?? 0);
            $lates = (int) ($counts[AttendanceStatus::Late->value] ?? 0);

            $signals = [];
            $categories = [];
            $hasAttRisk = false;

            if ($absences >= 3) {
                $hasAttRisk = true;
                $categories[] = 'attendance';
                $signals[] = "{$absences} absences recorded";
            }
            if ($lates >= 4) {
                $hasAttRisk = true;
                if (! in_array('attendance', $categories, true)) {
                    $categories[] = 'attendance';
                }
                $signals[] = "{$lates} late arrivals";
            }

            $failingSignals = [];
            foreach (['prelim_grade' => 'Prelim', 'midterm_grade' => 'Midterm', 'finals_grade' => 'Finals', 'total_average' => 'Average'] as $col => $label) {
                $val = $ce->{$col};
                if ($val !== null && is_numeric($val)) {
                    $eval = $this->gradeEvaluation->evaluate((float) $val, $policy);
                    if (($eval['outcome'] ?? null) === 'failed') {
                        $failingSignals[] = "Failing {$label} ({$val})";
                    }
                }
            }

            $hasAcademicRisk = $failingSignals !== [];
            if ($hasAcademicRisk) {
                $categories[] = 'academic';
                array_push($signals, ...$failingSignals);
            }

            if (! $hasAttRisk && ! $hasAcademicRisk) {
                continue;
            }

            $isHigh = ($hasAttRisk && $hasAcademicRisk) || $absences >= 5 || count($failingSignals) >= 2;
            $level = $isHigh ? 'high' : 'medium';

            if ($riskFilter !== 'all' && $level !== $riskFilter) {
                continue;
            }

            $alerts[] = [
                'class_enrollment_id' => $ce->id,
                'class_id' => $class->id,
                'subject_code' => $class->subject_code,
                'section' => $class->section,
                'student_id' => $ce->student_id,
                'student_number' => $ce->student?->student_id !== null ? (string) $ce->student->student_id : null,
                'student_name' => $ce->student?->full_name ?? "Student #{$ce->student_id}",
                'student_email' => $ce->student?->email,
                'risk_level' => $level,
                'categories' => $categories,
                'absences' => $absences,
                'lates' => $lates,
                'signals' => $signals,
            ];
        }

        usort($alerts, static fn (array $a, array $b): int => ($a['risk_level'] === 'high' ? 0 : 1) <=> ($b['risk_level'] === 'high' ? 0 : 1) ?: $b['absences'] <=> $a['absences']);

        return Response::structured([
            'academic_period' => ['school_year' => $schoolYear, 'semester' => $semester],
            'alerts_count' => count($alerts),
            'high_risk_count' => count(array_filter($alerts, static fn (array $a): bool => $a['risk_level'] === 'high')),
            'medium_risk_count' => count(array_filter($alerts, static fn (array $a): bool => $a['risk_level'] === 'medium')),
            'alerts' => $alerts,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'class_id' => $schema->integer()->min(1)->description('Optional assigned class ID to narrow the alert scan.'),
            'risk_level' => $schema->string()->enum(['high', 'medium', 'all'])->description('Filter risk severity. Defaults to all.'),
        ];
    }
}
