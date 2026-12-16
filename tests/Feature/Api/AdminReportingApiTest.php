<?php

declare(strict_types=1);

use App\Enums\CredentialType;
use App\Enums\CurriculumFramework;
use App\Enums\UserRole;
use App\Jobs\GenerateRegulatoryReportExportJob;
use App\Models\AssessmentExport;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\Department;
use App\Models\EnrollmentClassWaitlist;
use App\Models\Faculty;
use App\Models\GeneralSetting;
use App\Models\Room;
use App\Models\School;
use App\Models\SchoolCurriculumCapability;
use App\Models\Student;
use App\Models\StudentCredentialRequest;
use App\Models\StudentDocumentRecord;
use App\Models\StudentEnrollment;
use App\Models\StudentTransaction;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\Transaction;
use App\Models\User;
use App\Services\RegulatoryReportRegistry;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\Support\EnterpriseLicense;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesSeeder::class);

    $this->schoolA = School::factory()->create([
        'name' => 'Main Campus',
        'code' => 'MAIN',
        'country_code' => 'PH',
        'is_active' => true,
    ]);
    SchoolCurriculumCapability::factory()->for($this->schoolA)->create([
        'curriculum_framework' => CurriculumFramework::ChedPsg,
        'is_enabled' => true,
    ]);

    $this->schoolB = School::factory()->create([
        'name' => 'North Campus',
        'code' => 'NORTH',
        'country_code' => 'US',
        'is_active' => true,
    ]);

    $startYear = now()->year;
    $this->currentSchoolYear = $startYear.' - '.($startYear + 1);
    $this->priorSchoolYear = ($startYear - 1).' - '.$startYear;
    $this->olderSchoolYear = ($startYear - 2).' - '.($startYear - 1);

    GeneralSetting::query()->create([
        'site_name' => 'KoAkademy',
        'semester' => 1,
        'school_starting_date' => "{$startYear}-08-01",
        'school_ending_date' => ($startYear + 1).'-05-31',
    ]);
});

function reportingApiUser(UserRole $role, School $school, ?Department $department = null): User
{
    $user = User::factory()->create([
        'role' => $role,
        'school_id' => $school->id,
        'department_id' => $department?->id,
    ]);

    $user->addToOrganization($school, ['is_primary' => true, 'role' => $role->value]);

    $spatieRole = Role::query()->where('name', $role->value)->first();
    if ($spatieRole !== null) {
        $user->assignRole($spatieRole);
        $user->syncPermissions($spatieRole->permissions);
    }

    return $user->fresh();
}

