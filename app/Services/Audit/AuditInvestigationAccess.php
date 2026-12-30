<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Support\Str;

final class AuditInvestigationAccess
{
    private const array FILTERS = [
        'search', 'event', 'log_name', 'subject_type', 'subject_id', 'class_id', 'request_id',
        'causer_id', 'range', 'from', 'to', 'source', 'tool_name', 'module', 'outcome', 'actor_user_id',
    ];

    /** @param array<string, mixed> $filters */
    public static function record(User $actor, string $event, array $filters, ?int $schoolId = null, ?int $returnedCount = null, ?int $matchCount = null, ?int $upperId = null): void
    {
        $schoolId ??= app(TenantContext::class)->getCurrentSchoolId();
        $scope = $schoolId !== null && AuditAccess::canAccessSchool($actor, $schoolId)
            ? 'school'
            : ($schoolId === null && AuditAccess::isInstanceAuditor($actor) ? 'instance' : 'unavailable');
        $metadata = [
            'access_scope' => $scope,
            'scope_school_id' => $scope === 'school' ? $schoolId : null,
            'filter_names' => array_values(array_filter(self::FILTERS, static fn (string $key): bool => filled($filters[$key] ?? null) && $filters[$key] !== 'all')),
            'returned_count' => $returnedCount,
            'match_count' => $matchCount,
            'evidence_upper_id' => $upperId,
        ];

        // Only record identifiers with a fixed, verifiable shape. Search text,
        // arbitrary filter strings and supplied credentials are never evidence.
        foreach (['subject_id', 'class_id', 'causer_id', 'actor_user_id'] as $key) {
            $value = $filters[$key] ?? null;
            if ((is_string($value) || is_int($value)) && (ctype_digit((string) $value) || Str::isUuid((string) $value))) {
                $metadata['filter_'.$key] = (string) $value;
            }
        }
        $subjectType = $filters['subject_type'] ?? null;
        if (is_string($subjectType)) {
            $subjectType = class_basename($subjectType);
            if (in_array($subjectType, ['Student', 'Classes', 'ClassEnrollment', 'StudentEnrollment', 'Faculty', 'User', 'Subject', 'Schedule', 'Course', 'Department', 'School'], true)) {
                $metadata['filter_subject_type'] = $subjectType;
            }
        }
        foreach (['from', 'to'] as $key) {
            $value = $filters[$key] ?? null;
            if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
                $metadata['filter_'.$key] = $value;
            }
        }
        if (in_array($filters['range'] ?? null, ['7d', '30d', '90d', 'all'], true)) {
            $metadata['filter_range'] = $filters['range'];
        }
        if (in_array($filters['source'] ?? null, ['mcp', 'activity', 'both'], true)) {
            $metadata['query_source'] = $filters['source'];
        }

        activity('audit-access')->causedBy($actor)->event($event)
            ->withProperties($metadata)->log(match ($event) {
                'audit_export_requested' => 'Audit CSV export requested',
                'audit_export_generated' => 'Audit CSV generated',
                default => 'Audit evidence queried',
            });
    }
}
