<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\ClassEnrollment;
use App\Models\EnrollmentWorkflowEvent;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\SubjectEnrollment;
use App\Services\GradeReleaseService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Record or update official grades (prelim, midterm, finals, or overall grade) and remarks on an enrolled subject. Requires MCP write access, Update:StudentEnrollment permission, and an idempotency key.')]
#[IsIdempotent]
final class UpdateSubjectEnrollmentGradeTool extends Tool
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin('Update:StudentEnrollment');
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireAdminWrite($request);
        $this->requirePermission($user, 'Update:StudentEnrollment', 'You are not permitted to update student subject grades.');

        foreach (['grade', 'prelim_grade', 'midterm_grade', 'finals_grade'] as $gradeField) {
            $rawGrade = $request->get($gradeField);
            if ($rawGrade !== null && is_float($rawGrade) && ! is_finite($rawGrade)) {
                throw ValidationException::withMessages([
                    $gradeField => "The {$gradeField} field must be a finite number between 0 and 100.",
                ]);
            }
        }

        $validated = $request->validate([
            'subject_enrollment_id' => ['required', 'integer', 'min:1'],
            'grade' => ['nullable', 'numeric', 'between:0,100'],
            'prelim_grade' => ['nullable', 'numeric', 'between:0,100'],
            'midterm_grade' => ['nullable', 'numeric', 'between:0,100'],
            'finals_grade' => ['nullable', 'numeric', 'between:0,100'],
            'remarks' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ], [
            'idempotency_key.required' => 'An idempotency key is required so this grade update can be safely retried.',
        ]);

        $subjectEnrollment = SubjectEnrollment::query()
            ->with(['student', 'enrollment', 'subject'])
            ->findOrFail($validated['subject_enrollment_id']);

        $enrollment = $subjectEnrollment->enrollment
            ?? ($subjectEnrollment->enrollment_id !== null
                ? StudentEnrollment::withTrashed()->withoutSchoolScope()->find($subjectEnrollment->enrollment_id)
                : null);

        if (! $subjectEnrollment->belongsToCurrentSchool() || ($enrollment && ! $enrollment->belongsToCurrentSchool())) {
            throw new AuthorizationException('The subject enrollment record does not belong to the selected school.');
        }

        // Respect published grade-release lock unless caller holds Manage:GradeRelease,
        // including when the student or parent enrollment has been soft-deleted.
        $student = $subjectEnrollment->student;
        if (! $student instanceof Student || ! $student->exists) {
            $studentLookupId = $subjectEnrollment->student_id ?? $enrollment?->student_id;
            $student = $studentLookupId !== null
                ? Student::withTrashed()->withoutSchoolScope()->find($studentLookupId)
                : null;
        }
        $schoolYear = filled($subjectEnrollment->school_year) ? $subjectEnrollment->school_year : $enrollment?->school_year;
        $semester = $subjectEnrollment->semester ?: $enrollment?->semester;

        if ($student instanceof Student && $student->exists && filled($schoolYear) && $semester !== null) {
            $gradeRelease = app(GradeReleaseService::class);
            $releases = $gradeRelease->releases($student);
            $periodKey = $gradeRelease->key($schoolYear, $semester);

            if ($releases->has($periodKey) && ! $this->isPlatformSuperAdmin($user) && ! $user->can('Manage:GradeRelease')) {
                throw new AuthorizationException(
                    'Grades for this term have already been published and locked. Unpublish or obtain Manage:GradeRelease permission before modifying.'
                );
            }
        }

        $hasTermGrades = isset($validated['prelim_grade']) || isset($validated['midterm_grade']) || isset($validated['finals_grade']);

        if ($hasTermGrades && ! $subjectEnrollment->class_id) {
            throw ValidationException::withMessages([
                'class_id' => 'Term-grade components (prelim, midterm, finals) require a linked scheduled class enrollment.',
            ]);
        }

        $scopedKey = hash('sha256', "mcp:update-grade:{$this->school()->id}:{$subjectEnrollment->id}:{$validated['idempotency_key']}");
        $existingEvent = EnrollmentWorkflowEvent::query()->where('idempotency_key', $scopedKey)->first();

        if ($existingEvent instanceof EnrollmentWorkflowEvent) {
            return $this->buildResponse($subjectEnrollment->refresh(), $validated['idempotency_key'], true);
        }

        $gradingSystem = app(\App\Services\GradingSystemService::class);
        $gradeEvaluation = app(\App\Services\GradeEvaluationService::class);
        $policy = $gradingSystem->ensureConfig($this->school());

        DB::transaction(function () use ($subjectEnrollment, $validated, $scopedKey, $user, $gradeEvaluation, $policy): void {
            $scores = [];
            if (isset($validated['prelim_grade'])) {
                $scores['prelim'] = (float) $validated['prelim_grade'];
            }
            if (isset($validated['midterm_grade'])) {
                $scores['midterm'] = (float) $validated['midterm_grade'];
            }
            if (isset($validated['finals_grade'])) {
                $scores['final'] = (float) $validated['finals_grade'];
                $scores['finals'] = (float) $validated['finals_grade'];
            }

            $evaluation = null;
            if (! empty($scores)) {
                $evaluation = $gradeEvaluation->calculate($scores, $policy);
            } elseif (array_key_exists('grade', $validated) && $validated['grade'] !== null) {
                $evaluation = $gradeEvaluation->evaluate((float) $validated['grade'], $policy, [
                    'classification' => $subjectEnrollment->classification,
                ]);
            }

            $finalNumericGrade = array_key_exists('grade', $validated) && $validated['grade'] !== null
                ? (float) $validated['grade']
                : ($evaluation['numeric_grade'] ?? null);

            if ($finalNumericGrade !== null) {
                $subjectEnrollment->grade = $finalNumericGrade;
            }

            if ($evaluation !== null) {
                $subjectEnrollment->grade_symbol = $evaluation['symbol'];
                $subjectEnrollment->grade_outcome = $evaluation['outcome'];
                $subjectEnrollment->grade_quality_points = $evaluation['quality_points'];
                $subjectEnrollment->grading_policy_version_id = $policy['policy_version_id'] ?? null;
            }

            if (array_key_exists('remarks', $validated)) {
                $subjectEnrollment->remarks = $validated['remarks'] !== null ? mb_trim((string) $validated['remarks']) : null;
            } elseif ($evaluation !== null && $evaluation['outcome'] !== 'incomplete') {
                $subjectEnrollment->remarks ??= ucfirst($evaluation['outcome']);
            }

            $subjectEnrollment->save();

            // Synchronize class enrollment grades if linked to a scheduled class
            if ($subjectEnrollment->class_id && $subjectEnrollment->student_id) {
                $classEnrollment = ClassEnrollment::query()
                    ->where('student_id', $subjectEnrollment->student_id)
                    ->where('class_id', $subjectEnrollment->class_id)
                    ->first();

                if ($classEnrollment instanceof ClassEnrollment) {
                    $classUpdate = [];

                    if (isset($validated['prelim_grade'])) {
                        $classUpdate['prelim_grade'] = (float) $validated['prelim_grade'];
                    }

                    if (isset($validated['midterm_grade'])) {
                        $classUpdate['midterm_grade'] = (float) $validated['midterm_grade'];
                    }

                    if (isset($validated['finals_grade'])) {
                        $classUpdate['finals_grade'] = (float) $validated['finals_grade'];
                    }

                    if ($finalNumericGrade !== null) {
                        $classUpdate['total_average'] = $finalNumericGrade;
                    }

                    if ($evaluation !== null) {
                        $classUpdate['grading_components'] = $evaluation['components'] ?? null;
                        $classUpdate['grade_symbol'] = $evaluation['symbol'];
                        $classUpdate['grade_outcome'] = $evaluation['outcome'];
                        $classUpdate['grade_quality_points'] = $evaluation['quality_points'];
                        $classUpdate['grading_policy_version_id'] = $policy['policy_version_id'] ?? null;
                    }

                    if (! empty($classUpdate)) {
                        $classEnrollment->update($classUpdate);
                    }
                }
            }

            EnrollmentWorkflowEvent::query()->create([
                'student_enrollment_id' => $subjectEnrollment->enrollment_id ?? 0,
                'actor_id' => $user->id,
                'event_type' => 'subject_grade_updated',
                'idempotency_key' => $scopedKey,
                'result' => [
                    'subject_enrollment_id' => $subjectEnrollment->id,
                    'grade' => $subjectEnrollment->grade !== null ? (float) $subjectEnrollment->grade : null,
                    'grade_symbol' => $subjectEnrollment->grade_symbol,
                    'grade_outcome' => $subjectEnrollment->grade_outcome,
                    'remarks' => $subjectEnrollment->remarks,
                ],
            ]);
        }, 3);

        return $this->buildResponse($subjectEnrollment->refresh(), $validated['idempotency_key'], false);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'subject_enrollment_id' => $schema->integer()->min(1)->required()->description('The ID of the subject_enrollment record.'),
            'grade' => $schema->number()->min(0)->max(100)->description('Official grade score (e.g. 1.0 - 5.0 or percentage score like 85.5).'),
            'prelim_grade' => $schema->number()->min(0)->max(100)->description('Optional prelim examination/term grade score.'),
            'midterm_grade' => $schema->number()->min(0)->max(100)->description('Optional midterm examination/term grade score.'),
            'finals_grade' => $schema->number()->min(0)->max(100)->description('Optional final examination/term grade score.'),
            'remarks' => $schema->string()->max(255)->description('Evaluation remarks (e.g. "Passed", "Failed", "Incomplete", "Dropped").'),
            'idempotency_key' => $schema->string()->min(1)->max(96)->required()->description('A unique key to guarantee safe replay.'),
        ];
    }

    private function buildResponse(SubjectEnrollment $se, string $idempotencyKey, bool $replayed): ResponseFactory
    {
        $se->loadMissing('subject');

        return Response::structured([
            'id' => $se->id,
            'enrollment_id' => $se->enrollment_id,
            'student_id' => $se->student_id,
            'subject' => [
                'id' => $se->subject_id,
                'code' => $se->subject?->code ?? $se->external_subject_code,
                'title' => $se->subject?->title ?? $se->external_subject_title,
            ],
            'grade' => $se->grade !== null ? (float) $se->grade : null,
            'grade_symbol' => $se->grade_symbol,
            'grade_outcome' => $se->grade_outcome,
            'grade_quality_points' => $se->grade_quality_points !== null ? (float) $se->grade_quality_points : null,
            'remarks' => $se->remarks,
            'replayed' => $replayed,
            'idempotency_key' => $idempotencyKey,
        ]);
    }
}
