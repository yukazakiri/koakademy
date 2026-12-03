<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\Classes;
use App\Models\Faculty;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\School;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

it('lists room and subject schedules and allows editing schedules with room conflict detection', function (): void {
    $school = School::query()->firstOrCreate(
        ['code' => 'TEST'],
        ['name' => 'Test Campus', 'is_active' => true],
    );

    $admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $school->id,
    ]);

    $roomA = Room::query()->create([
        'school_id' => $school->id,
        'name' => 'CS Lab 501',
        'building' => 'Innovation Wing',
        'type' => 'Computer Lab',
        'capacity' => 40,
        'is_active' => true,
    ]);

    $roomB = Room::query()->create([
        'school_id' => $school->id,
        'name' => 'Eng Hall 209',
        'building' => 'Engineering Wing',
        'type' => 'Lecture Hall',
        'capacity' => 50,
        'is_active' => true,
    ]);

    $classA = Classes::query()->create([
        'school_id' => $school->id,
        'subject_code' => 'CS 301',
        'section' => 'BSCS-3A',
        'school_year' => '2026-2027',
        'semester' => 1,
        'room_id' => $roomA->id,
        'delivery_mode' => Classes::DELIVERY_FACE_TO_FACE,
        'maximum_slots' => 40,
    ]);

    $classB = Classes::query()->create([
        'school_id' => $school->id,
        'subject_code' => 'IT 205',
        'section' => 'BSIT-2B',
        'school_year' => '2026-2027',
        'semester' => 1,
        'room_id' => $roomB->id,
        'delivery_mode' => Classes::DELIVERY_FACE_TO_FACE,
        'maximum_slots' => 45,
    ]);

    $schedA = Schedule::query()->create([
        'class_id' => $classA->id,
        'room_id' => $roomA->id,
        'day_of_week' => 'Monday',
        'start_time' => '09:00',
        'end_time' => '10:30',
        'delivery_mode' => Classes::DELIVERY_FACE_TO_FACE,
        'status' => 'active',
    ]);

    $schedB = Schedule::query()->create([
        'class_id' => $classB->id,
        'room_id' => $roomB->id,
        'day_of_week' => 'Tuesday',
        'start_time' => '13:00',
        'end_time' => '14:30',
        'delivery_mode' => Classes::DELIVERY_FACE_TO_FACE,
        'status' => 'active',
    ]);

    Sanctum::actingAs($admin, ['*']);

    // 1. Fetch room-schedules filtered by Room A
    $roomRes = $this->getJson("/api/v1/admin/records/room-schedules?room_id={$roomA->id}");
    $roomRes->assertOk()
        ->assertJsonStructure(['data' => ['rooms', 'schedules']])
        ->assertJsonPath('data.schedules.0.subject_code', 'CS 301')
        ->assertJsonPath('data.schedules.0.room_name', 'CS Lab 501');

    // 2. Search by subject code
    $subRes = $this->getJson('/api/v1/admin/records/room-schedules?q=IT%20205');
    $subRes->assertOk()
        ->assertJsonPath('data.schedules.0.subject_code', 'IT 205')
        ->assertJsonPath('data.schedules.0.room_name', 'Eng Hall 209');

    // 3. Conflict detection: moving schedB onto Room A Monday 09:30-11:00 overlaps schedA (09:00-10:30)
    $conflictRes = $this->patchJson("/api/v1/admin/records/schedules/{$schedB->id}", [
        'day_of_week' => 'Monday',
        'start_time' => '09:30',
        'end_time' => '11:00',
        'room_id' => $roomA->id,
        'delivery_mode' => 'face_to_face',
    ]);
    $conflictRes->assertStatus(409)
        ->assertJsonPath('code', 'SCHEDULE_CONFLICT');

    // 4. Clean edit to a non-overlapping slot on Room A
    $okRes = $this->patchJson("/api/v1/admin/records/schedules/{$schedB->id}", [
        'day_of_week' => 'Monday',
        'start_time' => '11:00',
        'end_time' => '12:30',
        'room_id' => $roomA->id,
        'delivery_mode' => 'face_to_face',
    ]);
    $okRes->assertOk()
        ->assertJsonPath('data.day', 'Monday')
        ->assertJsonPath('data.start_time_24', '11:00')
        ->assertJsonPath('data.end_time_24', '12:30')
        ->assertJsonPath('data.room_id', (string) $roomA->id)
        ->assertJsonPath('data.room_name', 'CS Lab 501');

    // 5. Switch to online clears room_id
    $onlineRes = $this->patchJson("/api/v1/admin/records/schedules/{$schedA->id}", [
        'day_of_week' => 'Wednesday',
        'start_time' => '14:00',
        'end_time' => '15:30',
        'room_id' => $roomA->id,
        'delivery_mode' => 'online_synchronous',
    ]);
    $onlineRes->assertOk()
        ->assertJsonPath('data.day', 'Wednesday')
        ->assertJsonPath('data.room_id', '')
        ->assertJsonPath('data.room_name', 'Online')
        ->assertJsonPath('data.delivery_mode_raw', 'online_synchronous');

    // 6. Room slots_count excludes online slots (Room A still has schedB = 1 slot; Room B = 0)
    $afterOnline = $this->getJson('/api/v1/admin/records/room-schedules')->assertOk();
    $roomSummaryMap = collect($afterOnline->json('data.rooms'))->keyBy('id');
    expect($roomSummaryMap->get((string) $roomA->id)['slots_count'])->toBe(1)
        ->and($roomSummaryMap->get((string) $roomB->id)['slots_count'])->toBe(0);
});

