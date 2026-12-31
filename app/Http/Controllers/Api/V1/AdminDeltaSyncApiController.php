<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\CampusGateLog;
use App\Models\Classes;
use App\Models\Course;
use App\Models\Faculty;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentHold;
use App\Models\StudentTuition;
use App\Models\User;
use App\Services\EnrollmentBillingService;
use App\Services\GeneralSettingsService;
use App\Services\TenantContext;
use BackedEnum;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Slim, tenant-scoped delta synchronization endpoint for KoAkademyDesktop's
 * local SQLite + FTS5 read mirror.
 *
 * Returns only compact operational fields + soft-deleted IDs since the client's
 * last cursor, with strong ETag / 304 Not Modified support for near-zero-byte
 * WAN polling when nothing changed.
 */
final class AdminDeltaSyncApiController extends Controller
{
    /** @var list<string> */
    private const array SUPPORTED_ENTITIES = [
        'students',
        'enrollments',
        'classes',
        'faculty',
        'courses',
    ];

    /** @var list<string> */
    private const array OPTIONAL_ENTITIES = [
        'holds',
        'gate_logs',
    ];

    public function __construct(
        private readonly GeneralSettingsService $settings,
        private readonly TenantContext $tenantContext,
        private readonly EnrollmentBillingService $billing,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->canAccessAdminPortal()) {
            return response()->json([
                'error' => true,
                'message' => 'Administrative portal access is required.',
                'code' => 'ADMIN_ACCESS_REQUIRED',
            ], 403);
        }

        $allowedEntities = $this->allowedEntitiesFor($user);
        if ($allowedEntities === []) {
            return response()->json([
                'error' => true,
                'message' => 'You do not have permission to sync administrative records.',
                'code' => 'INSUFFICIENT_AUTHORITY',
            ], 403);
        }

        $since = $this->parseSince($request->query('since'));
        $isDelta = $since instanceof Carbon;
        // 1-second overlap guarantees concurrent commits within the cursor second are never skipped.
        $cutoff = $since instanceof Carbon ? $since->copy()->subSecond() : null;

        $requestedEntities = $this->resolveEntities($request->query('entities'));
        $entities = array_values(array_intersect($requestedEntities, $allowedEntities));
        if ($entities === []) {
            if (is_string($request->query('entities')) && mb_trim((string) $request->query('entities')) !== '') {
                return response()->json([
                    'error' => true,
                    'message' => 'Requested sync entities are outside your role scope.',
                    'code' => 'INSUFFICIENT_AUTHORITY',
                ], 403);
            }
            $entities = $allowedEntities;
        }

        $limit = max(50, min(1000, (int) $request->query('limit', 500)));
        $termFilter = mb_strtolower(mb_trim((string) $request->query('term', 'current')));
        $currentTermOnly = $termFilter !== 'all';

        $schoolId = $this->tenantContext->getCurrentSchoolId();
        $schoolYear = $this->settings->getCurrentSchoolYearString();
        $schoolYearVariants = $this->settings->getCurrentSchoolYearVariants();
        $semester = $this->settings->getCurrentSemester();
        $serverNow = now()->utc();

        $data = [];
        $totalUpserts = 0;
        $totalDeleted = 0;
        $anyHasMore = false;
        $maxUpdatedAt = null;

        foreach ($entities as $entity) {
            $slice = match ($entity) {
                'students' => $this->syncStudents($cutoff, $limit),
                'enrollments' => $this->syncEnrollments($cutoff, $limit, $currentTermOnly, $schoolYearVariants, $semester),
                'classes' => $this->syncClasses($cutoff, $limit, $currentTermOnly),
                'faculty' => $this->syncFaculty($cutoff, $limit),
                'courses' => $this->syncCourses($cutoff, $limit),
                'holds' => $this->syncHolds($cutoff, $limit),
                'gate_logs' => $this->syncGateLogs($cutoff, $limit),
                default => ['upserts' => [], 'deleted_ids' => [], 'has_more' => false, 'max_updated_at' => null],
            };

            $totalUpserts += count($slice['upserts']);
            $totalDeleted += count($slice['deleted_ids']);
            if ($slice['has_more']) {
                $anyHasMore = true;
            }
            if ($slice['max_updated_at'] instanceof Carbon && ($maxUpdatedAt === null || $slice['max_updated_at']->greaterThan($maxUpdatedAt))) {
                $maxUpdatedAt = $slice['max_updated_at'];
            }

            $data[$entity] = [
                'upserts' => $slice['upserts'],
                'deleted_ids' => $slice['deleted_ids'],
                'has_more' => $slice['has_more'],
            ];
        }

