<?php

declare(strict_types=1);

use App\Features\Toggles\OnlineCollegeEnrollment;
use App\Features\Toggles\OnlineTesdaEnrollment;
use App\Models\Course;
use App\Models\Department;
use App\Models\EnrollmentDiscount;
use App\Models\Event;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Laravel\Pennant\Feature;
use Modules\Announcement\Models\Announcement;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Cache::forget('general_settings_id');
    Feature::purge(OnlineCollegeEnrollment::class);
    Feature::purge(OnlineTesdaEnrollment::class);
});

afterEach(function (): void {
    Cache::forget('general_settings_id');
    Feature::purge(OnlineCollegeEnrollment::class);
    Feature::purge(OnlineTesdaEnrollment::class);
});

it('returns live public enrollment status with open courses, discounts, and SHS custom inquiry flag', function (): void {
    $school = School::query()->firstOrCreate(
        ['code' => 'DCCP'],
        ['name' => 'Data Center College of The Philippines', 'is_active' => true]
    );

    $itDept = Department::query()->firstOrCreate(
        ['school_id' => $school->id, 'code' => 'CCS'],
        ['name' => 'College of Computer Studies', 'is_active' => true]
    );

    $bsit = Course::query()->create([
        'school_id' => $school->id,
        'department_id' => $itDept->id,
        'code' => 'BSIT',
        'title' => 'Bachelor of Science in Information Technology',
        'curriculum_kind' => 'program',
        'units' => 24,
        'lec_per_unit' => '550.00',
        'lab_per_unit' => '750.00',
        'miscelaneous' => '125.75',
        'ched_tuition_per_unit' => '550.00',
        'year_level' => 1,
        'semester' => 1,
        'is_active' => true,
    ]);

    Course::query()->create([
        'school_id' => $school->id,
        'department_id' => $itDept->id,
        'code' => 'BSCS',
        'title' => 'Bachelor of Science in Computer Science',
        'curriculum_kind' => 'program',
        'units' => 24,
        'year_level' => 1,
        'semester' => 1,
        'is_active' => true,
    ]);

    EnrollmentDiscount::query()->create([
        'name' => 'Academic Honor Discount',
        'normalized_name' => 'academic honor discount',
        'percentage' => 25,
    ]);

    $settings = GeneralSetting::query()->firstOrCreate(['site_name' => 'DCCP']);
    $settings->update([
        'online_enrollment_enabled' => true,
        'school_portal_maintenance' => false,
        'school_portal_url' => 'https://portal.dccp.edu.ph',
        'semester' => 1,
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'enrollment_courses' => [$bsit->id],
        'more_configs' => [
            'api_management' => [
                'public_api_enabled' => true,
                'public_settings_enabled' => true,
            ],
        ],
    ]);

    Feature::for(null)->activate(OnlineCollegeEnrollment::class);
    Feature::for(null)->deactivate(OnlineTesdaEnrollment::class);
    Cache::forget('general_settings_id');

    $response = $this->getJson('/api/v1/public/enrollment-status');

    $response->assertOk()
        ->assertJsonPath('data.online_enrollment_enabled', true)
        ->assertJsonPath('data.college_enrollment_enabled', true)
        ->assertJsonPath('data.tesda_enrollment_enabled', false)
        ->assertJsonPath('data.shs_online_enrollment_enabled', false)
        ->assertJsonPath('data.shs_enrollment_mode', 'custom_inquiry')
        ->assertJsonPath('data.open_course_codes', ['BSIT'])
        ->assertJsonCount(1, 'data.open_courses')
        ->assertJsonPath('data.open_courses.0.code', 'BSIT')
        ->assertJsonPath('data.open_courses.0.miscellaneous_fee', 125.75);

    expect(collect($response->json('data.discounts'))->contains(
        fn (array $discount): bool => $discount['name'] === 'Academic Honor Discount' && $discount['percentage'] === 25
    ))->toBeTrue();
});

