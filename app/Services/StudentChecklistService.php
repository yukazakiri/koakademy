<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SubjectEnrolledEnum;
use App\Models\Course;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubjectEnrollment;

final class StudentChecklistService
{
    public function __construct(
        private ?GradingSystemService $gradingSystem = null,
        private ?GradeEvaluationService $gradeEvaluator = null,
    ) {
        $this->gradingSystem ??= app(GradingSystemService::class);
        $this->gradeEvaluator ??= app(GradeEvaluationService::class);
    }

    /**
     * Analyze a student's complete academic checklist and evaluate grades against curriculum requirements.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function analyze(Student $student, array $options = [], bool $studentView = false): array
    {
        $school = $student->school ?? app(TenantContext::class)->getCurrentSchool();
        $gradingConfig = $this->gradingSystem->getConfig($school);

        $course = $student->Course;
        if (! $course instanceof Course) {
            return [
                'error' => true,
                'message' => 'Student has no degree program/course assigned.',
                'student' => [
                    'id' => $student->id,
                    'student_number' => (string) $student->student_id,
                    'name' => $student->full_name,
                ],
            ];
        }

        $filterYear = isset($options['year_level']) ? (int) $options['year_level'] : null;
        $filterSemester = isset($options['semester']) ? (int) $options['semester'] : null;
        $statusFilter = isset($options['status']) ? mb_strtolower((string) $options['status']) : null;

        // 1. Retrieve all curriculum subjects for the student's degree program
        $subjectsQuery = Subject::query()
            ->where('course_id', $course->id)
            ->orderBy('academic_year')
            ->orderBy('semester')
            ->orderBy('code');

        if ($filterYear !== null) {
            $subjectsQuery->where('academic_year', $filterYear);
        }
        if ($filterSemester !== null) {
            $subjectsQuery->where('semester', $filterSemester);
        }

        $allCurriculumSubjects = $subjectsQuery->get();

        // 2. Retrieve student's subject enrollments
        $subjectEnrollments = SubjectEnrollment::query()
            ->where('student_id', $student->id)
            ->with(['subject', 'class'])
            ->get();

        if ($studentView) {
            $gradeReleases = app(GradeReleaseService::class);
            $releases = $gradeReleases->releases($student);
            $subjectEnrollments = $subjectEnrollments->map(
                fn (SubjectEnrollment $enrollment): SubjectEnrollment => $gradeReleases->studentVisibleSubject($enrollment, $releases, $student),
            );
        }

        $enrolledBySubjectId = $subjectEnrollments
            ->filter(fn (SubjectEnrollment $se): bool => $se->classification !== SubjectEnrolledEnum::NON_CREDITED->value)
            ->groupBy('subject_id');

        $nonCredited = $subjectEnrollments
            ->filter(fn (SubjectEnrollment $se): bool => $se->classification === SubjectEnrolledEnum::NON_CREDITED->value);

        // 3. Process checklist subjects
        $totalCurriculumUnits = 0;
        $completedUnits = 0;
        $inProgressUnits = 0;
        $failedUnits = 0;
        $remainingUnits = 0;

        $totalCurriculumSubjects = 0;
        $completedSubjectsCount = 0;
        $inProgressSubjectsCount = 0;
        $failedSubjectsCount = 0;
        $deficientSubjectsCount = 0;

        $gwaEntries = [];

        $checklistItems = [];
        $deficiencies = [];
        $failedRetakesNeeded = [];
        $prerequisiteBlockers = [];

        // Build quick lookup for passed subjects (by code and by subject ID)
        $subjectCodeById = $allCurriculumSubjects
            ->mapWithKeys(fn (Subject $s): array => [(int) $s->id => mb_strtoupper(mb_trim((string) $s->code))])
            ->all();
        $passedSubjectCodes = [];
        $passedSubjectIds = [];
        foreach ($subjectEnrollments as $se) {
            if ($this->isSubjectPassed($se, $gradingConfig)) {
                if ($se->subject_id) {
                    $passedSubjectIds[(int) $se->subject_id] = true;
                }
                if ($se->credited_subject_id) {
                    $passedSubjectIds[(int) $se->credited_subject_id] = true;
                }
                $code = $se->subject?->code ?? $se->external_subject_code;
                if ($code) {
                    $passedSubjectCodes[mb_strtoupper(mb_trim($code))] = true;
                }
            }
        }

        foreach ($allCurriculumSubjects as $subject) {
            $totalCurriculumSubjects++;
            $units = (int) $subject->units;
            $totalCurriculumUnits += $units;

            $enrollments = $enrolledBySubjectId->get($subject->id, collect());
            $bestEnrollment = $this->resolveBestEnrollment($enrollments, $gradingConfig);

            $status = 'Not Completed';
            $gradeDisplay = null;
            $isCompleted = false;
            $isInProgress = false;
            $isFailed = false;

            if ($bestEnrollment instanceof SubjectEnrollment) {
                if ($bestEnrollment->grade !== null || $bestEnrollment->grade_symbol !== null) {
                    $outcome = $bestEnrollment->grade_outcome;
                    $zeroIsDropped = (bool) ($gradingConfig['zero_is_dropped'] ?? false);
                    $isDropped = in_array($outcome, ['withdrawn', 'dropped'], true)
                        || ($zeroIsDropped && (float) $bestEnrollment->grade === 0.0);

                    if ($isDropped) {
                        $status = 'Dropped';
                    } elseif ($outcome === 'pass' || $this->gradingSystem->isPassingGrade($bestEnrollment->grade, $gradingConfig)) {
                        $status = 'Completed';
                        $isCompleted = true;
                    } else {
                        $status = 'Failed';
                        $isFailed = true;
                    }

                    $gradeDisplay = $bestEnrollment->grade_symbol ?? (is_numeric($bestEnrollment->grade) ? (string) $bestEnrollment->grade : null);
                } else {
                    $status = 'In Progress';
                    $isInProgress = true;
                }
            }

            if (($gradingConfig['retake_strategy'] ?? 'latest') === 'all' && $enrollments->count() > 1) {
                foreach ($enrollments as $attempt) {
                    $gwaEntries[] = [
                        'subject_id' => (int) $subject->id,
                        'code' => (string) $subject->code,
                        'title' => (string) $subject->title,
                        'units' => $units,
                        'grade' => $attempt->grade,
                        'grade_symbol' => $attempt->grade_symbol,
                        'grade_outcome' => $attempt->grade_outcome,
                        'grade_quality_points' => $attempt->grade_quality_points,
                        'classification' => (string) ($attempt->classification ?: 'internal'),
                        'is_enrolled' => true,
                    ];
                }
            } else {
                $gwaEntries[] = [
                    'subject_id' => (int) $subject->id,
                    'code' => (string) $subject->code,
                    'title' => (string) $subject->title,
                    'units' => $units,
                    'grade' => $bestEnrollment?->grade,
                    'grade_symbol' => $bestEnrollment?->grade_symbol,
                    'grade_outcome' => $bestEnrollment?->grade_outcome,
                    'grade_quality_points' => $bestEnrollment?->grade_quality_points,
                    'classification' => (string) ($bestEnrollment?->classification ?: 'internal'),
                    'is_enrolled' => $bestEnrollment instanceof SubjectEnrollment,
                ];
            }

            if ($isCompleted) {
                $completedUnits += $units;
                $completedSubjectsCount++;
            } elseif ($isInProgress) {
                $inProgressUnits += $units;
                $inProgressSubjectsCount++;
            } elseif ($isFailed) {
                $failedUnits += $units;
                $failedSubjectsCount++;
                $remainingUnits += $units;
                $failedRetakesNeeded[] = [
                    'code' => $subject->code,
                    'title' => $subject->title,
                    'units' => $units,
                    'last_grade' => $gradeDisplay,
                    'term' => $bestEnrollment?->school_year.' Sem '.$bestEnrollment?->semester,
                ];
            } else {
                $deficientSubjectsCount++;
                $remainingUnits += $units;
                $deficiencies[] = [
                    'code' => $subject->code,
                    'title' => $subject->title,
                    'units' => $units,
                    'year_level' => $subject->academic_year,
                    'semester' => $subject->semester,
                    'prerequisites' => $subject->pre_riquisite,
                ];
            }

            // Check if student is blocked by unmet prerequisite
            $rawPrereqs = is_array($subject->pre_riquisite)
                ? $subject->pre_riquisite
                : (filled($subject->pre_riquisite) ? [(string) $subject->pre_riquisite] : []);
            $prereqSatisfied = true;
            $missingPrereqs = [];

            foreach ($rawPrereqs as $prereqItem) {
                if (is_int($prereqItem) || (is_string($prereqItem) && ctype_digit($prereqItem))) {
                    $prereqId = (int) $prereqItem;
                    $prereqCode = $subjectCodeById[$prereqId] ?? null;
                    $isPassed = isset($passedSubjectIds[$prereqId])
                        || ($prereqCode !== null && isset($passedSubjectCodes[$prereqCode]));
                    if (! $isPassed) {
                        $prereqSatisfied = false;
                        $missingPrereqs[] = $prereqCode ?? "#{$prereqId}";
                    }

                    continue;
                }

                $prereqClean = mb_strtoupper(mb_trim((string) $prereqItem));
                if ($prereqClean !== '' && $prereqClean !== 'NONE' && $prereqClean !== 'N/A' && ! isset($passedSubjectCodes[$prereqClean])) {
                    $prereqSatisfied = false;
                    $missingPrereqs[] = $prereqClean;
                }
            }

            $missingPrereq = $missingPrereqs !== [] ? implode(', ', $missingPrereqs) : null;
            if (! $prereqSatisfied && ! $isCompleted && ! $isInProgress) {
                $prerequisiteBlockers[] = [
                    'subject_code' => $subject->code,
                    'subject_title' => $subject->title,
                    'unmet_prerequisite' => $missingPrereq,
                    'scheduled_year' => $subject->academic_year,
                    'scheduled_semester' => $subject->semester,
                ];
            }

            // Filter check
            // Filter check: treat 'all' or empty string as unfiltered
            if ($statusFilter !== null && $statusFilter !== '' && $statusFilter !== 'all') {
                $normalizedStatus = mb_strtolower(str_replace(' ', '_', $status));
                if ($statusFilter === 'deficient' && ! in_array($status, ['Not Completed', 'Failed', 'Dropped'], true)) {
                    continue;
                }
                if ($statusFilter !== 'deficient' && $statusFilter !== $normalizedStatus) {
                    continue;
                }
            }

            $checklistItems[] = [
                'id' => $subject->id,
                'code' => $subject->code,
                'title' => $subject->title,
                'units' => $units,
                'year_level' => $subject->academic_year,
                'semester' => $subject->semester,
                'prerequisite' => $subject->pre_riquisite,
                'prerequisite_satisfied' => $prereqSatisfied,
                'missing_prerequisite' => $missingPrereq,
                'status' => $status,
                'grade' => $gradeDisplay,
                'grade_outcome' => $bestEnrollment?->grade_outcome,
                'is_completed' => $isCompleted,
                'is_enrolled' => $isInProgress,
                'term_taken' => $bestEnrollment ? ($bestEnrollment->school_year.' Sem '.$bestEnrollment->semester) : null,
                'attempts_count' => $enrollments->count(),
            ];
        }

        $gwaResult = $this->gradingSystem->computeGwa($gwaEntries, $gradingConfig, $this->gradeEvaluator);
        $cumulativeGwa = $gwaResult['gwa'];

        $progressPercentage = $totalCurriculumUnits > 0
            ? round(($completedUnits / $totalCurriculumUnits) * 100, 1)
            : 0.0;

        // Determine Academic Standing
        $standing = 'Good Standing';
        if ($failedSubjectsCount >= 3) {
            $standing = 'Academic Probation';
        } elseif ($failedSubjectsCount >= 1) {
            $standing = 'Academic Warning';
        } elseif ($progressPercentage >= 85.0 && count($deficiencies) <= 4) {
            $standing = 'Graduating Candidate';
        } elseif ($cumulativeGwa !== null) {
            $isPoint = ($gradingConfig['direction'] ?? 'higher_is_better') === 'lower_is_better';
            if ($isPoint && $cumulativeGwa <= 1.45 && $failedSubjectsCount === 0) {
                $standing = "Dean's Honor List Candidate";
            } elseif (! $isPoint && $cumulativeGwa >= 90.0 && $failedSubjectsCount === 0) {
                $standing = "Dean's Honor List Candidate";
            }
        }

        return [
            'student' => [
                'id' => $student->id,
                'student_number' => (string) $student->student_id,
                'name' => $student->full_name,
                'year_level' => $student->academic_year,
                'status' => $student->status,
                'program' => [
                    'id' => $course->id,
                    'code' => $course->code,
                    'title' => $course->title,
                    'total_catalog_units' => $course->units,
                ],
            ],
            'academic_summary' => [
                'progress_percentage' => $progressPercentage,
                'cumulative_gwa' => $cumulativeGwa,
                'academic_standing' => $standing,
                'total_curriculum_units' => $totalCurriculumUnits,
                'completed_units' => $completedUnits,
                'in_progress_units' => $inProgressUnits,
                'remaining_units' => $remainingUnits,
                'failed_units' => $failedUnits,
                'total_curriculum_subjects' => $totalCurriculumSubjects,
                'completed_subjects_count' => $completedSubjectsCount,
                'in_progress_subjects_count' => $inProgressSubjectsCount,
                'deficient_subjects_count' => $deficientSubjectsCount,
                'failed_subjects_count' => $failedSubjectsCount,
                'non_credited_transferee_count' => $nonCredited->count(),
            ],
            'deficiencies' => $deficiencies,
            'failed_retakes_needed' => $failedRetakesNeeded,
            'prerequisite_blockers' => $prerequisiteBlockers,
            'checklist_items_count' => count($checklistItems),
            'checklist' => $checklistItems,
        ];
    }

    private function resolveBestEnrollment(\Illuminate\Support\Collection $enrollments, array $gradingConfig): ?SubjectEnrollment
    {
        if ($enrollments->isEmpty()) {
            return null;
        }

        $strategy = $gradingConfig['retake_strategy'] ?? 'latest';
        $graded = $enrollments->filter(fn ($e): bool => $e->grade !== null || $e->grade_symbol !== null);

        if ($strategy === 'highest' && $graded->isNotEmpty()) {
            $isLowerBetter = ($gradingConfig['direction'] ?? 'higher_is_better') === 'lower_is_better';

            return $isLowerBetter
                ? $graded->sortBy(fn ($e): float => is_numeric($e->grade) ? (float) $e->grade : INF)->first()
                : $graded->sortByDesc(fn ($e): float => is_numeric($e->grade) ? (float) $e->grade : -INF)->first();
        }

        if ($strategy === 'first') {
            return $graded->first() ?? $enrollments->first();
        }

        // Default 'latest'
        return $enrollments->sortByDesc('id')->firstWhere(fn ($e): bool => $e->grade !== null || $e->grade_symbol !== null)
            ?? $enrollments->sortByDesc('id')->first();
    }

    private function isSubjectPassed(SubjectEnrollment $se, array $gradingConfig): bool
    {
        if ($se->grade_outcome === 'pass' || $se->grade_outcome === 'passed') {
            return true;
        }

        if ($se->grade !== null && $this->gradingSystem->isPassingGrade($se->grade, $gradingConfig)) {
            return true;
        }

        return false;
    }
}
