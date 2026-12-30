<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Schedule;
use App\Models\User;
use App\Services\Audit\AuditAccess;
use App\Services\Audit\AuditChanges;
use App\Services\Audit\AuditEventContext;
use App\Services\Audit\AuditInvestigationAccess;
use Carbon\Carbon;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class AdministratorAuditLogController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $this->extractFilters($request);

        $scopedBase = $this->scopedBaseQuery();
        $logsQuery = $this->applyFilters(clone $scopedBase, $filters)
            ->with(['causer'])
            ->latest('id');

        $logs = $logsQuery
            ->paginate(30)
            ->withQueryString();

        $logs->through(fn (Activity $activity): array => $this->present($activity));

        $totalCount = (clone $scopedBase)->count();
        $filteredCount = $logs->total();
        $uniqueActors = (clone $scopedBase)
            ->whereNotNull('causer_id')
            ->distinct('causer_id')
            ->count('causer_id');

        $actionBreakdown = (clone $scopedBase)
            ->selectRaw('event, COUNT(*) as count')
            ->whereNotNull('event')
            ->groupBy('event')
            ->orderByDesc('count')
            ->get()
            ->map(fn ($row): array => [
                'event' => $row->event,
                'count' => (int) $row->count,
            ])
            ->values()
            ->all();

        $trendQuery = (clone $scopedBase)
            ->selectRaw('DATE(created_at) as date, COUNT(*) as count');
        $this->applyDateBounds($trendQuery, $filters);

        $activityTrend = $trendQuery
            ->groupBy('date')
            ->orderBy('date')
            ->get()
            ->map(fn ($row): array => [
                'date' => $row->date,
                'count' => (int) $row->count,
            ])
            ->values()
            ->all();

        $logNames = (clone $scopedBase)
            ->whereNotNull('log_name')
            ->distinct()
            ->orderBy('log_name')
            ->pluck('log_name')
            ->values()
            ->all();

        $subjectTypes = (clone $scopedBase)
            ->whereNotNull('subject_type')
            ->distinct()
            ->orderBy('subject_type')
            ->pluck('subject_type')
            ->map(fn (string $type): array => [
                'value' => $type,
                'label' => class_basename($type),
            ])
            ->values()
            ->all();

        $causerIds = (clone $scopedBase)
            ->whereNotNull('causer_id')
            ->distinct()
            ->pluck('causer_id');

        $causers = User::query()
            ->whereIn('id', $causerIds)
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'avatar_url'])
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'avatar' => $user->avatar_url,
            ])
            ->values()
            ->all();

        $analytics = [
            'total' => $totalCount,
            'filtered' => $filteredCount,
            'unique_actors' => $uniqueActors,
            'action_breakdown' => $actionBreakdown,
            'trend' => $activityTrend,
            'last_updated_at' => format_timestamp_now(),
        ];

        /** @var User $actor */
        $actor = $request->user();
        AuditInvestigationAccess::record($actor, 'audit_logs_queried', $filters, returnedCount: $logs->count(), matchCount: $filteredCount);

        return Inertia::render('administrators/audit-logs/index', [
            'user' => $this->getUserProps(),
            'logs' => $logs,
            'filters' => [
                'search' => $filters['search'],
                'event' => $filters['event'],
                'log_name' => $filters['log_name'],
                'subject_type' => $filters['subject_type'],
                'subject_id' => $filters['subject_id'],
                'class_id' => $filters['class_id'],
                'request_id' => $filters['request_id'],
                'causer_id' => $filters['causer_id'],
                'range' => $filters['range'],
                'from' => $filters['from'],
                'to' => $filters['to'],
            ],
            'options' => [
                'events' => (clone $scopedBase)->whereNotNull('event')->distinct()->orderBy('event')->pluck('event')->all(),
                'log_names' => $logNames,
                'subject_types' => $subjectTypes,
                'causers' => $causers,
                'ranges' => [
                    ['value' => '7d', 'label' => 'Last 7 days'],
                    ['value' => '30d', 'label' => 'Last 30 days'],
                    ['value' => '90d', 'label' => 'Last 90 days'],
                    ['value' => 'all', 'label' => 'All time'],
                ],
            ],
            'analytics' => $analytics,
        ]);
    }

    public function apiIndex(Request $request): JsonResponse
    {
        $filters = $this->extractFilters($request);
        $logs = $this->applyFilters($this->scopedBaseQuery(), $filters)
            ->with('causer')
            ->latest('id')
            ->paginate(30)
            ->withQueryString()
            ->through(fn (Activity $activity): array => $this->present($activity));

        /** @var User $actor */
        $actor = $request->user();
        AuditInvestigationAccess::record($actor, 'audit_logs_queried', $filters, returnedCount: $logs->count(), matchCount: $logs->total());

        return response()->json($logs)->header('Cache-Control', 'no-store');
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = $this->extractFilters($request);

        $query = $this->applyFilters($this->scopedBaseQuery(), $filters)
            ->with(['causer'])
            ->latest('id');

        // Freeze the evidence boundary before recording the export itself.
        $upperId = (int) ((clone $query)->reorder()->max('id') ?? 0);
        $query->where('id', '<=', $upperId);
        /** @var User $actor */
        $actor = $request->user();
        AuditInvestigationAccess::record($actor, 'audit_export_requested', $filters, upperId: $upperId);

        $filename = sprintf('audit-logs-%s.csv', now()->format('Y-m-d'));

        return response()->streamDownload(function () use ($query, $actor, $filters, $upperId): void {
            $handle = fopen('php://output', 'wb');
            if ($handle === false) {
                return;
            }

            $headerWritten = fputcsv($handle, [
                'timestamp',
                'event',
                'description',
                'causer',
                'subject_type',
                'subject_id',
                'ip_address',
                'school_id',
                'class_id',
                'request_id',
                'actor_context',
                'changes',
                'metadata',
            ]);

            if ($headerWritten === false) {
                fclose($handle);

                return;
            }

            $rows = 0;
            $complete = $query->chunkByIdDesc(500, function ($activities) use ($handle, &$rows): bool {
                foreach ($activities as $activity) {
                    /** @var Activity $activity */
                    $causerLabel = AuditEventContext::read($activity)['actor_name'] ?? $activity->causer?->name ?? 'Unknown actor';

                    $written = fputcsv($handle, [
                        $this->sanitizeCsvCell($activity->created_at?->toIso8601String() ?? ''),
                        $this->sanitizeCsvCell($activity->event ?? ''),
                        $this->sanitizeCsvCell($activity->description ?? ''),
                        $this->sanitizeCsvCell($causerLabel),
                        $this->sanitizeCsvCell($activity->subject_type ? class_basename($activity->subject_type) : ''),
                        $this->sanitizeCsvCell((string) ($activity->getAttribute('audit_subject_key') ?? $activity->subject_id)),
                        $this->sanitizeCsvCell($this->resolveIpAddress($activity) ?? ''),
                        (string) $activity->getAttribute('school_id'),
                        (string) $activity->getAttribute('audit_class_id'),
                        $this->sanitizeCsvCell((string) $activity->getAttribute('audit_request_id')),
                        $this->sanitizeCsvCell(json_encode(AuditEventContext::read($activity), JSON_THROW_ON_ERROR)),
                        $this->sanitizeCsvCell(json_encode(AuditChanges::forDisplay($activity), JSON_THROW_ON_ERROR)),
                        $this->sanitizeCsvCell(json_encode(AuditChanges::metadata($activity), JSON_THROW_ON_ERROR)),
                    ]);
                    if ($written === false) {
                        return false;
                    }
                    $rows++;
                }

                return true;
            });

            fclose($handle);

            if ($complete && ! connection_aborted()) {
                try {
                    AuditInvestigationAccess::record($actor, 'audit_export_generated', $filters, returnedCount: $rows, upperId: $upperId);
                } catch (Throwable $exception) {
                    // Streaming may already have reached the client; alert operations.
                    Log::warning('audit.export_completion_log_failed', ['exception_type' => $exception::class]);
                }
            }
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache',
        ]);
    }

    /** @return array<string, mixed> */
    private function present(Activity $activity): array
    {
        return [
            'id' => $activity->id,
            'description' => $activity->description,
            'event' => $activity->event,
            'log_name' => $activity->log_name,
            'subject_type' => $activity->subject_type ? class_basename($activity->subject_type) : null,
            'subject_id' => $activity->getAttribute('audit_subject_key') ?? $activity->subject_id,
            'subject_url' => $this->resolveSubjectUrl($activity),
            'ip_address' => $this->resolveIpAddress($activity),
            'properties' => AuditChanges::forDisplay($activity),
            'school_id' => $activity->getAttribute('school_id'),
            'class_id' => $activity->getAttribute('audit_class_id'),
            'request_id' => $activity->getAttribute('audit_request_id'),
            'context' => AuditEventContext::read($activity),
            'metadata' => AuditChanges::metadata($activity),
            'retention_hold' => (bool) $activity->getAttribute('retention_hold'),
            'causer' => $activity->causer_id !== null ? [
                'id' => $activity->causer_id,
                'name' => AuditEventContext::read($activity)['actor_name'] ?? $activity->causer?->name ?? 'Unknown actor',
                'email' => null,
                'avatar' => $activity->causer?->avatar_url,
            ] : null,
            'created_at' => format_timestamp($activity->created_at),
            'created_at_human' => $activity->created_at?->shiftTimezone(config('app.timezone'))->diffForHumans() ?? '',
        ];
    }

    /**
     * @return Builder<Activity>
     */
    private function scopedBaseQuery(): Builder
    {
        $user = request()->user();
        abort_unless($user instanceof User && AuditAccess::canView($user), 403);

        return AuditAccess::query($user);
    }

    /**
     * @return array{
     *     search: string|null,
     *     event: string|null,
     *     log_name: string|null,
     *     subject_type: string|null,
     *     subject_type_qualified: string|null,
     *     subject_id: string|null,
     *     class_id: string|null,
     *     request_id: string|null,
     *     causer_id: string|null,
     *     range: string,
     *     from: string|null,
     *     to: string|null,
     * }
     */
    private function extractFilters(Request $request): array
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:200'],
            'event' => ['nullable', 'string', 'max:100'],
            'log_name' => ['nullable', 'string', 'max:100'],
            'subject_type' => ['nullable', 'string', 'max:255'],
            'subject_id' => ['nullable', 'string', 'max:64'],
            'class_id' => ['nullable', 'integer', 'min:1'],
            'request_id' => ['nullable', 'string', 'max:100'],
            'causer_id' => ['nullable', 'string', 'max:64'],
            'range' => ['nullable', 'in:7d,30d,90d,all'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $search = $request->input('search');
        $event = $request->input('event');
        $logName = $request->input('log_name');
        $subjectType = $request->input('subject_type');
        $subjectTypeQualified = is_string($subjectType) && $subjectType !== '' && $subjectType !== 'all'
            ? (str_contains($subjectType, '\\') ? $subjectType : 'App\\Models\\'.Str::studly($subjectType))
            : null;
        $subjectIdRaw = $request->input('subject_id');
        $subjectId = $subjectIdRaw !== null && mb_trim((string) $subjectIdRaw) !== ''
            ? mb_trim((string) $subjectIdRaw)
            : null;
        $causerId = $request->input('causer_id');
        $fromRaw = $request->input('from');
        $toRaw = $request->input('to');
        $from = is_string($fromRaw) && mb_trim($fromRaw) !== '' ? mb_trim($fromRaw) : null;
        $to = is_string($toRaw) && mb_trim($toRaw) !== '' ? mb_trim($toRaw) : null;
        $dateRange = (string) ($request->input('range') ?: '30d');

        return [
            'search' => is_string($search) && mb_trim($search) !== '' ? mb_trim($search) : null,
            'event' => is_string($event) && $event !== '' ? $event : null,
            'log_name' => is_string($logName) && $logName !== '' ? $logName : null,
            'subject_type' => is_string($subjectType) && $subjectType !== '' ? $subjectType : null,
            'subject_type_qualified' => $subjectTypeQualified,
            'subject_id' => $subjectId,
            'class_id' => $request->filled('class_id') ? (string) $request->input('class_id') : null,
            'request_id' => $request->filled('request_id') ? (string) $request->input('request_id') : null,
            'causer_id' => $causerId !== null && (string) $causerId !== '' ? (string) $causerId : null,
            'range' => $dateRange,
            'from' => $from,
            'to' => $to,
        ];
    }

    /**
     * @param  Builder<Activity>  $query
     * @param  array<string, string|null>  $filters
     * @return Builder<Activity>
     */
    private function applyFilters(Builder $query, array $filters): Builder
    {
        $search = $filters['search'];
        $event = $filters['event'];
        $logName = $filters['log_name'];
        $subjectTypeQualified = $filters['subject_type_qualified'];
        $subjectId = $filters['subject_id'];
        $causerId = $filters['causer_id'];

        $query
            ->when($search !== null, function (Builder $nestedRoot) use ($search): void {
                $nestedRoot->where(function (Builder $nested) use ($search): void {
                    $nested->whereLike('description', "%{$search}%")
                        ->orWhereLike('subject_type', "%{$search}%")
                        ->orWhereLike('log_name', "%{$search}%");
                    if (ctype_digit($search)) {
                        $nested->orWhere('subject_id', (int) $search);
                    }
                });
            })
            ->when($event !== null && $event !== 'all', fn (Builder $q) => $q->where('event', $event))
            ->when($logName !== null && $logName !== 'all', fn (Builder $q) => $q->where('log_name', $logName))
            ->when($subjectTypeQualified !== null, fn (Builder $q) => $q->where('subject_type', $subjectTypeQualified))
            ->when($subjectId !== null, fn (Builder $q) => $q->where(function (Builder $subject) use ($subjectId): void {
                $subject->where('audit_subject_key', $subjectId);
                if (ctype_digit($subjectId)) {
                    $subject->orWhere('subject_id', $subjectId);
                }
            }))
            ->when($filters['class_id'] !== null, fn (Builder $q) => $q->where('audit_class_id', $filters['class_id']))
            ->when($filters['request_id'] !== null, fn (Builder $q) => $q->where('audit_request_id', $filters['request_id']))
            ->when($causerId !== null && $causerId !== 'all', fn (Builder $q) => $q->where('causer_id', $causerId));

        $this->applyDateBounds($query, $filters);

        return $query;
    }

    /**
     * @param  Builder<Activity>  $query
     * @param  array<string, string|null>  $filters
     */
    private function applyDateBounds(Builder $query, array $filters): void
    {
        $from = $this->parseDateBoundary($filters['from'] ?? null, startOfDay: true);
        $to = $this->parseDateBoundary($filters['to'] ?? null, startOfDay: false);

        if ($from !== null || $to !== null) {
            if ($from !== null) {
                $query->where('created_at', '>=', $from);
            }
            if ($to !== null) {
                $query->where('created_at', '<=', $to);
            }

            return;
        }

        $range = $filters['range'] ?? '30d';
        if ($range === 'all') {
            return;
        }

        $rangeStart = match ($range) {
            '7d' => now()->subDays(7),
            '30d' => now()->subDays(30),
            '90d' => now()->subDays(90),
            default => now()->subDays(30),
        };

        $query->where('created_at', '>=', $rangeStart);
    }

    private function parseDateBoundary(?string $raw, bool $startOfDay): ?Carbon
    {
        if ($raw === null || mb_trim($raw) === '') {
            return null;
        }

        try {
            $parsed = Carbon::parse($raw);

            return $startOfDay ? $parsed->startOfDay() : $parsed->endOfDay();
        } catch (Exception) {
            return null;
        }
    }

    private function resolveSubjectUrl(Activity $activity): ?string
    {
        if (! $activity->subject_type || ($activity->subject_id === null && $activity->getAttribute('audit_subject_key') === null)) {
            return null;
        }

        $id = $activity->getAttribute('audit_subject_key') ?? $activity->subject_id;

        return match (class_basename($activity->subject_type)) {
            'Student' => "/administrators/students/{$id}",
            'StudentEnrollment' => "/administrators/enrollments/{$id}",
            'Faculty' => "/administrators/faculties/{$id}",
            'User' => "/administrators/users/{$id}",
            'Classes' => "/administrators/classes/{$id}",
            'Schedule' => (function () use ($id, $activity): ?string {
                $classId = $activity->getAttribute('audit_class_id') ?? Schedule::withTrashed()->whereKey($id)->value('class_id');

                return $classId !== null ? "/administrators/classes/{$classId}" : null;
            })(),
            'Course' => "/administrators/curriculum/programs/{$id}",
            'HelpTicket' => "/administrators/help-tickets/{$id}",
            default => null,
        };
    }

    private function resolveIpAddress(Activity $activity): ?string
    {
        $columnIp = $activity->getAttribute('audit_ip_address') ?? $activity->getAttribute('ip_address');
        if (is_string($columnIp) && mb_trim($columnIp) !== '') {
            return mb_trim($columnIp);
        }

        $properties = $activity->properties;
        $propIp = data_get($properties, 'ip') ?? data_get($properties, 'ip_address');

        return is_string($propIp) && mb_trim($propIp) !== '' ? mb_trim($propIp) : null;
    }

    private function sanitizeCsvCell(string $value): string
    {
        $trimmedLeading = mb_ltrim($value, " \t\r\n");

        if ($trimmedLeading !== '' && in_array($trimmedLeading[0], ['=', '+', '-', '@'], true)) {
            return "'".$value;
        }

        if ($value !== '' && in_array($value[0], ["\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }

    private function getUserProps(): array
    {
        $user = request()->user();

        if (! $user) {
            return [];
        }

        return [
            'name' => $user->name,
            'email' => $user->email,
            'avatar' => $user->avatar_url ?? null,
            'role' => $user->role?->getLabel() ?? 'Administrator',
        ];
    }
}
