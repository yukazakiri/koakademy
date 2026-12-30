<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ClassEnrollment;
use App\Models\GradeRelease;
use App\Models\GradeReleaseClearance;
use App\Models\GradeReleaseEvent;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentHold;
use App\Models\SubjectEnrollment;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Student-visible final grades are snapshots, never live draft values. */
final class GradeReleaseService
{
    /** @var array<int, Collection<string, GradeRelease>> */
    private array $releaseCache = [];

    /** @var array<int, Collection<string, GradeReleaseClearance>> */
    private array $clearanceCache = [];

    /** @var array<string, Collection<int, SubjectEnrollment>> */
    private array $subjectEnrollmentCache = [];

    /** @var array<int, bool> */
    private array $holdCache = [];

    /**
     * @return array{
     *     require_clearance: bool,
     *     require_publish: bool,
     *     allow_partial_publish: bool,
     *     enforce_grade_holds: bool,
     * }
     */
    public function config(): array
    {
        $raw = data_get(app(GeneralSettingsService::class)->getGlobalSettingsModel()?->more_configs, 'grade_release', []);
        $raw = is_array($raw) ? $raw : [];

        return [
            'require_clearance' => (bool) ($raw['require_clearance'] ?? false),
            'require_publish' => (bool) ($raw['require_publish'] ?? true),
            'allow_partial_publish' => (bool) ($raw['allow_partial_publish'] ?? true),
            'enforce_grade_holds' => (bool) ($raw['enforce_grade_holds'] ?? true),
        ];
    }

    public function requiresClearance(): bool
    {
        return $this->config()['require_clearance'];
    }

    public function requiresPublish(): bool
    {
        return $this->config()['require_publish'];
    }

    public function allowsPartialPublish(): bool
    {
        return $this->config()['allow_partial_publish'];
    }

    public function enforcesGradeHolds(): bool
    {
        return $this->config()['enforce_grade_holds'];
    }

    public function normalizeYear(string $year): string
    {
        if (preg_match('/^\s*(\d{4})\s*-\s*(\d{4})\s*$/', $year, $matches) === 1) {
            return "{$matches[1]} - {$matches[2]}";
        }

        return GeneralSettingsService::normalizeSchoolYear($year);
    }

    /** @return list<string> */
    public function yearVariants(string $year): array
    {
        if (preg_match('/^\s*(\d{4})\s*-\s*(\d{4})\s*$/', $year, $matches) === 1) {
            return [
                "{$matches[1]} - {$matches[2]}",
                "{$matches[1]}-{$matches[2]}",
                "{$matches[1]}- {$matches[2]}",
                "{$matches[1]} -{$matches[2]}",
            ];
        }

        $year = $this->normalizeYear($year);

        return array_values(array_unique([$year, str_replace(' ', '', $year)]));
    }

    public function isCurrentPeriod(string $year, int $semester): bool
    {
        $settings = app(GeneralSettingsService::class)->getGlobalSettingsModel();

        return $settings !== null
            && $this->normalizeYear($year) === $this->normalizeYear($settings->getSchoolYearString())
            && $semester === (int) $settings->semester;
    }

    public function clearanceApplies(string $year, int $semester): bool
    {
        $settings = app(GeneralSettingsService::class)->getGlobalSettingsModel();
        if (! $settings) {
            return true;
        }

        $year = $this->normalizeYear($year);
        $currentYear = $this->normalizeYear($settings->getSchoolYearString());
        if (preg_match('/^\d{4} - \d{4}$/', $year) !== 1 || $semester < 1 || $semester > 3
            || preg_match('/^\d{4} - \d{4}$/', $currentYear) !== 1 || (int) $settings->semester < 1 || (int) $settings->semester > 3) {
            return true;
        }

        return $year > $currentYear || ($year === $currentYear && $semester >= (int) $settings->semester);
    }

    /** @return array{subjects: array<string, array<string, mixed>>, classes: array<string, array<string, mixed>>} */
    public function snapshot(Student $student, string $year, int $semester, bool $lock = false): array
    {
        $years = $this->yearVariants($year);
        $subjects = SubjectEnrollment::withoutSchoolScope()->where('student_id', $student->id)
            ->whereIn('school_year', $years)->where('semester', $semester)->orderBy('id');

        if ($lock) {
            $subjects->lockForUpdate();
        }

        $subjectRows = $subjects->get();

        return [
            'subjects' => $subjectRows->mapWithKeys(fn (SubjectEnrollment $row): array => [(string) $row->id => [
                'grade' => $row->grade,
                'grade_symbol' => $row->grade_symbol,
                'grade_outcome' => $row->grade_outcome,
                'grade_quality_points' => $row->grade_quality_points,
                'remarks' => $row->remarks,
                'is_credited' => (bool) $row->is_credited,
            ]])->all(),
            'classes' => [],
        ];
    }

