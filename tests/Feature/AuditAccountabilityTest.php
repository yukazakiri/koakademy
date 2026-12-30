<?php

declare(strict_types=1);

use App\Ai\Tools\BatchUpdateClearanceTool;
use App\Enums\UserRole;
use App\Mcp\Servers\KoAkademyServer;
use App\Mcp\Tools\Admin\QueryAuditLogsTool;
use App\Mcp\Tools\GetStudentProfileTool;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\Course;
use App\Models\Faculty;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentClearance;
use App\Models\User;
use App\Services\Audit\AuditAccess;
use App\Services\Audit\AuditEventContext;
use App\Services\Audit\AuditIntegrity;
use App\Services\Audit\AuditJobContext;
use App\Services\GradeReleaseService;
use App\Services\TenantContext;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Tools\Request as AiRequest;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Support\ActivityLogStatus;
use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    config(['activitylog.enabled' => true, 'activitylog.integrity_key' => null, 'api.mcp.enabled' => true]);
    app(ActivityLogStatus::class)->enable();
});

it('keeps audit ownership and actor identity historical even after a transfer', function (): void {
    $school = School::factory()->create();
    $other = School::factory()->create();
    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    $this->actingAs($admin);
    $event = activity('audit-test')->performedOn($school)->causedBy($admin)->event('changed')->log('Historical school event');
    DB::table('users')->where('id', $admin->id)->update(['school_id' => $other->id, 'name' => 'Renamed actor']);

    $event->refresh();
    expect((int) $event->getAttribute('school_id'))->toBe($school->id)
        ->and(AuditEventContext::read($event)['actor_name'])->toBe($admin->name)
        ->and(AuditAccess::query($admin, $other->id)->whereKey($event->id)->exists())->toBeFalse()
        ->and(AuditAccess::query($admin, $school->id)->whereKey($event->id)->exists())->toBeTrue();
});

it('attributes a queued mutation to its initiating user without authenticating the worker', function (): void {
    $school = School::factory()->create();
    $actor = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    $job = app(AuditJobContext::class);

    $event = $job->run($actor->id, 'section-transfer-test', fn () => activity('audit-test')
        ->performedOn($school)->event('job_test')->log('Queued mutation'));
    expect($event->causer_id)->toBe($actor->id)
        ->and(AuditEventContext::read($event)['job_id'])->toBe('section-transfer-test')
        ->and(AuditEventContext::read($event)['source'])->toBe('job')
        ->and(auth()->id())->toBeNull();

    expect(fn () => $job->run($actor->id, 'failed-transfer', fn () => throw new RuntimeException('test failure')))
        ->toThrow(RuntimeException::class);
    expect($job->jobId())->toBeNull()
        ->and($job->actorId())->toBeNull();
});

it('verifies sealed events and detects altered evidence without signing old rows', function (): void {
    $school = School::factory()->create();
    $legacy = activity('audit-test')->performedOn($school)->event('legacy')->log('Unsigned event');
    config(['activitylog.integrity_key' => str_repeat('a', 64)]);
    $event = activity('audit-test')->performedOn($school)->event('sealed')
        ->withProperties(['nested' => ['z' => 2, 'a' => 1]])
        ->withChanges(['old' => ['name' => 'Before'], 'attributes' => ['name' => 'After']])
        ->log('Signed event');

    expect(AuditIntegrity::status($legacy->refresh()))->toBe('unsigned')
        ->and(AuditIntegrity::status($event->refresh()))->toBe('verified');
    $this->artisan('audit:verify-integrity', ['--from-id' => $event->id, '--to-id' => $event->id, '--require-signed' => true])->assertSuccessful();
    $this->artisan('audit:verify-integrity', ['--from-id' => $event->id + 1, '--require-signed' => true])->assertFailed();

    // Retention holds are separately authorized, mutable operational metadata.
    DB::table('activity_log')->where('id', $event->id)->update(['retention_hold' => true]);
    expect(AuditIntegrity::status($event->refresh()))->toBe('verified');

    DB::table('activity_log')->where('id', $event->id)->update(['description' => 'Altered event']);
    expect(AuditIntegrity::status($event->refresh()))->toBe('invalid');
    $this->artisan('audit:verify-integrity', ['--from-id' => $event->id])->assertFailed();
});

it('records UUID faculty identity without storing it in the numeric morph id', function (): void {
    $school = School::factory()->create();
    $faculty = Faculty::factory()->create(['school_id' => $school->id]);
    $event = Activity::query()->where('log_name', 'faculty')
        ->where('audit_subject_key', $faculty->id)->where('event', 'created')->sole();

    expect($event->subject_id)->toBeNull()
        ->and($event->getAttribute('audit_subject_key'))->toBe($faculty->id)
        ->and((int) $event->getAttribute('school_id'))->toBe($school->id);
});

