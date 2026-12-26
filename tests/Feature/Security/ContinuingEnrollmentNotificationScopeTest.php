<?php

declare(strict_types=1);

use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Models\Course;
use App\Models\Department;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\User;
use App\Services\EnrollmentNotificationRecipientService;
use App\Services\StudentConfigurationService;
use App\Services\StudentContinuingEnrollmentService;
use App\Services\TenantContext;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    GeneralSetting::query()->create([
        'site_name' => 'KoAkademy',
        'school_starting_date' => now()->startOfYear()->toDateString(),
        'school_ending_date' => now()->endOfYear()->toDateString(),
        'semester' => 1,
    ]);

    app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true));

    Permission::firstOrCreate([
        'name' => 'View:StudentEnrollment',
        'guard_name' => 'web',
    ]);
    Permission::firstOrCreate([
        'name' => 'ViewAny:StudentEnrollment',
        'guard_name' => 'web',
    ]);
});

/**
 * @return array{
 *     schoolA: School,
 *     schoolB: School,
 *     courseA: Course,
 *     subjectA: Subject,
 *     studentA: Student,
 *     schoolYear: string
 * }
 */
function makeContinuingNotificationFixture(): array
{
    $schoolA = School::factory()->create(['name' => 'School Alpha', 'is_active' => true]);
    $schoolB = School::factory()->create(['name' => 'School Beta', 'is_active' => true]);

    app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true), $schoolA->id);
    app(TenantContext::class)->setCurrentSchool($schoolA);

    $departmentA = Department::factory()->create(['school_id' => $schoolA->id]);
    $courseA = Course::factory()->create([
        'school_id' => $schoolA->id,
        'department_id' => $departmentA->id,
        'is_active' => true,
    ]);

    $subjectA = Subject::factory()->create([
        'course_id' => $courseA->id,
        'academic_year' => 2,
        'semester' => 1,
        'lecture' => 3,
        'laboratory' => 0,
        'units' => 3,
    ]);

    $studentA = Student::factory()->create([
        'school_id' => $schoolA->id,
        'institution_id' => $schoolA->id,
        'course_id' => $courseA->id,
        'first_name' => 'Maria',
        'last_name' => 'Confidentialia',
        'email' => 'maria.confidentialia@example.com',
        'student_id' => 2026998877,
        'academic_year' => 1,
        'status' => StudentStatus::Enrolled,
    ]);

    $startYear = (int) now()->startOfYear()->year;

    return [
        'schoolA' => $schoolA,
        'schoolB' => $schoolB,
        'courseA' => $courseA,
        'subjectA' => $subjectA,
        'studentA' => $studentA,
        'schoolYear' => $startYear.' - '.($startYear + 1),
    ];
}

