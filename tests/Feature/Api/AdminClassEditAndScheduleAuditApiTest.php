<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\Classes;
use App\Models\ClassScheduleChange;
use App\Models\Course;
use App\Models\Faculty;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\School;
use App\Models\ShsStrand;
use App\Models\ShsTrack;
use App\Models\StrandSubject;
use App\Models\Subject;
use App\Models\User;
use App\Services\Scheduling\SchedulingService;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Support\ActivityLogStatus;

beforeEach(function (): void {
    config(['activitylog.enabled' => true]);
    app(ActivityLogStatus::class)->enable();
});

it('serves class form options and updates college programs, subjects, and SHS track/strand with audit logs', function (): void {
    $school = School::query()->firstOrCreate(
        ['code' => 'TEST'],
        ['name' => 'Test Campus', 'is_active' => true],
    );

    $admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $school->id,
    ]);

    $faculty = Faculty::factory()->create([
        'school_id' => $school->id,
        'first_name' => 'Rafael',
        'last_name' => 'Navarro',
    ]);

    $room = Room::query()->create([
        'school_id' => $school->id,
        'name' => 'Lab 204',
        'building' => 'IT Wing',
        'type' => 'Computer Lab',
        'capacity' => 40,
        'is_active' => true,
    ]);

    $bscs = Course::query()->create([
        'school_id' => $school->id,
        'code' => 'BSCS',
        'title' => 'Bachelor of Science in Computer Science',
        'curriculum_year' => '2024',
        'is_active' => true,
    ]);

    $bsit = Course::query()->create([
        'school_id' => $school->id,
        'code' => 'BSIT',
        'title' => 'Bachelor of Science in Information Technology',
        'curriculum_year' => '2024',
        'is_active' => true,
    ]);

    $cs301 = Subject::factory()->for($bscs)->create([
        'school_id' => $school->id,
        'code' => 'CS 301',
        'title' => 'Software Engineering',
        'units' => 3,
        'academic_year' => 3,
        'semester' => 1,
    ]);

    $it301 = Subject::factory()->for($bsit)->create([
        'school_id' => $school->id,
        'code' => 'IT 301',
        'title' => 'Systems Integration',
        'units' => 3,
        'academic_year' => 3,
        'semester' => 1,
    ]);

    $track = ShsTrack::query()->create(['track_name' => 'Academic Track']);
    $strand = ShsStrand::query()->create(['track_id' => $track->id, 'strand_name' => 'STEM']);
    StrandSubject::query()->create([
        'strand_id' => $strand->id,
        'code' => 'STEM-111',
        'title' => 'Pre-Calculus',
        'grade_year' => 11,
        'semester' => 1,
    ]);

    $class = Classes::query()->create([
        'school_id' => $school->id,
        'classification' => 'college',
        'subject_code' => 'CS 101',
        'section' => 'A',
        'school_year' => '2026-2027',
        'semester' => '1',
        'maximum_slots' => 35,
        'delivery_mode' => Classes::DELIVERY_FACE_TO_FACE,
    ]);

    Sanctum::actingAs($admin, ['*']);

    // 1. Fetch class form options catalog
    $optsRes = $this->getJson('/api/v1/admin/records/classes-form-options')->assertOk();
    $optsRes->assertJsonStructure([
        'data' => ['courses', 'subjects', 'shs_tracks', 'shs_strands', 'shs_subjects'],
    ]);
    expect(collect($optsRes->json('data.courses'))->pluck('id'))->toContain($bscs->id, $bsit->id)
        ->and(collect($optsRes->json('data.subjects'))->pluck('id'))->toContain($cs301->id, $it301->id)
        ->and(collect($optsRes->json('data.shs_tracks'))->pluck('id'))->toContain($track->id)
        ->and(collect($optsRes->json('data.shs_strands'))->pluck('id'))->toContain($strand->id)
        ->and(collect($optsRes->json('data.shs_subjects'))->pluck('code'))->toContain('STEM-111');

    // 2. Reject subject that does not belong to selected programs
    $this->patchJson("/api/v1/admin/records/classes/{$class->id}", [
        'classification' => 'college',
        'course_codes' => [$bscs->id],
        'subject_ids' => [$it301->id],
        'section' => 'A',
        'maximum_slots' => 40,
    ])->assertStatus(422);

    // 3. Assign multiple programs and associated subjects; auto-generates subject_code and academic_year
    $updateRes = $this->patchJson("/api/v1/admin/records/classes/{$class->id}", [
        'classification' => 'college',
        'course_codes' => [$bscs->id, $bsit->id],
        'subject_ids' => [$cs301->id, $it301->id],
        'subject_code' => '',
        'faculty_id' => $faculty->id,
        'room_id' => $room->id,
        'delivery_mode' => 'face_to_face',
        'section' => 'BSCS-3A',
        'maximum_slots' => 42,
    ])->assertOk();

    $updateRes
        ->assertJsonPath('data.subject_code', 'CS 301, IT 301')
        ->assertJsonPath('data.section', 'BSCS-3A')
        ->assertJsonPath('data.academic_year', '3')
        ->assertJsonPath('data.faculty_id', (string) $faculty->id)
        ->assertJsonPath('data.room_id', (string) $room->id)
        ->assertJsonPath('data.course_codes', [$bscs->id, $bsit->id])
        ->assertJsonPath('data.subject_ids', [$cs301->id, $it301->id])
        ->assertJsonPath('data.subject_id', $cs301->id);

    // Verify class update was audited in activity_log with course_codes & subject_ids changes
    $classActivity = Activity::query()
        ->where('log_name', 'classes')
        ->where('subject_type', Classes::class)
        ->where('subject_id', $class->id)
        ->where('event', 'updated')
        ->latest('id')
        ->first();

    expect($classActivity)->not->toBeNull()
        ->and($classActivity->causer_id)->toBe($admin->id)
        ->and($classActivity->attribute_changes->get('attributes')['course_codes'] ?? null)->toBe([$bscs->id, $bsit->id])
        ->and($classActivity->attribute_changes->get('attributes')['subject_ids'] ?? null)->toBe([$cs301->id, $it301->id]);

    // 4. Switch to SHS track/strand/subject and verify College curriculum fields are cleared
    $shsRes = $this->patchJson("/api/v1/admin/records/classes/{$class->id}", [
        'classification' => 'shs',
        'shs_track_id' => $track->id,
        'shs_strand_id' => $strand->id,
        'subject_code' => 'STEM-111',
        'grade_level' => 'Grade 11',
        'section' => 'STEM-11A',
        'maximum_slots' => 38,
    ])->assertOk();

    $shsRes
        ->assertJsonPath('data.classification', 'shs')
        ->assertJsonPath('data.shs_track_id', $track->id)
        ->assertJsonPath('data.shs_strand_id', $strand->id)
        ->assertJsonPath('data.subject_code', 'STEM-111')
        ->assertJsonPath('data.course_codes', [])
        ->assertJsonPath('data.subject_ids', []);
});

