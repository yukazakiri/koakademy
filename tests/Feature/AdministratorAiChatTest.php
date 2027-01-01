<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Features\Toggles\AiAdminExecutive;
use App\Features\Toggles\AiFinanceAssistant;
use App\Features\Toggles\AiHelpDeskAssistant;
use App\Features\Toggles\AiRegistrarAuditor;
use App\Models\User;
use App\Services\Ai\AiSettingsService;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Pennant\Feature;

beforeEach(function (): void {
    $this->withoutVite();
    app(AiSettingsService::class)->clearCache();

    // The administrator workspace now follows the same agent flags as the
    // portal. Existing coverage exercises every agent, so opt them all in.
    Feature::flushCache();
    Feature::activateForEveryone(AiAdminExecutive::class);
    Feature::activateForEveryone(AiRegistrarAuditor::class);
    Feature::activateForEveryone(AiFinanceAssistant::class);
    Feature::activateForEveryone(AiHelpDeskAssistant::class);
});

it('reports available models with server-verified document capabilities', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $settings = app(AiSettingsService::class);
    $data = $settings->defaults();
    $data['enabled'] = true;
    $data['primary_provider'] = 'openai-compatible';
    $data['providers']['openai-compatible']['enabled'] = true;
    $data['providers']['openai-compatible']['default_chat_model'] = 'omni';
    $data['custom_providers']['omni'] = [
        'enabled' => true,
        'base_url' => 'https://omni.example.test/v1',
        'default_chat_model' => 'vision-chat',
    ];
    $settings->save($data);

    $response = $this->actingAs($admin)->getJson('/administrators/ai/analytics-summary')->assertOk();
    $models = collect($response->json('models'))->keyBy('id');

    expect($models->get('openai-compatible:omni')['supports_documents'] ?? true)->toBeFalse()
        ->and($models->get('omni:vision-chat')['supports_documents'] ?? true)->toBeFalse();
});

it('renders the administrator AI chat page for authorized admins', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    $this->actingAs($admin)
        ->get(portalUrlForAdministrators('/administrators/ai'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('administrators/ai/index')
            ->has('initialConversation')
            ->has('initialConversationId')
            ->where('hideMobileNavigation', true)
        );
});

it('forbids non-administrative users from accessing the administrator AI chat page', function (): void {
    $studentUser = User::factory()->create(['role' => UserRole::Student]);

    $this->actingAs($studentUser)
        ->get(portalUrlForAdministrators('/administrators/ai'))
        ->assertForbidden();
});

it('lists paginated conversations owned by the authenticated admin', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $otherAdmin = User::factory()->create(['role' => UserRole::Admin]);

    // Admin's conversations
    Conversation::query()->create([
        'id' => (string) str()->uuid(),
        'participant_id' => $admin->id,
        'participant_type' => $admin->getMorphClass(),
        'title' => 'Enrollment Analytics 2026',
    ]);
    Conversation::query()->create([
        'id' => (string) str()->uuid(),
        'participant_id' => $admin->id,
        'participant_type' => $admin->getMorphClass(),
        'title' => 'Graduation Holds Audit',
    ]);

    // Other user's conversation
    Conversation::query()->create([
        'id' => (string) str()->uuid(),
        'participant_id' => $otherAdmin->id,
        'participant_type' => $otherAdmin->getMorphClass(),
        'title' => 'Confidential Financial Report',
    ]);

    $response = $this->actingAs($admin)
        ->getJson(portalUrlForAdministrators('/administrators/ai/conversations'))
        ->assertOk()
        ->json();

    $titles = collect($response['data'])->pluck('title')->all();
    expect($titles)->toContain('Enrollment Analytics 2026')
        ->and($titles)->toContain('Graduation Holds Audit')
        ->and($titles)->not->toContain('Confidential Financial Report');
});

it('filters conversations by search query', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    Conversation::query()->create([
        'id' => (string) str()->uuid(),
        'participant_id' => $admin->id,
        'participant_type' => $admin->getMorphClass(),
        'title' => 'Tuition Revenue Forecast',
    ]);
    Conversation::query()->create([
        'id' => (string) str()->uuid(),
        'participant_id' => $admin->id,
        'participant_type' => $admin->getMorphClass(),
        'title' => 'Faculty Loading Matrix',
    ]);

    $response = $this->actingAs($admin)
        ->getJson(portalUrlForAdministrators('/administrators/ai/conversations?query=Revenue'))
        ->assertOk()
        ->json();

    $titles = collect($response['data'])->pluck('title')->all();
    expect($titles)->toContain('Tuition Revenue Forecast')
        ->and($titles)->not->toContain('Faculty Loading Matrix');
});

it('retrieves conversation messages and formats tool calls and approvals', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    $conv = Conversation::query()->create([
        'id' => (string) str()->uuid(),
        'participant_id' => $admin->id,
        'participant_type' => $admin->getMorphClass(),
        'title' => 'Clearance Evaluation',
    ]);

    // User message
    ConversationMessage::query()->create([
        'id' => (string) str()->uuid(),
        'conversation_id' => $conv->id,
        'participant_id' => $admin->id,
        'participant_type' => $admin->getMorphClass(),
        'agent' => 'App\Ai\Agents\AdminExecutiveAgent',
        'role' => 'user',
        'content' => 'Show clearance summary',
        'attachments' => '[]',
        'steps' => [],
        'status' => 'completed',
        'usage' => '[]',
        'meta' => '[]',
    ]);

    // Assistant message with a tool call and result
    ConversationMessage::query()->create([
        'id' => (string) str()->uuid(),
        'conversation_id' => $conv->id,
        'participant_id' => $admin->id,
        'participant_type' => $admin->getMorphClass(),
        'agent' => 'App\Ai\Agents\AdminExecutiveAgent',
        'role' => 'assistant',
        'content' => 'Here is the clearance report.',
        'attachments' => '[]',
        'steps' => [[
            'content' => 'Here is the clearance report.',
            'tool_calls' => [[
                'id' => 'call_123',
                'name' => 'QueryCampusAnalyticsTool',
                'arguments' => ['metric' => 'clearances'],
                'result' => ['cleared' => 450, 'holds' => 22],
            ]],
            'reasoning' => '',
            'replay_blocks' => [],
            'provider_tool_calls' => [],
        ]],
        'status' => 'completed',
        'usage' => '[]',
        'meta' => json_encode([
            'citations' => [
                ['title' => 'Registrar Policy', 'url' => 'https://koakademy.test/handbook'],
            ],
        ]),
    ]);

    $response = $this->actingAs($admin)
        ->getJson(portalUrlForAdministrators("/administrators/ai/conversations/{$conv->id}"))
        ->assertOk()
        ->json();

    expect($response['conversation']['id'])->toBe($conv->id)
        ->and($response['messages'])->toHaveCount(2)
        ->and($response['messages'][0]['role'])->toBe('user')
        ->and($response['messages'][1]['role'])->toBe('assistant')
        ->and($response['messages'][1]['toolCalls'][0]['toolName'])->toBe('QueryCampusAnalyticsTool')
        ->and($response['messages'][1]['toolCalls'][0]['state'])->toBe('output-available')
        ->and($response['messages'][1]['sources'][0]['url'])->toBe('https://koakademy.test/handbook');
});