it('returns only public guest-visible website announcements and excludes authenticated-only or inactive notices', function (): void {
    $settings = GeneralSetting::query()->firstOrCreate(['site_name' => 'DCCP']);
    $settings->update([
        'more_configs' => [
            'api_management' => [
                'public_api_enabled' => true,
            ],
        ],
    ]);
    Cache::forget('general_settings_id');

    $admin = User::factory()->create(['role' => 'admin']);

    Announcement::factory()->create([
        'title' => 'Website Enrollment Banner',
        'content' => 'BSIT and BSBA enrollment is now open.',
        'type' => 'enrollment',
        'priority' => 'high',
        'status' => 'published',
        'is_global' => true,
        'is_active' => true,
        'visibility_scope' => 'global',
        'display_locations' => ['website'],
        'display_mode' => 'banner',
        'link' => '/apply',
        'action_label' => 'Enroll Now',
        'created_by' => $admin->id,
    ]);

    Announcement::factory()->create([
        'title' => 'Internal Faculty Only Notice',
        'content' => 'Grade encoding opens Friday.',
        'status' => 'published',
        'is_global' => true,
        'is_active' => true,
        'visibility_scope' => 'authenticated_only',
        'display_locations' => ['website'],
        'created_by' => $admin->id,
    ]);

    Announcement::factory()->create([
        'title' => 'Portal Login Only Notice',
        'content' => 'Reset your password on first login.',
        'status' => 'published',
        'is_global' => true,
        'is_active' => true,
        'visibility_scope' => 'global',
        'display_locations' => ['login'],
        'created_by' => $admin->id,
    ]);

    $response = $this->getJson('/api/v1/public/announcements?location=website');

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.title', 'Website Enrollment Banner')
        ->assertJsonPath('data.0.action_label', 'Enroll Now');
});

it('returns only active upcoming public events', function (): void {
    $settings = GeneralSetting::query()->firstOrCreate(['site_name' => 'DCCP']);
    $settings->update([
        'more_configs' => [
            'api_management' => [
                'public_api_enabled' => true,
            ],
        ],
    ]);
    Cache::forget('general_settings_id');

    $admin = User::factory()->create(['role' => 'admin']);

    Event::query()->create([
        'title' => 'DCCP Campus Open House',
        'description' => 'Tour the Baguio City campus and meet faculty.',
        'type' => 'academic_calendar',
        'category' => 'academic',
        'location' => 'Main Campus, Upper Bonifacio St.',
        'start_datetime' => now()->addDays(5),
        'end_datetime' => now()->addDays(5)->addHours(4),
        'is_all_day' => false,
        'requires_rsvp' => true,
        'max_attendees' => 100,
        'status' => 'active',
        'visibility' => 'public',
        'created_by' => $admin->id,
    ]);

    Event::query()->create([
        'title' => 'Private Board Meeting',
        'description' => 'Internal only.',
        'type' => 'other',
        'category' => 'administrative',
        'start_datetime' => now()->addDays(3),
        'end_datetime' => now()->addDays(3)->addHours(2),
        'status' => 'active',
        'visibility' => 'private',
        'created_by' => $admin->id,
    ]);

    Event::query()->create([
        'title' => 'Past Orientation',
        'description' => 'Already ended.',
        'type' => 'academic_calendar',
        'category' => 'academic',
        'start_datetime' => now()->subDays(10),
        'end_datetime' => now()->subDays(10)->addHours(2),
        'status' => 'active',
        'visibility' => 'public',
        'created_by' => $admin->id,
    ]);

    $response = $this->getJson('/api/v1/public/events');

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.title', 'DCCP Campus Open House')
        ->assertJsonPath('data.0.available_spots', 100)
        ->assertJsonPath('data.0.has_available_spots', true);
});

it('returns 404 for public website bridge endpoints when public api is disabled', function (): void {
    $settings = GeneralSetting::query()->firstOrCreate(['site_name' => 'DCCP']);
    $settings->update([
        'more_configs' => [
            'api_management' => [
                'public_api_enabled' => false,
            ],
        ],
    ]);
    Cache::forget('general_settings_id');

    $this->getJson('/api/v1/public/enrollment-status')->assertNotFound();
    $this->getJson('/api/v1/public/announcements')->assertNotFound();
    $this->getJson('/api/v1/public/events')->assertNotFound();
});

