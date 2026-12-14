<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Models\Classes;
use App\Models\Student;
use App\Models\User;
use App\Services\ApiIdentityService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

final class DraftEnrollmentCartTool implements Tool
{
    public function description(): Stringable|string
    {
        return 'Stage a preliminary schedule and enrollment cart for the authenticated student (or specified student for authorized staff) before final submission and human sign-off.';
    }

    public function handle(Request $request): Stringable|string
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return json_encode(['error' => true, 'message' => 'Authentication is required.'], JSON_PRETTY_PRINT);
        }

        $validated = $request->validate([
            'student_id' => 'nullable|integer',
            'class_ids' => 'required|array|min:1|max:20',
            'class_ids.*' => 'integer',
        ]);

        if ($user->isStudentRole()) {
            $student = app(ApiIdentityService::class)->studentFor($user);
            if (! $student instanceof Student) {
                return json_encode(['error' => true, 'denied' => true, 'message' => 'No student profile is associated with your account.'], JSON_PRETTY_PRINT);
            }

            if (isset($validated['student_id']) && (int) $student->id !== (int) $validated['student_id'] && (string) $student->student_id !== (string) $validated['student_id']) {
                return json_encode(['error' => true, 'denied' => true, 'message' => 'Students may only draft enrollment carts for themselves.'], JSON_PRETTY_PRINT);
            }
        } else {
            if (! $user->isMcpAdmin() || (! $user->hasAnyRole(['super_admin', 'developer']) && ! $user->can('View:Student'))) {
                return json_encode(['error' => true, 'denied' => true, 'message' => 'You are not permitted to draft enrollment carts for other students.'], JSON_PRETTY_PRINT);
            }

            if (! isset($validated['student_id'])) {
                return json_encode(['error' => true, 'message' => 'A student_id is required.'], JSON_PRETTY_PRINT);
            }

            $student = Student::query()->find($validated['student_id']);
            if (! $student instanceof Student) {
                return "Student ID {$validated['student_id']} not found.";
            }
        }

        $classes = Classes::query()
            ->with(['schedules', 'Room', 'subject'])
            ->whereIn('id', $validated['class_ids'])
            ->get();

        $totalUnits = $classes->sum(fn (Classes $c): int => (int) ($c->subject?->units ?? 3));

        return json_encode([
            'status' => 'staged_in_cart',
            'student_id' => $student->id,
            'classes_count' => $classes->count(),
            'total_units' => $totalUnits,
            'staged_classes' => $classes->map(fn (Classes $c): array => [
                'class_id' => $c->id,
                'subject_id' => $c->subject_id,
                'subject_code' => $c->subject_code,
                'title' => $c->class_subject_title ?? "Class #{$c->id}",
                'units' => (int) ($c->subject?->units ?? 3),
                'faculty' => $c->faculty_full_name ?? 'Staff Instructor',
                'days' => $c->schedule_days ?? 'TBA',
            ])->values(),
            'next_step' => 'Present this staged cart to the student. If confirmed, invoke SubmitEnrollmentPlanTool to submit a pending advising request.',
        ], JSON_PRETTY_PRINT);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'student_id' => $schema->integer()->description('Student ID (staff only; students always resolve to themselves)'),
            'class_ids' => $schema->array()->items($schema->integer())->required(),
        ];
    }
}
