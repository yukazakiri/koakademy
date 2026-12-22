<?php

declare(strict_types=1);

use App\Enums\StudentType;
use App\Enums\UserRole;
use App\Features\Toggles\OnlineCollegeEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\Department;
use App\Models\Faculty;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\ShsStrand;
use App\Models\ShsStudent;
use App\Models\ShsTrack;
use App\Models\Student;
use App\Models\User;
use App\Services\FeatureAccessService;
use App\Services\StudentConfigurationService;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Laravel\Pennant\Feature;

beforeEach(function (): void {
    $this->school = School::factory()->create(['is_active' => true]);

    GeneralSetting::factory()->create([
        'school_id' => $this->school->id,
        'school_starting_date' => '2026-06-01',
        'school_ending_date' => '2027-03-31',
        'semester' => 1,
    ]);

    DB::table('feature_definitions')
        ->where('key', 'online-college-enrollment')
        ->update(['mode' => 'enforced', 'enabled' => true]);
    app(FeatureAccessService::class)->reset();
    Feature::flushCache();
    Feature::activate(OnlineCollegeEnrollment::class);

    $this->department = Department::factory()->create([
        'school_id' => $this->school->id,
        'code' => 'CCS',
    ]);
    $this->course = Course::factory()->create([
        'school_id' => $this->school->id,
        'department' => $this->department->code,
        'curriculum_kind' => 'program',
        'is_active' => true,
    ]);
});

function enrollmentIdentityPayload(Department $department, Course $course, string $email, array $overrides = []): array
{
    return [
        'first_name' => 'Aoi',
        'last_name' => 'Tanaka',
        'student_type' => 'college',
        'department' => $department->code,
        'course_id' => $course->id,
        'academic_year' => 1,
        'birth_date' => '2005-03-14',
        'gender' => 'female',
        'address' => '100 Main St',
        'email' => $email,
        'phone' => '09171112222',
        'contacts' => [
            'personal_contact' => '09171112222',
            'emergency_contact_name' => 'Kenji Tanaka',
            'emergency_contact_phone' => '09171113333',
            'emergency_contact_relationship' => 'Parent',
        ],
        'parents' => [
            'father_name' => 'Kenji Tanaka',
            'mother_name' => 'Yuki Tanaka',
            'guardian_name' => 'Kenji Tanaka',
            'guardian_relationship' => 'Parent',
            'guardian_contact' => '09171113333',
        ],
        'education' => [
            'elementary_school' => 'Sakura Elementary',
        ],
        'consent' => true,
        ...$overrides,
    ];
}

