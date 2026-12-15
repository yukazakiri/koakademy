<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Classes;
use App\Models\Student;
use App\Models\SubjectEnrollment;
use App\Services\ClassGradeReleaseStatusService;
use App\Services\GeneralSettingsService;
use App\Services\GradeReleaseNotificationService;
use App\Services\GradeReleaseService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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

#[Description('Inspect class or student grade-release readiness, update grade-release clearance, or publish/unpublish official term grades. Publishing or retracting grades requires Manage:GradeRelease, confirm=true, and idempotency_key.')]
#[IsDestructive]
#[IsIdempotent]
final class ManageGradeReleaseTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private ?GradeReleaseService $gradeRelease = null,
        private ?ClassGradeReleaseStatusService $classStatus = null,
        private ?GeneralSettingsService $settings = null,
    ) {
        $this->gradeRelease ??= app(GradeReleaseService::class);
        $this->classStatus ??= app(ClassGradeReleaseStatusService::class);
        $this->settings ??= app(GeneralSettingsService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin(['Manage:GradeRelease', 'manage_clearance', 'View:Student', 'ViewAny:Classes']);
    }

    public function handle(Request $request): ResponseFactory
    {
        $action = mb_strtolower((string) $request->get('action', 'status'));

        if ($action === 'status' || $action === 'preview_publish') {
            $user = $this->requireAdmin($request);
            $this->requireAnyPermission(
                $user,
                ['Manage:GradeRelease', 'manage_clearance', 'View:Student', 'ViewAny:Classes'],
                'You are not permitted to inspect grade-release status.'
            );

            return $action === 'status'
                ? $this->status($request)
                : $this->previewPublish($request);
        }

        $user = $this->requireAdminWrite($request);
        $school = $this->school(forMutation: true);

        if ($action === 'set_clearance') {
            $this->requireAnyPermission(
                $user,
                ['Manage:GradeRelease', 'manage_clearance'],
                'You are not permitted to update grade-release clearances.'
            );

            return $this->setClearance($request, $user, $school->id);
        }

        $this->requirePermission(
            $user,
            'Manage:GradeRelease',
            'You are not permitted to publish or retract official grades.'
        );

        return match ($action) {
            'publish' => $this->publish($request, $user, $school->id),
            'unpublish' => $this->unpublish($request, $user, $school->id),
            default => Response::structured(['error' => true, 'message' => "Unsupported action '{$action}'."]),
        };
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['status', 'preview_publish', 'publish', 'unpublish', 'set_clearance'])->required()->description('Operation to perform.'),
            'student_id' => $schema->string()->description('Student internal ID or student number (for student-level status, preview, publish, unpublish, or clearance).'),
            'class_id' => $schema->integer()->min(1)->description('Class ID (for class-level grade-release readiness summary).'),
            'school_year' => $schema->string()->description('Academic year (YYYY - YYYY). Defaults to current period.'),
            'semester' => $schema->integer()->enum([1, 2, 3])->description('Semester (1, 2, or 3). Defaults to current period.'),
            'is_cleared' => $schema->boolean()->description('Clearance state for set_clearance.'),
            'reason' => $schema->string()->max(2000)->description('Remarks for clearance, correction reason for republish, or mandatory reason for unpublish.'),
            'force' => $schema->boolean()->description('Force partial grade publication where supported. Default false.'),
            'confirm' => $schema->boolean()->description('Must be true to commit publish or unpublish.'),
            'idempotency_key' => $schema->string()->min(1)->max(96)->description('Idempotency key for mutations.'),
        ];
    }

    private function status(Request $request): ResponseFactory
    {
        $school = $this->school();
        $validated = $request->validate([
            'student_id' => ['nullable'],
            'class_id' => ['nullable', 'integer', 'min:1'],
            'school_year' => ['nullable', 'string', 'regex:/^\d{4}\s?-\s?\d{4}$/'],
            'semester' => ['nullable', 'integer', 'in:1,2,3'],
        ]);

        if (isset($validated['class_id'])) {
            $class = Classes::query()
                ->withoutSchoolScope()
                ->where('school_id', $school->id)
                ->findOrFail((int) $validated['class_id']);

            return Response::structured([
                'action' => 'status',
                'scope' => 'class',
                'class' => [
                    'id' => $class->id,
                    'subject_code' => $class->subject_code,
                    'section' => $class->section,
                ],
                'readiness' => $this->classStatus->summarize($class),
            ]);
        }

        if (filled($validated['student_id'] ?? null)) {
            $student = $this->resolveSchoolStudent($validated['student_id'], false, $school);
            if (! $student instanceof Student) {
                throw new ModelNotFoundException('Student not found in the active school.');
            }

            $schoolYear = GeneralSettingsService::normalizeSchoolYear(
                (string) ($validated['school_year'] ?? $this->settings->getCurrentSchoolYearString()),
            );
            $semester = (int) ($validated['semester'] ?? $this->settings->getCurrentSemester());

            return Response::structured([
                'action' => 'status',
                'scope' => 'student',
                'student' => ['id' => $student->id, 'student_number' => $student->student_id, 'name' => $student->full_name],
                'academic_period' => ['school_year' => $schoolYear, 'semester' => $semester],
                'requires_publish' => $this->gradeRelease->requiresPublish(),
                'requires_clearance' => $this->gradeRelease->requiresClearance(),
                'can_student_view_period' => $this->gradeRelease->canViewPeriod($student, $schoolYear, $semester),
            ]);
        }

        $schoolYear = GeneralSettingsService::normalizeSchoolYear(
            (string) ($validated['school_year'] ?? $this->settings->getCurrentSchoolYearString()),
        );
        $semester = (int) ($validated['semester'] ?? $this->settings->getCurrentSemester());

        $classes = Classes::query()
            ->withoutSchoolScope()
            ->where('school_id', $school->id)
            ->forAcademicPeriod($schoolYear, $semester)
            ->orderBy('subject_code')
            ->limit(30)
            ->get();

        $summaries = $classes->map(fn (Classes $c): array => [
            'class_id' => $c->id,
            'subject_code' => $c->subject_code,
            'section' => $c->section,
            ...$this->classStatus->summarize($c),
        ])->values()->all();

        return Response::structured([
            'action' => 'status',
            'scope' => 'term_classes',
            'academic_period' => ['school_year' => $schoolYear, 'semester' => $semester],
            'classes_checked' => count($summaries),
            'classes' => $summaries,
        ]);
    }

    private function previewPublish(Request $request): ResponseFactory
    {
        $school = $this->school();
        $validated = $request->validate([
            'student_id' => ['required'],
            'school_year' => ['nullable', 'string', 'regex:/^\d{4}\s?-\s?\d{4}$/'],
            'semester' => ['nullable', 'integer', 'in:1,2,3'],
        ]);

        $student = $this->resolveSchoolStudent($validated['student_id'], false, $school);
        if (! $student instanceof Student) {
            throw new ModelNotFoundException('Student not found in the active school.');
        }

        $schoolYear = GeneralSettingsService::normalizeSchoolYear(
            (string) ($validated['school_year'] ?? $this->settings->getCurrentSchoolYearString()),
        );
        $semester = (int) ($validated['semester'] ?? $this->settings->getCurrentSemester());

        $subjects = SubjectEnrollment::query()
            ->withoutSchoolScope()
            ->where('school_id', $school->id)
            ->where('student_id', $student->id)
            ->whereIn('school_year', $this->gradeRelease->yearVariants($schoolYear))
            ->where('semester', $semester)
            ->get(['id', 'subject_id', 'grade', 'grade_symbol']);

        $gradedCount = $subjects->filter(fn ($s): bool => $s->grade !== null || $s->grade_symbol !== null)->count();

        return Response::structured([
            'action' => 'preview_publish',
            'requires_confirmation' => true,
            'student' => ['id' => $student->id, 'student_number' => $student->student_id, 'name' => $student->full_name],
            'academic_period' => ['school_year' => $schoolYear, 'semester' => $semester],
            'total_subjects' => $subjects->count(),
            'graded_subjects' => $gradedCount,
            'ungraded_subjects' => max(0, $subjects->count() - $gradedCount),
            'can_student_view_now' => $this->gradeRelease->canViewPeriod($student, $schoolYear, $semester),
            'requires_clearance' => $this->gradeRelease->requiresClearance(),
        ]);
    }

    private function setClearance(Request $request, \App\Models\User $user, int $schoolId): ResponseFactory
    {
        $validated = $request->validate([
            'student_id' => ['required'],
            'school_year' => ['nullable', 'string', 'regex:/^\d{4}\s?-\s?\d{4}$/'],
            'semester' => ['nullable', 'integer', 'in:1,2,3'],
            'is_cleared' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        $cacheKey = "mcp:grade_clearance:{$schoolId}:{$validated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $student = $this->resolveSchoolStudent($validated['student_id']);
        if (! $student instanceof Student) {
            throw new ModelNotFoundException('Student not found in the active school.');
        }

        $schoolYear = GeneralSettingsService::normalizeSchoolYear(
            (string) ($validated['school_year'] ?? $this->settings->getCurrentSchoolYearString()),
        );
        $semester = (int) ($validated['semester'] ?? $this->settings->getCurrentSemester());

        $this->gradeRelease->updateClearance(
            $student,
            $schoolYear,
            $semester,
            (bool) $validated['is_cleared'],
            $validated['reason'] ?? null,
            $user,
        );

        $payload = [
            'success' => true,
            'action' => 'set_clearance',
            'replayed' => false,
            'student_id' => $student->id,
            'school_year' => $schoolYear,
            'semester' => $semester,
            'is_cleared' => (bool) $validated['is_cleared'],
            'can_student_view_period' => $this->gradeRelease->canViewPeriod($student, $schoolYear, $semester),
        ];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    private function publish(Request $request, \App\Models\User $user, int $schoolId): ResponseFactory
    {
        $validated = $request->validate([
            'student_id' => ['required'],
            'school_year' => ['nullable', 'string', 'regex:/^\d{4}\s?-\s?\d{4}$/'],
            'semester' => ['nullable', 'integer', 'in:1,2,3'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'force' => ['nullable', 'boolean'],
            'confirm' => ['nullable', 'boolean'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        if (! (bool) ($validated['confirm'] ?? false)) {
            return $this->previewPublish($request);
        }

        $cacheKey = "mcp:grade_publish:{$schoolId}:{$validated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $student = $this->resolveSchoolStudent($validated['student_id']);
        if (! $student instanceof Student) {
            throw new ModelNotFoundException('Student not found in the active school.');
        }

        $schoolYear = GeneralSettingsService::normalizeSchoolYear(
            (string) ($validated['school_year'] ?? $this->settings->getCurrentSchoolYearString()),
        );
        $semester = (int) ($validated['semester'] ?? $this->settings->getCurrentSemester());

        $result = DB::transaction(function () use ($student, $schoolYear, $semester, $user, $validated): array {
            $published = $this->gradeRelease->publish(
                $student,
                $schoolYear,
                $semester,
                $user,
                $validated['reason'] ?? null,
                (bool) ($validated['force'] ?? false),
            );
            if ($published['changed'] && $this->gradeRelease->canViewPeriod($student, $schoolYear, $semester)) {
                DB::afterCommit(fn () => app(GradeReleaseNotificationService::class)->send($published['release'], $student));
            }

            return $published;
        });

        $payload = [
            'success' => true,
            'action' => 'publish',
            'replayed' => false,
            'student_id' => $student->id,
            'school_year' => $schoolYear,
            'semester' => $semester,
            'changed' => (bool) ($result['changed'] ?? false),
            'forced' => (bool) ($result['forced'] ?? false),
            'graded_count' => $result['graded_count'] ?? null,
            'total_count' => $result['total_count'] ?? null,
            'can_student_view_period' => $this->gradeRelease->canViewPeriod($student, $schoolYear, $semester),
        ];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    private function unpublish(Request $request, \App\Models\User $user, int $schoolId): ResponseFactory
    {
        $validated = $request->validate([
            'student_id' => ['required'],
            'school_year' => ['nullable', 'string', 'regex:/^\d{4}\s?-\s?\d{4}$/'],
            'semester' => ['nullable', 'integer', 'in:1,2,3'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
            'confirm' => ['nullable', 'boolean'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        $student = $this->resolveSchoolStudent($validated['student_id']);
        if (! $student instanceof Student) {
            throw new ModelNotFoundException('Student not found in the active school.');
        }

        $schoolYear = GeneralSettingsService::normalizeSchoolYear(
            (string) ($validated['school_year'] ?? $this->settings->getCurrentSchoolYearString()),
        );
        $semester = (int) ($validated['semester'] ?? $this->settings->getCurrentSemester());

        if (! (bool) ($validated['confirm'] ?? false)) {
            return Response::structured([
                'action' => 'unpublish_preview',
                'requires_confirmation' => true,
                'message' => 'Re-run with confirm=true to retract published grades for this student and term.',
                'student_id' => $student->id,
                'school_year' => $schoolYear,
                'semester' => $semester,
                'reason' => mb_trim((string) $validated['reason']),
            ]);
        }

        $cacheKey = "mcp:grade_unpublish:{$schoolId}:{$validated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $this->gradeRelease->unpublish($student, $schoolYear, $semester, $user, (string) $validated['reason']);

        $payload = [
            'success' => true,
            'action' => 'unpublish',
            'replayed' => false,
            'student_id' => $student->id,
            'school_year' => $schoolYear,
            'semester' => $semester,
            'reason' => mb_trim((string) $validated['reason']),
        ];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }
}