it('enforces role-based catalog pack visibility, data quality, and active export jobs', function (): void {
    $this->getJson(route('api.v1.admin.reports.catalog'))->assertUnauthorized();

    $superAdmin = reportingApiUser(UserRole::SuperAdmin, $this->schoolA);
    $cashier = reportingApiUser(UserRole::Cashier, $this->schoolA);
    $registrar = reportingApiUser(UserRole::Registrar, $this->schoolA);
    $student = reportingApiUser(UserRole::Student, $this->schoolA);

    $completedExport = AssessmentExport::withoutSchoolScope()->create([
        'user_id' => $superAdmin->id,
        'school_id' => $this->schoolA->id,
        'status' => 'completed',
        'stage' => 'ready',
        'filters' => [
            'export_type' => 'regulatory_report',
            'report_key' => RegulatoryReportRegistry::CHED_EFORM_BC,
            'report_title' => 'CHED E-Form B/C',
        ],
        'percentage' => 100,
        'message' => 'Ready to download.',
        'output_disk' => 'local',
        'output_path' => 'regulatory-reports/test/ched.xlsx',
        'output_name' => 'CHED_Form_B-C.xlsx',
        'completed_at' => now(),
    ]);

    $pendingExport = AssessmentExport::withoutSchoolScope()->create([
        'user_id' => $superAdmin->id,
        'school_id' => $this->schoolA->id,
        'status' => 'pending',
        'stage' => 'queued',
        'filters' => [
            'export_type' => 'regulatory_report',
            'report_key' => RegulatoryReportRegistry::CHED_BACCALAUREATE,
            'report_title' => 'CHED Baccalaureate',
        ],
        'percentage' => 0,
        'message' => 'Queued.',
    ]);

    // SuperAdmin sees all 4 packs + data_quality + active_jobs with api_download_url
    $superResponse = $this->actingAs($superAdmin, 'sanctum')
        ->getJson(route('api.v1.admin.reports.catalog'))
        ->assertOk()
        ->assertHeader('ETag')
        ->assertJsonPath('data.context.school_id', $this->schoolA->id)
        ->assertJsonPath('data.context.school_name', 'Main Campus')
        ->assertJsonPath('data.context.school_year', $this->currentSchoolYear)
        ->assertJsonPath('data.context.semester', 1)
        ->assertJsonPath('data.context.period_label', "SY {$this->currentSchoolYear}, Semester 1")
        ->assertJsonPath('data.context.can_multi_campus', false);

    expect(collect($superResponse->json('data.packs'))->pluck('key')->all())
        ->toBe(['regulatory', 'financial', 'academic', 'executive']);

    $regulatoryPack = collect($superResponse->json('data.packs'))->firstWhere('key', 'regulatory');
    expect($regulatoryPack['reports'])->not->toBeEmpty();
    expect(collect($regulatoryPack['reports'])->pluck('key')->all())
        ->toContain(
            RegulatoryReportRegistry::CHED_EFORM_BC,
            RegulatoryReportRegistry::CHED_BACCALAUREATE,
            RegulatoryReportRegistry::CHED_SPECIAL_EQUITY,
            RegulatoryReportRegistry::CHED_EQUITY_ENROLLMENT,
        );
    expect(collect($regulatoryPack['reports'])->every(
        static fn (array $r): bool => $r['available'] === true && $r['format'] === 'xlsx' && $r['delivery'] === 'queued'
    ))->toBeTrue();

    expect($superResponse->json('data.data_quality'))->toBeArray()
        ->and($superResponse->json('data.data_quality'))->toHaveKeys([
            'total_records',
            'score_percent',
            'missing_sex_count',
            'unclassified_intake_count',
            'pending_documents_count',
            'pending_credentials_count',
            'issues',
        ]);

    $jobs = collect($superResponse->json('data.active_jobs'));
    expect($jobs)->toHaveCount(2);
    $completedJobPayload = $jobs->firstWhere('id', $completedExport->id);
    $pendingJobPayload = $jobs->firstWhere('id', $pendingExport->id);
    expect($completedJobPayload['api_download_url'])
        ->toBe(route('api.v1.admin.reports.exports.download', $completedExport, false))
        ->and($pendingJobPayload['api_download_url'])->toBeNull();

    // Cashier sees financial pack only and null data_quality
    $cashierResponse = $this->actingAs($cashier, 'sanctum')
        ->getJson(route('api.v1.admin.reports.catalog'))
        ->assertOk();

    expect(collect($cashierResponse->json('data.packs'))->pluck('key')->all())
        ->toBe(['financial'])
        ->and($cashierResponse->json('data.data_quality'))->toBeNull();

    // Registrar sees regulatory + academic packs only (when unlicensed for consolidated)
    $registrarResponse = $this->actingAs($registrar, 'sanctum')
        ->getJson(route('api.v1.admin.reports.catalog'))
        ->assertOk();

    expect(collect($registrarResponse->json('data.packs'))->pluck('key')->all())
        ->toBe(['regulatory', 'academic'])
        ->and($registrarResponse->json('data.data_quality'))->toBeArray();

    // Student gets 403
    $this->actingAs($student, 'sanctum')
        ->getJson(route('api.v1.admin.reports.catalog'))
        ->assertForbidden();
});

it('queues regulatory exports, validates keys/availability, enforces roles, and handles active limit conflicts', function (): void {
    Queue::fake();

    $registrar = reportingApiUser(UserRole::Registrar, $this->schoolA);
    $superAdmin = reportingApiUser(UserRole::SuperAdmin, $this->schoolA);
    $cashier = reportingApiUser(UserRole::Cashier, $this->schoolA);
    $usRegistrar = reportingApiUser(UserRole::Registrar, $this->schoolB);

    // Cashier is forbidden
    $this->actingAs($cashier, 'sanctum')
        ->postJson(route('api.v1.admin.reports.regulatory.export'), [
            'report_key' => RegulatoryReportRegistry::CHED_EFORM_BC,
        ])
        ->assertForbidden();

    // Unknown report key returns 422
    $this->actingAs($registrar, 'sanctum')
        ->postJson(route('api.v1.admin.reports.regulatory.export'), [
            'report_key' => 'non_existent_report',
        ])
        ->assertUnprocessable();

    // Unavailable for US school without CHED framework returns 422
    $this->actingAs($usRegistrar, 'sanctum')
        ->postJson(route('api.v1.admin.reports.regulatory.export'), [
            'report_key' => RegulatoryReportRegistry::CHED_EFORM_BC,
        ])
        ->assertUnprocessable();

    // Registrar queues successfully (202 + job dispatched)
    $registrarResponse = $this->actingAs($registrar, 'sanctum')
        ->postJson(route('api.v1.admin.reports.regulatory.export'), [
            'report_key' => RegulatoryReportRegistry::CHED_EFORM_BC,
            'school_year' => $this->currentSchoolYear,
            'semester' => 1,
        ])
        ->assertAccepted()
        ->assertJsonPath('message', 'Regulatory report export queued.')
        ->assertJsonPath('data.type', 'regulatory_report')
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.metadata.filters.report_key', RegulatoryReportRegistry::CHED_EFORM_BC)
        ->assertJsonPath('data.api_download_url', null);

    $exportId = (string) $registrarResponse->json('data.id');
    expect(AssessmentExport::withoutSchoolScope()->find($exportId))->not->toBeNull();

    Queue::assertPushed(
        GenerateRegulatoryReportExportJob::class,
        static fn (GenerateRegulatoryReportExportJob $job): bool => $job->exportId === $exportId,
    );

    // Second active export for same user hits limit -> 409
    $this->actingAs($registrar, 'sanctum')
        ->postJson(route('api.v1.admin.reports.regulatory.export'), [
            'report_key' => RegulatoryReportRegistry::CHED_BACCALAUREATE,
        ])
        ->assertConflict()
        ->assertJsonPath('error', true);

    // SuperAdmin can still queue independently -> 202
    $this->actingAs($superAdmin, 'sanctum')
        ->postJson(route('api.v1.admin.reports.regulatory.export'), [
            'report_key' => RegulatoryReportRegistry::CHED_BACCALAUREATE,
        ])
        ->assertAccepted()
        ->assertJsonPath('data.metadata.filters.report_key', RegulatoryReportRegistry::CHED_BACCALAUREATE);
});

