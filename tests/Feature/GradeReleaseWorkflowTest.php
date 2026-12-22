<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\GeneralSetting;
use App\Models\GradeRelease;
use App\Models\GradeReleaseClearance;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentClearance;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Notifications\StudentGradesPublishedNotification;
use App\Services\GradeReleaseService;
use App\Services\StudentDataTransferService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    $this->withoutVite();
    GeneralSetting::factory()->create([
        'semester' => 2,
        'school_starting_date' => '2025-08-01',
        'school_ending_date' => '2026-05-31',
        'more_configs' => ['grade_release' => ['require_clearance' => true], 'notification_channels' => ['enabled_channels' => ['database', 'mail']]],
    ]);
    $this->admin = User::factory()->create(['role' => UserRole::Admin]);
    $this->studentUser = User::factory()->create(['role' => UserRole::Student]);
    $this->student = Student::factory()->create(['user_id' => $this->studentUser->id, 'email' => $this->studentUser->email]);
    $this->studentUser->update(['school_id' => $this->student->school_id]);
    $this->subject = Subject::factory()->create(['course_id' => $this->student->course_id, 'school_id' => $this->student->school_id]);
    $this->enrollment = StudentEnrollment::factory()->create(['student_id' => $this->student->id, 'course_id' => $this->student->course_id, 'school_id' => $this->student->school_id, 'school_year' => '2025 - 2026', 'semester' => 2]);
    $this->subjectEnrollment = SubjectEnrollment::factory()->create([
        'student_id' => $this->student->id, 'subject_id' => $this->subject->id, 'enrollment_id' => $this->enrollment->id,
        'school_id' => $this->student->school_id, 'school_year' => '2025-2026', 'semester' => 2, 'grade' => 87, 'grade_symbol' => null, 'grade_outcome' => 'pass', 'remarks' => null,
    ]);
    Notification::fake();
});

it('posts current-term grades before clearance but only notifies once they become visible', function (): void {
    $url = portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-releases");
    $payload = ['school_year' => '2025 - 2026', 'semester' => 2];
    $this->actingAs($this->admin)->from('/')->post($url, $payload)->assertSessionHasNoErrors();
    expect(GradeRelease::query()->count())->toBe(1);
    expect(GradeRelease::query()->first()->notification_status['mail'])->toBe('deferred');
    Notification::assertNothingSent();

    $this->actingAs($this->admin)->post(portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-release-clearance"), [
        ...$payload, 'is_cleared' => true, 'remarks' => 'Library complete',
    ])->assertSessionHasNoErrors();
    Notification::assertSentToTimes($this->studentUser, StudentGradesPublishedNotification::class, 1);
    $this->actingAs($this->admin)->post($url, $payload)->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post($url, $payload)->assertSessionHasNoErrors();
    $period = collect(app(GradeReleaseService::class)->periods($this->student))->firstWhere('school_year', '2025 - 2026');
    expect($period['clearance']['is_cleared'])->toBeTrue()->and($period['published_at'])->not->toBeNull();

    expect(GradeRelease::query()->first()->revision)->toBe(1)
        ->and(GradeReleaseClearance::query()->first()->is_cleared)->toBeTrue();
    Notification::assertSentToTimes($this->studentUser, StudentGradesPublishedNotification::class, 1);
    Notification::assertSentOnDemandTimes(StudentGradesPublishedNotification::class, 1);
});