it('preselects student type and course on the enrollment page via query params', function (): void {
    $this->withoutVite();
    config(['inertia.testing.ensure_pages_exist' => false]);

    $school = School::query()->firstOrCreate(
        ['code' => 'DCCP'],
        ['name' => 'Data Center College of The Philippines', 'is_active' => true]
    );

    $itDept = Department::query()->firstOrCreate(
        ['school_id' => $school->id, 'code' => 'CCS'],
        ['name' => 'College of Computer Studies', 'is_active' => true]
    );

    $bsit = Course::query()->create([
        'school_id' => $school->id,
        'department_id' => $itDept->id,
        'code' => 'BSIT',
        'title' => 'Bachelor of Science in Information Technology',
        'curriculum_kind' => 'program',
        'units' => 24,
        'year_level' => 1,
        'semester' => 1,
        'is_active' => true,
    ]);

    Feature::for(null)->activate(OnlineCollegeEnrollment::class);
    Feature::for(null)->activate(OnlineTesdaEnrollment::class);

    $portalHost = (string) config('app.portal_host', 'localhost');
    $response = $this->get("http://{$portalHost}/enrollment?type=college&course=BSIT");

    $response->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('enrollment/index')
            ->where('initial_selection.student_type', 'college')
            ->where('initial_selection.course_id', (string) $bsit->id)
            ->where('initial_selection.course_code', 'BSIT')
            ->where('initial_selection.course_title', 'Bachelor of Science in Information Technology')
            ->where('initial_selection.department', 'CCS')
        );

    // Also verifies matching by normalized program title when course code isn't supplied
    $titleResponse = $this->get("http://{$portalHost}/enrollment?program=".urlencode('Bachelor of Science in Information Technology (BSIT)'));

    $titleResponse->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('enrollment/index')
            ->where('initial_selection.student_type', 'college')
            ->where('initial_selection.course_id', (string) $bsit->id)
            ->where('initial_selection.course_code', 'BSIT')
        );
});

it('preselects a course when deep-linked by normalized program title', function (): void {
    $this->withoutVite();
    config(['inertia.testing.ensure_pages_exist' => false]);

    $school = School::query()->firstOrCreate(
        ['code' => 'DCCP'],
        ['name' => 'Data Center College of The Philippines', 'is_active' => true]
    );

    $itDept = Department::query()->firstOrCreate(
        ['school_id' => $school->id, 'code' => 'CCS'],
        ['name' => 'College of Computer Studies', 'is_active' => true]
    );

    $act = Course::query()->create([
        'school_id' => $school->id,
        'department_id' => $itDept->id,
        'code' => 'ACT',
        'title' => 'Associate in Computer Technology',
        'curriculum_kind' => 'program',
        'units' => 24,
        'year_level' => 1,
        'semester' => 1,
        'is_active' => true,
    ]);

    Feature::for(null)->activate(OnlineCollegeEnrollment::class);
    Feature::for(null)->activate(OnlineTesdaEnrollment::class);

    $portalHost = (string) config('app.portal_host', 'localhost');
    $response = $this->get("http://{$portalHost}/enrollment?type=college&program=".urlencode('Associate in Computer Technology'));

    $response->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('enrollment/index')
            ->where('initial_selection.student_type', 'college')
            ->where('initial_selection.course_id', (string) $act->id)
            ->where('initial_selection.course_code', 'ACT')
            ->where('initial_selection.department', 'CCS')
        );
});

it('allows administrators to target the school website location when creating announcements', function (): void {
    $role = Role::query()->firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    Permission::findOrCreate('Create:Announcement', 'web');
    $role->givePermissionTo('Create:Announcement');

    $admin = User::factory()->create(['role' => 'admin']);
    $admin->assignRole($role);

    $response = $this->actingAs($admin)->post(route('administrators.announcements.store'), [
        'title' => 'Website Advisory',
        'content' => 'Enrollment desk open Saturday.',
        'type' => 'enrollment',
        'priority' => 'high',
        'display_mode' => 'banner',
        'display_locations' => ['website'],
        'is_active' => true,
    ]);

    $response->assertRedirect();

    $announcement = Announcement::query()->where('title', 'Website Advisory')->first();
    expect($announcement)->not->toBeNull()
        ->and($announcement->display_locations)->toBe(['website']);
});
