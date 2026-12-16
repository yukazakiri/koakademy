<?php

declare(strict_types=1);

use App\Enums\CredentialType;
use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\Department;
use App\Models\Faculty;
use App\Models\GeneralSetting;
use App\Models\HelpTicket;
use App\Models\Room;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentCredentialRequest;
use App\Models\StudentDocumentRecord;
use App\Models\StudentEnrollment;
use App\Models\StudentTransaction;
use App\Models\StudentTuition;
use App\Models\StudentTuitionUpdateRequest;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesSeeder::class);

    $this->schoolA = School::factory()->create([
        'name' => 'Main Campus',
        'code' => 'MAIN',
        'is_active' => true,
    ]);
    $this->schoolB = School::factory()->create([
        'name' => 'North Campus',
        'code' => 'NORTH',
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

function deskApiUser(UserRole $role, School $school, ?Department $department = null): User
{
    $user = User::factory()->create([
        'role' => $role,
        'school_id' => $school->id,
        'department_id' => $department?->id,
    ]);

    $user->addToOrganization($school, ['is_primary' => true, 'role' => $role->value]);

    $permissions = Role::query()->where('name', $role->value)->first()?->permissions ?? collect();
    $user->syncPermissions($permissions);

    return $user->fresh();
}

it('requires authentication and lists visible desks per role on GET /api/v1/admin/desks', function (): void {
    $this->getJson(route('api.v1.admin.desks.index'))->assertUnauthorized();

    $superAdmin = deskApiUser(UserRole::SuperAdmin, $this->schoolA);
    $superResponse = $this->actingAs($superAdmin, 'sanctum')
        ->getJson(route('api.v1.admin.desks.index'))
        ->assertOk()
        ->assertHeader('ETag')
        ->assertJsonPath('data.default_desk_id', 'executive')
        ->assertJsonPath('data.context.school_id', $this->schoolA->id)
        ->assertJsonPath('data.context.school_name', 'Main Campus')
        ->assertJsonPath('data.context.school_year', $this->currentSchoolYear)
        ->assertJsonPath('data.context.semester', 1)
        ->assertJsonPath('data.context.period_label', "SY {$this->currentSchoolYear}, Semester 1")
        ->assertJsonPath('data.context.range', '30d')
        ->assertJsonCount(7, 'data.desks');

    expect(collect($superResponse->json('data.desks'))->pluck('id')->all())->toBe([
        'executive',
        'registrar',
        'accounting',
        'academic',
        'hr',
        'student-affairs',
        'it-admin',
    ]);

    $cashier = deskApiUser(UserRole::Cashier, $this->schoolA);
    $cashierResponse = $this->actingAs($cashier, 'sanctum')
        ->getJson(route('api.v1.admin.desks.index'))
        ->assertOk()
        ->assertJsonPath('data.default_desk_id', 'accounting');

    $cashierDeskIds = collect($cashierResponse->json('data.desks'))->pluck('id')->all();
    expect($cashierDeskIds)->toContain('accounting')
        ->and($cashierDeskIds)->not->toContain('executive')
        ->and($cashierDeskIds)->not->toContain('hr');

    $registrar = deskApiUser(UserRole::Registrar, $this->schoolA);
    $registrarResponse = $this->actingAs($registrar, 'sanctum')
        ->getJson(route('api.v1.admin.desks.index'))
        ->assertOk()
        ->assertJsonPath('data.default_desk_id', 'registrar');

    expect(collect($registrarResponse->json('data.desks'))->pluck('id')->all())->toContain('registrar');

    $student = deskApiUser(UserRole::Student, $this->schoolA);
    $this->actingAs($student, 'sanctum')
        ->getJson(route('api.v1.admin.desks.index'))
        ->assertForbidden();
});

it('returns normalized contract payloads and enrichments for every registered desk', function (): void {
    $superAdmin = deskApiUser(UserRole::SuperAdmin, $this->schoolA);

    $department = Department::factory()->create([
        'school_id' => $this->schoolA->id,
        'name' => 'College of Computing',
        'code' => 'CCS',
        'is_active' => true,
    ]);
    $course = Course::factory()->create([
        'school_id' => $this->schoolA->id,
        'department_id' => $department->id,
        'code' => 'BSCS',
        'title' => 'BS Computer Science',
    ]);
    $faculty = Faculty::factory()->create([
        'school_id' => $this->schoolA->id,
        'department_id' => $department->id,
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
    ]);
    $room = Room::factory()->create(['school_id' => $this->schoolA->id]);
    $subject = Subject::factory()->create([
        'school_id' => $this->schoolA->id,
        'course_id' => $course->id,
        'code' => 'CS101',
    ]);
    $student = Student::factory()->create([
        'school_id' => $this->schoolA->id,
        'course_id' => $course->id,
        'student_type' => 'college',
        'gender' => '',
    ]);
    $enrollment = StudentEnrollment::factory()->create([
        'school_id' => $this->schoolA->id,
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => $this->currentSchoolYear,
        'semester' => 1,
        'academic_year' => 1,
        'intake_category' => null,
        'status' => 'enrolled',
    ]);

    StudentDocumentRecord::query()->create([
        'school_id' => $this->schoolA->id,
        'student_id' => $student->id,
        'document_key' => 'birth_certificate',
        'status' => StudentDocumentRecord::StatusPendingReview,
    ]);
    StudentCredentialRequest::query()->create([
        'school_id' => $this->schoolA->id,
        'student_id' => $student->id,
        'user_id' => $superAdmin->id,
        'reference_number' => 'CRED-2025-0001',
        'credential_type' => CredentialType::OfficialTor,
        'copies' => 1,
        'purpose' => 'Scholarship',
        'release_method' => 'campus_pickup',
        'status' => 'pending',
    ]);

    $class = Classes::factory()->create([
        'school_id' => $this->schoolA->id,
        'subject_id' => $subject->id,
        'subject_code' => 'CS101',
        'faculty_id' => $faculty->id,
        'room_id' => $room->id,
        'school_year' => $this->currentSchoolYear,
        'semester' => 1,
        'academic_year' => 1,
        'course_codes' => [(string) $course->id],
    ]);
    ClassEnrollment::factory()->create([
        'school_id' => $this->schoolA->id,
        'class_id' => $class->id,
        'student_id' => $student->id,
        'status' => true,
        'is_grades_finalized' => false,
    ]);
    SubjectEnrollment::factory()->create([
        'school_id' => $this->schoolA->id,
        'student_id' => $student->id,
        'subject_id' => $subject->id,
        'class_id' => $class->id,
        'school_year' => $this->currentSchoolYear,
        'semester' => 1,
        'grade' => null,
        'grade_symbol' => null,
    ]);

    HelpTicket::query()->create([
        'user_id' => $superAdmin->id,
        'subject' => 'Printer offline in registrar room',
        'message' => 'Cannot print COR forms.',
        'type' => 'hardware',
        'status' => 'open',
        'priority' => 'high',
    ]);

    $expectedDesks = ['executive', 'registrar', 'accounting', 'academic', 'hr', 'student-affairs', 'it-admin'];

    foreach ($expectedDesks as $deskId) {
        $response = $this->actingAs($superAdmin, 'sanctum')
            ->getJson(route('api.v1.admin.desks.show', ['desk' => $deskId, 'range' => 'term']))
            ->assertOk()
            ->assertHeader('ETag')
            ->assertJsonPath('data.id', $deskId)
            ->assertJsonPath('data.range', 'term')
            ->assertJsonPath('data.period_label', "SY {$this->currentSchoolYear}, Semester 1")
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'title',
                    'description',
                    'period_label',
                    'range',
                    'generated_at',
                    'scope',
                    'kpis',
                    'queues',
                    'trends',
                    'tables',
                ],
            ]);

        foreach ($response->json('data.kpis') as $kpi) {
            expect($kpi)->toHaveKeys(['label', 'value', 'display_value', 'description', 'tone', 'format', 'delta_percent'])
                ->and($kpi['display_value'])->toBeString();
        }

        foreach ($response->json('data.queues') as $queue) {
            expect($queue)->toHaveKeys(['id', 'title', 'description', 'count', 'severity', 'desktop_route', 'href', 'icon'])
                ->and($queue['count'])->toBeInt()
                ->and($queue['desktop_route'])->toBeIn([
                    'enrollments',
                    'finance',
                    'students',
                    'students.documents',
                    'academics',
                    'administration',
                    'overview',
                ]);
        }

        foreach ($response->json('data.trends') as $trend) {
            expect($trend)->toHaveKeys(['id', 'title', 'description', 'value_key', 'format', 'points']);
            foreach ($trend['points'] as $point) {
                expect($point)->toHaveKeys(['date', 'label', 'value', 'secondary_value'])
                    ->and(is_int($point['value']) || is_float($point['value']))->toBeTrue();
            }
        }

        foreach ($response->json('data.tables') as $table) {
            expect($table)->toHaveKeys(['id', 'title', 'description', 'columns', 'rows']);
            foreach ($table['columns'] as $column) {
                expect($column)->toHaveKeys(['key', 'label', 'align', 'format']);
            }
            foreach ($table['rows'] as $row) {
                foreach ($row as $cellValue) {
                    expect($cellValue)->toBeString();
                }
            }
        }

        if ($deskId === 'executive') {
            $response->assertJsonStructure([
                'data' => [
                    'finance_snapshot' => [
                        'total_revenue',
                        'total_collectibles',
                        'total_assessed',
                        'collection_rate',
                        'fully_paid_count',
                        'outstanding_count',
                        'today_collection',
                        'today_transactions',
                        'prior_arrears_total',
                        'prior_arrears_count',
                        'pending_tuition_requests_count',
                    ],
                    'demographics' => [
                        '*' => ['label', 'count', 'percent'],
                    ],
                    'multi_campus',
                ],
            ]);
        }

        if ($deskId === 'accounting') {
            $response->assertJsonStructure([
                'data' => [
                    'finance_snapshot' => [
                        'total_revenue',
                        'prior_arrears_total',
                        'prior_arrears_count',
                        'pending_tuition_requests_count',
                    ],
                ],
            ]);
        }

        if ($deskId === 'registrar') {
            $response->assertJsonStructure([
                'data' => [
                    'data_quality' => [
                        'total_records',
                        'score_percent',
                        'missing_sex_count',
                        'unclassified_intake_count',
                        'pending_documents_count',
                        'pending_credentials_count',
                        'issues',
                    ],
                    'demographics' => [
                        '*' => ['label', 'count', 'percent'],
                    ],
                ],
            ])
                ->assertJsonPath('data.data_quality.total_records', 1)
                ->assertJsonPath('data.data_quality.missing_sex_count', 1)
                ->assertJsonPath('data.data_quality.unclassified_intake_count', 1)
                ->assertJsonPath('data.data_quality.pending_documents_count', 1)
                ->assertJsonPath('data.data_quality.pending_credentials_count', 1);
        }

        if ($deskId === 'academic') {
            $response->assertJsonStructure([
                'data' => [
                    'grade_release' => [
                        'total_classes',
                        'published',
                        'in_progress',
                        'unstarted',
                        'waitlisted_count',
                    ],
                ],
            ])
                ->assertJsonPath('data.grade_release.total_classes', 1)
                ->assertJsonPath('data.grade_release.unstarted', 1)
                ->assertJsonPath('data.grade_release.waitlisted_count', 0);
        }

        if ($deskId === 'it-admin') {
            $response->assertJsonStructure([
                'data' => [
                    'ecosystem_health' => [
                        'online_total',
                        'online_web',
                        'online_mobile',
                        'online_desktop',
                        'online_students',
                        'online_faculty',
                        'online_admins',
                        'pending_jobs',
                        'failed_jobs',
                        'disk_used_percent',
                        'platform_usage_7d' => [
                            '*' => ['platform', 'count', 'percent'],
                        ],
                        'platform_trend_7d' => [
                            '*' => ['date', 'label', 'web', 'mobile', 'desktop'],
                        ],
                        'runtime' => [
                            'php_version',
                            'laravel_version',
                            'environment',
                            'db_driver',
                            'cache_driver',
                            'queue_driver',
                            'session_driver',
                            'broadcast_driver',
                            'memory_mb',
                            'disk_total_gb',
                            'disk_used_gb',
                            'disk_free_gb',
                        ],
                        'security_posture' => [
                            'total_users',
                            'active_tokens_count',
                            'mfa_enabled_users',
                            'mfa_adoption_percent',
                            'suspended_users',
                        ],
                        'online_users',
                        'recent_failed_jobs',
                        'activity_7d' => [
                            '*' => ['date', 'label', 'value'],
                        ],
                        'observability_tools' => [
                            '*' => ['key', 'label', 'installed', 'enabled', 'dashboard_url'],
                        ],
                        'recent_audit_events',
                        'feature_toggles' => [
                            '*' => ['key', 'label', 'enabled'],
                        ],
                        'open_tickets_count',
                        'overdue_borrowings_count',
                    ],
                ],
            ])
                ->assertJsonPath('data.ecosystem_health.open_tickets_count', 1)
                ->assertJsonCount(7, 'data.ecosystem_health.activity_7d');
        }
    }
});