it('renames an administrator conversation title', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    $conv = Conversation::query()->create([
        'id' => (string) str()->uuid(),
        'participant_id' => $admin->id,
        'participant_type' => $admin->getMorphClass(),
        'title' => 'Old Title',
    ]);

    $this->actingAs($admin)
        ->patchJson(portalUrlForAdministrators("/administrators/ai/conversations/{$conv->id}"), [
            'title' => 'Updated Strategic Briefing',
        ])
        ->assertOk();

    expect($conv->fresh()->title)->toBe('Updated Strategic Briefing');
});

it('deletes an administrator conversation and its messages', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    $conv = Conversation::query()->create([
        'id' => (string) str()->uuid(),
        'participant_id' => $admin->id,
        'participant_type' => $admin->getMorphClass(),
        'title' => 'Temporary Scratchpad',
    ]);

    ConversationMessage::query()->create([
        'id' => (string) str()->uuid(),
        'conversation_id' => $conv->id,
        'participant_id' => $admin->id,
        'participant_type' => $admin->getMorphClass(),
        'agent' => 'App\Ai\Agents\AdminExecutiveAgent',
        'role' => 'user',
        'content' => 'Hello',
        'attachments' => '[]',
        'steps' => [],
        'status' => 'completed',
        'usage' => '[]',
        'meta' => '[]',
    ]);

    $this->actingAs($admin)
        ->deleteJson(portalUrlForAdministrators("/administrators/ai/conversations/{$conv->id}"))
        ->assertOk();

    expect(Conversation::query()->find($conv->id))->toBeNull()
        ->and(ConversationMessage::query()->where('conversation_id', $conv->id)->count())->toBe(0);
});

it('forbids unauthorized access to another user\'s conversation', function (): void {
    $adminA = User::factory()->create(['role' => UserRole::Admin]);
    $adminB = User::factory()->create(['role' => UserRole::Admin]);

    $conv = Conversation::query()->create([
        'id' => (string) str()->uuid(),
        'participant_id' => $adminA->id,
        'participant_type' => $adminA->getMorphClass(),
        'title' => 'Private Workspace A',
    ]);

    $this->actingAs($adminB)
        ->getJson(portalUrlForAdministrators("/administrators/ai/conversations/{$conv->id}"))
        ->assertNotFound();

    $this->actingAs($adminB)
        ->patchJson(portalUrlForAdministrators("/administrators/ai/conversations/{$conv->id}"), [
            'title' => 'Hacked Title',
        ])
        ->assertNotFound();

    $this->actingAs($adminB)
        ->deleteJson(portalUrlForAdministrators("/administrators/ai/conversations/{$conv->id}"))
        ->assertNotFound();
});

it('validates payload on administrative AI chat endpoint', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators('/administrators/ai/chat'), [
            'agent' => 'invalid_agent_name',
            'message' => 'Hello',
        ])
        ->assertUnprocessable();

    $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators('/administrators/ai/chat'), [
            'agent' => 'admin_executive',
            // Missing both message and decisions
        ])
        ->assertUnprocessable();
});

it('streams chat response and emits conversation event with id and title', function (): void {
    App\Ai\Agents\AdminExecutiveAgent::fake([
        'Welcome to institutional intelligence.',
    ]);

    $admin = User::factory()->create(['role' => UserRole::Admin]);

    $response = $this->actingAs($admin)
        ->post(portalUrlForAdministrators('/administrators/ai/chat'), [
            'agent' => 'admin_executive',
            'message' => 'Provide an executive summary of current campus metrics.',
        ]);

    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('text/event-stream');

    $content = $response->streamedContent();
    expect($content)->toContain('"type":"conversation"')
        ->and($content)->toContain('"conversationId"')
        ->and($content)->toContain('"type":"text-delta"')
        ->and($content)->toContain('"delta":"Welcome"')
        ->and($content)->toContain('intelligence.')
        ->and($content)->toContain('data: [DONE]');
});

it('paginates conversations beyond the first page', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    // Create 25 conversations
    for ($i = 1; $i <= 25; $i++) {
        Conversation::query()->create([
            'id' => (string) str()->uuid(),
            'participant_id' => $admin->id,
            'participant_type' => $admin->getMorphClass(),
            'title' => "Archived Conversation #{$i}",
            'updated_at' => now()->subMinutes(30 - $i),
        ]);
    }

    $page1 = $this->actingAs($admin)
        ->getJson(portalUrlForAdministrators('/administrators/ai/conversations?page=1'))
        ->assertOk()
        ->json();

    expect($page1['current_page'])->toBe(1)
        ->and($page1['last_page'])->toBe(2)
        ->and($page1['total'])->toBe(25)
        ->and($page1['data'])->toHaveCount(20);

    $page2 = $this->actingAs($admin)
        ->getJson(portalUrlForAdministrators('/administrators/ai/conversations?page=2'))
        ->assertOk()
        ->json();

    expect($page2['current_page'])->toBe(2)
        ->and($page2['data'])->toHaveCount(5);
});

it('streams chat response with designated specialist agent', function (): void {
    App\Ai\Agents\RegistrarAuditAgent::fake([
        'Registrar audit completed successfully.',
    ]);

    $admin = User::factory()->create(['role' => UserRole::Admin]);

    $response = $this->actingAs($admin)
        ->post(portalUrlForAdministrators('/administrators/ai/chat'), [
            'agent' => 'registrar_auditor',
            'message' => 'Audit senior graduation clearances.',
        ]);

    $response->assertOk();
    $content = $response->streamedContent();

    expect($content)->toContain('"type":"conversation"')
        ->and($content)->toContain('"delta":"Registrar"')
        ->and($content)->toContain('audit')
        ->and($content)->toContain('data: [DONE]');
});

it('returns 503 service unavailable when AI features are disabled in system settings', function (): void {
    app(AiSettingsService::class)->merge([
        'enabled' => false,
    ]);

    $admin = User::factory()->create(['role' => UserRole::Admin]);

    $this->actingAs($admin)
        ->post(portalUrlForAdministrators('/administrators/ai/chat'), [
            'agent' => 'admin_executive',
            'message' => 'Hello',
        ])
        ->assertStatus(503);
});

