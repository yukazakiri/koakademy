<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\Course;
use App\Models\GradingPolicy;
use App\Models\School;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\GradeReleaseService;
use App\Support\SystemManagementPermissions;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    activity()->enableLogging();
});

function apiGradingAdmin(bool $canUpdate = true): array
{
    $school = School::factory()->create(['description' => 'Desktop grading policy test school']);
    $user = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);

    $permissions = [SystemManagementPermissions::viewPermission('grading')];
    if ($canUpdate) {
        $permissions[] = SystemManagementPermissions::updatePermission('grading');
    }

    foreach ($permissions as $permissionName) {
        Permission::firstOrCreate(['name' => $permissionName, 'guard_name' => 'web']);
        $user->givePermissionTo($permissionName);
    }

    return [$user, $school];
}

it('returns grading policy and grade release settings via the admin v1 api', function (): void {
    [$user, $school] = apiGradingAdmin();

    Sanctum::actingAs($user, ['*']);

    $this->withHeaders(['X-School-Id' => (string) $school->id])
        ->getJson('/api/v1/admin/settings/grading')
        ->assertOk()
        ->assertJsonStructure([
            'grading_config' => ['name', 'input_type', 'gwa_formula', 'excluded_keywords', 'excluded_subject_ids', 'bands', 'components'],
            'grade_release_settings' => ['require_clearance', 'require_publish', 'allow_partial_publish', 'enforce_grade_holds'],
            'courses_with_subjects',
            'active_school' => ['id', 'name'],
            'can_update',
        ])
        ->assertJsonPath('can_update', true);
});

it('updates grade release settings via the admin v1 api', function (): void {
    [$user, $school] = apiGradingAdmin();

    Sanctum::actingAs($user, ['*']);

    $this->withHeaders(['X-School-Id' => (string) $school->id])
        ->putJson('/api/v1/admin/settings/grading/grade-release', [
            'require_clearance' => true,
            'require_publish' => false,
            'allow_partial_publish' => true,
            'enforce_grade_holds' => false,
        ])
        ->assertOk()
        ->assertJsonPath('grade_release_settings.require_clearance', true)
        ->assertJsonPath('grade_release_settings.require_publish', false)
        ->assertJsonPath('grade_release_settings.enforce_grade_holds', false);

    $config = app(GradeReleaseService::class)->config();
    expect($config['require_clearance'])->toBeTrue()
        ->and($config['require_publish'])->toBeFalse()
        ->and($config['enforce_grade_holds'])->toBeFalse();

    $audit = Activity::query()
        ->where('log_name', 'grading_settings')
        ->where('event', 'grade_release_settings_updated')
        ->where('causer_id', $user->id)
        ->latest('id')
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit?->properties['source'] ?? null)->toBe('desktop_api')
        ->and($audit?->properties['after']['require_publish'] ?? null)->toBeFalse()
        ->and($audit?->properties['after']['require_clearance'] ?? null)->toBeTrue();
});