it('enforces desk permissions and returns 403 for unauthorized desks and 404 for unknown desks', function (): void {
    $cashier = deskApiUser(UserRole::Cashier, $this->schoolA);

    $this->actingAs($cashier, 'sanctum')
        ->getJson(route('api.v1.admin.desks.show', ['desk' => 'executive']))
        ->assertForbidden()
        ->assertJsonPath('message', 'You do not have permission to view this dashboard desk.');

    $this->actingAs($cashier, 'sanctum')
        ->getJson(route('api.v1.admin.desks.show', ['desk' => 'does-not-exist']))
        ->assertNotFound()
        ->assertJsonPath('code', 'DESK_NOT_FOUND');

    $student = deskApiUser(UserRole::Student, $this->schoolA);
    $this->actingAs($student, 'sanctum')
        ->getJson(route('api.v1.admin.desks.show', ['desk' => 'accounting']))
        ->assertForbidden();
});

it('enforces multi-tenant isolation on the accounting desk finance snapshot and prior arrears', function (): void {
    $cashierA = deskApiUser(UserRole::Cashier, $this->schoolA);

    // School A records
    $studentA = Student::factory()->create(['school_id' => $this->schoolA->id]);
    $enrollmentA = StudentEnrollment::factory()->create([
        'school_id' => $this->schoolA->id,
        'student_id' => $studentA->id,
        'school_year' => $this->currentSchoolYear,
        'semester' => 1,
        'status' => 'enrolled',
    ]);
    $txA = Transaction::query()->create([
        'transaction_date' => now(),
        'settlements' => json_encode([5000]),
        'status' => 'settled',
        'transaction_number' => 'TX-A-001',
        'description' => 'School A tuition payment',
    ]);
    StudentTransaction::query()->create([
        'student_id' => $studentA->id,
        'student_enrollment_id' => $enrollmentA->id,
        'transaction_id' => $txA->id,
        'amount' => 5000,
        'status' => 'settled',
    ]);
    (new StudentTuition)->forceFill([
        'student_id' => $studentA->id,
        'enrollment_id' => $enrollmentA->id,
        'school_year' => $this->currentSchoolYear,
        'semester' => 1,
        'academic_year' => 2,
        'overall_tuition' => 8000,
        'total_tuition' => 8000,
        'total_balance' => 3000,
        'paid' => 5000,
        'status' => 'partially_paid',
    ])->save();
    // Prior unpaid arrears for School A (should be counted)
    (new StudentTuition)->forceFill([
        'student_id' => $studentA->id,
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
    // Cancelled prior arrears for School A (must be excluded)
    (new StudentTuition)->forceFill([
        'student_id' => $studentA->id,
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
    StudentTuitionUpdateRequest::query()->create([
        'submitted_by_user_id' => $cashierA->id,
        'student_id' => $studentA->id,
        'student_enrollment_id' => $enrollmentA->id,
        'school_year' => $this->currentSchoolYear,
        'semester' => 1,
        'concern_type' => StudentTuitionUpdateRequest::ConcernMissingPayment,
        'details' => 'Missing OR posting for School A',
        'status' => StudentTuitionUpdateRequest::StatusPending,
    ]);

    // School B records (must NEVER appear in School A's accounting desk)
    $studentB = Student::factory()->create(['school_id' => $this->schoolB->id]);
    $enrollmentB = StudentEnrollment::factory()->create([
        'school_id' => $this->schoolB->id,
        'student_id' => $studentB->id,
        'school_year' => $this->currentSchoolYear,
        'semester' => 1,
        'status' => 'enrolled',
    ]);
    $txB = Transaction::query()->create([
        'transaction_date' => now(),
        'settlements' => json_encode([9000]),
        'status' => 'settled',
        'transaction_number' => 'TX-B-001',
        'description' => 'School B tuition payment',
    ]);
    StudentTransaction::query()->create([
        'student_id' => $studentB->id,
        'student_enrollment_id' => $enrollmentB->id,
        'transaction_id' => $txB->id,
        'amount' => 9000,
        'status' => 'settled',
    ]);
    (new StudentTuition)->forceFill([
        'student_id' => $studentB->id,
        'enrollment_id' => $enrollmentB->id,
        'school_year' => $this->currentSchoolYear,
        'semester' => 1,
        'academic_year' => 2,
        'overall_tuition' => 17000,
        'total_tuition' => 17000,
        'total_balance' => 8000,
        'paid' => 9000,
        'status' => 'partially_paid',
    ])->save();
    (new StudentTuition)->forceFill([
        'student_id' => $studentB->id,
        'enrollment_id' => null,
        'school_year' => $this->priorSchoolYear,
        'semester' => 2,
        'academic_year' => 1,
        'overall_tuition' => 12000,
        'total_tuition' => 12000,
        'total_balance' => 7000,
        'paid' => 5000,
        'status' => 'partially_paid',
    ])->save();
    StudentTuitionUpdateRequest::query()->create([
        'submitted_by_user_id' => $cashierA->id,
        'student_id' => $studentB->id,
        'student_enrollment_id' => $enrollmentB->id,
        'school_year' => $this->currentSchoolYear,
        'semester' => 1,
        'concern_type' => StudentTuitionUpdateRequest::ConcernMissingPayment,
        'details' => 'Missing OR posting for School B',
        'status' => StudentTuitionUpdateRequest::StatusPending,
    ]);

    $response = $this->actingAs($cashierA, 'sanctum')
        ->getJson(route('api.v1.admin.desks.show', ['desk' => 'accounting']))
        ->assertOk();

    expect((float) $response->json('data.finance_snapshot.total_revenue'))->toBe(5000.0)
        ->and((float) $response->json('data.finance_snapshot.total_assessed'))->toBe(8000.0)
        ->and((float) $response->json('data.finance_snapshot.total_collectibles'))->toBe(3000.0)
        ->and((float) $response->json('data.finance_snapshot.prior_arrears_total'))->toBe(2500.0)
        ->and((int) $response->json('data.finance_snapshot.prior_arrears_count'))->toBe(1)
        ->and((int) $response->json('data.finance_snapshot.pending_tuition_requests_count'))->toBe(1);
});

it('authorizes GET /api/v1/admin/monitoring/overview for system admins and IT support and forbids cashiers', function (): void {
    $superAdmin = deskApiUser(UserRole::SuperAdmin, $this->schoolA);
    $itSupport = deskApiUser(UserRole::ITSupport, $this->schoolA);
    $cashier = deskApiUser(UserRole::Cashier, $this->schoolA);

    HelpTicket::query()->create([
        'user_id' => $superAdmin->id,
        'subject' => 'Open VPN issue',
        'message' => 'Cannot connect to campus VPN.',
        'type' => 'network',
        'status' => 'open',
        'priority' => 'high',
    ]);
    HelpTicket::query()->create([
        'user_id' => $superAdmin->id,
        'subject' => 'Resolved password issue',
        'message' => 'Already closed.',
        'type' => 'account',
        'status' => 'closed',
        'priority' => 'low',
    ]);

    $this->actingAs($superAdmin, 'sanctum')
        ->getJson(route('api.v1.admin.monitoring.overview'))
        ->assertOk()
        ->assertJsonStructure([
            'data' => [
                'online_total',
                'online_students',
                'online_faculty',
                'online_admins',
                'pending_jobs',
                'failed_jobs',
                'disk_used_percent',
                'platform_usage_7d',
                'activity_7d',
                'observability_tools',
                'recent_audit_events',
                'feature_toggles',
                'open_tickets_count',
                'overdue_borrowings_count',
                'open_tickets' => [
                    '*' => ['id', 'subject', 'type', 'status', 'priority', 'reporter_name', 'reporter_email', 'created_at'],
                ],
            ],
        ])
        ->assertJsonPath('data.open_tickets_count', 1)
        ->assertJsonCount(1, 'data.open_tickets')
        ->assertJsonPath('data.open_tickets.0.subject', 'Open VPN issue');

    $this->actingAs($itSupport, 'sanctum')
        ->getJson(route('api.v1.admin.monitoring.overview'))
        ->assertOk()
        ->assertJsonPath('data.open_tickets_count', 1);

    $this->actingAs($cashier, 'sanctum')
        ->getJson(route('api.v1.admin.monitoring.overview'))
        ->assertForbidden()
        ->assertJsonPath('code', 'MONITORING_FORBIDDEN');
});

it('supports range, period overrides, and department scoping on the academic desk', function (): void {
    $deptA = Department::factory()->create([
        'school_id' => $this->schoolA->id,
        'name' => 'School of Business',
        'code' => 'SBA',
        'is_active' => true,
    ]);
    $deptB = Department::factory()->create([
        'school_id' => $this->schoolA->id,
        'name' => 'School of Arts',
        'code' => 'SOA',
        'is_active' => true,
    ]);

    $deptHead = deskApiUser(UserRole::DepartmentHead, $this->schoolA, $deptA);

    $this->actingAs($deptHead, 'sanctum')
        ->getJson(route('api.v1.admin.desks.show', [
            'desk' => 'academic',
            'range' => '7d',
            'school_year' => $this->priorSchoolYear,
            'semester' => 2,
            'department' => $deptB->id,
        ]))
        ->assertOk()
        ->assertJsonPath('data.range', '7d')
        ->assertJsonPath('data.period_label', "SY {$this->priorSchoolYear}, Semester 2")
        ->assertJsonPath('data.scope.id', $deptA->id)
        ->assertJsonPath('data.scope.code', 'SBA');
});

it('honors desktop term headers and reuses the scoped response until the live cache expires', function (): void {
    $this->freezeTime();
    $admin = deskApiUser(UserRole::SuperAdmin, $this->schoolA);
    $route = route('api.v1.admin.desks.show', ['desk' => 'executive', 'range' => '7d']);
    $headers = [
        'X-KoAkademy-School' => (string) $this->schoolA->id,
        'X-KoAkademy-School-Year' => mb_substr($this->priorSchoolYear, 0, 4),
        'X-KoAkademy-Semester' => '2',
    ];

    $first = $this->actingAs($admin, 'sanctum')->getJson($route, $headers)
        ->assertOk()
        ->assertJsonPath('data.period_label', "SY {$this->priorSchoolYear}, Semester 2");
    $etag = $first->headers->get('ETag');
    expect($etag)->not->toBeNull();

    $this->travel(10)->seconds();
    $this->getJson($route, [...$headers, 'If-None-Match' => $etag])->assertStatus(304);

    $this->travel(31)->seconds();
    $afterRefresh = $this->getJson($route, [...$headers, 'If-None-Match' => $etag])->assertOk();
    expect($afterRefresh->json('data.generated_at'))->not->toBe($first->json('data.generated_at'));
});

it('provides dashboard collections using only the requested campus and term', function (): void {
    $admin = deskApiUser(UserRole::SuperAdmin, $this->schoolA);
    foreach ([[$this->schoolA, $this->currentSchoolYear, 200], [$this->schoolB, $this->currentSchoolYear, 900], [$this->schoolA, $this->priorSchoolYear, 300]] as [$school, $year, $amount]) {
        $student = Student::factory()->create(['school_id' => $school->id]);
        $enrollment = StudentEnrollment::factory()->create([
            'school_id' => $school->id,
            'student_id' => $student->id,
            'school_year' => $year,
            'semester' => 1,
        ]);
        $payment = Transaction::query()->create([
            'description' => 'Enrollment payment',
            'status' => 'Paid',
            'payment_method' => 'Cash',
            'transaction_date' => now()->subDays(40),
            'settlements' => ['tuition_fee' => $amount],
        ]);
        StudentTransaction::query()->create([
            'transaction_id' => $payment->id,
            'student_id' => $student->id,
            'student_enrollment_id' => $enrollment->id,
            'amount' => $amount,
            'status' => 'Paid',
        ]);
    }

    $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/transactions?dashboard=1&range=90d', [
        'X-KoAkademy-School' => (string) $this->schoolA->id,
        'X-KoAkademy-School-Year' => mb_substr($this->currentSchoolYear, 0, 4),
        'X-KoAkademy-Semester' => '1',
    ])
        ->assertOk()
        ->assertJsonPath('data.range', '90d')
        ->assertJsonPath('data.total_count', 1)
        ->assertJsonPath('data.total_volume', 200)
        ->assertJsonPath('data.methods.0.amount', 200)
        ->assertJsonPath('data.daily_series.0.amount', 200)
        ->assertJsonPath('data.is_partial', false);
});
