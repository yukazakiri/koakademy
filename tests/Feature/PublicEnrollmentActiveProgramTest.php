<?php

declare(strict_types=1);

use App\Features\Toggles\OnlineCollegeEnrollment;
use App\Models\Course;
use App\Models\Department;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Services\StudentConfigurationService;
use App\Services\TenantContext;
use Laravel\Pennant\Feature;

it('rejects inactive programs and scopes active cross-school submissions to the course school', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    $otherSchool = School::factory()->create(['is_active' => true]);
    app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true), $school->id);
    app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true), $otherSchool->id);
    GeneralSetting::factory()->create([
        'is_setup' => true,
        'online_enrollment_enabled' => true,
        'enrollment_courses' => [],
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2026-12-20',
        'semester' => 1,
    ]);
    Feature::for(null)->activate(OnlineCollegeEnrollment::class);

    $department = Department::factory()->create(['school_id' => $school->id, 'code' => 'CCS']);
    $otherDept = Department::factory()->create(['school_id' => $otherSchool->id, 'code' => 'OTH']);

    $inactiveCourse = Course::factory()->create([
        'school_id' => $school->id,
        'department_id' => $department->id,
        'code' => 'BSOLD',
        'title' => 'Inactive Program',
        'is_active' => false,
    ]);

    $basePayload = [
        'student_type' => 'college',
        'department' => $department->code,
        'course_id' => $inactiveCourse->id,
        'academic_year' => 1,
        'first_name' => 'Jane',
        'last_name' => 'Applicant',
        'birth_date' => '2006-05-10',
        'gender' => 'female',
        'nationality' => 'American',
        'address' => '123 Active Program Ave',
        'income_bracket_mode' => 'annual',
        'use_same_parent_income' => true,
        'family_income_bracket' => 'below_250k',
        'contacts' => [
            'emergency_contact_name' => 'Parent Name',
            'emergency_contact_phone' => '09171234567',
        ],
        'parents' => [
            'guardian_name' => 'Guardian Name',
            'guardian_relationship' => 'Parent',
            'guardian_contact' => '09171234567',
        ],
        'consent' => true,
    ];

    $this->post(route('enrollment.store'), $basePayload)
        ->assertSessionHasErrors('course_id');

    // Submitting an active course from another school while a stale school context exists
    // must switch attribution to the course's school rather than the stale school.
    $otherCourse = Course::factory()->create([
        'school_id' => $otherSchool->id,
        'department_id' => $otherDept->id,
        'code' => 'BSOTH',
        'title' => 'Other School Program',
        'curriculum_kind' => 'program',
        'is_active' => true,
    ]);
    app(TenantContext::class)->setCurrentSchool($school);

    $this->post(route('enrollment.store'), array_merge($basePayload, [
        'course_id' => $otherCourse->id,
        'email' => 'cross-school-active@example.edu',
    ]))
        ->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success');

    $student = Student::withoutSchoolScope()->where('email', 'cross-school-active@example.edu')->sole();
    expect($student->school_id)->toBe($otherSchool->id);
});
