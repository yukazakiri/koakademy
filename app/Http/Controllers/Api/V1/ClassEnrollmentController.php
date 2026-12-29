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
use App\Models\School;
use App\Models\User;
use App\Policies\ClassEnrollmentPolicy;
use App\Services\BulkActivityLogger;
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
use Illuminate\Support\Facades\Validator;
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

        $eagerLoads = ['class.subject', 'class.shsSubject', 'class.faculty', 'student'];
        if (! $user->isStudentRole()) {
            $eagerLoads[] = 'verifier';
        }

        $query = ClassEnrollment::with($eagerLoads)->orderBy('created_at', 'desc');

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
    public function store(
        ClassEnrollmentFormRequest $request,
        GradingSystemService $gradingSystem,
        GradeEvaluationService $gradeEvaluation,
    ): JsonResponse {
        $classId = (int) $request->input('class_id');
        $class = Classes::with('school')->findOrFail($classId);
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

            if ($this->hasGradeInput($payload)) {
                $policy = $this->resolveActivePolicy($class->school, $gradingSystem);
                if (($policy['input_type'] ?? 'numeric') !== 'numeric') {
                    return $this->symbolicPolicyResponse();
                }

                $payload = [
                    ...$payload,
                    ...$this->evaluateGradePayload(null, $payload, $policy, $gradeEvaluation),
                ];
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
        $enrollment = ClassEnrollment::with(['school', 'class.school'])->findOrFail($id);
        $this->authorizeAction('update', $enrollment);
        $validated = $request->validated();
        $destinationClass = null;

        if (isset($validated['class_id']) && (int) $validated['class_id'] !== (int) $enrollment->class_id) {
            $destinationClass = Classes::with('school')->findOrFail((int) $validated['class_id']);
            $this->authorizeAction('update', $destinationClass);
        }

        $touchesGradeFields = $this->requestTouchesFields($request, $validated, ClassEnrollment::GRADE_MUTATION_FIELDS);
        $touchesWorkflowFields = $this->requestTouchesFields($request, $validated, ClassEnrollment::GRADE_WORKFLOW_FIELDS);
        $validated = Arr::except($validated, ClassEnrollment::GRADE_WORKFLOW_FIELDS);

        try {
            $result = DB::transaction(function () use ($id, $validated, $destinationClass, $touchesGradeFields, $touchesWorkflowFields, $gradingSystem, $gradeEvaluation): array {
                ClassEnrollment::acquireGradeWriteLock();

                $lockedEnrollment = ClassEnrollment::query()
                    ->with(['school', 'class.school'])
                    ->whereKey($id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $sourcePolicySchoolId = ($lockedEnrollment->class?->school ?? $lockedEnrollment->school)?->id;
                $destinationPolicySchoolId = $destinationClass?->school?->id;
                $policySchoolChanged = $destinationClass !== null && $destinationPolicySchoolId !== $sourcePolicySchoolId;
                $hasStoredGrades = $lockedEnrollment->prelim_grade !== null
                    || $lockedEnrollment->midterm_grade !== null
                    || $lockedEnrollment->finals_grade !== null
                    || (is_array($lockedEnrollment->grading_components) && $lockedEnrollment->grading_components !== []);

                if (($touchesGradeFields || $touchesWorkflowFields || ($policySchoolChanged && $hasStoredGrades)) && ($lockError = $lockedEnrollment->gradeLockError()) !== null) {
                    return [
                        'status' => 403,
                        'payload' => [
                            'error' => true,
                            ...$lockError,
                        ],
                    ];
                }

                $updateData = $validated;

                if ($this->hasGradeInput($updateData) || ($policySchoolChanged && $hasStoredGrades)) {
                    $policySchool = $destinationClass?->school ?? $lockedEnrollment->class?->school ?? $lockedEnrollment->school;
                    $policy = $this->resolveActivePolicy($policySchool, $gradingSystem);
                    if (($policy['input_type'] ?? 'numeric') !== 'numeric') {
                        return [
                            'status' => 422,
                            'payload' => [
                                'message' => 'Symbolic grading policies require a final symbol workflow.',
                            ],
                        ];
                    }

                    $updateData = [
                        ...$updateData,
                        ...$this->evaluateGradePayload($lockedEnrollment, $updateData, $policy, $gradeEvaluation),
                    ];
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

        } catch (ValidationException $e) {
            throw $e;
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
        $enrollment = ClassEnrollment::with(['school', 'class.school'])->findOrFail($id);
        $this->authorizeGradeWrite($enrollment);

        try {
            $validated = Arr::only($request->validated(), [
                'prelim_grade',
                'midterm_grade',
                'finals_grade',
                'grading_components',
            ]);
            $result = DB::transaction(function () use ($id, $validated, $gradingSystem, $gradeEvaluation): array {
                ClassEnrollment::acquireGradeWriteLock();

                $lockedEnrollment = ClassEnrollment::query()
                    ->with(['school', 'class.school'])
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

                $policy = $this->resolveActivePolicy($lockedEnrollment->class?->school ?? $lockedEnrollment->school, $gradingSystem);

                if (($policy['input_type'] ?? 'numeric') !== 'numeric') {
                    return [
                        'status' => 422,
                        'payload' => [
                            'message' => 'Symbolic grading policies require a final symbol workflow.',
                        ],
                    ];
                }

                $updateData = $validated;

                if ($this->hasGradeInput($updateData)) {
                    $updateData = [
                        ...$updateData,
                        ...$this->evaluateGradePayload($lockedEnrollment, $updateData, $policy, $gradeEvaluation),
                    ];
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

        } catch (ValidationException $e) {
            throw $e;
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
     * @param  GradingSystemService  $gradingSystem  Grading system configuration service.
     * @param  GradeEvaluationService  $gradeEvaluation  Grade calculation service.
     * @return JsonResponse JSON response confirming grade finalization or error.
     */
    public function finalizeGrades(int $id, GradingSystemService $gradingSystem, GradeEvaluationService $gradeEvaluation): JsonResponse
    {
        $enrollment = ClassEnrollment::with(['school', 'class.school'])->findOrFail($id);
        $this->authorizeGradeWrite($enrollment);

        try {
            $result = DB::transaction(function () use ($id, $gradingSystem, $gradeEvaluation): array {
                ClassEnrollment::acquireGradeWriteLock();

                $lockedEnrollment = ClassEnrollment::query()
                    ->with(['school', 'class.school'])
                    ->whereKey($id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $policy = $this->resolveActivePolicy($lockedEnrollment->class?->school ?? $lockedEnrollment->school, $gradingSystem);
                if (($policy['input_type'] ?? 'numeric') !== 'numeric') {
                    return [
                        'status' => 422,
                        'payload' => [
                            'message' => 'Symbolic grading policies require a final symbol workflow.',
                        ],
                    ];
                }

                $min = (float) ($policy['numeric_min'] ?? 0);
                $max = (float) ($policy['numeric_max'] ?? 100);
                $componentScores = is_array($lockedEnrollment->grading_components) ? $lockedEnrollment->grading_components : [];
                if ($lockedEnrollment->prelim_grade !== null) {
                    $componentScores['prelim'] = $lockedEnrollment->prelim_grade;
                }
                if ($lockedEnrollment->midterm_grade !== null) {
                    $componentScores['midterm'] = $lockedEnrollment->midterm_grade;
                }
                if ($lockedEnrollment->finals_grade !== null) {
                    $componentScores['final'] = $lockedEnrollment->finals_grade;
                    $componentScores['finals'] = $lockedEnrollment->finals_grade;
                }

                $policyComponents = is_array($policy['components'] ?? null) && $policy['components'] !== []
                    ? $policy['components']
                    : [
                        ['key' => 'prelim', 'label' => 'Prelim'],
                        ['key' => 'midterm', 'label' => 'Midterm'],
                        ['key' => 'finals', 'label' => 'Finals'],
                    ];

                $dataToValidate = [];
                $rules = [];
                $missingLabels = [];
                foreach ($policyComponents as $component) {
                    if (! is_array($component)) {
                        continue;
                    }
                    $key = (string) ($component['key'] ?? '');
                    if ($key === '') {
                        continue;
                    }
                    $label = (string) ($component['label'] ?? ucfirst($key));
                    $value = $componentScores[$key] ?? match ($key) {
                        'final' => $componentScores['finals'] ?? $lockedEnrollment->finals_grade,
                        'finals' => $componentScores['final'] ?? $lockedEnrollment->finals_grade,
                        'prelim' => $lockedEnrollment->prelim_grade,
                        'midterm' => $lockedEnrollment->midterm_grade,
                        default => null,
                    };
                    if ($value === null || $value === '') {
                        $missingLabels[] = $label;
                    }
                    $validationKey = match ($key) {
                        'prelim' => 'prelim_grade',
                        'midterm' => 'midterm_grade',
                        'final', 'finals' => 'finals_grade',
                        default => "grading_components.{$key}",
                    };
                    Arr::set($dataToValidate, $validationKey, $value);
                    $rules[$validationKey] = ['required', 'numeric', 'min:'.$min, 'max:'.$max];
                }

                if ($missingLabels !== []) {
                    return [
                        'status' => 422,
                        'payload' => [
                            'message' => 'Cannot finalize grades. Required policy components must be entered first: '.implode(', ', $missingLabels).'.',
                            'data' => null,
                        ],
                    ];
                }

                $validator = Validator::make($dataToValidate, $rules, $this->gradeBoundsMessages($min, $max));

                if ($validator->fails()) {
                    return [
                        'status' => 422,
                        'payload' => [
                            'message' => $validator->errors()->first(),
                            'errors' => $validator->errors(),
                        ],
                    ];
                }

                $lockedEnrollment->fill($this->evaluateGradePayload($lockedEnrollment, [], $policy, $gradeEvaluation));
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

        } catch (ValidationException $e) {
            throw $e;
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

        $eagerLoads = ['class.subject', 'class.shsSubject', 'class.faculty', 'student'];
        if (! $user->isStudentRole()) {
            $eagerLoads[] = 'verifier';
        }

        $query = ClassEnrollment::where('class_id', $classId)
            ->with($eagerLoads)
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
        GradingSystemService $gradingSystem,
        GradeEvaluationService $gradeEvaluation,
        BulkActivityLogger $activityLogger,
    ): JsonResponse {
        $class = Classes::with('school')->findOrFail($classId);
        $this->authorizeGradeWrite($class);

        $validationPolicy = $gradingSystem->getConfig($class->school);
        $isNumericPolicy = ($validationPolicy['input_type'] ?? 'numeric') === 'numeric';
        $min = (float) ($validationPolicy['numeric_min'] ?? 0);
        $max = (float) ($validationPolicy['numeric_max'] ?? 100);
        $gradeRules = $isNumericPolicy
            ? ['nullable', 'numeric', 'min:'.$min, 'max:'.$max]
            : ['nullable', 'numeric'];

        $validator = Validator::make($request->all(), [
            'grades' => ['required', 'array'],
            'grades.*.enrollment_id' => ['required', 'distinct', 'exists:class_enrollments,id'],
            'grades.*.prelim_grade' => $gradeRules,
            'grades.*.midterm_grade' => $gradeRules,
            'grades.*.finals_grade' => $gradeRules,
            'grades.*.total_average' => $gradeRules,
            'grades.*.grading_components' => ['nullable', 'array'],
            'grades.*.grading_components.*' => $gradeRules,
        ], $this->gradeBoundsMessages($min, $max, 'grades.*.'));

        $validator->after(function (\Illuminate\Validation\Validator $validator) use ($request): void {
            $gradeRows = $request->input('grades', []);
            if (! is_array($gradeRows)) {
                return;
            }

            foreach ($gradeRows as $index => $gradeData) {
                $field = "grades.{$index}.total_average";
                if (
                    is_array($gradeData)
                    && array_key_exists('total_average', $gradeData)
                    && ! $validator->errors()->has($field)
                ) {
                    $validator->errors()->add(
                        $field,
                        'The total average is computed from the grade components under the active grading policy and cannot be set directly.',
                    );
                }
            }
        });

        $validated = $validator->validate();

        if (! $isNumericPolicy) {
            return $this->symbolicPolicyResponse();
        }

        $gradeRows = $validated['grades'];

        $enrollmentIds = array_values(array_unique(array_map(
            static fn (array $gradeData): int => (int) $gradeData['enrollment_id'],
            $gradeRows
        )));
        sort($enrollmentIds);

        try {
            // Lock, check, evaluate, and write every target enrollment inside one transaction
            // so concurrent finalization/verification cannot race with this bulk upsert.
            $transactionResult = DB::transaction(function () use ($classId, $class, $gradeRows, $enrollmentIds, $gradingSystem, $gradeEvaluation, $activityLogger): array {
                ClassEnrollment::acquireGradeWriteLock();

                // Read every target enrollment with one query per chunk instead
                // of one lookup (plus one relation load) per student.
                $enrollments = collect();

                foreach (BulkChunk::of($enrollmentIds) as $chunk) {
                    $enrollments = $enrollments->merge(
                        ClassEnrollment::query()
                            ->with(['school', 'class.school'])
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

                $policyCache = [];
                $classSchoolKey = $class->school?->id ?? 0;
                $errors = [];
                $rows = [];
                $changes = [];

                foreach ($gradeRows as $index => $gradeData) {
                    $enrollmentId = (int) $gradeData['enrollment_id'];
                    $enrollment = $enrollments->get($enrollmentId);

                    if (! $enrollment instanceof ClassEnrollment) {
                        $errors[] = [
                            'enrollment_id' => $enrollmentId,
                            'error' => 'Class enrollment not found for the given class.',
                        ];

                        continue;
                    }

                    if (! $this->hasGradeInput($gradeData)) {
                        continue;
                    }

                    $enrollmentSchool = $enrollment->class?->school ?? $enrollment->school ?? $class->school;
                    $schoolKey = $enrollmentSchool?->id ?? 0;
                    $policy = $this->resolveActivePolicy($enrollmentSchool, $gradingSystem, $policyCache);

                    if ($schoolKey !== $classSchoolKey) {
                        if (($policy['input_type'] ?? 'numeric') !== 'numeric') {
                            return [
                                'status' => 422,
                                'payload' => [
                                    'message' => 'Symbolic grading policies require a final symbol workflow.',
                                ],
                            ];
                        }

                        $rowMin = (float) ($policy['numeric_min'] ?? 0);
                        $rowMax = (float) ($policy['numeric_max'] ?? 100);
                        $rowGradeRules = ['nullable', 'numeric', 'min:'.$rowMin, 'max:'.$rowMax];
                        $rowValidator = Validator::make($gradeData, [
                            'prelim_grade' => $rowGradeRules,
                            'midterm_grade' => $rowGradeRules,
                            'finals_grade' => $rowGradeRules,
                            'grading_components' => ['nullable', 'array'],
                            'grading_components.*' => $rowGradeRules,
                        ], $this->gradeBoundsMessages($rowMin, $rowMax));

                        if ($rowValidator->fails()) {
                            $prefixedErrors = [];
                            foreach ($rowValidator->errors()->messages() as $field => $messages) {
                                $prefixedErrors["grades.{$index}.{$field}"] = $messages;
                            }

                            throw ValidationException::withMessages($prefixedErrors);
                        }
                    }

                    try {
                        $evaluated = $this->evaluateGradePayload($enrollment, $gradeData, $policy, $gradeEvaluation);
                    } catch (ValidationException $e) {
                        $prefixedErrors = [];
                        foreach ($e->errors() as $field => $messages) {
                            $prefixedErrors["grades.{$index}.{$field}"] = $messages;
                        }

                        throw ValidationException::withMessages($prefixedErrors);
                    }

                    $payload = [
                        ...$evaluated,
                        'grading_components' => json_encode($evaluated['grading_components'], JSON_THROW_ON_ERROR),
                    ];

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
                            [
                                'prelim_grade',
                                'midterm_grade',
                                'finals_grade',
                                'total_average',
                                'grading_policy_version_id',
                                'grading_components',
                                'grade_symbol',
                                'grade_outcome',
                                'grade_quality_points',
                                'updated_at',
                            ],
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
                    'changes' => $changes,
                    'errors' => $errors,
                ];
            });

            if ($transactionResult['status'] !== 200) {
                return response()->json($transactionResult['payload'], $transactionResult['status']);
            }

            $changes = $transactionResult['changes'];
            $errors = $transactionResult['errors'];

            $updated = [];
            $updatedIds = array_keys($changes);

            if ($updatedIds !== []) {
                $refreshed = collect();

                foreach (BulkChunk::of($updatedIds) as $chunk) {
                    $refreshed = $refreshed->merge(
                        ClassEnrollment::query()
                            ->with('student')
                            ->whereIn('id', $chunk)
                            ->get()
                    );
                }

                $refreshed = $refreshed->keyBy('id');

                foreach ($updatedIds as $enrollmentId) {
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

        } catch (ValidationException $e) {
            throw $e;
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
     * Resolve the active grading policy for the given school (creating v1 when missing).
     *
     * @param  array<int, array<string, mixed>>  $cache
     * @return array<string, mixed>
     */
    private function resolveActivePolicy(
        ?School $school,
        GradingSystemService $gradingSystem,
        array &$cache = [],
    ): array {
        $cacheKey = $school?->id ?? 0;

        if (array_key_exists($cacheKey, $cache)) {
            return $cache[$cacheKey];
        }

        return $cache[$cacheKey] = $gradingSystem->ensureConfig($school);
    }

    /**
     * Determine whether a payload contains any writable grade field.
     *
     * @param  array<string, mixed>  $data
     */
    private function hasGradeInput(array $data): bool
    {
        return array_key_exists('prelim_grade', $data)
            || array_key_exists('midterm_grade', $data)
            || array_key_exists('finals_grade', $data)
            || array_key_exists('grading_components', $data);
    }

    /**
     * Evaluate merged grade components under the active policy and return all persisted grade fields.
     *
     * @param  array<string, mixed>  $incoming
     * @param  array<string, mixed>  $policy
     * @return array{
     *     prelim_grade: float|null,
     *     midterm_grade: float|null,
     *     finals_grade: float|null,
     *     total_average: float|null,
     *     grading_components: array<string, float|null>,
     *     grade_symbol: string|null,
     *     grade_outcome: string,
     *     grade_quality_points: float|null,
     *     grading_policy_version_id: int|null,
     * }
     */
    private function evaluateGradePayload(
        ?ClassEnrollment $enrollment,
        array $incoming,
        array $policy,
        GradeEvaluationService $gradeEvaluation,
    ): array {
        $componentScores = is_array($enrollment?->grading_components)
            ? $enrollment->grading_components
            : [];
        $incomingComponents = array_key_exists('grading_components', $incoming) && is_array($incoming['grading_components'])
            ? $incoming['grading_components']
            : [];

        if ($incomingComponents !== []) {
            $componentScores = [...$componentScores, ...$incomingComponents];
        }

        if (array_key_exists('grading_components', $incoming) && $incoming['grading_components'] === null) {
            $componentScores = [];
        }

        $rawPrelim = array_key_exists('prelim_grade', $incoming)
            ? $incoming['prelim_grade']
            : (array_key_exists('prelim', $incomingComponents) ? $incomingComponents['prelim'] : $enrollment?->prelim_grade);
        $rawMidterm = array_key_exists('midterm_grade', $incoming)
            ? $incoming['midterm_grade']
            : (array_key_exists('midterm', $incomingComponents) ? $incomingComponents['midterm'] : $enrollment?->midterm_grade);
        $rawFinals = array_key_exists('finals_grade', $incoming)
            ? $incoming['finals_grade']
            : (array_key_exists('final', $incomingComponents)
                ? $incomingComponents['final']
                : (array_key_exists('finals', $incomingComponents) ? $incomingComponents['finals'] : $enrollment?->finals_grade));

        $prelim = is_numeric($rawPrelim) ? (float) $rawPrelim : null;
        $midterm = is_numeric($rawMidterm) ? (float) $rawMidterm : null;
        $finals = is_numeric($rawFinals) ? (float) $rawFinals : null;

        $min = (float) ($policy['numeric_min'] ?? 0);
        $max = (float) ($policy['numeric_max'] ?? 100);
        $boundErrors = [];
        foreach (['prelim_grade' => $prelim, 'midterm_grade' => $midterm, 'finals_grade' => $finals] as $field => $score) {
            if ($score !== null && ($score < $min || $score > $max)) {
                $boundErrors[$field] = ["The {$field} must be between {$min} and {$max} under the active grading policy."];
            }
        }
        foreach ($componentScores as $compKey => $compScore) {
            if (is_numeric($compScore) && ((float) $compScore < $min || (float) $compScore > $max)) {
                $boundErrors["grading_components.{$compKey}"] = ["The grading component '{$compKey}' must be between {$min} and {$max} under the active grading policy."];
            }
        }
        if ($boundErrors !== []) {
            throw ValidationException::withMessages($boundErrors);
        }

        // Scalar term grades are always authoritative for the matching policy component keys.
        $componentScores['prelim'] = $prelim;
        $componentScores['midterm'] = $midterm;
        $componentScores['final'] = $finals;
        $componentScores['finals'] = $finals;

        $evaluation = $gradeEvaluation->calculate($componentScores, $policy);

        return [
            'prelim_grade' => $prelim,
            'midterm_grade' => $midterm,
            'finals_grade' => $finals,
            'total_average' => $evaluation['numeric_grade'],
            'grading_components' => $evaluation['components'],
            'grade_symbol' => $evaluation['symbol'],
            'grade_outcome' => $evaluation['outcome'],
            'grade_quality_points' => $evaluation['quality_points'],
            'grading_policy_version_id' => $policy['policy_version_id'] ?? null,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function gradeBoundsMessages(float $min, float $max, string $prefix = ''): array
    {
        return [
            $prefix.'prelim_grade.numeric' => 'The prelim grade must be a number.',
            $prefix.'prelim_grade.min' => "The prelim grade must be at least {$min}.",
            $prefix.'prelim_grade.max' => "The prelim grade must not be greater than {$max}.",
            $prefix.'midterm_grade.numeric' => 'The midterm grade must be a number.',
            $prefix.'midterm_grade.min' => "The midterm grade must be at least {$min}.",
            $prefix.'midterm_grade.max' => "The midterm grade must not be greater than {$max}.",
            $prefix.'finals_grade.numeric' => 'The finals grade must be a number.',
            $prefix.'finals_grade.min' => "The finals grade must be at least {$min}.",
            $prefix.'finals_grade.max' => "The finals grade must not be greater than {$max}.",
            $prefix.'total_average.numeric' => 'The total average must be a number.',
            $prefix.'total_average.min' => "The total average must be at least {$min}.",
            $prefix.'total_average.max' => "The total average must not be greater than {$max}.",
            $prefix.'grading_components.*.numeric' => 'Each grading component must be a number.',
            $prefix.'grading_components.*.min' => "Each grading component must be at least {$min}.",
            $prefix.'grading_components.*.max' => "Each grading component must not be greater than {$max}.",
        ];
    }

    private function symbolicPolicyResponse(): JsonResponse
    {
        return response()->json([
            'message' => 'Symbolic grading policies require a final symbol workflow.',
        ], 422);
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
        if (! $class || $class->faculty_id === null || (! $user->isFaculty() && ! $user->canAccessAdminPortal())) {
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