    /** @param array<string, array<string, array<string, mixed>>> $snapshot */
    public function missingCount(array $snapshot): int
    {
        return collect($snapshot['subjects'] ?? [])
            ->filter(fn (array $grade): bool => ! $this->hasRecordedGrade($grade))
            ->count();
    }

    /** @return array{release: GradeRelease, changed: bool, forced: bool, graded_count: int, total_count: int} */
    public function publish(Student $student, string $year, int $semester, User $actor, ?string $correctionReason = null, bool $force = false): array
    {
        $year = $this->normalizeYear($year);

        return DB::transaction(function () use ($student, $year, $semester, $actor, $correctionReason, $force): array {
            Student::withoutSchoolScope()->whereKey($student->id)->lockForUpdate()->firstOrFail();
            $snapshot = $this->snapshot($student, $year, $semester, true);
            $total = count($snapshot['subjects']);
            $missing = $this->missingCount($snapshot);
            $graded = $total - $missing;
            $existing = GradeRelease::query()->where('student_id', $student->id)->whereIn('school_year', $this->yearVariants($year))
                ->where('semester', $semester)->orderByDesc('updated_at')->orderByDesc('id')->lockForUpdate()->first();

            if ($existing && $existing->published_by !== null && $this->canonical($existing->snapshot['subjects'] ?? []) === $this->canonical($snapshot['subjects'] ?? [])) {
                return ['release' => $existing, 'changed' => false, 'forced' => false, 'graded_count' => $graded, 'total_count' => $total];
            }

            if ($total === 0) {
                throw ValidationException::withMessages(['period' => 'There are no enrolled subjects for this semester.']);
            }

            if ($graded === 0) {
                throw ValidationException::withMessages(['period' => 'Enter at least one final grade before publishing.']);
            }

            if ($missing > 0 && (! $force || ! $this->allowsPartialPublish())) {
                throw ValidationException::withMessages([
                    'period' => $this->allowsPartialPublish()
                        ? 'Enter a final result for every enrolled subject before publishing, or use Force Publish to release available grades.'
                        : 'Enter a final result for every enrolled subject before publishing. Partial force publishing is disabled in system settings.',
                ]);
            }

            if ($existing?->published_by !== null && blank($correctionReason)) {
                throw ValidationException::withMessages(['correction_reason' => 'Explain why the published grades are being changed.']);
            }

            $isForced = $force && $missing > 0;
            $release = $existing ?? new GradeRelease(['student_id' => $student->id, 'school_year' => $year, 'semester' => $semester]);
            $notificationState = $this->canViewPeriod($student, $year, $semester) ? 'pending' : 'deferred';
            $release->fill([
                'snapshot' => $snapshot,
                'revision' => $existing && $existing->published_by !== null ? $existing->revision + 1 : 1,
                'published_by' => $actor->id,
                'published_at' => now(),
                'notification_status' => ['mail' => $notificationState, 'database' => $notificationState, 'warnings' => []],
            ])->save();

            GradeReleaseEvent::query()->create([
                'student_id' => $student->id, 'school_year' => $year, 'semester' => $semester,
                'event' => 'published', 'actor_id' => $actor->id,
                'details' => [
                    'revision' => $release->revision,
                    'correction_reason' => $correctionReason,
                    'forced' => $isForced,
                    'graded_count' => $graded,
                    'total_count' => $total,
                    'missing_count' => $missing,
                    'snapshot' => $snapshot,
                ],
            ]);

            activity('grade_release')
                ->performedOn($student)
                ->causedBy($actor)
                ->event($isForced ? 'grades_force_published' : 'grades_published')
                ->withProperties([
                    'school_year' => $year,
                    'semester' => $semester,
                    'revision' => $release->revision,
                    'forced' => $isForced,
                    'graded_count' => $graded,
                    'total_count' => $total,
                    'missing_count' => $missing,
                    'correction_reason' => $correctionReason,
                ])
                ->log(
                    ($isForced
                        ? "Force-published grades ({$graded}/{$total} subjects, rev {$release->revision})"
                        : "Published grades ({$graded}/{$total} subjects, rev {$release->revision})")
                    ." for SY {$year}, Sem {$semester}"
                    .(filled($correctionReason) ? " — Reason: {$correctionReason}" : '')
                    .'.'
                );

            unset($this->releaseCache[$student->id]);
            $this->subjectEnrollmentCache = [];

            return ['release' => $release, 'changed' => true, 'forced' => $isForced, 'graded_count' => $graded, 'total_count' => $total];
        });
    }

