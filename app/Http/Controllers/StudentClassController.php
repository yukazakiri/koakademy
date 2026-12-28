<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AttendanceStatus;
use App\Learning\SubmissionService;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\Student;
use App\Models\User;
use App\Policies\ClassPostPolicy;
use App\Services\ClassPostPayloadService;
use App\Services\GradeReleaseService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

final class StudentClassController extends Controller
{
    public function show(
        Classes $class,
        ClassPostPolicy $policy,
        ClassPostPayloadService $payloads,
        SubmissionService $submissionService,
    ): Response {
        /** @var User|null $user */
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        abort_unless($policy->canAccessClass($user, $class), 403);

        $student = $policy->resolveAuthenticatedStudent($user);
        abort_if(! $student instanceof Student, 404);

        $enrollment = $policy->resolveStudentEnrollment($user, (int) $class->id);
        abort_if(! $enrollment instanceof ClassEnrollment, 403);

        $class->loadMissing([
            'subject',
            'SubjectByCodeFallback',
            'ShsSubject',
            'Room',
            'schedules.room',
            'Faculty',
            'class_enrollments.student', // For people tab (classmates)
        ]);

        $primarySubject = $class->subjects->first();
        if (! $primarySubject) {
            $primarySubject = $class->isShs()
                ? $class->ShsSubject
                : ($class->subject ?: $class->SubjectByCodeFallback);
        }

        $schedule = $class->schedules
            ->sortBy(fn ($schedule) => $schedule->start_time?->format('H:i') ?? '00:00')
            ->map(function ($schedule) use ($class): array {
                $start = $schedule->formatted_start_time ?? $schedule->start_time?->format('g:i A');
                $end = $schedule->formatted_end_time ?? $schedule->end_time?->format('g:i A');

                return [
                    'id' => $schedule->id,
                    'day' => ucfirst(mb_strtolower((string) $schedule->day_of_week ?? '')),
                    'room' => $schedule->room?->name ?? $class->Room?->name ?? 'TBA',
                    'start' => $start,
                    'end' => $end,
                    'notes' => $schedule->notes ?? null,
                ];
            })
            ->values()
            ->all();

        $classData = [
            'id' => $class->id,
            'subject_code' => $primarySubject?->code ?? $class->subject_code ?? 'N/A',
            'subject_title' => $primarySubject?->title ?? 'N/A',
            'section' => $class->section ?? 'N/A',
            'school_year' => $class->school_year ?? 'N/A',
            'semester' => $class->semester ?? 'N/A',
            'room' => $class->Room?->name ?? 'TBA',
            'classification' => $class->classification ?? 'college',
            'settings' => $class->settings ?? Classes::getDefaultSettings(),
        ];

        $teacher = [
            'id' => $class->Faculty?->id,
            'name' => $class->Faculty?->full_name ?? 'TBA',
            'email' => $class->Faculty?->email,
            'department' => $class->Faculty?->department,
            'photo_url' => $class->Faculty?->getFilamentAvatarUrl(),
        ];

        $visiblePosts = ClassPost::query()
            ->where('class_id', $class->id)
            ->tap(static fn ($query) => $policy->scopeVisibleToStudent($query, $student))
            ->latest()
            ->get()
            ->filter(fn (ClassPost $post): bool => $policy->isVisibleToEnrollment($post, $enrollment))
            ->values();

        // Student's own grades
        $gradeReleases = app(GradeReleaseService::class);
        $enrollment->setRelation('class', $class);
        $published = $gradeReleases->publishedClass($enrollment, $gradeReleases->releases($student), $student);
        $grades = [
            'prelim' => $enrollment->prelim_grade,
            'midterm' => $enrollment->midterm_grade,
            'final' => $published['finals_grade'] ?? null,
            'average' => $published['total_average'] ?? null,
            'final_status' => $published && ($published['total_average'] !== null || $published['grade_symbol'] !== null)
                ? 'released'
                : ($gradeReleases->hasGradeReleaseHold($student)
                    ? 'blocked_by_hold'
                    : (! $gradeReleases->canViewPeriod($student, $class->school_year, $class->semester)
                        ? 'clearance_required' : 'not_released')),
        ];

        // Student's own attendance
        $attendanceRecords = \App\Models\ClassAttendanceRecord::where('class_enrollment_id', $enrollment->id)
            ->with('session')
            ->get();

        $attendanceStats = [
            'present' => $attendanceRecords->where('status', 'present')->count(),
            'late' => $attendanceRecords->where('status', 'late')->count(),
            'absent' => $attendanceRecords->where('status', 'absent')->count(),
            'excused' => $attendanceRecords->where('status', 'excused')->count(),
        ];

        $attendanceHistory = $attendanceRecords->map(fn ($record): array => [
            'id' => $record->id,
            'date' => $record->session->session_date->toDateString(),
            'status' => $record->status instanceof AttendanceStatus ? $record->status->value : (string) $record->status,
            'remarks' => $record->remarks,
            'topic' => $record->session->topic,
        ])->sortByDesc('date')->values();

        // Classmates (People tab) - minimal info
        $classmates = $class->class_enrollments
            ->filter(static fn (ClassEnrollment $enr): bool => $enr->student !== null)
            ->map(function (ClassEnrollment $enr): array {
                $s = $enr->student;

                return [
                    'id' => $s->id,
                    'name' => $s->full_name,
                    'avatar' => $s->profile_url,
                ];
            })
            ->sortBy('name')
            ->values();

        $submissionsByPost = ClassPostSubmission::query()
            ->where('student_id', $student->id)
            ->whereIn('class_post_id', $visiblePosts->pluck('id'))
            ->get()
            ->keyBy('class_post_id');

        $classPosts = $visiblePosts
            ->map(function (ClassPost $post) use ($payloads, $submissionService, $submissionsByPost, $class): array {
                $serialized = $payloads->serialize($post, includeAudienceIds: false, class: $class);

                if ($submissionService->isSubmittable($post)) {
                    $submission = $submissionsByPost->get($post->id);
                    $serialized['my_submission'] = $submission instanceof ClassPostSubmission
                        ? $payloads->serializeSubmission($submission, (int) $class->id)
                        : null;
                }

                return $serialized;
            })
            ->values();

        $onlineResourcesModuleEnabled = class_exists(\Modules\OnlineResources\Services\OnlineResourceService::class)
            && app(\App\Modules\ModuleAccessService::class)->isAvailable('OnlineResources');

        $onlineResources = $onlineResourcesModuleEnabled
            ? app(\Modules\OnlineResources\Services\OnlineResourceService::class)->serializedForOwner(
                owner: $class,
                onlyActive: true,
                includeAdminMeta: false,
                viewer: $user,
            )
            : [];

        return Inertia::render('student/classes/show', [
            'user' => [
                'name' => $user->name,
                'email' => $user->email,
                'avatar' => $user->avatar_url ?? null,
                'role' => $user->role?->getLabel() ?? 'Student',
            ],
            'classData' => $classData,
            'teacher' => $teacher,
            'posts' => $classPosts,
            'schedule' => $schedule,
            'my_grades' => $grades,
            'my_attendance' => [
                'stats' => $attendanceStats,
                'history' => $attendanceHistory,
            ],
            'classmates' => $classmates,
            'online_resources_module_enabled' => $onlineResourcesModuleEnabled,
            'online_resources' => $onlineResources,
            'flash' => session('flash'),
        ]);
    }