it('resolves room, student, and faculty schedules via QueryTimetableScheduleTool', function (): void {
    foreach (['ViewAny:Classes', 'View:Room', 'ViewAny:Faculty', 'View:Student'] as $perm) {
        Spatie\Permission\Models\Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
    }
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $admin->givePermissionTo(['ViewAny:Classes', 'View:Room', 'ViewAny:Faculty', 'View:Student']);

    $room = App\Models\Room::create(['name' => 'Lecture Hall 101', 'is_active' => true]);
    $faculty = App\Models\Faculty::factory()->create([
        'first_name' => 'Alan',
        'last_name' => 'Turing',
        'faculty_id_number' => 'FAC-101',
    ]);
    // The room/faculty lookups default to the configured academic period.
    $settings = app(App\Services\GeneralSettingsService::class);
    $class = App\Models\Classes::factory()->create([
        'subject_code' => 'CS101',
        'section' => 'BSCS-1A',
        'school_year' => str_replace(' ', '', $settings->getSystemDefaultSchoolYearString()),
        'semester' => $settings->getSystemDefaultSemester(),
        'room_id' => $room->id,
        'faculty_id' => $faculty->id,
    ]);
    App\Models\Schedule::create([
        'class_id' => $class->id,
        'day_of_week' => 'Tuesday',
        'start_time' => '10:00:00',
        'end_time' => '12:00:00',
        'room_id' => $room->id,
    ]);

    $tool = new App\Ai\Tools\QueryTimetableScheduleTool();

    // Unauthenticated callers are denied
    $unauthResult = json_decode((string) $tool->handle(new Laravel\Ai\Tools\Request([
        'target_type' => 'room',
        'identifier' => 'Lecture Hall 101',
    ])), true);
    expect($unauthResult['error'] ?? false)->toBeTrue();

    $this->actingAs($admin);

    // Query room schedule
    $roomResult = json_decode((string) $tool->handle(new Laravel\Ai\Tools\Request([
        'target_type' => 'room',
        'identifier' => 'Lecture Hall 101',
        'check_availability' => true,
    ])), true);

    expect($roomResult['type'])->toBe('room')
        ->and($roomResult['rooms'][0]['name'])->toBe('Lecture Hall 101')
        ->and($roomResult['rooms'][0]['schedules'][0]['subject_code'])->toBe('CS101')
        ->and($roomResult['rooms'][0]['available_windows'])->not->toBeEmpty();

    // Query faculty schedule
    $facultyResult = json_decode((string) $tool->handle(new Laravel\Ai\Tools\Request([
        'target_type' => 'faculty',
        'identifier' => 'Turing',
    ])), true);

    expect($facultyResult['type'])->toBe('faculty')
        ->and($facultyResult['faculty'][0]['name'])->toBe($faculty->full_name)
        ->and($facultyResult['faculty'][0]['schedules'][0]['subject_code'])->toBe('CS101');

    // Query class schedule by compound identifier
    $classResult1 = json_decode((string) $tool->handle(new Laravel\Ai\Tools\Request([
        'target_type' => 'class',
        'identifier' => 'CS101 Section BSCS-1A',
    ])), true);

    expect($classResult1['type'])->toBe('class')
        ->and($classResult1['count'])->toBe(1)
        ->and($classResult1['classes'][0]['class_id'])->toBe($class->id)
        ->and($classResult1['classes'][0]['schedules'][0]['day_of_week'])->toBe('Tuesday');

    // Query class schedule by numeric class ID string
    $classResult2 = json_decode((string) $tool->handle(new Laravel\Ai\Tools\Request([
        'target_type' => 'class',
        'identifier' => (string) $class->id,
    ])), true);

    expect($classResult2['count'])->toBe(1)
        ->and($classResult2['classes'][0]['class_id'])->toBe($class->id);

    // Query class schedule by explicit class_id parameter
    $classResult3 = json_decode((string) $tool->handle(new Laravel\Ai\Tools\Request([
        'class_id' => $class->id,
    ])), true);

    expect($classResult3['count'])->toBe(1)
        ->and($classResult3['classes'][0]['class_id'])->toBe($class->id);

    // Verify LookupClassSchedulesTool handles compound queries as well
    $lookupTool = new App\Ai\Tools\LookupClassSchedulesTool();
    $lookupResult = json_decode((string) $lookupTool->handle(new Laravel\Ai\Tools\Request([
        'query' => 'CS101 BSCS-1A',
    ])), true);

    expect($lookupResult['count'])->toBeGreaterThanOrEqual(1)
        ->and($lookupResult['classes'][0]['class_id'])->toBe($class->id);
});

it('manages student profiles with approval gates via ManageStudentTool', function (): void {
    foreach (['View:Student', 'Create:Student', 'Update:Student'] as $perm) {
        Spatie\Permission\Models\Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
    }
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $admin->givePermissionTo(['View:Student', 'Create:Student', 'Update:Student']);
    $this->actingAs($admin);

    $course = App\Models\Course::factory()->create(['code' => 'BSIT', 'title' => 'Information Technology']);

    $tool = new App\Ai\Tools\ManageStudentTool();

    // Create student
    $createRequest = new Laravel\Ai\Tools\Request([
        'action' => 'create',
        'first_name' => 'Katherine',
        'last_name' => 'Johnson',
        'email' => 'katherine.johnson@example.com',
        'course_code' => 'BSIT',
        'academic_year' => 1,
        'student_type' => 'college',
        'birth_date' => '2004-08-26',
    ]);

    $createResult = json_decode((string) $tool->handle($createRequest), true);
    expect($createResult['success'])->toBeTrue()
        ->and($createResult['student']['name'])->toBe('Johnson, Katherine')
        ->and($createResult['student']['email'])->toBe('katherine.johnson@example.com');

    $studentId = $createResult['student']['id'];

    // Update student
    $updateRequest = new Laravel\Ai\Tools\Request([
        'action' => 'update',
        'student_id' => $studentId,
        'academic_year' => 2,
        'status' => 'enrolled',
    ]);
    $updateResult = json_decode((string) $tool->handle($updateRequest), true);
    expect($updateResult['success'])->toBeTrue()
        ->and($updateResult['student']['status'])->toBe('enrolled');

    // Get student details without approval
    $getResult = json_decode((string) $tool->handle(new Laravel\Ai\Tools\Request([
        'action' => 'get',
        'student_id' => $studentId,
    ])), true);
    expect($getResult['found'])->toBeTrue()
        ->and($getResult['program'])->toBe('BSIT');

    // Archive student
    $archiveResult = json_decode((string) $tool->handle(new Laravel\Ai\Tools\Request([
        'action' => 'archive',
        'student_id' => $studentId,
        'reason' => 'Leave of absence',
    ])), true);
    expect($archiveResult['success'])->toBeTrue();
    $savedStatus = App\Models\Student::find($studentId)->status;
    expect($savedStatus instanceof BackedEnum ? $savedStatus->value : $savedStatus)->toBe('dropped');
});

it('manages curriculum subjects and class schedules via AI tools', function (): void {
    foreach (['Create:Subject', 'Update:Subject', 'Delete:Subject', 'View:Subject', 'Create:Classes', 'Update:Classes', 'Delete:Classes', 'View:Classes'] as $perm) {
        Spatie\Permission\Models\Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
    }
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $admin->givePermissionTo(['Create:Subject', 'Update:Subject', 'Delete:Subject', 'View:Subject', 'Create:Classes', 'Update:Classes', 'Delete:Classes', 'View:Classes']);
    $this->actingAs($admin);

    $course = App\Models\Course::factory()->create(['code' => 'BSCS', 'title' => 'Computer Science']);
    $room = App\Models\Room::create(['name' => 'Lab 305', 'is_active' => true]);

    $subjectTool = new App\Ai\Tools\ManageCurriculumSubjectTool();
    $classTool = new App\Ai\Tools\ManageClassScheduleTool();

    // Create subject
    $subjectResult = json_decode((string) $subjectTool->handle(new Laravel\Ai\Tools\Request([
        'action' => 'create',
        'code' => 'CS305',
        'title' => 'Operating Systems',
        'units' => 3,
        'academic_year' => 3,
        'semester' => 1,
        'course_code' => 'BSCS',
    ])), true);

    expect($subjectResult['success'])->toBeTrue()
        ->and($subjectResult['subject']['code'])->toBe('CS305');

    // Create class schedule
    $classResult = json_decode((string) $classTool->handle(new Laravel\Ai\Tools\Request([
        'action' => 'create_class',
        'subject_code' => 'CS305',
        'section' => 'BSCS-3A',
        'room_id' => $room->id,
        'day_of_week' => 'Thursday',
        'start_time' => '14:00',
        'end_time' => '16:00',
    ])), true);

    expect($classResult['success'])->toBeTrue()
        ->and($classResult['class']['subject_code'])->toBe('CS305');

    $classId = $classResult['class']['id'];

    // Reschedule class
    $rescheduleResult = json_decode((string) $classTool->handle(new Laravel\Ai\Tools\Request([
        'action' => 'reschedule',
        'class_id' => $classId,
        'day_of_week' => 'Friday',
        'start_time' => '15:00',
        'end_time' => '17:00',
    ])), true);

    expect($rescheduleResult['success'])->toBeTrue()
        ->and($rescheduleResult['schedule']['day_of_week'])->toBe('Friday');
});

