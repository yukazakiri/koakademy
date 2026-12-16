<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    $this->school = School::factory()->create(['is_active' => true]);
    $this->student = Student::factory()->create(['school_id' => $this->school->id, 'institution_id' => $this->school->id]);
    $this->registrar = User::factory()->create(['role' => UserRole::Registrar, 'school_id' => $this->school->id]);
    $this->endpoint = "/api/v1/admin/students/{$this->student->id}/id-card";
    $this->disk = (string) config('filesystems.private_disk', 'private');
    Storage::fake($this->disk);
});

function fakeIdSignature(int $color = 0): string
{
    $image = imagecreatetruecolor(2, 2);
    imagesetpixel($image, 0, 0, $color);
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

it('enforces tenant, role, and token ability', function (): void {
    $this->getJson("$this->endpoint/events")->assertUnauthorized();

    $otherSchool = School::factory()->create(['is_active' => true]);
    $otherRegistrar = User::factory()->create(['role' => UserRole::Registrar, 'school_id' => $otherSchool->id]);
    Sanctum::actingAs($otherRegistrar, ['mobile:read', 'mobile:write']);
    $this->getJson("$this->endpoint/events")->assertNotFound();
    $this->getJson("$this->endpoint/signature")->assertNotFound();

    $cashier = User::factory()->create(['role' => UserRole::Cashier, 'school_id' => $this->school->id]);
    Sanctum::actingAs($cashier, ['mobile:read', 'mobile:write']);
    $this->getJson("$this->endpoint/events")->assertForbidden();

    Sanctum::actingAs($this->registrar, ['mobile:read']);
    $this->postJson("$this->endpoint/events", [
        'event_type' => 'request_recorded', 'operation_id' => (string) Str::uuid(),
    ])->assertForbidden();
});

it('records only allowlisted events with server actor identity and idempotent scoped operation IDs', function (): void {
    Sanctum::actingAs($this->registrar, ['mobile:read', 'mobile:write']);
    $payload = ['operation_id' => (string) Str::uuid(), 'event_type' => 'request_recorded'];
    $response = $this->postJson("$this->endpoint/events", $payload)->assertCreated()
        ->assertJsonPath('data.actor_id', $this->registrar->id)
        ->assertJsonPath('data.event_type', 'request_recorded')
        ->assertJsonPath('data.operation_id', $payload['operation_id']);

    $this->postJson("$this->endpoint/events", $payload)->assertOk()
        ->assertExactJson($response->json());
    $this->postJson("$this->endpoint/events", [...$payload, 'event_type' => 'print_confirmed'])->assertConflict();
    $this->postJson("$this->endpoint/events", [...$payload, 'actor_id' => 123])->assertUnprocessable();
    $this->postJson("$this->endpoint/events", [...$payload, 'event_type' => 'signature_updated'])->assertUnprocessable();

    $otherActor = User::factory()->create(['role' => UserRole::Registrar, 'school_id' => $this->school->id]);
    Sanctum::actingAs($otherActor, ['mobile:read', 'mobile:write']);
    $this->postJson("$this->endpoint/events", $payload)->assertConflict();
    $this->postJson("$this->endpoint/events", [
        'operation_id' => (string) Str::uuid(), 'event_type' => 'print_confirmed',
    ])->assertCreated();

    $this->getJson("$this->endpoint/events")->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.event_type', 'print_confirmed')
        ->assertJsonPath('data.1.event_type', 'request_recorded')
        ->assertJsonMissingPath('data.0.request_fingerprint');
    $this->getJson("$this->endpoint/events?page=2&per_page=1")->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.event_type', 'request_recorded')
        ->assertJsonPath('meta.per_page', 1)
        ->assertJsonPath('meta.current_page', 2);
    $this->getJson("$this->endpoint/events?per_page=51")->assertUnprocessable();
    $this->assertDatabaseHas('student_id_card_events', [
        'school_id' => $this->school->id,
        'student_id' => $this->student->id,
        'actor_id' => $this->registrar->id,
        'operation_id' => $payload['operation_id'],
    ]);
});

it('uses private PNG signatures without modifying the legacy web signature and audits replacements', function (): void {
    Sanctum::actingAs($this->registrar, ['mobile:read', 'mobile:write']);
    $this->getJson("$this->endpoint/signature")->assertNotFound();
    $legacyPath = "students/{$this->student->id}/signatures/legacy.png";
    $this->student->forceFill(['signature_path' => $legacyPath])->save();
    $legacy = fakeIdSignature(0xFF4488);
    Storage::disk($this->disk)->put($legacyPath, $legacy);
    $this->get("$this->endpoint/signature")->assertOk()->assertContent($legacy);

    $signature = fakeIdSignature(0xFF2200);
    $replacement = fakeIdSignature(0xFF0000);
    $operation = (string) Str::uuid();
    $path = "$this->endpoint/signature";
    $save = fn ($bytes, $id) => $this->post($path, [
        'operation_id' => $id,
        'signature' => UploadedFile::fake()->createWithContent('signature.png', $bytes),
    ], ['Accept' => 'application/json']);

    $save($signature, $operation)->assertCreated()->assertJsonPath('data.event_type', 'signature_updated');
    $oldPath = DB::table('student_id_card_assets')->where('student_id', $this->student->id)->value('signature_path');
    Storage::disk($this->disk)->assertExists($oldPath);
    $save($signature, $operation)->assertOk();
    $save($replacement, $operation)->assertConflict();
    $save('not a png', (string) Str::uuid())->assertUnprocessable();
    $save($replacement, (string) Str::uuid())->assertCreated();
    Storage::disk($this->disk)->assertMissing($oldPath);
    Storage::disk($this->disk)->assertExists($legacyPath);
    expect($this->student->fresh()->signature_path)->toBe($legacyPath);

    $download = $this->get($path)->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertContent($replacement);
    expect($download->headers->get('Cache-Control'))->toContain('no-store');
    $this->getJson("$this->endpoint/events")->assertOk()->assertJsonCount(2, 'data');
});
