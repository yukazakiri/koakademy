<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Models\Classes;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\ApiIdentityService;
use App\Services\StudentContinuingEnrollmentService;
use DomainException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

final class SubmitEnrollmentPlanTool implements Approvable, Tool
{
    use InteractsWithApprovals;

    public function description(): Stringable|string
    {
        return 'Submit a continuing student enrollment advising plan as a pending request for Registrar review via StudentContinuingEnrollmentService. Requires confirmation.';
    }

    public function handle(Request $request): Stringable|string
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return json_encode(['error' => true, 'message' => 'Authentication is required.'], JSON_PRETTY_PRINT);
        }

        $validated = $request->validate([
            'student_id' => 'nullable|integer',
            'class_ids' => 'nullable|array|max:20',
            'class_ids.*' => 'integer',
            'subject_ids' => 'nullable|array|max:20',
            'subject_ids.*' => 'integer',
            'remarks' => 'nullable|string|max:500',
        ]);

        if ($user->isStudentRole()) {
            $student = app(ApiIdentityService::class)->studentFor($user);
            if (! $student instanceof Student) {
                return json_encode(['error' => true, 'denied' => true, 'message' => 'No student profile is associated with your account.'], JSON_PRETTY_PRINT);
            }

            if (isset($validated['student_id']) && (int) $student->id !== (int) $validated['student_id'] && (string) $student->student_id !== (string) $validated['student_id']) {
                return json_encode(['error' => true, 'denied' => true, 'message' => 'Students may only submit enrollment plans for themselves.'], JSON_PRETTY_PRINT);
            }
        } else {
            if (! $user->isMcpAdmin() || (! $user->hasAnyRole(['super_admin', 'developer']) && ! $user->can('Create:StudentEnrollment'))) {
                return json_encode(['error' => true, 'denied' => true, 'message' => 'You are not permitted to submit student enrollment plans.'], JSON_PRETTY_PRINT);
            }

            if (! isset($validated['student_id'])) {
                return json_encode(['error' => true, 'message' => 'A student_id is required.'], JSON_PRETTY_PRINT);
            }

            $student = Student::query()->find($validated['student_id']);
            if (! $student instanceof Student) {
                return "Student ID {$validated['student_id']} not found.";
            }
        }

        $subjectIds = array_map('intval', $validated['subject_ids'] ?? []);
        if ($subjectIds === [] && ! empty($validated['class_ids'])) {
            $classes = Classes::query()->whereIn('id', $validated['class_ids'])->get();
            foreach ($classes as $class) {
                if ($class->subject_id !== null) {
                    $subjectIds[] = (int) $class->subject_id;
                } elseif (filled($class->subject_code) && $student->course_id !== null) {
                    $matched = Subject::query()
                        ->where('course_id', $student->course_id)
                        ->whereRaw('LOWER(code) = LOWER(?)', [mb_trim((string) $class->subject_code)])
                        ->value('id');
                    if ($matched !== null) {
                        $subjectIds[] = (int) $matched;
                    }
                }
            }
        }

        $subjectIds = array_values(array_unique(array_filter($subjectIds)));

        if ($subjectIds === []) {
            return json_encode([
                'error' => true,
                'message' => 'No valid curriculum subjects could be resolved from the provided class_ids or subject_ids.',
            ], JSON_PRETTY_PRINT);
        }

        try {
            $result = app(StudentContinuingEnrollmentService::class)->submit(
                student: $student,
                actor: $user,
                subjectIds: $subjectIds,
                remarks: $validated['remarks'] ?? null,
            );
        } catch (DomainException $e) {
            return json_encode([
                'error' => true,
                'status' => 'rejected',
                'message' => $e->getMessage(),
            ], JSON_PRETTY_PRINT);
        }

        return json_encode([
            'status' => 'pending_registrar_review',
            'student_id' => $student->id,
            'student_name' => "{$student->first_name} {$student->last_name}",
            'enrollment' => $result,
            'message' => 'Pending continuing enrollment advising request has been submitted for Registrar evaluation.',
        ], JSON_PRETTY_PRINT);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'student_id' => $schema->integer()->description('Student ID (staff only; students always submit for themselves)'),
            'class_ids' => $schema->array()->items($schema->integer())->description('Class IDs whose curriculum subjects to submit'),
            'subject_ids' => $schema->array()->items($schema->integer())->description('Curriculum subject IDs to submit'),
            'remarks' => $schema->string()->description('Optional advising notes for the Registrar'),
        ];
    }

    protected function needsApproval(Request $request): Approval|bool
    {
        $count = count($request['subject_ids'] ?? $request['class_ids'] ?? []);

        return Approval::required(
            "Submitting this enrollment plan will queue a pending advising request for {$count} courses for Registrar evaluation."
        );
    }
}
