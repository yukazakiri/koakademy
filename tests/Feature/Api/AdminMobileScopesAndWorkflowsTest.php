<?php

declare(strict_types=1);

use App\Enrollment\EnrollmentWorkflowCoordinator;
use App\Enums\UserRole;
use App\Models\Course;
use App\Models\GeneralSetting;
use App\Models\HelpTicket;
use App\Models\PendingEnrollment;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentClearance;
use App\Models\StudentEnrollment;
use App\Models\StudentHold;
use App\Models\StudentTuition;
use App\Models\User;
use App\Policies\StudentEnrollmentPolicy;
use App\Scout\TermDatabaseEngine;
use App\Services\EnrollmentPipelineService;
use App\Settings\SiteSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    $this->school = School::factory()->create();
    $this->admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->school->id,
    ]);
    $this->guard = User::factory()->create([
        'role' => UserRole::SecurityGuard,
        'school_id' => $this->school->id,
    ]);
    $this->studentAffairs = User::factory()->create([
        'role' => UserRole::StudentAffairsOfficer,
        'school_id' => $this->school->id,
    ]);
    $this->cashier = User::factory()->create([
        'role' => UserRole::Cashier,
        'school_id' => $this->school->id,
    ]);
    $this->itSupport = User::factory()->create([
        'role' => UserRole::ITSupport,
        'school_id' => $this->school->id,
    ]);
});

it('forbids SecurityGuard from out-of-scope admin endpoints and scrubs portal payload', function (): void {
    $student = Student::factory()->create([
        'school_id' => $this->school->id,
    ]);
    StudentTuition::query()->create([
        'student_id' => $student->id,
        'school_year' => '2026-2027',
        'semester' => 1,
        'academic_year' => 1,
        'total_tuition' => 25000,
        'overall_tuition' => 25000,
        'total_balance' => 10000,
        'paid' => 15000,
    ]);
    $ticket = HelpTicket::query()->create([
        'user_id' => $this->admin->id,
        'subject' => 'Billing issue',
        'message' => 'Please review ledger.',
        'type' => 'support',
        'status' => 'open',
        'priority' => 'high',
    ]);
    $clearance = StudentClearance::query()->create([
        'student_id' => $student->id,
        'academic_year' => 1,
        'semester' => 1,
        'is_cleared' => false,
    ]);
    $hold = StudentHold::query()->create([
        'school_id' => $this->school->id,
        'student_id' => $student->id,
        'office' => 'registrar',
        'hold_type' => 'administrative',
        'severity' => StudentHold::SeverityBlocking,
        'title' => 'Missing Form 137',
        'reason' => 'Submit original copy',
        'status' => StudentHold::StatusActive,
        'placed_by' => $this->admin->id,
        'placed_at' => now(),
    ]);

    $this->withoutMiddleware(Illuminate\Routing\Middleware\ThrottleRequests::class);
    $guard = $this->actingAs($this->guard, 'sanctum');

    $guard->getJson('/api/v1/admin/tickets')->assertForbidden();
    $guard->getJson("/api/v1/admin/tickets/{$ticket->id}")->assertForbidden();
    $guard->postJson("/api/v1/admin/tickets/{$ticket->id}/reply", ['message' => 'Blocked'])->assertForbidden();
    $guard->patchJson("/api/v1/admin/tickets/{$ticket->id}/status", ['status' => 'resolved'])->assertForbidden();

    $guard->postJson("/api/v1/admin/approvals/CLR-{$clearance->id}/decide", ['decision' => 'approved'])->assertForbidden();
    $guard->postJson("/api/v1/admin/approvals/HOLD-{$hold->id}/decide", ['decision' => 'approved'])->assertForbidden();
    $guard->getJson('/api/v1/admin/approvals?category=finance')->assertForbidden();
    $guard->getJson('/api/v1/admin/approvals?category=enrollment')->assertForbidden();
    $guard->getJson('/api/v1/admin/approvals?category=document')->assertForbidden();
    $guard->getJson('/api/v1/admin/approvals?category=clearance')->assertForbidden();

    $guard->getJson('/api/v1/admin/users')->assertForbidden();
    $guard->getJson('/api/v1/admin/students')->assertForbidden();
    $guard->getJson('/api/v1/admin/classes')->assertForbidden();
    $guard->getJson('/api/v1/admin/grade-releases')->assertForbidden();
    $guard->postJson('/api/v1/admin/ai/ask', ['prompt' => 'Show tuition'])->assertForbidden();
    $guard->postJson("/api/v1/admin/students/{$student->id}/holds", ['title' => 'Test'])->assertForbidden();

    $guard->getJson('/api/v1/admin/records/faculty')->assertForbidden();
    $guard->getJson('/api/v1/admin/records/enrollments')->assertForbidden();
    $guard->getJson('/api/v1/admin/records/documents')->assertForbidden();
    $guard->getJson('/api/v1/admin/records/holds')->assertForbidden();
    $guard->postJson("/api/v1/admin/records/holds/{$hold->id}/release")->assertForbidden();
    $guard->getJson('/api/v1/admin/records/payments')->assertForbidden();
    $guard->getJson("/api/v1/admin/records/students/{$student->id}")->assertForbidden();
    $guard->getJson('/api/v1/admin/records/departments')->assertForbidden();
    $guard->getJson('/api/v1/admin/records/courses')->assertForbidden();
    $guard->getJson('/api/v1/admin/records/classes-form-options')->assertForbidden();
    $guard->getJson('/api/v1/admin/records/schedules')->assertForbidden();
    $guard->getJson('/api/v1/admin/records/room-schedules')->assertForbidden();

    $guard->getJson('/api/v1/admin/credential-requests')->assertForbidden();
    $guard->getJson('/api/v1/admin/students/duplicates')->assertForbidden();
    $guard->getJson('/api/v1/admin/transactions')->assertForbidden();
    $guard->getJson('/api/v1/admin/search?q=billing')->assertForbidden();
    $guard->getJson('/api/v1/admin/jobs')->assertForbidden();
    $guard->getJson('/api/v1/admin/sync/delta?entities=students')->assertForbidden();

    $guard->getJson('/api/v1/admin/sync/delta?entities=gate_logs')
        ->assertOk()
        ->assertJsonStructure(['data' => ['gate_logs']]);

    $portal = $guard->getJson('/api/v1/admin/portal')->assertOk();
    expect($portal->json('data.finance_summary.total_assessed'))->toBe(0)
        ->and($portal->json('data.finance_summary.total_collected'))->toBe(0)
        ->and($portal->json('data.analytics.revenue_series'))->toBe([])
        ->and($portal->json('data.tickets'))->toBe([])
        ->and($portal->json('data.users'))->toBe([])
        ->and($portal->json('data.approvals'))->toBe([])
        ->and($portal->json('data.roster'))->toBe([])
        ->and($portal->json('data.audit_logs'))->toBe([]);
});

