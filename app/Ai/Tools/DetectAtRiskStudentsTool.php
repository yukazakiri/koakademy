<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Ai\Concerns\ResolvesFacultyScope;
use App\Models\ClassAttendanceRecord;
use App\Models\Classes;
use App\Models\ClassPostSubmission;
use App\Models\Faculty;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

final class DetectAtRiskStudentsTool implements Tool
{
    use ResolvesFacultyScope;

    public function description(): Stringable|string
    {
        return 'Analyze student attendance sessions, assignment submission rates, and grade trends to detect at-risk students who need academic intervention in a class you own or administer.';
    }

    public function handle(Request $request): Stringable|string
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return json_encode(['error' => true, 'message' => 'Authentication is required.'], JSON_PRETTY_PRINT);
        }

        if (! $user->isFaculty() && ! $this->hasFullClassVisibility($user)) {
            return json_encode(['error' => true, 'denied' => true, 'message' => 'You are not permitted to analyze class at-risk students.'], JSON_PRETTY_PRINT);
        }

        $validated = $request->validate([
            'class_id' => 'required|integer',
            'absence_threshold' => 'sometimes|integer|min:1|max:10',
        ]);

        $scopedFaculty = $this->resolveScopedFaculty($user);
        if (! $this->hasFullClassVisibility($user) && ! $scopedFaculty instanceof Faculty) {
            return json_encode(['error' => true, 'denied' => true, 'message' => 'No faculty profile is associated with your account.'], JSON_PRETTY_PRINT);
        }

        $class = Classes::query()
            ->with(['class_enrollments.student'])
            ->find($validated['class_id']);

        if (! $class instanceof Classes) {
            return "Class #{$validated['class_id']} was not found.";
        }

        if ($scopedFaculty instanceof Faculty && (string) $class->faculty_id !== (string) $scopedFaculty->id) {
            return json_encode([
                'error' => true,
                'denied' => true,
                'message' => 'You are only permitted to analyze classes assigned to you.',
            ], JSON_PRETTY_PRINT);
        }

        $absenceThreshold = (int) ($validated['absence_threshold'] ?? 3);
        $atRisk = [];

        foreach ($class->class_enrollments as $enrollment) {
            $student = $enrollment->student;
            if (! $student) {
                continue;
            }

            $absences = ClassAttendanceRecord::query()
                ->where('student_id', $student->id)
                ->whereHas('session', fn ($q) => $q->where('class_id', $class->id))
                ->where('status', 'absent')
                ->count();

            $lates = ClassAttendanceRecord::query()
                ->where('student_id', $student->id)
                ->whereHas('session', fn ($q) => $q->where('class_id', $class->id))
                ->where('status', 'late')
                ->count();

            $missingSubmissions = ClassPostSubmission::query()
                ->where('student_id', $student->id)
                ->whereHas('classPost', fn ($q) => $q->where('class_id', $class->id))
                ->where('status', 'missing')
                ->count();

            $failingGrade = $enrollment->grade_outcome === 'fail';
            $reasons = [];
            if ($absences >= $absenceThreshold) {
                $reasons[] = "{$absences} absences";
            }
            if ($lates >= 4) {
                $reasons[] = "{$lates} lates";
            }
            if ($missingSubmissions > 0) {
                $reasons[] = "{$missingSubmissions} missing submissions";
            }
            if ($failingGrade) {
                $reasons[] = 'failing grade standing';
            }

            if ($reasons !== []) {
                $riskScore = min(100, ($absences * 20) + ($missingSubmissions * 20) + ($lates * 5) + ($failingGrade ? 35 : 0));

                $atRisk[] = [
                    'student_id' => $student->id,
                    'student_name' => "{$student->first_name} {$student->last_name}",
                    'risk_level' => $riskScore >= 75 ? 'Critical' : 'Moderate',
                    'risk_score' => $riskScore,
                    'absences' => $absences,
                    'lates' => $lates,
                    'missing_submissions' => $missingSubmissions,
                    'reasons' => $reasons,
                    'recommended_action' => $riskScore >= 75
                        ? 'Initiate urgent guidance counselor referral and parent notice.'
                        : 'Schedule 1-on-1 faculty check-in during office hours.',
                ];
            }
        }

        return json_encode([
            'class_id' => $class->id,
            'class_title' => $class->class_subject_title ?? "Class #{$class->id}",
            'total_students' => $class->class_enrollments->count(),
            'at_risk_count' => count($atRisk),
            'students' => $atRisk,
        ], JSON_PRETTY_PRINT);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'class_id' => $schema->integer()->required(),
            'absence_threshold' => $schema->integer(),
        ];
    }
}
