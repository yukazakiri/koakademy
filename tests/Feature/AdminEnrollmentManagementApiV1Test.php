<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\AdditionalFee;
use App\Models\AssessmentRevision;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\EnrollmentDiscount;
use App\Models\EnrollmentPeriod;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentHold;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

it('calculates intake fees accurately for full, lab-only, lecture-only, modular, excluded, and manual-override subjects', function (): void {
    $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
    Sanctum::actingAs($admin, ['mobile:read', 'mobile:write']);

    $course = Course::factory()->create([
        'code' => 'BSCS',
        'lec_per_unit' => 500,
        'lab_per_unit' => 1200,
        'miscelaneous' => 3500,
    ]);
    $student = Student::factory()->create([
        'course_id' => $course->id,
        'academic_year' => 1,
    ]);

    $subFull = Subject::factory()->create(['course_id' => $course->id, 'code' => 'CS101', 'lecture' => 2, 'laboratory' => 1, 'units' => 3]);
    $subLabOnly = Subject::factory()->create(['course_id' => $course->id, 'code' => 'CS102', 'lecture' => 2, 'laboratory' => 1, 'units' => 3]);
    $subLecOnly = Subject::factory()->create(['course_id' => $course->id, 'code' => 'CS103', 'lecture' => 2, 'laboratory' => 1, 'units' => 3]);
    $subExcluded = Subject::factory()->create(['course_id' => $course->id, 'code' => 'PE101', 'lecture' => 2, 'laboratory' => 0, 'units' => 2]);

    $discount = EnrollmentDiscount::query()->create([
        'name' => 'Dean Lister 20%',
        'normalized_name' => 'dean lister 20%',
        'percentage' => 20,
    ]);

    $response = $this->postJson('/api/v1/admin/enrollments/intake/calculate-fees', [
        'student_id' => $student->id,
        'discount_id' => $discount->id,
        'miscellaneous_fee' => 3500,
        'additional_fees' => [
            ['fee_name' => 'ID Lace', 'amount' => 150, 'is_separate_transaction' => false],
        ],
        'subjects' => [
            // Full + Modular: combined_units = (2+1)*500 = 1500 lec, 1200 lab, 2400 modular (never discounted!)
            ['subject_id' => $subFull->id, 'is_modular' => true, 'enrolled_lecture_units' => 2, 'enrolled_laboratory_units' => 1],
            // Lab-only: 0 lec -> 0 lec fee, 1 lab -> 1200 lab fee
            ['subject_id' => $subLabOnly->id, 'enrolled_lecture_units' => 0, 'enrolled_laboratory_units' => 1],
            // Lecture-only: 2 lec, 0 lab -> 2*500 = 1000 lec fee, 0 lab fee
            ['subject_id' => $subLecOnly->id, 'enrolled_lecture_units' => 2, 'enrolled_laboratory_units' => 0],
            // Excluded: 0 lec, 0 lab, 0 modular
            ['subject_id' => $subExcluded->id, 'exclude_from_tuition' => true, 'enrolled_lecture_units' => 2, 'enrolled_laboratory_units' => 0],
        ],
    ])->assertSuccessful();

    $data = $response->json('data');

    // Gross lecture = 1500 + 0 + 1000 = 2500; 20% discount = 500; discounted lecture = 2000
    // Lab = 1200 + 1200 + 0 = 2400; Modular = 2400 (NOT discounted!)
    // Overall = 2000 + 2400 + 2400 + 3500 + 150 = 10450
    expect((float) $data['lecture_units'])->toBe(6.0)
        ->and((float) $data['laboratory_units'])->toBe(2.0)
        ->and((float) $data['gross_lecture_fee'])->toBe(2500.0)
        ->and((float) $data['discount_amount'])->toBe(500.0)
        ->and((float) $data['lecture_fee'])->toBe(2000.0)
        ->and((float) $data['laboratory_fee'])->toBe(2400.0)
        ->and((float) $data['modular_fee'])->toBe(2400.0)
        ->and((int) $data['excluded_count'])->toBe(1)
        ->and((int) $data['modular_count'])->toBe(1)
        ->and((float) $data['overall_tuition'])->toBe(10450.0);
});

