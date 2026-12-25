<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Faculty;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    Permission::findOrCreate('Update:ClassEnrollment', 'web');
    Permission::findOrCreate('Update:Classes', 'web');

    $this->school = School::factory()->create();

    $this->faculty = Faculty::factory()->create(['school_id' => $this->school->id]);
    $this->facultyUser = User::factory()->create([
        'role' => UserRole::Instructor,
        'email' => $this->faculty->email,
        'record_id' => $this->faculty->id,
        'faculty_id_number' => $this->faculty->faculty_id_number,
        'school_id' => $this->school->id,
    ]);

    $this->registrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $this->school->id,
    ]);

    $this->admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->school->id,
    ]);

    $this->class = Classes::factory()->create([
        'faculty_id' => $this->faculty->id,
        'school_id' => $this->school->id,
    ]);

    $this->student = Student::factory()->create(['school_id' => $this->school->id]);
});

/**
 * @param  array<string, mixed>  $overrides
 */
function makeIntegrityEnrollment(Classes $class, Student $student, School $school, array $overrides = []): ClassEnrollment
{
    return ClassEnrollment::factory()->create(array_merge([
        'class_id' => $class->id,
        'student_id' => $student->id,
        'school_id' => $school->id,
        'prelim_grade' => 82.00,
        'midterm_grade' => 85.00,
        'finals_grade' => 88.00,
        'total_average' => 85.30,
        'remarks' => 'Original remark',
        'is_grades_finalized' => false,
        'is_grades_verified' => false,
        'verified_by' => null,
        'verified_at' => null,
        'verification_notes' => null,
    ], $overrides));
}

function assertEnrollmentSnapshotUnchanged(ClassEnrollment $enrollment, array $expected): void
{
    $fresh = $enrollment->fresh();

    expect((float) $fresh->prelim_grade)->toBe((float) $expected['prelim_grade'])
        ->and((float) $fresh->midterm_grade)->toBe((float) $expected['midterm_grade'])
        ->and((float) $fresh->finals_grade)->toBe((float) $expected['finals_grade'])
        ->and((float) $fresh->total_average)->toBe((float) $expected['total_average'])
        ->and($fresh->remarks)->toBe($expected['remarks'])
        ->and((bool) $fresh->is_grades_finalized)->toBe((bool) $expected['is_grades_finalized'])
        ->and((bool) $fresh->is_grades_verified)->toBe((bool) $expected['is_grades_verified'])
        ->and($fresh->verified_by)->toBe($expected['verified_by'])
        ->and($fresh->verified_at?->toISOString())->toBe($expected['verified_at']?->toISOString())
        ->and($fresh->verification_notes)->toBe($expected['verification_notes']);
}

it('blocks grade edits on finalized, verified, and finalized+verified enrollments across all grade-write routes', function (
    bool $isFinalized,
    bool $isVerified,
    string $expectedCode,
    string $actorRole,
): void {
    $verifiedAt = $isVerified ? Carbon::parse('2026-12-20 10:15:00') : null;
    $verifiedBy = $isVerified ? $this->registrar->id : null;
    $verificationNotes = $isVerified ? 'Checked against official sheet' : null;

    $enrollment = makeIntegrityEnrollment($this->class, $this->student, $this->school, [
        'is_grades_finalized' => $isFinalized,
        'is_grades_verified' => $isVerified,
        'verified_by' => $verifiedBy,
        'verified_at' => $verifiedAt,
        'verification_notes' => $verificationNotes,
    ]);

    $snapshot = [
        'prelim_grade' => 82.00,
        'midterm_grade' => 85.00,
        'finals_grade' => 88.00,
        'total_average' => 85.30,
        'remarks' => 'Original remark',
        'is_grades_finalized' => $isFinalized,
        'is_grades_verified' => $isVerified,
        'verified_by' => $verifiedBy,
        'verified_at' => $verifiedAt,
        'verification_notes' => $verificationNotes,
    ];

    $actor = match ($actorRole) {
        'instructor' => $this->facultyUser,
        'registrar' => $this->registrar,
        'admin' => $this->admin,
    };

    // 1. Single-grade endpoint
    $this->actingAs($actor, 'sanctum')
        ->patchJson("/api/class-enrollments/{$enrollment->id}/grades", [
            'prelim_grade' => 99,
            'midterm_grade' => 99,
            'finals_grade' => 99,
        ])
        ->assertForbidden()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', $expectedCode);

    // 2. General enrollment update endpoint (with grade change)
    $this->actingAs($actor, 'sanctum')
        ->patchJson("/api/class-enrollments/{$enrollment->id}", [
            'prelim_grade' => 99,
        ])
        ->assertForbidden()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', $expectedCode);

    // 3. Bulk grade endpoint
    $this->actingAs($actor, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", [
            'grades' => [[
                'enrollment_id' => $enrollment->id,
                'prelim_grade' => 99,
                'midterm_grade' => 99,
                'finals_grade' => 99,
                'is_grades_finalized' => false,
                'is_grades_verified' => false,
            ]],
        ])
        ->assertForbidden()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', $expectedCode)
        ->assertJsonPath('locked_enrollment_ids', [$enrollment->id])
        ->assertJsonPath('data.total_updated', 0);

    // 4. Mobile faculty grade endpoint (only faculty accounts can hit it)
    if ($actorRole === 'instructor') {
        $this->actingAs($actor, 'sanctum')
            ->patchJson("/api/faculty/classes/{$this->class->id}/enrollments/{$enrollment->id}/grades", [
                'prelim_grade' => 99,
            ])
            ->assertForbidden()
            ->assertJsonPath('error', true)
            ->assertJsonPath('code', $expectedCode);
    }

    assertEnrollmentSnapshotUnchanged($enrollment, $snapshot);
})->with([
    'finalized only as instructor' => [true, false, 'GRADES_FINALIZED', 'instructor'],
    'verified only as instructor' => [false, true, 'GRADES_VERIFIED', 'instructor'],
    'finalized and verified as instructor' => [true, true, 'GRADES_FINALIZED', 'instructor'],
    'finalized and verified as registrar' => [true, true, 'GRADES_FINALIZED', 'registrar'],
    'finalized and verified as admin' => [true, true, 'GRADES_FINALIZED', 'admin'],
]);