it('notifies only active authorized same-school staff and unscoped platform oversight on web continuing enrollment', function (): void {
    $fixture = makeContinuingNotificationFixture();
    $schoolA = $fixture['schoolA'];
    $schoolB = $fixture['schoolB'];

    $registrarRole = Role::firstOrCreate(['name' => UserRole::Registrar->value, 'guard_name' => 'web']);
    $registrarRole->givePermissionTo(['ViewAny:StudentEnrollment', 'View:StudentEnrollment']);

    $developerRole = Role::firstOrCreate(['name' => UserRole::Developer->value, 'guard_name' => 'web']);
    $librarianRole = Role::firstOrCreate(['name' => UserRole::Librarian->value, 'guard_name' => 'web']);

    // Expected recipients
    $schoolARegistrar = User::factory()->create([
        'role' => UserRole::User,
        'school_id' => $schoolA->id,
    ]);
    $schoolARegistrar->assignRole($registrarRole);

    // Matches both primary school_id and active pivot; must receive only once.
    $schoolAAdminDualBound = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $schoolA->id,
    ]);
    $schoolAAdminDualBound->givePermissionTo('View:StudentEnrollment');
    $schoolAAdminDualBound->addToOrganization($schoolA, ['is_active' => true, 'is_primary' => true]);

    $pivotOnlyRegistrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => null,
    ]);
    $pivotOnlyRegistrar->givePermissionTo('View:StudentEnrollment');
    $pivotOnlyRegistrar->addToOrganization($schoolA, ['is_active' => true]);

    $multiSchoolAuthorizedRegistrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $schoolB->id,
    ]);
    $multiSchoolAuthorizedRegistrar->givePermissionTo('View:StudentEnrollment');
    $multiSchoolAuthorizedRegistrar->addToOrganization($schoolA, ['is_active' => true]);

    $unscopedSuperAdmin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => null,
    ]);

    $unscopedSpatieDeveloper = User::factory()->create([
        'role' => UserRole::User,
        'school_id' => null,
    ]);
    $unscopedSpatieDeveloper->assignRole($developerRole);

    // Excluded recipients
    $schoolBRegistrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $schoolB->id,
    ]);
    $schoolBRegistrar->assignRole($registrarRole);

    $schoolBAdmin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $schoolB->id,
    ]);
    $schoolBAdmin->givePermissionTo('View:StudentEnrollment');

    $schoolBSuperAdmin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => $schoolB->id,
    ]);

    $superAdminPivotOnlySchoolB = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => null,
    ]);
    $superAdminPivotOnlySchoolB->addToOrganization($schoolB, ['is_active' => true]);

    $superAdminRevokedSchoolA = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => null,
    ]);
    $superAdminRevokedSchoolA->addToOrganization($schoolA, ['is_active' => false]);

    $unscopedPlainAdmin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => null,
    ]);
    $unscopedPlainAdmin->givePermissionTo('View:StudentEnrollment');

    $revokedPrimaryRegistrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $schoolA->id,
    ]);
    $revokedPrimaryRegistrar->givePermissionTo('View:StudentEnrollment');
    $revokedPrimaryRegistrar->addToOrganization($schoolA, ['is_active' => false]);

    $revokedMultiSchoolRegistrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $schoolB->id,
    ]);
    $revokedMultiSchoolRegistrar->givePermissionTo('View:StudentEnrollment');
    $revokedMultiSchoolRegistrar->addToOrganization($schoolA, ['is_active' => false]);

    $unauthorizedMultiSchoolUser = User::factory()->create([
        'role' => UserRole::Librarian,
        'school_id' => $schoolB->id,
    ]);
    $unauthorizedMultiSchoolUser->addToOrganization($schoolA, ['is_active' => true]);

    $suspendedSchoolARegistrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $schoolA->id,
        'suspended_at' => now(),
    ]);
    $suspendedSchoolARegistrar->givePermissionTo('View:StudentEnrollment');

    $suspendedSuperAdmin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => null,
        'suspended_at' => now(),
    ]);

    $deletedSchoolARegistrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $schoolA->id,
    ]);
    $deletedSchoolARegistrar->givePermissionTo('View:StudentEnrollment');
    $deletedSchoolARegistrar->delete();

    $schoolAHrManager = User::factory()->create([
        'role' => UserRole::HRManager,
        'school_id' => $schoolA->id,
    ]);

    $schoolARegistrarNoPermission = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $schoolA->id,
    ]);

    $schoolAViewAnyOnly = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $schoolA->id,
    ]);
    $schoolAViewAnyOnly->givePermissionTo('ViewAny:StudentEnrollment');

    $schoolAStudentWithPermission = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $schoolA->id,
    ]);
    $schoolAStudentWithPermission->givePermissionTo('View:StudentEnrollment');

    $schoolAFacultyWithPermission = User::factory()->create([
        'role' => UserRole::Professor,
        'school_id' => $schoolA->id,
    ]);
    $schoolAFacultyWithPermission->givePermissionTo('View:StudentEnrollment');

    $downgradedLegacySuperAdmin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => null,
    ]);
    $downgradedLegacySuperAdmin->assignRole($librarianRole);

    Illuminate\Support\Facades\Mail::fake();
    $sessionCookie = (string) config('session.cookie');
    $otpResponse = $this->postJson(route('enrollment.identity-proof.request'), [
        'email' => 'maria.confidentialia@example.com',
        'student_id' => '2026998877',
        'action' => 'continuing_lookup',
    ])->assertOk();

    $cookieValue = $otpResponse->getCookie($sessionCookie)?->getValue();
    if ($cookieValue !== null) {
        $this->withCredentials()->withCookie($sessionCookie, $cookieValue);
    }

    $otp = null;
    Illuminate\Support\Facades\Mail::assertQueued(App\Mail\EnrollmentIdentityVerificationMail::class, function (App\Mail\EnrollmentIdentityVerificationMail $mail) use (&$otp): bool {
        $otp = $mail->otp;

        return true;
    });

    $lookup = $this->postJson(route('enrollment.lookup'), [
        'email' => 'maria.confidentialia@example.com',
        'student_id' => '2026998877',
        'verification_code' => $otp,
    ])->assertOk()->assertJsonPath('matched', true);

    $response = $this->post(route('enrollment.continuing.store'), [
        'email' => 'maria.confidentialia@example.com',
        'student_id' => '2026998877',
        'proof_token' => $lookup->json('submit_proof'),
        'academic_year' => 2,
        'subjects' => [
            [
                'subject_id' => $fixture['subjectA']->id,
                'is_modular' => false,
            ],
        ],
        'consent' => true,
    ]);

    $response->assertRedirect(route('enrollment.create'));
    $response->assertSessionHas('flash.success');
    expect(json_encode(session('filament.notifications')))
        ->not->toContain('New Re-Enrollment Submitted')
        ->not->toContain('View Enrollment')
        ->not->toContain('Maria')
        ->not->toContain('Confidentialia')
        ->not->toContain('2026998877');
    expect(app(Filament\Notifications\NotificationMailbox::class)->hasPendingNotifications())->toBeFalse()
        ->and(app(Filament\Notifications\NotificationMailbox::class)->hasPublishedNotifications())->toBeFalse();

    $enrollment = StudentEnrollment::query()
        ->withoutSchoolScope()
        ->where('student_id', $fixture['studentA']->id)
        ->latest('id')
        ->firstOrFail();

    $expectedRecipientIds = [
        $schoolARegistrar->id,
        $schoolAAdminDualBound->id,
        $pivotOnlyRegistrar->id,
        $multiSchoolAuthorizedRegistrar->id,
        $unscopedSuperAdmin->id,
        $unscopedSpatieDeveloper->id,
    ];

    $excludedRecipientIds = [
        $schoolBRegistrar->id,
        $schoolBAdmin->id,
        $schoolBSuperAdmin->id,
        $superAdminPivotOnlySchoolB->id,
        $superAdminRevokedSchoolA->id,
        $unscopedPlainAdmin->id,
        $revokedPrimaryRegistrar->id,
        $revokedMultiSchoolRegistrar->id,
        $unauthorizedMultiSchoolUser->id,
        $suspendedSchoolARegistrar->id,
        $suspendedSuperAdmin->id,
        $deletedSchoolARegistrar->id,
        $schoolAHrManager->id,
        $schoolARegistrarNoPermission->id,
        $schoolAViewAnyOnly->id,
        $schoolAStudentWithPermission->id,
        $schoolAFacultyWithPermission->id,
        $downgradedLegacySuperAdmin->id,
    ];

    $notifications = DB::table('notifications')
        ->where('notifiable_type', User::class)
        ->get();

    $actualRecipientIds = $notifications->pluck('notifiable_id')
        ->map(static fn (mixed $id): int => (int) $id)
        ->sort()
        ->values()
        ->all();

    sort($expectedRecipientIds);
    expect($actualRecipientIds)->toBe($expectedRecipientIds);

    foreach ($excludedRecipientIds as $excludedId) {
        expect($notifications->where('notifiable_id', $excludedId)->count())->toBe(0);
    }

    $samplePayload = (string) $notifications->first()?->data;
    $decodedPayload = json_decode($samplePayload, true, 512, JSON_THROW_ON_ERROR);
    expect($decodedPayload['title'] ?? null)->toBe('New Re-Enrollment Submitted')
        ->and($decodedPayload['body'] ?? null)->toBe(sprintf(
            'Continuing enrollment #%d was submitted for 1st Semester, %s.',
            $enrollment->id,
            $fixture['schoolYear'],
        ))
        ->and($decodedPayload['actions'][0]['url'] ?? null)->toBe(
            route('admin.student-enrollments.open', ['record' => $enrollment->id], false)
        )
        ->and($samplePayload)
        ->not->toContain('Maria')
        ->not->toContain('Confidentialia')
        ->not->toContain('2026998877');
});