        $nextCursor = $anyHasMore && $maxUpdatedAt instanceof Carbon
            ? $maxUpdatedAt->copy()->utc()->toIso8601String()
            : $serverNow->toIso8601String();

        $payload = [
            'data' => $data,
            'meta' => [
                'mode' => $isDelta ? 'delta' : 'full',
                'school_id' => $schoolId,
                'school_year' => $schoolYear,
                'semester' => $semester,
                'since' => $since?->toIso8601String(),
                'next_cursor' => $nextCursor,
                'has_more' => $anyHasMore,
                'counts' => [
                    'upserts' => $totalUpserts,
                    'deleted' => $totalDeleted,
                ],
            ],
        ];

        // Compute ETag excluding volatile `next_cursor` so unchanged polls yield 0-byte 304 Not Modified.
        $etagMaterial = json_encode([
            'data' => $data,
            'mode' => $isDelta ? 'delta' : 'full',
            'school_id' => $schoolId,
            'school_year' => $schoolYear,
            'semester' => $semester,
            'since' => $since?->toIso8601String(),
            'has_more' => $anyHasMore,
        ]);

        $response = response()->json($payload);
        if (is_string($etagMaterial)) {
            $response->setEtag(sha1($etagMaterial));
            $response->headers->set('Cache-Control', 'private, no-cache');
            $response->setVary(['Authorization', 'X-KoAkademy-School'], false);
            $response->isNotModified($request);
        }

