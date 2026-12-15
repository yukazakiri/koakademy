<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\GradeRelease;
use App\Models\Student;
use App\Models\User;
use App\Services\GradeReleaseNotificationService;
use App\Services\GradeReleaseService;
use App\Services\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AdministratorGradeReleaseController extends Controller
{
    public function settings(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->can('updateGrading', GeneralSetting::class), 403);
        $data = $request->validate([
            'require_clearance' => ['required', 'boolean'],
            'require_publish' => ['sometimes', 'boolean'],
            'allow_partial_publish' => ['sometimes', 'boolean'],
            'enforce_grade_holds' => ['sometimes', 'boolean'],
        ]);

        $before = app(GradeReleaseService::class)->config();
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

        \App\Services\GeneralSettingsService::flushGlobalSetting();
        $after = app(GradeReleaseService::class)->config();

        if ($updatedSetting instanceof GeneralSetting) {
            activity('grading_settings')
                ->performedOn($updatedSetting)
                ->causedBy($request->user())
                ->event('grade_release_settings_updated')
                ->withProperties([
                    'source' => 'web_admin',
                    'before' => $before,
                    'after' => $after,
                ])
                ->log(sprintf(
                    'Updated grade-release visibility settings (Manual Publish: %s, Clearance: %s, Force Publish: %s, Grade Holds: %s).',
                    $after['require_publish'] ? 'ON' : 'Direct',
                    $after['require_clearance'] ? 'Required' : 'Optional',
                    $after['allow_partial_publish'] ? 'ON' : 'OFF',
                    $after['enforce_grade_holds'] ? 'Enforced' : 'Advisory',
                ));
        }

        return back()->with('success', 'Grade-release settings updated.');
    }

    public function clearance(Request $request, Student $student, GradeReleaseService $service): RedirectResponse|JsonResponse
    {
        $this->authorizeStudent($request, $student, true);
        $data = $request->validate([
            'school_year' => ['required', 'string', 'regex:/^\d{4}\s*-\s*\d{4}$/'],
            'semester' => ['required', 'integer', 'between:1,3'],
            'is_cleared' => ['required', 'boolean'],
            'remarks' => ['nullable', 'string', 'max:5000'],
        ]);
        DB::transaction(function () use ($student, $data, $service, $request): void {
            $wasVisible = $service->canViewPeriod($student, $data['school_year'], (int) $data['semester']);
            $service->updateClearance($student, $data['school_year'], (int) $data['semester'], (bool) $data['is_cleared'], $data['remarks'] ?? null, $request->user());
            if ($data['is_cleared'] && ! $wasVisible) {
                $release = GradeRelease::query()->where('student_id', $student->id)
                    ->whereIn('school_year', $service->yearVariants($data['school_year']))
                    ->where('semester', (int) $data['semester'])->whereNotNull('published_by')->orderByDesc('updated_at')->orderByDesc('id')->first();
                if ($release) {
                    DB::afterCommit(fn () => app(GradeReleaseNotificationService::class)->send($release, $student, retry: true));
                }
            }
        });

        return $this->result($request, 'Grade-release clearance updated.');
    }

    public function publish(Request $request, Student $student, GradeReleaseService $service, GradeReleaseNotificationService $notifications): RedirectResponse|JsonResponse
    {
        $this->authorizeStudent($request, $student, false);
        $data = $request->validate([
            'school_year' => ['required', 'string', 'regex:/^\d{4}\s*-\s*\d{4}$/'],
            'semester' => ['required', 'integer', 'between:1,3'],
            'correction_reason' => ['nullable', 'string', 'max:2000'],
            'force' => ['nullable', 'boolean'],
        ]);
        $result = DB::transaction(function () use ($student, $data, $service, $request, $notifications): array {
            $result = $service->publish(
                $student,
                $data['school_year'],
                (int) $data['semester'],
                $request->user(),
                $data['correction_reason'] ?? null,
                (bool) ($data['force'] ?? false),
            );
            if ($result['changed'] && $service->canViewPeriod($student, $data['school_year'], (int) $data['semester'])) {
                DB::afterCommit(fn () => $notifications->send($result['release'], $student));
            }

            return $result;
        });
        if (! $result['changed']) {
            return $this->result($request, 'These grades are already published.');
        }

        $canView = $service->canViewPeriod($student, $data['school_year'], (int) $data['semester']);
        if ($result['forced']) {
            return $this->result($request, $canView
                ? "Grades force-published ({$result['graded_count']}/{$result['total_count']} subjects). Ungraded subjects remain hidden until graded and republished."
                : "Grades force-posted ({$result['graded_count']}/{$result['total_count']} subjects). They will be visible after the student is cleared for this semester.");
        }

        return $this->result($request, $canView
            ? 'Grades published. Notification delivery is queued after the publication is committed.'
            : 'Grades posted. They will be visible after the student is cleared for this semester.');
    }

    public function unpublish(Request $request, Student $student, GradeReleaseService $service): RedirectResponse|JsonResponse
    {
        $this->authorizeStudent($request, $student, false);
        $data = $request->validate([
            'school_year' => ['required', 'string', 'regex:/^\d{4}\s*-\s*\d{4}$/'],
            'semester' => ['required', 'integer', 'between:1,3'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        $service->unpublish($student, $data['school_year'], (int) $data['semester'], $request->user(), $data['reason']);

        return $this->result($request, 'Grade release retracted. Grades for this semester are hidden from the student again.');
    }

    public function retryNotifications(Request $request, Student $student, GradeReleaseNotificationService $notifications): RedirectResponse|JsonResponse
    {
        $this->authorizeStudent($request, $student, false);
        $data = $request->validate([
            'school_year' => ['required', 'string', 'regex:/^\d{4}\s*-\s*\d{4}$/'],
            'semester' => ['required', 'integer', 'between:1,3'],
        ]);
        $release = GradeRelease::query()->where('student_id', $student->id)
            ->whereIn('school_year', app(GradeReleaseService::class)->yearVariants($data['school_year']))
            ->where('semester', $data['semester'])->whereNotNull('published_by')->orderByDesc('updated_at')->orderByDesc('id')->firstOrFail();
        abort_unless(app(GradeReleaseService::class)->canViewPeriod($student, $release->school_year, $release->semester), 403, 'The student must be cleared before grade notifications can be sent.');
        $status = $notifications->send($release, $student, retry: true);

        activity('grade_release')
            ->performedOn($student)
            ->causedBy($request->user())
            ->event('grade_notifications_retried')
            ->withProperties([
                'school_year' => $release->school_year,
                'semester' => $release->semester,
                'revision' => $release->revision,
                'warnings' => $status['warnings'] ?? [],
            ])
            ->log("Retried grade-release notifications for SY {$release->school_year}, Sem {$release->semester} (rev {$release->revision}).");

        return $this->result($request, $status['warnings'] ? 'Notification retry completed with warnings.' : 'Notification retry queued.');
    }

    private function result(Request $request, string $message): RedirectResponse|JsonResponse
    {
        return $request->is('api/*')
            ? response()->json(['message' => $message])
            : back()->with('success', $message);
    }

    private function authorizeStudent(Request $request, Student $student, bool $clearance): void
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $privileged = in_array($user->role, [UserRole::Developer, UserRole::SuperAdmin, UserRole::Admin], true);
        $academicAdministrator = $user->isAdministrative() || in_array($user->role, [UserRole::Registrar, UserRole::AssistantRegistrar], true);
        abort_unless($privileged || ($clearance ? $user->can('manage_clearance') : ($academicAdministrator && $user->can('Update:Student'))), 403);
        $schoolId = $student->school_id ?: $student->institution_id;
        abort_if($schoolId && ! app(TenantContext::class)->canAccessOrganization((int) $schoolId), 404);
        abort_if($student->trashed(), 403);
    }
}