it('restricts financial holds and payments from StudentAffairsOfficer while allowing Cashier', function (): void {
    $student = Student::factory()->create(['school_id' => $this->school->id]);
    $accountingHold = StudentHold::query()->create([
        'school_id' => $this->school->id,
        'student_id' => $student->id,
        'office' => 'accounting',
        'hold_type' => 'financial',
        'severity' => StudentHold::SeverityBlocking,
        'title' => 'Unsettled balance',
        'reason' => 'Pending payment',
        'status' => StudentHold::StatusActive,
        'placed_by' => $this->admin->id,
        'placed_at' => now(),
    ]);

    $sa = $this->actingAs($this->studentAffairs, 'sanctum');
    $sa->getJson('/api/v1/admin/records/payments')->assertForbidden();
    $sa->getJson('/api/v1/admin/approvals?category=finance')->assertForbidden();
    $sa->postJson("/api/v1/admin/approvals/HOLD-{$accountingHold->id}/decide", ['decision' => 'approved'])->assertForbidden();
    $sa->postJson("/api/v1/admin/records/holds/{$accountingHold->id}/release")->assertForbidden();
    $sa->postJson("/api/v1/admin/students/{$student->id}/holds", [
        'office' => 'accounting',
        'title' => 'Blocked hold',
    ])->assertForbidden();

    $saApprovals = $sa->getJson('/api/v1/admin/approvals?category=all')->assertOk();
    expect(collect($saApprovals->json('data'))->pluck('id')->all())->not->toContain("HOLD-{$accountingHold->id}");

    $cashier = $this->actingAs($this->cashier, 'sanctum');
    $cashier->getJson('/api/v1/admin/approvals?category=finance')->assertOk();
    $cashier->getJson('/api/v1/admin/records/payments')->assertOk();
    $cashier->postJson("/api/v1/admin/records/holds/{$accountingHold->id}/release", ['note' => 'Settled'])
        ->assertOk()
        ->assertJsonPath('data.status', StudentHold::StatusReleased);
});

