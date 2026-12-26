<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\StudentType;
use App\Enums\SubjectEnrolledEnum;
use App\Models\Course;
use App\Models\StrandSubject;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use Illuminate\Support\Facades\Schema;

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
                'grade_symbol' => $bestEnrollment?->grade_symbol,
                'grade_outcome' => $bestEnrollment?->grade_outcome,
                'grade_quality_points' => $bestEnrollment?->grade_quality_points !== null
                    ? (float) $bestEnrollment->grade_quality_points
                    : null,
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

        $school = $student->relationLoaded('school')
            ? $student->school
            : ($student->school_id !== null ? \App\Models\School::query()->find($student->school_id) : null);

        $standingEvaluation = app(AcademicStandingPolicyService::class)->evaluateStanding(
            school: $school,
            gradingConfig: $gradingConfig,
            cumulativeGwa: $cumulativeGwa,
            progressPercentage: $progressPercentage,
            failedSubjectsCount: $failedSubjectsCount,
            deficienciesCount: count($deficiencies),
        );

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
                'academic_standing' => $standingEvaluation['academic_standing'],
                'standing_policy_configured' => $standingEvaluation['standing_policy_configured'],
                'standing_policy_version' => $standingEvaluation['standing_policy_version'],
                'standing_is_official' => $standingEvaluation['standing_is_official'],
                'standing_indicator' => $standingEvaluation['standing_indicator'],
                'standing_explanation' => $standingEvaluation['standing_explanation'],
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

    /**
     * Build the grouped curriculum checklist, non-credited subjects, and active grading config
     * used by both the web administrator student view and the v1 desktop/mobile student detail API.
     *
     * @return array{
     *     checklist: list<array<string, mixed>>,
     *     non_credited_subjects: list<array<string, mixed>>,
     *     grading_config: array<string, mixed>,
     * }
     */
    public function buildAdminChecklistData(
        Student $student,
        ?string $currentSchoolYear = null,
        bool $stringifyIds = false,
    ): array {
        $student->loadMissing([
            'school',
            'Course',
            'shsStrand',
            'subjectEnrolled.subject',
            'subjects',
        ]);

        $currentSchoolYear ??= app(GeneralSettingsService::class)->getCurrentSchoolYearString();
        $gradingConfig = $this->gradingSystem->getConfig($student->school);
        $gradeReleases = app(GradeReleaseService::class);
        $studentReleases = $gradeReleases->releases($student);

        $isShsChecklist = $student->student_type === StudentType::SeniorHighSchool
            && $student->shs_strand_id !== null
            && Schema::hasTable('strand_subjects');

        $groupedSubjects = $isShsChecklist
            ? StrandSubject::query()
                ->where('strand_id', $student->shs_strand_id)
                ->orderBy('grade_year')
                ->orderBy('semester')
                ->orderBy('code')
                ->get()
                ->map(fn (StrandSubject $strandSubject): object => (object) [
                    'id' => (int) $strandSubject->id,
                    'academic_year' => (int) ($strandSubject->grade_year ?? 11),
                    'semester' => (int) ($strandSubject->semester ?? 1),
                    'code' => (string) $strandSubject->code,
                    'title' => (string) $strandSubject->title,
                    'units' => 1,
                ])
                ->groupBy('academic_year')
            : $student->subjects()->orderBy('academic_year')->orderBy('semester')->get()->groupBy('academic_year');

        $creditedOrInternalEnrollments = $student->subjectEnrolled
            ->filter(fn (SubjectEnrollment $enrollment): bool => $enrollment->classification !== SubjectEnrolledEnum::NON_CREDITED->value);

        $subjectEnrolled = $creditedOrInternalEnrollments
            ->groupBy(fn (SubjectEnrollment $enrollment): ?int => $enrollment->subject_id ?? $enrollment->credited_subject_id);

        $subjectEnrolledByCode = $creditedOrInternalEnrollments
            ->groupBy(fn (SubjectEnrollment $enrollment): string => mb_strtoupper(mb_trim((string) ($enrollment->subject?->code ?? $enrollment->external_subject_code ?? ''))));

        $formatId = static fn (mixed $id): int|string|null => $id === null
            ? null
            : ($stringifyIds ? (string) $id : (int) $id);

        $nonCreditedSubjects = $student->subjectEnrolled
            ->filter(fn (SubjectEnrollment $enrollment): bool => $enrollment->classification === SubjectEnrolledEnum::NON_CREDITED->value)
            ->sortByDesc('created_at')
            ->values()
            ->map(fn (SubjectEnrollment $enrollment): array => [
                'id' => $formatId($enrollment->id),
                'grade' => $stringifyIds
                    ? ($enrollment->grade !== null ? (string) (float) $enrollment->grade : null)
                    : $enrollment->grade,
                'remarks' => $enrollment->remarks,
                'school_name' => $enrollment->school_name,
                'external_subject_code' => $enrollment->external_subject_code,
                'external_subject_title' => $enrollment->external_subject_title,
                'external_subject_units' => $enrollment->external_subject_units,
                'academic_year' => is_numeric($enrollment->academic_year) ? (int) $enrollment->academic_year : null,
                'school_year' => $enrollment->school_year,
                'semester' => is_numeric($enrollment->semester) ? (int) $enrollment->semester : null,
                'linked_subject' => $enrollment->subject ? [
                    'id' => $formatId($enrollment->subject->id),
                    'code' => $enrollment->subject->code,
                    'title' => $enrollment->subject->title,
                ] : null,
            ])
            ->all();

        $checklist = [];
        foreach ($groupedSubjects as $year => $subjectsForYear) {
            $semesters = $subjectsForYear->groupBy('semester');
            $semesterData = [];

            foreach ($semesters as $semester => $subjects) {
                $subjectList = [];
                foreach ($subjects as $subject) {
                    $enrollments = $isShsChecklist
                        ? $subjectEnrolledByCode->get(mb_strtoupper(mb_trim((string) $subject->code)), collect())
                        : $subjectEnrolled->get($subject->id, collect());

                    $enrolledSubject = $this->resolveBestEnrollment($enrollments, $gradingConfig);
                    $status = $this->resolveChecklistStatus($enrolledSubject, $gradingConfig);

                    $enrollmentsHistory = $enrollments->map(function (SubjectEnrollment $e) use ($gradeReleases, $studentReleases, $student, $formatId, $stringifyIds): array {
                        $rawGrade = $stringifyIds
                            ? (is_numeric($e->grade) ? (string) (float) $e->grade : ($e->grade_symbol ?? $e->grade))
                            : $e->grade;

                        return [
                            'id' => $formatId($e->id),
                            'enrollment_id' => $formatId($e->enrollment_id),
                            'grade' => $rawGrade,
                            'grade_symbol' => $e->grade_symbol,
                            'grade_outcome' => $e->grade_outcome,
                            'grade_quality_points' => $e->grade_quality_points !== null
                                ? ($stringifyIds ? (string) (float) $e->grade_quality_points : (float) $e->grade_quality_points)
                                : null,
                            'remarks' => $e->remarks,
                            'classification' => (string) ($e->classification ?: 'internal'),
                            'school_name' => $e->school_name,
                            'external_subject_code' => $e->external_subject_code,
                            'external_subject_title' => $e->external_subject_title,
                            'external_subject_units' => $e->external_subject_units,
                            'credited_subject_id' => $formatId($e->credited_subject_id),
                            'academic_year' => is_numeric($e->academic_year) ? (int) $e->academic_year : null,
                            'school_year' => $e->school_year,
                            'semester' => is_numeric($e->semester) ? (int) $e->semester : null,
                            'created_at' => $e->created_at,
                            'visibility' => $gradeReleases->subjectVisibility($e, $studentReleases, $student),
                        ];
                    })->sortByDesc('created_at')->values()->all();

                    $resolvedGrade = null;
                    if ($enrolledSubject instanceof SubjectEnrollment) {
                        if ($stringifyIds) {
                            // Desktop displays grade_symbol when set and computes GWA from numeric grade.
                            $resolvedGrade = is_numeric($enrolledSubject->grade)
                                ? (string) (float) $enrolledSubject->grade
                                : ($enrolledSubject->grade_symbol ?? ($enrolledSubject->grade !== null ? (string) $enrolledSubject->grade : null));
                        } else {
                            $resolvedGrade = $enrolledSubject->grade_symbol ?? (is_numeric($enrolledSubject->grade) ? (float) $enrolledSubject->grade : $enrolledSubject->grade);
                        }
                    }

                    $subjectList[] = [
                        'id' => $formatId($subject->id),
                        'enrollment_id' => $enrolledSubject ? $formatId($enrolledSubject->id) : null,
                        'is_enrolled' => $enrolledSubject !== null,
                        'code' => (string) $subject->code,
                        'title' => (string) $subject->title,
                        'units' => is_numeric($subject->units) ? (float) $subject->units : 0,
                        'status' => $status,
                        'grade' => $resolvedGrade,
                        'grade_symbol' => $enrolledSubject?->grade_symbol,
                        'grade_outcome' => $enrolledSubject?->grade_outcome,
                        'grade_quality_points' => $enrolledSubject?->grade_quality_points !== null
                            ? ($stringifyIds ? (string) (float) $enrolledSubject->grade_quality_points : (float) $enrolledSubject->grade_quality_points)
                            : null,
                        'remarks' => $enrolledSubject?->remarks,
                        'classification' => $enrolledSubject ? ($enrolledSubject->classification ?: 'internal') : 'internal',
                        'school_name' => $enrolledSubject?->school_name,
                        'external_subject_code' => $enrolledSubject?->external_subject_code,
                        'external_subject_title' => $enrolledSubject?->external_subject_title,
                        'external_subject_units' => $enrolledSubject?->external_subject_units,
                        'credited_subject_id' => $enrolledSubject ? $formatId($enrolledSubject->credited_subject_id) : null,
                        'academic_year' => $enrolledSubject && is_numeric($enrolledSubject->academic_year) ? (int) $enrolledSubject->academic_year : (int) $year,
                        'school_year' => $enrolledSubject ? $enrolledSubject->school_year : $currentSchoolYear,
                        'semester' => $enrolledSubject && is_numeric($enrolledSubject->semester) ? (int) $enrolledSubject->semester : (int) $semester,
                        'visibility' => $enrolledSubject ? $gradeReleases->subjectVisibility($enrolledSubject, $studentReleases, $student) : null,
                        'history' => $enrollmentsHistory,
                    ];
                }

                $semesterData[] = [
                    'semester' => (int) $semester,
                    'subjects' => $subjectList,
                ];
            }

            $checklist[] = [
                'year' => (int) $year,
                'semesters' => $semesterData,
            ];
        }

        return [
            'checklist' => $checklist,
            'non_credited_subjects' => $nonCreditedSubjects,
            'grading_config' => $gradingConfig,
        ];
    }

    /**
     * @param  array<string, mixed>  $gradingConfig
     */
    private function resolveChecklistStatus(?SubjectEnrollment $enrolledSubject, array $gradingConfig): string
    {
        if (! $enrolledSubject instanceof SubjectEnrollment) {
            return 'Not Completed';
        }

        if ($enrolledSubject->grade === null && $enrolledSubject->grade_symbol === null) {
            return 'In Progress';
        }

        $outcome = is_string($enrolledSubject->grade_outcome) && mb_trim($enrolledSubject->grade_outcome) !== ''
            ? mb_strtolower(mb_trim($enrolledSubject->grade_outcome))
            : null;
        $zeroIsDropped = (bool) ($gradingConfig['zero_is_dropped'] ?? false);
        $isDropped = in_array($outcome, ['withdrawn', 'dropped'], true)
            || ($zeroIsDropped && is_numeric($enrolledSubject->grade) && (float) $enrolledSubject->grade === 0.0);

        if ($isDropped) {
            return 'Dropped';
        }

        if ($outcome === 'incomplete') {
            return 'Incomplete';
        }

        if (in_array($outcome, ['pass', 'passed'], true)) {
            return 'Completed';
        }

        if (in_array($outcome, ['fail', 'failed'], true)) {
            return 'Failed';
        }

        $rawValue = $enrolledSubject->grade_symbol ?? $enrolledSubject->grade;
        $eval = $this->gradeEvaluator->evaluate($rawValue, $gradingConfig, [
            'classification' => $enrolledSubject->classification ?: 'internal',
        ]);

        return match ($eval['outcome'] ?? null) {
            'pass' => 'Completed',
            'withdrawn', 'dropped' => 'Dropped',
            'incomplete' => 'Incomplete',
            default => 'Failed',
        };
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