    public function storeSubmission(
        Request $request,
        Classes $class,
        ClassPost $post,
        ClassPostPolicy $policy,
        SubmissionService $submissionService,
    ): RedirectResponse {
        /** @var User|null $user */
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        abort_unless($policy->canAccessClass($user, $class), 403);

        $student = $policy->resolveAuthenticatedStudent($user);
        abort_if(! $student instanceof Student, 404);

        $enrollment = $policy->resolveStudentEnrollment($user, (int) $class->id);
        abort_if(! $enrollment instanceof ClassEnrollment, 403);

        if ((int) $post->class_id !== (int) $class->id || ! $policy->isVisibleToEnrollment($post, $enrollment)) {
            abort(404);
        }

        $fileRules = [
            'file',
            'max:51200',
            'mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,txt,rtf,jpg,jpeg,png,gif,zip,rar',
        ];

        $validated = $request->validate([
            'content' => ['nullable', 'string', 'max:50000'],
            'files' => ['nullable', 'array', 'max:10'],
            'files.*' => $fileRules,
            'attachments' => ['nullable', 'array', 'max:10'],
            'attachments.*' => $fileRules,
        ]);

        $uploadedFiles = array_merge(
            $request->file('files', []),
            $request->file('attachments', []),
        );

        $submissionService->submit(
            class: $class,
            post: $post,
            student: $student,
            content: $validated['content'] ?? null,
            uploadedFiles: $uploadedFiles,
        );

        return redirect()
            ->back()
            ->with('flash', [
                'success' => 'Assignment submitted successfully.',
            ]);
    }
}
