<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\ClassEnrollmentFormRequest;
use App\Http\Requests\VerifyClassGradesRequest;
use App\Http\Resources\ClassEnrollmentResource;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Faculty;
use App\Models\User;
use App\Policies\ClassEnrollmentPolicy;
use App\Services\BulkActivityLogger;
use App\Services\GradeComputationService;
use App\Services\GradeEvaluationService;
use App\Services\GradingSystemService;
use App\Support\BulkChunk;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Class Enrollment API Controller
 *
 * Provides REST API endpoints for managing student enrollments in classes
 * and their grades. All endpoints are protected by Sanctum authentication middleware.
 */
final class ClassEnrollmentController extends Controller
{
    /**
     * Display a listing of class enrollments.
     */
    public function index(Request $request): AnonymousResourceCollection|JsonResponse
    {
        $this->authorize('viewAny', ClassEnrollment::class);

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        // Filtering on unreleased grade state would reveal draft information.
        if ($user->isStudentRole()) {
            abort_if($request->hasAny(['has_grades', 'is_finalized', 'is_verified']), 403);
        }

        $query = ClassEnrollment::with(['class', 'student'])->orderBy('created_at', 'desc');

        $isPrivileged = $user->can('ViewAny:ClassEnrollment')
            || in_array($user->role, [
                UserRole::Developer,
                UserRole::SuperAdmin,
                UserRole::Admin,
                UserRole::Registrar,
                UserRole::AssistantRegistrar,
            ], true);

        if (! $isPrivileged) {
            $policy = app(ClassEnrollmentPolicy::class);
            if ($user->isFaculty()) {
                $faculty = $this->resolveAuthenticatedFaculty($user);
                if ($faculty) {
                    $query->whereHas('class', fn ($q) => $q->where('faculty_id', $faculty->id));
                } else {
                    $query->whereRaw('0 = 1');
                }
            } elseif ($user->isStudentRole()) {
                $student = $policy->resolveAuthenticatedStudent($user);
                if ($student) {
                    $query->where('student_id', $student->id);
                } else {
                    $query->whereRaw('0 = 1');
                }
            } else {
                $query->whereRaw('0 = 1');
            }
        }

        // Filter by class_id if provided
        if ($request->has('class_id')) {
            $query->where('class_id', $request->input('class_id'));
        }

        // Filter by student_id if provided
        if ($request->has('student_id')) {
            $query->where('student_id', $request->input('student_id'));
        }

        // Filter by canonical enrollment_status and/or legacy status
        $this->applyStatusFilters($request, $query);

        // Filter by has_grades flag
        if ($request->has('has_grades')) {
            $hasGrades = $request->boolean('has_grades');
            if ($hasGrades) {
                $query->whereNotNull('total_average');
            } else {
                $query->whereNull('total_average');
            }
        }

        // Filter by is_finalized flag
        if ($request->has('is_finalized')) {
            $query->where('is_grades_finalized', $request->boolean('is_finalized'));
        }

        // Filter by is_verified flag
        if ($request->has('is_verified')) {
            $query->where('is_grades_verified', $request->boolean('is_verified'));
        }

        // Search by student name or ID
        if ($request->has('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search): void {
                $q->whereLike('student_id', "%{$search}%")
                    ->orWhereHas('student', function ($studentQuery) use ($search): void {
                        $studentQuery->whereLike('first_name', "%{$search}%")
                            ->orWhereLike('last_name', "%{$search}%")
                            ->orWhereLike('student_id', "%{$search}%");
                    });
            });
        }

        // Paginate results
        $perPage = ApiPagination::perPage($request->input('per_page'));

        $enrollments = $query->paginate($perPage);

