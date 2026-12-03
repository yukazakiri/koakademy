<?php

declare(strict_types=1);

use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\GeneralSetting;
use App\Models\MobileDeviceToken;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\School;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function makeTestFcmServiceAccountJson(string $projectId = 'koakademy-test-fcm'): string
{
    $options = [
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ];

    $resource = @openssl_pkey_new($options);
    $tempConf = null;

    if ($resource === false) {
        $candidates = array_filter([
            getenv('OPENSSL_CONF') ?: null,
            dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'extras'.DIRECTORY_SEPARATOR.'ssl'.DIRECTORY_SEPARATOR.'openssl.cnf',
            dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'openssl.cnf',
        ]);

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                $options['config'] = $candidate;
                break;
            }
        }

        if (! isset($options['config'])) {
            $tempConf = tempnam(sys_get_temp_dir(), 'ko_openssl_');
            if ($tempConf !== false) {
                file_put_contents($tempConf, "[req]\ndistinguished_name=dn\n[dn]\n");
                $options['config'] = $tempConf;
            }
        }

        $resource = openssl_pkey_new($options);
    }

    $privateKeyPem = '';
    openssl_pkey_export($resource, $privateKeyPem, null, $options);

    if (is_string($tempConf) && is_file($tempConf)) {
        @unlink($tempConf);
    }

    return (string) json_encode([
        'type' => 'service_account',
        'project_id' => $projectId,
        'client_email' => "fcm-sender@{$projectId}.iam.gserviceaccount.com",
        'private_key' => $privateKeyPem,
        'token_uri' => 'https://oauth2.googleapis.com/token',
    ]);
}

it('registers, updates, and unregisters mobile FCM device tokens cleanly', function (): void {
    $school = School::factory()->create();
    $studentUser = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);

    $fcmToken = str_repeat('fcm_tok_', 10);

    $this->actingAs($studentUser, 'sanctum')
        ->postJson('/api/v1/notifications/devices', [
            'token' => $fcmToken,
            'platform' => 'android',
            'app_id' => 'ph.edu.mycampus.portal',
            'device_name' => 'Pixel 10a',
            'timezone' => 'Asia/Manila',
            'class_reminders_enabled' => true,
            'reminder_minutes_before' => 15,
        ])
        ->assertOk()
        ->assertJsonPath('data.platform', 'android')
        ->assertJsonPath('data.class_reminders_enabled', true);

    expect(MobileDeviceToken::query()->where('user_id', $studentUser->id)->count())->toBe(1);

    // Updating the same token refreshes preferences without creating duplicates
    $this->actingAs($studentUser, 'sanctum')
        ->postJson('/api/v1/notifications/devices', [
            'token' => $fcmToken,
            'class_reminders_enabled' => false,
            'reminder_minutes_before' => 30,
        ])
        ->assertOk()
        ->assertJsonPath('data.class_reminders_enabled', false)
        ->assertJsonPath('data.reminder_minutes_before', 30);

    expect(MobileDeviceToken::query()->where('user_id', $studentUser->id)->count())->toBe(1);

    // Unregistering on sign-out deletes the token
    $this->actingAs($studentUser, 'sanctum')
        ->deleteJson('/api/v1/notifications/devices', [
            'token' => $fcmToken,
        ])
        ->assertOk()
        ->assertJsonPath('deleted', true);

    expect(MobileDeviceToken::query()->where('user_id', $studentUser->id)->count())->toBe(0);
});