it('streams completed exports for the owner and enforces authorization and readiness checks on download', function (): void {
    Storage::fake('local');

    $owner = reportingApiUser(UserRole::Registrar, $this->schoolA);
    $otherUserSameSchool = reportingApiUser(UserRole::Registrar, $this->schoolA);
    $otherSchoolUser = reportingApiUser(UserRole::Registrar, $this->schoolB);

    $filePath = 'regulatory-reports/export-123/CHED_Form_B-C.xlsx';
    Storage::disk('local')->put($filePath, 'mock-xlsx-binary-content');

    $completedExport = AssessmentExport::withoutSchoolScope()->create([
        'user_id' => $owner->id,
        'school_id' => $this->schoolA->id,
        'status' => 'completed',
        'stage' => 'ready',
        'filters' => [
            'export_type' => 'regulatory_report',
            'report_key' => RegulatoryReportRegistry::CHED_EFORM_BC,
            'report_title' => 'CHED E-Form B/C',
        ],
        'percentage' => 100,
        'output_disk' => 'local',
        'output_path' => $filePath,
        'output_name' => 'CHED_Form_B-C_2026.xlsx',
        'completed_at' => now(),
    ]);

    $incompleteExport = AssessmentExport::withoutSchoolScope()->create([
        'user_id' => $owner->id,
        'school_id' => $this->schoolA->id,
        'status' => 'processing',
        'stage' => 'generating',
        'filters' => [
            'export_type' => 'regulatory_report',
            'report_key' => RegulatoryReportRegistry::CHED_BACCALAUREATE,
        ],
        'percentage' => 45,
    ]);

    $missingFileExport = AssessmentExport::withoutSchoolScope()->create([
        'user_id' => $owner->id,
        'school_id' => $this->schoolA->id,
        'status' => 'completed',
        'stage' => 'ready',
        'filters' => [
            'export_type' => 'regulatory_report',
            'report_key' => RegulatoryReportRegistry::CHED_EFORM_BC,
        ],
        'percentage' => 100,
        'output_disk' => 'local',
        'output_path' => 'regulatory-reports/missing/does-not-exist.xlsx',
        'output_name' => 'missing.xlsx',
        'completed_at' => now(),
    ]);

    // Owner downloads completed export cleanly
    $downloadResponse = $this->actingAs($owner, 'sanctum')
        ->get(route('api.v1.admin.reports.exports.download', $completedExport))
        ->assertOk()
        ->assertDownload('CHED_Form_B-C_2026.xlsx');

    expect($downloadResponse->streamedContent())->toBe('mock-xlsx-binary-content');

    // Other user in same school gets 403
    $this->actingAs($otherUserSameSchool, 'sanctum')
        ->getJson(route('api.v1.admin.reports.exports.download', $completedExport))
        ->assertForbidden();

    // User in different school gets 403
    $this->actingAs($otherSchoolUser, 'sanctum')
        ->getJson(route('api.v1.admin.reports.exports.download', $completedExport))
        ->assertForbidden();

    // Incomplete export gets 409
    $this->actingAs($owner, 'sanctum')
        ->getJson(route('api.v1.admin.reports.exports.download', $incompleteExport))
        ->assertConflict();

    // Completed export with missing storage file gets 404
    $this->actingAs($owner, 'sanctum')
        ->getJson(route('api.v1.admin.reports.exports.download', $missingFileExport))
        ->assertNotFound();
});

