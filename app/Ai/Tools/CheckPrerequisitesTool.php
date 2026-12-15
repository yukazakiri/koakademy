<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Models\Student;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\ApiIdentityService;
use App\Services\GradeReleaseService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

final class CheckPrerequisitesTool implements Tool
{
    public function description(): Stringable|string
    {
        return 'Check whether a student meets the academic prerequisites and co-requisites for enrolling in a specific subject.';
    }

    public function handle(Request $request): Stringable|string
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return json_encode(['error' => true, 'message' => 'Authentication is required.'], JSON_PRETTY_PRINT);
        }

        $validated = $request->validate([
            'student_id' => 'nullable|integer',
            'subject_code' => 'required|string|max:50',
        ]);

        $student = $this->resolveAuthorizedStudent($user, isset($validated['student_id']) ? (int) $validated['student_id'] : null);
        if (is_string($student)) {
            return $student;
        }

        $subjectQuery = Subject::query()->whereRaw('LOWER(code) = LOWER(?)', [mb_trim($validated['subject_code'])]);
        if ($student->course_id !== null) {
            $subject = (clone $subjectQuery)->where('course_id', $student->course_id)->first()
                ?? $subjectQuery->first();
        } else {
            $subject = $subjectQuery->first();
        }

        if (! $subject instanceof Subject) {
            return "Subject with code '{$validated['subject_code']}' was not found in the catalog.";
        }

        $isStudentCaller = $user->isStudentRole();
        $gradeRelease = app(GradeReleaseService::class);
        $releases = $isStudentCaller ? $gradeRelease->releases($student) : collect();
        $enrollments = SubjectEnrollment::query()
            ->with('subject')
            ->where('student_id', $student->id)
            ->get();

        $passedCodes = [];
        $passedIds = [];

        foreach ($enrollments as $enrollment) {
            if ($isStudentCaller) {
                $published = $gradeRelease->publishedSubject($enrollment, $releases, $student);
                $passed = ($published['grade_outcome'] ?? null) === 'pass';
            } else {
                $passed = $enrollment->grade_outcome === 'pass'
                    || (bool) ($enrollment->getAttribute('is_passed') ?? false);
            }

            if ($passed) {
                if ($enrollment->subject_id !== null) {
                    $passedIds[(int) $enrollment->subject_id] = true;
                }
                if ($enrollment->subject && filled($enrollment->subject->code)) {
                    $passedCodes[mb_strtoupper(mb_trim((string) $enrollment->subject->code))] = true;
                }
            }
        }

        $rawPrereqs = $subject->pre_riquisite;
        $prereqTokens = [];

        if (is_array($rawPrereqs)) {
            $prereqTokens = array_map(static fn (mixed $v): string => mb_trim((string) $v), $rawPrereqs);
        } elseif (is_string($rawPrereqs) && filled($rawPrereqs)) {
            $decoded = json_decode($rawPrereqs, true);
            if (is_array($decoded)) {
                $prereqTokens = array_map(static fn (mixed $v): string => mb_trim((string) $v), $decoded);
            } else {
                $prereqTokens = array_map('trim', preg_split('/[,;]+/', $rawPrereqs) ?: []);
            }
        }

        $prereqTokens = array_values(array_filter(
            $prereqTokens,
            static fn (string $token): bool => $token !== '' && ! in_array(mb_strtolower($token), ['none', 'n/a', 'na', '-'], true),
        ));

        $unmet = [];
        foreach ($prereqTokens as $token) {
            $upper = mb_strtoupper($token);
            $matched = isset($passedCodes[$upper]) || (is_numeric($token) && isset($passedIds[(int) $token]));
            if (! $matched) {
                $unmet[] = $token;
            }
        }

        $eligible = $unmet === [];

        return json_encode([
            'eligible' => $eligible,
            'student_name' => "{$student->first_name} {$student->last_name}",
            'subject_code' => $subject->code,
            'subject_title' => $subject->title,
            'units' => $subject->units,
            'required_prerequisites' => $prereqTokens,
            'unmet_prerequisites' => $unmet,
            'prerequisites_status' => $eligible
                ? 'All required prerequisite coursework completed with passing grades.'
                : 'Missing prerequisite(s): '.implode(', ', $unmet),
        ], JSON_PRETTY_PRINT);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'student_id' => $schema->integer()->description('Student ID (staff only; students always evaluate their own record)'),
            'subject_code' => $schema->string()->required(),
        ];
    }

    private function resolveAuthorizedStudent(User $user, ?int $studentId): Student|string
    {
        if ($user->isStudentRole()) {
            $own = app(ApiIdentityService::class)->studentFor($user);
            if (! $own instanceof Student) {
                return json_encode(['error' => true, 'denied' => true, 'message' => 'No student profile is associated with your account.'], JSON_PRETTY_PRINT);
            }

            if ($studentId !== null && (int) $own->id !== $studentId && (string) $own->student_id !== (string) $studentId) {
                return json_encode(['error' => true, 'denied' => true, 'message' => 'Students may only check prerequisites for their own record.'], JSON_PRETTY_PRINT);
            }

            return $own;
        }

        if (! $user->isMcpAdmin() || (! $user->hasAnyRole(['super_admin', 'developer']) && ! $user->can('View:Student'))) {
            return json_encode(['error' => true, 'denied' => true, 'message' => 'You are not permitted to inspect student prerequisites.'], JSON_PRETTY_PRINT);
        }

        if ($studentId === null) {
            return json_encode(['error' => true, 'message' => 'A student_id is required.'], JSON_PRETTY_PRINT);
        }

        $student = Student::query()->find($studentId);

        return $student instanceof Student
            ? $student
            : "Student ID {$studentId} was not found in records.";
    }
}