it('fails closed when an enrollment has no valid school id', function (): void {
    $fixture = makeContinuingNotificationFixture();

    $schoolARegistrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $fixture['schoolA']->id,
    ]);
    $schoolARegistrar->givePermissionTo('View:StudentEnrollment');

    User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => null,
    ]);

    $service = app(EnrollmentNotificationRecipientService::class);

    $nullSchoolEnrollment = StudentEnrollment::withoutSchoolScope()->make([
        'school_id' => null,
        'student_id' => $fixture['studentA']->id,
    ]);

    $missingSchoolEnrollment = StudentEnrollment::withoutSchoolScope()->make([
        'school_id' => 999999,
        'student_id' => $fixture['studentA']->id,
    ]);

    $deletedSchool = School::factory()->create(['is_active' => true]);
    $deletedSchoolId = $deletedSchool->id;
    $deletedSchool->delete();

    $deletedSchoolEnrollment = StudentEnrollment::withoutSchoolScope()->make([
        'school_id' => $deletedSchoolId,
        'student_id' => $fixture['studentA']->id,
    ]);

    expect($service->continuingEnrollmentRecipients($nullSchoolEnrollment))->toBeEmpty()
        ->and($service->continuingEnrollmentRecipients($missingSchoolEnrollment))->toBeEmpty()
        ->and($service->continuingEnrollmentRecipients($deletedSchoolEnrollment))->toBeEmpty();
});