it('exposes neutral and custom non-Philippine nationality and citizenship defaults on the enrollment page', function (): void {
    $configService = app(StudentConfigurationService::class);
    $config = $configService->get($this->school->id);
    $config['defaults']['nationality'] = '';
    $config['defaults']['citizenship'] = '';
    $configService->update($config, $this->school->id);

    $this->get(route('enrollment.create', ['school' => $this->school->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('student_configuration.defaults.nationality', '')
            ->where('student_configuration.defaults.citizenship', ''),
        );

    $config['defaults']['nationality'] = 'Japanese';
    $config['defaults']['citizenship'] = 'Japanese';
    $configService->update($config, $this->school->id);

    $this->get(route('enrollment.create', ['school' => $this->school->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('student_configuration.defaults.nationality', 'Japanese')
            ->where('student_configuration.defaults.citizenship', 'Japanese'),
        );
});

it('stores blank or edited values under neutral defaults and excludes hidden nationality and citizenship fields', function (): void {
    $configService = app(StudentConfigurationService::class);
    $config = $configService->get($this->school->id);
    $config['defaults']['nationality'] = '';
    $config['defaults']['citizenship'] = '';
    $config['fields']['nationality']['required'] = false;
    $config['fields']['citizenship']['required'] = false;
    $config['fields']['nationality']['visible'] = true;
    $config['fields']['citizenship']['visible'] = true;
    $configService->update($config, $this->school->id);

    // Omitted values remain null (no invented Filipino default)
    $this->post(
        route('enrollment.store'),
        enrollmentIdentityPayload($this->department, $this->course, 'neutral-blank@example.com', [
            'first_name' => 'Aoi',
            'birth_date' => '2005-03-14',
        ]),
    )->assertSessionHasNoErrors();

    $blankStudent = Student::withoutSchoolScope()->where('email', 'neutral-blank@example.com')->firstOrFail();
    $blankPersonal = DB::table('students_personal_info')->where('id', $blankStudent->student_personal_id)->first();
    expect($blankStudent->nationality)->toBeNull()
        ->and($blankPersonal?->citizenship)->toBeNull();

    // Edited values persist as submitted
    $this->post(
        route('enrollment.store'),
        enrollmentIdentityPayload($this->department, $this->course, 'neutral-edited@example.com', [
            'first_name' => 'Maya',
            'birth_date' => '2004-08-22',
            'nationality' => 'Canadian',
            'personal_info' => ['citizenship' => 'Canadian'],
        ]),
    )->assertSessionHasNoErrors();

    $editedStudent = Student::withoutSchoolScope()->where('email', 'neutral-edited@example.com')->firstOrFail();
    $editedPersonal = DB::table('students_personal_info')->where('id', $editedStudent->student_personal_id)->first();
    expect($editedStudent->nationality)->toBe('Canadian')
        ->and($editedPersonal?->citizenship)->toBe('Canadian');

    // Hidden fields ignore submitted values
    $config['fields']['nationality']['visible'] = false;
    $config['fields']['citizenship']['visible'] = false;
    $configService->update($config, $this->school->id);

    $this->post(
        route('enrollment.store'),
        enrollmentIdentityPayload($this->department, $this->course, 'neutral-hidden@example.com', [
            'first_name' => 'Kaito',
            'birth_date' => '2006-01-09',
            'nationality' => 'Filipino',
            'personal_info' => ['citizenship' => 'Filipino'],
        ]),
    )->assertSessionHasNoErrors();

    $hiddenStudent = Student::withoutSchoolScope()->where('email', 'neutral-hidden@example.com')->firstOrFail();
    $hiddenPersonal = DB::table('students_personal_info')->where('id', $hiddenStudent->student_personal_id)->first();
    expect($hiddenStudent->nationality)->toBeNull()
        ->and($hiddenPersonal?->citizenship)->toBeNull();
});

it('does not invent Filipino nationality or Single civil status in faculty SHS quick-create', function (string $scenario): void {
    $configService = app(StudentConfigurationService::class);
    $config = $configService->get($this->school->id);
    $config['enabled_types'] = [StudentType::College->value, StudentType::SeniorHighSchool->value];
    $config['external_identifier']['enabled'] = true;
    $config['external_identifier']['student_types'] = ['shs'];
    $config['defaults']['nationality'] = $scenario === 'default' ? 'Singaporean' : '';
    $configService->update($config, $this->school->id);

    $facultyUser = User::factory()->create([
        'role' => UserRole::Instructor,
        'school_id' => $this->school->id,
        'email' => "faculty-{$scenario}@example.com",
        'faculty_id_number' => "FAC-{$scenario}",
    ]);
    $faculty = Faculty::factory()->create([
        'school_id' => $this->school->id,
        'email' => $facultyUser->email,
    ]);
    $track = ShsTrack::query()->create(['track_name' => "Academic-{$scenario}"]);
    $strand = ShsStrand::query()->create([
        'track_id' => $track->id,
        'strand_name' => "STEM-{$scenario}",
    ]);
    $class = Classes::factory()->create([
        'school_id' => $this->school->id,
        'faculty_id' => $faculty->id,
        'classification' => 'shs',
    ]);

    $lrn = match ($scenario) {
        'neutral' => '100000000001',
        'default' => '100000000002',
        'explicit' => '100000000003',
    };

    $payload = [
        'lrn' => $lrn,
        'last_name' => 'Sato',
        'first_name' => 'Ren',
        'birth_date' => '2009-02-10',
        'gender' => 'male',
        'strand_id' => $strand->id,
        'grade_level' => 11,
        'enroll_in_class' => true,
    ];

    if ($scenario === 'explicit') {
        $payload['civil_status'] = 'Married';
        $payload['nationality'] = 'Indonesian';
    }

    $this->actingAs($facultyUser)
        ->post(route('faculty.classes.students.store-shs', $class), $payload)
        ->assertRedirect();

    $shs = ShsStudent::query()->where('student_lrn', $lrn)->firstOrFail();
    $student = Student::withoutSchoolScope()->where('lrn', $lrn)->firstOrFail();

    [$expectedCivil, $expectedNationality] = match ($scenario) {
        'neutral' => [null, null],
        'default' => [null, 'Singaporean'],
        'explicit' => ['Married', 'Indonesian'],
    };

    expect($shs->civil_status)->toBe($expectedCivil)
        ->and($shs->nationality)->toBe($expectedNationality)
        ->and($student->civil_status)->toBe($expectedCivil)
        ->and($student->nationality)->toBe($expectedNationality);
})->with([
    'neutral',
    'default',
    'explicit',
]);
