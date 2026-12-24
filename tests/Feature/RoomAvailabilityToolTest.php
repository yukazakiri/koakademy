<?php

declare(strict_types=1);

use App\Ai\Tools\QueryTimetableScheduleTool;
use App\Enums\UserRole;
use App\Models\Classes;
use App\Models\GeneralSetting;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\School;
use App\Models\User;
use Laravel\Ai\Tools\Request;

beforeEach(function (): void {
    $this->school = School::factory()->create(['is_active' => true]);
    $this->settings = GeneralSetting::factory()->create([
        'school_id' => $this->school->id,
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
        'more_configs' => [],
    ]);
    $this->admin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => $this->school->id,
    ]);
    $this->room = Room::create([
        'name' => 'Room 301',
        'is_active' => true,
        'school_id' => $this->school->id,
    ]);
    $this->actingAs($this->admin);
});

it('calculates real free intervals for empty, overlapping, adjacent, and fully booked days and discloses partial availability', function (): void {
    $class = Classes::factory()->create([
        'school_id' => $this->school->id,
        'school_year' => '2026-2027',
        'semester' => 1,
        'room_id' => $this->room->id,
    ]);

    // Overlapping + adjacent bookings on Tuesday: 09:00-11:00, 10:00-12:00, 12:00-14:00 => 09:00-14:00
    Schedule::create(['class_id' => $class->id, 'room_id' => $this->room->id, 'day_of_week' => 'Tuesday', 'start_time' => '09:00:00', 'end_time' => '11:00:00', 'delivery_mode' => Classes::DELIVERY_FACE_TO_FACE]);
    Schedule::create(['class_id' => $class->id, 'room_id' => $this->room->id, 'day_of_week' => 'Tuesday', 'start_time' => '10:00:00', 'end_time' => '12:00:00', 'delivery_mode' => Classes::DELIVERY_FACE_TO_FACE]);
    Schedule::create(['class_id' => $class->id, 'room_id' => $this->room->id, 'day_of_week' => 'Tuesday', 'start_time' => '12:00:00', 'end_time' => '14:00:00', 'delivery_mode' => Classes::DELIVERY_FACE_TO_FACE]);

    // Full-day booking on Wednesday: 07:00-20:00
    Schedule::create(['class_id' => $class->id, 'room_id' => $this->room->id, 'day_of_week' => 'Wednesday', 'start_time' => '07:00:00', 'end_time' => '20:00:00', 'delivery_mode' => Classes::DELIVERY_FACE_TO_FACE]);

    // Online booking on Thursday does NOT occupy physical room
    Schedule::create(['class_id' => $class->id, 'room_id' => null, 'day_of_week' => 'Thursday', 'start_time' => '09:00:00', 'end_time' => '12:00:00', 'delivery_mode' => Classes::DELIVERY_ONLINE]);

    $result = json_decode((string) (new QueryTimetableScheduleTool)->handle(new Request([
        'target_type' => 'room',
        'identifier' => 'Room 301',
        'school_year' => '2026-2027',
        'semester' => 1,
        'check_availability' => true,
    ])), true);

    $room = $result['rooms'][0];

    expect($result['timezone'])->toBe(config('app.timezone'))
        ->and($result['academic_period'])->toBe('SY 2026-2027 - Semester 1')
        ->and($room['availability_status'])->toBe('partial')
        ->and($room['operating_hours']['configured'])->toBeFalse()
        ->and($room['booking_sources_checked'])->toBe(['class_schedules (delivery_mode=face_to_face)'])
        ->and($room['booking_sources_not_tracked'])->toBe(['non_class_reservations'])
        ->and($room['available_windows']['Monday'])->toBe(['07:00 AM - 08:00 PM'])
        ->and($room['available_windows']['Tuesday'])->toBe(['07:00 AM - 09:00 AM', '02:00 PM - 08:00 PM'])
        ->and($room['available_windows']['Wednesday'])->toBe([])
        ->and($room['available_windows']['Thursday'])->toBe(['07:00 AM - 08:00 PM'])
        ->and($room['excluded_days'])->toBe(['Sunday']);
});

