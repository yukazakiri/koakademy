<?php

declare(strict_types=1);

use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Mail\StudentBulkMessage;
use App\Models\GeneralSetting;
use App\Models\GradeReleaseClearance;
use App\Models\Student;
use App\Models\StudentStatusRecord;
use App\Models\User;
use App\Services\GeneralSettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    GeneralSetting::factory()->create([
        'semester' => 2,
        'school_starting_date' => '2024-08-01',
        'school_ending_date' => '2025-05-31',
        'enable_clearance_check' => true,
    ]);
});

it('bulk updates student status', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $students = Student::factory()->count(2)->create([
        'status' => StudentStatus::Applicant,
    ]);

    actingAs($user)
        ->patch(route('administrators.students.bulk-update-status'), [
            'student_ids' => $students->pluck('id')->all(),
            'status' => StudentStatus::Enrolled->value,
        ])
        ->assertRedirect();

    $settingsService = app(GeneralSettingsService::class);
    $currentYear = $settingsService->getCurrentSchoolYearString();
    $currentSemester = $settingsService->getCurrentSemester();

    foreach ($students as $student) {
        $record = StudentStatusRecord::query()
            ->where('student_id', $student->id)
            ->where('academic_year', $currentYear)
            ->where('semester', $currentSemester)
            ->first();

        expect($student->refresh()->status)->toBe(StudentStatus::Enrolled)
            ->and($record)->not->toBeNull()
            ->and($record?->status)->toBe(StudentStatus::Enrolled);
    }
});

it('bulk updates student clearance for current semester', function (): void {
    Permission::firstOrCreate(['name' => 'manage_clearance', 'guard_name' => 'web']);
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $user->givePermissionTo('manage_clearance');
    $students = Student::factory()->count(2)->create();

    actingAs($user)
        ->post(route('administrators.students.bulk-manage-clearance'), [
            'student_ids' => $students->pluck('id')->all(),
            'is_cleared' => true,
        ])
        ->assertRedirect();

    $settingsService = app(GeneralSettingsService::class);
    $currentYear = $settingsService->getCurrentSchoolYearString();
    $currentSemester = $settingsService->getCurrentSemester();

    foreach ($students as $student) {
        $clearance = GradeReleaseClearance::query()
            ->where('student_id', $student->id)
            ->where('school_year', $currentYear)
            ->where('semester', $currentSemester)
            ->first();

        expect($clearance)->not->toBeNull()
            ->and($clearance?->is_cleared)->toBeTrue();
    }
});

it('denies bulk student clearance updates without the manage clearance permission', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $students = Student::factory()->count(2)->create();

    actingAs($user)
        ->post(route('administrators.students.bulk-manage-clearance'), [
            'student_ids' => $students->pluck('id')->all(),
            'is_cleared' => true,
        ])
        ->assertForbidden();

    $settingsService = app(GeneralSettingsService::class);

    $clearances = GradeReleaseClearance::query()
        ->whereIn('student_id', $students->pluck('id')->all())
        ->where('school_year', $settingsService->getCurrentSchoolYearString())
        ->where('semester', $settingsService->getCurrentSemester())
        ->get();

    expect($clearances)->toBeEmpty();
});

it('allows super admins to bulk update student clearance without the permission grant', function (): void {
    $user = User::factory()->create(['role' => UserRole::SuperAdmin]);
    $students = Student::factory()->count(2)->create();

    actingAs($user)
        ->post(route('administrators.students.bulk-manage-clearance'), [
            'student_ids' => $students->pluck('id')->all(),
            'is_cleared' => true,
        ])
        ->assertRedirect();
});

it('bulk soft deletes students', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $students = Student::factory()->count(2)->create();

    actingAs($user)
        ->delete(route('administrators.students.bulk-destroy'), [
            'student_ids' => $students->pluck('id')->all(),
        ])
        ->assertRedirect();

    $deletedStudents = Student::withTrashed()->whereIn('id', $students->pluck('id')->all())->get();

    expect($deletedStudents->count())->toBe(2)
        ->and($deletedStudents->every(fn (Student $student): bool => $student->trashed()))->toBeTrue();
});

it('bulk sends a formal email to students with addresses', function (string $routePrefix): void {
    Mail::fake();

    $user = User::factory()->create(['role' => UserRole::Admin]);
    $students = Student::factory()->count(2)->create([
        'email' => null,
    ]);

    $students->first()->update(['email' => 'student@example.com']);

    $route = route("{$routePrefix}.students.bulk-email");
    $payload = [
        'student_ids' => $students->pluck('id')->all(),
        'subject' => 'Important Update',
        'message' => 'Please review your records.',
    ];
    if ($routePrefix === 'api.v1.admin') {
        Sanctum::actingAs($user, ['mobile:read']);
        $this->postJson($route, $payload)->assertForbidden();
        Sanctum::actingAs($user, ['mobile:write']);
        $this->postJson($route, $payload)
            ->assertOk()
            ->assertJsonPath('message', 'Sent 1 email(s). Skipped 1 student(s) without an email address.');
    } else {
        actingAs($user)->post($route, $payload)->assertRedirect();
    }

    Mail::assertSent(StudentBulkMessage::class, 1);
})->with(['web' => 'administrators', 'desktop API' => 'api.v1.admin']);