it('returns tenant-isolated financial audit metrics, ar aging splits, and payment breakdowns', function (): void {
    $cashierA = reportingApiUser(UserRole::Cashier, $this->schoolA);
    $registrarA = reportingApiUser(UserRole::Registrar, $this->schoolA);

    $deptA = Department::factory()->create(['school_id' => $this->schoolA->id, 'code' => 'CCS', 'name' => 'Computing']);
    $courseA = Course::factory()->create([
        'school_id' => $this->schoolA->id,
        'department_id' => $deptA->id,
        'code' => 'BSCS',
        'title' => 'BS Computer Science',
    ]);

    // Student A1: both current-term balance (3000) AND prior-term arrears (2500) + cancelled older balance (999 excluded)
    $studentA1 = Student::factory()->create([
        'school_id' => $this->schoolA->id,
        'course_id' => $courseA->id,
        'student_id' => '2026-0001',
        'first_name' => 'Maria',
        'last_name' => 'Clara',
    ]);
    $enrollmentA1 = StudentEnrollment::factory()->create([
        'school_id' => $this->schoolA->id,
        'student_id' => $studentA1->id,
        'course_id' => $courseA->id,
        'school_year' => $this->currentSchoolYear,
        'semester' => 1,
        'status' => 'enrolled',
    ]);
    (new StudentTuition)->forceFill([
        'student_id' => $studentA1->id,
        'enrollment_id' => $enrollmentA1->id,
        'school_year' => $this->currentSchoolYear,
        'semester' => 1,
        'academic_year' => 2,
        'overall_tuition' => 8000,
        'total_tuition' => 8000,
        'total_balance' => 3000,
        'paid' => 5000,
        'status' => 'partially_paid',
    ])->save();
    (new StudentTuition)->forceFill([
        'student_id' => $studentA1->id,
        'enrollment_id' => null,
        'school_year' => $this->priorSchoolYear,
        'semester' => 2,
        'academic_year' => 1,
        'overall_tuition' => 10000,
        'total_tuition' => 10000,
        'total_balance' => 2500,
        'paid' => 7500,
        'status' => 'partially_paid',
    ])->save();
    (new StudentTuition)->forceFill([
        'student_id' => $studentA1->id,
        'enrollment_id' => null,
        'school_year' => $this->olderSchoolYear,
        'semester' => 1,
        'academic_year' => 1,
        'overall_tuition' => 4000,
        'total_tuition' => 4000,
        'total_balance' => 999,
        'paid' => 0,
        'status' => 'cancelled',
    ])->save();

    // Student A2: current-term balance only (1500)
    $studentA2 = Student::factory()->create([
        'school_id' => $this->schoolA->id,
        'course_id' => $courseA->id,
        'student_id' => '2026-0002',
        'first_name' => 'Jose',
        'last_name' => 'Rizal',
    ]);
    $enrollmentA2 = StudentEnrollment::factory()->create([
        'school_id' => $this->schoolA->id,
        'student_id' => $studentA2->id,
        'course_id' => $courseA->id,
        'school_year' => $this->currentSchoolYear,
        'semester' => 1,
        'status' => 'enrolled',
    ]);
    (new StudentTuition)->forceFill([
        'student_id' => $studentA2->id,
        'enrollment_id' => $enrollmentA2->id,
        'school_year' => $this->currentSchoolYear,
        'semester' => 1,
        'academic_year' => 1,
        'overall_tuition' => 6500,
        'total_tuition' => 6500,
        'total_balance' => 1500,
        'paid' => 5000,
        'status' => 'partially_paid',
    ])->save();

    // School A transactions (Cash + GCash)
    $txA1 = Transaction::query()->create([
        'user_id' => $cashierA->id,
        'transaction_date' => now(),
        'payment_method' => 'Cash',
        'settlements' => json_encode(['tuition_fee' => 5000]),
        'status' => 'settled',
        'description' => 'Cashier payment A1',
    ]);
    StudentTransaction::query()->create([
        'student_id' => $studentA1->id,
        'student_enrollment_id' => $enrollmentA1->id,
        'transaction_id' => $txA1->id,
        'amount' => 5000,
        'status' => 'settled',
    ]);

    $txA2 = Transaction::query()->create([
        'user_id' => $cashierA->id,
        'transaction_date' => now()->subDays(2),
        'payment_method' => 'GCash',
        'settlements' => json_encode(['tuition_fee' => 4000, 'miscellaneous_fee' => 1000]),
        'status' => 'settled',
        'description' => 'Cashier payment A2',
    ]);
    StudentTransaction::query()->create([
        'student_id' => $studentA2->id,
        'student_enrollment_id' => $enrollmentA2->id,
        'transaction_id' => $txA2->id,
        'amount' => 5000,
        'status' => 'settled',
    ]);

    // School B records (must be completely isolated from School A's audit!)
    $studentB = Student::factory()->create(['school_id' => $this->schoolB->id]);
    $enrollmentB = StudentEnrollment::factory()->create([
        'school_id' => $this->schoolB->id,
        'student_id' => $studentB->id,
        'school_year' => $this->currentSchoolYear,
        'semester' => 1,
        'status' => 'enrolled',
    ]);
    (new StudentTuition)->forceFill([
        'student_id' => $studentB->id,
        'enrollment_id' => $enrollmentB->id,
        'school_year' => $this->currentSchoolYear,
        'semester' => 1,
        'academic_year' => 1,
        'overall_tuition' => 20000,
        'total_tuition' => 20000,
        'total_balance' => 12000,
        'paid' => 8000,
        'status' => 'partially_paid',
    ])->save();
    (new StudentTuition)->forceFill([
        'student_id' => $studentB->id,
        'enrollment_id' => null,
        'school_year' => $this->priorSchoolYear,
        'semester' => 2,
        'academic_year' => 1,
        'overall_tuition' => 9000,
        'total_tuition' => 9000,
        'total_balance' => 9000,
        'paid' => 0,
        'status' => 'unpaid',
    ])->save();
    $txB = Transaction::query()->create([
        'transaction_date' => now(),
        'payment_method' => 'Bank Transfer',
        'settlements' => json_encode(['tuition_fee' => 8000]),
        'status' => 'settled',
        'description' => 'School B payment',
    ]);
    StudentTransaction::query()->create([
        'student_id' => $studentB->id,
        'student_enrollment_id' => $enrollmentB->id,
        'transaction_id' => $txB->id,
        'amount' => 8000,
        'status' => 'settled',
    ]);

    // Registrar is forbidden from financial audit
    $this->actingAs($registrarA, 'sanctum')
        ->getJson(route('api.v1.admin.reports.financial-audit'))
        ->assertForbidden();

    // Cashier gets accurate tenant-scoped financial audit
    $response = $this->actingAs($cashierA, 'sanctum')
        ->getJson(route('api.v1.admin.reports.financial-audit', ['range' => '30d']))
        ->assertOk()
        ->assertHeader('ETag')
        ->assertJsonPath('data.range', '30d')
        ->assertJsonPath('data.period_label', "SY {$this->currentSchoolYear}, Semester 1");

    expect((float) $response->json('data.summary.total_assessed'))->toBe(14500.0)
        ->and((float) $response->json('data.summary.total_collected'))->toBe(10000.0)
        ->and((float) $response->json('data.summary.current_term_collectibles'))->toBe(4500.0)
        ->and((float) $response->json('data.summary.prior_arrears_total'))->toBe(2500.0)
        ->and((int) $response->json('data.summary.prior_arrears_count'))->toBe(1)
        ->and((float) $response->json('data.summary.period_volume'))->toBe(10000.0)
        ->and((int) $response->json('data.summary.period_transactions'))->toBe(2)
        ->and((float) $response->json('data.summary.today_volume'))->toBe(5000.0)
        ->and((int) $response->json('data.summary.today_transactions'))->toBe(1);

    // AR aging rows: strictly School A only, ordered by total_balance desc
    $arRows = $response->json('data.ar_aging_rows');
    expect($arRows)->toHaveCount(2)
        ->and($arRows[0]['student_id'])->toBe($studentA1->id)
        ->and($arRows[0]['student_number'])->toBe('2026-0001')
        ->and($arRows[0]['program'])->toBe('BSCS')
        ->and((float) $arRows[0]['current_term_balance'])->toBe(3000.0)
        ->and((float) $arRows[0]['prior_arrears_balance'])->toBe(2500.0)
        ->and((float) $arRows[0]['total_balance'])->toBe(5500.0)
        ->and((int) $arRows[0]['unpaid_terms_count'])->toBe(2)
        ->and($arRows[1]['student_id'])->toBe($studentA2->id)
        ->and((float) $arRows[1]['current_term_balance'])->toBe(1500.0)
        ->and((float) $arRows[1]['prior_arrears_balance'])->toBe(0.0)
        ->and((float) $arRows[1]['total_balance'])->toBe(1500.0)
        ->and((int) $arRows[1]['unpaid_terms_count'])->toBe(1);

    // Breakdowns exclude School B's Bank Transfer
    $methods = collect($response->json('data.by_method'))->keyBy('method');
    expect($methods->keys()->all())->toContain('Cash', 'GCash')
        ->and($methods->has('Bank Transfer'))->toBeFalse()
        ->and((float) $methods['Cash']['volume'])->toBe(5000.0)
        ->and((float) $methods['GCash']['volume'])->toBe(5000.0);

    $categories = collect($response->json('data.by_category'))->keyBy('key');
    expect((float) $categories['tuition_fee']['volume'])->toBe(9000.0)
        ->and((int) $categories['tuition_fee']['count'])->toBe(2)
        ->and((float) $categories['miscellaneous_fee']['volume'])->toBe(1000.0);

    $cashiers = collect($response->json('data.by_cashier'));
    expect($cashiers)->toHaveCount(1)
        ->and($cashiers->first()['name'])->toBe($cashierA->name)
        ->and((int) $cashiers->first()['count'])->toBe(2)
        ->and((float) $cashiers->first()['volume'])->toBe(10000.0);
});