        return $response;
    }

    /**
     * @return array{upserts: list<array<string, mixed>>, deleted_ids: list<string>, has_more: bool, max_updated_at: ?Carbon}
     */
    private function syncStudents(?Carbon $cutoff, int $limit): array
    {
        $query = Student::query()
            ->with('Course:id,code,title')
            ->select([
                'id',
                'student_id',
                'first_name',
                'middle_name',
                'last_name',
                'email',
                'phone',
                'lrn',
                'course_id',
                'academic_year',
                'status',
                'updated_at',
            ]);

        if ($cutoff instanceof Carbon) {
            $query->where('updated_at', '>=', $cutoff)->orderBy('updated_at')->orderBy('id');
        } else {
            $query->orderByDesc('updated_at')->orderByDesc('id');
        }

        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        if ($hasMore) {
            $rows = $rows->take($limit);
        }

        $maxUpdatedAt = $rows->max('updated_at');

        $upserts = $rows->map(static fn (Student $s): array => [
            'id' => (string) $s->id,
            'student_id' => (string) ($s->student_id ?? ''),
            'full_name' => (string) ($s->full_name ?: mb_trim("{$s->first_name} {$s->last_name}")),
            'email' => (string) ($s->email ?? ''),
            'phone' => (string) ($s->phone ?? ''),
            'lrn' => (string) ($s->lrn ?? ''),
            'program' => (string) ($s->Course?->code ?? ''),
            'program_title' => (string) ($s->Course?->title ?? ''),
            'year_level' => (string) ($s->formatted_academic_year ?: ($s->academic_year ?? '')),
            'status' => $s->status instanceof BackedEnum ? (string) $s->status->value : (string) ($s->status ?? 'Active'),
            'updated_at' => $s->updated_at?->utc()->toIso8601String(),
        ])->values()->all();

        $deletedIds = $cutoff instanceof Carbon
            ? Student::onlyTrashed()
                ->where('deleted_at', '>=', $cutoff)
                ->limit($limit)
                ->pluck('id')
                ->map(static fn (mixed $id): string => (string) $id)
                ->values()
                ->all()
            : [];

        return [
            'upserts' => $upserts,
            'deleted_ids' => $deletedIds,
            'has_more' => $hasMore,
            'max_updated_at' => $maxUpdatedAt instanceof Carbon ? $maxUpdatedAt : null,
        ];
    }

    /**
     * @param  array<int, string>  $schoolYearVariants
     * @return array{upserts: list<array<string, mixed>>, deleted_ids: list<string>, has_more: bool, max_updated_at: ?Carbon}
     */
    private function syncEnrollments(?Carbon $cutoff, int $limit, bool $currentTermOnly, array $schoolYearVariants, int $semester): array
    {
        $query = StudentEnrollment::query()
            ->with([
                'student:id,student_id,first_name,middle_name,last_name,email',
                'course:id,code,title',
                'studentTuition',
            ])
            ->when($currentTermOnly, static fn ($q) => $q->whereIn('school_year', $schoolYearVariants)->where('semester', $semester));

        if ($cutoff instanceof Carbon) {
            $query->where('updated_at', '>=', $cutoff)->orderBy('updated_at')->orderBy('id');
        } else {
            $query->orderByDesc('updated_at')->orderByDesc('id');
        }

        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        if ($hasMore) {
            $rows = $rows->take($limit);
        }

        $tuitions = [];
        foreach ($rows as $enr) {
            if ($enr->studentTuition instanceof StudentTuition) {
                $enr->studentTuition->setRelation('enrollment', $enr);
                $tuitions[] = $enr->studentTuition;
            }
        }
        $this->billing->primeVerifiedPaid($tuitions);

        $maxUpdatedAt = $rows->max('updated_at');

        $upserts = $rows->map(function (StudentEnrollment $enr): array {
            $tuition = $enr->studentTuition;
            $overall = $tuition instanceof StudentTuition ? (float) ($tuition->overall_tuition ?? $tuition->total_tuition ?? 0) : 0.0;
            $balance = $tuition instanceof StudentTuition ? max(0.0, (float) $this->billing->balanceDue($tuition)) : 0.0;
            $paid = max(0.0, $overall - $balance);

            return [
                'id' => (string) $enr->id,
                'student_record_id' => (string) $enr->student_id,
                'student_id' => (string) ($enr->student?->student_id ?? $enr->student_id),
                'student_name' => (string) ($enr->student?->full_name ?? 'Student #'.$enr->student_id),
                'email' => (string) ($enr->student?->email ?? ''),
                'program' => (string) ($enr->course?->code ?? ''),
                'year_level' => (int) ($enr->academic_year ?? 1),
                'school_year' => (string) ($enr->school_year ?? ''),
                'semester' => (int) ($enr->semester ?? 1),
                'status' => $enr->status instanceof BackedEnum ? (string) $enr->status->value : (string) ($enr->status ?? 'Pending'),
                'overall_tuition' => round($overall, 2),
                'total_paid' => round($paid, 2),
                'balance' => round($balance, 2),
                'updated_at' => $enr->updated_at?->utc()->toIso8601String(),
            ];
        })->values()->all();

        $deletedIds = $cutoff instanceof Carbon
            ? StudentEnrollment::onlyTrashed()
                ->when($currentTermOnly, static fn ($q) => $q->whereIn('school_year', $schoolYearVariants)->where('semester', $semester))
                ->where('deleted_at', '>=', $cutoff)
                ->limit($limit)
                ->pluck('id')
                ->map(static fn (mixed $id): string => (string) $id)
                ->values()
                ->all()
            : [];

        return [
            'upserts' => $upserts,
            'deleted_ids' => $deletedIds,
            'has_more' => $hasMore,
            'max_updated_at' => $maxUpdatedAt instanceof Carbon ? $maxUpdatedAt : null,
        ];
    }

    /**
     * @return array{upserts: list<array<string, mixed>>, deleted_ids: list<string>, has_more: bool, max_updated_at: ?Carbon}
     */
    private function syncClasses(?Carbon $cutoff, int $limit, bool $currentTermOnly): array
    {
        $query = Classes::query()
            ->with(['Faculty:id,first_name,last_name', 'Room:id,name', 'Subject:id,code,title'])
            ->withCount('class_enrollments')
            ->when($currentTermOnly, static fn ($q) => $q->currentAcademicPeriod());

        if ($cutoff instanceof Carbon) {
            $query->where('updated_at', '>=', $cutoff)->orderBy('updated_at')->orderBy('id');
        } else {
            $query->orderByDesc('updated_at')->orderByDesc('id');
        }

        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        if ($hasMore) {
            $rows = $rows->take($limit);
        }

        $maxUpdatedAt = $rows->max('updated_at');

        $upserts = $rows->map(static fn (Classes $cls): array => [
            'id' => (string) $cls->id,
            'subject_code' => (string) ($cls->subject_code ?? 'CLASS'),
            'subject_title' => (string) ($cls->Subject?->title ?? $cls->subject_title ?? $cls->subject_code ?? 'Class'),
            'section' => (string) ($cls->section ?? ''),
            'school_year' => (string) ($cls->school_year ?? ''),
            'semester' => (int) ($cls->semester ?? 1),
            'faculty_name' => (string) ($cls->Faculty?->full_name ?? 'TBA'),
            'room_name' => (string) ($cls->Room?->name ?? 'TBA'),
            'enrolled_count' => (int) ($cls->class_enrollments_count ?? 0),
            'capacity' => (int) ($cls->maximum_slots ?? 40),
            'updated_at' => $cls->updated_at?->utc()->toIso8601String(),
        ])->values()->all();

        $deletedIds = $cutoff instanceof Carbon
            ? Classes::onlyTrashed()
                ->when($currentTermOnly, static fn ($q) => $q->currentAcademicPeriod())
                ->where('deleted_at', '>=', $cutoff)
                ->limit($limit)
                ->pluck('id')
                ->map(static fn (mixed $id): string => (string) $id)
                ->values()
                ->all()
            : [];

        return [
            'upserts' => $upserts,
            'deleted_ids' => $deletedIds,
            'has_more' => $hasMore,
            'max_updated_at' => $maxUpdatedAt instanceof Carbon ? $maxUpdatedAt : null,
        ];
    }

    /**
     * @return array{upserts: list<array<string, mixed>>, deleted_ids: list<string>, has_more: bool, max_updated_at: ?Carbon}
     */
    private function syncFaculty(?Carbon $cutoff, int $limit): array
    {
        $query = Faculty::query()
            ->select([
                'id',
                'faculty_id_number',
                'first_name',
                'middle_name',
                'last_name',
                'email',
                'department',
                'position',
                'status',
                'updated_at',
            ]);

        if ($cutoff instanceof Carbon) {
            $query->where('updated_at', '>=', $cutoff)->orderBy('updated_at')->orderBy('id');
        } else {
            $query->orderByDesc('updated_at')->orderByDesc('id');
        }

        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        if ($hasMore) {
            $rows = $rows->take($limit);
        }

        $maxUpdatedAt = $rows->max('updated_at');

        $upserts = $rows->map(static fn (Faculty $f): array => [
            'id' => (string) $f->id,
            'faculty_id' => (string) ($f->faculty_id_number ?? $f->id),
            'full_name' => (string) ($f->full_name ?: mb_trim("{$f->first_name} {$f->last_name}")),
            'email' => (string) ($f->email ?? ''),
            'department' => (string) ($f->department ?? ''),
            'position' => (string) ($f->position ?? ''),
            'status' => $f->status instanceof BackedEnum ? (string) $f->status->value : (string) ($f->status ?? 'active'),
            'updated_at' => $f->updated_at?->utc()->toIso8601String(),
        ])->values()->all();

        return [
            'upserts' => $upserts,
            'deleted_ids' => [],
            'has_more' => $hasMore,
            'max_updated_at' => $maxUpdatedAt instanceof Carbon ? $maxUpdatedAt : null,
        ];
    }

    /**
     * @return array{upserts: list<array<string, mixed>>, deleted_ids: list<string>, has_more: bool, max_updated_at: ?Carbon}
     */
    private function syncCourses(?Carbon $cutoff, int $limit): array
    {
        $query = Course::query()
            ->with('department:id,code,name')
            ->select(['id', 'code', 'title', 'department_id', 'updated_at']);

        if ($cutoff instanceof Carbon) {
            $query->where('updated_at', '>=', $cutoff)->orderBy('updated_at')->orderBy('id');
        } else {
            $query->orderBy('code')->orderBy('id');
        }

        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        if ($hasMore) {
            $rows = $rows->take($limit);
        }

        $maxUpdatedAt = $rows->max('updated_at');

        $upserts = $rows->map(static fn (Course $c): array => [
            'id' => (string) $c->id,
            'code' => (string) ($c->code ?? ''),
            'title' => (string) ($c->title ?? ''),
            'department' => (string) ($c->department?->code ?? $c->department?->name ?? ''),
            'updated_at' => $c->updated_at?->utc()->toIso8601String(),
        ])->values()->all();

        return [
            'upserts' => $upserts,
            'deleted_ids' => [],
            'has_more' => $hasMore,
            'max_updated_at' => $maxUpdatedAt instanceof Carbon ? $maxUpdatedAt : null,
        ];
    }

    private function parseSince(mixed $raw): ?Carbon
    {
        if (! is_string($raw) || mb_trim($raw) === '') {
            return null;
        }

        try {
            return Carbon::parse($raw)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<string>
     */
    private function allowedEntitiesFor(User $user): array
    {
        $role = $user->role;

        if (in_array($role, [
            UserRole::Developer,
            UserRole::SuperAdmin,
            UserRole::Admin,
            UserRole::President,
            UserRole::VicePresident,
        ], true) || ($role?->isAdministrative() ?? false) || in_array($role, [UserRole::Registrar, UserRole::AssistantRegistrar], true)) {
            return array_merge(self::SUPPORTED_ENTITIES, self::OPTIONAL_ENTITIES);
        }

        if ($role === UserRole::HRManager) {
            return ['faculty'];
        }

        if ($role?->isFinance() ?? false) {
            return ['students', 'enrollments', 'holds'];
        }

        if (in_array($role, [UserRole::StudentAffairsOfficer, UserRole::GuidanceCounselor], true)) {
            return ['students', 'holds', 'gate_logs'];
        }

        if ($role === UserRole::SecurityGuard) {
            return ['gate_logs'];
        }

        return [];
    }

    /**
     * @return list<string>
     */
    private function resolveEntities(mixed $raw): array
    {
        if (! is_string($raw) || mb_trim($raw) === '') {
            return self::SUPPORTED_ENTITIES;
        }

        $requested = array_values(array_unique(array_filter(array_map(
            static fn (string $part): string => mb_strtolower(mb_trim($part)),
            explode(',', $raw),
        ))));

        $allowed = array_values(array_intersect(
            $requested,
            array_merge(self::SUPPORTED_ENTITIES, self::OPTIONAL_ENTITIES),
        ));

        return $allowed !== [] ? $allowed : self::SUPPORTED_ENTITIES;
    }

    /**
     * @return array{upserts: list<array<string, mixed>>, deleted_ids: list<string>, has_more: bool, max_updated_at: ?Carbon}
     */
    private function syncHolds(?Carbon $cutoff, int $limit): array
    {
        if (! Schema::hasTable('student_holds')) {
            return ['upserts' => [], 'deleted_ids' => [], 'has_more' => false, 'max_updated_at' => null];
        }

        $query = StudentHold::query()
            ->with('student:id,student_id,first_name,last_name')
            ->select(['id', 'student_id', 'office', 'hold_type', 'severity', 'title', 'status', 'placed_at', 'released_at', 'updated_at']);

        if ($cutoff instanceof Carbon) {
            $query->where('updated_at', '>=', $cutoff)->orderBy('updated_at')->orderBy('id');
        } else {
            $query->orderByDesc('updated_at')->orderByDesc('id');
        }

        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        if ($hasMore) {
            $rows = $rows->take($limit);
        }

        $maxUpdatedAt = $rows->max('updated_at');

        $upserts = $rows->map(static fn (StudentHold $h): array => [
            'id' => (string) $h->id,
            'student_id' => (string) ($h->student?->student_id ?? $h->student_id),
            'student_name' => $h->student ? mb_trim("{$h->student->first_name} {$h->student->last_name}") : '',
            'office' => (string) $h->office,
            'hold_type' => (string) $h->hold_type,
            'severity' => (string) $h->severity,
            'title' => (string) $h->title,
            'status' => (string) $h->status,
            'updated_at' => $h->updated_at?->utc()->toIso8601String(),
        ])->values()->all();

        return [
            'upserts' => $upserts,
            'deleted_ids' => [],
            'has_more' => $hasMore,
            'max_updated_at' => $maxUpdatedAt instanceof Carbon ? $maxUpdatedAt : null,
        ];
    }

    /**
     * @return array{upserts: list<array<string, mixed>>, deleted_ids: list<string>, has_more: bool, max_updated_at: ?Carbon}
     */
    private function syncGateLogs(?Carbon $cutoff, int $limit): array
    {
        if (! Schema::hasTable('campus_gate_logs')) {
            return ['upserts' => [], 'deleted_ids' => [], 'has_more' => false, 'max_updated_at' => null];
        }

        $query = CampusGateLog::query()
            ->select(['id', 'student_number', 'student_name', 'direction', 'gate_label', 'status', 'scanned_at', 'updated_at']);

        if ($cutoff instanceof Carbon) {
            $query->where('updated_at', '>=', $cutoff)->orderBy('updated_at')->orderBy('id');
        } else {
            $query->orderByDesc('scanned_at')->orderByDesc('id');
        }

        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        if ($hasMore) {
            $rows = $rows->take($limit);
        }

        $maxUpdatedAt = $rows->max('updated_at');

        $upserts = $rows->map(static fn (CampusGateLog $g): array => [
            'id' => (string) $g->id,
            'student_id' => (string) $g->student_number,
            'student_name' => (string) ($g->student_name ?? ''),
            'direction' => (string) $g->direction,
            'gate_label' => (string) ($g->gate_label ?? ''),
            'status' => (string) $g->status,
            'scanned_at' => $g->scanned_at?->utc()->toIso8601String(),
            'updated_at' => $g->updated_at?->utc()->toIso8601String(),
        ])->values()->all();

        return [
            'upserts' => $upserts,
            'deleted_ids' => [],
            'has_more' => $hasMore,
            'max_updated_at' => $maxUpdatedAt instanceof Carbon ? $maxUpdatedAt : null,
        ];
    }
}