it('preserves class history and redacts LMS content values', function (): void {
    $school = School::factory()->create();
    $class = Classes::query()->create([
        'school_id' => $school->id,
        'subject_code' => 'CS-101',
        'section' => 'A',
        'school_year' => '2026-2027',
        'semester' => 1,
        'classification' => 'college',
        'maximum_slots' => 30,
    ]);
    $post = ClassPost::query()->create([
        'class_id' => $class->id, 'title' => 'Assignment', 'type' => 'assignment', 'content' => 'Private draft',
    ]);
    $post->update(['content' => 'Private revised draft', 'title' => 'Revised assignment']);
    $event = Activity::query()->where('subject_type', ClassPost::class)
        ->where('subject_id', $post->id)->where('event', 'updated')->sole();
    $post->delete();

    expect((int) $event->getAttribute('audit_class_id'))->toBe($class->id)
        ->and((int) $event->getAttribute('school_id'))->toBe($school->id)
        ->and(data_get($event->attribute_changes, 'old.content'))->toBe('[REDACTED]')
        ->and(data_get($event->attribute_changes, 'attributes.content'))->toBe('[REDACTED]')
        ->and(data_get($event->attribute_changes, 'attributes.title'))->toBe('Revised assignment')
        ->and(Activity::query()->where('audit_class_id', $class->id)->where('id', $event->id)->exists())->toBeTrue();
});

it('rejects global investigation access from staff without an audit grant on web and API', function (): void {
    $school = School::factory()->create();
    $cashier = User::factory()->create(['role' => UserRole::Cashier, 'school_id' => $school->id]);
    $this->actingAs($cashier)
        ->get(portalUrlForAdministrators('/administrators/audit-logs'))->assertForbidden();
    Sanctum::actingAs($cashier, ['*']);
    $this->getJson('/api/v1/admin/audit-logs')->assertForbidden();
    $this->getJson('/api/v1/admin/audit-logs/export')->assertForbidden();
});

it('audits API authorization denials with verified actor and no credential values', function (): void {
    $school = School::factory()->create();
    $cashier = User::factory()->create(['role' => UserRole::Cashier, 'school_id' => $school->id]);
    Sanctum::actingAs($cashier, ['mobile:read']);

    $this->getJson('/api/v1/admin/audit-logs?secret=should-not-be-logged')->assertForbidden();

    $event = Activity::query()->where('log_name', 'security-request')->where('event', 'request_denied')->sole();
    expect($event->causer_id)->toBe($cashier->id)
        ->and($event->getAttribute('audit_request_id'))->not->toBeNull()
        ->and(AuditEventContext::read($event)['source'])->toBe('api')
        ->and($event->properties->get('http_status'))->toBe(403)
        ->and($event->toJson())->not->toContain('should-not-be-logged');
});

it('audits pre-authentication MCP failures without storing arguments or guessed tenant', function (): void {
    $this->postJson('/mcp/koakademy', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'get-my-context-tool', 'arguments' => ['password' => 'never-copy-this-value']],
    ])->assertUnauthorized();

    $event = Activity::query()->where('log_name', 'security-request')->where('event', 'request_denied')->sole();
    expect($event->causer_id)->toBeNull()
        ->and($event->getAttribute('school_id'))->toBeNull()
        ->and($event->getAttribute('audit_request_id'))->not->toBeNull()
        ->and(AuditEventContext::read($event)['source'])->toBe('mcp')
        ->and($event->properties->get('http_status'))->toBe(401)
        ->and($event->toJson())->not->toContain('never-copy-this-value');
});

