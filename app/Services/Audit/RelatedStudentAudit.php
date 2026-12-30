<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Models\Student;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class RelatedStudentAudit
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public static function before(string $table, int $id, array $attributes): array
    {
        $row = DB::table($table)->where('id', $id)->lockForUpdate()->first();

        return $row !== null ? array_intersect_key((array) $row, $attributes) : [];
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    public static function record(Student $student, string $table, int $id, array $old, array $new, bool $created = false): void
    {
        $changed = [];
        foreach ($new as $field => $value) {
            if (in_array($field, ['id', 'created_at', 'updated_at'], true)) {
                continue;
            }
            if ($created || ! array_key_exists($field, $old) || $old[$field] !== $value) {
                // Related profiles contain guardian, contact and personal information.
                // Preserve which field changed, not a second copy of its private value.
                $changed[$field] = '[PROTECTED]';
            }
        }
        if ($changed === []) {
            return;
        }

        activity('student-profile')->performedOn($student)
            ->event($created ? 'profile_relation_created' : 'profile_relation_updated')
            ->withProperties(['related_table' => $table, 'related_id' => $id])
            ->withChanges(['old' => $created ? [] : $changed, 'attributes' => $changed])
            ->log('Student related profile fields changed');
    }

    public static function save(Student $student, Model $related): void
    {
        $created = ! $related->exists;
        $new = $related->getDirty();
        $old = $related->getRawOriginal();
        $related->save();
        self::record($student, $related->getTable(), (int) $related->getKey(), $old, $new, $created);
    }
}