it('audits every class schedule create, update, delete, sync, and publish in activity_log and class_schedule_changes', function (): void {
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
        'name' => 'Room 301',
        'building' => 'Main Building',
        'type' => 'Classroom',
        'capacity' => 40,
        'is_active' => true,
    ]);

    $roomB = Room::query()->create([
        'school_id' => $school->id,
        'name' => 'Room 302',
        'building' => 'Main Building',
        'type' => 'Classroom',
        'capacity' => 40,
        'is_active' => true,
    ]);

    $course = Course::query()->create([
        'school_id' => $school->id,
        'code' => 'BSCS',
        'title' => 'BS Computer Science',
        'curriculum_year' => '2024',
        'is_active' => true,
    ]);

    $subject = Subject::factory()->for($course)->create([
        'school_id' => $school->id,
        'code' => 'CS 401',
        'title' => 'Capstone Project',
        'units' => 3,
        'academic_year' => 4,
        'semester' => 1,
    ]);

    $class = Classes::query()->create([
        'school_id' => $school->id,
        'classification' => 'college',
        'course_codes' => [$course->id],
        'subject_id' => $subject->id,
        'subject_ids' => [$subject->id],
        'subject_code' => 'CS 401',
        'academic_year' => '4',
        'section' => 'BSCS-4A',
        'school_year' => '2026-2027',
        'semester' => '1',
        'room_id' => $roomA->id,
        'delivery_mode' => Classes::DELIVERY_FACE_TO_FACE,
        'maximum_slots' => 40,
    ]);

    Sanctum::actingAs($admin, ['*']);

    // 1. Add schedule via desktop API -> creates both Schedule activity_log + ClassScheduleChange
    $createRes = $this->postJson('/api/v1/admin/records/schedules', [
        'class_id' => $class->id,
        'day_of_week' => 'Monday',
        'start_time' => '09:00',
        'end_time' => '10:30',
        'room_id' => $roomA->id,
        'delivery_mode' => 'face_to_face',
        'status' => 'published',
    ])->assertCreated();

    $scheduleId = (int) $createRes->json('data.id');

    $createdLog = Activity::query()
        ->where('log_name', 'class_schedules')
        ->where('subject_type', Schedule::class)
        ->where('subject_id', $scheduleId)
        ->where('event', 'created')
        ->first();

    expect($createdLog)->not->toBeNull()
        ->and($createdLog->causer_id)->toBe($admin->id)
        ->and($createdLog->description)->toContain('CS 401');

    expect(ClassScheduleChange::query()->where('class_id', $class->id)->count())->toBe(1);

    // 2. Update schedule via desktop API -> logs old/new room & time + ClassScheduleChange
    $this->patchJson("/api/v1/admin/records/schedules/{$scheduleId}", [
        'day_of_week' => 'Wednesday',
        'start_time' => '13:00',
        'end_time' => '14:30',
        'room_id' => $roomB->id,
        'delivery_mode' => 'face_to_face',
        'status' => 'published',
    ])->assertOk();

    $updatedLog = Activity::query()
        ->where('log_name', 'class_schedules')
        ->where('subject_type', Schedule::class)
        ->where('subject_id', $scheduleId)
        ->where('event', 'updated')
        ->latest('id')
        ->first();

    expect($updatedLog)->not->toBeNull()
        ->and($updatedLog->causer_id)->toBe($admin->id)
        ->and($updatedLog->attribute_changes->get('old')['day_of_week'] ?? null)->toBe('Monday')
        ->and($updatedLog->attribute_changes->get('attributes')['day_of_week'] ?? null)->toBe('Wednesday')
        ->and($updatedLog->attribute_changes->get('attributes')['room_id'] ?? null)->toBe($roomB->id);

    expect(ClassScheduleChange::query()->where('class_id', $class->id)->count())->toBe(2);

    // 3. Delete schedule via desktop API -> logs deleted event + ClassScheduleChange
    $this->deleteJson("/api/v1/admin/records/schedules/{$scheduleId}")->assertOk();

    $deletedLog = Activity::query()
        ->where('log_name', 'class_schedules')
        ->where('subject_type', Schedule::class)
        ->where('subject_id', $scheduleId)
        ->where('event', 'deleted')
        ->first();

    expect($deletedLog)->not->toBeNull()
        ->and($deletedLog->causer_id)->toBe($admin->id);

    expect(ClassScheduleChange::query()->where('class_id', $class->id)->count())->toBe(3);

    // 4. SchedulingService draft publish + sync deletion also emit Schedule activity_log rows
    $scheduling = app(SchedulingService::class);
    $drafts = $scheduling->syncClassSchedules(
        $class,
        [[
            'day_of_week' => 'Friday',
            'start_time' => '08:00',
            'end_time' => '10:00',
            'room_id' => $roomA->id,
            'delivery_mode' => 'face_to_face',
        ]],
        $admin,
        scheduleStatus: 'draft',
    );
    $draftId = (int) $drafts->first()->id;

    $scheduling->publishDraftSchedules($class, $admin);
    $publishedLog = Activity::query()
        ->where('log_name', 'class_schedules')
        ->where('subject_type', Schedule::class)
        ->where('subject_id', $draftId)
        ->where('event', 'updated')
        ->latest('id')
        ->first();
    expect($publishedLog)->not->toBeNull()
        ->and($publishedLog->attribute_changes->get('old')['status'] ?? null)->toBe('draft')
        ->and($publishedLog->attribute_changes->get('attributes')['status'] ?? null)->toBe('published');

    $scheduling->syncClassSchedules($class, [], $admin);
    $syncDeletedLog = Activity::query()
        ->where('log_name', 'class_schedules')
        ->where('subject_type', Schedule::class)
        ->where('subject_id', $draftId)
        ->where('event', 'deleted')
        ->first();
    expect($syncDeletedLog)->not->toBeNull();

    // 5. Class detail API returns schedule_audit_history entries
    $detailRes = $this->getJson("/api/v1/admin/records/classes/{$class->id}")->assertOk();
    $history = $detailRes->json('data.schedule_audit_history');
    expect($history)->toBeArray()->not->toBeEmpty()
        ->and(collect($history)->pluck('source'))->toContain('schedule');

    // 6. Web Portal Audit Log page surfaces Schedule activities scoped to the school & links to the class
    $auditRes = $this->actingAs($admin)
        ->get(portalUrlForAdministrators('/administrators/audit-logs?log_name=class_schedules'))
        ->assertOk();
    $logsData = $auditRes->viewData('page')['props']['logs']['data'] ?? [];
    expect($logsData)->not->toBeEmpty()
        ->and(collect($logsData)->pluck('subject_type'))->toContain('Schedule')
        ->and(collect($logsData)->pluck('subject_url'))->toContain("/administrators/classes/{$class->id}");
});