it('honors custom school operating hours and includes Sunday when enabled or explicitly queried', function (): void {
    $this->settings->update([
        'more_configs' => [
            'scheduling' => [
                'allow_sunday_scheduling' => true,
                'operating_hours_start' => '08:00',
                'operating_hours_end' => '17:00',
            ],
        ],
    ]);
    app(App\Services\GeneralSettingsService::class)::flushGlobalSetting();

    $class = Classes::factory()->create([
        'school_id' => $this->school->id,
        'school_year' => '2026-2027',
        'semester' => 1,
        'room_id' => $this->room->id,
    ]);
    Schedule::create(['class_id' => $class->id, 'room_id' => $this->room->id, 'day_of_week' => 'Sunday', 'start_time' => '10:00:00', 'end_time' => '12:00:00', 'delivery_mode' => Classes::DELIVERY_FACE_TO_FACE]);

    $allDays = json_decode((string) (new QueryTimetableScheduleTool)->handle(new Request([
        'target_type' => 'room',
        'identifier' => 'Room 301',
        'school_year' => '2026-2027',
        'semester' => 1,
        'check_availability' => true,
    ])), true);

    $room = $allDays['rooms'][0];
    expect($room['operating_hours']['configured'])->toBeTrue()
        ->and($room['operating_hours']['start'])->toBe('08:00')
        ->and($room['operating_hours']['end'])->toBe('17:00')
        ->and($room['days_checked'])->toContain('Sunday')
        ->and($room['excluded_days'])->toBe([])
        ->and($room['available_windows']['Sunday'])->toBe(['08:00 AM - 10:00 AM', '12:00 PM - 05:00 PM']);

    // Inactive room never reports open booking windows.
    $this->room->update(['is_active' => false]);
    $inactive = json_decode((string) (new QueryTimetableScheduleTool)->handle(new Request([
        'target_type' => 'room',
        'identifier' => 'Room 301',
        'day_of_week' => 'Sunday',
        'school_year' => '2026-2027',
        'semester' => 1,
        'check_availability' => true,
    ])), true);

    expect($inactive['rooms'][0]['availability_status'])->toBe('inactive')
        ->and($inactive['rooms'][0]['available_windows']['Sunday'])->toBe([]);
});

it('expands unconfigured display bounds when a booking falls outside 07:00-20:00', function (): void {
    $class = Classes::factory()->create([
        'school_id' => $this->school->id,
        'school_year' => '2026-2027',
        'semester' => 1,
        'room_id' => $this->room->id,
    ]);
    Schedule::create(['class_id' => $class->id, 'room_id' => $this->room->id, 'day_of_week' => 'Friday', 'start_time' => '06:00:00', 'end_time' => '08:00:00', 'delivery_mode' => Classes::DELIVERY_FACE_TO_FACE]);
    Schedule::create(['class_id' => $class->id, 'room_id' => $this->room->id, 'day_of_week' => 'Friday', 'start_time' => '19:30:00', 'end_time' => '21:30:00', 'delivery_mode' => Classes::DELIVERY_FACE_TO_FACE]);

    $result = json_decode((string) (new QueryTimetableScheduleTool)->handle(new Request([
        'target_type' => 'room',
        'identifier' => 'Room 301',
        'day_of_week' => 'Friday',
        'school_year' => '2026-2027',
        'semester' => 1,
        'check_availability' => true,
    ])), true);

    $room = $result['rooms'][0];
    expect($room['operating_hours']['start'])->toBe('06:00')
        ->and($room['operating_hours']['end'])->toBe('21:30')
        ->and($room['available_windows']['Friday'])->toBe(['08:00 AM - 07:30 PM']);
});
