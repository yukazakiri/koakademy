<?php

declare(strict_types=1);

namespace App\Filament\Resources\StudentEnrollments\Api\Handlers;

use App\Filament\Resources\StudentEnrollments\Api\Requests\UpdateStudentEnrollmentRequest;
use App\Filament\Resources\StudentEnrollments\StudentEnrollmentResource;
use Override;
use Rupadana\ApiService\Http\Handlers;

final class UpdateHandler extends Handlers
{
    #[Override]
    public static ?string $uri = '/{id}';

    #[Override]
    public static ?string $resource = StudentEnrollmentResource::class;

    protected static string $permission = 'Update:StudentEnrollment';

    public static function getMethod()
    {
        return Handlers::PUT;
    }

    public static function getModel()
    {
        return self::$resource::getModel();
    }

    /**
     * Update StudentEnrollment
     */
    public function handler(UpdateStudentEnrollmentRequest $request): \Illuminate\Http\JsonResponse
    {
        $id = $request->route('id');

        $model = self::getModel()::find($id);

        if (! $model) {
            return self::sendNotFoundResponse();
        }

        $payload = $request->safe()->only([
            'course_id',
            'status',
            'semester',
            'academic_year',
            'school_year',
            'downpayment',
            'remarks',
        ]);

        if ($model->workflow_runtime === \App\Models\StudentEnrollment::WorkflowRuntimePolicyV1) {
            $blockedWorkflowFields = array_intersect(array_keys($payload), ['status', 'course_id', 'semester', 'school_year']);
            foreach ($blockedWorkflowFields as $field) {
                if ((string) $payload[$field] !== (string) $model->getAttribute($field)) {
                    return response()->json([
                        'message' => 'Policy-governed enrollment status, program, and academic period must be changed through workflow transitions or transfer actions.',
                        'errors' => [$field => ['Direct mutation is not permitted for policy-governed enrollments.']],
                    ], 422);
                }
            }
        }

        $model->fill($payload);

        $model->save();

        return self::sendSuccessResponse($model, 'Successfully Update Resource');
    }
}