it('scopes mobile continuing enrollment notifications to authorized same-school staff and minimizes identifiers', function (): void {
    GeneralSetting::query()->update(['online_enrollment_enabled' => true]);

    $fixture = makeContinuingNotificationFixture();
    $schoolA = $fixture['schoolA'];
    $schoolB = $fixture['schoolB'];

    $actor = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $schoolA->id,
        'email' => $fixture['studentA']->email,
        'record_id' => (string) $fixture['studentA']->id,
    ]);

    $schoolARegistrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $schoolA->id,
    ]);
    $schoolARegistrar->givePermissionTo('View:StudentEnrollment');

    $schoolBRegistrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $schoolB->id,
    ]);
    $schoolBRegistrar->givePermissionTo('View:StudentEnrollment');

    $revokedSchoolARegistrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $schoolA->id,
    ]);
    $revokedSchoolARegistrar->givePermissionTo('View:StudentEnrollment');
    $revokedSchoolARegistrar->addToOrganization($schoolA, ['is_active' => false]);

    $schoolAHrManager = User::factory()->create([
        'role' => UserRole::HRManager,
        'school_id' => $schoolA->id,
    ]);

    $suspendedSchoolARegistrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $schoolA->id,
        'suspended_at' => now(),
    ]);
    $suspendedSchoolARegistrar->givePermissionTo('View:StudentEnrollment');

    $result = app(StudentContinuingEnrollmentService::class)->submit(
        student: $fixture['studentA'],
        actor: $actor,
        subjectIds: [$fixture['subjectA']->id],
        academicYear: 2,
    );

    $notifications = DB::table('notifications')
        ->where('notifiable_type', User::class)
        ->get();

    expect($notifications->pluck('notifiable_id')->map(static fn (mixed $id): int => (int) $id)->all())
        ->toBe([$schoolARegistrar->id]);

    $payload = (string) $notifications->first()?->data;
    expect($payload)
        ->toContain('New Mobile Re-Enrollment Submitted')
        ->toContain('#'.$result['enrollment_id'])
        ->not->toContain('Maria')
        ->not->toContain('Confidentialia')
        ->not->toContain('2026998877');
});

it('excludes SuperAdmin accounts bound only to soft-deleted schools from unscoped platform oversight', function (): void {
    $fixture = makeContinuingNotificationFixture();
    $schoolA = $fixture['schoolA'];

    $enrollment = StudentEnrollment::withoutSchoolScope()->create([
        'school_id' => $schoolA->id,
        'student_id' => $fixture['studentA']->id,
        'course_id' => $fixture['courseA']->id,
        'semester' => 1,
        'academic_year' => 2,
        'school_year' => $fixture['schoolYear'],
        'status' => 'Pending',
    ]);

    $deletedSchool = School::factory()->create(['is_active' => true]);
    $deletedSchoolActiveMember = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => null,
    ]);
    $deletedSchoolActiveMember->addToOrganization($deletedSchool, ['is_active' => true]);

    $deletedSchoolInactiveMember = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => null,
    ]);
    $deletedSchoolInactiveMember->addToOrganization($deletedSchool, ['is_active' => false]);

    $unscopedSuperAdmin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => null,
    ]);

    $deletedSchool->delete();

    $service = app(EnrollmentNotificationRecipientService::class);
    $recipientIds = $service->continuingEnrollmentRecipients($enrollment)
        ->pluck('id')
        ->all();

    expect($recipientIds)->toBe([$unscopedSuperAdmin->id])
        ->and($service->canOpenContinuingEnrollment($deletedSchoolActiveMember, $enrollment))->toBeFalse()
        ->and($service->canOpenContinuingEnrollment($deletedSchoolInactiveMember, $enrollment))->toBeFalse()
        ->and($service->canOpenContinuingEnrollment($unscopedSuperAdmin, $enrollment))->toBeTrue();
});

