<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Features\Toggles\StudentInformationUpdates;
use App\Http\Controllers\Api\V1\Auth\MobileMfaController;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UpdateMobileFacultyProfileRequest;
use App\Http\Requests\Api\V1\UpdateMobileProfileRequest;
use App\Http\Requests\Api\V1\UpdateMobileStudentProfileRequest;
use App\Http\Requests\Api\V1\UploadMobileAvatarRequest;
use App\Models\Faculty;
use App\Models\Student;
use App\Models\User;
use App\Services\Auth\AccountEmailChangeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;
use Throwable;

final class ProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return response()->json([
            'data' => $this->buildProfilePayload($user),
        ]);
    }

    public function update(UpdateMobileProfileRequest $request, AccountEmailChangeService $emailChanges): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $validated = $request->validated();
        $previousEmail = (string) $user->email;

        $restrictedStudentFields = [
            'first_name',
            'middle_name',
            'last_name',
            'birth_date',
            'gender',
            'civil_status',
            'nationality',
            'religion',
        ];
        if (
            $user->isStudentRole()
            && array_intersect($restrictedStudentFields, array_keys($validated)) !== []
            && ! Feature::for($user)->active(StudentInformationUpdates::class)
        ) {
            abort(403, 'Student information updates are currently disabled.');
        }

        $wantsEmailChange = array_key_exists('email', $validated)
            && is_string($validated['email'])
            && $emailChanges->isEmailChange($user, $validated['email']);
        $reauthContext = [];
        $linkedStudent = $user->isStudentRole()
            ? Student::withoutSchoolScope()->where('user_id', $user->id)->first()
            : null;
        $linkedFaculty = $user->isFaculty()
            ? $this->findFacultyForUser($user, $previousEmail)
            : null;

        if ($wantsEmailChange) {
            $reauthContext = $emailChanges->prepareEmailChange(
                $user,
                (string) $validated['email'],
                $request,
                $linkedStudent?->id,
                $linkedFaculty?->id,
            );
        }

        $userFields = [
            'name',
            'phone',
            'address',
            'city',
            'state',
            'country',
            'postal_code',
            'bio',
            'website',
        ];

        $userUpdates = [];
        foreach ($userFields as $field) {
            if (array_key_exists($field, $validated)) {
                $userUpdates[$field] = $validated[$field];
            }
        }

        $pendingChange = null;

        DB::transaction(function () use ($user, $userUpdates, $validated, $linkedStudent, $linkedFaculty, $wantsEmailChange, $emailChanges, $request, $reauthContext, &$pendingChange): void {
            if ($userUpdates !== []) {
                $user->fill($userUpdates);
                $user->save();
            }

            if ($linkedStudent instanceof Student) {
                $studentUpdates = [];

                if (array_key_exists('student_phone', $validated)) {
                    $studentUpdates['phone'] = $validated['student_phone'];
                } elseif (array_key_exists('phone', $validated)) {
                    $studentUpdates['phone'] = $validated['phone'];
                }

                if (array_key_exists('student_address', $validated)) {
                    $studentUpdates['address'] = $validated['student_address'];
                } elseif (
                    array_key_exists('address', $validated)
                    || array_key_exists('city', $validated)
                    || array_key_exists('state', $validated)
                    || array_key_exists('country', $validated)
                ) {
                    $joinedAddress = implode(', ', array_filter([
                        $user->address,
                        $user->city,
                        $user->state,
                        $user->country,
                    ], static fn (mixed $v): bool => is_string($v) && mb_trim($v) !== ''));

                    $studentUpdates['address'] = $joinedAddress !== '' ? $joinedAddress : null;
                }

                foreach (['first_name', 'middle_name', 'last_name', 'birth_date', 'gender', 'civil_status', 'nationality', 'religion'] as $studentField) {
                    if (array_key_exists($studentField, $validated)) {
                        $studentUpdates[$studentField] = $validated[$studentField];
                    }
                }

                if ($studentUpdates !== []) {
                    $linkedStudent->fill($studentUpdates);
                    $linkedStudent->save();
                }
            }

            if ($linkedFaculty instanceof Faculty) {
                $facultyUpdates = [];

                if (array_key_exists('faculty_phone_number', $validated)) {
                    $facultyUpdates['phone_number'] = $validated['faculty_phone_number'];
                } elseif (array_key_exists('phone', $validated)) {
                    $facultyUpdates['phone_number'] = $validated['phone'];
                }

                if (array_key_exists('address', $validated)) {
                    $facultyUpdates['address_line1'] = $validated['address'];
                }

                if (array_key_exists('faculty_department', $validated)) {
                    $facultyUpdates['department'] = $validated['faculty_department'];
                }

                if (array_key_exists('faculty_office_hours', $validated)) {
                    $facultyUpdates['office_hours'] = $validated['faculty_office_hours'];
                }

                if (array_key_exists('faculty_biography', $validated)) {
                    $facultyUpdates['biography'] = $validated['faculty_biography'];
                }

                if ($facultyUpdates !== []) {
                    $linkedFaculty->fill($facultyUpdates);
                    $linkedFaculty->save();
                }
            }

            if ($wantsEmailChange) {
                $pendingChange = $emailChanges->createPendingRequest(
                    $user,
                    (string) $validated['email'],
                    $request,
                    $reauthContext,
                );
            }
        });

        if ($pendingChange !== null) {
            $emailChanges->dispatchNotifications($user, $pendingChange, $request, guard: 'sanctum');
        }

        /** @var User $freshUser */
        $freshUser = $user->fresh() ?? $user;

        return response()->json([
            'message' => $pendingChange !== null
                ? 'Profile updated. Please confirm the verification link sent to your new email address before the change takes effect.'
                : 'Profile updated successfully.',
            'email_change_pending' => $pendingChange !== null,
            'data' => $this->buildProfilePayload($freshUser),
        ]);
    }

    public function updateStudent(UpdateMobileStudentProfileRequest $request, AccountEmailChangeService $emailChanges): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403, 'Student access is required.');

        if (! Feature::for($user)->active(StudentInformationUpdates::class)) {
            abort(403, 'Student information updates are currently disabled.');
        }

        $student = Student::withoutSchoolScope()
            ->where('user_id', $user->id)
            ->first();

        if (! $student instanceof Student) {
            return response()->json([
                'error' => true,
                'message' => 'Student record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $validated = $request->validated();
        $wantsEmailChange = array_key_exists('email', $validated)
            && is_string($validated['email'])
            && $emailChanges->isEmailChange($user, $validated['email']);
        $reauthContext = [];

        if ($wantsEmailChange) {
            $reauthContext = $emailChanges->prepareEmailChange(
                $user,
                (string) $validated['email'],
                $request,
                $student->id,
            );
        }

        $pendingChange = null;

        DB::transaction(function () use ($user, $student, $validated, $wantsEmailChange, $emailChanges, $request, $reauthContext, &$pendingChange): void {
            $directFields = [
                'first_name',
                'middle_name',
                'last_name',
                'phone',
                'address',
                'civil_status',
                'nationality',
                'religion',
                'emergency_contact',
                'birth_date',
                'gender',
            ];

            $studentUpdates = [];
            foreach ($directFields as $field) {
                if (array_key_exists($field, $validated)) {
                    $studentUpdates[$field] = $validated[$field];
                }
            }

            $contactUpdates = $this->extractContactUpdates($validated);
            if (
                ! array_key_exists('emergency_contact', $studentUpdates)
                && array_key_exists('emergency_contact_phone', $contactUpdates)
            ) {
                $studentUpdates['emergency_contact'] = $contactUpdates['emergency_contact_phone'];
            }

            if ($studentUpdates !== []) {
                $student->fill($studentUpdates);
                $student->save();
            }

            if ($contactUpdates !== []) {
                $contactId = $this->upsertRelatedRecord(
                    $student,
                    'student_contacts',
                    $student->student_contact_id,
                    $contactUpdates,
                );
                if ($contactId !== null && $student->student_contact_id !== $contactId) {
                    $student->student_contact_id = $contactId;
                }
            }

            $educationUpdates = $this->extractEducationUpdates($validated);
            if ($educationUpdates !== []) {
                $educationId = $this->upsertRelatedRecord(
                    $student,
                    'student_education_info',
                    $student->student_education_id,
                    $educationUpdates,
                );
                if ($educationId !== null && $student->student_education_id !== $educationId) {
                    $student->student_education_id = $educationId;
                }
            }

            $parentUpdates = $this->extractParentUpdates($validated);
            if ($parentUpdates !== []) {
                $parentId = $this->upsertRelatedRecord(
                    $student,
                    'student_parents_info',
                    $student->student_parent_info,
                    $parentUpdates,
                );
                if ($parentId !== null && $student->student_parent_info !== $parentId) {
                    $student->student_parent_info = $parentId;
                }
            }

            if ($student->isDirty(['student_contact_id', 'student_education_id', 'student_parent_info'])) {
                $student->save();
            }

            if ($wantsEmailChange) {
                $pendingChange = $emailChanges->createPendingRequest(
                    $user,
                    (string) $validated['email'],
                    $request,
                    $reauthContext,
                );
            }
        });

        if ($pendingChange !== null) {
            $emailChanges->dispatchNotifications($user, $pendingChange, $request, guard: 'sanctum');
        }

        /** @var User $freshUser */
        $freshUser = $user->fresh() ?? $user;

        return response()->json([
            'message' => $pendingChange !== null
                ? 'Student profile updated. Please confirm the verification link sent to your new email address before the change takes effect.'
                : 'Student profile updated successfully.',
            'email_change_pending' => $pendingChange !== null,
            'data' => $this->buildProfilePayload($freshUser),
        ]);
    }

    public function updateFaculty(UpdateMobileFacultyProfileRequest $request, AccountEmailChangeService $emailChanges): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isFaculty(), 403, 'Faculty access is required.');

        $previousEmail = (string) $user->email;
        $faculty = $this->findFacultyForUser($user, $previousEmail);

        if (! $faculty instanceof Faculty) {
            return response()->json([
                'error' => true,
                'message' => 'Faculty record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $validated = $request->validated();
        $wantsEmailChange = array_key_exists('email', $validated)
            && is_string($validated['email'])
            && $emailChanges->isEmailChange($user, $validated['email']);
        $reauthContext = [];

        if ($wantsEmailChange) {
            $reauthContext = $emailChanges->prepareEmailChange(
                $user,
                (string) $validated['email'],
                $request,
                ignoreFacultyId: $faculty->id,
            );
        }

        $pendingChange = null;

        DB::transaction(function () use ($user, $faculty, $validated, $wantsEmailChange, $emailChanges, $request, $reauthContext, &$pendingChange): void {
            $facultyFields = [
                'first_name',
                'middle_name',
                'last_name',
                'phone_number',
                'department',
                'office_hours',
                'birth_date',
                'address_line1',
                'biography',
                'education',
                'courses_taught',
                'gender',
                'age',
            ];

            $facultyUpdates = [];
            foreach ($facultyFields as $field) {
                if (array_key_exists($field, $validated)) {
                    $facultyUpdates[$field] = $validated[$field];
                }
            }

            if ($facultyUpdates !== []) {
                $faculty->fill($facultyUpdates);
                $faculty->save();
            }

            if ($wantsEmailChange) {
                $pendingChange = $emailChanges->createPendingRequest(
                    $user,
                    (string) $validated['email'],
                    $request,
                    $reauthContext,
                );
            }
        });

        if ($pendingChange !== null) {
            $emailChanges->dispatchNotifications($user, $pendingChange, $request, guard: 'sanctum');
        }

        /** @var User $freshUser */
        $freshUser = $user->fresh() ?? $user;

        return response()->json([
            'message' => $pendingChange !== null
                ? 'Faculty profile updated. Please confirm the verification link sent to your new email address before the change takes effect.'
                : 'Faculty profile updated successfully.',
            'email_change_pending' => $pendingChange !== null,
            'data' => $this->buildProfilePayload($freshUser),
        ]);
    }

    public function uploadAvatar(UploadMobileAvatarRequest $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $file = $request->file('avatar');
        abort_unless($file instanceof UploadedFile, 422, 'Please choose a valid photo to upload.');

        $extension = mb_strtolower((string) ($file->extension() ?: $file->getClientOriginalExtension() ?: 'jpg'));
        if (! in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            $extension = 'jpg';
        }

        $filename = 'avatar-'.$user->id.'-'.time().'-'.Str::lower(Str::random(8)).'.'.$extension;
        $path = "avatars/{$filename}";

        $stored = Storage::put($path, $file->getContent(), 'public');
        if (! $stored) {
            return response()->json([
                'error' => true,
                'message' => 'Unable to store your profile photo right now. Please try again.',
                'code' => 'AVATAR_STORE_FAILED',
            ], 500);
        }

        $defaultDisk = (string) config('filesystems.default', 'public');
        $r2BaseUrl = mb_rtrim((string) config('filesystems.disks.r2.url', ''), '/');
        $rawUrl = ($defaultDisk === 'r2' && $r2BaseUrl !== '')
            ? $r2BaseUrl.'/'.$path
            : Storage::url($path);
        $storedUrl = $this->resolvePublicAssetUrl($rawUrl) ?? $rawUrl;

        $previousAvatarUrl = $user->avatar_url;
        $oldManagedPath = $this->extractManagedAvatarPath($previousAvatarUrl);

        try {
            DB::transaction(function () use ($user, $storedUrl): void {
                $user->forceFill(['avatar_url' => $storedUrl])->save();

                if ($user->isFaculty()) {
                    $faculty = $this->findFacultyForUser($user, (string) $user->email);
                    if ($faculty instanceof Faculty) {
                        $faculty->forceFill(['photo_url' => $storedUrl])->save();
                    }
                }
            });
        } catch (Throwable $exception) {
            Storage::delete($path);

            throw $exception;
        }

        if ($oldManagedPath !== null && $oldManagedPath !== $path) {
            Storage::delete($oldManagedPath);
        }

        /** @var User $freshUser */
        $freshUser = $user->fresh() ?? $user;

        return response()->json([
            'message' => 'Profile photo updated successfully.',
            'avatar_url' => $this->resolvePublicAssetUrl($freshUser->avatar_url),
            'data' => $this->buildProfilePayload($freshUser),
        ]);
    }

    public function deleteAvatar(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $previousAvatarUrl = $user->avatar_url;
        $oldManagedPath = $this->extractManagedAvatarPath($previousAvatarUrl);

        DB::transaction(function () use ($user, $previousAvatarUrl, $oldManagedPath): void {
            $user->forceFill(['avatar_url' => null])->save();

            if ($user->isFaculty()) {
                $faculty = $this->findFacultyForUser($user, (string) $user->email);
                if (
                    $faculty instanceof Faculty
                    && $faculty->photo_url !== null
                    && (
                        $faculty->photo_url === $previousAvatarUrl
                        || ($oldManagedPath !== null && $this->extractManagedAvatarPath($faculty->photo_url) === $oldManagedPath)
                    )
                ) {
                    $faculty->forceFill(['photo_url' => null])->save();
                }
            }
        });

        if ($oldManagedPath !== null) {
            Storage::delete($oldManagedPath);
        }

        /** @var User $freshUser */
        $freshUser = $user->fresh() ?? $user;

        return response()->json([
            'message' => 'Profile photo removed successfully.',
            'avatar_url' => null,
            'data' => $this->buildProfilePayload($freshUser),
        ]);
    }

    /**
     * GET /api/v1/profile/calendar-feed
     *
     * Returns the user's personalized live webcal:// & https:// ICS calendar feed URLs.
     */
    public function calendarFeed(
        Request $request,
        \App\Services\CalendarFeedService $calendarFeedService,
        \App\Services\ApplicationIntegrationSettingsService $integrationSettings,
    ): JsonResponse {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $allowed = $integrationSettings->isCalendarFeedAllowedFor($user);
        if (! $allowed) {
            return response()->json([
                'data' => [
                    'enabled' => false,
                    'feed_url' => null,
                    'webcal_url' => null,
                ],
            ]);
        }

        return response()->json([
            'data' => [
                'enabled' => true,
                'feed_url' => $calendarFeedService->getFeedUrl($user),
                'webcal_url' => $calendarFeedService->getWebcalUrl($user),
            ],
        ]);
    }

    /**
     * POST /api/v1/profile/calendar-feed/regenerate
     */
    public function regenerateCalendarFeed(
        Request $request,
        \App\Services\CalendarFeedService $calendarFeedService,
        \App\Services\ApplicationIntegrationSettingsService $integrationSettings,
    ): JsonResponse {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        if (! $integrationSettings->isCalendarFeedAllowedFor($user)) {
            return response()->json([
                'error' => true,
                'message' => 'Calendar subscription feeds are disabled by the administrator.',
            ], 403);
        }

        $calendarFeedService->rotateToken($user);

        return response()->json([
            'message' => 'Calendar feed link regenerated. Previous links have been invalidated.',
            'data' => [
                'enabled' => true,
                'feed_url' => $calendarFeedService->getFeedUrl($user),
                'webcal_url' => $calendarFeedService->getWebcalUrl($user),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildProfilePayload(User $user): array
    {
        $faculty = $this->findFacultyForUser($user, (string) $user->email);
        $student = Student::withoutSchoolScope()
            ->where('user_id', $user->id)
            ->with([
                'studentContactsInfo',
                'studentEducationInfo',
                'studentParentInfo',
                'Course' => static fn ($query) => $query->withoutSchoolScope(),
            ])
            ->first();

        $formattedAcademicYear = null;
        if ($student instanceof Student) {
            try {
                $formattedAcademicYear = $student->formatted_academic_year;
            } catch (Throwable) {
                $formattedAcademicYear = $student->academic_year !== null ? 'Year '.$student->academic_year : null;
            }
        }

        return [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'email_verified' => $user->email_verified_at !== null,
                'pending_email_change' => app(AccountEmailChangeService::class)->pendingPayload($user),
                'role' => $user->role?->value ?? 'user',
                'avatar_url' => $this->resolvePublicAssetUrl($user->avatar_url),
                'phone' => $user->phone,
                'address' => $user->address,
                'city' => $user->city,
                'state' => $user->state,
                'country' => $user->country,
                'postal_code' => $user->postal_code,
                'bio' => $user->bio,
                'website' => $user->website,
                'department' => $user->department_profile ?? $user->department,
                'position' => $user->position,
            ],
            'faculty' => $faculty instanceof Faculty ? [
                'id' => $faculty->id,
                'faculty_id_number' => $faculty->faculty_id_number,
                'first_name' => $faculty->first_name,
                'last_name' => $faculty->last_name,
                'middle_name' => $faculty->middle_name,
                'email' => $faculty->email,
                'phone_number' => $faculty->phone_number,
                'department' => $faculty->department,
                'office_hours' => $faculty->office_hours,
                'birth_date' => $faculty->birth_date?->format('Y-m-d'),
                'address_line1' => $faculty->address_line1,
                'biography' => $faculty->biography,
                'education' => $faculty->education,
                'courses_taught' => $faculty->courses_taught,
                'photo_url' => $this->resolvePublicAssetUrl($faculty->photo_url),
                'gender' => $faculty->gender,
                'age' => $faculty->age,
            ] : null,
            'student' => $student instanceof Student ? [
                'id' => $student->id,
                'student_id' => $student->student_id,
                'first_name' => $student->first_name,
                'last_name' => $student->last_name,
                'middle_name' => $student->middle_name,
                'email' => $student->email,
                'phone' => $student->phone,
                'address' => $student->address,
                'civil_status' => $student->civil_status,
                'nationality' => $student->nationality,
                'religion' => $student->religion,
                'emergency_contact' => $student->emergency_contact,
                'birth_date' => $student->birth_date?->format('Y-m-d'),
                'gender' => $student->gender,
                'academic_year' => $student->academic_year,
                'formatted_academic_year' => $formattedAcademicYear,
                'course' => $student->Course ? [
                    'id' => $student->Course->id,
                    'code' => $student->Course->code,
                    'title' => $student->Course->title,
                ] : null,
                'contacts' => [
                    'emergency_contact_name' => $student->studentContactsInfo?->emergency_contact_name,
                    'emergency_contact_phone' => $student->studentContactsInfo?->emergency_contact_phone,
                    'emergency_contact_relationship' => $student->studentContactsInfo?->emergency_contact_relationship,
                    'facebook' => $student->studentContactsInfo?->facebook,
                    'personal_contact' => $student->studentContactsInfo?->personal_contact,
                ],
                'education' => [
                    'elementary_school' => $student->studentEducationInfo?->elementary_school,
                    'elementary_year_graduated' => $student->studentEducationInfo?->elementary_year_graduated,
                    'high_school' => $student->studentEducationInfo?->high_school,
                    'high_school_year_graduated' => $student->studentEducationInfo?->high_school_year_graduated,
                    'senior_high_school' => $student->studentEducationInfo?->senior_high_school,
                    'senior_high_year_graduated' => $student->studentEducationInfo?->senior_high_year_graduated,
                ],
                'parents' => [
                    'father_name' => $student->studentParentInfo?->father_name,
                    'mother_name' => $student->studentParentInfo?->mother_name,
                ],
            ] : null,
            'mfa' => MobileMfaController::buildMfaPayload($user),
        ];
    }

    private function findFacultyForUser(User $user, string $email): ?Faculty
    {
        if (filled($user->record_id) && Str::isUuid((string) $user->record_id)) {
            $byRecordId = Faculty::withoutSchoolScope()->find((string) $user->record_id);
            if ($byRecordId instanceof Faculty) {
                return $byRecordId;
            }
        }

        $query = Faculty::withoutSchoolScope()
            ->whereRaw('LOWER(email) = ?', [mb_strtolower(mb_trim($email))]);

        if ($user->school_id !== null) {
            return $query
                ->where(static function ($scope) use ($user): void {
                    $scope->where('school_id', $user->school_id)->orWhereNull('school_id');
                })
                ->orderByRaw('CASE WHEN school_id = ? THEN 0 ELSE 1 END', [$user->school_id])
                ->first();
        }

        return $query->first();
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function extractContactUpdates(array $validated): array
    {
        $fields = [
            'personal_contact',
            'facebook',
            'twitter',
            'instagram',
            'linkedin',
            'emergency_contact_name',
            'emergency_contact_phone',
            'emergency_contact_relationship',
        ];

        $updates = $this->extractFlatOrNested($validated, 'contacts', $fields);

        if (array_key_exists('facebook', $updates)) {
            $updates['facebook_contact'] = $updates['facebook'];
        }

        return $updates;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function extractEducationUpdates(array $validated): array
    {
        $fields = [
            'elementary_school',
            'elementary_year_graduated',
            'high_school',
            'high_school_year_graduated',
            'senior_high_school',
            'senior_high_year_graduated',
            'college_school',
            'college_course',
            'college_year_graduated',
            'vocational_school',
            'vocational_course',
            'vocational_year_graduated',
        ];

        $updates = $this->extractFlatOrNested($validated, 'education', $fields);

        $aliases = [
            'elementary_year_graduated' => 'elementary_graduate_year',
            'high_school' => 'junior_high_school_name',
            'high_school_year_graduated' => 'junior_high_graduation_year',
            'senior_high_school' => 'senior_high_name',
            'senior_high_year_graduated' => 'senior_high_graduate_year',
        ];

        foreach ($aliases as $source => $alias) {
            if (array_key_exists($source, $updates)) {
                $updates[$alias] = $updates[$source];
            }
        }

        return $updates;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function extractParentUpdates(array $validated): array
    {
        $fields = [
            'father_name',
            'father_occupation',
            'father_contact',
            'father_email',
            'mother_name',
            'mother_occupation',
            'mother_contact',
            'mother_email',
            'guardian_name',
            'guardian_relationship',
            'guardian_contact',
            'guardian_email',
            'family_address',
        ];

        $updates = $this->extractFlatOrNested($validated, 'parents', $fields);

        if (array_key_exists('father_name', $updates)) {
            $updates['fathers_name'] = $updates['father_name'];
        }

        if (array_key_exists('mother_name', $updates)) {
            $updates['mothers_name'] = $updates['mother_name'];
        }

        return $updates;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private function extractFlatOrNested(array $validated, string $nestedKey, array $fields): array
    {
        $nested = is_array($validated[$nestedKey] ?? null) ? $validated[$nestedKey] : [];
        $updates = [];

        foreach ($fields as $field) {
            if (array_key_exists($field, $validated)) {
                $updates[$field] = $validated[$field];
            }
            if (array_key_exists($field, $nested)) {
                $updates[$field] = $nested[$field];
            }
        }

        return $updates;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function upsertRelatedRecord(Student $student, string $table, ?int $id, array $attributes): ?int
    {
        $columns = array_flip(Schema::getColumnListing($table));
        $filtered = [];
        foreach ($attributes as $column => $value) {
            $colName = (string) $column;
            if (isset($columns[$colName])) {
                $filtered[$colName] = $value;
            }
        }

        if ($id !== null) {
            if ($filtered !== []) {
                if (isset($columns['updated_at'])) {
                    $filtered['updated_at'] = now();
                }

                $before = \App\Services\Audit\RelatedStudentAudit::before($table, $id, $filtered);
                DB::table($table)->where('id', $id)->update($filtered);
                if ($before !== []) {
                    \App\Services\Audit\RelatedStudentAudit::record($student, $table, $id, $before, $filtered);
                }
            }

            return $id;
        }

        $nonBlank = array_filter(
            $filtered,
            static fn (mixed $value): bool => $value !== null && $value !== '',
        );

        if ($nonBlank === []) {
            return null;
        }

        if (isset($columns['created_at'])) {
            $nonBlank['created_at'] = now();
        }

        if (isset($columns['updated_at'])) {
            $nonBlank['updated_at'] = now();
        }

        $relatedId = (int) DB::table($table)->insertGetId($nonBlank);
        \App\Services\Audit\RelatedStudentAudit::record($student, $table, $relatedId, [], $nonBlank, created: true);

        return $relatedId;
    }

    private function resolvePublicAssetUrl(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = mb_trim($value);
        if ($trimmed === '') {
            return null;
        }

        if (str_starts_with($trimmed, 'http://') || str_starts_with($trimmed, 'https://')) {
            return $trimmed;
        }

        if (str_starts_with($trimmed, '/')) {
            return url($trimmed);
        }

        $defaultDisk = (string) config('filesystems.default', 'public');
        $r2BaseUrl = mb_rtrim((string) config('filesystems.disks.r2.url', ''), '/');
        if ($defaultDisk === 'r2' && $r2BaseUrl !== '') {
            return $r2BaseUrl.'/'.mb_ltrim($trimmed, '/');
        }

        $storageUrl = Storage::url($trimmed);
        if (str_starts_with($storageUrl, 'http://') || str_starts_with($storageUrl, 'https://')) {
            return $storageUrl;
        }

        return url($storageUrl);
    }

    private function extractManagedAvatarPath(?string $avatarUrl): ?string
    {
        if ($avatarUrl === null || mb_trim($avatarUrl) === '') {
            return null;
        }

        $raw = mb_trim($avatarUrl);
        $path = (str_starts_with($raw, 'http://') || str_starts_with($raw, 'https://'))
            ? (string) parse_url($raw, PHP_URL_PATH)
            : $raw;

        $normalized = mb_ltrim($path, '/');
        if (str_starts_with($normalized, 'storage/')) {
            $normalized = mb_substr($normalized, mb_strlen('storage/'));
        }

        if (
            ! str_starts_with($normalized, 'avatars/')
            || str_contains($normalized, '..')
            || preg_match('/^avatars\/[A-Za-z0-9._\/-]+$/', $normalized) !== 1
        ) {
            return null;
        }

        return $normalized;
    }
}