it('assigns a faculty member to a class using an employee number instead of a uuid key', function (): void {
    foreach (['Create:Classes', 'Update:Classes', 'View:Classes'] as $perm) {
        Spatie\Permission\Models\Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
    }
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $admin->givePermissionTo(['Create:Classes', 'Update:Classes', 'View:Classes']);
    $this->actingAs($admin);

    $school = App\Models\School::factory()->create();
    app(App\Services\TenantContext::class)->setCurrentSchool($school);

    $faculty = App\Models\Faculty::factory()->create([
        'school_id' => $school->id,
        'first_name' => 'Doc',
        'last_name' => 'Arenas',
        'faculty_id_number' => '800188',
    ]);

    $class = App\Models\Classes::factory()->create([
        'school_id' => $school->id,
        'subject_code' => 'GE-3',
        'section' => 'B',
    ]);

    $tool = new App\Ai\Tools\ManageClassScheduleTool();

    // `faculty.id` is a UUID, so passing the human employee number straight to
    // Faculty::find() raised a Postgres "invalid input syntax for type uuid"
    // driver error. It must now resolve to the real record.
    $result = json_decode((string) $tool->handle(new Laravel\Ai\Tools\Request([
        'action' => 'assign_faculty',
        'class_id' => $class->id,
        'faculty_id' => '800188',
    ])), true);

    expect($result['success'])->toBeTrue()
        ->and($result['instructor']['id'])->toBe($faculty->id)
        ->and($result['instructor']['faculty_id_number'])->toBe('800188')
        ->and($class->refresh()->faculty_id)->toBe($faculty->id);

    // The same lookup must work by name, and by the real UUID.
    $byName = json_decode((string) $tool->handle(new Laravel\Ai\Tools\Request([
        'action' => 'assign_faculty',
        'class_id' => $class->id,
        'faculty_name' => 'Arenas',
    ])), true);

    expect($byName['success'])->toBeTrue()
        ->and($byName['instructor']['id'])->toBe($faculty->id);

    $byUuid = json_decode((string) $tool->handle(new Laravel\Ai\Tools\Request([
        'action' => 'assign_faculty',
        'class_id' => $class->id,
        'faculty_id' => $faculty->id,
    ])), true);

    expect($byUuid['success'])->toBeTrue()
        ->and($byUuid['instructor']['id'])->toBe($faculty->id);
});

it('reports an actionable error instead of a driver crash for an unknown faculty reference', function (): void {
    foreach (['Create:Classes', 'Update:Classes', 'View:Classes'] as $perm) {
        Spatie\Permission\Models\Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
    }
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $admin->givePermissionTo(['Create:Classes', 'Update:Classes', 'View:Classes']);
    $this->actingAs($admin);
    app(App\Services\TenantContext::class)->setCurrentSchool(App\Models\School::factory()->create());

    $class = App\Models\Classes::factory()->create(['subject_code' => 'GE-3', 'section' => 'B', 'faculty_id' => null]);
    $before = $class->faculty_id;

    $tool = new App\Ai\Tools\ManageClassScheduleTool();

    $result = json_decode((string) $tool->handle(new Laravel\Ai\Tools\Request([
        'action' => 'assign_faculty',
        'class_id' => $class->id,
        'faculty_id' => '999999',
    ])), true);

    // The agent must get a readable answer, not a Postgres uuid cast error.
    expect($result['error'])->toBeTrue()
        ->and($result['message'])->toContain('No faculty matches "999999"')
        ->and($class->refresh()->faculty_id)->toBe($before);
});

it('resolves compound class labels without losing the subject code', function (): void {
    $school = App\Models\School::factory()->create();
    $course = App\Models\Course::factory()->create(['school_id' => $school->id]);

    // A catalog where the codes share a prefix, so a resolver that reads "GE"
    // as the subject and "3" as the section will misfire.
    foreach (['GE-1', 'GE-2', 'GE-3'] as $code) {
        $subject = App\Models\Subject::factory()->create(['course_id' => $course->id, 'code' => $code]);
        App\Models\Classes::factory()->create([
            'school_id' => $school->id,
            'subject_id' => $subject->id,
            'subject_code' => $code,
            'section' => 'A',
            'school_year' => '2026-2027',
            'semester' => 1,
        ]);
    }

    $resolver = new App\Services\Ai\InstitutionEntityResolver();

    // "GE-3 Section A" must not match GE-1 A or GE-2 A.
    expect($resolver->class('GE-3 Section A', '2026-2027', 1, $school)->subject_code)->toBe('GE-3');

    // A bare code must not be read as subject "GE" plus section "3".
    expect($resolver->class('GE-3', '2026-2027', 1, $school)->subject_code)->toBe('GE-3');

    // The short form resolves too.
    expect($resolver->class('GE-2 A', '2026-2027', 1, $school)->subject_code)->toBe('GE-2');
});

it('lists ambiguous faculty candidates so the agent can ask which one is meant', function (): void {
    $school = App\Models\School::factory()->create();

    App\Models\Faculty::factory()->create([
        'school_id' => $school->id,
        'first_name' => 'Ana',
        'last_name' => 'Cruz',
    ]);
    App\Models\Faculty::factory()->create([
        'school_id' => $school->id,
        'first_name' => 'Bea',
        'last_name' => 'Cruz',
    ]);

    $resolver = new App\Services\Ai\InstitutionEntityResolver();

    try {
        $resolver->faculty('Cruz', $school);
        $this->fail('Expected an ambiguity error for a shared surname.');
    } catch (App\Services\Ai\Exceptions\AmbiguousEntityException $e) {
        expect($e->getMessage())->toContain('matches multiple faculty records')
            ->and($e->getMessage())->toContain('faculty_id_number=');
    }

    expect($resolver->findFaculty('nobody-at-all', $school))->toBeNull();
});

