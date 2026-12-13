<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\SubjectEnrolledEnum;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\GradeReleaseService;
use App\Services\GradingSystemService;
use App\Services\SchoolBrandingService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class StudentClassesController extends Controller
{
    public function __construct(
        private readonly SchoolBrandingService $schoolBranding,
        private readonly GradingSystemService $gradingSystem,
    ) {}

    public function __invoke(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        // Prefer direct user_id binding, falling back ONLY to unclaimed student records matching email
        $student = Student::query()
            ->with(['Course', 'shsStrand'])
            ->where(function ($query) use ($user): void {
                $query->where('user_id', $user->id)
                    ->orWhere(function ($unclaimed) use ($user): void {
                        $unclaimed->whereNull('user_id')
                            ->whereRaw('LOWER(email) = ?', [mb_strtolower(mb_trim((string) $user->email))]);
                    });
            })
            ->orderByRaw('CASE WHEN user_id = ? THEN 0 ELSE 1 END', [$user->id])
            ->first();

        $userData = [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'avatar' => $user->getFilamentAvatarUrl(),
            'role' => $user->role?->value ?? 'student',
        ];
        $school = $this->schoolBranding->resolve();

        if (! $student) {
            return Inertia::render('student/classes/index', [
                'user' => $userData,
                'student_name' => $user->name,
                'student_number' => 'N/A',
                'student_type' => 'college',
                'course_name' => 'N/A',
                'school' => $school,
                'progress' => ['earned' => 0, 'total' => 0, 'percentage' => 0],
                'curriculum' => [],
                'faculty_data' => ['classes' => [], 'stats' => []],
                'rooms' => [],
            ]);
        }

        // --- 1. Fetch Curriculum (Subjects for the student's course or SHS strand) ---
        $isShs = $student->student_type === \App\Enums\StudentType::SeniorHighSchool && $student->shs_strand_id !== null;
        $curriculumSubjects = $isShs
            ? \App\Models\StrandSubject::query()
                ->where('strand_id', $student->shs_strand_id)
                ->orderBy('grade_year')
                ->orderBy('semester')
                ->get()
                ->map(fn (\App\Models\StrandSubject $strandSubject): object => (object) [
                    'id' => $strandSubject->id,
                    'academic_year' => (int) ($strandSubject->grade_year ?? 11),
                    'semester' => (int) ($strandSubject->semester ?? 1),
                    'code' => $strandSubject->code,
                    'title' => $strandSubject->title,
                    'units' => 1,
                ])
            : Subject::where('course_id', $student->course_id)
                ->orderBy('academic_year')
                ->orderBy('semester')
                ->get();

        // --- 2. Fetch Student's History (All Subject Enrollments) ---
        $enrollments = SubjectEnrollment::where('student_id', $student->id)
            ->where(function ($query): void {
                $query->whereNull('classification')
                    ->orWhere('classification', '!=', SubjectEnrolledEnum::NON_CREDITED->value);
            })
            ->with(['subject', 'class.faculty', 'class.schedules.room', 'class.room'])
            ->orderByDesc('id')
            ->get();

        // Create a lookup for enrollments by subject_id to map to curriculum
        // We handle multiple enrollments (retakes) by taking the "best" or "latest" one
        // For status checking, we prioritize: Passed > Enrolled > Failed
        $enrollmentMap = [];
        $enrollmentHistoryMap = [];
        $gradeReleases = app(GradeReleaseService::class);
        $publishedGrades = $gradeReleases->releases($student);
        $gradingConfig = $this->gradingSystem->getConfig($student->school);
        $zeroIsDropped = (bool) ($gradingConfig['zero_is_dropped'] ?? false);
        $hasGradeReleaseHold = $gradeReleases->hasGradeReleaseHold($student);
        $clearanceBlockedPeriods = [];

        foreach ($enrollments as $enrollment) {
            $subjectId = $enrollment->subject_id ?? $enrollment->credited_subject_id;

            // Fix for N/A issues: If subject relation is missing, try to recover info from enrollment fields or class
            $subjectCode = $enrollment->subject?->code
                ?? $enrollment->class?->subject_code
                ?? $enrollment->external_subject_code
                ?? 'Unknown Code';

            $subjectTitle = $enrollment->subject?->title
                ?? $enrollment->class?->subject_title
                ?? $enrollment->external_subject_title
                ?? 'Unknown Subject';

            $subjectUnits = $enrollment->subject?->units
                ?? $enrollment->external_subject_units
                ?? 0;

            // Determine status strictly from published snapshot (or direct admin grade when manual publish is disabled)
            $published = $gradeReleases->publishedSubject($enrollment, $publishedGrades, $student);
            $periodKey = $gradeReleases->key($enrollment->school_year, $enrollment->semester);
            $periodRelease = $publishedGrades->get($periodKey);
            $hasSubjectReadyForView = $gradeReleases->requiresPublish()
                ? $periodRelease !== null
                : ($enrollment->grade !== null || $enrollment->grade_symbol !== null || (bool) $enrollment->is_credited);
            $periodBlockedByHold = $hasSubjectReadyForView && $hasGradeReleaseHold;
            $periodBlocked = $hasSubjectReadyForView
                && ! $hasGradeReleaseHold
                && ! $gradeReleases->canViewPeriod($student, $enrollment->school_year, $enrollment->semester);

            if ($periodBlocked && filled($enrollment->school_year) && $enrollment->semester !== null) {
                $clearanceBlockedPeriods[$periodKey] = [
                    'school_year' => $gradeReleases->normalizeYear((string) $enrollment->school_year),
                    'semester' => (int) $enrollment->semester,
                ];
            }

            $numericGrade = $published['grade'] ?? null;
            $grade = $published['grade_symbol'] ?? $numericGrade;
            $outcome = $published['grade_outcome'] ?? null;
            $isCredited = (bool) ($published['is_credited'] ?? false);
            $status = 'ongoing'; // Default if enrolled

            if ($isCredited || in_array($outcome, ['pass', 'passed'], true)) {
                $status = 'completed';
            } elseif (in_array($outcome, ['withdrawn', 'dropped'], true) || ($zeroIsDropped && is_numeric($numericGrade) && (float) $numericGrade === 0.0)) {
                $status = 'dropped';
            } elseif (in_array($outcome, ['fail', 'failed'], true)) {
                $status = 'failed';
            } elseif ($outcome === 'incomplete') {
                $status = 'ongoing';
            } elseif (is_numeric($numericGrade)) {
                if ($this->gradingSystem->isPassingGrade($numericGrade, $gradingConfig)) {
                    $status = 'completed';
                } else {
                    $status = 'failed';
                }
            }

            $releaseStatus = $published !== null
                ? 'released'
                : ($periodBlockedByHold ? 'blocked_by_hold' : ($periodBlocked ? 'awaiting_clearance' : 'not_released'));

            $data = [
                'enrollment_id' => $enrollment->id,
                'class_id' => $enrollment->class?->id,
                'grade' => $grade,
                'grade_outcome' => $outcome,
                'classification' => $enrollment->classification ?? 'internal',
                'is_credited' => $isCredited,
                'status' => $status,
                'release_status' => $releaseStatus,
                'remarks' => $published['remarks'] ?? null,
                'school_year' => $enrollment->school_year,
                'semester' => $enrollment->semester,
                'code' => $subjectCode,
                'title' => $subjectTitle,
                'units' => $subjectUnits,
            ];

            $mapKey = $isShs ? mb_strtolower(mb_trim((string) $subjectCode)) : $subjectId;

            if ($mapKey !== null && $mapKey !== '') {
                $enrollmentHistoryMap[$mapKey][] = [
                    'enrollment_id' => $enrollment->id,
                    'grade' => $grade,
                    'grade_outcome' => $outcome,
                    'status' => $status,
                    'school_year' => $enrollment->school_year,
                    'semester' => $enrollment->semester,
                    'remarks' => $published['remarks'] ?? null,
                ];

                // Prioritize completed; otherwise keep latest graded or latest attempt (ordered by id desc)
                $existing = $enrollmentMap[$mapKey] ?? null;
                if ($existing === null) {
                    $enrollmentMap[$mapKey] = $data;
                } elseif ($status === 'completed' && $existing['status'] !== 'completed') {
                    $enrollmentMap[$mapKey] = $data;
                } elseif ($existing['grade'] === null && $data['grade'] !== null && $existing['status'] !== 'completed') {
                    $enrollmentMap[$mapKey] = $data;
                }
            }
        }

        // --- 3. Build Curriculum Checklist ---
        $curriculum = [];
        $totalUnits = 0;
        $earnedUnits = 0;

        foreach ($curriculumSubjects as $subject) {
            $year = $subject->academic_year;
            $sem = $subject->semester;

            // Initialize group
            if (! isset($curriculum[$year])) {
                $curriculum[$year] = [];
            }
            if (! isset($curriculum[$year][$sem])) {
                $curriculum[$year][$sem] = [];
            }

            $lookupKey = $isShs ? mb_strtolower(mb_trim((string) $subject->code)) : $subject->id;
            $enrolledData = $enrollmentMap[$lookupKey] ?? null;
            $attemptHistory = $enrollmentHistoryMap[$lookupKey] ?? [];
            $status = $enrolledData['status'] ?? 'pending';

            if ($enrolledData && $enrolledData['grade'] === null && ! $enrolledData['remarks'] && ! ($enrolledData['is_credited'] ?? false)) {
                $status = 'ongoing';
            }

            $isEnrolled = $enrolledData !== null && $status !== 'pending';

            $curriculum[$year][$sem][] = [
                'id' => $subject->id,
                'class_id' => $enrolledData['class_id'] ?? null,
                'enrollment_id' => $enrolledData['enrollment_id'] ?? null,
                'is_enrolled' => $isEnrolled,
                'code' => $subject->code,
                'title' => $subject->title,
                'units' => $subject->units,
                'status' => $status,
                'grade' => $enrolledData['grade'] ?? null,
                'grade_outcome' => $enrolledData['grade_outcome'] ?? null,
                'classification' => $enrolledData['classification'] ?? 'internal',
                'release_status' => $enrolledData['release_status'] ?? null,
                'remarks' => $enrolledData['remarks'] ?? null,
                'retake_count' => max(0, count($attemptHistory) - 1),
                'history' => $attemptHistory,
            ];

            $totalUnits += $subject->units;
            if ($status === 'completed') {
                $earnedUnits += $subject->units;
            }
        }

        // --- 4. Get Current Classes (Detailed for Schedule Tab) ---
        // We reuse the logic from previous implementation but ensure data robustness
        $currentClasses = [];
        // Filter enrollments for current active classes
        $currentEnrollments = $student->getCurrentClasses();

        foreach ($currentEnrollments as $ce) {
            $class = $ce->class;
            if (! $class) {
                continue;
            }

            $subject = $class->subject
                ?? $class->subjectByCode
                ?? $class->subjectByCodeFallback
                ?? $class->shsSubject;

            // Format schedule
            $schedule = 'TBA';
            $days = $class->days ?? $class->day ?? null;
            $startTime = $class->start_time ?? null;

            if ($days && $startTime) {
                $dayAbbreviations = is_array($days) ? implode('/', $days) : $days;
                $timeFormat = date('g:i A', strtotime((string) $startTime));
                if ($class->end_time) {
                    $timeFormat .= ' - '.date('g:i A', strtotime((string) $class->end_time));
                }
                $schedule = sprintf('%s %s', $dayAbbreviations, $timeFormat);
            }

            $currentClasses[] = [
                'id' => $class->id,
                'subject_code' => $class->subject_code ?? 'N/A',
                'subject_title' => $subject?->title ?? $class->subject_title ?? 'Unknown Subject',
                'section' => $class->section ?? 'N/A',
                'units' => $subject?->units ?? 0,
                'faculty_name' => $class->faculty?->full_name ?? 'TBA',
                'schedule' => $schedule,
                'room' => $class->room?->name ?? 'TBA',
                'room_id' => $class->room_id,
                'faculty_id' => $class->faculty_id,
                'maximum_slots' => $class->maximum_slots,
                'students_count' => $class->class_enrollments_count ?? 0,
                'classification' => $class->classification,
                'strand_id' => $class->shs_strand_id,
                'subject_id' => $class->subject_id,
                'semester' => $class->semester,
                'school_year' => $class->school_year,
                'schedules' => $class->schedules->map(fn ($schedule): array => [
                    'id' => $schedule->id,
                    'day_of_week' => $schedule->day_of_week,
                    'start_time' => $schedule->start_time?->format('H:i'),
                    'end_time' => $schedule->end_time?->format('H:i'),
                    'room_id' => $schedule->room_id,
                ]),
                'settings' => $class->settings,
                'accent_color' => $class->settings['accent_color'] ?? null,
                'background_color' => $class->settings['background_color'] ?? null,
            ];
        }

        // Get Rooms for filters
        $rooms = \App\Models\Room::select('id', 'name')->orderBy('name')->get();

        return Inertia::render('student/classes/index', [
            'user' => $userData,
            'student_name' => $student->full_name ?? $user->name,
            'student_number' => (string) ($student->student_id ?: $student->id),
            'student_type' => $student->student_type?->value ?? 'college',
            'course_name' => $student->Course?->title ?? $student->shsStrand?->name ?? 'N/A',
            'school' => $school,
            'progress' => [
                'earned' => $earnedUnits,
                'total' => $totalUnits,
                'percentage' => $totalUnits > 0 ? round(($earnedUnits / $totalUnits) * 100) : 0,
            ],
            // Return curriculum as array for easier mapping in frontend if needed,
            // but preserving Year/Sem keys is better. Inertia handles objects fine.
            'curriculum' => $curriculum,
            'clearance_blocked_periods' => array_values($clearanceBlockedPeriods),
            'grade_release_blocked_by_hold' => $hasGradeReleaseHold,
            'faculty_data' => [
                'classes' => $currentClasses,
                'stats' => [], // Add stats if needed
            ],
            'rooms' => $rooms,
        ]);
    }
}
