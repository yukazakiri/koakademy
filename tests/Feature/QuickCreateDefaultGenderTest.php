<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\Course;
use App\Models\School;
use App\Models\User;
use App\Services\StudentConfigurationService;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;

it('exposes configured default student gender to the enrollment workbench without defaulting blank to male', function (string $configuredGender, string $expectedProp): void {
    $school = School::factory()->create(['is_active' => true]);
    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);

    $configService = app(StudentConfigurationService::class);
    $config = $configService->get($school->id);
    $config['defaults']['gender'] = $configuredGender;
    $configService->update($config, $school->id);

    actingAs($admin)
        ->withSession(['current_school_id' => $school->id])
        ->get(route('administrators.enrollments.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('default_student_gender', $expectedProp));
})->with([
    'blank neutral default' => ['', ''],
    'male default' => ['male', 'male'],
    'female default' => ['female', 'female'],
    'prefer_not_to_say default' => ['prefer_not_to_say', 'prefer_not_to_say'],
]);

it('requires an explicit gender selection on quick-create endpoint and accepts prefer_not_to_say', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    $course = Course::factory()->create(['school_id' => $school->id, 'curriculum_kind' => 'program', 'is_active' => true]);

    actingAs($admin)
        ->withSession(['current_school_id' => $school->id])
        ->postJson(route('administrators.students.quick-create'), [
            'student_type' => 'college',
            'first_name' => 'Sam',
            'last_name' => 'Taylor',
            'gender' => '',
            'birth_date' => '2005-05-05',
            'course_id' => $course->id,
            'academic_year' => 1,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['gender']);

    $response = actingAs($admin)
        ->withSession(['current_school_id' => $school->id])
        ->postJson(route('administrators.students.quick-create'), [
            'student_type' => 'college',
            'first_name' => 'Sam',
            'last_name' => 'Taylor',
            'gender' => 'prefer_not_to_say',
            'birth_date' => '2005-05-05',
            'course_id' => $course->id,
            'academic_year' => 1,
        ])
        ->assertCreated();

    $student = App\Models\Student::withoutSchoolScope()->findOrFail($response->json('student.id'));
    expect($student->gender)->toBe('prefer_not_to_say');
});
