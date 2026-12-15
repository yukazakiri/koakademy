<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Administrators\UpdateGradingPolicyRequest;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\User;
use App\Services\GeneralSettingsService;
use App\Services\GradeReleaseService;
use App\Services\GradingSystemService;
use App\Services\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AdminGradingSettingsApiController extends Controller
{
    public function __construct(
        private readonly GradingSystemService $gradingSystem,
        private readonly GradeReleaseService $gradeRelease,
        private readonly TenantContext $tenantContext,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->can('viewGrading', GeneralSetting::class)) {
            return $this->forbidden('You do not have permission to view grading and grade-release settings.');
        }

        $activeSchool = $this->tenantContext->getCurrentSchool();
        $gradingConfig = $activeSchool instanceof School
            ? $this->gradingSystem->activeConfigurationForSchool($activeSchool, createWhenMissing: false)
            : $this->gradingSystem->getConfig();

        return response()->json([
            'grading_config' => $gradingConfig,
            'grade_release_settings' => $this->gradeRelease->config(),
            'courses_with_subjects' => $this->gradingSystem->getCoursesWithSubjects(),
            'active_school' => $activeSchool instanceof School ? [
                'id' => (int) $activeSchool->id,
                'name' => (string) $activeSchool->name,
            ] : null,
            'can_update' => $user->can('updateGrading', GeneralSetting::class),
        ]);
    }

    public function updateGradeRelease(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->can('updateGrading', GeneralSetting::class)) {
            return $this->forbidden('You do not have permission to update grade-release settings.');
        }

        $data = $request->validate([
            'require_clearance' => ['required', 'boolean'],
            'require_publish' => ['sometimes', 'boolean'],
            'allow_partial_publish' => ['sometimes', 'boolean'],
            'enforce_grade_holds' => ['sometimes', 'boolean'],
        ]);

        $before = $this->gradeRelease->config();
        $updatedSetting = null;

        DB::transaction(function () use ($data, &$updatedSetting): void {
            $settings = GeneralSetting::firstOrCreateGlobal();
            $locked = GeneralSetting::query()->whereKey($settings->id)->lockForUpdate()->firstOrFail();
            $config = is_array($locked->more_configs) ? $locked->more_configs : [];
            data_set($config, 'grade_release.require_clearance', (bool) $data['require_clearance']);
            foreach (['require_publish', 'allow_partial_publish', 'enforce_grade_holds'] as $key) {
                if (array_key_exists($key, $data)) {
                    data_set($config, "grade_release.{$key}", (bool) $data[$key]);
                }
            }
            $locked->update(['more_configs' => $config]);
            $updatedSetting = $locked;
        });

        GeneralSettingsService::flushGlobalSetting();
        $after = $this->gradeRelease->config();

        if ($updatedSetting instanceof GeneralSetting) {
            activity('grading_settings')
                ->performedOn($updatedSetting)
                ->causedBy($user)
                ->event('grade_release_settings_updated')
                ->withProperties([
                    'source' => 'desktop_api',
                    'before' => $before,
                    'after' => $after,
                ])
                ->log(sprintf(
                    'Updated grade-release visibility settings via desktop (Manual Publish: %s, Clearance: %s, Force Publish: %s, Grade Holds: %s).',
                    $after['require_publish'] ? 'ON' : 'Direct',
                    $after['require_clearance'] ? 'Required' : 'Optional',
                    $after['allow_partial_publish'] ? 'ON' : 'OFF',
                    $after['enforce_grade_holds'] ? 'Enforced' : 'Advisory',
                ));
        }

        return response()->json([
            'message' => 'Grade-release visibility settings updated.',
            'grade_release_settings' => $after,
        ]);
    }

    public function updateGrading(UpdateGradingPolicyRequest $request): JsonResponse
    {
        $activeSchool = $this->tenantContext->getCurrentSchool();
        $updated = $this->gradingSystem->update(
            $request->validated(),
            school: $activeSchool,
            author: $request->user(),
        );

        return response()->json([
            'message' => 'A new grading policy version has been published.',
            'grading_config' => $updated,
        ]);
    }

    private function forbidden(string $message): JsonResponse
    {
        return response()->json([
            'error' => true,
            'message' => $message,
        ], 403);
    }
}
