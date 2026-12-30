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
            $changes = $changes->all();
        }

        return is_array($changes) ? self::redact($changes) : [];
    }

    /** @param array<string, mixed> $values @return array<string, mixed> */
    public static function redact(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && preg_match('/password|secret|token|session_id|recovery_code|api_key|authorization|(^|[_.])(lrn|birth_date|birthplace|religion|ethnicity|address|email|phone|contacts?|signature|medical|quiz_questions|rubric|content|instruction|feedback|attachments)([_.]|$)/i', $key)) {
                $values[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $values[$key] = self::redact($value);
            }
        }

        return $values;
    }
}