it('returns tenant-isolated academic census program matrix, faculty loads, and data quality', function (): void {
    $registrarA = reportingApiUser(UserRole::Registrar, $this->schoolA);
    $cashierA = reportingApiUser(UserRole::Cashier, $this->schoolA);

    $deptA = Department::factory()->create([
        'school_id' => $this->schoolA->id,
        'code' => 'CCS',
        'name' => 'College of Computing',
    ]);
    $courseA = Course::factory()->create([
        'school_id' => $this->schoolA->id,
        'department_id' => $deptA->id,
        'code' => 'BSCS',
        'title' => 'BS Computer Science',
    ]);
    $facultyA = Faculty::factory()->create([
        'school_id' => $this->schoolA->id,
        'department_id' => $deptA->id,
        'department' => 'CCS',
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
    ]);
    $roomA = Room::factory()->create(['school_id' => $this->schoolA->id]);
    $subjectA1 = Subject::factory()->create(['school_id' => $this->schoolA->id, 'course_id' => $courseA->id, 'code' => 'CS101']);
    $subjectA2 = Subject::factory()->create(['school_id' => $this->schoolA->id, 'course_id' => $courseA->id, 'code' => 'CS102']);

    // Student 1: 1st year female, missing intake classification
    $student1 = Student::factory()->create([
        'school_id' => $this->schoolA->id,
        'course_id' => $courseA->id,
        'gender' => 'female',
    ]);
    $enrollment1 = StudentEnrollment::factory()->create([
        'school_id' => $this->schoolA->id,
        'student_id' => $student1->id,
        'course_id' => $courseA->id,
        'school_year' => $this->currentSchoolYear,
        'semester' => 1,
        'academic_year' => 1,
        'intake_category' => null,
        'status' => 'enrolled',
    ]);

    // Student 2: 2nd year male + prior semester enrollment
    $student2 = Student::factory()->create([
        'school_id' => $this->schoolA->id,
        'course_id' => $courseA->id,
        'gender' => 'male',
    ]);
    StudentEnrollment::factory()->create([
        'school_id' => $this->schoolA->id,
        'student_id' => $student2->id,
        'course_id' => $courseA->id,
        'school_year' => $this->currentSchoolYear,
        'semester' => 1,
        'academic_year' => 2,
        'status' => 'enrolled',
    ]);
    StudentEnrollment::factory()->create([
        'school_id' => $this->schoolA->id,
        'student_id' => $student2->id,
        'course_id' => $courseA->id,
        'school_year' => $this->priorSchoolYear,
        'semester' => 2,
        'academic_year' => 1,
        'status' => 'enrolled',
    ]);

    // Data quality records for School A
    StudentDocumentRecord::query()->create([
        'school_id' => $this->schoolA->id,
        'student_id' => $student1->id,
        'document_key' => 'birth_certificate',
        'status' => StudentDocumentRecord::StatusPendingReview,
    ]);
    StudentCredentialRequest::query()->create([
        'school_id' => $this->schoolA->id,
        'student_id' => $student1->id,
        'user_id' => $registrarA->id,
        'reference_number' => 'CRED-REP-001',
        'credential_type' => CredentialType::OfficialTor,
        'copies' => 1,
        'purpose' => 'Transfer',
        'release_method' => 'campus_pickup',
        'status' => 'pending',
    ]);

    // Class 1 (assigned to Ada Lovelace, pending grades)
    $class1 = Classes::factory()->create([
        'school_id' => $this->schoolA->id,
        'subject_id' => $subjectA1->id,
        'subject_code' => 'CS101',
        'faculty_id' => $facultyA->id,
        'room_id' => $roomA->id,
        'school_year' => $this->currentSchoolYear,
        'semester' => 1,
        'academic_year' => 1,
    ]);
    ClassEnrollment::factory()->create([
        'school_id' => $this->schoolA->id,
        'class_id' => $class1->id,
        'student_id' => $student1->id,
        'status' => true,
        'is_grades_finalized' => false,
    ]);
    $subjectEnrollment1 = SubjectEnrollment::factory()->create([
        'school_id' => $this->schoolA->id,
        'student_id' => $student1->id,
        'subject_id' => $subjectA1->id,
        'class_id' => $class1->id,
        'school_year' => $this->currentSchoolYear,
        'semester' => 1,
        'grade' => null,
        'grade_symbol' => null,
    ]);

    // Class 2 (unassigned faculty)
    Classes::factory()->create([
        'school_id' => $this->schoolA->id,
        'subject_id' => $subjectA2->id,
        'subject_code' => 'CS102',
        'faculty_id' => null,
        'room_id' => $roomA->id,
        'school_year' => $this->currentSchoolYear,
        'semester' => 1,
        'academic_year' => 1,
    ]);

    // Waitlisted student in School A
    EnrollmentClassWaitlist::query()->create([
        'school_id' => $this->schoolA->id,
        'student_id' => $student1->id,
        'student_enrollment_id' => $enrollment1->id,
        'subject_enrollment_id' => $subjectEnrollment1->id,
        'subject_id' => $subjectA1->id,
        'preferred_class_id' => $class1->id,
        'school_year' => $this->currentSchoolYear,
        'semester' => 1,
        'position' => 1,
        'status' => EnrollmentClassWaitlist::StatusWaiting,
    ]);

    // School B enrollment (must NOT leak into School A's census)
    $courseB = Course::factory()->create(['school_id' => $this->schoolB->id, 'code' => 'BSIT', 'title' => 'BS IT']);
    $studentB = Student::factory()->create(['school_id' => $this->schoolB->id, 'course_id' => $courseB->id, 'gender' => 'male']);
    StudentEnrollment::factory()->create([
        'school_id' => $this->schoolB->id,
        'student_id' => $studentB->id,
        'course_id' => $courseB->id,
        'school_year' => $this->currentSchoolYear,
        'semester' => 1,
        'academic_year' => 1,
        'status' => 'enrolled',
    ]);

    // Cashier is forbidden from academic census
    $this->actingAs($cashierA, 'sanctum')
        ->getJson(route('api.v1.admin.reports.academic-census'))
        ->assertForbidden();

    // Registrar gets accurate tenant-scoped academic census
    $response = $this->actingAs($registrarA, 'sanctum')
        ->getJson(route('api.v1.admin.reports.academic-census'))
        ->assertOk()
        ->assertHeader('ETag')
        ->assertJsonPath('data.period_label', "SY {$this->currentSchoolYear}, Semester 1")
        ->assertJsonPath('data.summary.total_enrolled', 2)
        ->assertJsonPath('data.summary.previous_semester_count', 1)
        ->assertJsonPath('data.summary.total_programs', 1)
        ->assertJsonPath('data.summary.total_classes', 2)
        ->assertJsonPath('data.summary.unassigned_classes', 1)
        ->assertJsonPath('data.summary.waitlisted_count', 1)
        ->assertJsonPath('data.data_quality.total_records', 2)
        ->assertJsonPath('data.data_quality.unclassified_intake_count', 1)
        ->assertJsonPath('data.data_quality.pending_documents_count', 1)
        ->assertJsonPath('data.data_quality.pending_credentials_count', 1);

    $matrix = $response->json('data.program_matrix');
    expect($matrix)->toHaveCount(1)
        ->and($matrix[0]['program_code'])->toBe('BSCS')
        ->and($matrix[0]['year_1'])->toBe(1)
        ->and($matrix[0]['year_2'])->toBe(1)
        ->and($matrix[0]['year_3'])->toBe(0)
        ->and($matrix[0]['year_4'])->toBe(0)
        ->and($matrix[0]['male'])->toBe(1)
        ->and($matrix[0]['female'])->toBe(1)
        ->and($matrix[0]['total'])->toBe(2);

    $facultyRows = $response->json('data.faculty_load_rows');
    expect($facultyRows)->toHaveCount(1)
        ->and($facultyRows[0]['faculty_name'])->toContain('Lovelace')
        ->and($facultyRows[0]['department'])->toBe('CCS')
        ->and($facultyRows[0]['classes_count'])->toBe(1)
        ->and($facultyRows[0]['published_count'])->toBe(0)
        ->and($facultyRows[0]['pending_count'])->toBe(1)
        ->and($facultyRows[0]['status'])->toBe('Pending');
});