it('gates a section transfer behind an approval and previews it without writing', function (): void {
    foreach (['View:StudentEnrollment', 'Update:StudentEnrollment'] as $perm) {
        Spatie\Permission\Models\Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
    }
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $admin->givePermissionTo(['View:StudentEnrollment', 'Update:StudentEnrollment']);
    $this->actingAs($admin);

    $school = App\Models\School::factory()->create();
    app(App\Services\TenantContext::class)->setCurrentSchool($school);

    $student = App\Models\Student::factory()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'student_id' => 2026701,
        'first_name' => 'Maria',
        'last_name' => 'Santos',
    ]);

    $course = App\Models\Course::factory()->create(['school_id' => $school->id, 'lec_per_unit' => 500, 'lab_per_unit' => 0]);
    $enrollment = App\Models\StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_id' => $school->id,
        'school_year' => '2026-2027',
        'semester' => 1,
    ]);
    $subject = App\Models\Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'GE-3',
        'units' => 3,
        'lecture' => 3,
    ]);

    $makeClass = function (string $section, string $day) use ($school, $subject, $enrollment) {
        $class = App\Models\Classes::factory()->create([
            'school_id' => $school->id,
            'subject_id' => $subject->id,
            'subject_code' => 'GE-3',
            'section' => $section,
            'school_year' => $enrollment->school_year,
            'semester' => 1,
            'maximum_slots' => 40,
        ]);
        App\Models\Schedule::factory()->create([
            'class_id' => $class->id,
            'day_of_week' => $day,
            'start_time' => '15:00:00',
            'end_time' => '16:00:00',
        ]);

        return $class;
    };

    $sectionB = $makeClass('B', 'Tuesday');
    $sectionA = $makeClass('A', 'Wednesday');

    App\Models\SubjectEnrollment::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'subject_id' => $subject->id,
        'class_id' => $sectionB->id,
        'section' => 'B',
        'school_year' => $enrollment->school_year,
        'semester' => 1,
    ]);
    App\Models\ClassEnrollment::factory()->create([
        'class_id' => $sectionB->id,
        'student_id' => $student->id,
        'status' => true,
    ]);

    $tool = new App\Ai\Tools\ManageClassEnrollmentTool();

    // The preview is read-only and safe to run before asking for consent.
    $preview = json_decode((string) $tool->handle(new Laravel\Ai\Tools\Request([
        'action' => 'preview',
        'student' => '2026701',
        'subject' => 'GE-3',
        'to_section' => 'GE-3 Section A',
    ])), true);

    expect($preview['can_transfer'])->toBeTrue()
        ->and($preview['current']['class_id'])->toBe($sectionB->id)
        ->and($preview['proposed']['class_id'])->toBe($sectionA->id)
        ->and($preview['resulting_timetable'])->toHaveCount(1)
        ->and(App\Models\SubjectEnrollment::query()->where('subject_id', $subject->id)->first()->class_id)->toBe($sectionB->id);

    // A transfer always requires a reviewable confirmation before it runs.
    $approval = $tool->shouldRequestApproval(new Laravel\Ai\Tools\Request([
        'action' => 'transfer',
        'student' => '2026701',
        'subject' => 'GE-3',
        'to_section' => 'GE-3 Section A',
    ]));

    expect($approval)->not->toBeNull()
        ->and($approval->reason)->toContain('GE-3 Section A');

    $transfer = json_decode((string) $tool->handle(new Laravel\Ai\Tools\Request([
        'action' => 'transfer',
        'student' => '2026701',
        'subject' => 'GE-3',
        'to_section' => 'GE-3 Section A',
    ])), true);

    expect($transfer['transferred'])->toBeTrue()
        ->and($transfer['to']['class_id'])->toBe($sectionA->id)
        ->and(App\Models\SubjectEnrollment::query()->where('subject_id', $subject->id)->first()->class_id)->toBe($sectionA->id);
});

it('adapts built-in MCP tools seamlessly into AI agent tools', function (): void {
    Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'View:Course', 'guard_name' => 'web']);
    $school = App\Models\School::factory()->create();
    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    $admin->givePermissionTo('View:Course');
    $this->actingAs($admin);
    app(App\Services\TenantContext::class)->setCurrentSchool($school);

    $course = App\Models\Course::factory()->create([
        'school_id' => $school->id,
        'code' => 'BSIT',
        'title' => 'Information Technology',
    ]);
    App\Models\Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'IT101',
        'title' => 'IT Fundamentals',
        'academic_year' => 1,
        'semester' => 1,
    ]);

    $tool = new App\Ai\Mcp\ResilientMcpServerTool(new App\Mcp\Tools\GetCourseCurriculumTool());

    expect($tool->name())->toBe('get-course-curriculum-tool')
        ->and((string) $tool->description())->toContain('curriculum');

    $result = json_decode((string) $tool->handle(new Laravel\Ai\Tools\Request([
        'course_id' => $course->id,
    ])), true);

    expect($result['course']['code'])->toBe('BSIT')
        ->and($result['subjects_count'])->toBeGreaterThanOrEqual(1);
});

it('formats class enrollments compactly without unneeded payload bloat', function (): void {
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));

    $class = App\Models\Classes::factory()->create([
        'subject_code' => 'GE-1',
        'section' => 'B',
        'school_year' => '2026-2027',
        'semester' => 1,
    ]);

    $student = App\Models\Student::factory()->create([
        'first_name' => 'Stephanie',
        'last_name' => 'Sto Domingo',
        'student_id' => '208382',
        'gender' => 'Male',
        'academic_year' => 1,
    ]);

    App\Models\ClassEnrollment::factory()->create([
        'class_id' => $class->id,
        'student_id' => $student->id,
        'status' => true,
    ]);

    $tool = new App\Ai\Tools\GetClassEnrollmentsTool();
    $rawResponse = (string) $tool->handle(new Laravel\Ai\Tools\Request([
        'class_id' => $class->id,
    ]));

    $data = json_decode($rawResponse, true);

    expect($data['class_id'])->toBe($class->id)
        ->and($data['subject_code'])->toBe('GE-1')
        ->and($data['section'])->toBe('B')
        ->and($data['enrolled_count'])->toBe(1)
        ->and($data['students'][0]['student_number'])->toBe('208382')
        ->and($data['students'][0]['name'])->toBe('Stephanie Sto Domingo')
        ->and($data['students'][0]['status'])->toBe('Active');

    // Ensure raw response does not contain unnecessary verbose fields like full personalInfo arrays
    expect(mb_strlen($rawResponse))->toBeLessThan(1000);
});