it('blocks general enrollment updates attempting to mutate derived grades or spoof workflow flags on locked records', function (array $payload, int $expectedStatus = 403, string $expectedCode = 'GRADES_FINALIZED'): void {
    $verifiedAt = Carbon::parse('2026-12-20 10:15:00');

    $enrollment = makeIntegrityEnrollment($this->class, $this->student, $this->school, [
        'is_grades_finalized' => true,
        'is_grades_verified' => true,
        'verified_by' => $this->registrar->id,
        'verified_at' => $verifiedAt,
        'verification_notes' => 'Official verification',
    ]);

    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/{$enrollment->id}", $payload)
        ->assertStatus($expectedStatus)
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', $expectedCode);

    assertEnrollmentSnapshotUnchanged($enrollment, [
        'prelim_grade' => 82.00,
        'midterm_grade' => 85.00,
        'finals_grade' => 88.00,
        'total_average' => 85.30,
        'remarks' => 'Original remark',
        'is_grades_finalized' => true,
        'is_grades_verified' => true,
        'verified_by' => $this->registrar->id,
        'verified_at' => $verifiedAt,
        'verification_notes' => 'Official verification',
    ]);
})->with([
    'clearing prelim_grade to null' => [['prelim_grade' => null]],
    'updating midterm_grade' => [['midterm_grade' => 95]],
    'updating finals_grade' => [['finals_grade' => 95]],
    'overwriting total_average' => [['total_average' => 99], 422, 'VALIDATION_ERROR'],
    'overwriting grading_components' => [['grading_components' => ['prelim' => 99]]],
    'overwriting grade_symbol' => [['grade_symbol' => '1.00']],
    'overwriting grade_outcome' => [['grade_outcome' => 'pass']],
    'overwriting grade_quality_points' => [['grade_quality_points' => 1.00]],
    'overwriting grading_policy_version_id' => [['grading_policy_version_id' => 999]],
    'spoofing is_grades_finalized false' => [['is_grades_finalized' => false, 'remarks' => 'Should not save']],
    'spoofing is_grades_verified false' => [['is_grades_verified' => false]],
    'spoofing verified_by null' => [['verified_by' => null]],
    'spoofing verified_at null' => [['verified_at' => null]],
    'spoofing verification_notes' => [['verification_notes' => 'Forged note']],
    'spoofing is_prelim_submitted false' => [['is_prelim_submitted' => false]],
]);

