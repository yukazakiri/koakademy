<?php

declare(strict_types=1);

use App\Enums\CredentialReleaseMethod;
use App\Enums\CredentialRequestStatus;
use App\Enums\CredentialType;
use App\Enums\EmploymentStatus;
use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Models\Course;
use App\Models\Event;
use App\Models\EventRsvp;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentCredentialRequest;
use App\Models\StudentTuition;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;

function seedServicesContext(string $studentStatus = 'graduated'): array
{
    $school = School::query()->firstOrCreate(
        ['code' => 'SERVICES-MAIN'],
        ['name' => 'KoAkademy Main Campus', 'is_active' => true],
    );

    GeneralSetting::query()->delete();
    GeneralSetting::firstOrCreateGlobal([
        'site_name' => 'KoAkademy',
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
        'online_enrollment_enabled' => true,
    ]);

    $course = Course::query()->firstOrCreate(
        ['code' => 'BSIT'],
        ['title' => 'Bachelor of Science in Information Technology', 'department' => 'CCS', 'school_id' => $school->id],
    );

    $registrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $school->id,
    ]);

    $studentUser = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);

    $student = Student::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'user_id' => $studentUser->id,
        'student_id' => (string) random_int(20200001, 20209999),
        'first_name' => 'Elena',
        'last_name' => 'Santos',
        'birth_date' => '2001-05-12',
        'gender' => 'Female',
        'status' => $studentStatus,
        'email' => $studentUser->email,
        'course_id' => $course->id,
        'academic_year' => 4,
        'year_graduated' => $studentStatus === 'graduated' ? 2025 : null,
        'graduation_school_year' => $studentStatus === 'graduated' ? '2024-2025' : null,
        'graduation_semester' => $studentStatus === 'graduated' ? 2 : null,
    ]);

    return compact('school', 'course', 'registrar', 'studentUser', 'student');
}

it('supports full student & admin REST API lifecycle for official registrar credential requests', function (): void {
    $ctx = seedServicesContext(StudentStatus::Graduated->value);

    StudentTuition::query()->create([
        'student_id' => $ctx['student']->id,
        'semester' => 2,
        'school_year' => '2024-2025',
        'academic_year' => 4,
        'total_tuition' => 20000,
        'overall_tuition' => 20000,
        'paid' => 18500,
        'total_balance' => 1500,
        'status' => 'partial',
    ]);

    Sanctum::actingAs($ctx['studentUser'], ['mobile:read', 'mobile:write']);

    // 1. Catalog & clearance snapshot
    $index = $this->getJson('/api/v1/student/credential-requests')->assertOk();
    expect($index->json('data.catalog.0.key'))->toBe(CredentialType::OfficialTor->value)
        ->and($index->json('data.clearance.status'))->toBe('balance_due')
        ->and($index->json('data.clearance.unpaid_balance_formatted'))->toBe('₱1,500.00');

    // 2. Submit new TOR request
    $created = $this->postJson('/api/v1/student/credential-requests', [
        'credential_type' => CredentialType::OfficialTor->value,
        'copies' => 2,
        'purpose' => 'PRC Board Examination',
        'release_method' => CredentialReleaseMethod::CampusPickup->value,
        'student_notes' => 'Dry sealed envelope please.',
    ])->assertCreated();

    $reqId = (int) $created->json('created_request.id');
    $refNumber = (string) $created->json('created_request.reference_number');

    expect($refNumber)->toStartWith('CR-')
        ->and($created->json('created_request.status'))->toBe(CredentialRequestStatus::Pending->value)
        ->and($created->json('created_request.can_cancel'))->toBeTrue()
        ->and($created->json('created_request.clearance_status'))->toBe('balance_due');

    // Registrar receives database notification on submission
    expect($ctx['registrar']->fresh()->notifications()->count())->toBeGreaterThanOrEqual(1);

    // 3. Student cannot access admin credential queue
    $this->getJson('/api/v1/admin/credential-requests')->assertForbidden();

    // 4. Registrar inspects queue and advances request to Ready for Pickup
    Sanctum::actingAs($ctx['registrar'], ['mobile:read', 'mobile:write']);

    $adminList = $this->getJson('/api/v1/admin/credential-requests?status=open')->assertOk();
    expect($adminList->json('data.summary.pending'))->toBe(1)
        ->and($adminList->json('data.requests.0.reference_number'))->toBe($refNumber);

    $updated = $this->patchJson("/api/v1/admin/credential-requests/{$reqId}", [
        'status' => CredentialRequestStatus::ReadyForPickup->value,
        'fee_amount' => 350.00,
        'or_number' => 'OR-2026-8841',
        'expected_release_at' => '2026-12-15',
        'pickup_instructions' => 'Claim at Registrar Window 2 with valid government ID.',
        'registrar_notes' => 'Signed and dry sealed.',
    ])->assertOk();

    expect($updated->json('data.request.status'))->toBe(CredentialRequestStatus::ReadyForPickup->value)
        ->and($updated->json('data.request.fee_amount_formatted'))->toBe('₱350.00')
        ->and($updated->json('data.request.or_number'))->toBe('OR-2026-8841')
        ->and($updated->json('data.request.pickup_instructions'))->toContain('Window 2');

    // Student receives database notification
    expect($ctx['studentUser']->fresh()->notifications()->count())->toBeGreaterThanOrEqual(1);

    // 5. Student cannot cancel a request already marked Ready for Pickup
    Sanctum::actingAs($ctx['studentUser'], ['mobile:read', 'mobile:write']);
    $this->deleteJson("/api/v1/student/credential-requests/{$reqId}")->assertStatus(409);

    // 6. Student can cancel a freshly submitted pending request
    $second = $this->postJson('/api/v1/student/credential-requests', [
        'credential_type' => CredentialType::GoodMoral->value,
        'copies' => 1,
        'purpose' => 'Employment',
    ])->assertCreated();

    $secondId = (int) $second->json('created_request.id');
    $cancelled = $this->deleteJson("/api/v1/student/credential-requests/{$secondId}")->assertOk();
    expect($cancelled->json('request.status'))->toBe(CredentialRequestStatus::Cancelled->value)
        ->and($cancelled->json('request.can_cancel'))->toBeFalse();
});