it('supports batch student upserts, class schedules, and curriculum subjects via AI tools', function (): void {
    foreach (['Create:Student', 'Update:Student', 'Create:Subject', 'Update:Subject', 'Create:Classes', 'Update:Classes', 'Update:StudentEnrollment'] as $perm) {
        Spatie\Permission\Models\Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
    }
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $admin->givePermissionTo(['Create:Student', 'Update:Student', 'Create:Subject', 'Update:Subject', 'Create:Classes', 'Update:Classes', 'Update:StudentEnrollment']);
    $this->actingAs($admin);

    $course = App\Models\Course::factory()->create(['code' => 'BSHM', 'title' => 'Hospitality Management']);
    $room = App\Models\Room::create(['name' => 'Kitchen Lab 1', 'is_active' => true]);

    // 1. Batch upsert students (one new, one update)
    $existingStudent = App\Models\Student::factory()->create([
        'first_name' => 'Maria',
        'last_name' => 'Santos',
        'email' => 'maria.santos@example.com',
        'course_id' => $course->id,
        'academic_year' => 1,
    ]);

    $studentTool = new App\Ai\Tools\ManageStudentTool();
    $studentResult = json_decode((string) $studentTool->handle(new Laravel\Ai\Tools\Request([
        'action' => 'batch_upsert',
        'students' => [
            [
                'student_id' => $existingStudent->id,
                'first_name' => 'Maria Clara',
                'last_name' => 'Santos',
                'email' => 'maria.santos@example.com',
                'academic_year' => 2,
                'status' => 'enrolled',
            ],
            [
                'first_name' => 'Juan',
                'last_name' => 'Dela Cruz',
                'email' => 'juan.delacruz@example.com',
                'course_code' => 'BSHM',
                'academic_year' => 1,
                'status' => 'applicant',
                'birth_date' => '2005-03-14',
            ],
        ],
    ])), true);

    expect($studentResult['success'])->toBeTrue()
        ->and($studentResult['created_count'])->toBe(1)
        ->and($studentResult['updated_count'])->toBe(1);

    expect($existingStudent->refresh()->first_name)->toBe('Maria Clara')
        ->and($existingStudent->academic_year)->toBe(2);

    expect(App\Models\Student::where('email', 'juan.delacruz@example.com')->exists())->toBeTrue();

    // 2. Batch upsert curriculum subjects
    $subjectTool = new App\Ai\Tools\ManageCurriculumSubjectTool();
    $subResult = json_decode((string) $subjectTool->handle(new Laravel\Ai\Tools\Request([
        'action' => 'batch_upsert',
        'subjects' => [
            [
                'code' => 'HPC 1',
                'title' => 'Fundamentals in Food Service',
                'units' => 3,
                'lecture' => 2,
                'laboratory' => 1,
                'academic_year' => 1,
                'semester' => 1,
                'course_code' => 'BSHM',
            ],
            [
                'code' => 'THC 1',
                'title' => 'Macro Perspective in Tourism',
                'units' => 3,
                'academic_year' => 1,
                'semester' => 1,
                'course_code' => 'BSHM',
            ],
        ],
    ])), true);

    expect($subResult['success'])->toBeTrue()
        ->and($subResult['created_count'])->toBe(2);

    // 3. Batch create class schedules
    $classTool = new App\Ai\Tools\ManageClassScheduleTool();
    $classResult = json_decode((string) $classTool->handle(new Laravel\Ai\Tools\Request([
        'action' => 'batch_create',
        'classes' => [
            [
                'subject_code' => 'HPC 1',
                'section' => 'BSHM-1A',
                'day_of_week' => 'Monday',
                'start_time' => '08:00',
                'end_time' => '10:00',
                'room_name' => 'Kitchen Lab 1',
            ],
            [
                'subject_code' => 'THC 1',
                'section' => 'BSHM-1A',
                'day_of_week' => 'Wednesday',
                'start_time' => '10:00',
                'end_time' => '12:00',
                'room_name' => 'Kitchen Lab 1',
            ],
        ],
    ])), true);

    expect($classResult['success'])->toBeTrue()
        ->and($classResult['created_classes_count'])->toBe(2);

    expect(App\Models\Classes::where('subject_code', 'HPC 1')->where('section', 'BSHM-1A')->exists())->toBeTrue()
        ->and(App\Models\Schedule::where('day_of_week', 'Monday')->where('start_time', '08:00:00')->exists())->toBeTrue();
});

