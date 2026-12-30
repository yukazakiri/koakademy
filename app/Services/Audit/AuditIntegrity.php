<?php

declare(strict_types=1);

namespace App\Services\Audit;

use DateTimeInterface;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Activity;

final class AuditIntegrity
{
    public static function seal(Activity $activity): void
    {
        $key = self::key();
        if ($key === null) {
            return;
        }

        // Eloquent normally assigns timestamps after its creating event.
        if ($activity->created_at === null) {
            $activity->setCreatedAt($activity->freshTimestamp());
        }

        $activity->setAttribute('audit_integrity_hash', self::digest($activity, $key));
    }

    public static function status(Activity $activity): string
    {
        $hash = $activity->getAttribute('audit_integrity_hash');
        if (! is_string($hash) || $hash === '') {
            return 'unsigned';
        }

        $key = self::key();
        if ($key === null) {
            return 'unverifiable';
        }

        return hash_equals($hash, self::digest($activity, $key)) ? 'verified' : 'invalid';
    }

    public static function configured(): bool
    {
        return self::key() !== null;
    }

    private static function key(): ?string
    {
        $key = config('activitylog.integrity_key');

        return is_string($key) && mb_strlen($key) >= 32 ? $key : null;
    }

    private static function digest(Activity $activity, string $key): string
    {
        $payload = ['version' => 1];
        foreach ([
            'log_name', 'event', 'description', 'causer_type', 'causer_id', 'subject_type',
            'subject_id', 'audit_subject_key', 'school_id', 'audit_class_id', 'audit_request_id', 'audit_ip_address',
        ] as $field) {
            $value = $activity->getAttribute($field);
            $payload[$field] = $value === null ? null : (string) $value;
        }

        $timestamp = $activity->created_at;
        $payload['created_at'] = $timestamp instanceof DateTimeInterface ? $timestamp->format('Y-m-d H:i:s') : null;
        $payload['context'] = self::normalize(AuditEventContext::read($activity));
        $payload['properties'] = self::normalize($activity->properties);
        $payload['changes'] = self::normalize($activity->attribute_changes);

        return hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), $key);
    }

    private static function normalize(mixed $value): mixed
    {
        if ($value instanceof Collection) {
            $value = $value->all();
        }

        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::normalize(...), $value);
    }
}