it('rejects mixed bulk grade updates atomically without partial writes or cross-class leakage', function (bool $isFinalized, bool $isVerified, string $expectedCode): void {
    activity()->enableLogging();
    Activity::query()->delete();

    $unlockedStudent = Student::factory()->create(['school_id' => $this->school->id]);
    $unlocked = makeIntegrityEnrollment($this->class, $unlockedStudent, $this->school, [
        'prelim_grade' => 75.00,
        'midterm_grade' => 76.00,
        'finals_grade' => 77.00,
        'total_average' => 76.10,
    ]);

    $locked = makeIntegrityEnrollment($this->class, $this->student, $this->school, [
        'is_grades_finalized' => $isFinalized,
        'is_grades_verified' => $isVerified,
        'verified_by' => $isVerified ? $this->registrar->id : null,
        'verified_at' => $isVerified ? Carbon::parse('2026-12-20 11:00:00') : null,
    ]);

    $otherClass = Classes::factory()->create(['school_id' => $this->school->id]);
    $otherLocked = makeIntegrityEnrollment($otherClass, Student::factory()->create(['school_id' => $this->school->id]), $this->school, [
        'is_grades_finalized' => true,
        'is_grades_verified' => true,
    ]);

    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", [
            'grades' => [
                ['enrollment_id' => $unlocked->id, 'prelim_grade' => 95],
                ['enrollment_id' => $locked->id, 'prelim_grade' => 99],
                ['enrollment_id' => $otherLocked->id, 'prelim_grade' => 100],
            ],
        ])
        ->assertForbidden()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', $expectedCode)
        ->assertJsonPath('locked_enrollment_ids', [$locked->id])
        ->assertJsonPath('data.total_updated', 0)
        ->assertJsonPath('data.total_errors', 1)
        ->assertJsonPath('data.errors.0.enrollment_id', $locked->id);

    expect((float) $unlocked->fresh()->prelim_grade)->toBe(75.0)
        ->and((float) $locked->fresh()->prelim_grade)->toBe(82.0)
        ->and((float) $otherLocked->fresh()->prelim_grade)->toBe(82.0)
        ->and(Activity::query()->where('log_name', 'class_enrollments')->where('event', 'updated')->count())->toBe(0);
})->with([
    'mixed with finalized enrollment' => [true, false, 'GRADES_FINALIZED'],
    'mixed with verified-only enrollment' => [false, true, 'GRADES_VERIFIED'],
]);

it('allows non-grade metadata updates on finalized and verified enrollments without altering grades or flags', function (): void {
    $verifiedAt = Carbon::parse('2026-12-20 12:00:00');
    $enrollment = makeIntegrityEnrollment($this->class, $this->student, $this->school, [
        'is_grades_finalized' => true,
        'is_grades_verified' => true,
        'verified_by' => $this->registrar->id,
        'verified_at' => $verifiedAt,
        'verification_notes' => 'Official verification',
    ]);

    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/{$enrollment->id}", [
            'remarks' => 'Administrative follow-up note',
        ])
        ->assertOk();

    assertEnrollmentSnapshotUnchanged($enrollment, [
        'prelim_grade' => 82.00,
        'midterm_grade' => 85.00,
        'finals_grade' => 88.00,
        'total_average' => 85.30,
        'remarks' => 'Administrative follow-up note',
        'is_grades_finalized' => true,
        'is_grades_verified' => true,
        'verified_by' => $this->registrar->id,
        'verified_at' => $verifiedAt,
        'verification_notes' => 'Official verification',
    ]);
});

it('rejects empty grade-write payloads on finalized and verified enrollments', function (): void {
    $enrollment = makeIntegrityEnrollment($this->class, $this->student, $this->school, [
        'is_grades_finalized' => true,
    ]);

    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/{$enrollment->id}/grades", [])
        ->assertForbidden()
        ->assertJsonPath('code', 'GRADES_FINALIZED');

    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", [
            'grades' => [['enrollment_id' => $enrollment->id]],
        ])
        ->assertForbidden()
        ->assertJsonPath('code', 'GRADES_FINALIZED');
});