    public function unpublish(Student $student, string $year, int $semester, User $actor, string $reason): GradeRelease
    {
        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'Explain why this grade release is being retracted.']);
        }

        $year = $this->normalizeYear($year);

        return DB::transaction(function () use ($student, $year, $semester, $actor, $reason): GradeRelease {
            Student::withoutSchoolScope()->whereKey($student->id)->lockForUpdate()->firstOrFail();
            $release = GradeRelease::query()->where('student_id', $student->id)
                ->whereIn('school_year', $this->yearVariants($year))
                ->where('semester', $semester)
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if (! $release instanceof GradeRelease) {
                throw ValidationException::withMessages(['period' => 'No published grade release exists for this semester.']);
            }

            GradeReleaseEvent::query()->create([
                'student_id' => $student->id,
                'school_year' => $year,
                'semester' => $semester,
                'event' => 'unpublished',
                'actor_id' => $actor->id,
                'details' => [
                    'revision' => $release->revision,
                    'reason' => mb_trim($reason),
                    'previous_snapshot' => $release->snapshot,
                ],
            ]);

            activity('grade_release')
                ->performedOn($student)
                ->causedBy($actor)
                ->event('grades_unpublished')
                ->withProperties([
                    'school_year' => $year,
                    'semester' => $semester,
                    'revision' => $release->revision,
                    'reason' => mb_trim($reason),
                ])
                ->log("Retracted published grades (rev {$release->revision}) for SY {$year}, Sem {$semester} — Reason: ".mb_trim($reason).'.');

            $release->delete();

            unset($this->releaseCache[$student->id]);
            $this->subjectEnrollmentCache = [];

            return $release;
        });
    }

    public function updateClearance(Student $student, string $year, int $semester, bool $cleared, ?string $remarks, User $actor): GradeReleaseClearance
    {
        $year = $this->normalizeYear($year);

        return DB::transaction(function () use ($student, $year, $semester, $cleared, $remarks, $actor): GradeReleaseClearance {
            Student::withoutSchoolScope()->whereKey($student->id)->lockForUpdate()->firstOrFail();
            $clearance = GradeReleaseClearance::query()->where('student_id', $student->id)
                ->whereIn('school_year', $this->yearVariants($year))->where('semester', $semester)
                ->orderByDesc('updated_at')->orderByDesc('id')->lockForUpdate()->first()
                ?? new GradeReleaseClearance(['student_id' => $student->id, 'school_year' => $year, 'semester' => $semester]);
            $before = $clearance->only(['is_cleared', 'cleared_by', 'cleared_at']);
            $remarksChanged = $clearance->remarks !== $remarks;
            $clearance->fill([
                'is_cleared' => $cleared, 'remarks' => $remarks,
                'cleared_by' => $cleared ? $actor->id : null, 'cleared_at' => $cleared ? now() : null,
                'updated_by' => $actor->id,
            ])->save();
            GradeReleaseEvent::query()->create([
                'student_id' => $student->id, 'school_year' => $year, 'semester' => $semester,
                'event' => $cleared ? 'clearance_granted' : 'clearance_revoked', 'actor_id' => $actor->id,
                'details' => ['remarks' => $remarks],
            ]);

            activity('grade_release')
                ->performedOn($student)
                ->causedBy($actor)
                ->event($cleared ? 'grade_clearance_granted' : 'grade_clearance_revoked')
                ->withProperties([
                    'school_year' => $year,
                    'semester' => $semester,
                    'is_cleared' => $cleared,
                    'remarks_changed' => $remarksChanged,
                ])
                ->withChanges([
                    'old' => $before,
                    'attributes' => $clearance->only(['is_cleared', 'cleared_by', 'cleared_at']),
                ])
                ->log(
                    ($cleared ? 'Approved grade-release clearance' : 'Revoked grade-release clearance')
                    ." for SY {$year}, Sem {$semester}."
                );

            unset($this->clearanceCache[$student->id]);

            return $clearance;
        });
    }

    /**
     * Batch-load grade releases for a list of students into the per-request cache.
     *
     * @param  list<int>  $studentIds
     */
    public function primeReleases(array $studentIds): void
    {
        $missing = array_values(array_unique(array_filter(
            array_map(intval(...), $studentIds),
            fn (int $id): bool => $id > 0 && ! array_key_exists($id, $this->releaseCache),
        )));

        if ($missing === []) {
            return;
        }

        foreach ($missing as $studentId) {
            $this->releaseCache[$studentId] = collect();
        }

        foreach (array_chunk($missing, 500) as $chunk) {
            $grouped = GradeRelease::query()
                ->whereIn('student_id', $chunk)
                ->get()
                ->groupBy('student_id');

            foreach ($grouped as $studentId => $rows) {
                $this->releaseCache[(int) $studentId] = $rows
                    ->sortBy(fn (GradeRelease $row): string => ($row->updated_at?->format('Y-m-d H:i:s.u') ?? '').sprintf('%020d', $row->id))
                    ->keyBy(fn (GradeRelease $release): string => $this->key($release->school_year, $release->semester));
            }
        }
    }

    /** @return Collection<string, GradeRelease> */
    public function releases(Student $student): Collection
    {
        return $this->releaseCache[$student->id] ??= GradeRelease::query()->where('student_id', $student->id)->get()
            ->sortBy(fn (GradeRelease $row): string => ($row->updated_at?->format('Y-m-d H:i:s.u') ?? '').sprintf('%020d', $row->id))
            ->keyBy(fn (GradeRelease $release): string => $this->key($release->school_year, $release->semester));
    }

    /** @return list<array<string, mixed>> */
    public function periods(Student $student): array
    {
        $subjectLabels = SubjectEnrollment::withoutSchoolScope()->where('student_id', $student->id)->with(['subject' => fn ($query) => $query->withoutSchoolScope()])->get()
            ->mapWithKeys(fn (SubjectEnrollment $row): array => [(string) $row->id => $row->subject?->code ?? $row->external_subject_code ?? 'Subject #'.$row->id]);
        $periods = [];
        $add = function (?string $year, int|string|null $semester) use (&$periods): void {
            if (! $year || preg_match('/^\s*\d{4}\s*-\s*\d{4}\s*$/', $year) !== 1 || (int) $semester < 1 || (int) $semester > 3) {
                return;
            }
            $year = $this->normalizeYear($year);
            $periods[$this->key($year, $semester)] = ['school_year' => $year, 'semester' => (int) $semester];
        };

        $settings = app(GeneralSettingsService::class)->getGlobalSettingsModel();
        $add($settings?->getSchoolYearString(), $settings?->semester);
        StudentEnrollment::withoutSchoolScope()->where('student_id', $student->id)->get(['school_year', 'semester'])->each(fn ($row) => $add($row->school_year, $row->semester));
        SubjectEnrollment::withoutSchoolScope()->where('student_id', $student->id)->get(['school_year', 'semester'])->each(fn ($row) => $add($row->school_year, $row->semester));
        $clearances = GradeReleaseClearance::query()->where('student_id', $student->id)->with('clearedBy:id,name')->get()->keyBy(fn ($row): string => $this->key($row->school_year, $row->semester));
        $releases = $this->releases($student);
        $clearances->each(fn ($row) => $add($row->school_year, $row->semester));
        $releases->each(fn ($row) => $add($row->school_year, $row->semester));
        krsort($periods);
        $eventsByPeriod = GradeReleaseEvent::query()->where('student_id', $student->id)->orderByDesc('id')->get()
            ->groupBy(fn (GradeReleaseEvent $event): string => $this->key($event->school_year, $event->semester));
        $actors = User::query()->whereIn('id', $eventsByPeriod->flatten()->pluck('actor_id')->filter()->unique())->pluck('name', 'id');

        return collect($periods)->map(function (array $period, string $key) use ($student, $clearances, $releases, $eventsByPeriod, $actors, $subjectLabels): array {
            $clearance = $clearances->get($key);
            $release = $releases->get($key);
            $snapshot = $this->snapshot($student, $period['school_year'], $period['semester']);
            $total = count($snapshot['subjects']);
            $missing = $this->missingCount($snapshot);
            $graded = $total - $missing;
            $missingItems = collect($snapshot['subjects'])->filter(fn (array $grade): bool => ! $this->hasRecordedGrade($grade))
                ->map(fn (array $grade, int|string $id): string => 'Subject: '.$subjectLabels->get($id, '#'.$id))
                ->values()->all();
            $events = $eventsByPeriod->get($key, collect())->take(10);
            $requiresPublish = $this->requiresPublish();
            $allowsPartialPublish = $this->allowsPartialPublish();
            $hasChanges = $requiresPublish && $release
                ? $release->published_by === null || $this->canonical($release->snapshot['subjects'] ?? []) !== $this->canonical($snapshot['subjects'] ?? [])
                : false;
            $canViewPeriod = $this->canViewPeriod($student, $period['school_year'], $period['semester']);
            $publishedSubjects = collect($release?->snapshot['subjects'] ?? []);
            $publishedGradedCount = ! $requiresPublish
                ? $graded
                : ($release === null
                    ? 0
                    : $publishedSubjects->filter(function (array $entry, int|string $id) use ($release, $snapshot): bool {
                        if (! $this->hasRecordedGrade($entry)) {
                            return false;
                        }

                        if ($release->published_by === null) {
                            $live = $snapshot['subjects'][(string) $id] ?? null;

                            return is_array($live) && $this->hasRecordedGrade($live);
                        }

                        return true;
                    })->count());
            $isPartialRelease = $requiresPublish && $release !== null && $publishedSubjects->isNotEmpty() && $publishedGradedCount < $publishedSubjects->count();
            $blockedByHold = $this->hasGradeReleaseHold($student);
            $pendingChanges = $requiresPublish && $release !== null && $hasChanges
                ? $this->buildPendingChanges($release, $snapshot['subjects'], $subjectLabels)
                : [];

            return [
                ...$period,
                'is_current' => $this->isCurrentPeriod($period['school_year'], $period['semester']),
                'direct_visibility' => ! $requiresPublish,
                'allow_partial_publish' => $allowsPartialPublish,
                'clearance_required' => $this->requiresClearance() && $this->clearanceApplies($period['school_year'], $period['semester']),
                'blocked_by_hold' => $blockedByHold,
                'clearance' => $clearance ? [
                    'is_cleared' => $clearance->is_cleared, 'remarks' => $clearance->remarks,
                    'cleared_by' => $clearance->clearedBy?->name, 'cleared_at' => $clearance->cleared_at?->toIso8601String(),
                ] : null,
                'total' => $total, 'graded' => $graded, 'missing' => $missing, 'missing_items' => $missingItems,
                'published_at' => $release?->published_at?->toIso8601String(),
                'revision' => $release?->revision,
                'needs_correction_reason' => $release !== null && $release->published_by !== null,
                'has_changes' => $hasChanges,
                'pending_changes' => $pendingChanges,
                'is_legacy_baseline' => $release !== null && $release->published_by === null,
                'is_partial_release' => $isPartialRelease,
                'published_graded_count' => $publishedGradedCount,
                'student_can_view' => ($requiresPublish ? $release !== null : true) && $publishedGradedCount > 0 && $canViewPeriod,
                'can_force_publish' => $requiresPublish && $allowsPartialPublish && $total > 0 && $missing > 0 && $graded > 0 && (! $release || $hasChanges),
                'notification_status' => $release?->notification_status,
                'events' => $events->map(fn (GradeReleaseEvent $event): array => [
                    'id' => $event->id, 'event' => $event->event, 'actor' => $actors->get($event->actor_id),
                    'at' => $event->created_at?->toIso8601String(),
                    'revision' => $event->details['revision'] ?? null,
                    'reason' => $event->details['correction_reason'] ?? $event->details['reason'] ?? $event->details['remarks'] ?? null,
                    'forced' => (bool) ($event->details['forced'] ?? false),
                    'graded_count' => $event->details['graded_count'] ?? null,
                    'total_count' => $event->details['total_count'] ?? null,
                ])->all(),
            ];
        })->values()->all();
    }

    public function isClearedForPeriod(Student $student, string $year, int $semester): ?bool
    {
        $normalized = $this->normalizeYear($year);
        if (preg_match('/^\d{4} - \d{4}$/', $normalized) !== 1 || $semester < 1 || $semester > 3) {
            return null;
        }

        $clearance = $this->clearanceCache[$student->id] ??= GradeReleaseClearance::query()
            ->where('student_id', $student->id)->get()
            ->sortBy(fn (GradeReleaseClearance $row): string => ($row->updated_at?->format('Y-m-d H:i:s.u') ?? '').sprintf('%020d', $row->id))
            ->keyBy(fn (GradeReleaseClearance $row): string => $this->key($row->school_year, $row->semester));

        return $clearance->get($this->key($normalized, $semester))?->is_cleared;
    }

    public function hasGradeReleaseHold(Student $student): bool
    {
        if (! $this->enforcesGradeHolds()) {
            return false;
        }

        if (array_key_exists($student->id, $this->holdCache)) {
            return $this->holdCache[$student->id];
        }

        if (! Schema::hasTable('student_holds')) {
            return $this->holdCache[$student->id] = false;
        }

        return $this->holdCache[$student->id] = StudentHold::withoutSchoolScope()
            ->where('student_id', $student->id)
            ->blockingGradeRelease()
            ->exists();
    }

    public function canViewPeriod(Student $student, ?string $year, int|string|null $semester): bool
    {
        if ($this->hasGradeReleaseHold($student)) {
            return false;
        }

        if (! $this->requiresClearance()) {
            return true;
        }

        $normalized = $this->normalizeYear((string) $year);
        $term = (int) $semester;
        if (preg_match('/^\d{4} - \d{4}$/', $normalized) !== 1 || $term < 1 || $term > 3) {
            return false;
        }

        return $this->isClearedForPeriod($student, $normalized, $term) === true
            || ! $this->clearanceApplies($normalized, $term);
    }

    public function canViewPeriodFresh(Student $student, ?string $year, int|string|null $semester): bool
    {
        unset($this->clearanceCache[$student->id], $this->holdCache[$student->id]);

        return $this->canViewPeriod($student, $year, $semester);
    }

    public function key(?string $year, int|string|null $semester): string
    {
        return $this->normalizeYear((string) $year).'|'.(int) $semester;
    }

    /** @param Collection<string, GradeRelease> $releases @return array<string, mixed>|null */
    public function publishedSubject(SubjectEnrollment $enrollment, Collection $releases, ?Student $student = null): ?array
    {
        $student ??= $enrollment->relationLoaded('student') ? $enrollment->student : Student::withoutSchoolScope()->find($enrollment->student_id);
        if (! $student instanceof Student || (int) $student->id !== (int) $enrollment->student_id || ! $this->canViewPeriod($student, $enrollment->school_year, $enrollment->semester)) {
            return null;
        }

        if (! $this->requiresPublish()) {
            if ($enrollment->grade === null && $enrollment->grade_symbol === null && ! (bool) $enrollment->is_credited) {
                return null;
            }

            return [
                'grade' => $enrollment->grade,
                'grade_symbol' => $enrollment->grade_symbol,
                'grade_outcome' => $enrollment->grade_outcome,
                'grade_quality_points' => $enrollment->grade_quality_points,
                'remarks' => $enrollment->remarks,
                'is_credited' => (bool) $enrollment->is_credited,
            ];
        }

        $release = $releases->get($this->key($enrollment->school_year, $enrollment->semester));

        $published = $release?->snapshot['subjects'][(string) $enrollment->id] ?? null;
        if ($published === null) {
            return null;
        }

        if (! $this->hasRecordedGrade($published) && ! ($published['is_credited'] ?? false)) {
            return null;
        }

        if ($release?->published_by === null && $enrollment->grade === null && $enrollment->grade_symbol === null) {
            return null;
        }

        return $published;
    }

    /**
     * Describe exactly what the student currently sees for a subject enrollment
     * and why a live admin-entered grade is visible, hidden, or out of date.
     *
     * @param  Collection<string, GradeRelease>  $releases
     * @return array{
     *     state: string,
     *     is_visible_to_student: bool,
     *     student_grade: float|string|null,
     *     student_grade_symbol: string|null,
     *     student_grade_outcome: string|null,
     *     student_remarks: string|null,
     *     reason: string,
     *     period_school_year: string|null,
     *     period_semester: int|null,
     *     is_legacy_baseline: bool,
     * }
     */
    public function subjectVisibility(SubjectEnrollment $enrollment, Collection $releases, Student $student): array
    {
        $periodYear = filled($enrollment->school_year) ? $this->normalizeYear((string) $enrollment->school_year) : null;
        $periodSemester = $enrollment->semester !== null ? (int) $enrollment->semester : null;
        $release = $periodYear !== null && $periodSemester !== null
            ? $releases->get($this->key($periodYear, $periodSemester))
            : null;
        $isLegacyBaseline = $release !== null && $release->published_by === null;
        $snapshotEntry = $release?->snapshot['subjects'][(string) $enrollment->id] ?? null;
        $snapshotHasGrade = is_array($snapshotEntry) && ($this->hasRecordedGrade($snapshotEntry) || (bool) ($snapshotEntry['is_credited'] ?? false));
        $requiresPublish = $this->requiresPublish();
        $hasLiveGrade = $enrollment->grade !== null || $enrollment->grade_symbol !== null || (bool) $enrollment->is_credited;
        $hasHold = $this->hasGradeReleaseHold($student);
        $canViewPeriod = $this->canViewPeriod($student, $enrollment->school_year, $enrollment->semester);
        $published = $this->publishedSubject($enrollment, $releases, $student);

        $studentGrade = null;
        if ($published !== null) {
            $studentGrade = $published['grade_symbol']
                ?? (is_numeric($published['grade'] ?? null) ? (float) $published['grade'] : ($published['grade'] ?? null));
        }

        if (! $requiresPublish) {
            if (! $hasLiveGrade) {
                $state = 'no_grade';
                $reason = 'No admin grade recorded yet. Student sees this subject as In Progress.';
            } elseif ($hasHold) {
                $state = 'blocked_by_hold';
                $reason = 'Admin grade recorded, but hidden because the student has an active hold blocking grade release.';
            } elseif (! $canViewPeriod) {
                $state = 'awaiting_clearance';
                $reason = 'Admin grade recorded, and hidden until student clearance is approved for this semester.';
            } else {
                $state = 'visible';
                $reason = 'Directly visible to student once clearance is approved (manual publish is disabled in System Settings).';
            }

            return [
                'state' => $state,
                'is_visible_to_student' => $published !== null,
                'student_grade' => $studentGrade,
                'student_grade_symbol' => $published['grade_symbol'] ?? null,
                'student_grade_outcome' => $published['grade_outcome'] ?? null,
                'student_remarks' => $published['remarks'] ?? null,
                'reason' => $reason,
                'period_school_year' => $periodYear,
                'period_semester' => $periodSemester,
                'is_legacy_baseline' => false,
            ];
        }

        $liveMatchesSnapshot = is_array($snapshotEntry)
            && $this->normalizeComparableGrade($enrollment->grade) === $this->normalizeComparableGrade($snapshotEntry['grade'] ?? null)
            && ($enrollment->grade_symbol ?? null) === ($snapshotEntry['grade_symbol'] ?? null)
            && ($enrollment->grade_outcome ?? null) === ($snapshotEntry['grade_outcome'] ?? null);

        if ($published !== null) {
            if (! $liveMatchesSnapshot) {
                $state = 'modified';
                $reason = $studentGrade !== null
                    ? "Admin edited this grade after publishing. Student still sees {$studentGrade} until republished."
                    : 'Admin edited this record after publishing. Republish to update what the student sees.';
            } else {
                $state = 'visible';
                $reason = $isLegacyBaseline
                    ? 'Visible to student from legacy baseline release.'
                    : 'Published and visible to student.';
            }
        } elseif ($snapshotHasGrade && $hasHold && (! $isLegacyBaseline || $hasLiveGrade)) {
            $state = 'blocked_by_hold';
            $reason = $liveMatchesSnapshot
                ? 'Posted by admin, but hidden because the student has an active hold blocking grade release.'
                : 'Posted (with unpublished edits), and hidden because the student has an active hold blocking grade release.';
        } elseif ($snapshotHasGrade && ! $canViewPeriod && (! $isLegacyBaseline || $hasLiveGrade)) {
            $state = 'awaiting_clearance';
            $reason = $liveMatchesSnapshot
                ? 'Posted by admin, but hidden until student clearance is granted for this semester.'
                : 'Posted (with unpublished edits), and hidden until student clearance is granted for this semester.';
        } elseif ($hasLiveGrade) {
            $state = 'draft';
            $reason = $release !== null
                ? 'Grade entered by admin after the last publish. Republish this semester so the student can see it.'
                : 'Grade entered by admin as draft. Publish (or force publish) this semester so the student can see it.';
        } else {
            $state = 'no_grade';
            $reason = 'No admin grade recorded yet. Student sees this subject as In Progress.';
        }

        return [
            'state' => $state,
            'is_visible_to_student' => $published !== null,
            'student_grade' => $studentGrade,
            'student_grade_symbol' => $published['grade_symbol'] ?? null,
            'student_grade_outcome' => $published['grade_outcome'] ?? null,
            'student_remarks' => $published['remarks'] ?? null,
            'reason' => $reason,
            'period_school_year' => $periodYear,
            'period_semester' => $periodSemester,
            'is_legacy_baseline' => $isLegacyBaseline,
        ];
    }

    /**
     * Return an in-memory copy containing only the student's posted, visible
     * result. Never persist this copy; staff calculations still use live data.
     *
     * @param  Collection<string, GradeRelease>  $releases
     */
    public function studentVisibleSubject(SubjectEnrollment $enrollment, Collection $releases, Student $student): SubjectEnrollment
    {
        $visible = $this->publishedSubject($enrollment, $releases, $student);
        $copy = $enrollment->replicate();
        $copy->id = $enrollment->id;
        $copy->grade = $visible['grade'] ?? null;
        $copy->grade_symbol = $visible['grade_symbol'] ?? null;
        $copy->grade_outcome = $visible['grade_outcome'] ?? null;
        $copy->grade_quality_points = $visible['grade_quality_points'] ?? null;
        $copy->remarks = $visible['remarks'] ?? null;
        $copy->is_credited = $visible['is_credited'] ?? false;

        return $copy;
    }

    /** @param Collection<string, GradeRelease> $releases @return array<string, mixed>|null */
    public function publishedClass(ClassEnrollment $enrollment, Collection $releases, ?Student $student = null): ?array
    {
        $class = $enrollment->relationLoaded('class')
            ? $enrollment->class
            : \App\Models\Classes::withoutSchoolScope()->find($enrollment->class_id);
        if (! $class) {
            return null;
        }
        $student ??= $enrollment->relationLoaded('student') ? $enrollment->student : Student::withoutSchoolScope()->find($enrollment->student_id);
        if (! $student instanceof Student || (int) $student->id !== (int) $enrollment->student_id || ! $this->canViewPeriod($student, $class->school_year, $class->semester)) {
            return null;
        }
        $periodKey = $this->key($class->school_year, $class->semester);
        $requiresPublish = $this->requiresPublish();
        $release = $releases->get($periodKey);
        if ($requiresPublish && ! $release instanceof GradeRelease) {
            return null;
        }

        $cacheKey = "{$student->id}|".($release?->id ?? 0).'|'.($release?->revision ?? 0)."|{$periodKey}|".($requiresPublish ? '1' : '0');
        $periodSubjects = $this->subjectEnrollmentCache[$cacheKey] ??= SubjectEnrollment::withoutSchoolScope()
            ->where('student_id', $student->id)
            ->whereIn('school_year', $this->yearVariants((string) $class->school_year))
            ->where('semester', (int) $class->semester)
            ->with(['subject' => fn ($query) => $query->withoutSchoolScope()])
            ->orderByDesc('id')
            ->get();

        $matching = $periodSubjects->first(
            fn (SubjectEnrollment $row): bool => $row->class_id !== null && (int) $row->class_id === (int) $enrollment->class_id,
        );

        $classSubjectIds = array_values(array_unique(array_filter(array_map(
            intval(...),
            array_merge(
                $class->subject_id !== null ? [$class->subject_id] : [],
                is_array($class->subject_ids) ? $class->subject_ids : [],
            ),
        ), static fn (int $id): bool => $id > 0)));

        if (! $matching && $classSubjectIds !== []) {
            $matching = $periodSubjects->first(
                fn (SubjectEnrollment $row): bool => $row->subject_id !== null && in_array((int) $row->subject_id, $classSubjectIds, true),
            );
        }

        if (! $matching && filled($class->subject_code)) {
            $codes = collect(explode(',', (string) $class->subject_code))
                ->map(fn (string $code): string => mb_strtoupper(mb_trim($code)))
                ->filter()
                ->all();
            if ($codes !== []) {
                $matching = $periodSubjects->first(function (SubjectEnrollment $row) use ($codes): bool {
                    $code = mb_strtoupper(mb_trim((string) ($row->subject?->code ?? $row->external_subject_code ?? '')));

                    return $code !== '' && in_array($code, $codes, true);
                });
            }
        }

        if (! $matching instanceof SubjectEnrollment) {
            return null;
        }

        $published = $this->publishedSubject($matching, $releases, $student);
        if ($published === null || (($published['grade'] ?? null) === null && ($published['grade_symbol'] ?? null) === null)) {
            return null;
        }

        return [
            'finals_grade' => $published['grade'] ?? null,
            'total_average' => $published['grade'] ?? null,
            'grade_symbol' => $published['grade_symbol'] ?? null,
            'grade_outcome' => $published['grade_outcome'] ?? null,
            'grade_quality_points' => $published['grade_quality_points'] ?? null,
            'grading_components' => null,
        ];
    }

    /**
     * Build a concise before/after diff between the last published snapshot
     * and the current live admin subject grades for a semester.
     *
     * @param  array<string, array<string, mixed>>  $liveSubjects
     * @param  Collection<string, string>  $subjectLabels
     * @return list<array{subject_enrollment_id: int, label: string, old_grade: string|null, new_grade: string|null, change_type: string}>
     */
    private function buildPendingChanges(GradeRelease $release, array $liveSubjects, Collection $subjectLabels): array
    {
        $publishedSubjects = is_array($release->snapshot['subjects'] ?? null) ? $release->snapshot['subjects'] : [];
        $allIds = array_values(array_unique(array_merge(array_keys($publishedSubjects), array_keys($liveSubjects))));
        $changes = [];

        foreach ($allIds as $id) {
            $oldEntry = is_array($publishedSubjects[$id] ?? null) ? $publishedSubjects[$id] : null;
            $newEntry = is_array($liveSubjects[$id] ?? null) ? $liveSubjects[$id] : null;

            $oldGrade = $oldEntry ? $this->formatSnapshotGrade($oldEntry) : null;
            $newGrade = $newEntry ? $this->formatSnapshotGrade($newEntry) : null;
            $oldComp = $oldEntry ? $this->normalizeComparableGrade($oldEntry['grade'] ?? null) : null;
            $newComp = $newEntry ? $this->normalizeComparableGrade($newEntry['grade'] ?? null) : null;
            $oldSym = $oldEntry['grade_symbol'] ?? null;
            $newSym = $newEntry['grade_symbol'] ?? null;
            $oldRemarks = $oldEntry['remarks'] ?? null;
            $newRemarks = $newEntry['remarks'] ?? null;

            if ($oldComp === $newComp && $oldSym === $newSym && $oldRemarks === $newRemarks) {
                continue;
            }

            $changeType = match (true) {
                $oldGrade === null && $newGrade !== null => 'added',
                $oldGrade !== null && $newGrade === null => 'removed',
                default => 'changed',
            };

            $changes[] = [
                'subject_enrollment_id' => (int) $id,
                'label' => $subjectLabels->get((string) $id, 'Subject #'.$id),
                'old_grade' => $oldGrade,
                'new_grade' => $newGrade,
                'change_type' => $changeType,
            ];
        }

        return $changes;
    }

    /** @param array<string, mixed> $entry */
    private function formatSnapshotGrade(array $entry): ?string
    {
        if (filled($entry['grade_symbol'] ?? null)) {
            return (string) $entry['grade_symbol'];
        }

        if (($entry['grade'] ?? null) !== null && $entry['grade'] !== '') {
            return is_numeric($entry['grade']) ? (string) ((float) $entry['grade']) : (string) $entry['grade'];
        }

        return null;
    }

    /** @param array<string, mixed> $grade */
    private function hasRecordedGrade(array $grade): bool
    {
        return ($grade['grade'] ?? null) !== null || ($grade['grade_symbol'] ?? null) !== null;
    }

    private function normalizeComparableGrade(mixed $grade): ?string
    {
        if ($grade === null || $grade === '') {
            return null;
        }

        if (is_numeric($grade)) {
            return number_format((float) $grade, 4, '.', '');
        }

        return mb_trim((string) $grade);
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private function canonical(array $value): array
    {
        ksort($value);

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonical($item);
            }
        }

        return $value;
    }
}
