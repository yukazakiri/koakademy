<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\AttendanceStatus;
use App\Enums\ClassPostPublicationStatus;
use App\Http\Controllers\Controller;
use App\Models\ClassAttendanceRecord;
use App\Models\ClassEnrollment;
use App\Models\ClassPost;
use App\Models\GuardianAccessLink;
use App\Models\Student;
use App\Models\StudentTuition;
use App\Models\User;
use App\Policies\ClassPostPolicy;
use App\Services\GradeReleaseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Parent / Guardian Read-Only Companion Mode.
 *
 * Students (or authorized admins) can generate revocable, expirable read-only tokens so a
 * parent or guardian can view schedule, attendance summary, tuition balance, and upcoming
 * classwork deadlines without any write privileges or access to account credentials.
 */
final class GuardianCompanionApiController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $student = $this->resolveStudent($request);
        if (! $student instanceof Student) {
            return response()->json(['error' => true, 'message' => 'Student record not found.'], 404);
        }

        $links = GuardianAccessLink::query()
            ->where('student_id', $student->id)
            ->orderByDesc('created_at')
            ->limit(20)
            ->get()
            ->map(static fn (GuardianAccessLink $link): array => [
                'id' => (int) $link->id,
                'guardian_name' => $link->guardian_name,
                'relationship' => $link->relationship,
                'active' => $link->isActive(),
                'expires_at' => $link->expires_at?->toIso8601String(),
                'last_accessed_at' => $link->last_accessed_at?->toIso8601String(),
                'revoked_at' => $link->revoked_at?->toIso8601String(),
                'created_at' => $link->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return response()->json(['data' => $links]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        $student = $this->resolveStudent($request);
        if (! $student instanceof Student || ! $user instanceof User) {
            return response()->json(['error' => true, 'message' => 'Student record not found.'], 404);
        }

        $validated = $request->validate([
            'guardian_name' => ['required', 'string', 'min:2', 'max:120'],
            'relationship' => ['nullable', 'string', 'max:60'],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        $plainToken = 'kag_'.Str::random(40);
        $expiresAt = isset($validated['expires_in_days'])
            ? now()->addDays((int) $validated['expires_in_days'])
            : now()->addDays(90);

        $link = GuardianAccessLink::query()->create([
            'school_id' => $student->school_id ?? $user->school_id,
            'student_id' => $student->id,
            'guardian_name' => mb_trim((string) $validated['guardian_name']),
            'relationship' => isset($validated['relationship']) ? mb_trim((string) $validated['relationship']) : 'Guardian',
            'token_hash' => GuardianAccessLink::hashToken($plainToken),
            'created_by' => $user->id,
            'expires_at' => $expiresAt,
        ]);

        return response()->json([
            'message' => 'Read-only guardian companion link created.',
            'data' => [
                'id' => (int) $link->id,
                'guardian_name' => $link->guardian_name,
                'relationship' => $link->relationship,
                'token' => $plainToken,
                'expires_at' => $link->expires_at?->toIso8601String(),
                'summary_url' => url('/api/v1/guardian/summary'),
            ],
        ], 201);
    }

    public function destroy(Request $request, GuardianAccessLink $link): JsonResponse
    {
        $student = $this->resolveStudent($request);
        if (! $student instanceof Student || (int) $link->student_id !== (int) $student->id) {
            return response()->json(['error' => true, 'message' => 'Guardian access link not found.'], 404);
        }

        $link->update(['revoked_at' => now()]);

        return response()->json(['message' => 'Guardian companion link revoked.']);
    }

    /**
     * GET /api/v1/guardian/summary
     *
     * Token-authenticated, strictly read-only summary for parents/guardians.
     */
    public function summary(
        Request $request,
        ClassPostPolicy $policy,
        GradeReleaseService $gradeReleases,
    ): JsonResponse {
        $rawToken = mb_trim((string) ($request->header('X-Guardian-Token') ?? $request->query('token') ?? ''));
        if ($rawToken === '') {
            return response()->json(['error' => true, 'message' => 'Guardian access token is required.'], 401);
        }

        $link = GuardianAccessLink::query()
            ->where('token_hash', GuardianAccessLink::hashToken($rawToken))
            ->first();

        if (! $link instanceof GuardianAccessLink || ! $link->isActive()) {
            return response()->json(['error' => true, 'message' => 'Guardian access link is invalid, expired, or revoked.'], 401);
        }

        $student = Student::withoutSchoolScope()->with('Course')->find($link->student_id);
        if (! $student instanceof Student) {
            return response()->json(['error' => true, 'message' => 'Student record unavailable.'], 404);
        }

        $link->forceFill(['last_accessed_at' => now()])->saveQuietly();

        $enrollments = ClassEnrollment::withoutSchoolScope()
            ->where('student_id', $student->id)
            ->where(static function ($q): void {
                $q->whereNull('status')->orWhere('status', true);
            })
            ->where(static function ($q): void {
                $q->whereNull('enrollment_status')
                    ->orWhereNotIn('enrollment_status', [
                        ClassEnrollment::STATUS_DROPPED,
                        ClassEnrollment::STATUS_WITHDRAWN,
                    ]);
            })
            ->with([
                'class' => static function ($q): void {
                    $q->withoutSchoolScope()->with([
                        'schedules',
                        'faculty' => static fn ($f) => $f->withoutSchoolScope()->select('id', 'first_name', 'last_name'),
                    ]);
                },
            ])
            ->latest('id')
            ->limit(20)
            ->get();

        $enrollmentsByClassId = $enrollments->keyBy('class_id');
        $classIds = $enrollments->pluck('class_id')->filter()->unique()->values()->all();

        $attendanceCounts = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];
        if ($classIds !== [] && Schema::hasTable('class_attendance_records')) {
            $attRows = ClassAttendanceRecord::query()
                ->where('student_id', $student->id)
                ->whereIn('class_id', $classIds)
                ->selectRaw('status, COUNT(*) as total')
                ->groupBy('status')
                ->get();
            foreach ($attRows as $r) {
                $key = $r->status instanceof AttendanceStatus ? $r->status->value : (string) $r->status;
                if (array_key_exists($key, $attendanceCounts)) {
                    $attendanceCounts[$key] = (int) $r->total;
                }
            }
        }
        $totalAtt = array_sum($attendanceCounts);
        $attPercent = $totalAtt > 0
            ? (int) round((($attendanceCounts['present'] + $attendanceCounts['late'] + $attendanceCounts['excused']) / $totalAtt) * 100)
            : null;

        $upcomingDeadlines = [];
        if ($classIds !== [] && Schema::hasTable('class_posts')) {
            $upcomingDeadlines = ClassPost::query()
                ->whereIn('class_id', $classIds)
                ->whereNotNull('due_at')
                ->where('due_at', '>=', now())
                ->where(static function ($publication): void {
                    $publication->where('publication_status', ClassPostPublicationStatus::Published->value)
                        ->orWhere(static function ($scheduled): void {
                            $scheduled->where('publication_status', ClassPostPublicationStatus::Scheduled->value)
                                ->whereNotNull('published_at')
                                ->where('published_at', '<=', now());
                        })
                        ->orWhere(static function ($legacy): void {
                            $legacy->whereNull('publication_status')
                                ->where(static function ($st): void {
                                    $st->whereNull('status')->orWhere('status', '!=', 'draft');
                                });
                        });
                })
                ->with(['class' => static fn ($q) => $q->withoutSchoolScope()->select('id', 'subject_code', 'section')])
                ->orderBy('due_at')
                ->limit(25)
                ->get()
                ->filter(static function (ClassPost $p) use ($policy, $enrollmentsByClassId): bool {
                    $ce = $enrollmentsByClassId->get($p->class_id);

                    return $ce instanceof ClassEnrollment && $policy->isVisibleToEnrollment($p, $ce);
                })
                ->take(10)
                ->map(static fn (ClassPost $p): array => [
                    'title' => (string) $p->title,
                    'subject_code' => (string) ($p->class?->subject_code ?? ''),
                    'due_at' => $p->due_at?->toIso8601String(),
                ])
                ->values()
                ->all();
        }

        $latestTuition = StudentTuition::withoutGlobalScopes()
            ->where('student_id', $student->id)
            ->latest('id')
            ->first();

        $publishedGrades = $gradeReleases->releases($student);

        return response()->json([
            'data' => [
                'read_only' => true,
                'guardian_name' => $link->guardian_name,
                'relationship' => $link->relationship,
                'student' => [
                    'student_id' => (string) ($student->student_id ?? $student->id),
                    'full_name' => mb_trim("{$student->first_name} {$student->last_name}"),
                    'program' => (string) ($student->Course?->code ?? $student->Course?->title ?? ''),
                ],
                'attendance' => array_merge($attendanceCounts, [
                    'total_recorded' => $totalAtt,
                    'attendance_percent' => $attPercent,
                ]),
                'classes' => $enrollments->map(static function (ClassEnrollment $ce) use ($gradeReleases, $publishedGrades, $student): array {
                    $published = $gradeReleases->publishedClass($ce, $publishedGrades, $student);
                    $isPublished = $published !== null && array_key_exists('total_average', $published) && $published['total_average'] !== null;

                    return [
                        'subject_code' => (string) ($ce->class?->subject_code ?? ''),
                        'section' => (string) ($ce->class?->section ?? ''),
                        'instructor' => (string) ($ce->class?->faculty?->full_name ?? 'TBA'),
                        'grades_published' => $isPublished,
                        'final_grade' => $isPublished ? $published['total_average'] : null,
                    ];
                })->values()->all(),
                'upcoming_deadlines' => $upcomingDeadlines,
                'finance' => $latestTuition ? [
                    'school_year' => (string) $latestTuition->school_year,
                    'semester' => (int) $latestTuition->semester,
                    'overall_tuition' => (float) $latestTuition->overall_tuition,
                    'paid' => (float) $latestTuition->paid,
                    'balance' => (float) $latestTuition->total_balance,
                ] : null,
            ],
        ]);
    }

    private function resolveStudent(Request $request): ?Student
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403);

        return Student::withoutSchoolScope()
            ->where(static function ($q) use ($user): void {
                $q->where('user_id', $user->id)
                    ->orWhere(static function ($u) use ($user): void {
                        $u->whereNull('user_id')
                            ->when($user->school_id !== null, static fn ($s) => $s->where('school_id', $user->school_id))
                            ->whereRaw('LOWER(email) = ?', [mb_strtolower(mb_trim((string) $user->email))]);
                    });
            })
            ->orderByRaw('CASE WHEN user_id = ? THEN 0 ELSE 1 END', [$user->id])
            ->first();
    }
}