it('detects faculty conflicts, supports force override, creates and soft-deletes schedule slots, and enforces admin role', function (): void {
    $school = School::query()->firstOrCreate(
        ['code' => 'TEST'],
        ['name' => 'Test Campus', 'is_active' => true],
    );

    $admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $school->id,
    ]);

    $student = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);

    $faculty = Faculty::factory()->create([
        'first_name' => 'Elena',
        'last_name' => 'Navarro',
    ]);

    $roomA = Room::query()->create([
        'school_id' => $school->id,
        'name' => 'Lab 101',
        'building' => 'North Wing',
        'type' => 'Computer Lab',
        'capacity' => 35,
        'is_active' => true,
    ]);

    $roomB = Room::query()->create([
        'school_id' => $school->id,
        'name' => 'Room 202',
        'building' => 'South Wing',
        'type' => 'Lecture Room',
        'capacity' => 40,
        'is_active' => true,
    ]);

    $class1 = Classes::query()->create([
        'school_id' => $school->id,
        'subject_code' => 'CS 401',
        'section' => 'BSCS-4A',
        'faculty_id' => $faculty->id,
        'school_year' => '2026-2027',
        'semester' => 1,
        'room_id' => $roomA->id,
        'delivery_mode' => Classes::DELIVERY_FACE_TO_FACE,
        'maximum_slots' => 35,
    ]);

    $class2 = Classes::query()->create([
        'school_id' => $school->id,
        'subject_code' => 'CS 402',
        'section' => 'BSCS-4B',
        'faculty_id' => $faculty->id,
        'school_year' => '2026-2027',
        'semester' => 1,
        'room_id' => $roomB->id,
        'delivery_mode' => Classes::DELIVERY_FACE_TO_FACE,
        'maximum_slots' => 40,
    ]);

    // Non-admin must be forbidden
    Sanctum::actingAs($student, ['*']);
    $this->postJson('/api/v1/admin/records/schedules', [
        'class_id' => $class1->id,
        'day_of_week' => 'Thursday',
        'start_time' => '09:00',
        'end_time' => '10:30',
        'room_id' => $roomA->id,
    ])->assertForbidden();

    Sanctum::actingAs($admin, ['*']);

    // 1. Create schedule slot for class1 in roomA on Thursday 09:00-10:30
    $created1 = $this->postJson('/api/v1/admin/records/schedules', [
        'class_id' => $class1->id,
        'day_of_week' => 'Thursday',
        'start_time' => '09:00',
        'end_time' => '10:30',
        'room_id' => $roomA->id,
        'delivery_mode' => 'face_to_face',
    ]);
    $created1->assertCreated()
        ->assertJsonPath('data.subject_code', 'CS 401')
        ->assertJsonPath('data.faculty_id', (string) $faculty->id)
        ->assertJsonPath('data.room_id', (string) $roomA->id);

    $slot1Id = (int) $created1->json('data.id');

    // 2. Creating overlapping slot for class2 in DIFFERENT roomB triggers faculty conflict (409)
    $facultyConflict = $this->postJson('/api/v1/admin/records/schedules', [
        'class_id' => $class2->id,
        'day_of_week' => 'Thursday',
        'start_time' => '09:30',
        'end_time' => '11:00',
        'room_id' => $roomB->id,
        'delivery_mode' => 'face_to_face',
    ]);
    $facultyConflict->assertStatus(409)
        ->assertJsonPath('code', 'SCHEDULE_CONFLICT')
        ->assertJsonPath('conflict_type', 'faculty');

    // 3. Force override allows creation even with faculty conflict
    $forced = $this->postJson('/api/v1/admin/records/schedules', [
        'class_id' => $class2->id,
        'day_of_week' => 'Thursday',
        'start_time' => '09:30',
        'end_time' => '11:00',
        'room_id' => $roomB->id,
        'delivery_mode' => 'face_to_face',
        'status' => 'rescheduled',
        'force' => true,
    ]);
    $forced->assertCreated()
        ->assertJsonPath('data.status', 'rescheduled');
    $slot2Id = (int) $forced->json('data.id');

    // 4. Marking slot1 as cancelled frees the room & faculty slot for updates
    $this->patchJson("/api/v1/admin/records/schedules/{$slot1Id}", [
        'day_of_week' => 'Thursday',
        'start_time' => '09:00',
        'end_time' => '10:30',
        'room_id' => $roomA->id,
        'delivery_mode' => 'face_to_face',
        'status' => 'cancelled',
    ])->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    // 5. Moving slot2 into roomA at 09:00-10:30 now succeeds because slot1 is cancelled
    $this->patchJson("/api/v1/admin/records/schedules/{$slot2Id}", [
        'day_of_week' => 'Thursday',
        'start_time' => '09:00',
        'end_time' => '10:30',
        'room_id' => $roomA->id,
        'delivery_mode' => 'face_to_face',
        'status' => 'active',
    ])->assertOk()
        ->assertJsonPath('data.room_id', (string) $roomA->id)
        ->assertJsonPath('data.status', 'active');

    // 6. Soft-delete slot2
    $this->deleteJson("/api/v1/admin/records/schedules/{$slot2Id}")
        ->assertOk()
        ->assertJsonPath('data.deleted', true);

    $this->assertSoftDeleted('schedule', ['id' => $slot2Id]);
});