it('extracts multi-sheet spreadsheets cleanly with titles and tables for dynamic AI agent comprehension', function (): void {
    $book = new PhpOffice\PhpSpreadsheet\Spreadsheet();

    // Sheet 1: Students roster
    $sheet1 = $book->getActiveSheet();
    $sheet1->setTitle('Students Roster');
    $sheet1->setCellValue('A1', 'KOAKADEMY OFFICIAL ENROLLED STUDENTS');
    $sheet1->setCellValue('A2', 'First Name');
    $sheet1->setCellValue('B2', 'Last Name');
    $sheet1->setCellValue('C2', 'Email');
    $sheet1->setCellValue('D2', 'Program');
    $sheet1->setCellValue('A3', 'Jose');
    $sheet1->setCellValue('B3', 'Rizal');
    $sheet1->setCellValue('C3', 'jose.rizal@example.com');
    $sheet1->setCellValue('D3', 'BSHM');

    // Sheet 2: Class Schedules
    $sheet2 = $book->createSheet();
    $sheet2->setTitle('Class Schedules');
    $sheet2->setCellValue('A1', 'Subject Code');
    $sheet2->setCellValue('B1', 'Section');
    $sheet2->setCellValue('C1', 'Day');
    $sheet2->setCellValue('D1', 'Time');
    $sheet2->setCellValue('E1', 'Room');
    $sheet2->setCellValue('A2', 'HPC 1');
    $sheet2->setCellValue('B2', 'BSHM-1A');
    $sheet2->setCellValue('C2', 'Monday');
    $sheet2->setCellValue('D2', '08:00-10:00');
    $sheet2->setCellValue('E2', 'Kitchen Lab');

    $path = tempnam(sys_get_temp_dir(), 'test-sheets-').'.xlsx';
    (new PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
    $book->disconnectWorksheets();

    $uploaded = new Illuminate\Http\UploadedFile($path, 'master_records.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

    $processor = app(App\Services\Ai\AiAttachmentProcessor::class);
    $processed = $processor->process([$uploaded], 'Please analyze the uploaded files and help me update records.');

    expect($processed['attachments'])->toBeEmpty()
        ->and($processed['enrichedPrompt'])->toContain('Sheet: \'Students Roster\'')
        ->and($processed['enrichedPrompt'])->toContain('Sheet: \'Class Schedules\'')
        ->and($processed['enrichedPrompt'])->toContain('jose.rizal@example.com')
        ->and($processed['enrichedPrompt'])->toContain('Kitchen Lab')
        ->and($processed['enrichedPrompt'])->toContain('Document Header / Metadata');
});

it('extracts rows from image-based headerless schedule spreadsheets without losing first data rows', function (): void {
    $book = new PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $book->getActiveSheet();
    $sheet->fromArray([
        ['MASTER SCHEDULE'],
        ['COURSE CODE'],
        ['HPC 1'],
        ['BSHM 1A'],
        ['MONDAY'],
        ['08:00 - 10:00'],
        ['Kitchen Lab 1'],
    ]);
    $path = tempnam(sys_get_temp_dir(), 'schedule-sheet-').'.xlsx';
    (new PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
    $book->disconnectWorksheets();

    $uploaded = new Illuminate\Http\UploadedFile($path, 'class-schedules.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    $processed = app(App\Services\Ai\AiAttachmentProcessor::class)->process([$uploaded], 'Please read this schedule.', false);

    expect($processed['attachments'])->toBeEmpty()
        ->and($processed['enrichedPrompt'])->toContain('HPC 1')
        ->and($processed['enrichedPrompt'])->toContain('BSHM 1A')
        ->and($processed['enrichedPrompt'])->toContain('MONDAY')
        ->and($processed['enrichedPrompt'])->toContain('08:00 - 10:00')
        ->and($processed['enrichedPrompt'])->toContain('Kitchen Lab 1');
});

it('preserves an image attachment while extracting text from a workbook for image-only providers', function (): void {
    $book = new PhpOffice\PhpSpreadsheet\Spreadsheet();
    $book->getActiveSheet()->fromArray([
        ['First Name', 'Last Name', 'Program'],
        ['Ana', 'Reyes', 'BSHM'],
    ]);
    $workbookPath = tempnam(sys_get_temp_dir(), 'workbook-with-image-').'.xlsx';
    (new PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($workbookPath);
    $book->disconnectWorksheets();

    $imagePath = tempnam(sys_get_temp_dir(), 'uploaded-image-').'.png';
    $image = imagecreatetruecolor(2, 2);
    imagepng($image, $imagePath);
    imagedestroy($image);

    $files = [
        new Illuminate\Http\UploadedFile($workbookPath, 'students.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        new Illuminate\Http\UploadedFile($imagePath, 'classroom.png', 'image/png', null, true),
    ];

    $processed = app(App\Services\Ai\AiAttachmentProcessor::class)->process($files, 'Analyze both files.', false);

    expect($processed['attachments'])->toHaveCount(1)
        ->and($processed['enrichedPrompt'])->toContain('Ana')
        ->and($processed['enrichedPrompt'])->toContain('Reyes')
        ->and($processed['enrichedPrompt'])->toContain('[Attached Image: classroom.png');
});

it('extracts text from PDFs for image-only provider fallback', function (): void {
    $stream = 'BT /F1 18 Tf 72 720 Td (Culinary Arts Curriculum Overview) Tj ET';
    $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>\nendobj\n4 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n5 0 obj\n<< /Length ".mb_strlen($stream)." >>\nstream\n{$stream}\nendstream\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF";
    $path = tempnam(sys_get_temp_dir(), 'curriculum-pdf-').'.pdf';
    file_put_contents($path, $pdf);
    $file = new Illuminate\Http\UploadedFile($path, 'curriculum.pdf', 'application/pdf', null, true);

    $processed = app(App\Services\Ai\AiAttachmentProcessor::class)->process([$file], 'Summarize curriculum.', false);

    expect($processed['attachments'])->toBeEmpty()
        ->and($processed['enrichedPrompt'])->toContain('Culinary Arts Curriculum Overview');
});

it('extracts text from DOCX attachments instead of relying only on provider document support', function (): void {
    $archive = new ZipArchive;
    $path = tempnam(sys_get_temp_dir(), 'curriculum-docx-').'.docx';
    $archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $archive->addFromString('word/document.xml', '<w:document xmlns:w="urn:w"><w:body><w:p><w:r><w:t>Culinary Arts Curriculum</w:t></w:r></w:p><w:p><w:r><w:t>HPC 1 Food Service</w:t></w:r></w:p></w:body></w:document>');
    $archive->close();

    $file = new Illuminate\Http\UploadedFile($path, 'curriculum.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', null, true);
    $processed = app(App\Services\Ai\AiAttachmentProcessor::class)->process([$file], 'Analyze this curriculum.', false);

    expect($processed['attachments'])->toBeEmpty()
        ->and($processed['enrichedPrompt'])->toContain('Culinary Arts Curriculum')
        ->and($processed['enrichedPrompt'])->toContain('HPC 1 Food Service');
});

it('returns spreadsheet content for every sheet within the text extraction row limit', function (): void {
    $book = new PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet1 = $book->getActiveSheet();
    $sheet1->setTitle('Sheet One');
    $sheet1->fromArray([['Header'], ['first-sheet-row']]);
    $sheet2 = $book->createSheet();
    $sheet2->setTitle('Sheet Two');
    $sheet2->fromArray([['Header'], ['second-sheet-row']]);

    $path = tempnam(sys_get_temp_dir(), 'multiple-sheet-limit-').'.xlsx';
    (new PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
    $book->disconnectWorksheets();
    $file = new Illuminate\Http\UploadedFile($path, 'multi.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    $processor = app(App\Services\Ai\AiAttachmentProcessor::class);

    $processed = $processor->process([$file], 'Analyze both sheets.', false);

    expect($processed['enrichedPrompt'])->toContain('first-sheet-row')
        ->and($processed['enrichedPrompt'])->toContain('second-sheet-row')
        ->and($processed['attachments'])->toBeEmpty();
});

it('does not pass spreadsheet Document attachments to image-only providers', function (): void {
    $book = new PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $book->getActiveSheet();
    $sheet->fromArray([['Student Number', 'Student Name'], ['2026-001', 'Ana Reyes']]);
    $path = tempnam(sys_get_temp_dir(), 'provider-attachments-').'.xlsx';
    (new PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
    $book->disconnectWorksheets();

    $file = new Illuminate\Http\UploadedFile($path, 'students.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    $processed = app(App\Services\Ai\AiAttachmentProcessor::class)->process([$file], 'Please import these students.', false);

    expect($processed['attachments'])->toBeEmpty()
        ->and($processed['enrichedPrompt'])->toContain('2026-001')
        ->and($processed['enrichedPrompt'])->toContain('Ana Reyes');
});

it('extracts headerless schedule-style spreadsheets without dropping their first data row', function (): void {
    $book = new PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $book->getActiveSheet();
    $sheet->fromArray([
        ['MASTER SCHEDULE'],
        ['Course Code'],
        ['BSHM 1A'],
        ['1ST SEMESTER'],
        ['HPC 1'],
        ['Monday'],
        ['08:00 - 10:00'],
        ['Kitchen Lab 1'],
    ]);
    $path = tempnam(sys_get_temp_dir(), 'headerless-schedule-').'.xlsx';
    (new PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
    $book->disconnectWorksheets();

    $file = new Illuminate\Http\UploadedFile($path, 'schedule.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    $processed = app(App\Services\Ai\AiAttachmentProcessor::class)->process([$file], 'Explain this schedule.', false);

    expect($processed['enrichedPrompt'])->toContain('HPC 1')
        ->and($processed['enrichedPrompt'])->toContain('Monday')
        ->and($processed['enrichedPrompt'])->toContain('08:00 - 10:00')
        ->and($processed['enrichedPrompt'])->toContain('Kitchen Lab 1');
});

it('searches students case-insensitively and supports batch name queries', function (): void {
    $course = App\Models\Course::factory()->create(['title' => 'BSBA Financial Management', 'code' => 'BSBA']);
    $s1 = App\Models\Student::factory()->create([
        'first_name' => 'Renelyn',
        'last_name' => 'Bunalan',
        'email' => 'renelyn.bunalan@example.com',
        'course_id' => $course->id,
    ]);
    $s2 = App\Models\Student::factory()->create([
        'first_name' => 'Audrey Irish',
        'last_name' => 'Fermante',
        'email' => 'audrey.fermante@example.com',
        'course_id' => $course->id,
    ]);

    $tool = new App\Ai\Tools\SearchStudentsTool;

    // The directory is permission-gated, so the caller must be authorized.
    $admin = User::factory()->create();
    Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'ViewAny:Student', 'guard_name' => 'web']);
    $admin->givePermissionTo('ViewAny:Student');
    Illuminate\Support\Facades\Auth::login($admin);

    // 1. Case-insensitive single query
    $res1 = json_decode((string) $tool->handle(new Laravel\Ai\Tools\Request(['query' => 'BUNALAN'])), true);
    expect($res1['count'])->toBe(1)
        ->and($res1['students'][0]['email'])->toBe('renelyn.bunalan@example.com');

    // 2. Formatted name: "LAST, FIRST M."
    $res2 = json_decode((string) $tool->handle(new Laravel\Ai\Tools\Request(['query' => 'FERMANTE, AUDREY IRISH G.'])), true);
    expect($res2['count'])->toBe(1)
        ->and($res2['students'][0]['email'])->toBe('audrey.fermante@example.com');

    // 3. Batch queries array
    $batch = json_decode((string) $tool->handle(new Laravel\Ai\Tools\Request([
        'queries' => [
            '1 BUNALAN, RENELYN O.',
            '2 FERMANTE, AUDREY IRISH G.',
            '3 NONEXISTENT, PERSON X.',
        ],
    ])), true);

    expect($batch['count'])->toBe(3)
        ->and($batch['found_count'])->toBe(2)
        ->and($batch['students'][0]['found'])->toBeTrue()
        ->and($batch['students'][0]['email'])->toBe('renelyn.bunalan@example.com')
        ->and($batch['students'][1]['found'])->toBeTrue()
        ->and($batch['students'][1]['email'])->toBe('audrey.fermante@example.com')
        ->and($batch['students'][2]['found'])->toBeFalse();

    // 4. Multiline text query
    $multiline = json_decode((string) $tool->handle(new Laravel\Ai\Tools\Request([
        'query' => "1\tBUNALAN, RENELYN O.\n2\tFERMANTE, AUDREY IRISH G.",
    ])), true);

    expect($multiline['count'])->toBe(2)
        ->and($multiline['found_count'])->toBe(2)
        ->and($multiline['students'][0]['email'])->toBe('renelyn.bunalan@example.com');

    // 5. Do not fall back to surname-only when a different given name was provided
    $mismatchedGivenName = json_decode((string) $tool->handle(new Laravel\Ai\Tools\Request([
        'query' => 'BUNALAN, UNKNOWNNAME X.',
    ])), true);
    expect($mismatchedGivenName['count'])->toBe(0);

    $batchMismatched = json_decode((string) $tool->handle(new Laravel\Ai\Tools\Request([
        'queries' => ['BUNALAN, UNKNOWNNAME X.'],
    ])), true);
    expect($batchMismatched['found_count'])->toBe(0)
        ->and($batchMismatched['students'][0]['found'])->toBeFalse()
        ->and($batchMismatched['students'][0]['email'])->toBeNull();

    // 6. Explicitly rejects batches exceeding 150 names
    $oversized = array_fill(0, 151, 'BUNALAN, RENELYN O.');
    $oversizedRes = json_decode((string) $tool->handle(new Laravel\Ai\Tools\Request([
        'queries' => $oversized,
    ])), true);
    expect($oversizedRes['error'] ?? false)->toBeTrue()
        ->and($oversizedRes['count'])->toBe(151)
        ->and($oversizedRes['limit'])->toBe(150);
});

it('synchronizes auto_approve parameter in administrator AI chat session', function (): void {
    App\Ai\Agents\AdminExecutiveAgent::fake([
        'Confirmed.',
        'Confirmed.',
        'Confirmed.',
    ]);

    $admin = User::factory()->create(['role' => UserRole::Admin]);

    // Default config disables auto_approve even when requested
    config(['ai.mcp.allow_non_destructive_auto_approve' => false]);
    $this->actingAs($admin)
        ->post(portalUrlForAdministrators('/administrators/ai/chat'), [
            'agent' => 'admin_executive',
            'message' => 'Check enrollment records',
            'auto_approve' => true,
        ])
        ->assertOk();

    expect(session('ai_auto_approve_actions'))->toBeFalse();

    // When explicitly enabled in config, send auto_approve = true
    config(['ai.mcp.allow_non_destructive_auto_approve' => true]);
    $this->actingAs($admin)
        ->post(portalUrlForAdministrators('/administrators/ai/chat'), [
            'agent' => 'admin_executive',
            'message' => 'Check enrollment records',
            'auto_approve' => true,
        ])
        ->assertOk();

    expect(session('ai_auto_approve_actions'))->toBeTrue();

    // Send auto_approve = false - session must flip to false
    $this->actingAs($admin)
        ->post(portalUrlForAdministrators('/administrators/ai/chat'), [
            'agent' => 'admin_executive',
            'message' => 'Check enrollment records again',
            'auto_approve' => false,
        ])
        ->assertOk();

    expect(session('ai_auto_approve_actions'))->toBeFalse();
});

it('automatically creates official enrollment for applicant using current academic settings in EnrollStudentSubjectTool', function (): void {
    $school = App\Models\School::factory()->create(['is_active' => true]);
    app(App\Services\TenantContext::class)->setCurrentSchool($school);

    foreach (['Create:StudentEnrollment', 'Update:StudentEnrollment'] as $perm) {
        Spatie\Permission\Models\Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
    }
    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    $admin->givePermissionTo(['Create:StudentEnrollment', 'Update:StudentEnrollment']);

    $course = App\Models\Course::factory()->create(['school_id' => $school->id]);
    $subject = App\Models\Subject::factory()->create([
        'school_id' => $school->id,
        'course_id' => $course->id,
        'code' => 'TEST101',
        'units' => 3,
    ]);

    $student = App\Models\Student::factory()->create([
        'school_id' => $school->id,
        'course_id' => $course->id,
        'student_id' => '20260999',
        'status' => 'applicant',
        'academic_year' => 1,
    ]);

    // Refuses to silently auto-create an enrollment without explicit opt-in
    App\Mcp\Servers\KoAkademyServer::actingAs($admin)
        ->tool(App\Mcp\Tools\EnrollStudentSubjectTool::class, [
            'student_id' => (string) $student->student_id,
            'subject_code' => 'TEST101',
            'idempotency_key' => 'auto-enroll-applicant-denied',
        ])
        ->assertHasErrors(['create_enrollment_if_missing']);

    // Call tool acting as authorized admin with explicit auto-create flag
    $response = App\Mcp\Servers\KoAkademyServer::actingAs($admin)
        ->tool(App\Mcp\Tools\EnrollStudentSubjectTool::class, [
            'student_id' => (string) $student->student_id,
            'subject_code' => 'TEST101',
            'create_enrollment_if_missing' => true,
            'idempotency_key' => 'auto-enroll-applicant-1',
        ]);

    $response->assertOk();

    // Verify enrollment was created with student primary key
    $enrollment = App\Models\StudentEnrollment::query()->where('student_id', $student->id)->first();
    expect($enrollment)->not->toBeNull()
        ->and($enrollment->student_id)->toBe($student->id)
        ->and($enrollment->course_id)->toBe($course->id)
        ->and($enrollment->status)->toBe('enrolled');

    // Verify student relationship works
    expect($enrollment->student->id)->toBe($student->id);

    // Verify student status was updated from applicant to enrolled
    expect($student->fresh()->status)->toBe(App\Enums\StudentStatus::Enrolled);

    // Verify subject enrollment was registered
    $subjectEnrollment = App\Models\SubjectEnrollment::query()
        ->where('enrollment_id', $enrollment->id)
        ->where('subject_id', $subject->id)
        ->first();
    expect($subjectEnrollment)->not->toBeNull()
        ->and($subjectEnrollment->subject->units)->toBe(3);
});