it('renders and processes the Student Web Services Hub for credentials, career tracer, and event RSVPs', function (): void {
    $ctx = seedServicesContext(StudentStatus::Graduated->value);

    $event = Event::query()->create([
        'title' => 'Grand Alumni Homecoming',
        'description' => 'Annual gathering for all graduates.',
        'type' => 'alumni',
        'category' => 'Alumni',
        'location' => 'Main Auditorium',
        'start_datetime' => now()->addDays(10),
        'end_datetime' => now()->addDays(10)->addHours(3),
        'is_all_day' => false,
        'max_attendees' => 200,
        'requires_rsvp' => true,
        'status' => 'active',
        'visibility' => 'alumni',
        'created_by' => $ctx['registrar']->id,
    ]);

    // 1. Page renders Inertia component with alumni & events
    $this->actingAs($ctx['studentUser'])
        ->get('/student/services')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('student/services/index')
            ->where('student.is_graduated', true)
            ->has('catalog')
            ->has('events', 1)
            ->where('events.0.title', 'Grand Alumni Homecoming')
        );

    // 2. Submit official credential request on web
    $this->actingAs($ctx['studentUser'])
        ->post('/student/services/credentials', [
            'credential_type' => CredentialType::DiplomaCopy->value,
            'copies' => 1,
            'purpose' => 'Overseas Employment',
            'release_method' => CredentialReleaseMethod::Courier->value,
        ])
        ->assertRedirect('/student/services');

    $record = StudentCredentialRequest::withoutSchoolScope()->where('student_id', $ctx['student']->id)->first();
    expect($record)->not->toBeNull()
        ->and($record->credential_type)->toBe(CredentialType::DiplomaCopy)
        ->and($record->release_method)->toBe(CredentialReleaseMethod::Courier);

    // 3. Cancel pending credential request on web
    $this->actingAs($ctx['studentUser'])
        ->delete("/student/services/credentials/{$record->id}")
        ->assertRedirect('/student/services');

    expect($record->fresh()->status)->toBe(CredentialRequestStatus::Cancelled);

    // 4. Update graduate career tracer on web
    $this->actingAs($ctx['studentUser'])
        ->patch('/student/services/career', [
            'employment_status' => EmploymentStatus::Employed->value,
            'employer_name' => 'KoAkademy Tech Corp',
            'employment_date' => '2025-08-01',
            'employed_by_institution' => true,
        ])
        ->assertRedirect('/student/services?tab=career');

    $ctx['student']->refresh();
    expect($ctx['student']->employment_status)->toBe(EmploymentStatus::Employed)
        ->and($ctx['student']->employer_name)->toBe('KoAkademy Tech Corp')
        ->and($ctx['student']->employed_by_institution)->toBeTrue();

    // 5. RSVP to event on web
    $this->actingAs($ctx['studentUser'])
        ->post("/student/services/events/{$event->id}/rsvp", ['response' => 'attending'])
        ->assertRedirect('/student/services?tab=events');

    expect(EventRsvp::query()->where('event_id', $event->id)->where('user_id', $ctx['studentUser']->id)->value('response'))
        ->toBe('attending');
});