it('automatically sends daily morning briefings and 15-minute pre-class reminders via Notification Center and FCM', function (): void {
    Cache::flush();

    $school = School::factory()->create();
    GeneralSetting::firstOrCreateGlobal([
        'site_name' => 'KoAkademy',
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
    ]);

    $studentUser = User::factory()->create([
        'email' => 'reminder.student@school.edu',
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);

    $course = Course::query()->create([
        'school_id' => $school->id,
        'code' => 'BSCS',
        'title' => 'BS Computer Science',
        'department' => 'CCS',
        'units' => 150,
        'year_level' => 4,
        'semester' => 1,
        'is_active' => true,
    ]);

    $student = Student::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'user_id' => $studentUser->id,
        'student_id' => '2026-5501',
        'first_name' => 'Ada',
        'last_name' => 'Santos',
        'birth_date' => '2005-04-12',
        'gender' => 'Female',
        'status' => StudentStatus::Enrolled->value,
        'email' => 'reminder.student@school.edu',
        'course_id' => $course->id,
        'academic_year' => 2,
    ]);

    $subject = Subject::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'classification' => 'internal',
        'code' => 'CS 204',
        'title' => 'Data Structures & Algorithms',
        'units' => 3,
        'lecture' => 2,
        'laboratory' => 1,
        'course_id' => $course->id,
        'academic_year' => 2,
        'semester' => 1,
    ]);

    $room = Room::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'name' => 'CS Lab 301',
        'class_code' => 'CS301',
        'building' => 'Science Wing',
        'capacity' => 40,
        'is_active' => true,
    ]);

    $class = Classes::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'subject_id' => $subject->id,
        'subject_code' => 'CS 204',
        'section' => 'BSCS-2A',
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'room_id' => $room->id,
        'maximum_slots' => 40,
    ]);

    ClassEnrollment::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'class_id' => $class->id,
        'student_id' => $student->id,
        'enrollment_status' => ClassEnrollment::STATUS_ENROLLED,
    ]);

    // Thursday 9:00 AM – 10:30 AM (2026-12-03 is a Thursday)
    Schedule::query()->create([
        'class_id' => $class->id,
        'subject_id' => $subject->id,
        'room_id' => $room->id,
        'day_of_week' => 'Thursday',
        'start_time' => '09:00:00',
        'end_time' => '10:30:00',
        'delivery_mode' => 'face_to_face',
        'status' => 'active',
    ]);

    // Cancelled class on same day should be ignored
    Schedule::query()->create([
        'class_id' => $class->id,
        'subject_id' => $subject->id,
        'room_id' => $room->id,
        'day_of_week' => 'Thursday',
        'start_time' => '11:00:00',
        'end_time' => '12:00:00',
        'delivery_mode' => 'face_to_face',
        'status' => 'cancelled',
    ]);

    $fcmToken = str_repeat('valid_fcm_token_', 4);
    MobileDeviceToken::query()->create([
        'user_id' => $studentUser->id,
        'school_id' => $school->id,
        'token_hash' => MobileDeviceToken::hashToken($fcmToken),
        'token' => $fcmToken,
        'platform' => 'android',
        'class_reminders_enabled' => true,
        'reminder_minutes_before' => 15,
    ]);

    config()->set('mobile.fcm.enabled', true);
    config()->set('mobile.fcm.project_id', 'koakademy-test-fcm');
    config()->set('mobile.fcm.service_account_json', makeTestFcmServiceAccountJson('koakademy-test-fcm'));

    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'fake-google-oauth-access-token',
            'expires_in' => 3600,
        ], 200),
        'https://fcm.googleapis.com/v1/projects/koakademy-test-fcm/messages:send' => Http::response([
            'name' => 'projects/koakademy-test-fcm/messages/0:12345',
        ], 200),
    ]);

    // 1. Morning briefing at 07:05 AM
    $this->artisan('students:send-class-reminders', ['--now' => '2026-12-03 07:05'])
        ->assertSuccessful();

    expect($studentUser->notifications()->count())->toBe(1);
    $morningNotif = $studentUser->notifications()->first();
    expect($morningNotif->data['title'] ?? '')->toContain('1 class today')
        ->and($morningNotif->data['message'] ?? '')->toContain('CS 204')
        ->and($morningNotif->data['message'] ?? '')->toContain('CS Lab 301');

    // Running again at 07:10 AM deduplicates and sends 0 additional notifications
    $this->artisan('students:send-class-reminders', ['--now' => '2026-12-03 07:10'])
        ->assertSuccessful();
    expect($studentUser->notifications()->count())->toBe(1);

    // 2. Pre-class 15-minute reminder at 08:45 AM for the 09:00 AM class
    $this->artisan('students:send-class-reminders', ['--now' => '2026-12-03 08:45'])
        ->assertSuccessful();

    expect($studentUser->notifications()->count())->toBe(2);
    $upcomingNotif = $studentUser->notifications()->where('id', '!=', $morningNotif->id)->first();
    expect($upcomingNotif->data['title'] ?? '')->toContain('Class in 15 min')
        ->and($upcomingNotif->data['title'] ?? '')->toContain('CS 204');

    // Verify FCM HTTP v1 endpoint was called twice (morning + 15-min countdown)
    Http::assertSentCount(3); // 1 OAuth2 token + 2 FCM sends
});
