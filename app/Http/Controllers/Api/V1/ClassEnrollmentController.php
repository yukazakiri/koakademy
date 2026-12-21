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

        $touchesGradeFields = $this->requestTouchesFields($request, $validated, ClassEnrollment::GRADE_MUTATION_FIELDS);
        $touchesWorkflowFields = $this->requestTouchesFields($request, $validated, ClassEnrollment::GRADE_WORKFLOW_FIELDS);
        $validated = Arr::except($validated, ClassEnrollment::GRADE_WORKFLOW_FIELDS);

        try {
            $result = DB::transaction(function () use ($id, $validated, $touchesGradeFields, $touchesWorkflowFields, $gradingSystem, $gradeEvaluation): array {
                ClassEnrollment::acquireGradeWriteLock();

                $lockedEnrollment = ClassEnrollment::query()
                    ->with('class')
                    ->whereKey($id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (($touchesGradeFields || $touchesWorkflowFields) && ($lockError = $lockedEnrollment->gradeLockError()) !== null) {
                    return [
                        'status' => 403,
                        'payload' => [
                            'error' => true,
                            ...$lockError,
                        ],
                    ];
                }

                $policy = $gradingSystem->ensureConfig();
                if ($policy['input_type'] !== 'numeric') {
                    return [
                        'status' => 422,
                        'payload' => [
                            'message' => 'Symbolic grading policies require a final symbol workflow.',
                        ],
                    ];
                }

                $updateData = $validated;

                // Calculate the final grade from the active school's configured components.
                if (isset($updateData['prelim_grade']) || isset($updateData['midterm_grade']) || isset($updateData['finals_grade'])) {
                    $prelim = $updateData['prelim_grade'] ?? $lockedEnrollment->prelim_grade;
                    $midterm = $updateData['midterm_grade'] ?? $lockedEnrollment->midterm_grade;
                    $finals = $updateData['finals_grade'] ?? $lockedEnrollment->finals_grade;

                    $evaluation = $gradeEvaluation->calculate([
                        'prelim' => $prelim,
                        'midterm' => $midterm,
                        'final' => $finals,
                    ], $policy);
                    $updateData['total_average'] = $evaluation['numeric_grade'];
                    $updateData['grading_components'] = $evaluation['components'];
                    $updateData['grade_symbol'] = $evaluation['symbol'];
                    $updateData['grade_outcome'] = $evaluation['outcome'];
                    $updateData['grade_quality_points'] = $evaluation['quality_points'];
                    $updateData['grading_policy_version_id'] = $policy['policy_version_id'] ?? null;
                }

                $statusAttributes = ClassEnrollment::resolveStatusAttributes(
                    enrollmentStatusInput: $updateData['enrollment_status'] ?? null,
                    hasEnrollmentStatus: array_key_exists('enrollment_status', $updateData),
                    statusInput: $updateData['status'] ?? null,
                    hasStatus: array_key_exists('status', $updateData),
                    existing: $lockedEnrollment,
                );
                $updateData = [
                    ...Arr::except($updateData, ['status', 'enrollment_status']),
                    ...$statusAttributes,
                ];

                $lockedEnrollment->update($updateData);
                $lockedEnrollment->load(['class', 'student']);

                return [
                    'status' => 200,
                    'payload' => [
                        'message' => 'Class enrollment updated successfully',
                        'data' => new ClassEnrollmentResource($lockedEnrollment->fresh(['class', 'student'])),
                    ],
                ];
            });

            return response()->json($result['payload'], $result['status']);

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

            $result = DB::transaction(function () use ($id, $validated, $gradingSystem, $gradeEvaluation): array {
                ClassEnrollment::acquireGradeWriteLock();

                $lockedEnrollment = ClassEnrollment::query()
                    ->with('class')
                    ->whereKey($id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (($lockError = $lockedEnrollment->gradeLockError()) !== null) {
                    return [
                        'status' => 403,
                        'payload' => [
                            'error' => true,
                            ...$lockError,
                        ],
                    ];
                }

                $policy = $gradingSystem->getConfig();

                if ($policy['input_type'] !== 'numeric') {
                    return [
                        'status' => 422,
                        'payload' => [
                            'message' => 'Symbolic grading policies require a final symbol workflow.',
                        ],
                    ];
                }

                $updateData = $validated;

                // Calculate total average if all individual grades are provided
                if (isset($updateData['prelim_grade']) || isset($updateData['midterm_grade']) || isset($updateData['finals_grade'])) {
                    $prelim = $updateData['prelim_grade'] ?? $lockedEnrollment->prelim_grade;
                    $midterm = $updateData['midterm_grade'] ?? $lockedEnrollment->midterm_grade;
                    $finals = $updateData['finals_grade'] ?? $lockedEnrollment->finals_grade;

                    $evaluation = $gradeEvaluation->calculate(['prelim' => $prelim, 'midterm' => $midterm, 'final' => $finals], $policy);
                    $updateData['total_average'] = $evaluation['numeric_grade'];
                    $updateData['grading_components'] = $evaluation['components'];
                    $updateData['grade_symbol'] = $evaluation['symbol'];
                    $updateData['grade_outcome'] = $evaluation['outcome'];
                    $updateData['grade_quality_points'] = $evaluation['quality_points'];
                    $updateData['grading_policy_version_id'] = $policy['policy_version_id'] ?? null;
                }

                $lockedEnrollment->update($updateData);
                $lockedEnrollment->load(['class', 'student']);

                return [
                    'status' => 200,
                    'payload' => [
                        'message' => 'Grades updated successfully',
                        'data' => new ClassEnrollmentResource($lockedEnrollment->fresh(['class', 'student'])),
                    ],
                ];
            });

            return response()->json($result['payload'], $result['status']);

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
            $result = DB::transaction(function () use ($id, $gradeComputation): array {
                ClassEnrollment::acquireGradeWriteLock();

                $lockedEnrollment = ClassEnrollment::query()
                    ->with('class')
                    ->whereKey($id)
                    ->lockForUpdate()
                    ->firstOrFail();

                // Check if all required grades are present
                if ($lockedEnrollment->prelim_grade === null || $lockedEnrollment->midterm_grade === null || $lockedEnrollment->finals_grade === null) {
                    return [
                        'status' => 422,
                        'payload' => [
                            'message' => 'Cannot finalize grades. All individual grades (prelim, midterm, finals) must be entered first.',
                            'data' => null,
                        ],
                    ];
                }

                // Calculate total average if not already calculated
                if ($lockedEnrollment->total_average === null) {
                    $lockedEnrollment->total_average = $gradeComputation->totalAverage(
                        (float) $lockedEnrollment->prelim_grade,
                        (float) $lockedEnrollment->midterm_grade,
                        (float) $lockedEnrollment->finals_grade,
                    );
                }

                $lockedEnrollment->is_grades_finalized = true;
                $lockedEnrollment->save();
                $lockedEnrollment->load(['class', 'student']);

                return [
                    'status' => 200,
                    'payload' => [
                        'message' => 'Grades finalized successfully',
                        'data' => new ClassEnrollmentResource($lockedEnrollment->fresh(['class', 'student'])),
                    ],
                ];
            });

            return response()->json($result['payload'], $result['status']);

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
            $verifierId = Auth::id();
            $verificationNotes = $request->verificationNotes();

            // Keep the lock check and write atomic: any failure below rolls the row back instead of
            // leaving a partially verified enrollment behind a 500 response.
            $result = DB::transaction(function () use ($id, $verifierId, $verificationNotes): array {
                ClassEnrollment::acquireGradeWriteLock();

                $lockedEnrollment = ClassEnrollment::query()
                    ->with('class')
                    ->whereKey($id)
                    ->lockForUpdate()
                    ->firstOrFail();

                // Check if grades are finalized
                if (! $lockedEnrollment->is_grades_finalized) {
                    return [
                        'status' => 422,
                        'payload' => [
                            'message' => 'Cannot verify grades. Grades must be finalized first.',
                            'data' => null,
                        ],
                    ];
                }

                $lockedEnrollment->is_grades_verified = true;
                $lockedEnrollment->verified_by = $verifierId === null ? null : (int) $verifierId;
                $lockedEnrollment->verified_at = now();
                $lockedEnrollment->verification_notes = $verificationNotes;

                $lockedEnrollment->save();

                return [
                    'status' => 200,
                    'payload' => [
                        'message' => 'Grades verified successfully',
                        'data' => new ClassEnrollmentResource($lockedEnrollment->fresh(['class', 'student', 'verifier'])),
                    ],
                ];
            });

            return response()->json($result['payload'], $result['status']);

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

            $grades = $enrollments->pluck('total_average');

            $stats = [
                'class_id' => $classId,
                'class_section' => $class->section,
                'total_students' => $enrollments->count(),
                'highest_grade' => $grades->max(),
                'lowest_grade' => $grades->min(),
                'average_grade' => round((float) $grades->avg(), 2),
                'median_grade' => round((float) $grades->sort()->median(), 2),
                'grade_distribution' => [
                    'A (93-100)' => $grades->whereBetween('total_average', [93, 100])->count(),
                    'B (85-92)' => $grades->whereBetween('total_average', [85, 92])->count(),
                    'C (77-84)' => $grades->whereBetween('total_average', [77, 84])->count(),
                    'D (70-76)' => $grades->whereBetween('total_average', [70, 76])->count(),
                    'F (Below 70)' => $grades->where('total_average', '<', 70)->count(),
                ],
                'passing_rate' => round(($grades->where('>=', 75)->count() / $grades->count()) * 100, 2),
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

            $enrollmentIds = array_values(array_unique(array_map(
                static fn (array $gradeData): int => (int) $gradeData['enrollment_id'],
                $gradeRows
            )));
            sort($enrollmentIds);

            // Lock, check, and write every target enrollment inside one transaction so
            // concurrent finalization/verification cannot race with this bulk upsert.
            $transactionResult = DB::transaction(function () use ($classId, $gradeRows, $enrollmentIds, $gradeComputation, $activityLogger): array {
                ClassEnrollment::acquireGradeWriteLock();

                // Read every target enrollment with one query per chunk instead
                // of one lookup (plus one relation load) per student.
                $enrollments = collect();

                foreach (BulkChunk::of($enrollmentIds) as $chunk) {
                    $enrollments = $enrollments->merge(
                        ClassEnrollment::query()
                            ->where('class_id', $classId)
                            ->whereIn('id', $chunk)
                            ->orderBy('id')
                            ->lockForUpdate()
                            ->get()
                    );
                }

                $enrollments = $enrollments->keyBy('id');

                $lockedEnrollmentIds = [];
                $lockedErrors = [];
                $hasFinalized = false;

                foreach ($enrollmentIds as $enrollmentId) {
                    $enrollment = $enrollments->get($enrollmentId);

                    if (! $enrollment instanceof ClassEnrollment) {
                        continue;
                    }

                    $lockError = $enrollment->gradeLockError();
                    if ($lockError === null) {
                        continue;
                    }

                    if ((bool) $enrollment->is_grades_finalized) {
                        $hasFinalized = true;
                    }

                    $lockedEnrollmentIds[] = $enrollmentId;
                    $lockedErrors[] = [
                        'enrollment_id' => $enrollmentId,
                        'code' => $lockError['code'],
                        'error' => $lockError['message'],
                    ];
                }

                if ($lockedEnrollmentIds !== []) {
                    return [
                        'status' => 403,
                        'payload' => [
                            'error' => true,
                            'message' => $hasFinalized
                                ? 'Grades for one or more enrollments are already finalized or verified and cannot be modified. Unlock and unverify them through the registrar workflow first.'
                                : 'Grades for one or more enrollments are already verified and cannot be modified. Unverify them through the registrar workflow first.',
                            'code' => $hasFinalized ? 'GRADES_FINALIZED' : 'GRADES_VERIFIED',
                            'locked_enrollment_ids' => $lockedEnrollmentIds,
                            'data' => [
                                'updated' => [],
                                'errors' => $lockedErrors,
                                'total_updated' => 0,
                                'total_errors' => count($lockedErrors),
                            ],
                        ],
                    ];
                }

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
                }

                return [
                    'status' => 200,
                    'enrollments' => $enrollments,
                    'errors' => $errors,
                ];
            });

            if ($transactionResult['status'] !== 200) {
                return response()->json($transactionResult['payload'], $transactionResult['status']);
            }

            $enrollments = $transactionResult['enrollments'];
            $errors = $transactionResult['errors'];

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
     * Determine whether the request payload includes any of the given fields,
     * including explicit null or false values.
     *
     * @param  array<string, mixed>  $validated
     * @param  list<string>  $fields
     */
    private function requestTouchesFields(Request $request, array $validated, array $fields): bool
    {
        $payload = $request->all();

        foreach ($fields as $field) {
            if (array_key_exists($field, $validated) || array_key_exists($field, $payload)) {
                return true;
            }
        }

        return false;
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
