<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Faculty;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\SubjectEnrollment;
use App\Services\ClassGradeReleaseStatusService;
use App\Services\GradeEvaluationService;
use App\Services\GradeReleaseService;
use App\Services\GradingSystemService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Encode draft term grades or submit final grades for a class owned by the authenticated faculty member using institutional grading policies. Refuses modification if grades are already verified or published. Final submission requires preview followed by confirm=true and idempotency_key.')]
#[IsDestructive]
#[IsIdempotent]
final class EncodeAndSubmitClassGradesTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private ?GradingSystemService $gradingSystem = null,
        private ?GradeEvaluationService $gradeEvaluation = null,
        private ?ClassGradeReleaseStatusService $classStatus = null,
        private ?GradeReleaseService $gradeRelease = null,
    ) {
        $this->gradingSystem ??= app(GradingSystemService::class);
        $this->gradeEvaluation ??= app(GradeEvaluationService::class);
        $this->classStatus ??= app(ClassGradeReleaseStatusService::class);
        $this->gradeRelease ??= app(GradeReleaseService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForFaculty();
    }

    public function handle(Request $request): ResponseFactory
    {
        $action = mb_strtolower((string) $request->get('action', 'preview'));

        ['faculty' => $faculty] = $action === 'preview'
            ? $this->requireFaculty($request)
            : $this->requireFacultyWrite($request);

        $school = $this->school(forMutation: $action !== 'preview');

        $validated = $request->validate([
            'action' => ['required', 'string', 'in:preview,save_draft,submit_final'],
            'class_id' => ['required', 'integer', 'min:1'],
            'entries' => ['nullable', 'array', 'max:200'],
            'entries.*.student_id' => ['required', 'integer', 'min:1'],
            'entries.*.prelim_grade' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'entries.*.midterm_grade' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'entries.*.finals_grade' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'entries.*.total_average' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'entries.*.remarks' => ['nullable', 'string', 'max:500'],
            'confirm' => ['nullable', 'boolean'],
            'idempotency_key' => ['nullable', 'string', 'min:1', 'max:96'],
        ]);

        $class = Classes::query()
            ->withoutSchoolScope()
            ->where('school_id', $school->id)
            ->findOrFail((int) $validated['class_id']);

        $this->assertFacultyOwnsClass($faculty, $class, $school);

        $readiness = $this->classStatus->summarize($class);
        if (($readiness['is_published'] ?? false) || ($readiness['published_count'] ?? 0) > 0) {
            return Response::structured([
                'error' => true,
                'message' => 'Grades for this class have already been published and are locked. Contact the Registrar for an official grade correction.',
            ]);
        }

        $policy = $this->gradingSystem->getConfig();
        $enrollments = ClassEnrollment::query()
            ->withoutSchoolScope()
            ->where('class_id', $class->id)
            ->where('status', true)
            ->with(['student' => fn ($q) => $q->withoutSchoolScope()->select('id', 'student_id', 'first_name', 'last_name')])
            ->get()
            ->keyBy('student_id');

        if ($enrollments->contains(fn (ClassEnrollment $ce): bool => (bool) $ce->is_grades_verified)) {
            return Response::structured([
                'error' => true,
                'message' => 'One or more grades in this class are already verified and locked by the Registrar.',
            ]);
        }

        $computed = [];
        foreach ($validated['entries'] ?? [] as $entry) {
            $sid = (int) $entry['student_id'];
            /** @var ClassEnrollment|null $ce */
            $ce = $enrollments->get($sid);
            if (! $ce instanceof ClassEnrollment) {
                return Response::structured([
                    'error' => true,
                    'message' => "Student {$sid} is not actively enrolled in class {$class->id}.",
                ]);
            }

            $prelim = array_key_exists('prelim_grade', $entry) ? $entry['prelim_grade'] : $ce->prelim_grade;
            $midterm = array_key_exists('midterm_grade', $entry) ? $entry['midterm_grade'] : $ce->midterm_grade;
            $finals = array_key_exists('finals_grade', $entry) ? $entry['finals_grade'] : $ce->finals_grade;
            $average = array_key_exists('total_average', $entry) && $entry['total_average'] !== null
                ? (float) $entry['total_average']
                : $this->computeAverage($prelim, $midterm, $finals);

            $eval = $average !== null ? $this->gradeEvaluation->evaluate($average, $policy) : null;

            $computed[] = [
                'class_enrollment_id' => $ce->id,
                'student_id' => $sid,
                'student_name' => $ce->student?->full_name,
                'prelim_grade' => $prelim !== null ? (float) $prelim : null,
                'midterm_grade' => $midterm !== null ? (float) $midterm : null,
                'finals_grade' => $finals !== null ? (float) $finals : null,
                'total_average' => $average,
                'grade_symbol' => $eval['symbol'] ?? $ce->grade_symbol,
                'grade_outcome' => $eval['outcome'] ?? $ce->grade_outcome,
                'grade_quality_points' => $eval['quality_points'] ?? $ce->grade_quality_points,
                'remarks' => $entry['remarks'] ?? $ce->remarks,
            ];
        }

        if ($action === 'preview' || ($action === 'submit_final' && ! (bool) ($validated['confirm'] ?? false))) {
            return Response::structured([
                'action' => $action === 'submit_final' ? 'submit_final_preview' : 'preview',
                'requires_confirmation' => $action === 'submit_final',
                'class_id' => $class->id,
                'entries_count' => count($computed),
                'computed_grades' => $computed,
                'readiness' => $readiness,
            ]);
        }

        $request->validate(['idempotency_key' => ['required', 'string', 'min:1', 'max:96']]);
        $cacheKey = "mcp:faculty_grades:{$school->id}:{$faculty->id}:{$action}:{$validated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $isFinal = $action === 'submit_final';

        DB::transaction(function () use ($class, $school, $computed, $isFinal, $enrollments): void {
            foreach ($computed as $row) {
                /** @var ClassEnrollment $ce */
                $ce = $enrollments->get($row['student_id']);
                $ce->forceFill([
                    'prelim_grade' => $row['prelim_grade'],
                    'midterm_grade' => $row['midterm_grade'],
                    'finals_grade' => $row['finals_grade'],
                    'total_average' => $row['total_average'],
                    'grade_symbol' => $row['grade_symbol'],
                    'grade_outcome' => $row['grade_outcome'],
                    'grade_quality_points' => $row['grade_quality_points'],
                    'remarks' => $row['remarks'],
                    'is_grades_finalized' => $isFinal ? true : (bool) $ce->is_grades_finalized,
                ])->save();

                if ($row['total_average'] !== null) {
                    SubjectEnrollment::query()
                        ->withoutSchoolScope()
                        ->where('school_id', $school->id)
                        ->where('class_id', $class->id)
                        ->where('student_id', $row['student_id'])
                        ->whereIn('school_year', $this->gradeRelease->yearVariants((string) $class->school_year))
                        ->where('semester', (int) $class->semester)
                        ->lockForUpdate()->get()->each(fn (SubjectEnrollment $enrollment) => $enrollment->update([
                            'grade' => $row['total_average'],
                            'grade_symbol' => $row['grade_symbol'],
                            'grade_outcome' => $row['grade_outcome'],
                            'grade_quality_points' => $row['grade_quality_points'],
                        ]));
                }
            }

            if ($isFinal && $computed === []) {
                foreach ($enrollments as $ce) {
                    $ce->forceFill(['is_grades_finalized' => true])->save();
                }
            }
        });

        $payload = [
            'success' => true,
            'action' => $action,
            'replayed' => false,
            'class_id' => $class->id,
            'updated_count' => count($computed),
            'finalized' => $isFinal,
            'readiness' => $this->classStatus->summarize($class->fresh() ?? $class),
        ];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['preview', 'save_draft', 'submit_final'])->required()->description('"preview" evaluates grades read-only; "save_draft" encodes draft scores; "submit_final" marks grades finalized for registrar review.'),
            'class_id' => $schema->integer()->min(1)->required()->description('Assigned class ID.'),
            'entries' => $schema->array()->items(
                $schema->object(fn ($s) => [
                    'student_id' => $s->integer()->min(1)->required(),
                    'prelim_grade' => $s->number(),
                    'midterm_grade' => $s->number(),
                    'finals_grade' => $s->number(),
                    'total_average' => $s->number(),
                    'remarks' => $s->string()->max(500),
                ])
            )->description('Grade entries for enrolled students.'),
            'confirm' => $schema->boolean()->description('Must be true for action="submit_final".'),
            'idempotency_key' => $schema->string()->min(1)->max(96)->description('Required for save_draft and submit_final.'),
        ];
    }

    private function computeAverage(mixed $prelim, mixed $midterm, mixed $finals): ?float
    {
        $parts = array_values(array_filter(
            [$prelim, $midterm, $finals],
            static fn (mixed $v): bool => $v !== null && is_numeric($v),
        ));

        if ($parts === []) {
            return null;
        }

        return round(array_sum(array_map('floatval', $parts)) / count($parts), 2);
    }
}