it('allows approved corrections only after unlocking and unverifying through the audited registrar workflow', function (): void {
    activity()->enableLogging();
    Activity::query()->delete();

    $secondRegistrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $this->school->id,
    ]);

    $enrollment = makeIntegrityEnrollment($this->class, $this->student, $this->school, [
        'is_grades_finalized' => true,
        'is_grades_verified' => true,
        'verified_by' => $this->registrar->id,
        'verified_at' => Carbon::parse('2026-12-20 09:00:00'),
        'verification_notes' => 'Initial verification',
    ]);

    // Instructors cannot unlock or unverify grades through the admin workflow.
    $this->actingAs($this->facultyUser)
        ->postJson(route('administrators.classes.workspace.grades.verify', $this->class), [
            'enrollment_ids' => [$enrollment->id],
            'action' => 'unlock',
        ])
        ->assertForbidden();

    // Admin unlocks finalized grades (still verified, so API writes must remain blocked).
    $this->actingAs($this->admin)
        ->postJson(route('administrators.classes.workspace.grades.verify', $this->class), [
            'enrollment_ids' => [$enrollment->id],
            'action' => 'unlock',
            'notes' => 'Approved grade correction ticket #42',
        ])
        ->assertOk()
        ->assertJsonPath('updated', 1);

    expect($enrollment->fresh()->is_grades_finalized)->toBeFalse()
        ->and($enrollment->fresh()->is_grades_verified)->toBeTrue();

    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/{$enrollment->id}/grades", ['prelim_grade' => 91])
        ->assertForbidden()
        ->assertJsonPath('code', 'GRADES_VERIFIED');

    // Admin unverifies the unlocked enrollment, clearing verifier metadata.
    $this->actingAs($this->admin)
        ->postJson(route('administrators.classes.workspace.grades.verify', $this->class), [
            'enrollment_ids' => [$enrollment->id],
            'action' => 'unverify',
            'notes' => 'Reopened for correction #42',
        ])
        ->assertOk()
        ->assertJsonPath('updated', 1);

    $reopened = $enrollment->fresh();
    expect($reopened->is_grades_finalized)->toBeFalse()
        ->and($reopened->is_grades_verified)->toBeFalse()
        ->and($reopened->verified_by)->toBeNull()
        ->and($reopened->verified_at)->toBeNull()
        ->and($reopened->verification_notes)->toBe('Reopened for correction #42');

    // Audit entries were recorded for both unlock and unverify.
    $actions = Activity::query()
        ->where('log_name', 'classes')
        ->where('subject_type', Classes::class)
        ->where('subject_id', $this->class->id)
        ->orderBy('id')
        ->get()
        ->map(fn (Activity $log): ?string => $log->properties->get('action'))
        ->all();

    expect($actions)->toContain('grades_unlock', 'grades_unverify');

    // Now corrections succeed across the enrollment API and keep flags reset.
    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/{$enrollment->id}/grades", ['prelim_grade' => 90])
        ->assertOk();
    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/{$enrollment->id}", ['midterm_grade' => 92])
        ->assertOk();
    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", [
            'grades' => [['enrollment_id' => $enrollment->id, 'finals_grade' => 94]],
        ])
        ->assertOk();
    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/faculty/classes/{$this->class->id}/enrollments/{$enrollment->id}/grades", [
            'remarks' => 'Corrected per ticket #42',
        ])
        ->assertOk();

    $corrected = $enrollment->fresh();
    expect((float) $corrected->prelim_grade)->toBe(90.0)
        ->and((float) $corrected->midterm_grade)->toBe(92.0)
        ->and((float) $corrected->finals_grade)->toBe(94.0)
        ->and($corrected->remarks)->toBe('Corrected per ticket #42')
        ->and($corrected->is_grades_finalized)->toBeFalse()
        ->and($corrected->is_grades_verified)->toBeFalse()
        ->and($corrected->verified_by)->toBeNull()
        ->and($corrected->verified_at)->toBeNull();

    // Re-finalize and re-verify under the second registrar, then confirm edits lock again.
    $this->actingAs($this->facultyUser, 'sanctum')
        ->postJson("/api/class-enrollments/{$enrollment->id}/finalize")
        ->assertOk()
        ->assertJsonPath('data.is_grades_finalized', true);

    $this->actingAs($secondRegistrar, 'sanctum')
        ->postJson("/api/class-enrollments/{$enrollment->id}/verify", [
            'verification_notes' => 'Re-verified after ticket #42',
        ])
        ->assertOk()
        ->assertJsonPath('data.is_grades_verified', true)
        ->assertJsonPath('data.verified_by', $secondRegistrar->id);

    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/{$enrollment->id}/grades", ['prelim_grade' => 70])
        ->assertForbidden()
        ->assertJsonPath('code', 'GRADES_FINALIZED');

    expect((float) $enrollment->fresh()->prelim_grade)->toBe(90.0);
});

it('re-checks fresh database lock state inside the transaction even if the initial read was unlocked', function (string $routeType): void {
    $enrollment = makeIntegrityEnrollment($this->class, $this->student, $this->school);
    $simulatedRace = false;

    ClassEnrollment::retrieved(function (ClassEnrollment $model) use ($enrollment, &$simulatedRace): void {
        if ($simulatedRace || (int) $model->id !== (int) $enrollment->id) {
            return;
        }

        $simulatedRace = true;

        DB::table('class_enrollments')
            ->where('id', $enrollment->id)
            ->update([
                'prelim_grade' => 88.00,
                'is_grades_finalized' => true,
            ]);
    });

    $request = $this->actingAs($this->facultyUser, 'sanctum');

    $response = match ($routeType) {
        'single' => $request->patchJson("/api/class-enrollments/{$enrollment->id}/grades", ['prelim_grade' => 99]),
        'general' => $request->patchJson("/api/class-enrollments/{$enrollment->id}", ['prelim_grade' => 99]),
        'mobile' => $request->patchJson("/api/faculty/classes/{$this->class->id}/enrollments/{$enrollment->id}/grades", ['prelim_grade' => 99]),
    };

    $response->assertForbidden()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'GRADES_FINALIZED');

    expect($simulatedRace)->toBeTrue()
        ->and((float) $enrollment->fresh()->prelim_grade)->toBe(88.0)
        ->and($enrollment->fresh()->is_grades_finalized)->toBeTrue();
})->with(['single', 'general', 'mobile']);