it('writes the bulk status update with a single statement per table', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $students = Student::factory()->count(20)->create([
        'status' => StudentStatus::Applicant,
    ]);

    $statements = [];

    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    actingAs($user)
        ->patch(route('administrators.students.bulk-update-status'), [
            'student_ids' => $students->pluck('id')->all(),
            'status' => StudentStatus::Enrolled->value,
        ])
        ->assertRedirect();

    $statusRecordUpserts = array_filter(
        $statements,
        static fn (string $sql): bool => str_contains($sql, 'on conflict')
    );

    $perStudentStatusUpdates = array_filter(
        $statements,
        static fn (string $sql): bool => str_starts_with(mb_strtolower(mb_trim($sql)), 'update "students"')
            && ! str_contains($sql, 'where "id" in')
    );

    expect($statusRecordUpserts)->toHaveCount(1)
        ->and($perStudentStatusUpdates)->toHaveCount(0);
});

it('keeps the audit trail of a bulk status update', function (): void {
    activity()->enableLogging();
    Activity::query()->delete();

    $user = User::factory()->create(['role' => UserRole::Admin]);
    $student = Student::factory()->create(['status' => StudentStatus::Applicant]);

    actingAs($user)
        ->patch(route('administrators.students.bulk-update-status'), [
            'student_ids' => [$student->id],
            'status' => StudentStatus::Enrolled->value,
        ])
        ->assertRedirect();

    $activity = Activity::query()
        ->where('log_name', 'student')
        ->where('event', 'updated')
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->subject_type)->toBe(Student::class)
        ->and($activity->subject_id)->toBe($student->id)
        ->and($activity->attribute_changes->get('attributes'))->toHaveKey('status');
});

it('keeps the audit trail of a bulk soft delete', function (): void {
    activity()->enableLogging();
    Activity::query()->delete();

    $user = User::factory()->create(['role' => UserRole::Admin]);
    $student = Student::factory()->create();

    actingAs($user)
        ->delete(route('administrators.students.bulk-destroy'), [
            'student_ids' => [$student->id],
        ])
        ->assertRedirect();

    $activity = Activity::query()
        ->where('log_name', 'student')
        ->where('event', 'deleted')
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->subject_type)->toBe(Student::class)
        ->and($activity->subject_id)->toBe($student->id);
});

it('bulk publishes and force publishes current-semester grades for selected students', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $completeStudent = Student::factory()->create();
    $partialStudent = Student::factory()->create(['school_id' => $completeStudent->school_id, 'course_id' => $completeStudent->course_id]);
    $subjectA = App\Models\Subject::factory()->create(['course_id' => $completeStudent->course_id, 'school_id' => $completeStudent->school_id]);
    $subjectB = App\Models\Subject::factory()->create(['course_id' => $completeStudent->course_id, 'school_id' => $completeStudent->school_id]);

    $settings = app(GeneralSettingsService::class);
    $year = $settings->getCurrentSchoolYearString();
    $semester = $settings->getCurrentSemester();

    App\Models\SubjectEnrollment::factory()->create([
        'student_id' => $completeStudent->id,
        'subject_id' => $subjectA->id,
        'school_id' => $completeStudent->school_id,
        'school_year' => $year,
        'semester' => $semester,
        'grade' => 89,
        'grade_outcome' => 'pass',
    ]);
    App\Models\SubjectEnrollment::factory()->create([
        'student_id' => $partialStudent->id,
        'subject_id' => $subjectA->id,
        'school_id' => $partialStudent->school_id,
        'school_year' => $year,
        'semester' => $semester,
        'grade' => 91,
        'grade_outcome' => 'pass',
    ]);
    App\Models\SubjectEnrollment::factory()->create([
        'student_id' => $partialStudent->id,
        'subject_id' => $subjectB->id,
        'school_id' => $partialStudent->school_id,
        'school_year' => $year,
        'semester' => $semester,
        'grade' => null,
        'grade_symbol' => null,
    ]);

    // Standard bulk publish releases completeStudent and skips partialStudent.
    actingAs($user)
        ->post(route('administrators.students.bulk-publish-grades'), [
            'student_ids' => [$completeStudent->id, $partialStudent->id],
            'force' => false,
        ])
        ->assertRedirect();

    expect(App\Models\GradeRelease::query()->where('student_id', $completeStudent->id)->exists())->toBeTrue()
        ->and(App\Models\GradeRelease::query()->where('student_id', $partialStudent->id)->exists())->toBeFalse();

    // Force bulk publish releases partialStudent's available grade.
    actingAs($user)
        ->post(route('administrators.students.bulk-publish-grades'), [
            'student_ids' => [$completeStudent->id, $partialStudent->id],
            'force' => true,
        ])
        ->assertRedirect();

    expect(App\Models\GradeRelease::query()->where('student_id', $partialStudent->id)->exists())->toBeTrue();
});