it('returns only historical selected school evidence through API and MCP', function (): void {
    $school = School::factory()->create();
    $other = School::factory()->create();
    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    activity('audit-test')->performedOn($school)->causedBy($admin)->log('Visible test evidence');
    activity('audit-test')->performedOn($other)->causedBy($admin)->log('Other school evidence');

    Sanctum::actingAs($admin, ['*']);
    $response = $this->getJson('/api/v1/admin/audit-logs?log_name=audit-test&range=all')->assertOk();
    expect(collect($response->json('data'))->pluck('description')->all())->toBe(['Visible test evidence']);
    $queryEvent = Activity::query()->where('log_name', 'audit-access')->where('event', 'audit_logs_queried')->sole();
    expect($queryEvent->causer_id)->toBe($admin->id)
        ->and((int) $queryEvent->getAttribute('school_id'))->toBe($school->id)
        ->and($queryEvent->properties->get('returned_count'))->toBe(1);

    $admin->withAccessToken($admin->createToken('Audit test', ['mcp:read'])->accessToken);
    KoAkademyServer::actingAs($admin)
        ->tool(QueryAuditLogsTool::class, ['source' => 'activity', 'log_name' => 'audit-test'])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('activity_logs_count', 1)
            ->where('activity_logs.0.description', 'Visible test evidence')
            ->etc());

    $mcpEvent = Activity::query()->where('log_name', 'audit-access')->where('event', 'audit_logs_queried')->latest('id')->firstOrFail();
    expect($mcpEvent->id)->not->toBe($queryEvent->id)
        ->and(AuditEventContext::read($mcpEvent)['source'])->toBe('mcp')
        ->and($mcpEvent->properties->get('query_source'))->toBe('activity');
});

it('captures authorized API student access without recording the search or profile content', function (): void {
    $school = School::factory()->create();
    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    $student = Student::factory()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'course_id' => Course::factory()->create(['school_id' => $school->id])->id,
        'email' => 'private-profile@example.test',
    ]);

    $this->getJson("/api/v1/admin/records/students/{$student->id}")->assertUnauthorized();
    expect(Activity::query()->where('log_name', 'sensitive-access')->exists())->toBeFalse();

    Sanctum::actingAs($admin, ['*']);
    $this->getJson("/api/v1/admin/records/students/{$student->id}?search=private-search-marker")->assertOk();

    $event = Activity::query()->where('log_name', 'sensitive-access')->where('event', 'student_profile_viewed')
        ->where('subject_id', $student->id)->sole();
    expect($event->causer_id)->toBe($admin->id)
        ->and((int) $event->getAttribute('school_id'))->toBe($school->id)
        ->and($event->getAttribute('audit_request_id'))->not->toBeNull()
        ->and(AuditEventContext::read($event)['source'])->toBe('api')
        ->and($event->properties->get('http_status'))->toBe(200)
        ->and($event->toJson())->not->toContain('private-search-marker', 'private-profile@example.test');
});

it('captures MCP student reads against the resolved subject with the authenticated actor', function (): void {
    $school = School::factory()->create();
    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    Permission::findOrCreate('View:Student', 'web');
    $admin->givePermissionTo('View:Student');
    $admin->createToken('Audit test', ['mcp:read']);
    app(TenantContext::class)->setCurrentSchool($school);
    $student = Student::factory()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'course_id' => Course::factory()->create(['school_id' => $school->id])->id,
        'email' => 'private-mcp-profile@example.test',
    ]);

    KoAkademyServer::actingAs($admin)->tool(GetStudentProfileTool::class, ['student_id' => $student->id])->assertOk();

    $event = Activity::query()->where('log_name', 'sensitive-access')->where('event', 'student_profile_viewed')
        ->where('subject_id', $student->id)->sole();
    expect($event->causer_id)->toBe($admin->id)
        ->and((int) $event->getAttribute('school_id'))->toBe($school->id)
        ->and($event->getAttribute('audit_request_id'))->not->toBeNull()
        ->and(AuditEventContext::read($event)['source'])->toBe('mcp')
        ->and($event->properties->get('tool_name'))->toBe('get-student-profile-tool')
        ->and($event->toJson())->not->toContain('private-mcp-profile@example.test');
});

it('does not certify database privileges on unsupported connections', function (): void {
    $this->artisan('audit:check-db-privileges')
        ->expectsOutputToContain('PostgreSQL privilege verification unavailable')
        ->assertFailed();
});

it('records an audit CSV request with a frozen evidence boundary and never copies raw searches', function (): void {
    $school = School::factory()->create();
    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    $event = activity('audit-test')->performedOn($school)->causedBy($admin)->log('Evidence marker');
    Sanctum::actingAs($admin, ['*']);

    $this->getJson('/api/v1/admin/audit-logs?range=all&search=private-filter-marker')->assertOk();
    $query = Activity::query()->where('log_name', 'audit-access')->where('event', 'audit_logs_queried')->sole();
    expect($query->properties->get('filter_names'))->toContain('search')
        ->and($query->toJson())->not->toContain('private-filter-marker');

    $response = $this->get('/api/v1/admin/audit-logs/export?log_name=audit-test&range=all')->assertOk();
    $export = Activity::query()->where('log_name', 'audit-access')->where('event', 'audit_export_requested')->sole();
    expect($export->causer_id)->toBe($admin->id)
        ->and((int) $export->getAttribute('school_id'))->toBe($school->id)
        ->and($export->properties->get('evidence_upper_id'))->toBe($event->id)
        ->and($response->streamedContent())->toContain('Evidence marker')
        ->not->toContain('Audit CSV export requested', 'Audit CSV generated');

    $generated = Activity::query()->where('log_name', 'audit-access')->where('event', 'audit_export_generated')->sole();
    expect($generated->properties->get('returned_count'))->toBe(1)
        ->and($generated->properties->get('evidence_upper_id'))->toBe($event->id);
});

