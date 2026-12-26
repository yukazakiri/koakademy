<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Features\Toggles\StudentInformationUpdates;
use App\Models\Department;
use App\Models\Faculty;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentContact;
use App\Models\StudentParentsInfo;
use App\Models\User;
use App\Notifications\VerifyEmailChangeNotification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ProfileApiTest extends TestCase
{
    public function test_profile_me_returns_legacy_department_string_without_department_id(): void
    {
        $user = User::factory()->create([
            'department_id' => null,
            'department' => 'Computing Sciences',
        ]);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/profile/me');

        $response->assertOk();
        $response->assertJsonPath('data.user.department', 'Computing Sciences');
        $this->assertIsString($response->json('data.user.department'));
    }

    public function test_profile_me_returns_legacy_department_string_with_department_id_present(): void
    {
        $school = School::factory()->create();
        $department = Department::factory()->forSchool($school)->create(['name' => 'College of Computing']);

        $user = User::factory()->create([
            'school_id' => $school->id,
            'department_id' => $department->id,
            'department' => 'Computing Sciences Legacy',
        ]);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/profile/me');

        $response->assertOk();
        $response->assertJsonPath('data.user.department', 'Computing Sciences Legacy');
        $this->assertIsString($response->json('data.user.department'));
    }

    public function test_put_profile_me_updates_user_and_syncs_linked_student_record(): void
    {
        Notification::fake();

        $school = School::factory()->create();
        $user = User::factory()->create([
            'name' => 'Elena Santos',
            'email' => 'elena.old@student.koakademy.edu',
            'role' => UserRole::Student,
            'school_id' => $school->id,
        ]);

        $student = Student::withoutSchoolScope()->create([
            'school_id' => $school->id,
            'institution_id' => $school->id,
            'user_id' => $user->id,
            'student_id' => '20261001',
            'first_name' => 'Elena',
            'last_name' => 'Santos',
            'birth_date' => '2004-05-15',
            'gender' => 'female',
            'status' => StudentStatus::Enrolled->value,
            'email' => 'elena.old@student.koakademy.edu',
            'academic_year' => 2,
        ]);

        Sanctum::actingAs($user, ['mobile:read', 'mobile:write']);

        $response = $this->putJson('/api/v1/profile/me', [
            'name' => 'Elena R. Santos',
            'email' => 'elena.new@student.koakademy.edu',
            'current_password' => 'password',
            'phone' => '+63 917 555 1234',
            'address' => '42 Katipunan Ave',
            'city' => 'Quezon City',
            'state' => 'Metro Manila',
            'country' => 'Philippines',
            'postal_code' => '1108',
            'bio' => 'Computer Science sophomore.',
            'website' => 'https://elena.example.edu',
            'role' => UserRole::SuperAdmin->value,
            'school_id' => 999999,
        ]);

        $response->assertOk()
            ->assertJsonPath('email_change_pending', true)
            ->assertJsonPath('data.user.name', 'Elena R. Santos')
            ->assertJsonPath('data.user.email', 'elena.old@student.koakademy.edu')
            ->assertJsonPath('data.user.pending_email_change.new_email', 'elena.new@student.koakademy.edu')
            ->assertJsonPath('data.user.phone', '+63 917 555 1234')
            ->assertJsonPath('data.user.city', 'Quezon City')
            ->assertJsonPath('data.user.postal_code', '1108')
            ->assertJsonPath('data.user.bio', 'Computer Science sophomore.')
            ->assertJsonPath('data.user.website', 'https://elena.example.edu')
            ->assertJsonPath('data.user.role', UserRole::Student->value)
            ->assertJsonPath('data.student.email', 'elena.old@student.koakademy.edu')
            ->assertJsonPath('data.student.phone', '+63 917 555 1234')
            ->assertJsonPath('data.student.address', '42 Katipunan Ave, Quezon City, Metro Manila, Philippines');

        $notification = Notification::sent(
            Notification::route('mail', 'elena.new@student.koakademy.edu'),
            VerifyEmailChangeNotification::class,
        )->first();
        $this->assertInstanceOf(VerifyEmailChangeNotification::class, $notification);

        $token = basename((string) parse_url($notification->confirmUrl, PHP_URL_PATH));
        $this->post(route('email-change.confirm', ['token' => $token]))->assertRedirect();

        $user->refresh();
        $student->refresh();

        $this->assertSame(UserRole::Student, $user->role);
        $this->assertSame($school->id, $user->school_id);
        $this->assertSame('elena.new@student.koakademy.edu', $user->email);
        $this->assertSame('elena.new@student.koakademy.edu', $student->email);
        $this->assertSame('+63 917 555 1234', $student->phone);
    }

    public function test_patch_profile_me_allows_partial_updates_and_enforces_write_ability_and_validation(): void
    {
        $existingOther = User::factory()->create([
            'email' => 'taken@koakademy.edu',
        ]);

        $user = User::factory()->create([
            'name' => 'Marisol Reyes',
            'email' => 'marisol@koakademy.edu',
            'role' => UserRole::Admin,
            'phone' => '+63 917 000 0001',
        ]);

        // Read-only token must be rejected on PUT/PATCH
        Sanctum::actingAs($user, ['mobile:read']);
        $this->putJson('/api/v1/profile/me', ['bio' => 'Blocked write'])->assertForbidden();

        // Write token succeeds with partial PATCH
        Sanctum::actingAs($user, ['mobile:read', 'mobile:write']);
        $this->patchJson('/api/v1/profile/me', [
            'bio' => 'University Registrar',
        ])
            ->assertOk()
            ->assertJsonPath('data.user.name', 'Marisol Reyes')
            ->assertJsonPath('data.user.email', 'marisol@koakademy.edu')
            ->assertJsonPath('data.user.phone', '+63 917 000 0001')
            ->assertJsonPath('data.user.bio', 'University Registrar');

        // Unsafe website URL must return 422 before any email-change check runs
        $this->putJson('/api/v1/profile/me', [
            'name' => 'Marisol Reyes',
            'email' => mb_strtoupper($existingOther->email),
            'current_password' => 'password',
            'website' => 'javascript:alert(1)',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['website']);

        // Duplicate email (case-insensitive) must return 422 after valid reauthentication
        $this->putJson('/api/v1/profile/me', [
            'name' => 'Marisol Reyes',
            'email' => mb_strtoupper($existingOther->email),
            'current_password' => 'password',
            'website' => 'https://marisol.example.edu',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        // Whitespace-only name must return 422
        $this->putJson('/api/v1/profile/me', [
            'name' => '   ',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);
    }

    public function test_put_profile_student_creates_and_updates_student_details_without_wiping_untouched_fields(): void
    {
        Feature::activateForEveryone(StudentInformationUpdates::class);

        $school = School::factory()->create();
        $user = User::factory()->create([
            'email' => 'student.edit@student.koakademy.edu',
            'role' => UserRole::Student,
            'school_id' => $school->id,
        ]);

        $existingContact = StudentContact::query()->create([
            'twitter' => '@elena_cs',
            'personal_contact' => '+63 917 111 2222',
        ]);
        $existingParent = StudentParentsInfo::query()->create([
            'father_name' => 'Roberto Santos',
            'father_occupation' => 'Engineer',
        ]);

        $student = Student::withoutSchoolScope()->create([
            'school_id' => $school->id,
            'institution_id' => $school->id,
            'user_id' => $user->id,
            'student_id' => '20261002',
            'first_name' => 'Ada',
            'last_name' => 'Santos',
            'birth_date' => '2005-08-14',
            'gender' => 'female',
            'status' => StudentStatus::Enrolled->value,
            'email' => $user->email,
            'academic_year' => 2,
            'student_contact_id' => $existingContact->id,
            'student_parent_info' => $existingParent->id,
        ]);

        Sanctum::actingAs($user, ['mobile:read', 'mobile:write']);

        // Exact flat JSON shape sent by KoAkademy Mobile (including capitalized Gender & numeric year)
        $response = $this->putJson('/api/v1/profile/student', [
            'birth_date' => '2005-08-14',
            'gender' => 'Female',
            'civil_status' => 'Single',
            'nationality' => 'Filipino',
            'religion' => 'Catholic',
            'emergency_contact_name' => 'Elena Santos',
            'emergency_contact_phone' => '+63 917 555 0198',
            'emergency_contact_relationship' => 'Mother',
            'personal_contact' => '+63 917 482 1034',
            'facebook' => 'fb.com/ada.santos',
            'father_name' => 'Roberto M. Santos',
            'mother_name' => 'Elena R. Santos',
            'senior_high_school' => 'QC Science High School',
            'senior_high_year_graduated' => 2024,
            'high_school' => 'QC High School',
            'high_school_year_graduated' => '2022',
            'elementary_school' => 'Ateneo Grade School',
            'elementary_year_graduated' => '2018',
        ]);

        $response->assertOk()
            ->assertJsonPath('message', 'Student profile updated successfully.')
            ->assertJsonPath('data.student.gender', 'female')
            ->assertJsonPath('data.student.civil_status', 'Single')
            ->assertJsonPath('data.student.nationality', 'Filipino')
            ->assertJsonPath('data.student.emergency_contact', '+63 917 555 0198')
            ->assertJsonPath('data.student.contacts.emergency_contact_name', 'Elena Santos')
            ->assertJsonPath('data.student.contacts.emergency_contact_phone', '+63 917 555 0198')
            ->assertJsonPath('data.student.contacts.emergency_contact_relationship', 'Mother')
            ->assertJsonPath('data.student.contacts.personal_contact', '+63 917 482 1034')
            ->assertJsonPath('data.student.contacts.facebook', 'fb.com/ada.santos')
            ->assertJsonPath('data.student.parents.father_name', 'Roberto M. Santos')
            ->assertJsonPath('data.student.parents.mother_name', 'Elena R. Santos')
            ->assertJsonPath('data.student.education.senior_high_school', 'QC Science High School')
            ->assertJsonPath('data.student.education.senior_high_year_graduated', '2024')
            ->assertJsonPath('data.student.education.high_school', 'QC High School')
            ->assertJsonPath('data.student.education.elementary_school', 'Ateneo Grade School');

        // Untouched web-only columns must remain intact
        $this->assertSame('@elena_cs', $existingContact->fresh()?->twitter);
        $this->assertSame('Engineer', $existingParent->fresh()?->father_occupation);
        $this->assertNotNull($student->fresh()?->student_education_id);

        // Nested payload format via PATCH also works
        $this->patchJson('/api/v1/profile/student', [
            'contacts' => [
                'emergency_contact_name' => 'Roberto Santos',
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.student.contacts.emergency_contact_name', 'Roberto Santos')
            ->assertJsonPath('data.student.contacts.emergency_contact_phone', '+63 917 555 0198');
    }

    public function test_put_profile_student_forbids_non_students_and_respects_feature_toggle(): void
    {
        $facultyUser = User::factory()->create([
            'role' => UserRole::Professor,
        ]);

        Sanctum::actingAs($facultyUser, ['mobile:read', 'mobile:write']);
        $this->putJson('/api/v1/profile/student', ['nationality' => 'Filipino'])->assertForbidden();

        $studentUser = User::factory()->create([
            'role' => UserRole::Student,
        ]);
        Feature::deactivateForEveryone(StudentInformationUpdates::class);
        Feature::for($studentUser)->deactivate(StudentInformationUpdates::class);

        Sanctum::actingAs($studentUser, ['mobile:read', 'mobile:write']);
        $this->putJson('/api/v1/profile/student', ['nationality' => 'Filipino'])->assertForbidden();

        // Restricted student dossier fields cannot bypass StudentInformationUpdates via /profile/me
        $this->putJson('/api/v1/profile/me', ['birth_date' => '2000-01-01'])->assertForbidden();
    }

    public function test_put_profile_faculty_updates_faculty_profile_and_syncs_user_email(): void
    {
        Notification::fake();

        $school = School::factory()->create();
        $facultyId = (string) Str::uuid();

        $faculty = Faculty::withoutSchoolScope()->create([
            'id' => $facultyId,
            'school_id' => $school->id,
            'faculty_id_number' => 'FAC-2026-01',
            'first_name' => 'Ramon',
            'last_name' => 'Bautista',
            'email' => 'ramon.old@koakademy.edu',
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);

        $user = User::factory()->create([
            'name' => 'Dr. Ramon Bautista',
            'email' => 'ramon.old@koakademy.edu',
            'role' => UserRole::Professor,
            'school_id' => $school->id,
            'record_id' => $facultyId,
        ]);

        Sanctum::actingAs($user, ['mobile:read', 'mobile:write']);

        $this->putJson('/api/v1/profile/faculty', [
            'email' => 'ramon.new@koakademy.edu',
            'current_password' => 'password',
            'phone_number' => '+63 918 320 4419',
            'office_hours' => 'Mon & Wed 1:00 PM - 4:00 PM',
            'biography' => 'Associate Professor of Computer Science.',
            'education' => 'Ph.D. in Computer Science',
            'gender' => 'Male',
            'position' => 'Dean',
        ])
            ->assertOk()
            ->assertJsonPath('email_change_pending', true)
            ->assertJsonPath('data.user.email', 'ramon.old@koakademy.edu')
            ->assertJsonPath('data.faculty.email', 'ramon.old@koakademy.edu')
            ->assertJsonPath('data.user.pending_email_change.new_email', 'ramon.new@koakademy.edu')
            ->assertJsonPath('data.faculty.phone_number', '+63 918 320 4419')
            ->assertJsonPath('data.faculty.office_hours', 'Mon & Wed 1:00 PM - 4:00 PM')
            ->assertJsonPath('data.faculty.biography', 'Associate Professor of Computer Science.')
            ->assertJsonPath('data.faculty.gender', 'male');

        $notification = Notification::sent(
            Notification::route('mail', 'ramon.new@koakademy.edu'),
            VerifyEmailChangeNotification::class,
        )->first();
        $this->assertInstanceOf(VerifyEmailChangeNotification::class, $notification);

        $token = basename((string) parse_url($notification->confirmUrl, PHP_URL_PATH));
        $this->post(route('email-change.confirm', ['token' => $token]))->assertRedirect();

        $this->assertSame('ramon.new@koakademy.edu', $user->fresh()?->email);
        $this->assertSame('ramon.new@koakademy.edu', $faculty->fresh()?->email);
        $this->assertSame('Ph.D. in Computer Science', $faculty->fresh()?->education);
        $this->assertNotSame('Dean', $faculty->fresh()?->position);

        // Non-faculty cannot access faculty profile update
        $studentUser = User::factory()->create(['role' => UserRole::Student]);
        Sanctum::actingAs($studentUser, ['mobile:read', 'mobile:write']);
        $this->putJson('/api/v1/profile/faculty', ['office_hours' => 'Never'])->assertForbidden();
    }

    public function test_faculty_profile_lookup_is_isolated_to_the_users_school(): void
    {
        $schoolA = School::factory()->create();
        $schoolB = School::factory()->create();

        $facultyInB = Faculty::withoutSchoolScope()->create([
            'id' => (string) Str::uuid(),
            'school_id' => $schoolB->id,
            'faculty_id_number' => 'FAC-B-01',
            'first_name' => 'Cross',
            'last_name' => 'Tenant',
            'email' => 'shared.faculty@koakademy.edu',
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);

        $userInA = User::factory()->create([
            'email' => 'shared.faculty@koakademy.edu',
            'role' => UserRole::Professor,
            'school_id' => $schoolA->id,
            'record_id' => null,
        ]);

        Sanctum::actingAs($userInA, ['mobile:read', 'mobile:write']);

        $this->getJson('/api/v1/profile/me')
            ->assertOk()
            ->assertJsonPath('data.faculty', null);

        $this->putJson('/api/v1/profile/faculty', [
            'biography' => 'Should not modify another school faculty record',
        ])->assertNotFound();

        $this->assertNull($facultyInB->fresh()?->biography);
    }

    public function test_post_and_delete_profile_avatar_manage_storage_and_sync_faculty_photo(): void
    {
        Storage::fake((string) config('filesystems.default', 'public'));

        $school = School::factory()->create();
        $facultyId = (string) Str::uuid();
        $faculty = Faculty::withoutSchoolScope()->create([
            'id' => $facultyId,
            'school_id' => $school->id,
            'faculty_id_number' => 'FAC-AVATAR-01',
            'first_name' => 'Clara',
            'last_name' => 'Mendoza',
            'email' => 'clara.avatar@koakademy.edu',
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);

        $user = User::factory()->create([
            'name' => 'Prof. Clara Mendoza',
            'email' => 'clara.avatar@koakademy.edu',
            'role' => UserRole::Professor,
            'school_id' => $school->id,
            'record_id' => $facultyId,
            'avatar_url' => null,
        ]);

        // Read-only token must be forbidden from uploading or deleting avatar
        Sanctum::actingAs($user, ['mobile:read']);
        $this->postJson('/api/v1/profile/avatar', [
            'avatar' => UploadedFile::fake()->image('blocked.jpg', 300, 300),
        ])->assertForbidden();
        $this->deleteJson('/api/v1/profile/avatar')->assertForbidden();

        // Write token can upload an avatar
        Sanctum::actingAs($user, ['mobile:read', 'mobile:write']);

        // Non-image upload is rejected with 422
        $this->postJson('/api/v1/profile/avatar', [
            'avatar' => UploadedFile::fake()->create('notes.pdf', 120, 'application/pdf'),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['avatar']);

        $firstUpload = $this->postJson('/api/v1/profile/avatar', [
            'avatar' => UploadedFile::fake()->image('portrait-1.jpg', 400, 400),
        ]);

        $firstUpload->assertOk()
            ->assertJsonPath('message', 'Profile photo updated successfully.');

        $firstUrl = (string) $firstUpload->json('avatar_url');
        $this->assertNotSame('', $firstUrl);
        $this->assertSame($firstUrl, $firstUpload->json('data.user.avatar_url'));
        $this->assertSame($firstUrl, $firstUpload->json('data.faculty.photo_url'));
        $this->assertSame($firstUrl, $faculty->fresh()?->photo_url);

        $firstFiles = Storage::files('avatars');
        $this->assertCount(1, $firstFiles);
        $firstStoredPath = $firstFiles[0];

        // Uploading a replacement cleans up the old avatar file
        $secondUpload = $this->postJson('/api/v1/profile/avatar', [
            'avatar' => UploadedFile::fake()->image('portrait-2.png', 512, 512),
        ]);

        $secondUpload->assertOk();
        $secondUrl = (string) $secondUpload->json('avatar_url');
        $this->assertNotSame($firstUrl, $secondUrl);

        $secondFiles = Storage::files('avatars');
        $this->assertCount(1, $secondFiles);
        $this->assertNotSame($firstStoredPath, $secondFiles[0]);
        $this->assertFalse(Storage::exists($firstStoredPath));

        // Deleting removes the stored file and clears both user and faculty photo_url
        $this->deleteJson('/api/v1/profile/avatar')
            ->assertOk()
            ->assertJsonPath('message', 'Profile photo removed successfully.')
            ->assertJsonPath('avatar_url', null)
            ->assertJsonPath('data.user.avatar_url', null)
            ->assertJsonPath('data.faculty.photo_url', null);

        $this->assertCount(0, Storage::files('avatars'));
        $this->assertNull($user->fresh()?->avatar_url);
        $this->assertNull($faculty->fresh()?->photo_url);
    }

    public function test_unlinked_user_cannot_claim_existing_unclaimed_student_email_and_email_change_revokes_peer_tokens(): void
    {
        Notification::fake();

        $school = School::factory()->create();
        Student::withoutSchoolScope()->create([
            'school_id' => $school->id,
            'institution_id' => $school->id,
            'user_id' => null,
            'student_id' => '20269991',
            'first_name' => 'Victim',
            'last_name' => 'Student',
            'birth_date' => '2004-04-04',
            'gender' => 'female',
            'status' => StudentStatus::Enrolled->value,
            'email' => 'victim.unclaimed@student.koakademy.edu',
            'academic_year' => 2,
        ]);

        $attacker = User::factory()->create([
            'name' => 'Unlinked Student',
            'email' => 'unlinked.student@student.koakademy.edu',
            'role' => UserRole::Student,
            'school_id' => $school->id,
        ]);

        $currentToken = $attacker->createToken('Current Phone', ['mobile:read', 'mobile:write']);
        $otherToken = $attacker->createToken('Stale Tablet', ['mobile:read', 'mobile:write']);

        // Attempting to change email to an unclaimed student's email (even uppercase) must be rejected.
        $this->withToken($currentToken->plainTextToken)
            ->putJson('/api/v1/profile/me', [
                'email' => 'VICTIM.UNCLAIMED@STUDENT.KOAKADEMY.EDU',
                'current_password' => 'password',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        // Changing to an unused email stays pending until verified; confirming rotates tokens and bumps session_version.
        $this->withToken($currentToken->plainTextToken)
            ->putJson('/api/v1/profile/me', [
                'email' => 'brand.new.safe@student.koakademy.edu',
                'current_password' => 'password',
            ])
            ->assertOk()
            ->assertJsonPath('email_change_pending', true)
            ->assertJsonPath('data.user.email', 'unlinked.student@student.koakademy.edu');

        $this->assertSame('unlinked.student@student.koakademy.edu', $attacker->fresh()?->email);

        $notification = Notification::sent(
            Notification::route('mail', 'brand.new.safe@student.koakademy.edu'),
            VerifyEmailChangeNotification::class,
        )->first();
        $this->assertInstanceOf(VerifyEmailChangeNotification::class, $notification);

        $token = basename((string) parse_url($notification->confirmUrl, PHP_URL_PATH));
        $this->post(route('email-change.confirm', ['token' => $token]))->assertRedirect();

        $this->assertSame('brand.new.safe@student.koakademy.edu', $attacker->fresh()?->email);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $currentToken->accessToken->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $otherToken->accessToken->id]);
    }
}
