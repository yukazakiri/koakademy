<?php

declare(strict_types=1);

use App\Enums\StudentType;
use App\Enums\UserRole;
use App\Exports\Sheets\RegistrarEnrollmentDetailSheet;
use App\Features\Toggles\OnlineCollegeEnrollment;
use App\Models\Course;
use App\Models\Department;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\FeatureAccessService;
use App\Support\RegistrarStudentProfileWorkbook;
use Illuminate\Support\Facades\DB;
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

    $this->admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->school->id,
    ]);

    $configService = app(App\Services\StudentConfigurationService::class);
    $config = $configService->get($this->school->id);
    $config['philippine_reporting'] = true;
    $configService->update($config, $this->school->id);
});

it('preserves income_bracket_mode on public enrollment for shared-family and separate-parent selections', function (string $mode, bool $shared, ?string $familyBracket, ?string $fatherBracket, ?string $motherBracket): void {
    $email = "income-{$mode}-".($shared ? 'shared' : 'split').'@example.com';

    $response = $this->post(route('enrollment.store'), [
        'first_name' => 'Pat',
        'last_name' => 'Reyes',
        'student_type' => 'college',
        'department' => $this->department->code,
        'course_id' => $this->course->id,
        'academic_year' => 1,
        'birth_date' => '2004-05-10',
        'gender' => 'female',
        'nationality' => 'Filipino',
        'address' => '100 Main St',
        'email' => $email,
        'phone' => '09170000001',
        'civil_status' => 'Single',
        'income_bracket_mode' => $mode,
        'use_same_parent_income' => $shared,
        'family_income_bracket' => $familyBracket,
        'father_income_bracket' => $fatherBracket,
        'mother_income_bracket' => $motherBracket,
        'contacts' => [
            'personal_contact' => '09170000001',
            'emergency_contact_name' => 'Alex Reyes',
            'emergency_contact_phone' => '09170000002',
            'emergency_contact_relationship' => 'Parent',
        ],
        'parents' => [
            'father_name' => 'Father Reyes',
            'mother_name' => 'Mother Reyes',
            'guardian_name' => 'Alex Reyes',
            'guardian_relationship' => 'Parent',
            'guardian_contact' => '09170000002',
        ],
        'education' => [
            'elementary_school' => 'Central Elementary',
        ],
        'consent' => true,
    ]);

    $response->assertSessionHasNoErrors();

    $student = Student::withoutSchoolScope()->where('email', $email)->firstOrFail();
    expect($student->income_bracket_mode)->toBe($mode)
        ->and((bool) $student->use_same_parent_income)->toBe($shared)
        ->and($student->family_income_bracket)->toBe($shared ? $familyBracket : null)
        ->and($student->father_income_bracket)->toBe($shared ? null : $fatherBracket)
        ->and($student->mother_income_bracket)->toBe($shared ? null : $motherBracket);
})->with([
    'monthly shared' => ['monthly', true, '20k_to_40k', null, null],
    'annual shared' => ['annual', true, '250001_to_400k', null, null],
    'monthly separate' => ['monthly', false, null, '10k_to_20k', '40k_to_80k'],
    'annual separate' => ['annual', false, null, 'below_250k', '400001_to_800k'],
]);