it('audits each AI clearance change and rejects mixed-school clearance batches atomically', function (): void {
    $school = School::factory()->create();
    $other = School::factory()->create();
    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    Permission::findOrCreate('manage_clearance', 'web');
    $admin->givePermissionTo('manage_clearance');

    $student = Student::factory()->create(['school_id' => $school->id, 'institution_id' => $school->id]);
    $otherStudent = Student::factory()->create(['school_id' => $other->id, 'institution_id' => $other->id]);
    $first = StudentClearance::query()->create([
        'student_id' => $student->id, 'academic_year' => '2026 - 2027', 'semester' => 1,
        'is_cleared' => false, 'remarks' => 'original-private-remarks',
    ]);
    $second = StudentClearance::query()->create([
        'student_id' => $otherStudent->id, 'academic_year' => '2026 - 2027', 'semester' => 1, 'is_cleared' => false,
    ]);

    $this->actingAs($admin);
    app(TenantContext::class)->setCurrentSchool($school);

    $tool = new BatchUpdateClearanceTool;
    $denied = json_decode((string) $tool->handle(new AiRequest(['clearance_ids' => [$first->id, $second->id]])), true);
    expect($denied['error'])->toBeTrue()
        ->and($first->refresh()->is_cleared)->toBeFalse()
        ->and($second->refresh()->is_cleared)->toBeFalse();
    $deniedEvent = Activity::query()->where('event', 'clearance_batch_denied')->sole();
    expect(AuditEventContext::read($deniedEvent)['source'])->toBe('ai')
        ->and($deniedEvent->causer_id)->toBe($admin->id);

    $result = json_decode((string) $tool->handle(new AiRequest(['clearance_ids' => [$first->id], 'remarks' => 'revised-private-remarks'])), true);
    expect($result['cleared_records_count'])->toBe(1)
        ->and($first->refresh()->is_cleared)->toBeTrue();

    $event = Activity::query()->where('log_name', 'student_clearances')->where('subject_id', $first->id)->where('event', 'updated')->sole();
    expect($event->causer_id)->toBe($admin->id)
        ->and((int) $event->getAttribute('school_id'))->toBe($school->id)
        ->and(AuditEventContext::read($event)['student_id'])->toBe($student->id)
        ->and(AuditEventContext::read($event)['source'])->toBe('ai')
        ->and(AuditEventContext::read($event)['ai_tool'])->toBe(BatchUpdateClearanceTool::class)
        ->and($event->getAttribute('audit_request_id'))->not->toBeNull()
        ->and(data_get($event->attribute_changes, 'old.is_cleared'))->toBeFalse()
        ->and(data_get($event->attribute_changes, 'attributes.is_cleared'))->toBeTrue()
        ->and($event->toJson())->not->toContain('original-private-remarks', 'revised-private-remarks');
});

it('captures grade-release clearance before and after without exposing private remarks', function (): void {
    $school = School::factory()->create();
    $actor = User::factory()->create(['role' => UserRole::Registrar, 'school_id' => $school->id]);
    $student = Student::factory()->create(['school_id' => $school->id, 'institution_id' => $school->id]);

    $this->actingAs($actor);
    $service = app(GradeReleaseService::class);
    $service->updateClearance($student, '2026 - 2027', 1, true, 'private-approval-note', $actor);
    $service->updateClearance($student, '2026 - 2027', 1, false, 'private-revocation-note', $actor);

    $event = Activity::query()->where('event', 'grade_clearance_revoked')->where('subject_id', $student->id)->sole();
    expect($event->causer_id)->toBe($actor->id)
        ->and(data_get($event->attribute_changes, 'old.is_cleared'))->toBeTrue()
        ->and(data_get($event->attribute_changes, 'attributes.is_cleared'))->toBeFalse()
        ->and($event->properties->get('remarks_changed'))->toBeTrue()
        ->and($event->toJson())->not->toContain('private-approval-note', 'private-revocation-note');
});
