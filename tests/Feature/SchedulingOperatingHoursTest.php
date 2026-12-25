<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\Classes;
use App\Models\GeneralSetting;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\Subject;
use App\Models\User;
use App\Services\GeneralSettingsService;
use App\Services\Scheduling\ScheduleConflictService;
use App\Support\ScheduleDelivery;

it('expands heatmap utilization and peak stats to include early, late, and non-default operating hours', function (): void {
    $settings = GeneralSetting::factory()->create([
        'more_configs' => [
            'scheduling' => [
                'operating_hours_start' => '08:00',
                'operating_hours_end' => '18:00',
            ],
        ],
    ]);
    app(GeneralSettingsService::class)->replaceGlobalSettings($settings);

    $room = Room::factory()->create(['is_active' => true, 'capacity' => 40]);
    $subject = Subject::factory()->create();
    $class = Classes::factory()->create(['subject_id' => $subject->id, 'room_id' => $room->id]);

    $early = Schedule::factory()->create([
        'class_id' => $class->id,
        'room_id' => $room->id,
        'day_of_week' => 'Monday',
        'start_time' => '05:30',
        'end_time' => '07:00',
    ]);
    $late = Schedule::factory()->create([
        'class_id' => $class->id,
        'room_id' => $room->id,
        'day_of_week' => 'Monday',
        'start_time' => '21:00',
        'end_time' => '23:00',
    ]);
    $class->setRelation('Schedule', collect([$early, $late]));

    $service = app(ScheduleConflictService::class);
    $summary = $service->computeUtilizationSummary(collect([$class]), collect([$room]), []);

    expect($summary['configured_start_hour'])->toBe(8)
        ->and($summary['configured_end_hour'])->toBe(18)
        ->and($summary['range_start_hour'])->toBe(5)
        ->and($summary['range_end_hour'])->toBe(23)
        ->and($summary['expanded_beyond_configured'])->toBeTrue()
        ->and($summary['is_partial_range'])->toBeFalse()
        ->and($summary['outside_range_sessions_count'])->toBe(0)
        ->and($summary['total_scheduled_sessions'])->toBe(2)
        ->and($summary['peak_hour'])->not->toBeNull()
        ->and(collect($summary['heatmap'])->firstWhere('hour', 5)['active_sessions'])->toBe(1)
        ->and(collect($summary['heatmap'])->firstWhere('hour', 22)['active_sessions'])->toBe(1);
});

it('labels partial-range utilization statistics when sessions partially overlap or fall outside requested bounds', function (): void {
    $roomA = Room::factory()->create(['is_active' => true, 'capacity' => 40]);
    $roomB = Room::factory()->create(['is_active' => true, 'capacity' => 40]);
    $subject = Subject::factory()->create();
    $class = Classes::factory()->create(['subject_id' => $subject->id, 'room_id' => $roomA->id]);

    $partial = Schedule::factory()->create([
        'class_id' => $class->id,
        'room_id' => $roomA->id,
        'day_of_week' => 'Tuesday',
        'start_time' => '06:30',
        'end_time' => '08:00',
    ]);
    $lateOutside = Schedule::factory()->create([
        'class_id' => $class->id,
        'room_id' => $roomB->id,
        'day_of_week' => 'Tuesday',
        'start_time' => '21:30',
        'end_time' => '23:00',
    ]);
    $class->setRelation('Schedule', collect([$partial, $lateOutside]));

    $summary = app(ScheduleConflictService::class)->computeUtilizationSummary(
        collect([$class]),
        collect([$roomA, $roomB]),
        [],
        startHour: 7,
        endHour: 21,
    );

    expect($summary['is_partial_range'])->toBeTrue()
        ->and($summary['outside_range_sessions_count'])->toBe(2)
        ->and($summary['partial_overlap_sessions_count'])->toBe(1)
        ->and($summary['stats_scope'])->toBe('partial_range:07:00–21:00')
        ->and($summary['stats_scope_label'])->toContain('Partial range')
        ->and($summary['average_room_utilization_pct'])->toBe(50)
        ->and($summary['peak_hour']['day'])->toBe('Tuesday')
        ->and($summary['peak_hour']['hour'])->toBe(7);
});

it('generates conflict resolution slot suggestions honoring non-default operating hours and non-30-minute start increments', function (): void {
    $room = Room::factory()->create(['is_active' => true, 'capacity' => 40]);
    $subject = Subject::factory()->create();
    $class = Classes::factory()->create(['subject_id' => $subject->id, 'room_id' => $room->id]);

    $target = Schedule::factory()->create([
        'class_id' => $class->id,
        'room_id' => $room->id,
        'day_of_week' => 'Monday',
        'start_time' => '06:15',
        'end_time' => '07:45',
    ]);
    $blocker = Schedule::factory()->create([
        'class_id' => $class->id,
        'room_id' => $room->id,
        'day_of_week' => 'Monday',
        'start_time' => '08:00',
        'end_time' => '21:00',
    ]);
    $class->setRelation('Schedule', collect([$target, $blocker]));

    $policy = ScheduleDelivery::sanitizePolicy([
        'operating_hours_start' => '05:00',
        'operating_hours_end' => '23:30',
        'allow_sunday_scheduling' => false,
    ]);

    $suggestions = app(ScheduleConflictService::class)->suggestResolutions(
        $target,
        collect([$class]),
        collect([$room]),
        $policy,
    );

    $starts = collect($suggestions['available_slots'])->pluck('start_time')->all();
    expect($suggestions['available_slots'])->not->toBeEmpty()
        ->and(collect($starts)->contains(fn (string $t): bool => $t < '07:00' || $t >= '21:00'))->toBeTrue();
    expect(collect($suggestions['available_slots'])->contains(fn (array $slot): bool => str_ends_with($slot['start_time'], ':15') || str_ends_with($slot['start_time'], ':45')))->toBeTrue();
});

it('persists non-default institution operating hours via scheduling policy endpoint', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    GeneralSetting::factory()->create(['school_starting_date' => '2026-06-01', 'school_ending_date' => '2027-03-31', 'semester' => 1]);

    $this->actingAs($admin)
        ->patchJson(portalUrlForAdministrators('/administrators/scheduling-analytics/policy'), [
            'operating_hours_start' => '05:30',
            'operating_hours_end' => '23:30',
        ])
        ->assertOk()
        ->assertJsonPath('scheduling_policy.operating_hours_start', '05:30')
        ->assertJsonPath('scheduling_policy.operating_hours_end', '23:30')
        ->assertJsonPath('utilization.configured_start_hour', 5)
        ->assertJsonPath('utilization.configured_end_hour', 24);
});
