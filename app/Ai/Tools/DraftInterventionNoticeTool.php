<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Ai\Concerns\ResolvesFacultyScope;
use App\Models\ClassEnrollment;
use App\Models\Faculty;
use App\Models\Student;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

final class DraftInterventionNoticeTool implements Tool
{
    use ResolvesFacultyScope;

    public function description(): Stringable|string
    {
        return 'Draft an empathetic, constructive intervention letter or email to an at-risk student enrolled in your class (or within the school for administrators).';
    }

    public function handle(Request $request): Stringable|string
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return json_encode(['error' => true, 'message' => 'Authentication is required.'], JSON_PRETTY_PRINT);
        }

        if (! $user->isFaculty() && ! $this->hasFullClassVisibility($user)) {
            return json_encode(['error' => true, 'denied' => true, 'message' => 'You are not permitted to draft student intervention notices.'], JSON_PRETTY_PRINT);
        }

        $validated = $request->validate([
            'student_id' => 'required|integer',
            'course_title' => 'required|string|max:200',
            'reason' => 'required|string|max:1000',
        ]);

        $student = Student::query()->find($validated['student_id']);
        if (! $student instanceof Student) {
            return json_encode(['error' => true, 'message' => 'Student record not found.'], JSON_PRETTY_PRINT);
        }

        if (! $this->hasFullClassVisibility($user)) {
            $faculty = $this->resolveFacultyScope($user);
            if (! $faculty instanceof Faculty) {
                return json_encode(['error' => true, 'denied' => true, 'message' => 'No faculty profile is associated with your account.'], JSON_PRETTY_PRINT);
            }

            $enrolledInOwnedClass = ClassEnrollment::query()
                ->where('student_id', $student->id)
                ->whereHas('class', fn ($q) => $q->where('faculty_id', (string) $faculty->id))
                ->exists();

            if (! $enrolledInOwnedClass) {
                return json_encode([
                    'error' => true,
                    'denied' => true,
                    'message' => 'You may only draft intervention notices for students enrolled in your assigned classes.',
                ], JSON_PRETTY_PRINT);
            }
        } elseif (! $user->hasAnyRole(['super_admin', 'developer']) && ! $user->can('View:Student')) {
            return json_encode(['error' => true, 'denied' => true, 'message' => 'You are not permitted to access student records.'], JSON_PRETTY_PRINT);
        }

        $name = "{$student->first_name} {$student->last_name}";

        return json_encode([
            'recipient' => $name,
            'course' => $validated['course_title'],
            'subject' => "Academic Check-in & Support: {$validated['course_title']}",
            'body' => "Dear {$name},\n\nI am reaching out to check in on your progress in {$validated['course_title']}. We noticed recent challenges regarding {$validated['reason']}. Our goal is to ensure you have all the resources necessary to succeed.\n\nPlease visit during my upcoming office hours or respond to this notice so we can review makeup opportunities and tailored support.\n\nWarm regards,\nFaculty Academic Team",
        ], JSON_PRETTY_PRINT);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'student_id' => $schema->integer()->required(),
            'course_title' => $schema->string()->required(),
            'reason' => $schema->string()->required(),
        ];
    }
}