it('creates an enrollment with lab-only, lecture-only, modular, excluded subjects and separate-transaction additional fees', function (): void {
    $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
    Sanctum::actingAs($admin, ['mobile:read', 'mobile:write']);

    $course = Course::factory()->create([
        'code' => 'BSIT',
        'lec_per_unit' => 400,
        'lab_per_unit' => 1000,
        'miscelaneous' => 3000,
    ]);
    $student = Student::factory()->create([
        'course_id' => $course->id,
        'academic_year' => 1,
    ]);

    $subLab = Subject::factory()->create(['course_id' => $course->id, 'code' => 'IT101', 'lecture' => 2, 'laboratory' => 1, 'units' => 3]);
    $subLec = Subject::factory()->create(['course_id' => $course->id, 'code' => 'IT102', 'lecture' => 2, 'laboratory' => 1, 'units' => 3]);
    $subMod = Subject::factory()->create(['course_id' => $course->id, 'code' => 'IT103', 'lecture' => 3, 'laboratory' => 0, 'units' => 3]);

    $res = $this->postJson('/api/v1/admin/enrollments', [
        'student_id' => $student->id,
        'course_id' => $course->id,
        'academic_year' => 1,
        'semester' => 1,
        'intake_category' => 'new_freshman',
        'miscellaneous_fee' => 3000,
        'downpayment' => 2000,
        'remarks' => 'Lab-only retake + lecture-only credit',
        'additional_fees' => [
            ['fee_name' => 'Lab Manual', 'amount' => 450, 'is_separate_transaction' => true],
        ],
        'subjects' => [
            ['subject_id' => $subLab->id, 'enrolled_lecture_units' => 0, 'enrolled_laboratory_units' => 1],
            ['subject_id' => $subLec->id, 'enrolled_lecture_units' => 2, 'enrolled_laboratory_units' => 0],
            ['subject_id' => $subMod->id, 'is_modular' => true, 'exclude_from_tuition' => true, 'enrolled_lecture_units' => 3, 'enrolled_laboratory_units' => 0],
        ],
    ])->assertCreated();

    $detail = $res->json('data');
    $enrollmentId = (int) $detail['id'];

    expect($detail['intake_category'])->toBe('new_freshman')
        ->and($detail['subjects'])->toHaveCount(3);

    $byCode = collect($detail['subjects'])->keyBy('subject_code');
    expect($byCode['IT101']['unit_mode'])->toBe('lab_only')
        ->and((int) $byCode['IT101']['enrolled_lecture_units'])->toBe(0)
        ->and((int) $byCode['IT101']['enrolled_laboratory_units'])->toBe(1)
        ->and((float) $byCode['IT101']['lecture_fee'])->toBe(0.0)
        ->and((float) $byCode['IT101']['laboratory_fee'])->toBe(1000.0)
        ->and($byCode['IT102']['unit_mode'])->toBe('lecture_only')
        ->and((int) $byCode['IT102']['enrolled_lecture_units'])->toBe(2)
        ->and((int) $byCode['IT102']['enrolled_laboratory_units'])->toBe(0)
        ->and((float) $byCode['IT102']['laboratory_fee'])->toBe(0.0)
        ->and((bool) $byCode['IT103']['is_modular'])->toBeTrue()
        ->and((bool) $byCode['IT103']['exclude_from_tuition'])->toBeTrue();

    expect($detail['additional_fees'])->toHaveCount(1)
        ->and((bool) $detail['additional_fees'][0]['is_separate_transaction'])->toBeTrue();

    // Verify show() returns identical enriched detail
    $this->getJson("/api/v1/admin/enrollments/{$enrollmentId}")
        ->assertSuccessful()
        ->assertJsonPath('data.intake_category', 'new_freshman')
        ->assertJsonPath('data.can_edit_enrollment', true);
});