it('limits StudentAffairsOfficer seeded enrollment permissions to read-only', function (): void {
    $all = [
        'ViewAny:StudentEnrollment',
        'View:StudentEnrollment',
        'Create:StudentEnrollment',
        'Update:StudentEnrollment',
        'Delete:StudentEnrollment',
        'ViewAny:Student',
        'Update:Student',
        'ViewDashboard',
    ];
    foreach ($all as $name) {
        Permission::findOrCreate($name, 'web');
    }

    $seeder = new RolesSeeder;
    $method = new ReflectionMethod($seeder, 'getStudentAffairsPermissions');
    /** @var list<string> $granted */
    $granted = $method->invoke($seeder, $all);

    expect($granted)->toContain('ViewAny:StudentEnrollment', 'View:StudentEnrollment')
        ->not->toContain('Create:StudentEnrollment', 'Update:StudentEnrollment', 'Delete:StudentEnrollment');
});

it('converts approved ENR pending enrollments into Student and StudentEnrollment records', function (): void {
    $course = Course::query()->create([
        'code' => 'BSCS',
        'title' => 'BS Computer Science',
        'school_id' => $this->school->id,
    ]);
    GeneralSetting::query()->create([
        'site_name' => 'KoAkademy Test',
        'semester' => 1,
    ]);

    $pending = PendingEnrollment::query()->create([
        'status' => 'pending',
        'data' => [
            'first_name' => 'Elena',
            'last_name' => 'Cruz',
            'email' => 'elena.cruz@example.edu',
            'course_code' => 'BSCS',
            'academic_year' => 1,
            'school_year' => '2026-2027',
            'semester' => 1,
        ],
    ]);

    $response = $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/approvals/ENR-{$pending->id}/decide", [
            'decision' => 'approved',
            'note' => 'Verified documents',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'approved');

    $studentId = $response->json('data.student_id');
    $enrollmentId = $response->json('data.student_enrollment_id');

    expect($studentId)->not->toBeNull()
        ->and($enrollmentId)->not->toBeNull();

    $student = Student::query()->find((int) $studentId);
    $enrollment = StudentEnrollment::query()->find((int) $enrollmentId);

    expect($student)->not->toBeNull()
        ->and($student?->first_name)->toBe('Elena')
        ->and($student?->course_id)->toBe($course->id)
        ->and($enrollment)->not->toBeNull()
        ->and((int) $enrollment?->student_id)->toBe($student?->id)
        ->and($enrollment?->status)->toBe(app(EnrollmentPipelineService::class)->getPendingStatus());
});

it('nests TermDatabaseEngine relation constraints and exposes scoped tickets in global search', function (): void {
    $student = Student::factory()->create(['school_id' => $this->school->id]);
    $ticket = HelpTicket::query()->create([
        'user_id' => $this->admin->id,
        'subject' => 'UniqueQuantumTicketSubject',
        'message' => 'Cannot print assessment slip.',
        'type' => 'support',
        'status' => 'open',
        'priority' => 'high',
    ]);

    // Verify TermDatabaseEngine wraps OR columns inside nested where() inside orWhereHas()
    $engine = new TermDatabaseEngine;
    $reflection = new ReflectionMethod($engine, 'addRelationConstraints');
    $fakeModel = new class extends Model
    {
        use SoftDeletes;

        protected $table = 'students';

        public function course()
        {
            return $this->belongsTo(Course::class, 'course_id');
        }

        public function searchableRelations(): array
        {
            return ['course' => ['code', 'title']];
        }
    };
    $builder = $fakeModel->newQuery();
    $reflection->invoke($engine, $builder, $fakeModel, 'BSCS');
    $sql = $builder->toSql();
    expect($sql)->toContain('and ("code" like ? or "title" like ?)');

    $search = $this->actingAs($this->itSupport, 'sanctum')
        ->getJson('/api/v1/admin/search?q=UniqueQuantumTicketSubject')
        ->assertOk();

    expect($search->json('data.tickets.0.id'))->toBe($ticket->id)
        ->and($search->json('meta.allowed_groups'))->toContain('tickets', 'users')
        ->not->toContain('students');

    $this->actingAs($this->itSupport, 'sanctum')
        ->getJson('/api/v1/admin/search?q=test&type=students')
        ->assertForbidden();

    expect($student->exists)->toBeTrue();
});