it('publishes a grading policy version with keyword exclusions via the admin v1 api', function (): void {
    [$user, $school] = apiGradingAdmin();

    Sanctum::actingAs($user, ['*']);

    $this->withHeaders(['X-School-Id' => (string) $school->id])
        ->putJson('/api/v1/admin/settings/grading', [
            'name' => 'Desktop Configured Policy',
            'input_type' => 'numeric',
            'numeric_min' => 0,
            'numeric_max' => 100,
            'direction' => 'higher_is_better',
            'decimal_places' => 2,
            'include_failed_in_gwa' => true,
            'gwa_formula' => 'weighted_units',
            'gwa_subject_divisor_basis' => 'enrolled_subjects',
            'gwa_calculation_metric' => 'numeric_grade',
            'retake_strategy' => 'latest',
            'include_credited_in_gwa' => true,
            'zero_is_dropped' => false,
            'treat_incomplete_as' => 'exclude',
            'exclude_zero_unit_subjects' => true,
            'excluded_keywords' => ['NSTP'],
            'excluded_subject_ids' => [],
            'bands' => [
                ['id' => 'pass', 'label' => 'Passing', 'symbol' => null, 'min' => 75, 'max' => 100, 'outcome' => 'pass', 'quality_points' => null, 'color' => 'success', 'sort_order' => 0],
                ['id' => 'fail', 'label' => 'Failing', 'symbol' => null, 'min' => 0, 'max' => 74.99, 'outcome' => 'fail', 'quality_points' => null, 'color' => 'destructive', 'sort_order' => 1],
            ],
            'components' => [
                ['id' => 'prelim', 'key' => 'prelim', 'label' => 'Prelim', 'weight' => 30, 'required' => true, 'sort_order' => 0],
                ['id' => 'midterm', 'key' => 'midterm', 'label' => 'Midterm', 'weight' => 30, 'required' => true, 'sort_order' => 1],
                ['id' => 'final', 'key' => 'final', 'label' => 'Final', 'weight' => 40, 'required' => true, 'sort_order' => 2],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('grading_config.name', 'Desktop Configured Policy')
        ->assertJsonPath('grading_config.excluded_keywords.0', 'NSTP');

    $policy = GradingPolicy::query()->with('activeVersion')->where('school_id', $school->id)->firstOrFail();
    expect($policy->activeVersion?->configuration['excluded_keywords'])->toBe(['NSTP']);

    $audit = Activity::query()
        ->where('log_name', 'grading_settings')
        ->where('event', 'grading_policy_published')
        ->where('causer_id', $user->id)
        ->latest('id')
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit?->properties['excluded_keywords'] ?? null)->toBe(['NSTP'])
        ->and($audit?->properties['name'] ?? null)->toBe('Desktop Configured Policy');
});

it('records auditable activity logs for checklist grades, publishing, clearance, unpublish, and removal', function (): void {
    [$user, $school] = apiGradingAdmin();
    foreach (['View:Student', 'ViewAny:Student', 'Update:Student', 'manage_clearance'] as $perm) {
        Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        $user->givePermissionTo($perm);
    }

    $course = Course::factory()->create(['school_id' => $school->id]);
    $subject = Subject::factory()->create([
        'school_id' => $school->id,
        'course_id' => $course->id,
        'code' => 'NSTP 1',
        'title' => 'Civic Welfare Training Service 1',
        'units' => 3,
        'academic_year' => 1,
        'semester' => 1,
    ]);
    $student = Student::factory()->create([
        'school_id' => $school->id,
        'course_id' => $course->id,
    ]);

    Sanctum::actingAs($user, ['*']);
    $headers = ['X-School-Id' => (string) $school->id];

    // 1. Post new checklist grade
    $createRes = $this->withHeaders($headers)
        ->patchJson("/api/v1/admin/students/{$student->id}/subjects/{$subject->id}", [
            'is_new_record' => true,
            'grade' => '88',
            'remarks' => 'Passed',
            'classification' => 'internal',
            'academic_year' => 1,
            'school_year' => '2025 - 2026',
            'semester' => 1,
        ])
        ->assertCreated();

    $recordId = (int) $createRes->json('data.id');
    expect($recordId)->toBeGreaterThan(0);

    // 2. Edit checklist grade
    $this->withHeaders($headers)
        ->patchJson("/api/v1/admin/students/{$student->id}/subjects/{$subject->id}", [
            'is_new_record' => false,
            'enrollment_record_id' => $recordId,
            'grade' => '92',
            'remarks' => 'Verified grade',
            'classification' => 'internal',
            'academic_year' => 1,
            'school_year' => '2025 - 2026',
            'semester' => 1,
        ])
        ->assertOk();

    // 3. Approve clearance, publish, and unpublish
    $service = app(GradeReleaseService::class);
    $service->updateClearance($student, '2025 - 2026', 1, true, 'Cleared by registrar', $user);
    $service->publish($student, '2025 - 2026', 1, $user);
    $service->unpublish($student, '2025 - 2026', 1, $user, 'Rechecking final sheet');

    // 4. Remove checklist record
    $enrollment = SubjectEnrollment::query()->findOrFail($recordId);
    $this->withHeaders($headers)
        ->deleteJson("/api/v1/admin/students/{$student->id}/subjects/{$enrollment->id}")
        ->assertOk();

    $events = Activity::query()
        ->where('subject_type', Student::class)
        ->where('subject_id', $student->id)
        ->where('causer_id', $user->id)
        ->pluck('event')
        ->all();

    expect($events)->toContain('checklist_grade_created')
        ->toContain('checklist_grade_updated')
        ->toContain('grade_clearance_granted')
        ->toContain('grades_published')
        ->toContain('grades_unpublished')
        ->toContain('checklist_subject_removed');

    // Verify student detail API surfaces the audit logs directly to Desktop
    $this->withHeaders($headers)
        ->getJson("/api/v1/admin/records/students/{$student->id}")
        ->assertOk()
        ->assertJsonPath('data.audit_logs.0.action', 'checklist_subject_removed');
});

it('forbids updating grading settings without update permission', function (): void {
    [$user, $school] = apiGradingAdmin(canUpdate: false);

    Sanctum::actingAs($user, ['*']);

    $this->withHeaders(['X-School-Id' => (string) $school->id])
        ->putJson('/api/v1/admin/settings/grading/grade-release', [
            'require_clearance' => true,
            'require_publish' => true,
        ])
        ->assertForbidden();
});