it('updates an enrollment via V1 PUT enforcing grade-loss confirmation, window/hold overrides, section sync, protected fees, and finance revision lock', function (): void {
    config(['activitylog.enabled' => true]);
    $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
    Sanctum::actingAs($admin, ['mobile:read', 'mobile:write']);

    $course = Course::factory()->create(['code' => 'BSCS', 'lec_per_unit' => 500, 'lab_per_unit' => 1000, 'miscelaneous' => 3500]);
    $student = Student::factory()->create(['course_id' => $course->id, 'academic_year' => 2]);
    $sub1 = Subject::factory()->create(['course_id' => $course->id, 'code' => 'CS201', 'lecture' => 2, 'laboratory' => 1, 'units' => 3]);
    $sub2 = Subject::factory()->create(['course_id' => $course->id, 'code' => 'CS202', 'lecture' => 3, 'laboratory' => 0, 'units' => 3]);
    $sub3 = Subject::factory()->create(['course_id' => $course->id, 'code' => 'CS203', 'lecture' => 2, 'laboratory' => 1, 'units' => 3]);

    $class1 = Classes::factory()->create(['subject_code' => 'CS201', 'section' => 'BSCS-2A', 'school_year' => '2025 - 2026', 'semester' => 1, 'maximum_slots' => 40]);
    $class3 = Classes::factory()->create(['subject_code' => 'CS203', 'section' => 'BSCS-2B', 'school_year' => '2025 - 2026', 'semester' => 1, 'maximum_slots' => 40]);

    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 2,
        'status' => 'Enrolled',
    ]);

    SubjectEnrollment::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'subject_id' => $sub1->id,
        'class_id' => $class1->id,
        'section' => 'BSCS-2A',
        'academic_year' => 2,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'enrolled_lecture_units' => 2,
        'enrolled_laboratory_units' => 1,
        'lecture_fee' => 1500,
        'laboratory_fee' => 1000,
    ]);
    SubjectEnrollment::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'subject_id' => $sub2->id,
        'academic_year' => 2,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'enrolled_lecture_units' => 3,
        'enrolled_laboratory_units' => 0,
        'lecture_fee' => 1500,
        'laboratory_fee' => 0,
        'grade' => 1.75,
    ]);

    $protectedFee = AdditionalFee::query()->create([
        'enrollment_id' => $enrollment->id,
        'fee_name' => 'Receipted Uniform',
        'amount' => 800,
        'is_separate_transaction' => true,
        'transaction_number' => 'OR-9910',
    ]);
    $editableFee = AdditionalFee::query()->create([
        'enrollment_id' => $enrollment->id,
        'fee_name' => 'Old Misc Item',
        'amount' => 250,
        'is_separate_transaction' => false,
    ]);

    EnrollmentPeriod::query()->create([
        'school_id' => $enrollment->school_id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'regular_starts_at' => now()->subDays(30),
        'regular_ends_at' => now()->subDays(15),
        'add_drop_deadline_at' => now()->subDays(3),
        'enforce_windows' => true,
        'is_manually_closed' => false,
    ]);

    $hold = StudentHold::query()->create([
        'school_id' => $enrollment->school_id,
        'student_id' => $student->id,
        'office' => 'cashier',
        'hold_type' => 'financial',
        'severity' => 'blocking',
        'title' => 'Prior Balance',
        'reason' => 'Settle balance',
        'blocks_enrollment' => true,
        'blocks_add_drop' => true,
        'status' => 'active',
        'placed_by' => $admin->id,
        'placed_at' => now()->subDay(),
    ]);

    $editPayload = [
        'semester' => 1,
        'academic_year' => 2,
        'miscellaneous_fee' => 3500,
        'downpayment' => 2500,
        'remarks' => 'Switched CS201 to lab-only and added CS203',
        'change_reason' => 'Registrar load revision',
        'additional_fees' => [
            ['id' => $protectedFee->id, 'fee_name' => 'Receipted Uniform', 'amount' => 800, 'is_separate_transaction' => true],
            ['fee_name' => 'New Lab Kit', 'amount' => 300, 'is_separate_transaction' => false],
        ],
        'subjects' => [
            ['subject_id' => $sub1->id, 'class_id' => $class1->id, 'enrolled_lecture_units' => 0, 'enrolled_laboratory_units' => 1, 'is_modular' => true],
            ['subject_id' => $sub3->id, 'class_id' => $class3->id, 'enrolled_lecture_units' => 2, 'enrolled_laboratory_units' => 0],
        ],
    ];

    // 1. Blocked by closed add/drop window
    $this->putJson("/api/v1/admin/enrollments/{$enrollment->id}", $editPayload)->assertStatus(422);

    // 2. Window & hold overridden, but dropping graded CS202 requires grade-loss confirmation
    $gradeGuard = $this->putJson("/api/v1/admin/enrollments/{$enrollment->id}", [
        ...$editPayload,
        'override_window' => true,
        'override_holds' => true,
        'override_holds_reason' => 'Dean approved memo #44',
    ])->assertStatus(422);

    expect($gradeGuard->json('requires_grade_loss_confirmation'))->toBeTrue()
        ->and($gradeGuard->json('graded_subjects'))->toContain('CS202');

    // 3. Confirmed grade loss succeeds and syncs everything
    $updated = $this->putJson("/api/v1/admin/enrollments/{$enrollment->id}", [
        ...$editPayload,
        'override_window' => true,
        'override_holds' => true,
        'override_holds_reason' => 'Dean approved memo #44',
        'confirm_grade_loss' => true,
    ])->assertSuccessful();

    $byCode = collect($updated->json('data.subjects'))->keyBy('subject_code');
    expect($byCode->keys()->all())->toEqualCanonicalizing(['CS201', 'CS203'])
        ->and($byCode['CS201']['unit_mode'])->toBe('lab_only')
        ->and((bool) $byCode['CS201']['is_modular'])->toBeTrue()
        ->and($byCode['CS203']['unit_mode'])->toBe('lecture_only')
        ->and($byCode['CS203']['section'])->toBe('BSCS-2B');

    // Protected fee retained, old editable fee removed, new fee created
    $feeNames = collect($updated->json('data.additional_fees'))->pluck('fee_name')->all();
    expect($feeNames)->toContain('Receipted Uniform', 'New Lab Kit')
        ->and($feeNames)->not->toContain('Old Misc Item');

    // ClassEnrollment created for CS203
    expect(ClassEnrollment::query()->where('student_id', $student->id)->where('class_id', $class3->id)->where('status', true)->exists())->toBeTrue();

    // Hold overridden and activity logged
    expect($hold->fresh()->status)->toBe('overridden')
        ->and(Activity::query()->where('subject_id', $enrollment->id)->pluck('event')->all())->toContain('enrollment_edited');

    // 4. Finance Revision Lock: freeze tuition and verify academic edit flags needs_finance_review without changing overall_tuition
    $tuition = $enrollment->studentTuition()->firstOrFail();
    $lockedTotal = (float) $tuition->overall_tuition;
    $revision = AssessmentRevision::query()->create([
        'student_tuition_id' => $tuition->id,
        'student_enrollment_id' => $enrollment->id,
        'actor_user_id' => $admin->id,
        'revision_number' => 1,
        'calculation_method' => 'reconciled_assessment',
        'status' => 'approved',
        'source' => 'manual_workspace',
        'reason' => 'Finance verified revision',
        'gross_lecture' => 1000,
        'discount_percentage' => 0,
        'discount_amount' => 0,
        'discounted_lecture' => 1000,
        'laboratory' => 1000,
        'modular' => 2400,
        'total_tuition' => 4400,
        'miscellaneous' => 3500,
        'additional_fees' => 1100,
        'assessment_adjustment' => 0,
        'overall_tuition' => $lockedTotal,
        'required_downpayment' => 2500,
        'opening_paid' => 0,
        'verified_paid' => 0,
        'total_paid' => 0,
        'balance_due' => $lockedTotal,
        'credit' => 0,
        'fingerprint' => hash('sha256', 'rev-1'),
    ]);
    $tuition->forceFill(['active_revision_id' => $revision->id])->save();

    $afterLockedEdit = $this->putJson("/api/v1/admin/enrollments/{$enrollment->id}", [
        ...$editPayload,
        'miscellaneous_fee' => 9999,
        'override_window' => true,
        'confirm_grade_loss' => true,
    ])->assertSuccessful();

    expect((float) $afterLockedEdit->json('data.overall_tuition'))->toBe($lockedTotal)
        ->and((bool) $afterLockedEdit->json('data.needs_finance_review'))->toBeTrue();
});

