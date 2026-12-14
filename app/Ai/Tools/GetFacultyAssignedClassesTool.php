<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Ai\Concerns\ResolvesFacultyScope;
use App\Models\Classes;
use App\Models\Faculty;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

final class GetFacultyAssignedClassesTool implements Tool
{
    use ResolvesFacultyScope;

    public function description(): Stringable|string
    {
        return 'Retrieve assigned classes, sections, schedules, and total student counts for the authenticated faculty member (or a specified instructor for authorized administrators).';
    }

    public function handle(Request $request): Stringable|string
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return json_encode(['error' => true, 'message' => 'Authentication is required.'], JSON_PRETTY_PRINT);
        }

        $validated = $request->validate([
            'faculty_id' => 'nullable|string|max:64',
            'faculty_name' => 'nullable|string|max:120',
        ]);

        $facultyQuery = Faculty::query()->with([
            'classes.schedules',
            'classes.room',
            'classes.class_enrollments',
        ]);

        if (! $this->hasFullClassVisibility($user)) {
            if (! $user->isFaculty()) {
                return json_encode(['error' => true, 'denied' => true, 'message' => 'You are not permitted to view faculty class assignments.'], JSON_PRETTY_PRINT);
            }

            $ownFaculty = $this->resolveFacultyScope($user);
            if (! $ownFaculty instanceof Faculty) {
                return json_encode(['error' => true, 'denied' => true, 'message' => 'No faculty profile is associated with your account.'], JSON_PRETTY_PRINT);
            }

            $faculty = $facultyQuery->whereKey($ownFaculty->id)->first();
        } else {
            if (! $user->hasAnyRole(['super_admin', 'developer']) && ! $user->can('ViewAny:Faculty') && ! $user->can('View:Faculty')) {
                return json_encode(['error' => true, 'denied' => true, 'message' => 'You are not permitted to search faculty teaching assignments.'], JSON_PRETTY_PRINT);
            }

            if (filled($validated['faculty_id'] ?? null)) {
                $id = mb_trim((string) $validated['faculty_id']);
                $faculty = Str::isUuid($id)
                    ? $facultyQuery->whereKey($id)->first()
                    : $facultyQuery->where('faculty_id_number', $id)->first();
            } elseif (filled($validated['faculty_name'] ?? null)) {
                $name = mb_trim((string) $validated['faculty_name']);
                $escaped = addcslashes($name, '%_\\');
                $param = "%{$escaped}%";

                $faculty = $facultyQuery->where(function ($q) use ($param) {
                    $q->whereRaw('LOWER(first_name) LIKE LOWER(?)', [$param])
                        ->orWhereRaw('LOWER(last_name) LIKE LOWER(?)', [$param])
                        ->orWhereRaw('LOWER(email) LIKE LOWER(?)', [$param])
                        ->orWhereRaw("LOWER(CONCAT_WS(' ', first_name, last_name)) LIKE LOWER(?)", [$param]);
                })->first();
            } else {
                return 'Please specify either a faculty_id or faculty_name to query teaching assignments.';
            }
        }

        if (! $faculty instanceof Faculty) {
            $target = $validated['faculty_name'] ?? ($validated['faculty_id'] ?? 'Faculty');

            return "Faculty member '{$target}' was not found in records.";
        }

        $classes = $faculty->classes->map(function (Classes $class) {
            $schedules = $class->schedules->map(fn ($s) => "{$s->day_of_week} {$s->formatted_start_time}-{$s->formatted_end_time}")->implode(', ');

            return [
                'class_id' => $class->id,
                'subject_code' => $class->subject_code,
                'section' => $class->section,
                'room' => $class->room?->name ?? 'TBA',
                'schedule' => $schedules ?: 'TBA',
                'school_year' => $class->school_year,
                'semester' => $class->semester,
                'enrolled_students' => $class->class_enrollments->count(),
                'max_slots' => $class->maximum_slots,
            ];
        })->values()->all();

        $totalStudents = array_sum(array_column($classes, 'enrolled_students'));

        return json_encode([
            'faculty_id' => $faculty->id,
            'faculty_name' => $faculty->name,
            'email' => $faculty->email,
            'department' => is_string($faculty->department) ? $faculty->department : ($faculty->departmentBelongsTo?->name ?? 'Unassigned'),
            'total_classes' => count($classes),
            'total_students_taught' => $totalStudents,
            'assigned_classes' => $classes,
        ], JSON_PRETTY_PRINT);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'faculty_id' => $schema->string()->description('Faculty UUID or faculty ID number (administrators only; faculty callers always resolve to themselves)'),
            'faculty_name' => $schema->string()->description('Faculty name or partial name to search for (administrators only)'),
        ];
    }
}
