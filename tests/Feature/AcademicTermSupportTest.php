<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Http\Requests\Administrators\ListTuitionAdjustmentRowsRequest;
use App\Http\Requests\Administrators\ResolveTuitionAdjustmentRowsRequest;
use App\Http\Requests\Administrators\StoreTuitionAdjustmentSpreadsheetImportRequest;
use App\Http\Requests\Api\V1\UpdateDesktopContextRequest;
use App\Http\Requests\StoreStudentTuitionUpdateRequest;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\StatementOfAccountIssuance;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Models\StudentTuitionUpdateRequest;
use App\Models\User;
use App\Notifications\StatementOfAccountAdjustedNotification;
use App\Notifications\StudentTuitionUpdateRequestReviewedNotification;
use App\Services\GeneralSettingsService;
use App\Support\AcademicTerm;
use Illuminate\Support\Facades\Validator;
use Spatie\Permission\Models\Permission;

it('centralizes supported academic terms 1, 2, and 3 and exposes them via GeneralSettingsService', function (): void {
    $settings = app(GeneralSettingsService::class);

    expect(AcademicTerm::values())->toBe([1, 2, 3])
        ->and(AcademicTerm::isSupported(3))->toBeTrue()
        ->and(AcademicTerm::isSupported('3'))->toBeTrue()
        ->and(AcademicTerm::isSupported(4))->toBeFalse()
        ->and($settings->getAvailableSemesters())->toBe([
            1 => '1st Semester',
            2 => '2nd Semester',
            3 => 'Summer / 3rd Term',
        ])
        ->and(AcademicTerm::label(3))->toBe('Summer / 3rd Term')
        ->and(AcademicTerm::shortLabel(3))->toBe('Summer / 3rd')
        ->and(AcademicTerm::ordinal(3))->toBe('3rd');
});

it('accepts semester 3 across settings, finance, tuition-adjustment, and desktop form requests', function (): void {
    foreach ([
        new ListTuitionAdjustmentRowsRequest,
        new ResolveTuitionAdjustmentRowsRequest,
        new StoreTuitionAdjustmentSpreadsheetImportRequest,
        new UpdateDesktopContextRequest,
        new StoreStudentTuitionUpdateRequest,
    ] as $request) {
        $validator = Validator::make(['semester' => 3], ['semester' => $request->rules()['semester']]);
        expect($validator->fails())->toBeFalse();

        $invalid = Validator::make(['semester' => 4], ['semester' => $request->rules()['semester']]);
        expect($invalid->fails())->toBeTrue();
    }
});

it('allows configuring term 3 in academic calendar settings and querying third-term finance reports', function (): void {
    $school = School::factory()->create();
    $admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $school->id,
    ]);
    $permission = Permission::findOrCreate('finance.view', 'web');
    $schoolManagePerm = Permission::findOrCreate('system.manage', 'web');
    $admin->givePermissionTo([$permission, $schoolManagePerm]);

    GeneralSetting::factory()->create([
        'school_starting_date' => '2026-04-01',
        'school_ending_date' => '2026-07-31',
        'semester' => 3,
    ]);

    $this->actingAs($admin)
        ->getJson('/administrators/finance/reports/revenue-breakdown?school_year=2025%20-%202026&semester=3')
        ->assertOk()
        ->assertJsonPath('summary.semester', 3);

    $this->actingAs($admin)
        ->getJson('/administrators/finance/reports/outstanding-balances?school_year=2025%20-%202026&semester=3')
        ->assertOk()
        ->assertJsonPath('summary.semester', 3);

    $this->actingAs($admin)
        ->getJson('/administrators/finance/reports/scholarship?school_year=2025%20-%202026&semester=3')
        ->assertOk()
        ->assertJsonPath('summary.semester', 3);

    $this->actingAs($admin)
        ->getJson('/administrators/finance/reports/fully-paid?school_year=2025%20-%202026&semester=3')
        ->assertOk()
        ->assertJsonPath('summary.semester', 3);
});

it('formats term 3 accurately in SOA verification and finance notifications without labeling it as 2nd Semester', function (): void {
    $school = School::factory()->create(['name' => 'Global University']);
    $student = Student::factory()->create(['school_id' => $school->id]);
    $user = User::factory()->create(['school_id' => $school->id]);

    $enrollment = StudentEnrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'school_year' => '2025 - 2026',
        'semester' => 3,
    ]);
    $tuition = StudentTuition::query()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'school_year' => '2025 - 2026',
        'semester' => 3,
        'academic_year' => 1,
        'total_tuition' => 5000,
        'overall_tuition' => 5000,
        'total_balance' => 5000,
    ]);
    $updateRequest = StudentTuitionUpdateRequest::query()->create([
        'student_id' => $student->id,
        'submitted_by_user_id' => $user->id,
        'student_tuition_id' => $tuition->id,
        'school_year' => '2025 - 2026',
        'semester' => 3,
        'concern_type' => StudentTuitionUpdateRequest::ConcernMissingPayment,
        'amount' => 1000,
        'receipt_number' => 'OR-TERM3-01',
        'details' => 'Third term receipt verification',
        'status' => StudentTuitionUpdateRequest::StatusResolved,
        'reviewed_by_user_id' => $user->id,
        'resolved_at' => now(),
    ]);

    $soaNotification = new StatementOfAccountAdjustedNotification(
        studentId: $student->id,
        studentName: 'Test Student',
        schoolYear: '2025 - 2026',
        semester: 3,
        before: ['total_balance' => 5000],
        after: ['total_balance' => 4000],
        adjustmentNote: 'Term 3 adjustment',
        changedByUserId: $user->id,
        changedByName: $user->name,
    );
    $soaArray = $soaNotification->toArray($user);
    expect($soaArray['message'])->toContain('Summer / 3rd Term')
        ->and($soaArray['message'])->not->toContain('2nd Semester');

    $reviewNotification = new StudentTuitionUpdateRequestReviewedNotification($updateRequest);
    $mail = $reviewNotification->toMail($user);
    expect($mail->subject)->toContain('Summer / 3rd Term')
        ->and($mail->subject)->not->toContain('2nd Semester');

    $soa = app(\App\Services\StatementOfAccountService::class)->issue($student, $user, '2025 - 2026', 3);
    expect($soa['issuance']->snapshot['filters']['semester'])->toBe(3);

    $this->get($soa['view_data']['verification_url'])
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('document.term', 'Summer / 3rd Term, A.Y. 2025 - 2026')
        );
});