it('supports Administrator Web Registrar Document Requests Queue and Campus Events CRUD', function (): void {
    $ctx = seedServicesContext(StudentStatus::Graduated->value);

    $req = StudentCredentialRequest::query()->create([
        'school_id' => $ctx['school']->id,
        'student_id' => $ctx['student']->id,
        'user_id' => $ctx['studentUser']->id,
        'reference_number' => 'CR-2026-00077',
        'credential_type' => CredentialType::CertificateOfGraduation,
        'copies' => 1,
        'purpose' => 'Employment',
        'release_method' => CredentialReleaseMethod::CampusPickup,
        'status' => CredentialRequestStatus::Pending,
    ]);

    // Registrar can view & update Document Requests queue
    $this->actingAs($ctx['registrar'])
        ->get('/administrators/document-requests')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('administrators/registrar/credential-requests/index')
            ->where('summary.pending', 1)
            ->has('requests.data', 1)
        );

    $this->actingAs($ctx['registrar'])
        ->patch("/administrators/document-requests/{$req->id}", [
            'status' => CredentialRequestStatus::Released->value,
            'fee_amount' => 150,
            'or_number' => 'OR-7712',
            'pickup_instructions' => 'Released to graduate.',
        ])
        ->assertRedirect();

    $req->refresh();
    expect($req->status)->toBe(CredentialRequestStatus::Released)
        ->and($req->or_number)->toBe('OR-7712')
        ->and($req->released_at)->not->toBeNull();

    // Registrar / Admin can manage Campus & Alumni Events on Web
    $this->actingAs($ctx['registrar'])
        ->post('/administrators/events', [
            'title' => 'Career & Alumni Expo 2026',
            'description' => 'Meet employers and alumni mentors.',
            'category' => 'Alumni',
            'location' => 'Gymnasium',
            'start_datetime' => now()->addDays(14)->format('Y-m-d H:i:s'),
            'end_datetime' => now()->addDays(14)->addHours(4)->format('Y-m-d H:i:s'),
            'max_attendees' => 300,
            'requires_rsvp' => true,
            'status' => 'active',
            'visibility' => 'public',
        ])
        ->assertRedirect('/administrators/events');

    $event = Event::query()->where('title', 'Career & Alumni Expo 2026')->first();
    expect($event)->not->toBeNull();

    $this->actingAs($ctx['registrar'])
        ->get('/administrators/events')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('administrators/events/index')
            ->where('summary.total', 1)
            ->where('events.data.0.title', 'Career & Alumni Expo 2026')
        );

    $this->actingAs($ctx['registrar'])
        ->put("/administrators/events/{$event->id}", [
            'title' => 'Career & Alumni Expo 2026 (Updated)',
            'category' => 'Alumni',
            'location' => 'Main Hall',
            'start_datetime' => now()->addDays(15)->format('Y-m-d H:i:s'),
            'status' => 'published',
            'visibility' => 'alumni',
        ])
        ->assertRedirect('/administrators/events');

    expect($event->fresh()->title)->toBe('Career & Alumni Expo 2026 (Updated)')
        ->and($event->fresh()->visibility)->toBe('alumni');

    $this->actingAs($ctx['registrar'])
        ->delete("/administrators/events/{$event->id}")
        ->assertRedirect('/administrators/events');

    expect(Event::query()->find($event->id))->toBeNull();
});