it('distinguishes Department Verify from Cashier Verify and propagates missing invoice error', function (): void {
    $course = Course::query()->create([
        'code' => 'BSIT',
        'title' => 'BS Information Technology',
        'school_id' => $this->school->id,
    ]);
    $student = Student::factory()->create([
        'course_id' => $course->id,
        'school_id' => $this->school->id,
    ]);
    $pipeline = app(EnrollmentPipelineService::class);
    $pendingStatus = $pipeline->getPendingStatus();
    $deptVerifiedStatus = $pipeline->getDepartmentVerifiedStatus();

    $settings = app(App\Services\GeneralSettingsService::class);
    $enrollment = StudentEnrollment::query()->create([
        'student_id' => (string) $student->id,
        'course_id' => $course->id,
        'status' => $pendingStatus,
        'school_year' => $settings->getCurrentSchoolYearString(),
        'semester' => $settings->getCurrentSemester(),
        'academic_year' => 1,
        'school_id' => $this->school->id,
    ]);

    $pendingPayload = $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/enrollments?per_page=20')
        ->assertOk();
    $pendingRow = collect($pendingPayload->json('data'))->firstWhere('id', $enrollment->id);
    expect($pendingRow['allowed_transitions'][0]['label'] ?? null)->toBe('Department Verify')
        ->and($pendingRow['allowed_transitions'][0]['needs_payment'] ?? null)->toBeFalse();

    $enrollment->forceFill(['status' => $deptVerifiedStatus])->save();
    $verifiedPayload = $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/enrollments?per_page=20')
        ->assertOk();
    $verifiedRow = collect($verifiedPayload->json('data'))->firstWhere('id', $enrollment->id);
    expect($verifiedRow['allowed_transitions'][0]['label'] ?? null)->toBe('Cashier Verify')
        ->and($verifiedRow['allowed_transitions'][0]['needs_payment'] ?? null)->toBeTrue();

    $coordinator = app(EnrollmentWorkflowCoordinator::class);
    expect(fn () => $coordinator->transition($enrollment->refresh(), $this->admin, 'cashier_verification', []))
        ->toThrow(App\Enrollment\Exceptions\EnrollmentTransitionException::class, 'Invoice number is required');
});

it('serves paginated and single admin ticket endpoints with filters', function (): void {
    $openHigh = HelpTicket::query()->create([
        'user_id' => $this->admin->id,
        'subject' => 'Alpha login trouble',
        'message' => 'Cannot sign in.',
        'type' => 'support',
        'status' => 'open',
        'priority' => 'high',
    ]);
    HelpTicket::query()->create([
        'user_id' => $this->admin->id,
        'subject' => 'Beta resolved request',
        'message' => 'Done.',
        'type' => 'support',
        'status' => 'resolved',
        'priority' => 'low',
    ]);

    $list = $this->actingAs($this->itSupport, 'sanctum')
        ->getJson('/api/v1/admin/tickets?status=open&q=Alpha')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', (string) $openHigh->id)
        ->assertJsonStructure(['meta' => ['current_page', 'per_page', 'total', 'last_page', 'has_more']]);

    expect($list->json('meta.total'))->toBe(1);

    $this->actingAs($this->itSupport, 'sanctum')
        ->getJson("/api/v1/admin/tickets/{$openHigh->id}")
        ->assertOk()
        ->assertJsonPath('data.subject', 'Alpha login trouble');
});

it('allows academic and finance roles in StudentEnrollmentPolicy::viewWaitlist', function (): void {
    $policy = new StudentEnrollmentPolicy;
    foreach ([
        UserRole::Dean,
        UserRole::AssociateDean,
        UserRole::DepartmentHead,
        UserRole::ProgramChair,
        UserRole::Cashier,
        UserRole::AccountingOfficer,
        UserRole::BursarOfficer,
    ] as $role) {
        $actor = User::factory()->make(['role' => $role]);
        expect($policy->viewWaitlist($actor))->toBeTrue();
    }

    expect(Gate::forUser($this->guard)->allows('viewWaitlist', StudentEnrollment::class))->toBeFalse();
});

it('prefers customized GeneralSetting branding over stock SiteSettings defaults', function (): void {
    $siteSettings = app(SiteSettings::class);
    $siteSettings->portal_name = 'KoAkademy';
    $siteSettings->theme_color = '#0f172a';
    $siteSettings->save();

    $general = GeneralSetting::firstOrCreateGlobal([
        'site_name' => 'Pacific Coast Institute',
    ]);
    $general->update([
        'site_name' => 'Pacific Coast Institute',
        'school_portal_title' => 'Pacific Coast Portal',
        'theme_color' => '#2563eb',
    ]);

    $this->getJson('/api/v1/public/mobile-config')
        ->assertOk()
        ->assertJsonPath('institution.name', 'Pacific Coast Portal')
        ->assertJsonPath('institution.primary_color', '#2563eb');
});