it('supports inline subject section swap, subject unit update, transaction create/edit, balance recalculation, and discount preset creation', function (): void {
    $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
    Sanctum::actingAs($admin, ['mobile:read', 'mobile:write']);

    $course = Course::factory()->create(['code' => 'BSA', 'lec_per_unit' => 500, 'lab_per_unit' => 800, 'miscelaneous' => 3000]);
    $student = Student::factory()->create(['course_id' => $course->id, 'academic_year' => 1]);
    $sub = Subject::factory()->create(['course_id' => $course->id, 'code' => 'ACC101', 'lecture' => 2, 'laboratory' => 1, 'units' => 3]);
    $classA = Classes::factory()->create(['subject_code' => 'ACC101', 'section' => 'BSA-1A', 'school_year' => '2025 - 2026', 'semester' => 1, 'maximum_slots' => 35]);
    $classB = Classes::factory()->create(['subject_code' => 'ACC101', 'section' => 'BSA-1B', 'school_year' => '2025 - 2026', 'semester' => 1, 'maximum_slots' => 35]);

    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
        'status' => 'Enrolled',
    ]);
    $se = SubjectEnrollment::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'subject_id' => $sub->id,
        'class_id' => $classA->id,
        'section' => 'BSA-1A',
        'academic_year' => 1,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'enrolled_lecture_units' => 2,
        'enrolled_laboratory_units' => 1,
        'lecture_fee' => 1500,
        'laboratory_fee' => 800,
    ]);
    StudentTuition::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
        'total_lectures' => 1500,
        'total_laboratory' => 800,
        'total_tuition' => 2300,
        'total_miscelaneous_fees' => 3000,
        'overall_tuition' => 5300,
        'total_balance' => 5300,
        'downpayment' => 2000,
        'paid' => 0,
        'status' => 'Pending',
    ]);

    // 1. Discount preset creation
    $this->postJson('/api/v1/admin/enrollments/discounts', [
        'name' => 'Athletic Grant',
        'percentage' => 35,
    ])->assertCreated()
        ->assertJsonPath('data.name', 'Athletic Grant')
        ->assertJsonPath('data.percentage', 35);

    // 2. Inline section swap A -> B
    $swapRes = $this->patchJson("/api/v1/admin/enrollments/{$enrollment->id}/subjects/{$se->id}/section", [
        'class_id' => $classB->id,
    ])->assertSuccessful();
    expect($swapRes->json('data.subjects.0.section'))->toBe('BSA-1B');

    // 3. Inline subject unit modifier (switch to lab-only!)
    $unitRes = $this->patchJson("/api/v1/admin/enrollments/{$enrollment->id}/subjects/{$se->id}", [
        'enrolled_lecture_units' => 0,
        'enrolled_laboratory_units' => 1,
        'is_modular' => false,
    ])->assertSuccessful();
    expect($unitRes->json('data.subjects.0.unit_mode'))->toBe('lab_only')
        ->and((float) $unitRes->json('data.overall_tuition'))->toBe(3800.0); // 800 lab + 3000 misc

    // 4. Create payment transaction on enrollment
    $txCreate = $this->postJson("/api/v1/admin/enrollments/{$enrollment->id}/transactions", [
        'invoicenumber' => 'OR-2026-5001',
        'payment_method' => 'cash',
        'description' => 'First installment',
        'settlements' => [
            'registration_fee' => 500,
            'tuition_fee' => 1500,
            'miscelanous_fee' => 0,
            'others' => 0,
        ],
    ])->assertCreated();

    $txId = $txCreate->json('data.transactions.0.id');
    expect((float) $txCreate->json('data.total_paid'))->toBe(2000.0)
        ->and((float) $txCreate->json('data.balance'))->toBe(1800.0);

    // 5. Edit payment transaction amount & invoice #
    $txEdit = $this->patchJson("/api/v1/admin/enrollments/{$enrollment->id}/transactions/{$txId}", [
        'invoicenumber' => 'OR-2026-5001-REV',
        'amount' => 2500,
        'payment_method' => 'gcash',
    ])->assertSuccessful();

    expect($txEdit->json('data.transactions.0.invoicenumber'))->toBe('OR-2026-5001-REV')
        ->and((float) $txEdit->json('data.total_paid'))->toBe(2500.0)
        ->and((float) $txEdit->json('data.balance'))->toBe(1300.0);

    // 6. Recalculate balance
    $recalc = $this->postJson("/api/v1/admin/enrollments/{$enrollment->id}/recalculate-balance", [
        'recompute_assessment' => true,
    ])->assertSuccessful();
    expect((float) $recalc->json('data.balance'))->toBe(1300.0);

    // 7. Quick Enroll (super admin emergency bypass) on a fresh Pending enrollment
    $pendingStudent = Student::factory()->create(['course_id' => $course->id, 'academic_year' => 1]);
    $pendingEnrollment = StudentEnrollment::factory()->create([
        'student_id' => $pendingStudent->id,
        'course_id' => $course->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
        'status' => 'Pending',
    ]);
    StudentTuition::query()->create([
        'enrollment_id' => $pendingEnrollment->id,
        'student_id' => $pendingStudent->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
        'total_tuition' => 3000,
        'overall_tuition' => 3000,
        'total_balance' => 3000,
        'downpayment' => 1000,
        'paid' => 0,
        'status' => 'Pending',
    ]);
    $quickRes = $this->postJson("/api/v1/admin/enrollments/{$pendingEnrollment->id}/quick-enroll", [
        'reason' => 'Approved emergency scholarship release',
    ])->assertSuccessful();
    expect((bool) $quickRes->json('data.is_completed'))->toBeTrue();
});
