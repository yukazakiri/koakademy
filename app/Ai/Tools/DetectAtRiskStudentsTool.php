<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Ai\Concerns\ResolvesFacultyScope;
use App\Enums\ClassPostPublicationStatus;
use App\Enums\ClassPostType;
use App\Models\ClassAttendanceRecord;
use App\Models\ClassAttendanceSession;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\Faculty;
use App\Models\School;
use App\Models\User;
use App\Services\AcademicStandingPolicyService;
use BackedEnum;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

final class DetectAtRiskStudentsTool implements Tool
{
    use ResolvesFacultyScope;

    private const int DEFAULT_ABSENCE_THRESHOLD = 3;

    private const int LATE_THRESHOLD = 4;

    private const int MISSING_SUBMISSION_THRESHOLD = 1;

    private const int CRITICAL_RISK_SCORE_THRESHOLD = 75;

    public function description(): Stringable|string
    {
        return 'Analyze recorded class attendance (absences and lates), past-due unsubmitted or missing class post submissions, and current enrollment grade_outcome values to flag students who may need intervention in a class you own or administer. Does not compute multi-term grade trends; missing signals are explicitly reported instead of treated as negative findings.';
    }

    public function handle(Request $request): Stringable|string
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return json_encode(['error' => true, 'message' => 'Authentication is required.'], JSON_PRETTY_PRINT);
        }

        if (! $user->isFaculty() && ! $this->hasFullClassVisibility($user)) {
            return json_encode(['error' => true, 'denied' => true, 'message' => 'You are not permitted to analyze class at-risk students.'], JSON_PRETTY_PRINT);
        }

        $validated = $request->validate([
            'class_id' => 'required|integer',
            'absence_threshold' => 'sometimes|integer|min:1|max:10',
        ]);

        $scopedFaculty = $this->resolveScopedFaculty($user);
        if (! $this->hasFullClassVisibility($user) && ! $scopedFaculty instanceof Faculty) {
            return json_encode(['error' => true, 'denied' => true, 'message' => 'No faculty profile is associated with your account.'], JSON_PRETTY_PRINT);
        }

        $class = Classes::query()
            ->with(['class_enrollments.student'])
            ->find($validated['class_id']);

        if (! $class instanceof Classes) {
            return "Class #{$validated['class_id']} was not found.";
        }

        if ($scopedFaculty instanceof Faculty && (string) $class->faculty_id !== (string) $scopedFaculty->id) {
            return json_encode([
                'error' => true,
                'denied' => true,
                'message' => 'You are only permitted to analyze classes assigned to you.',
            ], JSON_PRETTY_PRINT);
        }

        $school = $class->school_id !== null ? School::query()->find($class->school_id) : null;
        $riskPolicy = app(AcademicStandingPolicyService::class)->resolveAtRiskPolicy($school);

        $absenceThreshold = isset($validated['absence_threshold'])
            ? (int) $validated['absence_threshold']
            : (int) ($riskPolicy['absence_medium_threshold'] ?? self::DEFAULT_ABSENCE_THRESHOLD);
        $lateThreshold = (int) ($riskPolicy['late_medium_threshold'] ?? self::LATE_THRESHOLD);
        $enrollments = $class->class_enrollments->filter(static function ($enrollment): bool {
            if ($enrollment->student === null || $enrollment->status === false) {
                return false;
            }

            $enrollmentStatus = $enrollment->enrollment_status;

            return ! is_string($enrollmentStatus) || ! in_array($enrollmentStatus, [
                ClassEnrollment::STATUS_DROPPED,
                ClassEnrollment::STATUS_WITHDRAWN,
            ], true);
        });
        $studentIds = $enrollments->pluck('student_id')->filter()->unique()->values()->all();

        $attendanceSessionCount = ClassAttendanceSession::query()
            ->where('class_id', $class->id)
            ->count();

        $attendanceByStudent = [];
        if ($attendanceSessionCount > 0 && $studentIds !== []) {
            $attendanceRows = ClassAttendanceRecord::query()
                ->selectRaw('student_id, status, COUNT(*) as aggregate')
                ->whereIn('student_id', $studentIds)
                ->whereHas('session', fn ($q) => $q->where('class_id', $class->id))
                ->groupBy('student_id', 'status')
                ->get();

            foreach ($attendanceRows as $row) {
                $sid = (int) $row->student_id;
                $status = $row->status instanceof BackedEnum ? (string) $row->status->value : (string) $row->status;
                $count = (int) $row->aggregate;
                $attendanceByStudent[$sid]['total'] = ($attendanceByStudent[$sid]['total'] ?? 0) + $count;
                if ($status === 'absent') {
                    $attendanceByStudent[$sid]['absent'] = ($attendanceByStudent[$sid]['absent'] ?? 0) + $count;
                } elseif ($status === 'late') {
                    $attendanceByStudent[$sid]['late'] = ($attendanceByStudent[$sid]['late'] ?? 0) + $count;
                }
            }
        }

        // Identify published submittable posts whose due date has already passed (true missing submissions via left-join logic)
        $now = now();
        $submittableTypes = [
            ClassPostType::Assignment->value,
            ClassPostType::Activity->value,
            ClassPostType::Quiz->value,
        ];
        $pastDuePosts = ClassPost::query()
            ->where('class_id', $class->id)
            ->whereIn('type', $submittableTypes)
            ->where(static function ($q) use ($now): void {
                $q->where('publication_status', ClassPostPublicationStatus::Published->value)
                    ->orWhere(static function ($scheduled) use ($now): void {
                        $scheduled->where('publication_status', ClassPostPublicationStatus::Scheduled->value)
                            ->whereNotNull('published_at')
                            ->where('published_at', '<=', $now);
                    })
                    ->orWhere(static function ($legacy): void {
                        $legacy->whereNull('publication_status')
                            ->where(static function ($status): void {
                                $status->whereNull('status')
                                    ->orWhere('status', '!=', ClassPostPublicationStatus::Draft->value);
                            });
                    });
            })
            ->where(static function ($q) use ($now): void {
                $q->where(static function ($dq) use ($now): void {
                    $dq->whereNotNull('due_at')->where('due_at', '<', $now);
                })->orWhere(static function ($dq) use ($now): void {
                    $dq->whereNull('due_at')->whereNotNull('due_date')->where('due_date', '<', $now->toDateString());
                });
            })
            ->get(['id', 'audience_mode', 'assigned_student_ids']);

        $allClassSubmissions = ClassPostSubmission::query()
            ->whereHas('classPost', fn ($q) => $q->where('class_id', $class->id))
            ->get(['class_post_id', 'student_id', 'status', 'is_excused', 'submitted_at']);

        $submissionRecordCount = $allClassSubmissions->count();
        $hasObservedSubmissions = $submissionRecordCount > 0 || $pastDuePosts->isNotEmpty();

        $submissionsByStudent = [];
        if ($hasObservedSubmissions && $studentIds !== []) {
            $submissionsIndex = [];
            foreach ($allClassSubmissions as $sub) {
                $sid = (int) $sub->student_id;
                $pid = (int) $sub->class_post_id;
                $submissionsIndex[$pid][$sid] = $sub;
                $submissionsByStudent[$sid]['total'] = ($submissionsByStudent[$sid]['total'] ?? 0) + 1;
            }

            // 1. Left-join past-due published posts against student submissions
            $pastDuePostIds = [];
            foreach ($pastDuePosts as $post) {
                $pid = (int) $post->id;
                $pastDuePostIds[$pid] = true;
                $assignedFilter = $post->audience_mode === 'specific_students'
                    ? (is_array($post->assigned_student_ids)
                        ? array_values(array_filter(
                            array_map(
                                static fn (mixed $id): int => is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : 0,
                                $post->assigned_student_ids,
                            ),
                            static fn (int $id): bool => $id > 0,
                        ))
                        : [])
                    : null;

                $seenStudentIdsForPost = [];
                foreach ($enrollments as $enrollment) {
                    $enrollmentId = (int) $enrollment->id;
                    $sid = (int) $enrollment->student_id;
                    if ($sid <= 0 || isset($seenStudentIdsForPost[$sid])) {
                        continue;
                    }
                    if ($assignedFilter !== null && ! in_array($enrollmentId, $assignedFilter, true)) {
                        continue;
                    }
                    $seenStudentIdsForPost[$sid] = true;
                    $submissionsByStudent[$sid]['total'] = ($submissionsByStudent[$sid]['total'] ?? 0) + 1;
                    $sub = $submissionsIndex[$pid][$sid] ?? null;
                    $completed = $sub instanceof ClassPostSubmission && (
                        (bool) $sub->is_excused
                        || in_array((string) $sub->status, ['submitted', 'graded'], true)
                    );
                    if (! $completed) {
                        $submissionsByStudent[$sid]['missing'] = ($submissionsByStudent[$sid]['missing'] ?? 0) + 1;
                    }
                }
            }

            // 2. Also count explicit status='missing' rows on posts without a past due date
            foreach ($allClassSubmissions as $sub) {
                $pid = (int) $sub->class_post_id;
                if (isset($pastDuePostIds[$pid])) {
                    continue;
                }
                if ((string) $sub->status === 'missing' && ! (bool) $sub->is_excused) {
                    $sid = (int) $sub->student_id;
                    $submissionsByStudent[$sid]['missing'] = ($submissionsByStudent[$sid]['missing'] ?? 0) + 1;
                }
            }
        }

        $gradedEnrollmentsCount = $enrollments
            ->filter(fn ($enrollment): bool => is_string($enrollment->grade_outcome) && mb_trim($enrollment->grade_outcome) !== '')
            ->count();

        $signalsEvaluated = [];
        $signalsUnavailable = [
            [
                'signal' => 'grade_trends',
                'reason' => 'Multi-term or time-series grade trend analysis is not evaluated by this tool.',
            ],
        ];

        if ($attendanceSessionCount > 0) {
            $signalsEvaluated[] = 'attendance';
        } else {
            $signalsUnavailable[] = [
                'signal' => 'attendance',
                'reason' => 'No attendance sessions are recorded for this class.',
            ];
        }

        if ($hasObservedSubmissions) {
            $signalsEvaluated[] = 'submissions';
        } else {
            $signalsUnavailable[] = [
                'signal' => 'submissions',
                'reason' => 'No past-due assignments or class post submission records exist for this class.',
            ];
        }

        if ($gradedEnrollmentsCount > 0) {
            $signalsEvaluated[] = 'current_grade_outcome';
        } else {
            $signalsUnavailable[] = [
                'signal' => 'current_grade_outcome',
                'reason' => 'No enrollment grade outcomes are recorded for this class.',
            ];
        }

        $atRisk = [];
        $seenRiskStudentIds = [];

        foreach ($enrollments as $enrollment) {
            $student = $enrollment->student;
            $sid = (int) $student->id;
            if (isset($seenRiskStudentIds[$sid])) {
                continue;
            }
            $seenRiskStudentIds[$sid] = true;

            $hasAttendance = ($attendanceByStudent[$sid]['total'] ?? 0) > 0;
            $absences = $hasAttendance ? (int) ($attendanceByStudent[$sid]['absent'] ?? 0) : null;
            $lates = $hasAttendance ? (int) ($attendanceByStudent[$sid]['late'] ?? 0) : null;

            $hasSubmissions = ($submissionsByStudent[$sid]['total'] ?? 0) > 0;
            $missingSubmissions = $hasSubmissions ? (int) ($submissionsByStudent[$sid]['missing'] ?? 0) : null;

            $gradeOutcome = is_string($enrollment->grade_outcome) && mb_trim($enrollment->grade_outcome) !== ''
                ? mb_strtolower(mb_trim($enrollment->grade_outcome))
                : null;
            $failingGrade = $gradeOutcome !== null ? $gradeOutcome === 'fail' : null;

            $missingSignals = [];
            if (! $hasAttendance) {
                $missingSignals[] = 'attendance';
            }
            if (! $hasSubmissions) {
                $missingSignals[] = 'submissions';
            }
            if ($gradeOutcome === null) {
                $missingSignals[] = 'current_grade_outcome';
            }

            $reasons = [];
            if ($absences !== null && $absences >= $absenceThreshold) {
                $reasons[] = "{$absences} absences (threshold: {$absenceThreshold})";
            }
            if ($lates !== null && $lates >= $lateThreshold) {
                $reasons[] = "{$lates} lates (threshold: {$lateThreshold})";
            }
            if ($missingSubmissions !== null && $missingSubmissions >= self::MISSING_SUBMISSION_THRESHOLD) {
                $reasons[] = "{$missingSubmissions} missing submissions";
            }
            if ($failingGrade === true) {
                $reasons[] = 'failing grade standing';
            }

            if ($reasons !== []) {
                $riskScore = min(
                    100,
                    (($absences ?? 0) * 20)
                    + (($missingSubmissions ?? 0) * 20)
                    + (($lates ?? 0) * 5)
                    + ($failingGrade === true ? 35 : 0),
                );

                $atRisk[] = [
                    'student_id' => $student->id,
                    'student_name' => "{$student->first_name} {$student->last_name}",
                    'risk_level' => $riskScore >= self::CRITICAL_RISK_SCORE_THRESHOLD ? 'Critical' : 'Moderate',
                    'risk_score' => $riskScore,
                    'absences' => $absences,
                    'lates' => $lates,
                    'missing_submissions' => $missingSubmissions,
                    'grade_outcome' => $gradeOutcome,
                    'missing_signals' => $missingSignals,
                    'reasons' => $reasons,
                    'recommended_action' => $riskScore >= self::CRITICAL_RISK_SCORE_THRESHOLD
                        ? 'Initiate urgent guidance counselor referral and parent notice.'
                        : 'Schedule 1-on-1 faculty check-in during office hours.',
                ];
            }
        }

        return json_encode([
            'class_id' => $class->id,
            'class_title' => $class->class_subject_title ?? "Class #{$class->id}",
            'total_students' => $enrollments->count(),
            'at_risk_count' => count($atRisk),
            'rules_applied' => [
                'absence_threshold' => $absenceThreshold,
                'late_threshold' => $lateThreshold,
                'missing_submission_threshold' => self::MISSING_SUBMISSION_THRESHOLD,
                'failing_grade_outcome' => 'fail',
                'critical_risk_score_threshold' => self::CRITICAL_RISK_SCORE_THRESHOLD,
                'scoring_note' => 'Heuristic weighted sum over observed signals only; missing signals are reported separately and never treated as negative findings.',
            ],
            'data_availability' => [
                'attendance_sessions' => $attendanceSessionCount,
                'submission_records' => max($submissionRecordCount, $pastDuePosts->count()),
                'graded_enrollments' => $gradedEnrollmentsCount,
            ],
            'signals_evaluated' => $signalsEvaluated,
            'signals_unavailable' => $signalsUnavailable,
            'students' => $atRisk,
        ], JSON_PRETTY_PRINT);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'class_id' => $schema->integer()->required(),
            'absence_threshold' => $schema->integer(),
        ];
    }
}
