<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Faculty;

use App\Enums\AttendanceStatus;
use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\ClassAttendanceRecord;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Services\AcademicStandingPolicyService;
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

#[Description('Detect at-risk students across the authenticated faculty member\'s own assigned classes using the school\'s configured attendance and academic early-warning policy.')]
#[IsReadOnly]
final class GetFacultyAtRiskStudentsTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private ?GeneralSettingsService $settings = null,
        private ?GradingSystemService $gradingSystem = null,
        private ?GradeEvaluationService $gradeEvaluation = null,
        private ?AcademicStandingPolicyService $standingPolicy = null,
    ) {
        $this->settings ??= app(GeneralSettingsService::class);
        $this->gradingSystem ??= app(GradingSystemService::class);
        $this->gradeEvaluation ??= app(GradeEvaluationService::class);
        $this->standingPolicy ??= app(AcademicStandingPolicyService::class);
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
        $policy = $this->gradingSystem->getConfig($school);
        $riskPolicy = $this->standingPolicy->resolveAtRiskPolicy($school);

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
                'policy' => $riskPolicy,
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
        $attendanceEnabled = (bool) $riskPolicy['attendance_enabled'];
        $absenceMediumThreshold = $riskPolicy['absence_medium_threshold'];
        $absenceHighThreshold = $riskPolicy['absence_high_threshold'];
        $lateMediumThreshold = $riskPolicy['late_medium_threshold'];
        $failingComponentsHighThreshold = max(1, (int) $riskPolicy['failing_components_high_threshold']);
        $policyComponentLabels = collect($policy['components'] ?? [])
            ->mapWithKeys(static fn (array $c): array => [(string) ($c['key'] ?? '') => (string) ($c['label'] ?? ucfirst((string) ($c['key'] ?? '')))])
            ->all();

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
            $hasHighAttRisk = false;

            if ($attendanceEnabled) {
                if ($absenceMediumThreshold !== null && $absences >= $absenceMediumThreshold) {
                    $hasAttRisk = true;
                    $categories[] = 'attendance';
                    $signals[] = "{$absences} absences recorded";
                }
                if ($absenceHighThreshold !== null && $absences >= $absenceHighThreshold) {
                    $hasAttRisk = true;
                    $hasHighAttRisk = true;
                    if (! in_array('attendance', $categories, true)) {
                        $categories[] = 'attendance';
                    }
                    if (! in_array("{$absences} absences recorded", $signals, true)) {
                        $signals[] = "{$absences} absences recorded";
                    }
                }
                if ($lateMediumThreshold !== null && $lates >= $lateMediumThreshold) {
                    $hasAttRisk = true;
                    if (! in_array('attendance', $categories, true)) {
                        $categories[] = 'attendance';
                    }
                    $signals[] = "{$lates} late arrivals";
                }
            }

            $failingSignals = [];
            $checkedValues = [];

            // Evaluate dynamic grading_components first (covers SHS quarters q1..q4 and custom policy components)
            $components = is_array($ce->grading_components) ? $ce->grading_components : [];
            foreach ($components as $compKey => $compVal) {
                if ($compVal === null || ! is_numeric($compVal)) {
                    continue;
                }
                $normalizedKey = mb_strtolower((string) $compKey);
                $label = $policyComponentLabels[(string) $compKey] ?? match ($normalizedKey) {
                    'q1', 'quarter_1', 'first_quarter' => '1st Quarter',
                    'q2', 'quarter_2', 'second_quarter' => '2nd Quarter',
                    'q3', 'quarter_3', 'third_quarter' => '3rd Quarter',
                    'q4', 'quarter_4', 'fourth_quarter' => '4th Quarter',
                    'prelim' => 'Prelim',
                    'midterm' => 'Midterm',
                    'final', 'finals' => 'Finals',
                    default => ucfirst(str_replace('_', ' ', (string) $compKey)),
                };
                $checkedValues[$normalizedKey] = true;
                $eval = $this->gradeEvaluation->evaluate((float) $compVal, $policy);
                if (($eval['outcome'] ?? null) === 'fail') {
                    $failingSignals[] = "Failing {$label} ({$compVal})";
                }
            }

            // Evaluate legacy/standard grade columns if not already covered via grading_components
            $columnMap = [
                'prelim_grade' => ['key' => 'prelim', 'label' => 'Prelim'],
                'midterm_grade' => ['key' => 'midterm', 'label' => 'Midterm'],
                'finals_grade' => ['key' => 'final', 'label' => 'Finals'],
                'total_average' => ['key' => 'average', 'label' => 'Average'],
            ];
            foreach ($columnMap as $col => $meta) {
                if (isset($checkedValues[$meta['key']]) || ($meta['key'] === 'final' && isset($checkedValues['finals']))) {
                    continue;
                }
                $val = $ce->{$col};
                if ($val !== null && is_numeric($val)) {
                    $eval = $this->gradeEvaluation->evaluate((float) $val, $policy);
                    if (($eval['outcome'] ?? null) === 'fail') {
                        $failingSignals[] = "Failing {$meta['label']} ({$val})";
                    }
                }
            }

            // Also honor symbolic or explicit failing grade_outcome when no numeric component triggered
            if ($failingSignals === [] && is_string($ce->grade_outcome) && mb_strtolower(mb_trim($ce->grade_outcome)) === 'fail') {
                $sym = filled($ce->grade_symbol) ? " ({$ce->grade_symbol})" : '';
                $failingSignals[] = "Failing grade standing{$sym}";
            }

            $hasAcademicRisk = $failingSignals !== [];
            if ($hasAcademicRisk) {
                $categories[] = 'academic';
                array_push($signals, ...$failingSignals);
            }

            if (! $hasAttRisk && ! $hasAcademicRisk) {
                continue;
            }

            $isHigh = ($hasAttRisk && $hasAcademicRisk)
                || $hasHighAttRisk
                || count($failingSignals) >= $failingComponentsHighThreshold;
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
            'policy' => $riskPolicy,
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