it('enforces capability access and returns multi-campus rollup on GET /api/v1/admin/reports/consolidated', function (): void {
    $superAdmin = reportingApiUser(UserRole::SuperAdmin, $this->schoolA);
    $student = reportingApiUser(UserRole::Student, $this->schoolA);

    // Student gets 403
    $this->actingAs($student, 'sanctum')
        ->getJson(route('api.v1.admin.reports.consolidated'))
        ->assertForbidden();

    // Unlicensed SuperAdmin gets 403
    $this->actingAs($superAdmin, 'sanctum')
        ->getJson(route('api.v1.admin.reports.consolidated'))
        ->assertForbidden()
        ->assertJsonPath('message', 'Consolidated multi-campus reporting is not enabled for your account.');

    // Activate enterprise license on both schools
    EnterpriseLicense::activate($this->schoolA);
    EnterpriseLicense::activate($this->schoolB);

    StudentEnrollment::factory()->count(2)->create([
        'school_id' => $this->schoolA->id,
        'school_year' => $this->currentSchoolYear,
        'semester' => 1,
        'status' => 'enrolled',
    ]);
    StudentEnrollment::factory()->create([
        'school_id' => $this->schoolB->id,
        'school_year' => $this->currentSchoolYear,
        'semester' => 1,
        'status' => 'enrolled',
    ]);

    // Catalog now reports can_multi_campus = true and multi_campus_consolidated available = true
    $catalogResponse = $this->actingAs($superAdmin, 'sanctum')
        ->getJson(route('api.v1.admin.reports.catalog'))
        ->assertOk()
        ->assertJsonPath('data.context.can_multi_campus', true);

    $executivePack = collect($catalogResponse->json('data.packs'))->firstWhere('key', 'executive');
    $consolidatedItem = collect($executivePack['reports'])->firstWhere('key', 'multi_campus_consolidated');
    expect($consolidatedItem['available'])->toBeTrue()
        ->and($consolidatedItem['unavailable_reason'])->toBeNull();

    // Consolidated endpoint aggregates all available licensed campuses by default
    $consolidatedResponse = $this->actingAs($superAdmin, 'sanctum')
        ->getJson(route('api.v1.admin.reports.consolidated'))
        ->assertOk()
        ->assertHeader('ETag')
        ->assertJsonPath('data.school_year', $this->currentSchoolYear)
        ->assertJsonPath('data.semester', 1)
        ->assertJsonPath('data.period_label', "SY {$this->currentSchoolYear}, Semester 1")
        ->assertJsonPath('data.totals.schools', 2)
        ->assertJsonPath('data.totals.enrollments', 3)
        ->assertJsonPath('data.totals.students', 3)
        ->assertJsonCount(2, 'data.rows')
        ->assertJsonCount(2, 'data.available_schools');

    $rowsBySchool = collect($consolidatedResponse->json('data.rows'))->keyBy('school_id');
    expect($rowsBySchool[$this->schoolA->id]['enrollments'])->toBe(2)
        ->and($rowsBySchool[$this->schoolB->id]['enrollments'])->toBe(1);

    // Supports explicit school_ids filter
    $this->actingAs($superAdmin, 'sanctum')
        ->getJson(route('api.v1.admin.reports.consolidated', [
            'school_ids' => [$this->schoolA->id],
            'school_year' => $this->currentSchoolYear,
            'semester' => 1,
        ]))
        ->assertOk()
        ->assertJsonPath('data.totals.schools', 1)
        ->assertJsonPath('data.totals.enrollments', 2)
        ->assertJsonCount(1, 'data.rows');
});

