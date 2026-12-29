<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Faculty;

use App\Enums\AttendanceStatus;
use App\Enums\ClassPostPublicationStatus;
use App\Enums\ClassPostType;
use App\Http\Controllers\Controller;
use App\Models\ClassAttendanceRecord;
use App\Models\ClassAttendanceSession;
use App\Models\ClassComment;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\Faculty;
use App\Models\FacultyDeadline;
use App\Models\School;
use App\Models\User;
use App\Policies\ClassPostPolicy;
use App\Services\AcademicStandingPolicyService;
use App\Services\GeneralSettingsService;
use App\Services\GlobalSearchService;
use App\Services\GradeEvaluationService;
use App\Services\GradingSystemService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * ETag-cached single-shot Faculty Mobile Portal endpoint and Sanctum Faculty Global Search.
 */
final class FacultyPortalController extends Controller
{
    public function __invoke(
        Request $request,
        GeneralSettingsService $settings,
        GradingSystemService $gradingSystem,
        GradeEvaluationService $gradeEvaluation,
        AcademicStandingPolicyService $standingPolicy,
    ): JsonResponse {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()), 403);

        $faculty = $this->resolveFaculty($user);
        if (! $faculty instanceof Faculty) {
            return response()->json([
                'error' => true,
                'message' => 'Faculty record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $schoolYear = $request->filled('school_year')
            ? mb_trim((string) $request->input('school_year'))
            : $settings->getCurrentSchoolYearString();
        $semester = $request->filled('semester')
            ? (int) $request->input('semester')
            : $settings->getCurrentSemester();

        $allClasses = Classes::query()
            ->where('faculty_id', (string) $faculty->id)
            ->with([
                'Subject:id,code,title',
                'Room:id,name,class_code',
                'schedules' => static function ($q): void {
                    $q->select('id', 'class_id', 'day_of_week', 'start_time', 'end_time', 'room_id', 'delivery_mode')
                        ->with('room:id,name,class_code')
                        ->orderBy('day_of_week')
                        ->orderBy('start_time');
                },
                'class_enrollments' => static function ($q): void {
                    $q->with('student:id,student_id,first_name,last_name,middle_name,email,course_id')
                        ->with('student.Course:id,code,title');
                },
            ])
            ->withCount('class_enrollments')
            ->orderByDesc('school_year')
            ->orderByDesc('semester')
            ->get();

        // Scope to requested/active academic term when matching classes exist; otherwise keep latest term classes.
        $normalizedTargetYear = preg_replace('/\s+/', '', $schoolYear);
        $termClasses = $allClasses->filter(static function (Classes $c) use ($normalizedTargetYear, $semester): bool {
            $cYear = preg_replace('/\s+/', '', (string) ($c->school_year ?? ''));
            $yearMatches = $normalizedTargetYear === '' || $cYear === '' || $cYear === $normalizedTargetYear;
            $semMatches = $semester <= 0 || $c->semester === null || (int) $c->semester === $semester;

            return $yearMatches && $semMatches;
        })->values();

        if ($termClasses->isEmpty() && $allClasses->isNotEmpty() && ! $request->filled('school_year') && ! $request->filled('semester')) {
            $latest = $allClasses->first();
            $schoolYear = (string) ($latest->school_year ?: $schoolYear);
            $semester = (int) ($latest->semester ?: $semester);
            $termClasses = $allClasses->filter(static fn (Classes $c): bool => (string) $c->school_year === (string) $latest->school_year && (int) $c->semester === (int) $latest->semester)->values();
        }

        $classIds = $termClasses->pluck('id')->map(intval(...))->values()->all();
        $school = $faculty->school_id ? School::query()->find($faculty->school_id) : ($user->school_id ? School::query()->find($user->school_id) : null);
        $defaultPolicy = $gradingSystem->getConfig($school);
        $riskPolicy = $standingPolicy->resolveAtRiskPolicy($school);

        // 1. Real per-student attendance counts & percentages across all faculty classes
        $sessionsCountByClass = [];
        $attendanceStatsByEnrollment = [];
        $attendanceStatsByPair = [];

        if ($classIds !== [] && Schema::hasTable('class_attendance_sessions')) {
            $sessionsCountByClass = ClassAttendanceSession::query()
                ->whereIn('class_id', $classIds)
                ->where('is_no_meeting', false)
                ->selectRaw('class_id, COUNT(*) as total')
                ->groupBy('class_id')
                ->pluck('total', 'class_id')
                ->map(intval(...))
                ->all();
        }

        if ($classIds !== [] && Schema::hasTable('class_attendance_records')) {
            $attRows = ClassAttendanceRecord::query()
                ->whereIn('class_id', $classIds)
                ->selectRaw('class_id, student_id, class_enrollment_id, status, COUNT(*) as total')
                ->groupBy('class_id', 'student_id', 'class_enrollment_id', 'status')
                ->get();

            foreach ($attRows as $row) {
                $statusKey = $row->status instanceof AttendanceStatus ? $row->status->value : (string) $row->status;
                $cnt = (int) $row->total;
                if ($row->class_enrollment_id !== null) {
                    $eid = (int) $row->class_enrollment_id;
                    $attendanceStatsByEnrollment[$eid][$statusKey] = ($attendanceStatsByEnrollment[$eid][$statusKey] ?? 0) + $cnt;
                    $attendanceStatsByEnrollment[$eid]['_total'] = ($attendanceStatsByEnrollment[$eid]['_total'] ?? 0) + $cnt;
                }
                if ($row->student_id !== null) {
                    $pair = "{$row->class_id}:{$row->student_id}";
                    $attendanceStatsByPair[$pair][$statusKey] = ($attendanceStatsByPair[$pair][$statusKey] ?? 0) + $cnt;
                    $attendanceStatsByPair[$pair]['_total'] = ($attendanceStatsByPair[$pair]['_total'] ?? 0) + $cnt;
                }
            }
        }

        // 2. Past-due submittable posts for missing-submission at-risk checks
        $pastDuePostsByClass = [];
        $submittedLookup = [];
        if ($classIds !== [] && Schema::hasTable('class_posts')) {
            $now = now();
            $pastDuePosts = ClassPost::query()
                ->whereIn('class_id', $classIds)
                ->whereIn('type', [ClassPostType::Assignment->value, ClassPostType::Activity->value, ClassPostType::Quiz->value])
                ->where(static function ($q): void {
                    $q->whereNull('publication_status')
                        ->orWhere('publication_status', ClassPostPublicationStatus::Published->value);
                })
                ->where(static function ($q) use ($now): void {
                    $q->where(static fn ($dq) => $dq->whereNotNull('due_at')->where('due_at', '<', $now))
                        ->orWhere(static fn ($dq) => $dq->whereNull('due_at')->whereNotNull('due_date')->where('due_date', '<', $now->toDateString()));
                })
                ->get(['id', 'class_id', 'audience_mode', 'assigned_student_ids']);

            $pastDueIds = $pastDuePosts->pluck('id')->all();
            foreach ($pastDuePosts as $p) {
                $pastDuePostsByClass[(int) $p->class_id][] = $p;
            }

            if ($pastDueIds !== [] && Schema::hasTable('class_post_submissions')) {
                $subs = ClassPostSubmission::query()
                    ->whereIn('class_post_id', $pastDueIds)
                    ->where(static function ($q): void {
                        $q->whereIn('status', ['submitted', 'graded'])->orWhere('is_excused', true);
                    })
                    ->get(['class_post_id', 'student_id']);
                foreach ($subs as $s) {
                    $submittedLookup["{$s->class_post_id}:{$s->student_id}"] = true;
                }
            }
        }

        // 3. Build enriched classes & policy-driven at-risk alerts
        $atRiskAlerts = [];
        $serializedClasses = [];

        foreach ($termClasses as $class) {
            $classSchool = $class->school_id ? School::query()->find($class->school_id) : $school;
            $policy = $classSchool ? $gradingSystem->getConfig($classSchool) : $defaultPolicy;
            $classRiskPolicy = $classSchool ? $standingPolicy->resolveAtRiskPolicy($classSchool) : $riskPolicy;

            $totalEnrollments = $class->class_enrollments->count();
            $finalizedEnrollments = $class->class_enrollments
                ->filter(static fn (ClassEnrollment $e): bool => (bool) $e->is_grades_finalized)
                ->count();
            $classSessionsCount = (int) ($sessionsCountByClass[$class->id] ?? 0);
            $classPastDue = $pastDuePostsByClass[(int) $class->id] ?? [];

            $studentsData = [];
            foreach ($class->class_enrollments as $enrollment) {
                $student = $enrollment->student;
                $attCounts = $attendanceStatsByEnrollment[(int) $enrollment->id]
                    ?? ($student ? ($attendanceStatsByPair["{$class->id}:{$student->id}"] ?? []) : []);
                $present = (int) ($attCounts[AttendanceStatus::Present->value] ?? 0);
                $late = (int) ($attCounts[AttendanceStatus::Late->value] ?? 0);
                $absent = (int) ($attCounts[AttendanceStatus::Absent->value] ?? 0);
                $excused = (int) ($attCounts[AttendanceStatus::Excused->value] ?? 0);
                $recordedTotal = (int) ($attCounts['_total'] ?? ($present + $late + $absent + $excused));
                $denominator = max($recordedTotal, $classSessionsCount);
                $attendancePercent = $recordedTotal > 0 && $denominator > 0
                    ? (int) round((($present + $late + $excused) / $denominator) * 100)
                    : null;

                // Missing past-due submissions for this student
                $missingSubmissions = 0;
                if ($student !== null && $classPastDue !== []) {
                    foreach ($classPastDue as $pdPost) {
                        $assigned = $pdPost->audience_mode === 'specific_students' && is_array($pdPost->assigned_student_ids)
                            ? array_map(intval(...), $pdPost->assigned_student_ids)
                            : null;
                        if ($assigned !== null && ! in_array((int) $enrollment->id, $assigned, true)) {
                            continue;
                        }
                        if (! isset($submittedLookup["{$pdPost->id}:{$student->id}"])) {
                            $missingSubmissions++;
                        }
                    }
                }

                // Policy-driven At-Risk evaluation
                $signals = [];
                $hasAttRisk = false;
                $hasHighAttRisk = false;
                if ((bool) $classRiskPolicy['attendance_enabled'] && $recordedTotal > 0) {
                    $absMed = $classRiskPolicy['absence_medium_threshold'];
                    $absHigh = $classRiskPolicy['absence_high_threshold'];
                    $lateMed = $classRiskPolicy['late_medium_threshold'];
                    if ($absMed !== null && $absent >= $absMed) {
                        $hasAttRisk = true;
                        $signals[] = "{$absent} absences";
                    }
                    if ($absHigh !== null && $absent >= $absHigh) {
                        $hasAttRisk = true;
                        $hasHighAttRisk = true;
                    }
                    if ($lateMed !== null && $late >= $lateMed) {
                        $hasAttRisk = true;
                        $signals[] = "{$late} lates";
                    }
                }

                $failingCount = 0;
                $components = is_array($enrollment->grading_components) ? $enrollment->grading_components : [];
                $checkedKeys = [];
                foreach ($components as $ck => $cv) {
                    if ($cv === null || ! is_numeric($cv)) {
                        continue;
                    }
                    $checkedKeys[mb_strtolower((string) $ck)] = true;
                    $ev = $gradeEvaluation->evaluate((float) $cv, $policy);
                    if (($ev['outcome'] ?? null) === 'fail') {
                        $failingCount++;
                        $signals[] = 'Failing '.ucfirst(str_replace('_', ' ', (string) $ck))." ({$cv})";
                    }
                }
                foreach (['prelim_grade' => 'prelim', 'midterm_grade' => 'midterm', 'finals_grade' => 'final', 'total_average' => 'average'] as $col => $k) {
                    if (isset($checkedKeys[$k]) || ($k === 'final' && isset($checkedKeys['finals']))) {
                        continue;
                    }
                    $v = $enrollment->{$col};
                    if ($v !== null && is_numeric($v)) {
                        $ev = $gradeEvaluation->evaluate((float) $v, $policy);
                        if (($ev['outcome'] ?? null) === 'fail') {
                            $failingCount++;
                            $signals[] = 'Failing '.ucfirst($k)." ({$v})";
                        }
                    }
                }
                if ($failingCount === 0 && is_string($enrollment->grade_outcome) && mb_strtolower(mb_trim($enrollment->grade_outcome)) === 'fail') {
                    $failingCount = 1;
                    $signals[] = 'Failing standing';
                }
                if ($missingSubmissions > 0) {
                    $signals[] = "{$missingSubmissions} missing submission".($missingSubmissions === 1 ? '' : 's');
                }

                $isAtRisk = $hasAttRisk || $failingCount > 0 || $missingSubmissions >= 2;
                $riskLevel = null;
                if ($isAtRisk) {
                    $isHigh = ($hasAttRisk && $failingCount > 0)
                        || $hasHighAttRisk
                        || $failingCount >= max(1, (int) $classRiskPolicy['failing_components_high_threshold'])
                        || ($missingSubmissions >= 3 && ($hasAttRisk || $failingCount > 0));
                    $riskLevel = $isHigh ? 'high' : 'medium';

                    if ($student !== null) {
                        $atRiskAlerts[] = [
                            'class_id' => (int) $class->id,
                            'section_code' => mb_trim($class->subject_code.($class->section ? " · {$class->section}" : '')),
                            'enrollment_id' => (int) $enrollment->id,
                            'student_id' => (int) $student->id,
                            'student_number' => (string) ($student->student_id ?? ''),
                            'student_name' => mb_trim("{$student->last_name}, {$student->first_name} {$student->middle_name}"),
                            'student_email' => $student->email,
                            'risk_level' => $riskLevel,
                            'attendance_percent' => $attendancePercent,
                            'absences' => $absent,
                            'lates' => $late,
                            'missing_submissions' => $missingSubmissions,
                            'signals' => $signals,
                        ];
                    }
                }

                $studentsData[] = [
                    'enrollment_id' => (int) $enrollment->id,
                    'student_db_id' => $student?->id,
                    'student_id' => $student?->student_id,
                    'full_name' => $student ? mb_trim("{$student->last_name}, {$student->first_name} {$student->middle_name}") : null,
                    'email' => $student?->email,
                    'attendance_percent' => $attendancePercent,
                    'attendance' => [
                        'present' => $present,
                        'late' => $late,
                        'absent' => $absent,
                        'excused' => $excused,
                        'total_recorded' => $recordedTotal,
                        'sessions_count' => $classSessionsCount,
                        'percent' => $attendancePercent,
                    ],
                    'at_risk' => $isAtRisk,
                    'at_risk_level' => $riskLevel,
                    'at_risk_signals' => $signals,
                    'course' => $student?->Course ? [
                        'code' => $student->Course->code,
                        'title' => $student->Course->title,
                    ] : null,
                    'grades' => [
                        'prelim' => $enrollment->prelim_grade,
                        'midterm' => $enrollment->midterm_grade,
                        'finals' => $enrollment->finals_grade,
                        'total_average' => $enrollment->total_average,
                        'is_finalized' => (bool) $enrollment->is_grades_finalized,
                        'is_verified' => (bool) $enrollment->is_grades_verified,
                        'symbol' => $enrollment->grade_symbol,
                        'outcome' => $enrollment->grade_outcome,
                        'quality_points' => $enrollment->grade_quality_points,
                        'components' => $enrollment->grading_components ?? (object) [],
                        'remarks' => $enrollment->remarks,
                    ],
                ];
            }

            $serializedClasses[] = [
                'id' => (int) $class->id,
                'subject_code' => $class->subject_code,
                'subject_title' => $class->Subject?->title ?? $class->subject_code,
                'section' => $class->section,
                'academic_year' => $class->academic_year,
                'school_year' => $class->school_year,
                'semester' => $class->semester,
                'classification' => $class->classification,
                'is_shs' => $class->isShs(),
                'is_current_term' => true,
                'auto_average' => (bool) config('class_grading.auto_calculate_average', true),
                'grading_policy' => $policy,
                'grades_finalized' => [
                    'total' => $totalEnrollments,
                    'finalized' => $finalizedEnrollments,
                    'all_finalized' => $totalEnrollments > 0 && $finalizedEnrollments === $totalEnrollments,
                    'any_finalized' => $finalizedEnrollments > 0,
                ],
                'maximum_slots' => $class->maximum_slots,
                'enrolled_count' => (int) $class->class_enrollments_count,
                'attendance_sessions_count' => $classSessionsCount,
                'room' => $class->Room ? [
                    'id' => $class->Room->id,
                    'name' => $class->Room->name,
                    'code' => $class->Room->class_code,
                ] : null,
                'schedules' => $class->schedules->map(static fn ($schedule): array => [
                    'id' => $schedule->id,
                    'delivery_mode' => $schedule->delivery_mode,
                    'day_of_week' => $schedule->day_of_week,
                    'start_time' => $schedule->start_time?->format('H:i'),
                    'end_time' => $schedule->end_time?->format('H:i'),
                    'time_range' => $schedule->start_time && $schedule->end_time
                        ? $schedule->start_time->format('H:i').' - '.$schedule->end_time->format('H:i')
                        : null,
                    'room' => $schedule->room ? [
                        'id' => $schedule->room->id,
                        'name' => $schedule->room->name,
                        'code' => $schedule->room->class_code,
                    ] : null,
                ])->values()->all(),
                'students' => $studentsData,
            ];
        }

        // 4. Ungraded & recent LMS submission grading queue
        $gradingQueue = [];
        if ($classIds !== [] && Schema::hasTable('class_post_submissions')) {
            $classesById = $termClasses->keyBy('id');
            $submissions = ClassPostSubmission::query()
                ->whereHas('classPost', static fn ($q) => $q->whereIn('class_id', $classIds))
                ->whereIn('status', ['submitted', 'graded'])
                ->with([
                    'classPost:id,class_id,title,type,total_points,due_at,rubric',
                    'student:id,student_id,first_name,last_name,middle_name,email',
                ])
                ->orderByRaw("CASE WHEN status = 'submitted' AND is_excused = false THEN 0 ELSE 1 END")
                ->orderByDesc('submitted_at')
                ->limit(80)
                ->get();

            foreach ($submissions as $sub) {
                $post = $sub->classPost;
                $student = $sub->student;
                if (! $post instanceof ClassPost || ! $student instanceof \App\Models\Student) {
                    continue;
                }
                $cls = $classesById->get($post->class_id);
                $sectionCode = $cls
                    ? mb_trim($cls->subject_code.($cls->section ? " · {$cls->section}" : ''))
                    : "Class #{$post->class_id}";

                $statusBucket = match (true) {
                    $sub->is_excused || $sub->status === 'graded' => 'returned',
                    default => 'needs_review',
                };

                $gradingQueue[] = [
                    'submission_id' => (int) $sub->id,
                    'class_id' => (int) $post->class_id,
                    'post_id' => (int) $post->id,
                    'student_id' => (int) $student->id,
                    'student_number' => (string) ($student->student_id ?? ''),
                    'student_name' => mb_trim("{$student->last_name}, {$student->first_name} {$student->middle_name}"),
                    'section_code' => $sectionCode,
                    'activity' => (string) $post->title,
                    'post_type' => $post->type instanceof ClassPostType ? $post->type->value : (string) $post->type,
                    'submitted_at' => $sub->submitted_at?->diffForHumans() ?? 'Recently',
                    'submitted_at_iso' => $sub->submitted_at?->toIso8601String(),
                    'status' => $statusBucket,
                    'raw_status' => (string) $sub->status,
                    'is_late' => (bool) $sub->is_late,
                    'is_excused' => (bool) $sub->is_excused,
                    'points' => $sub->points !== null ? (float) $sub->points : null,
                    'total_points' => $post->total_points !== null ? (float) $post->total_points : null,
                    'feedback' => $sub->feedback,
                    'content_preview' => $sub->content ? mb_strimwidth(strip_tags((string) $sub->content), 0, 180, '…') : null,
                    'attachments_count' => is_array($sub->attachments) ? count($sub->attachments) : 0,
                ];
            }
        }

        // 5. Real Faculty Deadlines + Grading Deadline Notice
        $deadlines = [];
        $gradingDeadlineNotice = null;
        if (Schema::hasTable('faculty_deadlines')) {
            try {
                $deadlineRows = FacultyDeadline::query()
                    ->where('is_active', true)
                    ->where(static function ($q) use ($faculty, $classIds): void {
                        $q->where('faculty_id', (string) $faculty->id)
                            ->orWhereNull('faculty_id');
                        if ($classIds !== []) {
                            $q->orWhereIn('class_id', $classIds);
                        }
                    })
                    ->orderBy('due_date')
                    ->limit(25)
                    ->get();

                foreach ($deadlineRows as $d) {
                    $dueDate = $d->due_date;
                    $dateLabel = $dueDate ? $dueDate->format('M j, Y · g:i A') : 'No date';
                    $urgent = in_array(mb_strtolower((string) $d->priority), ['high', 'urgent'], true)
                        || ($dueDate !== null && $dueDate->isFuture() && $dueDate->diffInHours(now()) <= 48);

                    $deadlines[] = [
                        'id' => (int) $d->id,
                        'label' => (string) $d->title,
                        'description' => (string) ($d->description ?? ''),
                        'date' => $dueDate ? $dueDate->format('M j') : 'TBA',
                        'due_at_iso' => $dueDate?->toIso8601String(),
                        'due_label' => $dateLabel,
                        'type' => (string) ($d->type ?? 'general'),
                        'priority' => (string) ($d->priority ?? 'normal'),
                        'class_id' => $d->class_id,
                        'urgent' => $urgent,
                    ];

                    if (
                        $gradingDeadlineNotice === null
                        && ($dueDate === null || $dueDate->isFuture())
                        && (str_contains(mb_strtolower((string) $d->type), 'grade') || str_contains(mb_strtolower((string) $d->title), 'grade'))
                    ) {
                        $gradingDeadlineNotice = "{$d->title}: {$dateLabel}"
                            .(filled($d->description) ? " — {$d->description}" : '');
                    }
                }
            } catch (Throwable) {
            }
        }

        // 6. Unified Faculty Inbox (recent notifications + recent student LMS comments)
        $messages = [];
        try {
            $recentNotifs = $user->notifications()->latest()->limit(20)->get();
            foreach ($recentNotifs as $notif) {
                $data = is_array($notif->data) ? $notif->data : [];
                $title = mb_trim((string) ($data['title'] ?? 'Campus Notice'));
                $body = mb_trim((string) ($data['message'] ?? $data['body'] ?? ''));
                if ($title === '' && $body === '') {
                    continue;
                }
                $messages[] = [
                    'id' => 'notif:'.$notif->id,
                    'notification_id' => (string) $notif->id,
                    'sender' => (string) ($data['sender_name'] ?? 'Campus Notification'),
                    'role' => (string) ($data['type'] ?? 'Notice'),
                    'subject' => $title,
                    'preview' => $body,
                    'timestamp' => $notif->created_at?->diffForHumans() ?? 'Recently',
                    'unread' => $notif->read_at === null,
                    'class_id' => isset($data['class_id']) ? (int) $data['class_id'] : null,
                    'post_id' => isset($data['post_id']) ? (int) $data['post_id'] : null,
                ];
            }
        } catch (Throwable) {
        }

        if ($classIds !== [] && Schema::hasTable('class_comments')) {
            try {
                $recentComments = ClassComment::query()
                    ->whereIn('class_id', $classIds)
                    ->where('user_id', '!=', $user->id)
                    ->with(['user:id,name,role', 'classPost:id,title', 'class:id,subject_code,section'])
                    ->latest('created_at')
                    ->limit(15)
                    ->get();

                foreach ($recentComments as $comment) {
                    $courseLabel = $comment->class
                        ? mb_trim($comment->class->subject_code.($comment->class->section ? " · {$comment->class->section}" : ''))
                        : "Class #{$comment->class_id}";
                    $postTitle = $comment->classPost?->title ?? 'Class Post';
                    $messages[] = [
                        'id' => 'comment:'.$comment->id,
                        'comment_id' => (int) $comment->id,
                        'sender' => (string) ($comment->user?->name ?? 'Student'),
                        'role' => $comment->visibility === 'private' ? "Private · {$courseLabel}" : $courseLabel,
                        'subject' => $postTitle,
                        'preview' => (string) $comment->body,
                        'timestamp' => $comment->created_at?->diffForHumans() ?? 'Recently',
                        'unread' => $comment->created_at !== null && $comment->created_at->greaterThan(now()->subDay()),
                        'class_id' => (int) $comment->class_id,
                        'post_id' => (int) $comment->class_post_id,
                    ];
                }
            } catch (Throwable) {
            }
        }

        $termLabel = match ($semester) {
            1 => 'First Semester',
            2 => 'Second Semester',
            3 => 'Summer Term',
            default => "Semester {$semester}",
        };

        usort($atRiskAlerts, static fn (array $a, array $b): int => ($a['risk_level'] === 'high' ? 0 : 1) <=> ($b['risk_level'] === 'high' ? 0 : 1) ?: $b['absences'] <=> $a['absences']);

        $stablePayload = [
            'term' => "{$termLabel} · A.Y. {$schoolYear}",
            'school_year' => $schoolYear,
            'semester' => $semester,
            'department' => (string) ($faculty->department ?: 'Academic Faculty'),
            'faculty_name' => (string) $faculty->full_name,
            'faculty_id_number' => (string) ($faculty->faculty_id_number ?? ''),
            'faculty' => [
                'id' => $faculty->id,
                'faculty_id_number' => $faculty->faculty_id_number,
                'full_name' => $faculty->full_name,
                'email' => $faculty->email,
                'department' => $faculty->department,
                'office_hours' => $faculty->office_hours,
                'photo_url' => $faculty->photo_url,
            ],
            'classes' => $serializedClasses,
            'grading_queue' => $gradingQueue,
            'deadlines' => $deadlines,
            'grading_deadline_notice' => $gradingDeadlineNotice,
            'messages' => $messages,
            'at_risk_alerts' => $atRiskAlerts,
            'at_risk_policy' => $riskPolicy,
            'summary' => [
                'classes_count' => count($serializedClasses),
                'ungraded_submissions_count' => count(array_filter($gradingQueue, static fn (array $g): bool => $g['status'] === 'needs_review')),
                'active_deadlines_count' => count($deadlines),
                'at_risk_count' => count($atRiskAlerts),
                'unread_messages_count' => count(array_filter($messages, static fn (array $m): bool => (bool) $m['unread'])),
            ],
        ];

        $response = response()->json([
            'data' => array_merge($stablePayload, [
                'synced_at' => now()->toIso8601String(),
            ]),
        ]);
        $response->setEtag(sha1((string) json_encode($stablePayload)));

        return $response;
    }

    /**
     * GET /api/v1/faculty/search?q=...&type=all|classes|students|posts
     */
    public function search(Request $request, GlobalSearchService $globalSearch): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()), 403);

        $faculty = $this->resolveFaculty($user);
        if (! $faculty instanceof Faculty) {
            return response()->json(['error' => true, 'message' => 'Faculty record not found.'], 404);
        }

        $q = $globalSearch->normalizeQuery($request->query('q') ?? $request->query('query'));
        $type = mb_strtolower(mb_trim((string) $request->query('type', 'all')));

        $classesResults = [];
        $studentsResults = [];
        if ($q !== '' && in_array($type, ['all', 'classes', 'students'], true)) {
            $searchPayload = $globalSearch->searchFaculty($faculty, $q, $type);
            if (in_array($type, ['all', 'classes'], true)) {
                $classesResults = is_array($searchPayload['classes'] ?? null)
                    ? array_values($searchPayload['classes'])
                    : [];
            }
            if (in_array($type, ['all', 'students'], true)) {
                $studentsResults = is_array($searchPayload['students'] ?? null)
                    ? array_values($searchPayload['students'])
                    : [];
            }
        }

        $postsResults = [];
        if ($q !== '' && in_array($type, ['all', 'posts'], true) && Schema::hasTable('class_posts')) {
            $ownedClassIds = Classes::query()
                ->where('faculty_id', (string) $faculty->id)
                ->pluck('id')
                ->all();
            if ($ownedClassIds !== []) {
                $like = '%'.mb_strtolower($q).'%';
                $postsResults = ClassPost::query()
                    ->whereIn('class_id', $ownedClassIds)
                    ->where(static function ($nested) use ($like): void {
                        $nested->whereRaw('LOWER(title) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(COALESCE(content, \'\')) LIKE ?', [$like]);
                    })
                    ->with('class:id,subject_code,section')
                    ->latest('id')
                    ->limit(15)
                    ->get()
                    ->map(static fn (ClassPost $p): array => [
                        'id' => (int) $p->id,
                        'class_id' => (int) $p->class_id,
                        'title' => (string) $p->title,
                        'type' => $p->type instanceof ClassPostType ? $p->type->value : (string) $p->type,
                        'section_code' => $p->class ? mb_trim($p->class->subject_code.($p->class->section ? " · {$p->class->section}" : '')) : "Class #{$p->class_id}",
                        'due_at' => $p->due_at?->toIso8601String(),
                    ])
                    ->values()
                    ->all();
            }
        }

        return response()->json([
            'query' => $q,
            'data' => [
                'classes' => $classesResults,
                'students' => $studentsResults,
                'posts' => $postsResults,
            ],
        ]);
    }

    /**
     * POST /api/v1/faculty/classes/{class}/interventions
     *
     * Sends a closed-loop at-risk check-in / intervention notice to an enrolled student
     * across database, realtime broadcast, and mobile FCM push channels.
     */
    public function sendIntervention(Request $request, Classes $class, ClassPostPolicy $policy): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()), 403);

        $faculty = $this->resolveFaculty($user);
        if (! $faculty instanceof Faculty || ! $policy->ownsClass($user, $class)) {
            return response()->json(['error' => true, 'message' => 'You are not authorized to send interventions for this class.'], 403);
        }

        $validated = $request->validate([
            'student_id' => ['nullable', 'integer', 'required_without:enrollment_id'],
            'enrollment_id' => ['nullable', 'integer', 'required_without:student_id'],
            'category' => ['nullable', 'string', 'in:attendance,grades,missing_work,general'],
            'message' => ['required', 'string', 'min:5', 'max:1000'],
            'follow_up_date' => ['nullable', 'date'],
        ]);

        $enrollmentQuery = ClassEnrollment::query()->where('class_id', $class->id);
        if (! empty($validated['enrollment_id'])) {
            $enrollmentQuery->where('id', (int) $validated['enrollment_id']);
        } else {
            $enrollmentQuery->where('student_id', (int) $validated['student_id']);
        }

        $enrollment = $enrollmentQuery->with('student')->first();

        if (! $enrollment instanceof ClassEnrollment || $enrollment->student === null) {
            return response()->json(['error' => true, 'message' => 'Student is not enrolled in this class.'], 404);
        }

        $student = $enrollment->student;
        $studentUser = null;
        if ($student->user_id !== null) {
            $studentUser = User::query()->find($student->user_id);
        }
        if (! $studentUser instanceof User && filled($student->email)) {
            $studentUser = User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower(mb_trim((string) $student->email))])->first();
        }

        $category = (string) ($validated['category'] ?? 'general');
        $body = mb_trim((string) $validated['message']);
        if (! empty($validated['follow_up_date'])) {
            $body .= ' (Requested follow-up: '.(string) $validated['follow_up_date'].')';
        }

        $notified = false;
        if ($studentUser instanceof User) {
            $studentUser->notify(new \App\Notifications\LmsActivityNotification(
                title: "{$class->subject_code} · Check-in from {$faculty->full_name}",
                message: $body,
                activityType: 'faculty_intervention',
                meta: [
                    'class_id' => (int) $class->id,
                    'category' => $category,
                    'faculty_id' => (string) $faculty->id,
                    'follow_up_date' => (string) ($validated['follow_up_date'] ?? ''),
                ],
            ));
            $notified = true;
        }

        activity('faculty_interventions')
            ->causedBy($user)
            ->performedOn($class)
            ->withProperties([
                'student_id' => (int) $student->id,
                'category' => $category,
                'message' => $body,
                'follow_up_date' => $validated['follow_up_date'] ?? null,
                'notified' => $notified,
            ])
            ->log('Sent at-risk student intervention check-in');

        return response()->json([
            'message' => $notified
                ? "Check-in sent to {$student->full_name}."
                : "Intervention logged for {$student->full_name} (no portal account linked yet).",
            'data' => [
                'class_id' => (int) $class->id,
                'student_id' => (int) $student->id,
                'category' => $category,
                'notified' => $notified,
                'sent_at' => now()->toIso8601String(),
            ],
        ], 201);
    }

    private function resolveFaculty(User $user): ?Faculty
    {
        if (filled($user->email)) {
            $faculty = Faculty::query()
                ->whereRaw('LOWER(email) = ?', [mb_strtolower(mb_trim((string) $user->email))])
                ->first();
            if ($faculty instanceof Faculty) {
                return $faculty;
            }
        }

        if (filled($user->record_id)) {
            $faculty = Faculty::query()->find($user->record_id);
            if ($faculty instanceof Faculty && (empty($faculty->email) || strcasecmp((string) $faculty->email, (string) $user->email) === 0)) {
                return $faculty;
            }
        }

        if (filled($user->faculty_id_number)) {
            $faculty = Faculty::query()->where('faculty_id_number', $user->faculty_id_number)->first();
            if ($faculty instanceof Faculty && (empty($faculty->email) || strcasecmp((string) $faculty->email, (string) $user->email) === 0)) {
                return $faculty;
            }
        }

        return null;
    }
}