it('excludes SecurityGuard and MaintenanceStaff from continuing enrollment recipients even with View permission', function (): void {
    $fixture = makeContinuingNotificationFixture();
    $schoolA = $fixture['schoolA'];

    $enrollment = StudentEnrollment::withoutSchoolScope()->create([
        'school_id' => $schoolA->id,
        'student_id' => $fixture['studentA']->id,
        'course_id' => $fixture['courseA']->id,
        'semester' => 1,
        'academic_year' => 2,
        'school_year' => $fixture['schoolYear'],
        'status' => 'Pending',
    ]);

    $securityGuardRole = Role::firstOrCreate(['name' => UserRole::SecurityGuard->value, 'guard_name' => 'web']);
    $maintenanceRole = Role::firstOrCreate(['name' => UserRole::MaintenanceStaff->value, 'guard_name' => 'web']);
    $registrarRole = Role::firstOrCreate(['name' => UserRole::Registrar->value, 'guard_name' => 'web']);

    $securityGuard = User::factory()->create([
        'role' => UserRole::SecurityGuard,
        'school_id' => $schoolA->id,
    ]);
    $securityGuard->givePermissionTo('View:StudentEnrollment');

    $spatieSecurityGuard = User::factory()->create([
        'role' => UserRole::User,
        'school_id' => $schoolA->id,
    ]);
    $spatieSecurityGuard->assignRole($securityGuardRole);
    $spatieSecurityGuard->givePermissionTo('View:StudentEnrollment');

    $maintenanceStaff = User::factory()->create([
        'role' => UserRole::MaintenanceStaff,
        'school_id' => $schoolA->id,
    ]);
    $maintenanceStaff->givePermissionTo('View:StudentEnrollment');

    $spatieMaintenanceStaff = User::factory()->create([
        'role' => UserRole::User,
        'school_id' => $schoolA->id,
    ]);
    $spatieMaintenanceStaff->assignRole($maintenanceRole);
    $spatieMaintenanceStaff->givePermissionTo('View:StudentEnrollment');

    $spatieRegistrar = User::factory()->create([
        'role' => UserRole::User,
        'school_id' => $schoolA->id,
    ]);
    $spatieRegistrar->assignRole($registrarRole);
    $spatieRegistrar->givePermissionTo('View:StudentEnrollment');

    $service = app(EnrollmentNotificationRecipientService::class);
    $recipientIds = $service->continuingEnrollmentRecipients($enrollment)
        ->pluck('id')
        ->all();

    expect($recipientIds)->toBe([$spatieRegistrar->id])
        ->and($service->canOpenContinuingEnrollment($securityGuard, $enrollment))->toBeFalse()
        ->and($service->canOpenContinuingEnrollment($spatieSecurityGuard, $enrollment))->toBeFalse()
        ->and($service->canOpenContinuingEnrollment($maintenanceStaff, $enrollment))->toBeFalse()
        ->and($service->canOpenContinuingEnrollment($spatieMaintenanceStaff, $enrollment))->toBeFalse();
});