it('retries only channels that were not already queued', function (): void {
    $this->student->update(['user_id' => null]);
    $service = app(GradeReleaseService::class);
    $service->updateClearance($this->student, '2025 - 2026', 2, true, null, $this->admin);
    $payload = ['school_year' => '2025 - 2026', 'semester' => 2];
    $this->actingAs($this->admin)->post(portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-releases"), $payload)->assertSessionHasNoErrors();
    expect(GradeRelease::query()->first()->notification_status['database'])->toBe('unavailable');
    $this->student->update(['user_id' => $this->studentUser->id]);
    $this->actingAs($this->admin)->post(portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-releases/retry-notifications"), $payload)->assertSessionHasNoErrors();
    Notification::assertSentToTimes($this->studentUser, StudentGradesPublishedNotification::class, 1);
    Notification::assertSentOnDemandTimes(StudentGradesPublishedNotification::class, 1);
});

it('uses the web grade release workflow for desktop publication and term clearance', function (): void {
    $this->admin->update(['school_id' => $this->student->school_id]);
    $base = "/api/v1/admin/students/{$this->student->id}";
    $period = ['school_year' => '2025 - 2026', 'semester' => 2];
    Sanctum::actingAs($this->studentUser, ['mobile:write']);
    $this->postJson("{$base}/grade-releases", $period)->assertForbidden();

    Sanctum::actingAs($this->admin, ['mobile:write']);
    $this->postJson("{$base}/grade-releases", $period)->assertOk()->assertJsonStructure(['message']);
    expect(GradeRelease::query()->first()->notification_status['mail'])->toBe('deferred');
    $this->postJson("{$base}/grade-releases/retry-notifications", $period)->assertForbidden();

    $this->postJson("{$base}/grade-release-clearance", [
        ...$period, 'is_cleared' => true, 'remarks' => 'Library complete',
    ])->assertOk()->assertJsonPath('message', 'Grade-release clearance updated.');
    expect(GradeReleaseClearance::query()->first()->is_cleared)->toBeTrue();
    $this->assertDatabaseCount('student_clearances', 0);
    $this->postJson("{$base}/grade-releases/retry-notifications", $period)->assertOk();

    $this->postJson("{$base}/grade-releases/unpublish", [
        ...$period, 'reason' => 'Registrar correction',
    ])->assertOk()->assertJsonStructure(['message']);
    $this->assertDatabaseMissing('grade_releases', ['student_id' => $this->student->id, 'semester' => 2]);
    $this->assertDatabaseHas('grade_release_events', ['student_id' => $this->student->id, 'event' => 'unpublished']);
});

it('blocks missing grades even if clearance is optional and accepts recorded symbolic outcomes', function (): void {
    $this->subjectEnrollment->update(['grade' => null, 'grade_symbol' => null]);
    $settings = GeneralSetting::query()->first();
    $settings->update(['more_configs' => ['grade_release' => ['require_clearance' => false]]]);
    $url = portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-releases");
    $payload = ['school_year' => '2025-2026', 'semester' => 2];
    $this->actingAs($this->admin)->post($url, $payload)->assertSessionHasErrors('period');
    $this->subjectEnrollment->update(['grade_symbol' => 'INC', 'grade_outcome' => 'incomplete']);
    $this->actingAs($this->admin)->post($url, $payload)->assertSessionHasNoErrors();
    expect(GradeRelease::query()->count())->toBe(1);
});

it('publishes a historical semester without current-term clearance', function (): void {
    $this->subjectEnrollment->update(['school_year' => '2024 - 2025', 'semester' => 1]);
    $this->actingAs($this->admin)->post(portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-releases"), ['school_year' => '2024-2025', 'semester' => 1])->assertSessionHasNoErrors();
    expect(GradeRelease::query()->where('school_year', '2024 - 2025')->exists())->toBeTrue();
});

it('allows future-semester grades to be posted while keeping them hidden until clearance', function (): void {
    $this->subjectEnrollment->update(['school_year' => '2026 - 2027', 'semester' => 1]);
    $this->actingAs($this->admin)->post(portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-releases"), ['school_year' => '2026 - 2027', 'semester' => 1])->assertSessionHasNoErrors();
    expect(app(GradeReleaseService::class)->publishedSubject($this->subjectEnrollment->fresh(), app(GradeReleaseService::class)->releases($this->student)))->toBeNull();
});

it('allows authorized grading administrators to configure the requirement', function (): void {
    $user = User::factory()->create(['role' => UserRole::SuperAdmin]);
    $this->actingAs($user)->put(portalUrlForAdministrators('/administrators/system-management/grade-release'), ['require_clearance' => false])->assertSessionHasNoErrors();
    expect(app(GradeReleaseService::class)->requiresClearance())->toBeFalse();
});

it('manages historical clearance and clears stale approval details when revoked', function (): void {
    $url = portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-release-clearance");
    $data = ['school_year' => '2024-2025', 'semester' => 1, 'is_cleared' => true];
    $this->actingAs($this->admin)->post($url, $data)->assertSessionHasNoErrors();
    expect(GradeReleaseClearance::query()->first()->cleared_by)->toBe($this->admin->id);
    $this->actingAs($this->admin)->post($url, [...$data, 'is_cleared' => false])->assertSessionHasNoErrors();
    $clearance = GradeReleaseClearance::query()->first();
    expect($clearance->school_year)->toBe('2024 - 2025')->and($clearance->is_cleared)->toBeFalse()->and($clearance->cleared_by)->toBeNull()->and($clearance->cleared_at)->toBeNull();
});

it('updates an existing clearance with a legacy school-year format', function (): void {
    GradeReleaseClearance::query()->create([
        'student_id' => $this->student->id, 'school_year' => '2025-2026', 'semester' => 2, 'is_cleared' => false,
    ]);
    $service = app(GradeReleaseService::class);
    $service->updateClearance($this->student, '2025 - 2026', 2, true, null, $this->admin);

    expect(GradeReleaseClearance::query()->where('student_id', $this->student->id)->count())->toBe(1)
        ->and($service->isClearedForPeriod($this->student, '2025 - 2026', 2))->toBeTrue();
});

it('hides a posted final again when clearance is revoked and restores it when cleared', function (): void {
    $service = app(GradeReleaseService::class);
    $service->updateClearance($this->student, '2025 - 2026', 2, true, null, $this->admin);
    $service->publish($this->student, '2025 - 2026', 2, $this->admin);
    expect($service->publishedSubject($this->subjectEnrollment, $service->releases($this->student))['grade'])->toEqual(87);

    $service->updateClearance($this->student, '2025 - 2026', 2, false, null, $this->admin);
    expect($service->publishedSubject($this->subjectEnrollment, $service->releases($this->student)))->toBeNull();

    $service->updateClearance($this->student, '2025 - 2026', 2, true, null, $this->admin);
    expect($service->publishedSubject($this->subjectEnrollment, $service->releases($this->student))['grade'])->toEqual(87);
});

it('gates baseline and posted grades per student and period, while retaining historical access', function (): void {
    $service = app(GradeReleaseService::class);
    $snapshot = $service->snapshot($this->student, '2025 - 2026', 2);
    GradeRelease::query()->create([
        'student_id' => $this->student->id, 'school_year' => '2025 - 2026', 'semester' => 2,
        'snapshot' => $snapshot, 'revision' => 1, 'published_at' => now(), 'published_by' => null,
    ]);
    $other = Student::factory()->create(['school_id' => $this->student->school_id]);
    $service->updateClearance($other, '2025 - 2026', 2, true, null, $this->admin);
    $service->updateClearance($this->student, '2025 - 2026', 1, true, null, $this->admin);
    expect($service->publishedSubject($this->subjectEnrollment, $service->releases($this->student)))->toBeNull()
        ->and($service->publishedSubject($this->subjectEnrollment, $service->releases($this->student), $other))->toBeNull();

    $service->updateClearance($this->student, '2025 - 2026', 2, true, null, $this->admin);
    expect($service->publishedSubject($this->subjectEnrollment, $service->releases($this->student))['grade'])->toEqual(87);
    $service->updateClearance($this->student, '2025 - 2026', 2, false, null, $this->admin);
    expect($service->publishedSubject($this->subjectEnrollment, $service->releases($this->student)))->toBeNull();

    GeneralSetting::query()->first()->update(['semester' => 3]);
    expect($service->publishedSubject($this->subjectEnrollment, $service->releases($this->student))['grade'])->toEqual(87);
});

it('uses the global academic period rather than a students personal semester selection', function (): void {
    App\Models\UserSetting::query()->updateOrCreate(['user_id' => $this->studentUser->id], ['semester' => 3, 'school_year_start' => 2025]);
    $service = app(GradeReleaseService::class);
    GradeRelease::query()->create([
        'student_id' => $this->student->id, 'school_year' => '2025 - 2026', 'semester' => 2,
        'snapshot' => $service->snapshot($this->student, '2025 - 2026', 2), 'revision' => 1, 'published_at' => now(), 'published_by' => null,
    ]);

    $this->actingAs($this->studentUser);
    expect($service->publishedSubject($this->subjectEnrollment, $service->releases($this->student)))->toBeNull();
});

it('fails closed for invalid grade periods when clearance is required', function (): void {
    $service = app(GradeReleaseService::class);

    expect($service->canViewPeriod($this->student, 'invalid', 1))->toBeFalse()
        ->and($service->canViewPeriod($this->student, '2025 - 2026', 0))->toBeFalse()
        ->and($service->canViewPeriod($this->student, '2025 - 2026', 4))->toBeFalse();
});

it('normalizes whitespace in a valid school year for clearance', function (): void {
    $service = app(GradeReleaseService::class);
    $service->updateClearance($this->student, ' 2025 - 2026 ', 2, true, null, $this->admin);

    expect($service->isClearedForPeriod($this->student, '2025-2026', 2))->toBeTrue()
        ->and(GradeReleaseClearance::query()->first()->school_year)->toBe('2025 - 2026');
});

it('reflects the clearance switch immediately on the student visibility decision', function (): void {
    $service = app(GradeReleaseService::class);
    $service->publish($this->student, '2025 - 2026', 2, $this->admin);
    expect($service->publishedSubject($this->subjectEnrollment, $service->releases($this->student)))->toBeNull();

    $administrator = User::factory()->create(['role' => UserRole::SuperAdmin]);
    $this->actingAs($administrator)->put(portalUrlForAdministrators('/administrators/system-management/grade-release'), ['require_clearance' => false])
        ->assertSessionHasNoErrors();
    $service = app(GradeReleaseService::class);
    expect($service->publishedSubject($this->subjectEnrollment, $service->releases($this->student))['grade'])->toEqual(87);
    $this->actingAs($administrator)->put(portalUrlForAdministrators('/administrators/system-management/grade-release'), ['require_clearance' => true])
        ->assertSessionHasNoErrors();
    $service = app(GradeReleaseService::class);
    expect($service->publishedSubject($this->subjectEnrollment, $service->releases($this->student)))->toBeNull();
});

it('defers an already queued notice if clearance is revoked before delivery', function (): void {
    $service = app(GradeReleaseService::class);
    $service->updateClearance($this->student, '2025 - 2026', 2, true, null, $this->admin);
    $release = $service->publish($this->student, '2025 - 2026', 2, $this->admin)['release'];
    $release->update(['notification_status' => ['mail' => 'queued', 'database' => 'queued', 'warnings' => []]]);
    $notification = new StudentGradesPublishedNotification($release->school_year, $release->semester, 'mail', $release->id, $release->revision);
    $service->updateClearance($this->student, '2025 - 2026', 2, false, null, $this->admin);

    expect($notification->shouldSend($this->studentUser, 'mail'))->toBeFalse()
        ->and($release->fresh()->notification_status['mail'])->toBe('deferred');
    $service->updateClearance($this->student, '2025 - 2026', 2, true, null, $this->admin);
    expect($notification->shouldSend($this->studentUser, 'mail'))->toBeTrue();
    app(App\Services\GradeReleaseNotificationService::class)->send($release->fresh(), $this->student, retry: true);
    expect($release->fresh()->notification_status['mail'])->toBe('queued');
});

it('notifies about the latest deferred revision only after clearance is granted', function (): void {
    $url = portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-releases");
    $payload = ['school_year' => '2025 - 2026', 'semester' => 2];
    $this->actingAs($this->admin)->post($url, $payload)->assertSessionHasNoErrors();
    $this->subjectEnrollment->update(['grade' => 91]);
    $this->actingAs($this->admin)->post($url, [...$payload, 'correction_reason' => 'Corrected'])->assertSessionHasNoErrors();
    Notification::assertNothingSent();

    $this->actingAs($this->admin)->post(portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-releases/retry-notifications"), $payload)->assertForbidden();
    $this->actingAs($this->admin)->post(portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-release-clearance"), [...$payload, 'is_cleared' => true])->assertSessionHasNoErrors();
    Notification::assertSentToTimes($this->studentUser, StudentGradesPublishedNotification::class, 1);
    Notification::assertSentOnDemandTimes(StudentGradesPublishedNotification::class, 1);
    expect(GradeRelease::query()->first()->revision)->toBe(2);
});

it('marks a pending notification deferred if clearance is revoked before it is queued', function (): void {
    $service = app(GradeReleaseService::class);
    $service->updateClearance($this->student, '2025 - 2026', 2, true, null, $this->admin);
    $release = $service->publish($this->student, '2025 - 2026', 2, $this->admin)['release'];
    $service->updateClearance($this->student, '2025 - 2026', 2, false, null, $this->admin);
    $status = app(App\Services\GradeReleaseNotificationService::class)->send($release, $this->student);

    expect($status['mail'])->toBe('deferred')->and($status['database'])->toBe('deferred');
    Notification::assertNothingSent();
    $this->actingAs($this->admin)->post(portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-release-clearance"), [
        'school_year' => '2025 - 2026', 'semester' => 2, 'is_cleared' => true,
    ])->assertSessionHasNoErrors();
    Notification::assertSentToTimes($this->studentUser, StudentGradesPublishedNotification::class, 1);
});

it('shows clearance history for recorded terms including terms with no clearance', function (): void {
    app(GradeReleaseService::class)->updateClearance($this->student, '2024-2025', 1, true, 'Completed', $this->admin);
    $periods = collect(app(GradeReleaseService::class)->periods($this->student))->keyBy('school_year');
    expect($periods['2024 - 2025']['clearance']['is_cleared'])->toBeTrue()
        ->and($periods['2024 - 2025']['clearance']['cleared_by'])->toBe($this->admin->name)
        ->and($periods['2025 - 2026']['clearance'])->toBeNull();
});

it('returns the grade-release history on the administrator student page', function (): void {
    config(['inertia.testing.ensure_pages_exist' => false]);
    app(GradeReleaseService::class)->updateClearance($this->student, '2024 - 2025', 1, true, 'Complete', $this->admin);
    $this->actingAs($this->admin)->get(portalUrlForAdministrators("/administrators/students/{$this->student->id}"))
        ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('administrators/students/show', false)
        ->where('student.can_view_grade_release', true)
        ->where('student.grade_release_periods', fn ($periods): bool => collect($periods)->contains(fn ($period): bool => $period['school_year'] === '2024 - 2025' && $period['clearance']['is_cleared'])));
});

it('keeps baseline snapshots posted while enforcing current-term clearance', function (): void {
    $service = app(GradeReleaseService::class);
    GradeRelease::query()->create([
        'student_id' => $this->student->id, 'school_year' => '2025 - 2026', 'semester' => 2,
        'snapshot' => $service->snapshot($this->student, '2025 - 2026', 2), 'revision' => 1, 'published_at' => now(), 'published_by' => null,
    ]);
    expect($service->publishedSubject($this->subjectEnrollment, $service->releases($this->student)))->toBeNull();
    $this->actingAs($this->admin)->post(portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-releases"), ['school_year' => '2025 - 2026', 'semester' => 2])->assertSessionHasNoErrors();
    $service->updateClearance($this->student, '2025 - 2026', 2, true, null, $this->admin);
    $this->actingAs($this->admin)->post(portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-releases"), ['school_year' => '2025 - 2026', 'semester' => 2])->assertSessionHasNoErrors();
    expect(GradeRelease::query()->first()->published_by)->toBe($this->admin->id);
});

it('publishes changes to a legacy-format snapshot without duplicating the semester', function (): void {
    $service = app(GradeReleaseService::class);
    GradeRelease::query()->create([
        'student_id' => $this->student->id, 'school_year' => '2025-2026', 'semester' => 2,
        'snapshot' => $service->snapshot($this->student, '2025 - 2026', 2), 'revision' => 1, 'published_at' => now(), 'published_by' => null,
    ]);
    $service->publish($this->student, '2025 - 2026', 2, $this->admin);

    expect(GradeRelease::query()->where('student_id', $this->student->id)->count())->toBe(1)
        ->and($service->publishedSubject($this->subjectEnrollment, $service->releases($this->student)))->toBeNull();
    $service->updateClearance($this->student, '2025 - 2026', 2, true, null, $this->admin);
    expect($service->publishedSubject($this->subjectEnrollment, $service->releases($this->student))['grade'])->toEqual(87);
});

it('migrates previously visible grades into a baseline without notifications', function (): void {
    $class = Classes::factory()->create(['school_id' => $this->student->school_id, 'school_year' => '2025-2026', 'semester' => 2]);
    $enrollment = ClassEnrollment::factory()->create(['school_id' => $this->student->school_id, 'student_id' => $this->student->id, 'class_id' => $class->id, 'finals_grade' => 93, 'total_average' => 90]);
    $migration = require database_path('migrations/2026_11_14_145253_create_grade_release_workflow.php');
    $migration->down();
    $migration->up();
    $release = GradeRelease::query()->where('student_id', $this->student->id)->firstOrFail();
    expect($release->published_by)->toBeNull()
        ->and((float) $release->snapshot['subjects'][$this->subjectEnrollment->id]['grade'])->toBe(87.0)
        ->and((float) $release->snapshot['classes'][$enrollment->id]['total_average'])->toBe(90.0)
        ->and(DB::table('grade_release_events')->count())->toBe(0);
    Notification::assertNothingSent();
});

it('blocks student data transfers that would strand grade-release records', function (): void {
    app(GradeReleaseService::class)->updateClearance($this->student, '2025 - 2026', 2, true, null, $this->admin);
    $target = Student::factory()->create(['school_id' => $this->student->school_id, 'institution_id' => $this->student->institution_id]);
    $service = app(StudentDataTransferService::class);
    expect($service->preview($this->student, $target)['safe_to_proceed'])->toBeFalse();
    expect(fn () => $service->transfer($this->student, $target, $this->admin))->toThrow(InvalidArgumentException::class, 'grade-release');
});

it('ignores class results when admin has not uploaded the subject grade and ignores missing class results when publishing', function (): void {
    $class = Classes::factory()->create(['school_id' => $this->student->school_id, 'school_year' => '2025 - 2026', 'semester' => 2]);
    $this->subjectEnrollment->update(['class_id' => $class->id, 'grade' => null]);
    $classEnrollment = ClassEnrollment::factory()->create([
        'school_id' => $this->student->school_id, 'student_id' => $this->student->id, 'class_id' => $class->id,
        'finals_grade' => 92, 'total_average' => 89, 'grade_symbol' => null,
    ]);
    GeneralSetting::query()->first()->update(['more_configs' => ['grade_release' => ['require_clearance' => false]]]);
    $service = app(GradeReleaseService::class);

    $period = collect($service->periods($this->student))->firstWhere('school_year', '2025 - 2026');
    expect($period['total'])->toBe(1)
        ->and($period['missing'])->toBe(1)
        ->and($period['missing_items'])->toHaveCount(1)
        ->and($period['missing_items'][0])->toStartWith('Subject:');

    $this->actingAs($this->admin)->post(portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-releases"), [
        'school_year' => '2025 - 2026', 'semester' => 2,
    ])->assertSessionHasErrors('period');

    // Baseline snapshot with a legacy class-copied grade must still be hidden when admin has not uploaded a subject grade.
    GradeRelease::query()->create([
        'student_id' => $this->student->id, 'school_year' => '2025 - 2026', 'semester' => 2,
        'snapshot' => [
            'subjects' => [(string) $this->subjectEnrollment->id => ['grade' => '89.00', 'grade_symbol' => null, 'grade_outcome' => 'pass', 'grade_quality_points' => null, 'remarks' => null, 'is_credited' => false]],
            'classes' => [(string) $classEnrollment->id => ['finals_grade' => '92.00', 'total_average' => '89.00', 'grade_symbol' => null, 'grade_outcome' => 'pass', 'grade_quality_points' => null, 'grading_components' => null]],
        ],
        'revision' => 1, 'published_at' => now(), 'published_by' => null,
    ]);
    expect($service->publishedSubject($this->subjectEnrollment->fresh(), $service->releases($this->student)))->toBeNull()
        ->and($service->publishedClass($classEnrollment->fresh(), $service->releases($this->student)))->toBeNull();

    // Once admin uploads the subject grade, publishing succeeds even if class results are blank.
    $this->subjectEnrollment->update(['grade' => 87]);
    $classEnrollment->update(['finals_grade' => null, 'total_average' => null, 'grade_symbol' => null]);
    $periodAfterUpload = collect($service->periods($this->student))->firstWhere('school_year', '2025 - 2026');
    expect($periodAfterUpload['total'])->toBe(1)
        ->and($periodAfterUpload['missing'])->toBe(0)
        ->and($periodAfterUpload['missing_items'])->toBe([]);

    $release = $service->publish($this->student, '2025 - 2026', 2, $this->admin)['release'];
    expect((float) $release->snapshot['subjects'][$this->subjectEnrollment->id]['grade'])->toBe(87.0)
        ->and($release->snapshot['classes'])->toBe([])
        ->and((float) $service->publishedClass($classEnrollment->fresh(), $service->releases($this->student))['total_average'])->toBe(87.0);

    // Multi-subject classes (using subject_ids without class_id link) also resolve the admin-uploaded subject grade.
    $multiSubjectClass = Classes::factory()->create([
        'school_id' => $this->student->school_id,
        'school_year' => '2025 - 2026',
        'semester' => 2,
        'subject_id' => null,
        'subject_ids' => [$this->subjectEnrollment->subject_id],
        'subject_code' => null,
    ]);
    $multiClassEnrollment = ClassEnrollment::factory()->create([
        'school_id' => $this->student->school_id, 'student_id' => $this->student->id, 'class_id' => $multiSubjectClass->id,
        'finals_grade' => 95, 'total_average' => 94, 'grade_symbol' => null,
    ]);
    expect((float) $service->publishedClass($multiClassEnrollment->fresh(), $service->releases($this->student))['total_average'])->toBe(87.0);
});

it('enforces the publication and clearance permissions for administrative staff', function (): void {
    $user = User::factory()->create(['role' => UserRole::Cashier, 'school_id' => $this->student->school_id]);
    $this->actingAs($user)->post(portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-releases"), ['school_year' => '2025 - 2026', 'semester' => 2])->assertForbidden();
    $this->actingAs($user)->post(portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-release-clearance"), ['school_year' => '2025 - 2026', 'semester' => 2, 'is_cleared' => true])->assertForbidden();
});

it('does not allow a registrar to change another school student', function (): void {
    Permission::findOrCreate('Update:Student', 'web');
    $otherSchool = School::factory()->create();
    $registrar = User::factory()->create(['role' => UserRole::Registrar, 'school_id' => $otherSchool->id]);
    $registrar->givePermissionTo('Update:Student');
    $this->actingAs($registrar)->post(portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-releases"), ['school_year' => '2025 - 2026', 'semester' => 2])->assertNotFound();
    expect(GradeRelease::query()->count())->toBe(0);
});

it('keeps edits private until a new snapshot is published', function (): void {
    $settings = GeneralSetting::query()->first();
    $settings->update(['more_configs' => ['grade_release' => ['require_clearance' => false], 'notification_channels' => ['enabled_channels' => []]]]);
    $service = app(GradeReleaseService::class);
    $service->publish($this->student, '2025 - 2026', 2, $this->admin);
    $this->subjectEnrollment->update(['grade' => 91]);
    expect((float) $service->publishedSubject($this->subjectEnrollment->fresh(), $service->releases($this->student))['grade'])->toBe(87.0);
    $this->actingAs($this->admin)->post(portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-releases"), ['school_year' => '2025 - 2026', 'semester' => 2])->assertSessionHasErrors('correction_reason');
    $service->publish($this->student, '2025 - 2026', 2, $this->admin, 'Registrar corrected the submitted grade.');
    expect((float) $service->publishedSubject($this->subjectEnrollment->fresh(), $service->releases($this->student))['grade'])->toBe(91.0)
        ->and(GradeRelease::query()->first()->revision)->toBe(2);
});

it('does not republish an unchanged numeric class snapshot', function (): void {
    $class = Classes::factory()->create(['school_id' => $this->student->school_id, 'school_year' => '2025 - 2026', 'semester' => 2]);
    ClassEnrollment::factory()->create(['school_id' => $this->student->school_id, 'student_id' => $this->student->id, 'class_id' => $class->id, 'finals_grade' => 90, 'total_average' => 85, 'grade_symbol' => null]);
    GeneralSetting::query()->first()->update(['more_configs' => ['grade_release' => ['require_clearance' => false]]]);
    $service = app(GradeReleaseService::class);
    expect($service->publish($this->student, '2025 - 2026', 2, $this->admin)['changed'])->toBeTrue()
        ->and($service->publish($this->student, '2025 - 2026', 2, $this->admin)['changed'])->toBeFalse();
});

it('masks finals in the student API until published and exposes only admin-uploaded subject grades', function (): void {
    $class = Classes::factory()->create(['school_id' => $this->student->school_id, 'school_year' => '2025 - 2026', 'semester' => 2]);
    $unlinkedClass = Classes::factory()->create(['school_id' => $this->student->school_id, 'school_year' => '2025 - 2026', 'semester' => 2]);
    $this->subjectEnrollment->update(['class_id' => $class->id]);
    $classEnrollment = ClassEnrollment::factory()->create(['school_id' => $this->student->school_id, 'student_id' => $this->student->id, 'class_id' => $class->id, 'prelim_grade' => 80, 'finals_grade' => 90, 'total_average' => 85, 'grade_symbol' => null]);
    $unlinkedEnrollment = ClassEnrollment::factory()->create(['school_id' => $this->student->school_id, 'student_id' => $this->student->id, 'class_id' => $unlinkedClass->id, 'prelim_grade' => 80, 'finals_grade' => 90, 'total_average' => 85, 'grade_symbol' => null]);
    $url = "/api/class-enrollments/{$classEnrollment->id}";
    $this->actingAs($this->studentUser, 'sanctum')->getJson($url)->assertOk()->assertJsonPath('data.finals_grade', null)->assertJsonPath('data.total_average', null);
    GeneralSetting::query()->first()->update(['more_configs' => ['grade_release' => ['require_clearance' => false]]]);
    app(GradeReleaseService::class)->publish($this->student, '2025 - 2026', 2, $this->admin);
    $this->subjectEnrollment->update(['grade' => 92]);
    $classEnrollment->update(['finals_grade' => 95, 'total_average' => 92]);
    $this->actingAs($this->studentUser, 'sanctum')->getJson($url)->assertOk()->assertJsonPath('data.finals_grade', '87.00')->assertJsonPath('data.total_average', '87.00');
    $this->actingAs($this->studentUser, 'sanctum')->getJson("/api/class-enrollments/{$unlinkedEnrollment->id}")->assertOk()->assertJsonPath('data.finals_grade', null)->assertJsonPath('data.total_average', null);
    $this->actingAs($this->studentUser, 'sanctum')->getJson('/api/class-enrollments?has_grades=1')->assertForbidden();
});

it('does not include draft results or draft completion in the student checklist', function (): void {
    config(['inertia.testing.ensure_pages_exist' => false]);
    $this->withoutMiddleware();
    $this->actingAs($this->studentUser)->get('/student/classes')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('student/classes/index')
        ->where('curriculum.'.$this->subject->academic_year.'.'.$this->subject->semester.'.0.grade', null)
        ->where('progress.earned', 0));
    GeneralSetting::query()->first()->update(['more_configs' => ['grade_release' => ['require_clearance' => false]]]);
    app(GradeReleaseService::class)->publish($this->student, '2025 - 2026', 2, $this->admin);
    $this->subjectEnrollment->update(['grade' => 92]);
    $this->actingAs($this->studentUser)->get('/student/classes')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('curriculum.'.$this->subject->academic_year.'.'.$this->subject->semester.'.0.grade', '87.00'));
});

it('masks finals on the student dashboard and class page', function (): void {
    config(['inertia.testing.ensure_pages_exist' => false]);
    $class = Classes::factory()->create(['school_id' => $this->student->school_id, 'school_year' => '2025 - 2026', 'semester' => 2]);
    ClassEnrollment::factory()->create(['school_id' => $this->student->school_id, 'student_id' => $this->student->id, 'class_id' => $class->id, 'prelim_grade' => 80, 'finals_grade' => 90, 'total_average' => 85]);
    $this->withoutMiddleware([App\Http\Middleware\EnsureStudentAccess::class, App\Http\Middleware\EnsureFeatureEnabled::class]);
    $this->actingAs($this->studentUser)->get('/student/dashboard')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('student_data.enrolled_classes.0.grades.finals', null)->where('student_data.enrolled_classes.0.grades.average', null));
    $this->actingAs($this->studentUser)->get(route('student.classes.show', $class))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('my_grades.final', null)->where('my_grades.average', null)->where('my_grades.final_status', 'clearance_required'));
});

it('keeps prelim and midterm visible while hiding posted finals on portal and api until clearance', function (): void {
    config(['inertia.testing.ensure_pages_exist' => false]);
    $class = Classes::factory()->create(['school_id' => $this->student->school_id, 'school_year' => '2025 - 2026', 'semester' => 2]);
    $this->subjectEnrollment->update(['class_id' => $class->id]);
    $classEnrollment = ClassEnrollment::factory()->create([
        'school_id' => $this->student->school_id, 'student_id' => $this->student->id, 'class_id' => $class->id,
        'prelim_grade' => 80, 'midterm_grade' => 82, 'finals_grade' => 90, 'total_average' => 85,
    ]);
    $service = app(GradeReleaseService::class);
    $service->publish($this->student, '2025 - 2026', 2, $this->admin);
    $this->withoutMiddleware([App\Http\Middleware\EnsureStudentAccess::class, App\Http\Middleware\EnsureFeatureEnabled::class]);

    $this->actingAs($this->studentUser)->get(route('student.classes.show', $class))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('my_grades.prelim', '80.00')->where('my_grades.midterm', '82.00')->where('my_grades.final', null)->where('my_grades.average', null)
        ->where('my_grades.final_status', 'clearance_required'));
    $this->actingAs($this->studentUser, 'sanctum')->getJson('/api/class-enrollments/'.$classEnrollment->id)
        ->assertOk()->assertJsonPath('data.prelim_grade', '80.00')->assertJsonPath('data.midterm_grade', '82.00')
        ->assertJsonPath('data.finals_grade', null)->assertJsonPath('data.total_average', null);

    $service->updateClearance($this->student, '2025 - 2026', 2, true, null, $this->admin);
    $this->actingAs($this->studentUser, 'sanctum')->getJson('/api/class-enrollments/'.$classEnrollment->id)
        ->assertOk()->assertJsonPath('data.finals_grade', '87.00')->assertJsonPath('data.total_average', '87.00');
    $service->updateClearance($this->student, '2025 - 2026', 2, false, null, $this->admin);
    $this->actingAs($this->studentUser, 'sanctum')->getJson('/api/class-enrollments/'.$classEnrollment->id)
        ->assertOk()->assertJsonPath('data.finals_grade', null)->assertJsonPath('data.total_average', null);
});

it('masks student api fields and transformers while keeping staff results intact', function (): void {
    $class = Classes::factory()->create(['school_id' => $this->student->school_id, 'school_year' => '2025 - 2026', 'semester' => 2]);
    $this->subjectEnrollment->update(['class_id' => $class->id]);
    $enrollment = ClassEnrollment::factory()->create([
        'school_id' => $this->student->school_id, 'student_id' => $this->student->id, 'class_id' => $class->id,
        'prelim_grade' => 80, 'midterm_grade' => 82, 'finals_grade' => 90, 'total_average' => 85, 'grade_symbol' => 'B',
        'grade_outcome' => 'pass', 'grade_quality_points' => 3,
    ]);
    $enrollment->load(['student', 'class']);
    $service = app(GradeReleaseService::class);
    $service->publish($this->student, '2025 - 2026', 2, $this->admin);
    $studentRequest = Illuminate\Http\Request::create('/');
    $studentRequest->setUserResolver(fn () => $this->studentUser);
    $staffRequest = Illuminate\Http\Request::create('/');
    $staffRequest->setUserResolver(fn () => $this->admin);

    $hidden = (new App\Http\Resources\Api\V1\ClassEnrollmentResource($enrollment))->toArray($studentRequest);
    expect($hidden['grades']['prelim'])->toEqual(80)->and($hidden['grades']['midterm'])->toEqual(82)
        ->and($hidden['grades']['finals'])->toBeNull()->and($hidden['grades']['average'])->toBeNull();
    $staff = (new App\Http\Resources\Api\V1\ClassEnrollmentResource($enrollment))->toArray($staffRequest);
    expect($staff['grades']['finals'])->toEqual(90)->and($staff['grades']['average'])->toEqual(85);

    $this->student->load('subjectEnrolled');
    $hiddenStudent = (new App\Filament\Resources\Students\Api\Transformers\StudentTransformer($this->student))->toArray($studentRequest);
    expect($hiddenStudent['current_enrolled_subjects'][0]['grade'])->toBeNull();

    $service->updateClearance($this->student, '2025 - 2026', 2, true, null, $this->admin);
    $visible = (new App\Http\Resources\Api\V1\ClassEnrollmentResource($enrollment))->toArray($studentRequest);
    expect($visible['grades']['finals'])->toEqual(87)->and($visible['grades']['average'])->toEqual(87);
    $visibleStudent = (new App\Filament\Resources\Students\Api\Transformers\StudentTransformer($this->student))->toArray($studentRequest);
    expect($visibleStudent['current_enrolled_subjects'][0]['grade'])->toEqual(87);
    $service->updateClearance($this->student, '2025 - 2026', 2, false, null, $this->admin);
    $hiddenAgain = (new App\Http\Resources\Api\V1\ClassEnrollmentResource($enrollment))->toArray($studentRequest);
    $hiddenStudentAgain = (new App\Filament\Resources\Students\Api\Transformers\StudentTransformer($this->student))->toArray($studentRequest);
    expect($hiddenAgain['grades']['finals'])->toBeNull()->and($hiddenAgain['grades']['average'])->toBeNull()
        ->and($hiddenStudentAgain['current_enrolled_subjects'][0]['grade'])->toBeNull();
});

it('preserves legacy records without letting them block enrollment or clear final grades', function (): void {
    StudentClearance::query()->create(['student_id' => $this->student->id, 'academic_year' => '2025 - 2026', 'semester' => 1, 'is_cleared' => false]);
    expect($this->student->validateEnrollmentClearance('2025 - 2026', 2)['allowed'])->toBeTrue();
    $this->actingAs($this->admin)->post(portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-releases"), ['school_year' => '2025 - 2026', 'semester' => 2])->assertSessionHasNoErrors();
    $service = app(GradeReleaseService::class);
    expect($service->publishedSubject($this->subjectEnrollment, $service->releases($this->student)))->toBeNull();
    expect(StudentClearance::query()->count())->toBe(1);
});

it('does not let students publish their own grades', function (): void {
    $this->actingAs($this->studentUser)->post(portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-releases"), ['school_year' => '2025 - 2026', 'semester' => 2])->assertForbidden();
});

it('treats snapshots with reordered JSON keys as unchanged', function (): void {
    GeneralSetting::query()->first()->update(['more_configs' => ['grade_release' => ['require_clearance' => false]]]);
    $service = app(GradeReleaseService::class);
    $release = $service->publish($this->student, '2025 - 2026', 2, $this->admin)['release'];

    $reordered = [
        'classes' => $release->snapshot['classes'],
        'subjects' => collect($release->snapshot['subjects'])->map(fn (array $row): array => array_reverse($row, true))->all(),
    ];
    $release->update(['snapshot' => $reordered]);

    expect($service->publish($this->student, '2025 - 2026', 2, $this->admin)['changed'])->toBeFalse();
    $period = collect($service->periods($this->student))->firstWhere('school_year', '2025 - 2026');
    expect($period['has_changes'])->toBeFalse();
});

it('resolves symbolic grades using stored outcome in student checklist', function (): void {
    config(['inertia.testing.ensure_pages_exist' => false]);
    $this->withoutMiddleware();
    GeneralSetting::query()->first()->update(['more_configs' => ['grade_release' => ['require_clearance' => false]]]);
    $this->subjectEnrollment->update(['grade' => null, 'grade_symbol' => 'A', 'grade_outcome' => 'pass']);
    app(GradeReleaseService::class)->publish($this->student, '2025 - 2026', 2, $this->admin);

    $this->actingAs($this->studentUser)->get('/student/classes')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('curriculum.'.$this->subject->academic_year.'.'.$this->subject->semester.'.0.grade', 'A')
        ->where('curriculum.'.$this->subject->academic_year.'.'.$this->subject->semester.'.0.status', 'completed'));

    $this->subjectEnrollment->update(['grade' => null, 'grade_symbol' => 'F', 'grade_outcome' => 'fail']);
    app(GradeReleaseService::class)->publish($this->student, '2025 - 2026', 2, $this->admin, 'Updated to fail');

    $this->actingAs($this->studentUser)->get('/student/classes')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('curriculum.'.$this->subject->academic_year.'.'.$this->subject->semester.'.0.status', 'failed'));
});

it('scopes grade-release clearance counts in QueryCampusAnalyticsTool to the active school', function (): void {
    $otherSchool = School::factory()->create();
    $otherStudent = Student::factory()->create(['school_id' => $otherSchool->id, 'institution_id' => $otherSchool->id]);
    app(GradeReleaseService::class)->updateClearance($otherStudent, '2025 - 2026', 2, false, 'Other school hold', $this->admin);

    app(App\Services\TenantContext::class)->setCurrentSchoolId((int) $this->student->school_id);
    $this->actingAs($this->admin);

    $overview = json_decode((string) (new App\Ai\Tools\QueryCampusAnalyticsTool)->handle(new Laravel\Ai\Tools\Request(['category' => 'overview'])), true);
    $clearance = json_decode((string) (new App\Ai\Tools\QueryCampusAnalyticsTool)->handle(new Laravel\Ai\Tools\Request(['category' => 'clearance'])), true);

    expect($overview['headline_metrics']['pending_clearances'])->toBe(0)
        ->and($clearance['clearances_recorded_this_term'])->toBe(0);
});

it('marks terminal queue failures on the matching release revision so retry can resend', function (): void {
    GeneralSetting::query()->first()->update(['more_configs' => ['grade_release' => ['require_clearance' => false], 'notification_channels' => ['enabled_channels' => ['mail', 'database']]]]);
    $service = app(GradeReleaseService::class);
    $release = $service->publish($this->student, '2025 - 2026', 2, $this->admin)['release'];
    app(App\Services\GradeReleaseNotificationService::class)->send($release, $this->student);

    $notification = new StudentGradesPublishedNotification('2025 - 2026', 2, 'mail', $release->id, $release->revision);
    $notification->failed(new RuntimeException('SMTP connection refused'));

    expect($release->fresh()->notification_status['mail'])->toBe('failed');
});

it('matches asymmetrically spaced school years accepted by the baseline migration', function (): void {
    $this->subjectEnrollment->update(['school_year' => '2025- 2026']);
    GeneralSetting::query()->first()->update(['more_configs' => ['grade_release' => ['require_clearance' => false]]]);
    $release = app(GradeReleaseService::class)->publish($this->student, '2025 - 2026', 2, $this->admin)['release'];
    expect($release->snapshot['subjects'])->toHaveKey((string) $this->subjectEnrollment->id);
});

it('does not copy a class grade from another academic period into the baseline', function (): void {
    $laterClass = Classes::factory()->create(['school_id' => $this->student->school_id, 'school_year' => '2026 - 2027', 'semester' => 1]);
    $classEnrollment = ClassEnrollment::factory()->create(['school_id' => $this->student->school_id, 'student_id' => $this->student->id, 'class_id' => $laterClass->id, 'total_average' => 95, 'grade_symbol' => null]);
    $this->subjectEnrollment->update(['grade' => null, 'grade_symbol' => null, 'class_id' => $laterClass->id, 'school_year' => '2025 - 2026', 'semester' => 2]);

    $migration = require database_path('migrations/2026_11_14_145253_create_grade_release_workflow.php');
    $migration->down();
    $migration->up();

    $release = GradeRelease::query()->where('student_id', $this->student->id)->where('school_year', '2025 - 2026')->where('semester', 2)->firstOrFail();
    $laterRelease = GradeRelease::query()->where('student_id', $this->student->id)->where('school_year', '2026 - 2027')->where('semester', 1)->firstOrFail();
    expect($release->snapshot['subjects'][(string) $this->subjectEnrollment->id]['grade'])->toBeNull()
        ->and($release->snapshot['classes'])->not->toHaveKey((string) $classEnrollment->id)
        ->and((float) $laterRelease->snapshot['classes'][(string) $classEnrollment->id]['total_average'])->toBe(95.0);
});

it('supports force publishing when some subjects are missing grades as long as at least one admin grade exists', function (): void {
    GeneralSetting::query()->first()->update(['more_configs' => ['grade_release' => ['require_clearance' => false]]]);
    $secondSubject = Subject::factory()->create([
        'course_id' => $this->student->course_id,
        'school_id' => $this->student->school_id,
        'academic_year' => $this->subject->academic_year,
        'semester' => $this->subject->semester,
    ]);
    $missingEnrollment = SubjectEnrollment::factory()->create([
        'student_id' => $this->student->id,
        'subject_id' => $secondSubject->id,
        'enrollment_id' => $this->enrollment->id,
        'school_id' => $this->student->school_id,
        'school_year' => '2025 - 2026',
        'semester' => 2,
        'grade' => null,
        'grade_symbol' => null,
        'grade_outcome' => null,
        'remarks' => 'Draft note',
    ]);

    $url = portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-releases");
    $payload = ['school_year' => '2025 - 2026', 'semester' => 2];

    // Standard publish without force still fails when a subject is missing a grade.
    $this->actingAs($this->admin)->post($url, $payload)->assertSessionHasErrors('period');

    $service = app(GradeReleaseService::class);
    $periodBefore = collect($service->periods($this->student))->firstWhere('school_year', '2025 - 2026');
    expect($periodBefore['graded'])->toBe(1)
        ->and($periodBefore['missing'])->toBe(1)
        ->and($periodBefore['can_force_publish'])->toBeTrue();

    // Force publish succeeds and releases only the admin-graded subject; ungraded subject stays hidden.
    $this->actingAs($this->admin)->post($url, [...$payload, 'force' => true])->assertSessionHasNoErrors();

    $releases = $service->releases($this->student);
    expect((float) $service->publishedSubject($this->subjectEnrollment->fresh(), $releases, $this->student)['grade'])->toBe(87.0)
        ->and($service->publishedSubject($missingEnrollment->fresh(), $releases, $this->student))->toBeNull();

    $periodAfter = collect($service->periods($this->student))->firstWhere('school_year', '2025 - 2026');
    expect($periodAfter['is_partial_release'])->toBeTrue()
        ->and($periodAfter['published_graded_count'])->toBe(1)
        ->and($periodAfter['can_force_publish'])->toBeFalse()
        ->and($periodAfter['events'][0]['forced'])->toBeTrue()
        ->and($periodAfter['events'][0]['graded_count'])->toBe(1)
        ->and($periodAfter['events'][0]['total_count'])->toBe(2);

    // Entering the second subject's grade keeps it hidden until republished.
    $missingEnrollment->update(['grade' => 92, 'grade_outcome' => 'pass']);
    $releasesFresh = $service->releases($this->student);
    expect($service->publishedSubject($missingEnrollment->fresh(), $releasesFresh, $this->student))->toBeNull()
        ->and($service->subjectVisibility($this->subjectEnrollment->fresh(), $releasesFresh, $this->student)['state'])->toBe('visible')
        ->and($service->subjectVisibility($missingEnrollment->fresh(), $releasesFresh, $this->student)['state'])->toBe('draft');

    // Republishing with a reason releases both subjects.
    $this->actingAs($this->admin)->post($url, [...$payload, 'correction_reason' => 'Added remaining subject grade'])->assertSessionHasNoErrors();
    $releasesUpdated = $service->releases($this->student);
    expect((float) $service->publishedSubject($missingEnrollment->fresh(), $releasesUpdated, $this->student)['grade'])->toBe(92.0)
        ->and(collect($service->periods($this->student))->firstWhere('school_year', '2025 - 2026')['is_partial_release'])->toBeFalse();
});

it('rejects force publish when no subject has an admin-entered grade', function (): void {
    GeneralSetting::query()->first()->update(['more_configs' => ['grade_release' => ['require_clearance' => false]]]);
    $this->subjectEnrollment->update(['grade' => null, 'grade_symbol' => null, 'grade_outcome' => null]);

    $url = portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-releases");
    $this->actingAs($this->admin)->post($url, [
        'school_year' => '2025 - 2026',
        'semester' => 2,
        'force' => true,
    ])->assertSessionHasErrors('period');

    expect(GradeRelease::query()->count())->toBe(0);
});

it('reports accurate per-subject student visibility states on the administrator student checklist', function (): void {
    config(['inertia.testing.ensure_pages_exist' => false]);
    $service = app(GradeReleaseService::class);

    // Before publishing: admin-entered grade is draft (hidden from student).
    $this->actingAs($this->admin)->get(portalUrlForAdministrators("/administrators/students/{$this->student->id}"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('student.checklist.0.semesters.0.subjects.0.visibility.state', 'draft')
            ->where('student.checklist.0.semesters.0.subjects.0.visibility.is_visible_to_student', false));

    // After publishing while clearance is required and not cleared: awaiting_clearance.
    $service->publish($this->student, '2025 - 2026', 2, $this->admin);
    expect($service->subjectVisibility($this->subjectEnrollment->fresh(), $service->releases($this->student), $this->student)['state'])
        ->toBe('awaiting_clearance');

    // Student checklist also reports clearance_blocked_periods without leaking grades.
    $this->withoutMiddleware();
    $this->actingAs($this->studentUser)->get('/student/classes')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('curriculum.'.$this->subject->academic_year.'.'.$this->subject->semester.'.0.grade', null)
        ->where('curriculum.'.$this->subject->academic_year.'.'.$this->subject->semester.'.0.release_status', 'awaiting_clearance')
        ->where('clearance_blocked_periods.0.school_year', '2025 - 2026'));

    // After granting clearance: visible.
    $service->updateClearance($this->student, '2025 - 2026', 2, true, null, $this->admin);
    expect($service->subjectVisibility($this->subjectEnrollment->fresh(), $service->releases($this->student), $this->student)['state'])
        ->toBe('visible');

    // After editing live grade without republishing: modified, showing old student-visible grade.
    $this->subjectEnrollment->update(['grade' => 95]);
    $modifiedVis = $service->subjectVisibility($this->subjectEnrollment->fresh(), $service->releases($this->student), $this->student);
    expect($modifiedVis['state'])->toBe('modified')
        ->and((float) $modifiedVis['student_grade'])->toBe(87.0);
});

it('enforces active blocking grade-release holds and surfaces blocked_by_hold visibility', function (): void {
    config(['inertia.testing.ensure_pages_exist' => false]);
    GeneralSetting::query()->first()->update(['more_configs' => ['grade_release' => ['require_clearance' => false]]]);
    $service = app(GradeReleaseService::class);
    $service->publish($this->student, '2025 - 2026', 2, $this->admin);
    expect((float) $service->publishedSubject($this->subjectEnrollment->fresh(), $service->releases($this->student), $this->student)['grade'])->toBe(87.0);

    $hold = App\Models\StudentHold::query()->create([
        'school_id' => $this->student->school_id,
        'student_id' => $this->student->id,
        'office' => 'accounting',
        'severity' => App\Models\StudentHold::SeverityBlocking,
        'title' => 'Unpaid Balance',
        'reason' => 'Outstanding tuition',
        'blocks_grade_release' => true,
        'status' => App\Models\StudentHold::StatusActive,
        'placed_by' => $this->admin->id,
        'placed_at' => now(),
    ]);

    expect($service->canViewPeriodFresh($this->student, '2025 - 2026', 2))->toBeFalse()
        ->and($service->publishedSubject($this->subjectEnrollment->fresh(), $service->releases($this->student), $this->student))->toBeNull()
        ->and($service->subjectVisibility($this->subjectEnrollment->fresh(), $service->releases($this->student), $this->student)['state'])->toBe('blocked_by_hold');

    $this->withoutMiddleware();
    $this->actingAs($this->studentUser)->get('/student/classes')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('grade_release_blocked_by_hold', true)
        ->where('curriculum.'.$this->subject->academic_year.'.'.$this->subject->semester.'.0.grade', null)
        ->where('curriculum.'.$this->subject->academic_year.'.'.$this->subject->semester.'.0.release_status', 'blocked_by_hold'));

    // Releasing the hold restores student visibility immediately.
    $hold->update(['status' => App\Models\StudentHold::StatusReleased, 'released_at' => now()]);
    expect($service->canViewPeriodFresh($this->student, '2025 - 2026', 2))->toBeTrue()
        ->and((float) $service->publishedSubject($this->subjectEnrollment->fresh(), $service->releases($this->student), $this->student)['grade'])->toBe(87.0);
});

it('retracts a published grade release with an audit reason and exposes pending_changes diffs before republishing', function (): void {
    GeneralSetting::query()->first()->update(['more_configs' => ['grade_release' => ['require_clearance' => false]]]);
    $service = app(GradeReleaseService::class);
    $service->publish($this->student, '2025 - 2026', 2, $this->admin);

    // Edit grade without republishing -> pending_changes shows 87 -> 94 diff.
    $this->subjectEnrollment->update(['grade' => 94]);
    $period = collect($service->periods($this->student))->firstWhere('school_year', '2025 - 2026');
    expect($period['has_changes'])->toBeTrue()
        ->and($period['pending_changes'])->toHaveCount(1)
        ->and($period['pending_changes'][0]['old_grade'])->toBe('87')
        ->and($period['pending_changes'][0]['new_grade'])->toBe('94')
        ->and($period['pending_changes'][0]['change_type'])->toBe('changed');

    // Retract / unpublish requires a reason and hides grades again.
    $unpublishUrl = portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-releases/unpublish");
    $this->actingAs($this->admin)->post($unpublishUrl, ['school_year' => '2025 - 2026', 'semester' => 2, 'reason' => ''])
        ->assertSessionHasErrors('reason');

    $this->actingAs($this->admin)->post($unpublishUrl, [
        'school_year' => '2025 - 2026',
        'semester' => 2,
        'reason' => 'Released prematurely',
    ])->assertSessionHasNoErrors();

    expect(GradeRelease::query()->where('student_id', $this->student->id)->count())->toBe(0)
        ->and($service->publishedSubject($this->subjectEnrollment->fresh(), $service->releases($this->student), $this->student))->toBeNull();

    $periodAfter = collect($service->periods($this->student))->firstWhere('school_year', '2025 - 2026');
    expect($periodAfter['published_at'])->toBeNull()
        ->and($periodAfter['events'][0]['event'])->toBe('unpublished')
        ->and($periodAfter['events'][0]['reason'])->toBe('Released prematurely');
});

it('wires admin portal API grade-release endpoints to GradeReleaseService', function (): void {
    GeneralSetting::query()->first()->update(['more_configs' => ['grade_release' => ['require_clearance' => false]]]);
    $class = Classes::factory()->create([
        'school_id' => $this->student->school_id,
        'subject_id' => $this->subject->id,
        'subject_code' => $this->subject->code,
        'school_year' => '2025 - 2026',
        'semester' => 2,
    ]);
    $this->subjectEnrollment->update(['class_id' => $class->id]);
    ClassEnrollment::factory()->create([
        'school_id' => $this->student->school_id,
        'student_id' => $this->student->id,
        'class_id' => $class->id,
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/grade-releases')
        ->assertOk()
        ->assertJsonPath('data.0.graded_count', 1)
        ->assertJsonPath('data.0.finalized_count', 0)
        ->assertJsonPath('data.0.is_published', false);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/grade-releases/{$class->id}/publish")
        ->assertOk()
        ->assertJsonPath('data.published_count', 1)
        ->assertJsonPath('data.is_published', true);

    expect(GradeRelease::query()->where('student_id', $this->student->id)->exists())->toBeTrue();

    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/grade-releases')
        ->assertOk()
        ->assertJsonPath('data.0.finalized_count', 1)
        ->assertJsonPath('data.0.is_published', true);
});

it('enforces authorization and tenant isolation on checklist grade update and remove routes', function (): void {
    $cashier = User::factory()->create(['role' => UserRole::Cashier, 'school_id' => $this->student->school_id]);
    $payload = [
        'enrollment_record_id' => $this->subjectEnrollment->id,
        'grade' => '90',
        'classification' => 'internal',
        'academic_year' => 1,
        'school_year' => '2025 - 2026',
        'semester' => 2,
    ];

    $this->actingAs($cashier)
        ->patch(portalUrlForAdministrators("/administrators/students/{$this->student->id}/subjects/{$this->subject->id}"), $payload)
        ->assertForbidden();

    $this->actingAs($cashier)
        ->delete(portalUrlForAdministrators("/administrators/students/{$this->student->id}/subjects/{$this->subjectEnrollment->id}"))
        ->assertForbidden();

    $otherSchool = School::factory()->create();
    $otherRegistrar = User::factory()->create(['role' => UserRole::Registrar, 'school_id' => $otherSchool->id]);
    Permission::findOrCreate('Update:Student', 'web');
    $otherRegistrar->givePermissionTo('Update:Student');

    $this->actingAs($otherRegistrar)
        ->patch(portalUrlForAdministrators("/administrators/students/{$this->student->id}/subjects/{$this->subject->id}"), $payload)
        ->assertNotFound();
});

it('supports SHS strand subjects on the administrator student checklist and exposes published retake history on student web checklist', function (): void {
    config(['inertia.testing.ensure_pages_exist' => false]);
    GeneralSetting::query()->first()->update(['more_configs' => ['grade_release' => ['require_clearance' => false]]]);

    $track = App\Models\ShsTrack::query()->create([
        'track_name' => 'Academic Track',
        'description' => 'Academic Track',
    ]);
    $strand = App\Models\ShsStrand::query()->create([
        'track_id' => $track->id,
        'strand_name' => 'STEM',
        'description' => 'Science, Technology, Engineering, and Mathematics',
    ]);
    $strandSubject = App\Models\StrandSubject::query()->create([
        'strand_id' => $strand->id,
        'code' => 'SHS-MATH11',
        'title' => 'General Mathematics',
        'grade_year' => 11,
        'semester' => 1,
    ]);
    $shsStudent = Student::factory()->create([
        'school_id' => $this->student->school_id,
        'institution_id' => $this->student->institution_id,
        'student_type' => App\Enums\StudentType::SeniorHighSchool,
        'shs_strand_id' => $strand->id,
        'course_id' => null,
    ]);
    $shsEnrollment = StudentEnrollment::factory()->create([
        'student_id' => $shsStudent->id,
        'school_id' => $shsStudent->school_id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
    ]);
    SubjectEnrollment::factory()->create([
        'student_id' => $shsStudent->id,
        'subject_id' => null,
        'enrollment_id' => $shsEnrollment->id,
        'school_id' => $shsStudent->school_id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'external_subject_code' => 'SHS-MATH11',
        'external_subject_title' => 'General Mathematics',
        'grade' => 91,
        'grade_outcome' => 'pass',
    ]);

    $this->actingAs($this->admin)->get(portalUrlForAdministrators("/administrators/students/{$shsStudent->id}"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('student.checklist.0.year', 11)
            ->where('student.checklist.0.semesters.0.subjects.0.code', 'SHS-MATH11')
            ->where('student.checklist.0.semesters.0.subjects.0.visibility.state', 'draft'));

    // Also verify published retake history appears on /student/classes for college student.
    $retake = SubjectEnrollment::factory()->create([
        'student_id' => $this->student->id,
        'subject_id' => $this->subject->id,
        'enrollment_id' => $this->enrollment->id,
        'school_id' => $this->student->school_id,
        'school_year' => '2024 - 2025',
        'semester' => 2,
        'grade' => 70,
        'grade_outcome' => 'fail',
    ]);
    $service = app(GradeReleaseService::class);
    $service->publish($this->student, '2024 - 2025', 2, $this->admin);
    $service->publish($this->student, '2025 - 2026', 2, $this->admin);

    $this->withoutMiddleware();
    $this->actingAs($this->studentUser)->get('/student/classes')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('curriculum.'.$this->subject->academic_year.'.'.$this->subject->semester.'.0.retake_count', 1)
        ->has('curriculum.'.$this->subject->academic_year.'.'.$this->subject->semester.'.0.history', 2));
});

it('allows direct student grade visibility gated only by clearance when require_publish is disabled in global settings', function (): void {
    config(['inertia.testing.ensure_pages_exist' => false]);
    $superAdmin = User::factory()->create(['role' => UserRole::SuperAdmin]);

    $this->actingAs($superAdmin)
        ->put(portalUrlForAdministrators('/administrators/system-management/grade-release'), [
            'require_clearance' => true,
            'require_publish' => false,
            'allow_partial_publish' => true,
            'enforce_grade_holds' => true,
        ])
        ->assertSessionHasNoErrors();

    $service = app(GradeReleaseService::class);
    expect($service->config())->toBe([
        'require_clearance' => true,
        'require_publish' => false,
        'allow_partial_publish' => true,
        'enforce_grade_holds' => true,
    ]);

    // Add a second subject with NO admin grade, plus a linked class with a different raw class result.
    $secondSubject = Subject::factory()->create([
        'course_id' => $this->student->course_id,
        'school_id' => $this->student->school_id,
        'academic_year' => $this->subject->academic_year,
        'semester' => $this->subject->semester,
    ]);
    $ungradedEnrollment = SubjectEnrollment::factory()->create([
        'student_id' => $this->student->id,
        'subject_id' => $secondSubject->id,
        'enrollment_id' => $this->enrollment->id,
        'school_id' => $this->student->school_id,
        'school_year' => '2025 - 2026',
        'semester' => 2,
        'grade' => null,
        'grade_symbol' => null,
    ]);
    $class = Classes::factory()->create([
        'school_id' => $this->student->school_id,
        'subject_id' => $this->subject->id,
        'school_year' => '2025 - 2026',
        'semester' => 2,
    ]);
    $this->subjectEnrollment->update(['class_id' => $class->id]);
    $classEnrollment = ClassEnrollment::factory()->create([
        'school_id' => $this->student->school_id,
        'student_id' => $this->student->id,
        'class_id' => $class->id,
        'finals_grade' => 99,
        'total_average' => 98,
    ]);

    // No GradeRelease row exists at all; before clearance, grade is hidden and marked awaiting_clearance.
    expect(GradeRelease::query()->count())->toBe(0)
        ->and($service->publishedSubject($this->subjectEnrollment->fresh(), $service->releases($this->student), $this->student))->toBeNull()
        ->and($service->publishedClass($classEnrollment->fresh(), $service->releases($this->student), $this->student))->toBeNull()
        ->and($service->subjectVisibility($this->subjectEnrollment->fresh(), $service->releases($this->student), $this->student)['state'])->toBe('awaiting_clearance');

    $this->withoutMiddleware();
    $this->actingAs($this->studentUser)->get('/student/classes')->assertOk()->assertInertia(function (AssertableInertia $page) use ($secondSubject): void {
        $page->where('clearance_blocked_periods.0.school_year', '2025 - 2026');
        $rows = collect(data_get($page->toArray(), 'props.curriculum.'.$this->subject->academic_year.'.'.$this->subject->semester, []));
        $gradedRow = $rows->firstWhere('id', $this->subject->id);
        $ungradedRow = $rows->firstWhere('id', $secondSubject->id);

        expect($gradedRow)->not->toBeNull()
            ->and($gradedRow['grade'])->toBeNull()
            ->and($gradedRow['release_status'])->toBe('awaiting_clearance')
            ->and($ungradedRow)->not->toBeNull()
            ->and($ungradedRow['release_status'])->toBe('not_released');
    });

    // Once clearance is approved, admin-entered grade is IMMEDIATELY visible without publishing or completing the second subject!
    $service->updateClearance($this->student, '2025 - 2026', 2, true, 'Cleared', $this->admin);
    $releases = $service->releases($this->student);
    expect(GradeRelease::query()->count())->toBe(0)
        ->and((float) $service->publishedSubject($this->subjectEnrollment->fresh(), $releases, $this->student)['grade'])->toBe(87.0)
        ->and((float) $service->publishedClass($classEnrollment->fresh(), $releases, $this->student)['total_average'])->toBe(87.0)
        ->and($service->publishedSubject($ungradedEnrollment->fresh(), $releases, $this->student))->toBeNull()
        ->and($service->subjectVisibility($this->subjectEnrollment->fresh(), $releases, $this->student)['state'])->toBe('visible')
        ->and($service->subjectVisibility($ungradedEnrollment->fresh(), $releases, $this->student)['state'])->toBe('no_grade');
});

it('respects allow_partial_publish and enforce_grade_holds global settings', function (): void {
    $superAdmin = User::factory()->create(['role' => UserRole::SuperAdmin]);

    // Disable partial force publishing and disable hold enforcement.
    $this->actingAs($superAdmin)
        ->put(portalUrlForAdministrators('/administrators/system-management/grade-release'), [
            'require_clearance' => false,
            'require_publish' => true,
            'allow_partial_publish' => false,
            'enforce_grade_holds' => false,
        ])
        ->assertSessionHasNoErrors();

    $secondSubject = Subject::factory()->create(['course_id' => $this->student->course_id, 'school_id' => $this->student->school_id]);
    $missing = SubjectEnrollment::factory()->create([
        'student_id' => $this->student->id,
        'subject_id' => $secondSubject->id,
        'enrollment_id' => $this->enrollment->id,
        'school_id' => $this->student->school_id,
        'school_year' => '2025 - 2026',
        'semester' => 2,
        'grade' => null,
        'grade_symbol' => null,
    ]);

    // Force publish is rejected when allow_partial_publish is false.
    $url = portalUrlForAdministrators("/administrators/students/{$this->student->id}/grade-releases");
    $this->actingAs($this->admin)->post($url, [
        'school_year' => '2025 - 2026',
        'semester' => 2,
        'force' => true,
    ])->assertSessionHasErrors('period');

    // Fill missing grade, publish, and place a blocking grade-release hold -> student STILL sees grade when enforce_grade_holds is false.
    $missing->update(['grade' => 88, 'grade_outcome' => 'pass']);
    $service = app(GradeReleaseService::class);
    $service->publish($this->student, '2025 - 2026', 2, $this->admin);
    App\Models\StudentHold::query()->create([
        'school_id' => $this->student->school_id,
        'student_id' => $this->student->id,
        'office' => 'accounting',
        'severity' => App\Models\StudentHold::SeverityBlocking,
        'title' => 'Balance Hold',
        'reason' => 'Unpaid balance',
        'blocks_grade_release' => true,
        'status' => App\Models\StudentHold::StatusActive,
        'placed_by' => $this->admin->id,
        'placed_at' => now(),
    ]);

    expect($service->canViewPeriodFresh($this->student, '2025 - 2026', 2))->toBeTrue()
        ->and((float) $service->publishedSubject($this->subjectEnrollment->fresh(), $service->releases($this->student), $this->student)['grade'])->toBe(87.0);
});

it('returns exact class grade release status beyond the latest 25 classes', function (): void {
    $class = Classes::factory()->create([
        'school_id' => $this->student->school_id,
        'subject_id' => $this->subject->id,
        'subject_code' => $this->subject->code,
        'school_year' => '2025 - 2026',
        'semester' => 2,
    ]);
    Classes::factory()->count(25)->sequence(fn ($row): array => ['section' => 'S'.$row->index])->create([
        'school_id' => $this->student->school_id,
        'subject_id' => $this->subject->id,
        'subject_code' => $this->subject->code,
        'school_year' => '2025 - 2026',
        'semester' => 2,
        'room_id' => $class->room_id,
        'faculty_id' => $class->faculty_id,
    ]);
    $this->subjectEnrollment->update(['class_id' => $class->id]);
    ClassEnrollment::factory()->create([
        'school_id' => $this->student->school_id,
        'student_id' => $this->student->id,
        'class_id' => $class->id,
        'status' => true,
        'enrollment_status' => ClassEnrollment::STATUS_ENROLLED,
        'is_grades_finalized' => true,
        'is_grades_verified' => true,
    ]);
    foreach ([ClassEnrollment::STATUS_DROPPED, ClassEnrollment::STATUS_WITHDRAWN] as $status) {
        $inactiveStudent = Student::factory()->create(['school_id' => $this->student->school_id]);
        ClassEnrollment::factory()->create([
            'school_id' => $this->student->school_id,
            'student_id' => $inactiveStudent->id,
            'class_id' => $class->id,
            'status' => false,
            'enrollment_status' => $status,
            'is_grades_finalized' => true,
            'is_grades_verified' => true,
        ]);
    }
    $url = "/api/v1/admin/grade-releases/{$class->id}";
    $this->actingAs($this->admin, 'sanctum')
        ->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.id', (string) $class->id)
        ->assertJsonPath('data.school_year', '2025 - 2026')
        ->assertJsonPath('data.semester', 2)
        ->assertJsonPath('data.enrolled_count', 1)
        ->assertJsonPath('data.linked_subject_count', 1)
        ->assertJsonPath('data.graded_count', 1)
        ->assertJsonPath('data.finalized_count', 1)
        ->assertJsonPath('data.verified_count', 1)
        ->assertJsonPath('data.is_published', false)
        ->assertJsonPath('data.published_count', 0);

    $snapshot = ['subjects' => [(string) $this->subjectEnrollment->id => ['grade' => 87]]];
    $release = GradeRelease::query()->create([
        'student_id' => $this->student->id,
        'school_year' => '2025-2026',
        'semester' => 1,
        'snapshot' => $snapshot,
        'revision' => 1,
        'published_at' => now(),
        'published_by' => $this->admin->id,
    ]);
    $this->getJson($url)->assertOk()->assertJsonPath('data.published_count', 0);

    $release->update(['semester' => 2]);
    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.published_count', 1)
        ->assertJsonPath('data.is_published', true)
        ->assertJsonPath('data.requires_publish', true)
        ->assertJsonMissingPath('data.snapshot');

    $secondSubject = Subject::factory()->create([
        'course_id' => $this->student->course_id,
        'school_id' => $this->student->school_id,
    ]);
    $secondAttempt = SubjectEnrollment::factory()->create([
        'student_id' => $this->student->id,
        'enrollment_id' => $this->enrollment->id,
        'school_id' => $this->student->school_id,
        'subject_id' => $secondSubject->id,
        'class_id' => $class->id,
        'school_year' => '2025 - 2026',
        'semester' => 2,
        'grade' => 91,
        'grade_symbol' => null,
    ]);
    $this->getJson($url)->assertOk()->assertJsonPath('data.published_count', 0);
    $snapshot['subjects'][(string) $secondAttempt->id] = ['grade' => 91];
    $release->update(['snapshot' => $snapshot]);
    $this->getJson($url)->assertOk()->assertJsonPath('data.published_count', 1);

    $sibling = Classes::query()->where('id', '>', $class->id)->firstOrFail();
    $this->subjectEnrollment->update(['class_id' => $sibling->id]);
    $secondAttempt->update(['class_id' => $sibling->id]);
    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.linked_subject_count', 0)
        ->assertJsonPath('data.published_count', 0)
        ->assertJsonPath('data.is_published', false);
});

it('keeps exact class grade release status inside academic roles and tenant scope', function (): void {
    $class = Classes::factory()->create([
        'school_id' => $this->student->school_id,
        'subject_id' => $this->subject->id,
    ]);
    $url = "/api/v1/admin/grade-releases/{$class->id}";
    $cashier = User::factory()->create(['role' => UserRole::Cashier, 'school_id' => $this->student->school_id]);
    $this->actingAs($cashier, 'sanctum')->getJson($url)->assertForbidden();

    $otherSchool = School::factory()->create();
    $otherRegistrar = User::factory()->create(['role' => UserRole::Registrar, 'school_id' => $otherSchool->id]);
    $this->actingAs($otherRegistrar, 'sanctum')->getJson($url)->assertNotFound();
});
