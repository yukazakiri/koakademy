<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\Classes;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\School;
use App\Models\User;
use App\Services\GeneralSettingsService;
use Laravel\Sanctum\Sanctum;

it('filters class pages, schedule slots and room counts to the selected academic term', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    Sanctum::actingAs($admin, ['mobile:read', 'mobile:write']);
    $settings = app(GeneralSettingsService::class);
    expect($settings->updateUserSchoolYear(2026))->toBeTrue()
        ->and($settings->updateUserSemester(2))->toBeTrue();

    $room = Room::query()->create([
        'school_id' => $school->id, 'name' => 'Test Lab', 'capacity' => 30, 'is_active' => true,
    ]);

    $createClass = function (string $code, string $year, int $semester) use ($school, $room): array {
        $class = Classes::query()->create([
            'subject_code' => $code, 'section' => 'A', 'school_id' => $school->id,
            'school_year' => $year, 'semester' => $semester, 'room_id' => $room->id,
        ]);
        $slot = Schedule::query()->create([
            'class_id' => $class->id, 'room_id' => $room->id, 'day_of_week' => 'Monday',
            'start_time' => '09:00', 'end_time' => '10:00', 'delivery_mode' => 'face_to_face',
            'status' => 'published',
        ]);

        return [$class, $slot];
    };

    [$active, $slot] = $createClass('TERM-FIX-ACTIVE', '2026-2027', 2);
    [$spaced] = $createClass('TERM-FIX-SPACED', '2026 - 2027', 2);
    [$oldYear] = $createClass('TERM-FIX-OLDYEAR', '2025 - 2026', 2);
    $createClass('TERM-FIX-OLDSEM', '2026 - 2027', 1);

    $this->getJson('/api/v1/admin/classes?q=TERM-FIX')
        ->assertOk()->assertJsonPath('meta.total', 4);

    $classes = $this->getJson('/api/v1/admin/classes?term=current&q=TERM-FIX')
        ->assertOk()->assertJsonPath('meta.term_scope', 'current')->assertJsonPath('meta.total', 2);
    expect(collect($classes->json('data'))->pluck('id')->sort()->values()->all())
        ->toBe(collect([(string) $active->id, (string) $spaced->id])->sort()->values()->all());

    $this->getJson("/api/v1/admin/records/room-schedules?term=current&room_id={$room->id}")
        ->assertOk()->assertJsonPath('data.term_scope', 'current')->assertJsonCount(2, 'data.schedules')
        ->assertJsonPath('data.rooms.0.slots_count', 2);

    $this->patchJson("/api/v1/admin/records/schedules/{$slot->id}", [
        'day_of_week' => 'Wednesday', 'start_time' => '13:15', 'end_time' => '14:15',
        'room_id' => $room->id, 'delivery_mode' => 'face_to_face',
    ])->assertOk()->assertJsonPath('data.id', (string) $slot->id);

    $this->getJson("/api/v1/admin/records/classes/{$active->id}")
        ->assertOk()->assertJsonPath('data.schedules.0.id', (string) $slot->id)
        ->assertJsonPath('data.schedules.0.day', 'Wednesday')
        ->assertJsonPath('data.schedules.0.start_time_24', '13:15')
        ->assertJsonPath('data.schedules.0.end_time_24', '14:15')
        ->assertJsonPath('data.schedules.0.room_id', (string) $room->id)
        ->assertJsonPath('data.schedules.0.delivery_mode_raw', 'face_to_face')
        ->assertJsonPath('data.schedules.0.status', 'published');

    expect($settings->updateUserSchoolYear(2025))->toBeTrue();
    $this->getJson('/api/v1/admin/classes?term=current&q=TERM-FIX')
        ->assertOk()->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', (string) $oldYear->id);
});
