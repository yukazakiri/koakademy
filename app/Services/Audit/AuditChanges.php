<?php

declare(strict_types=1);

namespace App\Services\Audit;

use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Activity;

final class AuditChanges
{
    /** @return array<string, mixed> */
    public static function forDisplay(Activity $activity): array
    {
        $changes = $activity->attribute_changes;
        if ($changes instanceof Collection) {
            $changes = $changes->toArray();
        }

        return is_array($changes) ? self::redact($changes) : [];
    }

    /** @return array<string, mixed> */
    public static function metadata(Activity $activity): array
    {
        return [
            ...($activity->properties?->only([
                'action', 'outcome', 'related_table', 'related_id', 'transaction_id', 'student_transaction_id',
                'adjustment_id', 'class_enrollment_id', 'tuition_id', 'revision_id', 'source', 'http_status',
                'duration_ms', 'financial_document_id', 'tool_name', 'access_scope', 'updated_count', 'skipped_count',
                'scope_school_id', 'filter_names', 'returned_count', 'match_count', 'evidence_upper_id',
                'filter_subject_type', 'filter_subject_id', 'filter_class_id', 'filter_causer_id', 'filter_actor_user_id',
                'filter_from', 'filter_to', 'filter_range', 'query_source', 'school_year', 'semester',
                'is_cleared', 'remarks_changed', 'requested_count',
            ])->all() ?? []),
            'integrity_status' => AuditIntegrity::status($activity),
        ];
    }

    /** @param array<string, mixed> $values @return array<string, mixed> */
    public static function redact(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && preg_match('/password|secret|token|session_id|recovery_code|api_key|authorization|(^|[_.])(lrn|birth_date|birthplace|religion|ethnicity|address|email|phone|contacts?|signature|medical|quiz_questions|quiz_answers|rubric|content|instruction|feedback|attachments|body|profile_details|emergency_contact|excuse_reason|excuse_review_note|excuse_attachment_path|pwd_type|family_income_bracket|father_income_bracket|mother_income_bracket|indigenous_group)([_.]|$)/i', $key)) {
                $values[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $values[$key] = self::redact($value);
            }
        }

        return $values;
    }
}