it('exposes sanctum active-jobs endpoints for desktop export polling, cancel, retry, and dismiss', function (): void {
    Queue::fake();

    $registrar = reportingApiUser(UserRole::Registrar, $this->schoolA);
    $otherRegistrar = reportingApiUser(UserRole::Registrar, $this->schoolA);

    $this->getJson(route('api.v1.active-jobs.index'))->assertUnauthorized();

    $completed = AssessmentExport::withoutSchoolScope()->create([
        'user_id' => $registrar->id,
        'school_id' => $this->schoolA->id,
        'status' => 'completed',
        'stage' => 'ready',
        'filters' => [
            'export_type' => 'regulatory_report',
            'report_key' => RegulatoryReportRegistry::CHED_BACCALAUREATE,
            'report_title' => 'CHED Baccalaureate',
        ],
        'percentage' => 100,
        'message' => 'CHED Excel workbook is ready to download.',
        'output_disk' => 'local',
        'output_path' => 'regulatory-reports/test/baccalaureate.xlsx',
        'output_name' => 'CHED_Baccalaureate.xlsx',
        'completed_at' => now(),
    ]);

    $pending = AssessmentExport::withoutSchoolScope()->create([
        'user_id' => $registrar->id,
        'school_id' => $this->schoolA->id,
        'status' => 'pending',
        'stage' => 'queued',
        'filters' => [
            'export_type' => 'regulatory_report',
            'report_key' => RegulatoryReportRegistry::CHED_EFORM_BC,
            'report_title' => 'CHED E-Form B/C',
        ],
        'percentage' => 0,
        'message' => 'Queued.',
    ]);

    $indexResponse = $this->actingAs($registrar, 'sanctum')
        ->getJson(route('api.v1.active-jobs.index'))
        ->assertOk()
        ->assertJsonPath('count', 2)
        ->assertJsonPath('has_active', true);

    $completedJob = collect($indexResponse->json('jobs'))->firstWhere('id', $completed->id);
    expect($completedJob)->not->toBeNull()
        ->and($completedJob['api_download_url'])->toBe(route('api.v1.admin.reports.exports.download', $completed, false))
        ->and($completedJob['actions']['can_download'])->toBeTrue();

    // Another user cannot view or cancel someone else's job
    $this->actingAs($otherRegistrar, 'sanctum')
        ->getJson(route('api.v1.active-jobs.show', $pending))
        ->assertNotFound();

    // Cancel pending regulatory export, then retry it, then dismiss the completed export
    $this->actingAs($registrar, 'sanctum')
        ->postJson(route('api.v1.active-jobs.cancel', $pending))
        ->assertAccepted()
        ->assertJsonPath('job.status', 'cancelled');

    $this->actingAs($registrar, 'sanctum')
        ->postJson(route('api.v1.active-jobs.retry', $pending))
        ->assertAccepted()
        ->assertJsonPath('job.status', 'processing');

    Queue::assertPushed(GenerateRegulatoryReportExportJob::class, fn (GenerateRegulatoryReportExportJob $job): bool => $job->exportId === $pending->id);

    $this->actingAs($registrar, 'sanctum')
        ->deleteJson(route('api.v1.active-jobs.dismiss', $completed))
        ->assertOk()
        ->assertJsonPath('success', true);

    expect($completed->fresh()?->dismissed_at)->not->toBeNull();
});