        return ClassEnrollmentResource::collection($enrollments);
    }

    /**
     * Store a newly created class enrollment.
     *
     * @param  ClassEnrollmentFormRequest  $request  The validated enrollment form request.
     * @return JsonResponse JSON response with the created resource or error.
     *
     * @throws ValidationException
     */
    public function store(ClassEnrollmentFormRequest $request): JsonResponse
    {
        $classId = (int) $request->input('class_id');
        $class = Classes::findOrFail($classId);
        $this->authorizeAction('create', $class);

        try {
            $validated = $request->validated();
            $statusAttributes = ClassEnrollment::resolveStatusAttributes(
                enrollmentStatusInput: $validated['enrollment_status'] ?? null,
                hasEnrollmentStatus: array_key_exists('enrollment_status', $validated),
                statusInput: $validated['status'] ?? null,
                hasStatus: array_key_exists('status', $validated),
            );
            $payload = [
                ...Arr::except($validated, ['status', 'enrollment_status']),
                ...$statusAttributes,
            ];

            // Check if student is already enrolled in this class
            $existingEnrollment = ClassEnrollment::where('class_id', $payload['class_id'])
                ->where('student_id', $payload['student_id'])
                ->first();

            if ($existingEnrollment) {
                return response()->json([
                    'message' => 'Student is already enrolled in this class',
                    'data' => null,
                ], 422);
            }

            $enrollment = app(\App\Services\ClassEnrollmentService::class)->enrollOnce(
                (int) $payload['student_id'],
                (int) $payload['class_id'],
                $payload,
            );
            $enrollment->load(['class', 'student']);

            return response()->json([
                'message' => 'Class enrollment created successfully',
                'data' => new ClassEnrollmentResource($enrollment),
            ], 201);

        } catch (Exception $e) {
            return response()->json([
                'message' => 'Failed to create class enrollment',
                'error' => config('app.debug') ? $e->getMessage() : 'An internal server error occurred.',
            ], 500);
        }
    }

    /**
     * Display the specified class enrollment.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $query = ClassEnrollment::with(['class', 'student', 'verifier']);

        if ($request->boolean('with_trashed', false)) {
            $query->withTrashed();
        }

        $enrollment = $query->find($id);

        if (! $enrollment) {
            return response()->json([
                'message' => 'Class enrollment not found',
                'data' => null,
            ], 404);
        }

        $this->authorize('view', $enrollment);

        return response()->json([
            'message' => 'Class enrollment retrieved successfully',
            'data' => new ClassEnrollmentResource($enrollment),
        ]);
    }

    /**
     * Update the specified class enrollment.
     *
     * @param  ClassEnrollmentFormRequest  $request  The validated enrollment form request.
     * @param  int  $id  The class enrollment record ID.
     * @param  GradingSystemService  $gradingSystem  Grading system configuration service.
     * @param  GradeEvaluationService  $gradeEvaluation  Grade calculation service.
     * @return JsonResponse JSON response with updated resource or error.
     *
     * @throws ValidationException
     */
    public function update(ClassEnrollmentFormRequest $request, int $id, GradingSystemService $gradingSystem, GradeEvaluationService $gradeEvaluation): JsonResponse
    {
        $enrollment = ClassEnrollment::with('class')->findOrFail($id);
        $this->authorizeAction('update', $enrollment);
        $validated = $request->validated();

        if (isset($validated['class_id']) && (int) $validated['class_id'] !== (int) $enrollment->class_id) {
            $destinationClass = Classes::findOrFail((int) $validated['class_id']);
            $this->authorizeAction('update', $destinationClass);
        }

        try {
            $policy = $gradingSystem->ensureConfig();
            if ($policy['input_type'] !== 'numeric') {
                return response()->json([
                    'message' => 'Symbolic grading policies require a final symbol workflow.',
                ], 422);
            }

            // Calculate the final grade from the active school's configured components.
            if (isset($validated['prelim_grade']) || isset($validated['midterm_grade']) || isset($validated['finals_grade'])) {
                $prelim = $validated['prelim_grade'] ?? $enrollment->prelim_grade;
                $midterm = $validated['midterm_grade'] ?? $enrollment->midterm_grade;
                $finals = $validated['finals_grade'] ?? $enrollment->finals_grade;

                $evaluation = $gradeEvaluation->calculate([
                    'prelim' => $prelim,
                    'midterm' => $midterm,
                    'final' => $finals,
                ], $policy);
                $validated['total_average'] = $evaluation['numeric_grade'];
                $validated['grading_components'] = $evaluation['components'];
                $validated['grade_symbol'] = $evaluation['symbol'];
                $validated['grade_outcome'] = $evaluation['outcome'];
                $validated['grade_quality_points'] = $evaluation['quality_points'];
                $validated['grading_policy_version_id'] = $policy['policy_version_id'] ?? null;
            }

            $statusAttributes = ClassEnrollment::resolveStatusAttributes(
                enrollmentStatusInput: $validated['enrollment_status'] ?? null,
                hasEnrollmentStatus: array_key_exists('enrollment_status', $validated),
                statusInput: $validated['status'] ?? null,
                hasStatus: array_key_exists('status', $validated),
                existing: $enrollment,
            );
            $updatePayload = [
                ...Arr::except($validated, ['status', 'enrollment_status']),
                ...$statusAttributes,
            ];

            $enrollment->update($updatePayload);
            $enrollment->load(['class', 'student']);

            return response()->json([
                'message' => 'Class enrollment updated successfully',
                'data' => new ClassEnrollmentResource($enrollment->fresh()),
            ], 200);

        } catch (Exception $e) {
            return response()->json([
                'message' => 'Failed to update class enrollment',
                'error' => config('app.debug') ? $e->getMessage() : 'An internal server error occurred.',
            ], 500);
        }
    }

    /**
     * Remove the specified class enrollment (soft delete).
     *
     * @param  int  $id  The class enrollment record ID.
     * @return JsonResponse JSON confirmation of deletion or error.
     */
    public function destroy(int $id): JsonResponse
    {
        $enrollment = ClassEnrollment::with('class')->findOrFail($id);
        $this->authorizeAction('delete', $enrollment);

        try {
            $enrollment->delete();

            return response()->json([
                'message' => 'Class enrollment deleted successfully',
            ], 200);

        } catch (Exception $e) {
            return response()->json([
                'message' => 'Failed to delete class enrollment',
                'error' => config('app.debug') ? $e->getMessage() : 'An internal server error occurred.',
            ], 500);
        }
    }

    /**
     * Restore a soft-deleted class enrollment.
     *
     * @param  int  $id  The class enrollment record ID.
     * @return JsonResponse JSON response with restored resource or error.
     */
    public function restore(int $id): JsonResponse
    {
        $enrollment = ClassEnrollment::onlyTrashed()->with('class')->findOrFail($id);
        $this->authorizeAction('restore', $enrollment);

        try {
            $enrollment->restore();
            $enrollment->load(['class', 'student']);

            return response()->json([
                'message' => 'Class enrollment restored successfully',
                'data' => new ClassEnrollmentResource($enrollment->fresh()),
            ], 200);

        } catch (Exception $e) {
            return response()->json([
                'message' => 'Failed to restore class enrollment',
                'error' => config('app.debug') ? $e->getMessage() : 'An internal server error occurred.',
            ], 500);
        }
    }

    /**
     * Force delete a class enrollment permanently.
     *
     * @param  int  $id  The class enrollment record ID.
     * @return JsonResponse JSON confirmation of permanent deletion or error.
     */
    public function forceDestroy(int $id): JsonResponse
    {
        $enrollment = ClassEnrollment::withTrashed()->with('class')->findOrFail($id);
        $this->authorizeAction('forceDelete', $enrollment);

        try {
            $enrollment->forceDelete();

            return response()->json([
                'message' => 'Class enrollment permanently deleted',
            ], 200);

        } catch (Exception $e) {
            return response()->json([
                'message' => 'Failed to permanently delete class enrollment',
                'error' => config('app.debug') ? $e->getMessage() : 'An internal server error occurred.',
            ], 500);
        }
    }

    /**
     * Update grades for a class enrollment.
     *
     * @param  ClassEnrollmentFormRequest  $request  The validated enrollment form request.
     * @param  int  $id  The class enrollment record ID.
     * @param  GradingSystemService  $gradingSystem  Grading system configuration service.
     * @param  GradeEvaluationService  $gradeEvaluation  Grade calculation service.
     * @return JsonResponse JSON response with updated grade data or error.
     */
    public function updateGrades(ClassEnrollmentFormRequest $request, int $id, GradingSystemService $gradingSystem, GradeEvaluationService $gradeEvaluation): JsonResponse
    {
        $enrollment = ClassEnrollment::with('class')->findOrFail($id);
        $this->authorizeGradeWrite($enrollment);

        try {
            $validated = Arr::only($request->validated(), [
                'prelim_grade',
                'midterm_grade',
                'finals_grade',
                'total_average',
            ]);
            $policy = $gradingSystem->getConfig();

            if ($policy['input_type'] !== 'numeric') {
                return response()->json(['message' => 'Symbolic grading policies require a final symbol workflow.'], 422);
            }

            // Calculate total average if all individual grades are provided
            if (isset($validated['prelim_grade']) || isset($validated['midterm_grade']) || isset($validated['finals_grade'])) {
                $prelim = $validated['prelim_grade'] ?? $enrollment->prelim_grade;
                $midterm = $validated['midterm_grade'] ?? $enrollment->midterm_grade;
                $finals = $validated['finals_grade'] ?? $enrollment->finals_grade;

                $evaluation = $gradeEvaluation->calculate(['prelim' => $prelim, 'midterm' => $midterm, 'final' => $finals], $policy);
                $validated['total_average'] = $evaluation['numeric_grade'];
                $validated['grading_components'] = $evaluation['components'];
                $validated['grade_symbol'] = $evaluation['symbol'];
                $validated['grade_outcome'] = $evaluation['outcome'];
                $validated['grade_quality_points'] = $evaluation['quality_points'];
                $validated['grading_policy_version_id'] = $policy['policy_version_id'] ?? null;
            }

            $enrollment->update($validated);
            $enrollment->load(['class', 'student']);

            return response()->json([
                'message' => 'Grades updated successfully',
                'data' => new ClassEnrollmentResource($enrollment->fresh()),
            ], 200);

        } catch (Exception $e) {
            return response()->json([
                'message' => 'Failed to update grades',
                'error' => config('app.debug') ? $e->getMessage() : 'An internal server error occurred.',
            ], 500);
        }
    }

    /**
     * Finalize grades for a class enrollment.
     *
     * @param  int  $id  The class enrollment record ID.
     * @param  GradeComputationService  $gradeComputation  Grade computation service.
     * @return JsonResponse JSON response confirming grade finalization or error.
     */
    public function finalizeGrades(int $id, GradeComputationService $gradeComputation): JsonResponse
    {
        $enrollment = ClassEnrollment::with('class')->findOrFail($id);
        $this->authorizeGradeWrite($enrollment);

        try {
            // Check if all required grades are present
            if ($enrollment->prelim_grade === null || $enrollment->midterm_grade === null || $enrollment->finals_grade === null) {
                return response()->json([
                    'message' => 'Cannot finalize grades. All individual grades (prelim, midterm, finals) must be entered first.',
                    'data' => null,
                ], 422);
            }

            // Calculate total average if not already calculated
            if ($enrollment->total_average === null) {
                $enrollment->total_average = $gradeComputation->totalAverage(
                    (float) $enrollment->prelim_grade,
                    (float) $enrollment->midterm_grade,
                    (float) $enrollment->finals_grade,
                );
            }

            $enrollment->is_grades_finalized = true;
            $enrollment->save();
            $enrollment->load(['class', 'student']);

            return response()->json([
                'message' => 'Grades finalized successfully',
                'data' => new ClassEnrollmentResource($enrollment->fresh()),
            ], 200);

        } catch (Exception $e) {
            return response()->json([
                'message' => 'Failed to finalize grades',
                'error' => config('app.debug') ? $e->getMessage() : 'An internal server error occurred.',
            ], 500);
        }
    }

    /**
     * Verify grades for a class enrollment.
     *
     * @param  VerifyClassGradesRequest  $request  The verified grade request with optional notes.
     * @param  int  $id  The class enrollment record ID.
     * @return JsonResponse JSON response confirming grade verification or error.
     */
    public function verifyGrades(VerifyClassGradesRequest $request, int $id): JsonResponse
    {
        $enrollment = ClassEnrollment::with('class')->findOrFail($id);
        $this->authorizeGradeWrite($enrollment);

        try {
            // Check if grades are finalized
            if (! $enrollment->is_grades_finalized) {
                return response()->json([
                    'message' => 'Cannot verify grades. Grades must be finalized first.',
                    'data' => null,
                ], 422);
            }

            $verifierId = Auth::id();
            $verificationNotes = $request->verificationNotes();

            // Keep the write atomic: any failure below rolls the row back instead of
            // leaving a partially verified enrollment behind a 500 response.
            DB::transaction(function () use ($enrollment, $verifierId, $verificationNotes): void {
                $enrollment->is_grades_verified = true;
                $enrollment->verified_by = $verifierId === null ? null : (int) $verifierId;
                $enrollment->verified_at = now();
                $enrollment->verification_notes = $verificationNotes;

                $enrollment->save();
                $enrollment->load(['class', 'student', 'verifier']);
            });

            return response()->json([
                'message' => 'Grades verified successfully',
                'data' => new ClassEnrollmentResource($enrollment->fresh(['class', 'student', 'verifier'])),
            ], 200);

        } catch (Exception $e) {
            return response()->json([
                'message' => 'Failed to verify grades',
                'error' => config('app.debug') ? $e->getMessage() : 'An internal server error occurred.',
            ], 500);
        }
    }

    /**
     * Get enrollments by class.
     */
    public function byClass(int $classId, Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $class = Classes::findOrFail($classId);

        $isPrivileged = $user->can('ViewAny:ClassEnrollment')
            || in_array($user->role, [
                UserRole::Developer,
                UserRole::SuperAdmin,
                UserRole::Admin,
                UserRole::Registrar,
                UserRole::AssistantRegistrar,
            ], true);

        abort_unless($isPrivileged || ($user->isFaculty() && $this->ownsClass($user, $class)), 403);

        $query = ClassEnrollment::where('class_id', $classId)
            ->with(['class', 'student'])
            ->orderBy('created_at', 'desc');

        // Filter by canonical enrollment_status and/or legacy status
        $this->applyStatusFilters($request, $query);

        // Paginate results
        $perPage = ApiPagination::perPage($request->input('per_page'));

        $enrollments = $query->paginate($perPage);

        return ClassEnrollmentResource::collection($enrollments);
    }

    /**
     * Get grade statistics for a class.
     */
    public function gradeStatistics(int $classId): JsonResponse
    {
        $user = request()->user();
        abort_unless($user instanceof User, 401);

        $class = Classes::findOrFail($classId);

        $isPrivileged = $user->can('ViewAny:ClassEnrollment')
            || in_array($user->role, [
                UserRole::Developer,
                UserRole::SuperAdmin,
                UserRole::Admin,
                UserRole::Registrar,
                UserRole::AssistantRegistrar,
            ], true);

        abort_unless($isPrivileged || ($user->isFaculty() && $this->ownsClass($user, $class)), 403);

        try {
            $enrollments = ClassEnrollment::where('class_id', $classId)
                ->whereNotNull('total_average')
                ->get();

            if ($enrollments->isEmpty()) {
                return response()->json([
                    'message' => 'No graded enrollments found for this class',
                    'data' => null,
                ], 404);
            }

            $grades = $enrollments
                ->pluck('total_average')
                ->filter(static fn (mixed $v): bool => is_numeric($v))
                ->map(static fn (mixed $v): float => (float) $v)
                ->values();

            $gradingConfig = app(GradingSystemService::class)->getConfig();
            $gradeEvaluation = app(GradeEvaluationService::class);
            $direction = (string) ($gradingConfig['direction'] ?? 'higher_is_better');
            $passingGrade = (float) ($gradingConfig['passing_grade'] ?? ($direction === 'lower_is_better' ? 3.0 : 75.0));

            $passingCount = $grades->filter(static function (float $grade) use ($gradeEvaluation, $gradingConfig, $direction, $passingGrade): bool {
                $evaluation = $gradeEvaluation->evaluate($grade, $gradingConfig);
                if (isset($evaluation['outcome'])) {
                    return in_array($evaluation['outcome'], ['passed', 'pass'], true);
                }

                return $direction === 'lower_is_better'
                    ? $grade <= $passingGrade
                    : $grade >= $passingGrade;
            })->count();

            $distribution = $direction === 'lower_is_better'
                ? [
                    'Excellent (1.00-1.50)' => $grades->filter(static fn (float $g): bool => $g >= 1.0 && $g <= 1.5)->count(),
                    'Good (1.51-2.25)' => $grades->filter(static fn (float $g): bool => $g > 1.5 && $g <= 2.25)->count(),
                    'Satisfactory (2.26-3.00)' => $grades->filter(static fn (float $g): bool => $g > 2.25 && $g <= 3.0)->count(),
                    'Conditional (3.01-4.00)' => $grades->filter(static fn (float $g): bool => $g > 3.0 && $g <= 4.0)->count(),
                    'Failing (Above 4.00)' => $grades->filter(static fn (float $g): bool => $g > 4.0)->count(),
                ]
                : [
                    'A (93-100)' => $grades->filter(static fn (float $g): bool => $g >= 93.0 && $g <= 100.0)->count(),
                    'B (85-92)' => $grades->filter(static fn (float $g): bool => $g >= 85.0 && $g < 93.0)->count(),
                    'C (77-84)' => $grades->filter(static fn (float $g): bool => $g >= 77.0 && $g < 85.0)->count(),
                    'D (70-76)' => $grades->filter(static fn (float $g): bool => $g >= 70.0 && $g < 77.0)->count(),
                    'F (Below 70)' => $grades->filter(static fn (float $g): bool => $g < 70.0)->count(),
                ];

            $stats = [
                'class_id' => $classId,
                'class_section' => $class->section,
                'total_students' => $grades->count(),
                'highest_grade' => $grades->max(),
                'lowest_grade' => $grades->min(),
                'average_grade' => round((float) $grades->avg(), 2),
                'median_grade' => round((float) $grades->sort()->values()->median(), 2),
                'grade_distribution' => $distribution,
                'passing_threshold' => $passingGrade,
                'grading_direction' => $direction,
                'passing_rate' => $grades->count() > 0 ? round(($passingCount / $grades->count()) * 100, 2) : 0.0,
            ];

            return response()->json([
                'message' => 'Grade statistics retrieved successfully',
                'data' => $stats,
            ], 200);

        } catch (Exception $e) {
            return response()->json([
                'message' => 'Failed to retrieve grade statistics',
                'error' => config('app.debug') ? $e->getMessage() : 'An internal server error occurred.',
            ], 500);
        }
    }

    /**
     * Bulk update grades for multiple enrollments.
     *
     * Every enrollment is read with a single query, written back with an
     * upsert inside a transaction and processed in chunks, so the number of
     * statements stays constant instead of growing with the class size.
     */
    public function bulkUpdateGrades(
        Request $request,
        int $classId,
        GradeComputationService $gradeComputation,
        BulkActivityLogger $activityLogger,
    ): JsonResponse {
        $class = Classes::findOrFail($classId);
        $this->authorizeGradeWrite($class);

        $request->validate([
            'grades' => 'required|array',
            'grades.*.enrollment_id' => 'required|exists:class_enrollments,id',
            'grades.*.prelim_grade' => 'nullable|numeric|min:0|max:100',
            'grades.*.midterm_grade' => 'nullable|numeric|min:0|max:100',
            'grades.*.finals_grade' => 'nullable|numeric|min:0|max:100',
        ]);

        try {
            $gradeRows = $request->input('grades', []);

            $enrollmentIds = array_map(
                static fn (array $gradeData): int => (int) $gradeData['enrollment_id'],
                $gradeRows
            );

            // Read every target enrollment with one query per chunk instead
            // of one lookup (plus one relation load) per student.
            $enrollments = collect();

            foreach (BulkChunk::of($enrollmentIds) as $chunk) {
                $enrollments = $enrollments->merge(
                    ClassEnrollment::query()
                        ->where('class_id', $classId)
                        ->whereIn('id', $chunk)
                        ->get()
                );
            }

            $enrollments = $enrollments->keyBy('id');

            $errors = [];
            $rows = [];
            $changes = [];

            foreach ($gradeRows as $gradeData) {
                $enrollmentId = (int) $gradeData['enrollment_id'];
                $enrollment = $enrollments->get($enrollmentId);

                if (! $enrollment instanceof ClassEnrollment) {
                    $errors[] = [
                        'enrollment_id' => $enrollmentId,
                        'error' => 'Class enrollment not found for the given class.',
                    ];

                    continue;
                }

                $payload = [
                    'prelim_grade' => array_key_exists('prelim_grade', $gradeData)
                        ? $gradeData['prelim_grade']
                        : $enrollment->prelim_grade,
                    'midterm_grade' => array_key_exists('midterm_grade', $gradeData)
                        ? $gradeData['midterm_grade']
                        : $enrollment->midterm_grade,
                    'finals_grade' => array_key_exists('finals_grade', $gradeData)
                        ? $gradeData['finals_grade']
                        : $enrollment->finals_grade,
                ];

                // Calculate total average if all grades are provided
                if (isset($payload['prelim_grade'], $payload['midterm_grade'], $payload['finals_grade'])) {
                    $payload['total_average'] = $gradeComputation->totalAverage(
                        (float) $payload['prelim_grade'],
                        (float) $payload['midterm_grade'],
                        (float) $payload['finals_grade'],
                    );
                } else {
                    $payload['total_average'] = $enrollment->total_average;
                }

                $rows[] = ['id' => $enrollmentId, ...$this->upsertRow($enrollment), ...$payload];
                $changes[$enrollmentId] = [
                    'model' => $enrollment,
                    'old' => $enrollment->getRawOriginal(),
                    'new' => [...$enrollment->getRawOriginal(), ...$payload],
                ];
            }

            if ($rows !== []) {
                DB::transaction(function () use ($rows, $changes, $activityLogger): void {
                    foreach (array_chunk($rows, BulkChunk::size()) as $chunk) {
                        ClassEnrollment::upsert(
                            $chunk,
                            ['id'],
                            ['prelim_grade', 'midterm_grade', 'finals_grade', 'total_average', 'updated_at'],
                        );
                    }

                    // A bulk write never fires Eloquent events, so the audit
                    // trail is written back explicitly.
                    foreach ($changes as $change) {
                        $activityLogger->updated($change['model'], $change['old'], $change['new']);
                    }
                });
            }

            $updated = [];

            if ($enrollments->isNotEmpty()) {
                $refreshed = collect();

                foreach (BulkChunk::of($enrollments->keys()->all()) as $chunk) {
                    $refreshed = $refreshed->merge(
                        ClassEnrollment::query()
                            ->with('student')
                            ->whereIn('id', $chunk)
                            ->get()
                    );
                }

                $refreshed = $refreshed->keyBy('id');

                foreach ($enrollments->keys() as $enrollmentId) {
                    $enrollment = $refreshed->get($enrollmentId);

                    if ($enrollment instanceof ClassEnrollment) {
                        $updated[] = new ClassEnrollmentResource($enrollment);
                    }
                }
            }

            return response()->json([
                'message' => 'Bulk grade update completed',
                'data' => [
                    'updated' => $updated,
                    'errors' => $errors,
                    'total_updated' => count($updated),
                    'total_errors' => count($errors),
                ],
            ], 200);

        } catch (Exception $e) {
            return response()->json([
                'message' => 'Failed to update grades',
                'error' => config('app.debug') ? $e->getMessage() : 'An internal server error occurred.',
            ], 500);
        }
    }

    /**
     * The stored columns of an enrollment, ready to be written back with an
     * upsert.
     *
     * The upsert statement carries every column of the row, so the columns
     * that are not part of the grade payload keep their current value and the
     * not-null columns keep the database satisfied.
     *
     * @return array<string, mixed>
     */
    private function upsertRow(ClassEnrollment $enrollment): array
    {
        $attributes = $enrollment->getRawOriginal();

        unset($attributes['id'], $attributes['created_at'], $attributes['updated_at']);

        return $attributes;
    }

    /**
     * Apply canonical enrollment_status / legacy status filters without comparing strings to boolean columns.
     *
     * @param  Builder<ClassEnrollment>  $query
     *
     * @throws ValidationException
     */
    private function applyStatusFilters(Request $request, Builder $query): void
    {
        $hasEnrollmentStatus = $request->has('enrollment_status') && $request->input('enrollment_status') !== null && $request->input('enrollment_status') !== '';
        $hasStatus = $request->has('status') && $request->input('status') !== null && $request->input('status') !== '';

        if (! $hasEnrollmentStatus && ! $hasStatus) {
            return;
        }

        $enrollmentStatusInput = $hasEnrollmentStatus ? $request->input('enrollment_status') : null;
        $statusInput = $hasStatus ? $request->input('status') : null;

        try {
            $resolved = ClassEnrollment::resolveStatusAttributes(
                enrollmentStatusInput: $enrollmentStatusInput,
                hasEnrollmentStatus: $hasEnrollmentStatus,
                statusInput: $statusInput,
                hasStatus: $hasStatus,
            );
        } catch (InvalidArgumentException $exception) {
            $field = $hasEnrollmentStatus ? 'enrollment_status' : 'status';

            throw ValidationException::withMessages([
                $field => [$exception->getMessage()],
            ]);
        }

        $explicitStatus = is_string($enrollmentStatusInput) ? $enrollmentStatusInput : (
            is_string($statusInput) && in_array($statusInput, ClassEnrollment::ENROLLMENT_STATUSES, true)
                ? $statusInput
                : null
        );

        if ($explicitStatus !== null) {
            ClassEnrollment::applyResolvedStatusFilter($query, $explicitStatus);

            return;
        }

        ClassEnrollment::applyLegacyActiveFilter($query, (bool) $resolved['status']);
    }

    /**
     * Authorize grade write operations.
     *
     * @param  ClassEnrollment|Classes  $subject  The enrollment or class record.
     */
    private function authorizeGradeWrite(ClassEnrollment|Classes $subject): void
    {
        $this->authorizeAction('update', $subject);
    }

    /**
     * Authorize action-specific enrollment operations.
     *
     * @param  string  $action  The operation to authorize (create, update, delete, restore, forceDelete).
     * @param  ClassEnrollment|Classes  $subject  The enrollment or class record.
     */
    private function authorizeAction(string $action, ClassEnrollment|Classes $subject): void
    {
        /** @var User|null $user */
        $user = request()->user();

        abort_unless($user instanceof User, 403);

        $adminRoles = [
            UserRole::Developer,
            UserRole::SuperAdmin,
            UserRole::Admin,
        ];

        $registrarRoles = [
            UserRole::Developer,
            UserRole::SuperAdmin,
            UserRole::Admin,
            UserRole::Registrar,
            UserRole::AssistantRegistrar,
        ];

        if ($action === 'forceDelete') {
            abort_unless($user->can('ForceDelete:ClassEnrollment') || in_array($user->role, $adminRoles, true), 403);

            return;
        }

        if ($action === 'restore') {
            abort_unless($user->can('Restore:ClassEnrollment') || in_array($user->role, $registrarRoles, true), 403);

            return;
        }

        if ($action === 'create') {
            if ($user->can('Create:ClassEnrollment') || in_array($user->role, $registrarRoles, true)) {
                return;
            }

            $class = $subject instanceof Classes ? $subject : $subject->class;
            abort_unless($class !== null && $this->ownsClass($user, $class), 403);

            return;
        }

        if ($action === 'delete') {
            if ($user->can('Delete:ClassEnrollment') || in_array($user->role, $registrarRoles, true)) {
                return;
            }

            $class = $subject instanceof Classes ? $subject : $subject->class;
            abort_unless($class !== null && $this->ownsClass($user, $class), 403);

            return;
        }

        // Action is 'update' (grade modifications and enrollment updates)
        if ($user->can('Update:ClassEnrollment') || in_array($user->role, $registrarRoles, true)) {
            return;
        }

        $class = $subject instanceof Classes ? $subject : $subject->class;
        abort_unless($class !== null && $this->ownsClass($user, $class), 403);
    }

    /**
     * Determine whether the given user is the assigned faculty for the class.
     *
     * @param  User  $user  The user to verify.
     * @param  Classes|null  $class  The class record.
     * @return bool True if user is the assigned faculty, false otherwise.
     */
    private function ownsClass(User $user, ?Classes $class): bool
    {
        if (! $class || $class->faculty_id === null || ! $user->role?->isFaculty()) {
            return false;
        }

        $faculty = $this->resolveAuthenticatedFaculty($user);

        return $faculty instanceof Faculty && (string) $class->faculty_id === (string) $faculty->id;
    }

    /**
     * Resolve the verified faculty member associated with the authenticated user.
     *
     * @param  User  $user  The user to resolve faculty profile for.
     * @return Faculty|null The verified faculty model or null.
     */
    private function resolveAuthenticatedFaculty(User $user): ?Faculty
    {
        if (filled($user->email)) {
            $faculty = Faculty::query()->where('email', $user->email)->first();
            if ($faculty instanceof Faculty) {
                return $faculty;
            }
        }

        if (filled($user->record_id)) {
            $faculty = Faculty::query()->find($user->record_id);
            if ($faculty instanceof Faculty && (empty($faculty->email) || strcasecmp((string) $faculty->email, (string) $user->email) === 0)) {
                return $faculty;
            }
        }

        if (filled($user->faculty_id_number)) {
            $faculty = Faculty::query()->where('faculty_id_number', $user->faculty_id_number)->first();
            if ($faculty instanceof Faculty && (empty($faculty->email) || strcasecmp((string) $faculty->email, (string) $user->email) === 0)) {
                return $faculty;
            }
        }

        return null;
    }
}
