<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Student;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\GradeReleaseClearance;
use App\Models\StudentHold;
use App\Services\GeneralSettingsService;
use App\Services\GradeReleaseService;
use App\Services\StudentHoldService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Inspect the authenticated student\'s active holds (registrar, finance, library, etc.) and grade-release clearance status for the current or requested term. Strictly self-scoped.')]
#[IsReadOnly]
final class GetStudentHoldsAndClearancesTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private ?StudentHoldService $holds = null,
        private ?GradeReleaseService $gradeRelease = null,
        private ?GeneralSettingsService $settings = null,
    ) {
        $this->holds ??= app(StudentHoldService::class);
        $this->gradeRelease ??= app(GradeReleaseService::class);
        $this->settings ??= app(GeneralSettingsService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForStudent();
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireRead($request);
        if (! $user->isStudentRole()) {
            throw new AuthorizationException('This tool is restricted to students.');
        }

        $student = $this->resolveStudentForCaller($user);

        $validated = $request->validate([
            'school_year' => ['nullable', 'string', 'regex:/^\d{4}\s?-\s?\d{4}$/'],
            'semester' => ['nullable', 'integer', 'in:1,2,3'],
        ]);

        $schoolYear = GeneralSettingsService::normalizeSchoolYear(
            (string) ($validated['school_year'] ?? $this->settings->getCurrentSchoolYearString()),
        );
        $semester = (int) ($validated['semester'] ?? $this->settings->getCurrentSemester());

        $activeHolds = $this->holds->activeHoldsForStudent((int) $student->id)
            ->map(fn (StudentHold $h): array => [
                'id' => $h->id,
                'office' => $h->office,
                'severity' => $h->severity,
                'title' => $h->title,
                'reason' => $h->reason,
                'blocks_enrollment' => (bool) $h->blocks_enrollment,
                'blocks_add_drop' => (bool) $h->blocks_add_drop,
                'blocks_grade_release' => (bool) $h->blocks_grade_release,
                'placed_at' => $h->placed_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $clearance = GradeReleaseClearance::query()
            ->where('student_id', $student->id)
            ->whereIn('school_year', $this->gradeRelease->yearVariants($schoolYear))
            ->where('semester', $semester)
            ->latest('id')
            ->first();

        return Response::structured([
            'student_id' => $student->id,
            'academic_period' => ['school_year' => $schoolYear, 'semester' => $semester],
            'active_holds_count' => count($activeHolds),
            'active_holds' => $activeHolds,
            'grade_release_clearance' => [
                'requires_clearance' => $this->gradeRelease->requiresClearance(),
                'is_cleared' => $clearance ? (bool) $clearance->is_cleared : null,
                'remarks' => $clearance?->remarks,
                'can_view_grades_for_period' => $this->gradeRelease->canViewPeriod($student, $schoolYear, $semester),
            ],
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'school_year' => $schema->string()->description('Optional school year (YYYY - YYYY). Defaults to current period.'),
            'semester' => $schema->integer()->enum([1, 2, 3])->description('Optional semester (1, 2, or 3). Defaults to current period.'),
        ];
    }
}