it('switches session school when an authorized multi-school recipient opens the notification link', function (): void {
    $fixture = makeContinuingNotificationFixture();
    $schoolA = $fixture['schoolA'];
    $schoolB = $fixture['schoolB'];

    $enrollment = StudentEnrollment::withoutSchoolScope()->create([
        'school_id' => $schoolA->id,
        'student_id' => $fixture['studentA']->id,
        'course_id' => $fixture['courseA']->id,
        'semester' => 1,
        'academic_year' => 2,
        'school_year' => $fixture['schoolYear'],
        'status' => 'Pending',
    ]);

    $multiSchoolRegistrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $schoolB->id,
    ]);
    $multiSchoolRegistrar->givePermissionTo(['ViewAny:StudentEnrollment', 'View:StudentEnrollment']);
    $multiSchoolRegistrar->addToOrganization($schoolA, ['is_active' => true]);

    $openUrl = route('admin.student-enrollments.open', ['record' => $enrollment->id], false);
    $viewUrl = route('filament.admin.resources.student-enrollments.view', ['record' => $enrollment->id], false);

    // Direct Filament link under school B session fails closed with 404.
    app(TenantContext::class)->reset();
    $this->actingAs($multiSchoolRegistrar)
        ->withSession(['current_school_id' => $schoolB->id])
        ->get($viewUrl)
        ->assertNotFound();

    // Notification link switches session to school A before redirecting to the view page.
    app(TenantContext::class)->reset();
    $redirectResponse = $this->actingAs($multiSchoolRegistrar)
        ->withSession(['current_school_id' => $schoolB->id])
        ->get($openUrl);

    $redirectResponse->assertRedirect($viewUrl);
    $redirectResponse->assertSessionHas('current_school_id', $schoolA->id);

    app(TenantContext::class)->reset();
    $this->actingAs($multiSchoolRegistrar)
        ->withSession(['current_school_id' => $schoolA->id])
        ->get($viewUrl)
        ->assertSuccessful();
});

it('switches session school for unscoped SuperAdmin and denies unauthorized users without mutating a valid session', function (): void {
    $fixture = makeContinuingNotificationFixture();
    $schoolA = $fixture['schoolA'];
    $schoolB = $fixture['schoolB'];

    $enrollment = StudentEnrollment::withoutSchoolScope()->create([
        'school_id' => $schoolA->id,
        'student_id' => $fixture['studentA']->id,
        'course_id' => $fixture['courseA']->id,
        'semester' => 1,
        'academic_year' => 2,
        'school_year' => $fixture['schoolYear'],
        'status' => 'Pending',
    ]);

    $openUrl = route('admin.student-enrollments.open', ['record' => $enrollment->id], false);
    $viewUrl = route('filament.admin.resources.student-enrollments.view', ['record' => $enrollment->id], false);

    $unscopedSuperAdmin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => null,
    ]);

    app(TenantContext::class)->reset();
    $this->actingAs($unscopedSuperAdmin)
        ->withSession(['current_school_id' => $schoolB->id])
        ->get($openUrl)
        ->assertRedirect($viewUrl)
        ->assertSessionHas('current_school_id', $schoolA->id);

    $otherSchoolRegistrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $schoolB->id,
    ]);
    $otherSchoolRegistrar->givePermissionTo('View:StudentEnrollment');

    $revokedMultiSchoolRegistrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $schoolB->id,
    ]);
    $revokedMultiSchoolRegistrar->givePermissionTo('View:StudentEnrollment');
    $revokedMultiSchoolRegistrar->addToOrganization($schoolA, ['is_active' => false]);

    $schoolBSuperAdmin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => $schoolB->id,
    ]);

    $securityGuard = User::factory()->create([
        'role' => UserRole::SecurityGuard,
        'school_id' => $schoolA->id,
    ]);
    $securityGuard->givePermissionTo('View:StudentEnrollment');

    // A stale school selection must be revalidated by the tenant middleware.
    // The guard cannot access school B, so the request falls back to school A
    // but the notification link still fails closed for the unauthorized role.
    app(TenantContext::class)->reset();
    $this->actingAs($securityGuard)
        ->withSession(['current_school_id' => $schoolB->id])
        ->get($openUrl)
        ->assertNotFound()
        ->assertSessionHas('current_school_id', $schoolA->id);

    // School B is now a valid selection for this guard. The notification-link
    // authorization must still deny access and leave that selection unchanged.
    $securityGuard->addToOrganization($schoolB, ['is_active' => true]);

    foreach ([$otherSchoolRegistrar, $revokedMultiSchoolRegistrar, $schoolBSuperAdmin, $securityGuard] as $unauthorizedUser) {
        app(TenantContext::class)->reset();
        $this->actingAs($unauthorizedUser)
            ->withSession(['current_school_id' => $schoolB->id])
            ->get($openUrl)
            ->assertNotFound()
            ->assertSessionHas('current_school_id', $schoolB->id);
    }

    auth()->logout();
    app(TenantContext::class)->reset();
    $this->get($openUrl)->assertRedirect(route('login'));
});