it('preserves income_bracket_mode on administrator student edits and supports correcting ambiguous legacy records', function (): void {
    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $this->course->id,
        'student_type' => StudentType::College,
        'student_id' => 209980,
        'first_name' => 'Sam',
        'last_name' => 'Cruz',
        'gender' => 'other',
        'birth_date' => '2003-04-12',
        'academic_year' => 2,
        // Simulate legacy mismatched record saved under annual basis with a monthly bracket key.
        'income_bracket_mode' => 'annual',
        'use_same_parent_income' => true,
        'family_income_bracket' => '20k_to_40k',
    ]);

    $basePayload = [
        'student_type' => 'college',
        'student_id' => '209980',
        'first_name' => 'Sam',
        'last_name' => 'Cruz',
        'gender' => 'other',
        'birth_date' => '2003-04-12',
        'course_id' => $this->course->id,
        'academic_year' => 2,
    ];

    // Reopen and explicitly save monthly basis with shared family income.
    $this->actingAs($this->admin)
        ->put(portalUrlForAdministrators("/administrators/students/{$student->id}"), [
            ...$basePayload,
            'income_bracket_mode' => 'monthly',
            'use_same_parent_income' => true,
            'family_income_bracket' => '20k_to_40k',
        ])
        ->assertRedirect();

    $student->refresh();
    expect($student->income_bracket_mode)->toBe('monthly')
        ->and((bool) $student->use_same_parent_income)->toBeTrue()
        ->and($student->family_income_bracket)->toBe('20k_to_40k')
        ->and($student->father_income_bracket)->toBeNull()
        ->and($student->mother_income_bracket)->toBeNull();

    // Update another field without resending income basis or flag -> existing monthly basis preserved.
    $this->actingAs($this->admin)
        ->put(portalUrlForAdministrators("/administrators/students/{$student->id}"), [
            ...$basePayload,
            'family_income_bracket' => '40k_to_80k',
        ])
        ->assertRedirect();

    $student->refresh();
    expect($student->income_bracket_mode)->toBe('monthly')
        ->and($student->family_income_bracket)->toBe('40k_to_80k');

    // Switch to separate parents under annual basis.
    $this->actingAs($this->admin)
        ->put(portalUrlForAdministrators("/administrators/students/{$student->id}"), [
            ...$basePayload,
            'income_bracket_mode' => 'annual',
            'use_same_parent_income' => false,
            'family_income_bracket' => '40k_to_80k',
            'father_income_bracket' => 'below_250k',
            'mother_income_bracket' => '250001_to_400k',
        ])
        ->assertRedirect();

    $student->refresh();
    expect($student->income_bracket_mode)->toBe('annual')
        ->and((bool) $student->use_same_parent_income)->toBeFalse()
        ->and($student->family_income_bracket)->toBeNull()
        ->and($student->father_income_bracket)->toBe('below_250k')
        ->and($student->mother_income_bracket)->toBe('250001_to_400k');
});

it('rejects unsupported income_bracket_mode values on administrator updates', function (): void {
    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $this->course->id,
        'student_type' => StudentType::College,
        'student_id' => 209981,
        'gender' => 'other',
        'birth_date' => '2003-04-12',
        'academic_year' => 2,
    ]);

    $this->actingAs($this->admin)
        ->put(portalUrlForAdministrators("/administrators/students/{$student->id}"), [
            'student_type' => 'college',
            'student_id' => '209981',
            'first_name' => 'Sam',
            'last_name' => 'Cruz',
            'gender' => 'other',
            'birth_date' => '2003-04-12',
            'course_id' => $this->course->id,
            'academic_year' => 2,
            'income_bracket_mode' => 'weekly',
        ])
        ->assertSessionHasErrors('income_bracket_mode');
});

it('exports monthly income labels using the stored basis and avoids guessing mismatched keys', function (): void {
    $workbook = app(RegistrarStudentProfileWorkbook::class);

    $monthlyStudent = Student::factory()->make([
        'income_bracket_mode' => 'monthly',
        'use_same_parent_income' => true,
        'family_income_bracket' => '20k_to_40k',
    ]);
    $ambiguousStudent = Student::factory()->make([
        'income_bracket_mode' => 'annual',
        'use_same_parent_income' => true,
        'family_income_bracket' => '20k_to_40k',
    ]);
    foreach ([$monthlyStudent, $ambiguousStudent] as $s) {
        $s->setRelation('studentParentInfo', null);
        $s->setRelation('studentContactsInfo', null);
        $s->setRelation('studentEducationInfo', null);
        $s->setRelation('personalInfo', null);
    }

    $sheet = new RegistrarEnrollmentDetailSheet([
        ['profile_values' => $workbook->profileValues($monthlyStudent)],
        ['profile_values' => $workbook->profileValues($ambiguousStudent)],
    ], [], $workbook);

    $rows = $sheet->array();
    $monthlyRow = array_combine($sheet->headings(), $rows[0]);
    $ambiguousRow = array_combine($sheet->headings(), $rows[1]);

    expect($monthlyRow['Income Basis'])->toBe('Monthly Income')
        ->and($monthlyRow['Family Income Bracket'])->toBe($workbook->incomeOptionsForMode('monthly')['20k_to_40k'])
        ->and($ambiguousRow['Income Basis'])->toBe('Annual Income')
        ->and($ambiguousRow['Family Income Bracket'])->toBe('20k_to_40k');
});
