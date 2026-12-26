<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Data\Enrollment\EnrollmentContext;
use App\Data\Enrollment\EnrollmentSubmissionData;
use App\Enrollment\EnrollmentFeeCalculator;
use App\Enrollment\EnrollmentFeePolicy;
use App\Enrollment\EnrollmentPolicyResolver;
use App\Enrollment\EnrollmentWorkflowCoordinator;
use App\Enrollment\PublicApplicantContextResolver;
use App\Enums\StudentStatus;
use App\Enums\StudentType;
use App\Exceptions\LegacyTuitionCreationException;
use App\Http\Requests\StoreEnrollmentRegistrationRequest;
use App\Mail\EnrollmentIdentityVerificationMail;
use App\Models\Classes;
use App\Models\Course;
use App\Models\Department;
use App\Models\DocumentLocation;
use App\Models\EnrollmentConsentRecord;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\User;
use App\Notifications\ApplicantSubmissionReceiptNotification;
use App\Notifications\DuplicateApplicationRecoveryNotification;
use App\Services\ClassEnrollmentService;
use App\Services\CurriculumCapabilityResolver;
use App\Services\Enrollment\EnrollmentIdentityProofService;
use App\Services\EnrollmentNotificationRecipientService;
use App\Services\EnrollmentPipelineService;
use App\Services\EnrollmentService;
use App\Services\GeneralSettingsService;
use App\Services\IdentifierGenerator;
use App\Services\LegalNoticeSettingsService;
use App\Services\StudentConfigurationService;
use App\Settings\SiteSettings;
use BackedEnum;
use Closure;
use Exception;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Pennant\Feature;
use Throwable;

final class EnrollmentRegistrationController extends Controller
{
    public const string DUPLICATE_APPLICATION_MESSAGE = 'We could not submit this application because a matching student record may already exist. If you already have a record, sign in to the student portal, check your registered email for recovery instructions, or contact the registrar for assistance.';

    private const int DUPLICATE_RECOVERY_COOLDOWN_MINUTES = 15;

    private const int DUPLICATE_MATCH_LIMIT = 10;

    public function create(Request $request, CurriculumCapabilityResolver $capabilityResolver): Response
    {
        $tenantContext = app(\App\Services\TenantContext::class);
        $shouldResetTenantContext = false;
        $requestedSchoolParam = $request->query->has('school') ? $request->query('school') : null;
        $hasSchoolQueryParam = $requestedSchoolParam !== null && $requestedSchoolParam !== '';
        if ($hasSchoolQueryParam) {
            $schoolString = is_scalar($requestedSchoolParam) ? mb_trim((string) $requestedSchoolParam) : '';
            $requestedSchool = (ctype_digit($schoolString) && (int) $schoolString > 0)
                ? School::query()->where('is_active', true)->find((int) $schoolString)
                : null;
            if (! $requestedSchool instanceof School) {
                return Inertia::render('enrollment/closed', [
                    'message' => 'The requested school is unavailable for online enrollment. Contact the school office for its enrollment link.',
                ]);
            }
            $tenantContext->setApiSchool($requestedSchool);
            $shouldResetTenantContext = true;
        } else {
            app(StudentConfigurationService::class)->resolvePublicSchool();
        }
        try {
            if ($tenantContext->getCurrentSchoolId() === null && School::query()->where('is_active', true)->count() > 1) {
                return Inertia::render('enrollment/closed', ['message' => 'Choose an active school before registering. Contact the school office for its enrollment link.']);
            }
            $generalSettings = app(GeneralSettingsService::class)->getGlobalSettingsModel();
            $configuredEnrollmentCourseIds = collect($generalSettings?->enrollment_courses ?? [])
                ->map(fn (mixed $courseId): int => (int) $courseId)
                ->filter(fn (int $courseId): bool => $courseId > 0)
                ->unique()
                ->values();

            $collegeEnabled = Feature::active(\App\Features\Toggles\OnlineCollegeEnrollment::class);
            $tesdaEnabled = Feature::active(\App\Features\Toggles\OnlineTesdaEnrollment::class);
            $studentConfiguration = app(StudentConfigurationService::class)->get();
            $identifiers = app(IdentifierGenerator::class)->studentPolicy();
            $configuration = app(StudentConfigurationService::class);
            $requiresInstitutionFields = collect($studentConfiguration['custom_fields'])->contains(fn (array $field): bool => $field['active'] && $field['required']);
            if ($requiresInstitutionFields) {
                return Inertia::render('enrollment/closed', [
                    'message' => 'This institution collects additional information that cannot be submitted online. Please contact the school office to register.',
                ]);
            }
            $collegeEnabled = $collegeEnabled && $identifiers['assignment_mode'] !== 'manual' && ! $configuration->usesExternal('college') && in_array('college', $studentConfiguration['enabled_types'], true);
            $tesdaEnabled = $tesdaEnabled && $identifiers['assignment_mode'] !== 'manual' && ! $configuration->usesExternal('tesda') && in_array('tesda', $studentConfiguration['enabled_types'], true);

            if (! $collegeEnabled && ! $tesdaEnabled) {
                return Inertia::render('enrollment/closed', [
                    'message' => 'Online enrollment is currently unavailable. Please check back later or visit the registrar\'s office.',
                ]);
            }

            $tesdaCourseFilter = function ($query): void {
                $query->where(function ($query): void {
                    $query->where('curriculum_kind', 'tesda_qualification')
                        ->orWhere(function ($legacyQuery): void {
                            $legacyQuery
                                ->where(function ($kindQuery): void {
                                    $kindQuery->whereIn('curriculum_kind', ['legacy', ''])->orWhereNull('curriculum_kind');
                                })
                                ->whereHas('department', fn ($departmentQuery) => $departmentQuery->whereRaw('UPPER(TRIM(code)) = ?', ['TESDA']));
                        });
                });
            };

            $collegeCourseFilter = function ($query): void {
                $query->where(function ($query): void {
                    $query->where('curriculum_kind', 'program')
                        ->orWhere(function ($legacyQuery): void {
                            $legacyQuery
                                ->where(function ($kindQuery): void {
                                    $kindQuery->whereIn('curriculum_kind', ['legacy', ''])->orWhereNull('curriculum_kind');
                                })
                                ->where(function ($departmentQuery): void {
                                    $departmentQuery
                                        ->whereNull('department_id')
                                        ->orWhereHas('department', fn ($query) => $query->whereRaw('UPPER(TRIM(code)) != ?', ['TESDA']));
                                });
                        });
                });
            };

            $courses = Course::query()
                ->where('is_active', true)
                ->with('department')
                ->when(
                    $configuredEnrollmentCourseIds->isNotEmpty(),
                    fn ($query) => $query->whereIn('id', $configuredEnrollmentCourseIds)
                )
                ->where(function ($query) use ($collegeCourseFilter, $tesdaCourseFilter): void {
                    $collegeCourseFilter($query);
                    $query->orWhere(fn ($query) => $tesdaCourseFilter($query));
                })
                ->when(! $tesdaEnabled, fn ($query) => $query->where(fn ($query) => $collegeCourseFilter($query)))
                ->when(! $collegeEnabled, fn ($query) => $query->where(fn ($query) => $tesdaCourseFilter($query)))
                ->orderBy('title')
                ->get();

            $departments = Department::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get()
                ->map(fn (Department $dept): array => [
                    'code' => $dept->code,
                    'label' => $dept->name,
                    'description' => $dept->description,
                ])
                ->values()
                ->all();

            $currencySymbol = \App\Support\Currency::symbol(app(SiteSettings::class)->getCurrency());
            $resolvedTenantSchoolId = app(\App\Services\TenantContext::class)->getCurrentSchoolId();
            $legalNotice = app(LegalNoticeSettingsService::class)->resolveForSchoolId(
                $resolvedTenantSchoolId,
                includeSchoolQueryParam: $hasSchoolQueryParam,
            );
            $schoolName = app(\App\Services\TenantContext::class)->getCurrentSchool()?->name
                ?? School::query()->active()->orderBy('id')->value('name')
                ?? School::query()->orderBy('id')->value('name')
                ?? (app(SiteSettings::class)->organization_name ?: 'the institution');

            $incomePolicyService = app(\App\Services\IncomeBracketPolicyService::class);
            $incomeModes = $incomePolicyService->modesForForm($resolvedTenantSchoolId);

            $requestedType = mb_strtolower(mb_trim((string) $request->query('type', '')));
            $requestedCourse = mb_trim((string) $request->query('course', ''));
            $requestedProgram = mb_trim((string) $request->query('program', ''));

            $normalizeTitle = static function (string $value): string {
                $stripped = preg_replace('/\([^)]*\)/', '', $value) ?? $value;

                return mb_strtolower(mb_trim((string) preg_replace('/[^a-zA-Z0-9]+/', ' ', $stripped)));
            };

            $matchedCourse = null;
            if ($requestedCourse !== '' || $requestedProgram !== '') {
                $normalizedRequestedCourse = $requestedCourse !== '' ? $normalizeTitle($requestedCourse) : '';
                $normalizedRequestedProgram = $requestedProgram !== '' ? $normalizeTitle($requestedProgram) : '';

                $matchedCourse = $courses->first(function (Course $course) use (
                    $requestedCourse,
                    $normalizedRequestedCourse,
                    $normalizedRequestedProgram,
                    $normalizeTitle
                ): bool {
                    if ($requestedCourse !== '') {
                        if (strcasecmp($course->code, $requestedCourse) === 0 || (string) $course->id === $requestedCourse) {
                            return true;
                        }
                        if ($normalizedRequestedCourse !== '' && $normalizeTitle($course->title) === $normalizedRequestedCourse) {
                            return true;
                        }
                    }

                    if ($normalizedRequestedProgram !== '' && $normalizeTitle($course->title) === $normalizedRequestedProgram) {
                        return true;
                    }

                    return false;
                });
            }

            $initialStudentType = null;
            if ($matchedCourse instanceof Course) {
                $kind = $capabilityResolver->kindForCourse($matchedCourse);
                if ($kind === 'tesda_qualification' && $tesdaEnabled) {
                    $initialStudentType = 'tesda';
                } elseif ($kind !== 'tesda_qualification' && $collegeEnabled) {
                    $initialStudentType = 'college';
                }
            } elseif ($requestedType === 'college' && $collegeEnabled) {
                $initialStudentType = 'college';
            } elseif ($requestedType === 'tesda' && $tesdaEnabled) {
                $initialStudentType = 'tesda';
            }

            $initialSelection = [
                'student_type' => $initialStudentType,
                'course_id' => $matchedCourse instanceof Course ? (string) $matchedCourse->id : null,
                'course_code' => $matchedCourse instanceof Course ? $matchedCourse->code : null,
                'course_title' => $matchedCourse instanceof Course ? $matchedCourse->title : null,
                'department' => $matchedCourse instanceof Course ? $matchedCourse->department?->code : null,
            ];

            $authenticatedStudent = app(EnrollmentIdentityProofService::class)->resolveAuthenticatedStudent($request->user());

            return Inertia::render('enrollment/index', [
                'departments' => $departments,
                'courses' => $courses->map(fn (Course $course): array => [
                    'id' => $course->id,
                    'code' => $course->code,
                    'title' => $course->title,
                    'department' => $course->department?->code,
                    'department_name' => $course->department?->name,
                    'description' => $course->description,
                    'curriculum_kind' => $capabilityResolver->kindForCourse($course),
                    'curriculum_stage' => $course->curriculum_stage,
                    'curriculum_framework' => $course->curriculum_framework,
                    'qualification_level' => $course->qualification_level,
                    'duration_hours' => $course->duration_hours,
                    'tesda_program_type' => $course->tesda_program_type,
                    'duration_years' => $course->duration_years,
                    'internship_hours' => $course->internship_hours,
                    'bundled_qualifications' => $course->bundled_qualifications,
                    'advanced_topics' => $course->advanced_topics,
                ])->all(),
                'flash' => session('flash'),
                'college_enrollment_enabled' => $collegeEnabled,
                'tesda_enrollment_enabled' => $tesdaEnabled,
                'initial_selection' => $initialSelection,
                'income_modes' => $incomeModes,
                'income_collection_enabled' => $incomePolicyService->isEnabled($resolvedTenantSchoolId),
                'default_income_mode' => $incomePolicyService->defaultMode($resolvedTenantSchoolId),
                'student_configuration' => $studentConfiguration,
                'currency_symbol' => $currencySymbol,
                'school_name' => $schoolName,
                'legal_notice' => $legalNotice,
                'authenticated_student' => $authenticatedStudent instanceof Student
                    ? $this->serializeMatchedStudent($authenticatedStudent)
                    : null,
            ]);
        } finally {
            if ($shouldResetTenantContext) {
                $tenantContext->reset();
            }
        }
    }

    public function store(StoreEnrollmentRegistrationRequest $request, GeneralSettingsService $settings, EnrollmentWorkflowCoordinator $workflowCoordinator, CurriculumCapabilityResolver $capabilityResolver): RedirectResponse
    {
        $payload = $request->validated();
        $studentTypeValue = $payload['student_type'] ?? '';

        // Check feature flags before allowing submission
        if ($studentTypeValue === 'college' && ! Feature::active(\App\Features\Toggles\OnlineCollegeEnrollment::class)) {
            return redirect()->back()->with('flash', [
                'error' => 'College online registration is currently unavailable.',
            ]);
        }

        if ($studentTypeValue === 'tesda' && ! Feature::active(\App\Features\Toggles\OnlineTesdaEnrollment::class)) {
            return redirect()->back()->with('flash', [
                'error' => 'TESDA online registration is currently unavailable.',
            ]);
        }

        $studentType = match ($payload['student_type']) {
            'tesda' => StudentType::TESDA,
            default => StudentType::College,
        };

        $courseId = (int) $payload['course_id'];
        $course = Course::withoutSchoolScope()
            ->with(['department' => static fn ($query) => $query->withoutSchoolScope()])
            ->findOrFail($courseId);
        if (! $course->is_active) {
            return redirect()->back()->withErrors([
                'course_id' => 'The selected program is no longer active or available for registration.',
            ])->with('flash', [
                'error' => 'The selected program is no longer active or available for registration.',
            ]);
        }
        $courseKind = $capabilityResolver->kindForCourse($course);

        if ($studentTypeValue === 'tesda' && $courseKind !== 'tesda_qualification') {
            return redirect()->back()->with('flash', [
                'error' => 'TESDA applicants must select a TESDA course/program.',
            ]);
        }

        if ($studentTypeValue === 'college' && $courseKind !== 'program') {
            return redirect()->back()->with('flash', [
                'error' => 'The selected program is not available for the chosen enrollment path.',
            ]);
        }
        if (Feature::active(\App\Features\DynamicEnrollmentPolicies::class)) {
            $publicContext = app(PublicApplicantContextResolver::class)->resolve(
                course: $course,
                studentType: (string) $payload['student_type'],
                submittedAcademicYear: isset($payload['academic_year']) && $payload['academic_year'] !== '' ? (int) $payload['academic_year'] : null,
                preferFirstYear: $this->shouldDefaultApplicantToFirstYear(),
            );
            $compiled = app(EnrollmentPolicyResolver::class)->resolve($publicContext);
            $allowedRequirementKeys = collect($compiled->configuration['requirements'] ?? [])
                ->filter(fn (mixed $requirement): bool => is_array($requirement) && ($requirement['enabled'] ?? true) !== false)
                ->pluck('key')
                ->map(fn (mixed $key): string => (string) $key)
                ->merge(['profile_photo', 'signature']);
            $unknownDocumentTypes = collect($payload['documents'] ?? [])
                ->pluck('type')
                ->map(fn (mixed $key): string => (string) $key)
                ->diff($allowedRequirementKeys);
            if ($unknownDocumentTypes->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'documents' => 'One or more uploaded document types are not part of the resolved enrollment policy.',
                ]);
            }
        }

        $configuredEnrollmentCourseIds = collect($settings->getGlobalSettingsModel()?->enrollment_courses ?? [])
            ->map(fn (mixed $configuredId): int => (int) $configuredId)
            ->filter(fn (int $configuredId): bool => $configuredId > 0)
            ->unique()
            ->values();

        if ($configuredEnrollmentCourseIds->isNotEmpty() && ! $configuredEnrollmentCourseIds->contains($courseId)) {
            return redirect()->back()->with('flash', [
                'error' => 'The selected course is currently unavailable for new applicant enrollment.',
            ]);
        }

        $birthDate = Carbon::parse($payload['birth_date']);
        $academicYear = isset($payload['academic_year']) && $payload['academic_year'] !== '' ? (int) $payload['academic_year'] : null;

        $legalNotices = app(LegalNoticeSettingsService::class);
        $resolvedSchoolId = $course->school_id !== null
            ? (int) $course->school_id
            : ($course->department?->school_id !== null ? (int) $course->department->school_id : $this->resolveSiteSchoolId());
        $systemSchoolYearStart = $settings->getSystemDefaultSchoolYearStart();
        $submissionSchoolYear = $systemSchoolYearStart.' - '.($systemSchoolYearStart + 1);
        $submissionSemester = $settings->getSystemDefaultSemester();
        $periodStatus = $this->resolvePublicEnrollmentPeriod($resolvedSchoolId, $submissionSchoolYear, $submissionSemester);
        if (
            ($periodStatus['configured'] ?? false) === true
            && ($periodStatus['enforce_windows'] ?? false) === true
            && ($periodStatus['can_enroll'] ?? true) === false
        ) {
            return redirect()->back()->with('flash', [
                'error' => (string) ($periodStatus['summary_text'] ?? 'The enrollment window for this term is currently closed.'),
            ]);
        }
        $automaticAdditionalFees = app(\App\Services\EnrollmentPeriodService::class)
            ->appendLateFeeIfApplicable([], $periodStatus);

        $resolvedNotice = $legalNotices->resolveForSchoolId($resolvedSchoolId);
        $legalNotices->assertNoticeHashMatches(
            $resolvedNotice,
            isset($payload['legal_notice_hash']) ? (string) $payload['legal_notice_hash'] : null,
        );

        // Guard against duplicate student records within the target school. An
        // applicant is considered a duplicate if an active Student matches by
        // non-empty email OR by the tuple (first_name, last_name, birth_date).
        // Run a fast-path check first, then recheck authoritatively under the
        // school-scoped sequence lock inside the transaction before allocating
        // an ID or storing uploads.
        $normalizedEmail = isset($payload['email']) ? Str::lower(mb_trim((string) $payload['email'])) : null;
        $normalizedFirst = mb_strtolower(mb_trim((string) $payload['first_name']));
        $normalizedLast = mb_strtolower(mb_trim((string) $payload['last_name']));

        $duplicates = $this->findDuplicateApplicants(
            schoolId: $resolvedSchoolId,
            normalizedEmail: $normalizedEmail,
            normalizedFirst: $normalizedFirst,
            normalizedLast: $normalizedLast,
            birthDate: $birthDate,
            lockForUpdate: false,
        );

        if ($duplicates->isNotEmpty()) {
            $this->dispatchDuplicateRecoveryNotifications($duplicates);

            return redirect()->back()->with('flash', [
                'error' => self::DUPLICATE_APPLICATION_MESSAGE,
            ]);
        }

        // Ensure the school's sequence row exists before entering the locked transaction.
        app(IdentifierGenerator::class)->sequenceFor(IdentifierGenerator::Student, lock: false, schoolId: $resolvedSchoolId);

        $tenantContext = app(\App\Services\TenantContext::class);
        $previousSchool = $tenantContext->getCurrentSchool();
        $switchedTenant = false;
        if ($resolvedSchoolId !== null && $tenantContext->getCurrentSchoolId() !== $resolvedSchoolId) {
            $targetSchool = School::query()->find($resolvedSchoolId);
            if ($targetSchool instanceof School) {
                $tenantContext->setApiSchool($targetSchool);
                $switchedTenant = true;
            }
        }

        $uploadedDocuments = [];
        $transactionCommitted = false;

        try {
            /** @var array{student: ?Student, duplicates: Collection<int, Student>} $registrationResult */
            $registrationResult = app(ClassEnrollmentService::class)->runRetryableTransaction(function () use (
                $request,
                $payload,
                $studentType,
                $birthDate,
                $courseId,
                $academicYear,
                $settings,
                $workflowCoordinator,
                $legalNotices,
                $resolvedSchoolId,
                $resolvedNotice,
                $automaticAdditionalFees,
                $normalizedEmail,
                $normalizedFirst,
                $normalizedLast,
                &$uploadedDocuments,
            ): array {
                // Reset any files stored during an earlier retry attempt before re-checking or re-uploading.
                $this->cleanupUploadedDocuments($uploadedDocuments);
                $uploadedDocuments = [];

                app(IdentifierGenerator::class)->sequenceFor(IdentifierGenerator::Student, lock: true, schoolId: $resolvedSchoolId);

                $lockedDuplicates = $this->findDuplicateApplicants(
                    schoolId: $resolvedSchoolId,
                    normalizedEmail: $normalizedEmail,
                    normalizedFirst: $normalizedFirst,
                    normalizedLast: $normalizedLast,
                    birthDate: $birthDate,
                    lockForUpdate: true,
                );

                if ($lockedDuplicates->isNotEmpty()) {
                    return ['student' => null, 'duplicates' => $lockedDuplicates];
                }
                $configuration = app(StudentConfigurationService::class);
                $configuration->forget($resolvedSchoolId);
                $configuration->assertRequiredFieldsSupported(['email', 'phone', 'civil_status', 'nationality', 'citizenship', 'religion', 'height', 'weight', 'birthplace', 'current_address', 'permanent_address'], $resolvedSchoolId);
                $studentId = app(IdentifierGenerator::class)->assign($studentType, null, 'automatic', $resolvedSchoolId);

                $studentContactId = null;
                $studentContactAttributes = $this->onlyExistingColumns('student_contacts', [
                    'personal_contact' => $payload['contacts']['personal_contact'] ?? null,
                    'facebook_contact' => $payload['contacts']['facebook'] ?? null,
                    'facebook' => $payload['contacts']['facebook'] ?? null,
                    'twitter' => $payload['contacts']['twitter'] ?? null,
                    'instagram' => $payload['contacts']['instagram'] ?? null,
                    'linkedin' => $payload['contacts']['linkedin'] ?? null,
                    'emergency_contact_name' => $payload['contacts']['emergency_contact_name'] ?? null,
                    'emergency_contact_phone' => $payload['contacts']['emergency_contact_phone'] ?? null,
                    'emergency_contact_relationship' => $payload['contacts']['emergency_contact_relationship'] ?? null,
                ]);

                if ($studentContactAttributes !== []) {
                    $studentContactId = (int) DB::table('student_contacts')->insertGetId($studentContactAttributes);
                }

                $studentParentInfoId = null;
                $studentParentInfoAttributes = $this->onlyExistingColumns('student_parents_info', [
                    'father_name' => $payload['parents']['father_name'] ?? ($payload['parents']['fathers_name'] ?? null),
                    'fathers_name' => $payload['parents']['father_name'] ?? ($payload['parents']['fathers_name'] ?? null),
                    'father_occupation' => $payload['parents']['father_occupation'] ?? null,
                    'father_contact' => $payload['parents']['father_contact'] ?? null,
                    'father_email' => $payload['parents']['father_email'] ?? null,
                    'mother_name' => $payload['parents']['mother_name'] ?? ($payload['parents']['mothers_name'] ?? null),
                    'mothers_name' => $payload['parents']['mother_name'] ?? ($payload['parents']['mothers_name'] ?? null),
                    'mother_occupation' => $payload['parents']['mother_occupation'] ?? null,
                    'mother_contact' => $payload['parents']['mother_contact'] ?? null,
                    'mother_email' => $payload['parents']['mother_email'] ?? null,
                    'guardian_name' => $payload['parents']['guardian_name'] ?? null,
                    'guardian_relationship' => $payload['parents']['guardian_relationship'] ?? null,
                    'guardian_contact' => $payload['parents']['guardian_contact'] ?? null,
                    'guardian_email' => $payload['parents']['guardian_email'] ?? null,
                    'family_address' => $payload['parents']['family_address'] ?? null,
                ]);

                if ($studentParentInfoAttributes !== []) {
                    $studentParentInfoId = (int) DB::table('student_parents_info')->insertGetId($studentParentInfoAttributes);
                }

                $studentEducationInfoId = null;
                $studentEducationInfoAttributes = $this->onlyExistingColumns('student_education_info', [
                    'elementary_school' => $payload['education']['elementary_school'] ?? null,
                    'elementary_graduate_year' => $payload['education']['elementary_year_graduated'] ?? ($payload['education']['elementary_graduate_year'] ?? null),
                    'elementary_year_graduated' => $payload['education']['elementary_year_graduated'] ?? null,
                    'junior_high_school_name' => $payload['education']['high_school'] ?? ($payload['education']['junior_high_school_name'] ?? null),
                    'high_school' => $payload['education']['high_school'] ?? null,
                    'junior_high_graduation_year' => $payload['education']['high_school_year_graduated'] ?? ($payload['education']['junior_high_graduation_year'] ?? null),
                    'high_school_year_graduated' => $payload['education']['high_school_year_graduated'] ?? null,
                    'senior_high_name' => $payload['education']['senior_high_school'] ?? ($payload['education']['senior_high_name'] ?? null),
                    'senior_high_school' => $payload['education']['senior_high_school'] ?? null,
                    'senior_high_graduate_year' => $payload['education']['senior_high_year_graduated'] ?? ($payload['education']['senior_high_graduate_year'] ?? null),
                    'senior_high_year_graduated' => $payload['education']['senior_high_year_graduated'] ?? null,
                    'college_school' => $payload['education']['college_school'] ?? null,
                    'college_course' => $payload['education']['college_course'] ?? null,
                    'college_year_graduated' => $payload['education']['college_year_graduated'] ?? null,
                    'vocational_school' => $payload['education']['vocational_school'] ?? null,
                    'vocational_course' => $payload['education']['vocational_course'] ?? null,
                    'vocational_year_graduated' => $payload['education']['vocational_year_graduated'] ?? null,
                ]);

                if ($studentEducationInfoAttributes !== []) {
                    $studentEducationInfoId = (int) DB::table('student_education_info')->insertGetId($studentEducationInfoAttributes);
                }

                $studentPersonalInfoId = null;
                $studentPersonalInfoAttributes = $this->onlyExistingColumns('students_personal_info', [
                    'birthplace' => $payload['personal_info']['birthplace'] ?? ($payload['birthplace'] ?? null),
                    'civil_status' => $payload['personal_info']['civil_status'] ?? ($payload['civil_status'] ?? null),
                    'citizenship' => $payload['personal_info']['citizenship'] ?? ($payload['citizenship'] ?? null),
                    'religion' => $payload['personal_info']['religion'] ?? ($payload['religion'] ?? null),
                    'weight' => $payload['personal_info']['weight'] ?? null,
                    'height' => $payload['personal_info']['height'] ?? null,
                    'current_adress' => $payload['personal_info']['current_address'] ?? null,
                    'permanent_address' => $payload['personal_info']['permanent_address'] ?? null,
                ]);

                if ($studentPersonalInfoAttributes !== []) {
                    $studentPersonalInfoId = (int) DB::table('students_personal_info')->insertGetId($studentPersonalInfoAttributes);
                }

                // Process uploaded documents
                $uploadedDocuments = $this->processDocumentUploads($request, (string) $studentId);

                $contacts = array_filter([
                    'personal_contact' => $payload['contacts']['personal_contact'] ?? null,
                    'facebook' => $payload['contacts']['facebook'] ?? null,
                    'twitter' => $payload['contacts']['twitter'] ?? null,
                    'instagram' => $payload['contacts']['instagram'] ?? null,
                    'linkedin' => $payload['contacts']['linkedin'] ?? null,
                    'emergency_contact_name' => $payload['contacts']['emergency_contact_name'] ?? null,
                    'emergency_contact_phone' => $payload['contacts']['emergency_contact_phone'] ?? null,
                    'emergency_contact_relationship' => $payload['contacts']['emergency_contact_relationship'] ?? null,
                    'parents' => $payload['parents'] ?? null,
                    'education' => $payload['education'] ?? null,
                    'personal_info' => $payload['personal_info'] ?? null,
                    'consent' => true,
                    'documents' => $uploadedDocuments !== [] ? $uploadedDocuments : null,
                ], static fn ($value): bool => $value !== null && $value !== '');

                $usesSameParentIncome = (bool) ($payload['use_same_parent_income'] ?? true);
                $consentTimestamp = now();
                $marketingConsent = (bool) ($payload['marketing_consent'] ?? false);
                $student = Student::query()->create([
                    'school_id' => $resolvedSchoolId,
                    'student_id' => $studentId,
                    'student_type' => $studentType,
                    'lrn' => null,
                    'first_name' => $payload['first_name'],
                    'middle_name' => $payload['middle_name'] ?? null,
                    'last_name' => $payload['last_name'],
                    'suffix' => $payload['suffix'] ?? null,
                    'email' => $payload['email'] ?? null,
                    'phone' => $payload['phone'] ?? null,
                    'birth_date' => $birthDate,
                    'age' => (int) $birthDate->diffInYears(now()),
                    'gender' => $payload['gender'],
                    'civil_status' => $payload['civil_status'] ?? null,
                    'nationality' => $payload['nationality'] ?? null,
                    'religion' => $payload['religion'] ?? null,
                    'address' => $payload['address'] ?? null,
                    'emergency_contact' => $payload['contacts']['emergency_contact_phone'] ?? null,
                    'course_id' => $courseId,
                    'academic_year' => $academicYear,
                    'student_contact_id' => $studentContactId,
                    'student_parent_info' => $studentParentInfoId,
                    'student_education_id' => $studentEducationInfoId,
                    'student_personal_id' => $studentPersonalInfoId,
                    'status' => StudentStatus::Applicant,
                    'contacts' => $contacts,
                    'privacy_consent_at' => $consentTimestamp,
                    'marketing_consent' => $marketingConsent,
                    'marketing_consent_at' => $marketingConsent ? $consentTimestamp : null,
                    'ethnicity' => $payload['ethnicity'] ?? null,
                    'city_of_origin' => $payload['city_of_origin'] ?? null,
                    'province_of_origin' => $payload['province_of_origin'] ?? null,
                    'region_of_origin' => $payload['region_of_origin'] ?? null,
                    'is_indigenous_person' => $payload['is_indigenous_person'] ?? false,
                    'indigenous_group' => $payload['indigenous_group'] ?? null,
                    'is_pwd' => $payload['is_pwd'] ?? false,
                    'pwd_type' => $payload['pwd_type'] ?? null,
                    'is_solo_parent' => $payload['is_solo_parent'] ?? false,
                    'is_senior_citizen' => $payload['is_senior_citizen'] ?? false,
                    'is_magna_carta' => $payload['is_magna_carta'] ?? false,
                    'is_underprivileged' => $payload['is_underprivileged'] ?? false,
                    'is_first_generation' => $payload['is_first_generation'] ?? false,
                    'income_bracket_mode' => $payload['income_bracket_mode'] ?? (string) config('income_brackets.default_mode', 'annual'),
                    'use_same_parent_income' => $usesSameParentIncome,
                    'family_income_bracket' => $usesSameParentIncome ? ($payload['family_income_bracket'] ?? null) : null,
                    'father_income_bracket' => $usesSameParentIncome ? null : ($payload['father_income_bracket'] ?? null),
                    'mother_income_bracket' => $usesSameParentIncome ? null : ($payload['mother_income_bracket'] ?? null),
                    'remarks' => $payload['remarks'] ?? null,
                    'scholarship_type' => null, // Explicitly not a scholar yet
                ]);

                $this->syncApplicantDocumentsToLocation($student, $uploadedDocuments);

                if (Feature::active(\App\Features\DynamicEnrollmentPolicies::class) || $this->shouldAutoCreateStudentEnrollment()) {
                    $this->createApplicantEnrollmentRecords(
                        student: $student,
                        academicYear: $academicYear,
                        settings: $settings,
                        preferFirstYearSubjects: $this->shouldDefaultApplicantToFirstYear(),
                        shouldAutoAssignSubjects: $this->shouldAutoAssignSubjects(),
                        workflowCoordinator: $workflowCoordinator,
                        uploadedDocuments: $uploadedDocuments,
                        additionalFees: $automaticAdditionalFees,
                    );
                }

                $createdEnrollmentId = StudentEnrollment::withoutSchoolScope()
                    ->where('student_id', $student->id)
                    ->latest('id')
                    ->value('id');

                $legalNotices->recordEnrollmentConsent(
                    resolved: $resolvedNotice,
                    flow: EnrollmentConsentRecord::FLOW_PUBLIC_APPLICANT,
                    student: $student,
                    studentEnrollmentId: $createdEnrollmentId !== null ? (int) $createdEnrollmentId : null,
                    marketingConsented: $marketingConsent,
                    consentedAt: $consentTimestamp,
                );

                return ['student' => $student, 'duplicates' => collect()];
            });
            $transactionCommitted = true;
        } catch (LegacyTuitionCreationException $exception) {
            Log::error('Public applicant enrollment rolled back because legacy tuition creation failed.', [
                'course_id' => $courseId,
                'school_id' => $resolvedSchoolId,
                'error' => $exception->getMessage(),
            ]);

            return redirect()->back()->with('flash', [
                'error' => 'We could not complete your tuition assessment right now. Your registration was not saved. Please try again or contact the registrar.',
            ]);
        } finally {
            if (! $transactionCommitted) {
                $this->cleanupUploadedDocuments($uploadedDocuments);
            }

            if ($switchedTenant) {
                if ($previousSchool !== null) {
                    $tenantContext->setApiSchool($previousSchool);
                } else {
                    $tenantContext->reset();
                }
            }
        }

        if ($registrationResult['duplicates']->isNotEmpty() || ! $registrationResult['student'] instanceof Student) {
            $this->dispatchDuplicateRecoveryNotifications($registrationResult['duplicates']);

            return redirect()->back()->with('flash', [
                'error' => self::DUPLICATE_APPLICATION_MESSAGE,
            ]);
        }

        $student = $registrationResult['student'];

        $systemSchoolYearStart = $settings->getSystemDefaultSchoolYearStart();
        $schoolYear = $systemSchoolYearStart.' - '.($systemSchoolYearStart + 1);
        $semester = $settings->getSystemDefaultSemester();
        $semesterLabel = match ($semester) {
            1 => '1st Semester',
            2 => '2nd Semester',
            default => 'Semester '.$semester,
        };

        if (filled($student->email)) {
            try {
                $student->notify(new ApplicantSubmissionReceiptNotification(
                    applicantId: (string) $student->student_id,
                    applicantName: mb_trim(sprintf('%s %s', (string) $student->first_name, (string) $student->last_name)),
                    programName: $course->title ?: $course->code,
                    schoolYear: $schoolYear,
                    semesterLabel: $semesterLabel,
                ));
            } catch (Throwable $exception) {
                Log::warning('Failed to send applicant submission receipt notification.', [
                    'student_id' => $student->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return redirect()->route('enrollment.create')->with('flash', [
            'success' => sprintf(
                'Registration submitted for %s %s (Applicant ID: %s).',
                $student->first_name,
                $student->last_name,
                (string) $student->student_id
            ),
            'studentId' => (string) $student->student_id,
            'studentName' => sprintf('%s %s', $student->first_name, $student->last_name),
            'course' => $course->title,
            'courseCode' => $course->code,
            'schoolYear' => $schoolYear,
            'semester' => $semester,
            'semesterLabel' => $semesterLabel,
            'academicYear' => $academicYear,
            'yearLevelLabel' => $academicYear ? match ($academicYear) {
                1 => '1st Year',
                2 => '2nd Year',
                3 => '3rd Year',
                4 => '4th Year',
                default => 'Year '.$academicYear,
            } : null,
            'continuing' => false,
        ]);
    }

    /**
     * Render the public applicant status tracker page.
     */
    public function statusPage(Request $request, EnrollmentIdentityProofService $proofs): Response
    {
        $schoolName = app(\App\Services\TenantContext::class)->getCurrentSchool()?->name
            ?? School::query()->active()->orderBy('id')->value('name')
            ?? School::query()->orderBy('id')->value('name')
            ?? app(SiteSettings::class)->getOrganizationName();

        $authenticatedStudent = $proofs->resolveAuthenticatedStudent($request->user());

        return Inertia::render('enrollment/status', [
            'school_name' => $schoolName,
            'prefill' => [
                'email' => $request->string('email')->trim()->toString(),
                'reference_id' => $request->string('reference_id')->trim()->toString(),
            ],
            'authenticated_student' => $authenticatedStudent instanceof Student
                ? [
                    'email' => (string) $authenticatedStudent->email,
                    'reference_id' => (string) $authenticatedStudent->student_id,
                ]
                : null,
        ]);
    }

    /**
     * Send a short-lived, single-use OTP to the student's registered email address.
     * Always responds identically whether or not a matching student record exists.
     */
    public function requestIdentityProof(Request $request, EnrollmentIdentityProofService $proofs): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'student_id' => ['required', 'string', 'max:64'],
            'action' => ['required', 'string', 'in:'.implode(',', [
                EnrollmentIdentityProofService::ACTION_CONTINUING_LOOKUP,
                EnrollmentIdentityProofService::ACTION_STATUS_LOOKUP,
            ])],
        ]);

        $action = (string) $validated['action'];
        $issued = $proofs->issueOtp(
            action: $action,
            email: (string) $validated['email'],
            studentNumber: (string) $validated['student_id'],
            sessionId: $this->sessionId($request),
        );

        if ($issued !== null) {
            /** @var Student $student */
            $student = $issued['student'];
            $student->loadMissing('school');

            try {
                Mail::to((string) $student->email)->queue(new EnrollmentIdentityVerificationMail(
                    otp: $issued['code'],
                    purposeLabel: $proofs->purposeLabel($action),
                    expiryMinutes: intdiv(EnrollmentIdentityProofService::OTP_TTL_SECONDS, 60),
                    schoolName: $student->school?->name,
                ));
            } catch (Throwable $exception) {
                Log::warning('Failed to send enrollment identity verification email.', [
                    'student_id' => $student->id,
                    'action' => $action,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return response()->json([
            'sent' => true,
            'message' => EnrollmentIdentityProofService::GENERIC_REQUEST_MESSAGE,
            'expires_in_seconds' => EnrollmentIdentityProofService::OTP_TTL_SECONDS,
        ]);
    }

    /**
     * Verify an applicant's identity (authenticated owner or single-use email OTP)
     * and return a safe enrollment timeline.
     */
    public function checkStatus(Request $request, EnrollmentIdentityProofService $proofs): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'reference_id' => ['required', 'string', 'max:64'],
            'verification_code' => ['nullable', 'string', 'max:32'],
        ]);

        $normalizedEmail = $proofs->normalizeEmail((string) $validated['email']);
        $referenceId = $proofs->normalizeIdentifier((string) $validated['reference_id']);
        $verificationCode = is_string($validated['verification_code'] ?? null)
            ? mb_trim($validated['verification_code'])
            : '';

        $student = $proofs->resolveCandidateStudent($normalizedEmail, $referenceId);

        if ($request->user() !== null) {
            if (! $student instanceof Student || ! $proofs->isUserBoundToStudent($request->user(), $student)) {
                return response()->json([
                    'found' => false,
                    'message' => EnrollmentIdentityProofService::GENERIC_FAILURE_MESSAGE,
                ], 403);
            }
        } else {
            if ($verificationCode === '') {
                return response()->json([
                    'found' => false,
                    'verification_required' => true,
                    'message' => EnrollmentIdentityProofService::VERIFICATION_REQUIRED_MESSAGE,
                ], 401);
            }

            if (
                ! $student instanceof Student
                || ! $proofs->verifyAndConsumeOtp(
                    action: EnrollmentIdentityProofService::ACTION_STATUS_LOOKUP,
                    code: $verificationCode,
                    student: $student,
                    email: $normalizedEmail,
                    studentNumber: $referenceId,
                    sessionId: $this->sessionId($request),
                )
            ) {
                return response()->json([
                    'found' => false,
                    'message' => EnrollmentIdentityProofService::GENERIC_FAILURE_MESSAGE,
                ], 403);
            }
        }

        $student->loadMissing([
            'school',
            'Course' => fn ($query) => $query->withoutSchoolScope()->with('department'),
            'DocumentLocation',
        ]);

        $latestEnrollment = StudentEnrollment::withoutSchoolScope()
            ->with(['policySnapshot', 'requirements'])
            ->where('student_id', $student->id)
            ->latest('created_at')
            ->first();

        $studentStatusValue = $student->status instanceof StudentStatus
            ? $student->status->value
            : (string) ($student->status ?? StudentStatus::Applicant->value);

        $enrollmentStatus = $latestEnrollment?->status
            ? mb_strtolower((string) $latestEnrollment->status)
            : null;
        $terminalOutcome = $latestEnrollment?->terminal_outcome
            ? mb_strtolower((string) $latestEnrollment->terminal_outcome)
            : null;

        $pipelineService = app(EnrollmentPipelineService::class);
        $pendingStatus = mb_strtolower($pipelineService->getPendingStatus());
        $departmentVerifiedStatus = mb_strtolower($pipelineService->getDepartmentVerifiedStatus());

        $isCancelledOrRejected = in_array($studentStatusValue, [
            StudentStatus::Rejected->value,
            StudentStatus::Withdrawn->value,
            StudentStatus::Dropped->value,
        ], true)
            || in_array($terminalOutcome, ['cancelled', 'rejected', 'withdrawn'], true)
            || in_array($enrollmentStatus, ['cancelled', 'rejected', 'dropped'], true);

        $isEnrolled = ! $isCancelledOrRejected && (
            $studentStatusValue === StudentStatus::Enrolled->value
            || in_array($terminalOutcome, ['completed', 'enrolled'], true)
            || in_array($enrollmentStatus, [
                'enrolled',
                'completed',
                'officially_enrolled',
                'officially enrolled',
                mb_strtolower(\App\Enums\EnrollStat::VerifiedByCashier->value),
            ], true)
        );

        $isApprovedStage = ! $isCancelledOrRejected && (
            $isEnrolled
            || in_array($studentStatusValue, StudentStatus::registerableValues(), true)
            || ($departmentVerifiedStatus !== $pendingStatus && $enrollmentStatus === $departmentVerifiedStatus)
            || in_array($enrollmentStatus, [
                'approved',
                'verified',
                'for_cashier',
                'for cashier',
                mb_strtolower(\App\Enums\EnrollStat::VerifiedByDeptHead->value),
                mb_strtolower(\App\Enums\EnrollStat::VerifiedByCashier->value),
            ], true)
        );

        $policySteps = $latestEnrollment?->workflow_runtime === StudentEnrollment::WorkflowRuntimePolicyV1
            ? collect(data_get($latestEnrollment->policySnapshot?->configuration, 'workflow.steps', []))
                ->filter(static fn (mixed $step): bool => is_array($step) && filled($step['key'] ?? null))
                ->values()
            : collect();

        if ($policySteps->isNotEmpty()) {
            $currentIndex = $policySteps->search(
                static fn (array $step): bool => (string) ($step['key'] ?? '') === (string) ($latestEnrollment?->current_step_key ?? ''),
            );
            $timeline = $policySteps->values()->map(function (array $step, int $index) use ($currentIndex, $isCancelledOrRejected, $isEnrolled): array {
                $state = match (true) {
                    $isCancelledOrRejected && $currentIndex !== false && $index === $currentIndex => 'halted',
                    $isCancelledOrRejected && ($currentIndex === false || $index > $currentIndex) => 'upcoming',
                    $isEnrolled => 'completed',
                    $currentIndex !== false && $index < $currentIndex => 'completed',
                    $currentIndex !== false && $index === $currentIndex => 'current',
                    default => 'upcoming',
                };

                return [
                    'key' => (string) $step['key'],
                    'label' => (string) ($step['label'] ?? ucwords(str_replace('_', ' ', (string) $step['key']))),
                    'description' => (string) ($step['status'] ?? ''),
                    'state' => $state,
                ];
            })->all();
        } else {
            $timeline = [
                [
                    'key' => 'submitted',
                    'label' => 'Submitted',
                    'description' => 'Your online enrollment application was received.',
                    'state' => 'completed',
                ],
                [
                    'key' => 'under_review',
                    'label' => 'Under Review',
                    'description' => 'Admissions and registrar staff are reviewing your submission.',
                    'state' => $isCancelledOrRejected
                        ? 'halted'
                        : ($isApprovedStage ? 'completed' : 'current'),
                ],
                [
                    'key' => 'approved_requirements',
                    'label' => 'Approved / Requirements',
                    'description' => 'Submit required documents and complete registrar & billing verification.',
                    'state' => $isCancelledOrRejected
                        ? 'upcoming'
                        : ($isEnrolled ? 'completed' : ($isApprovedStage ? 'current' : 'upcoming')),
                ],
                [
                    'key' => 'enrolled',
                    'label' => 'Enrolled',
                    'description' => 'Officially enrolled with access to your Student Portal.',
                    'state' => $isEnrolled ? 'completed' : 'upcoming',
                ],
            ];
        }

        $statusLabel = match (true) {
            $isCancelledOrRejected => 'Application Closed / Cancelled',
            $isEnrolled => 'Enrolled',
            $latestEnrollment?->status !== null && $latestEnrollment->status !== '' => (string) $latestEnrollment->status,
            $isApprovedStage => 'Approved / Requirements Verification',
            default => 'Under Review',
        };

        $hasPortalAccount = $student->user_id !== null
            || User::query()->whereRaw('LOWER(email) = ?', [$normalizedEmail])->exists();

        $studentConfig = app(StudentConfigurationService::class)->get($student->school_id);
        $allowStudentSelfSignup = (bool) ($studentConfig['signup']['allow_student_self_signup'] ?? true);
        $hasActiveSchool = $student->school_id !== null && (bool) $student->school?->is_active;

        $canActivatePortal = ! $isCancelledOrRejected
            && ! $hasPortalAccount
            && $allowStudentSelfSignup
            && $hasActiveSchool
            && in_array($studentStatusValue, StudentStatus::registerableValues(), true);

        $docLocation = $student->DocumentLocation;
        $trackedDocs = ['birth_certificate', 'form_138', 'good_moral_cert', 'picture_1x1'];
        $docsUploaded = 0;
        foreach ($trackedDocs as $field) {
            $val = $docLocation?->getAttribute($field);
            if (is_string($val) && mb_trim($val) !== '') {
                $docsUploaded++;
            }
        }

        return response()->json([
            'found' => true,
            'application' => [
                'reference_id' => (string) $student->student_id,
                'applicant_name' => mb_trim(sprintf('%s %s', (string) $student->first_name, (string) $student->last_name)),
                'email' => (string) $student->email,
                'program' => $student->Course?->title ?? $student->Course?->code,
                'program_code' => $student->Course?->code,
                'department' => $student->Course?->department?->name ?? $student->Course?->department?->code,
                'submitted_at' => $student->created_at?->format('F j, Y'),
                'school_year' => $latestEnrollment?->school_year,
                'semester' => $latestEnrollment?->semester,
                'status' => $studentStatusValue,
                'status_label' => $statusLabel,
                'is_cancelled' => $isCancelledOrRejected,
                'documents_on_file' => $docsUploaded,
                'documents_total' => count($trackedDocs),
                'timeline' => $timeline,
                'can_activate_portal' => $canActivatePortal,
                'has_portal_account' => $hasPortalAccount,
                'signup_url' => $canActivatePortal ? url('/signup?email='.urlencode((string) $student->email)) : null,
                'login_url' => url('/login'),
            ],
        ]);
    }

    /**
     * Look up an existing student record after verifying identity via either
     * an authenticated user bound to that student or a single-use email OTP.
     * Upon OTP verification, issues scoped single-use action proofs for
     * subject loading and submission.
     */
    public function lookup(Request $request, EnrollmentIdentityProofService $proofs): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'student_id' => ['required', 'string', 'max:64'],
            'verification_code' => ['nullable', 'string', 'max:32'],
        ]);

        $normalizedEmail = $proofs->normalizeEmail((string) $validated['email']);
        $studentNumber = $proofs->normalizeIdentifier((string) $validated['student_id']);
        $verificationCode = is_string($validated['verification_code'] ?? null)
            ? mb_trim($validated['verification_code'])
            : '';

        $student = $proofs->resolveCandidateStudent($normalizedEmail, $studentNumber);
        $sessionId = $this->sessionId($request);
        $verifiedViaSession = false;

        if ($request->user() !== null) {
            if (! $student instanceof Student || ! $proofs->isUserBoundToStudent($request->user(), $student)) {
                return response()->json([
                    'matched' => false,
                    'message' => EnrollmentIdentityProofService::GENERIC_FAILURE_MESSAGE,
                ], 403);
            }

            $verifiedViaSession = true;
        } else {
            if ($verificationCode === '') {
                return response()->json([
                    'matched' => false,
                    'verification_required' => true,
                    'message' => EnrollmentIdentityProofService::VERIFICATION_REQUIRED_MESSAGE,
                ], 401);
            }

            if (
                ! $student instanceof Student
                || ! $proofs->verifyAndConsumeOtp(
                    action: EnrollmentIdentityProofService::ACTION_CONTINUING_LOOKUP,
                    code: $verificationCode,
                    student: $student,
                    email: $normalizedEmail,
                    studentNumber: $studentNumber,
                    sessionId: $sessionId,
                )
            ) {
                return response()->json([
                    'matched' => false,
                    'message' => EnrollmentIdentityProofService::GENERIC_FAILURE_MESSAGE,
                ], 403);
            }
        }

        $student->loadMissing(['Course' => fn ($query) => $query->withoutSchoolScope()->with('department')]);

        $response = [
            'matched' => true,
            'verification_method' => $verifiedViaSession ? 'session' : 'email_otp',
            'student' => $this->serializeMatchedStudent($student),
        ];

        if (! $verifiedViaSession) {
            $response['subjects_proof'] = $proofs->issueActionProof(
                action: EnrollmentIdentityProofService::ACTION_CONTINUING_SUBJECTS,
                student: $student,
                email: $normalizedEmail,
                studentNumber: $studentNumber,
                sessionId: $sessionId,
            );
            $response['submit_proof'] = $proofs->issueActionProof(
                action: EnrollmentIdentityProofService::ACTION_CONTINUING_SUBMIT,
                student: $student,
                email: $normalizedEmail,
                studentNumber: $studentNumber,
                sessionId: $sessionId,
            );
            $response['proof_expires_in_seconds'] = EnrollmentIdentityProofService::PROOF_TTL_SECONDS;
        }

        return response()->json($response);
    }

    /**
     * Return the subjects available for a returning student's course, scoped to
     * the requested (or system default) academic period with search and
     * pagination. Requires an authenticated bound student or a single-use
     * `continuing_subjects` proof issued during verified lookup.
     */
    public function subjectsFor(
        Request $request,
        GeneralSettingsService $settings,
        EnrollmentIdentityProofService $proofs,
    ): JsonResponse {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'student_id' => ['required', 'string', 'max:64'],
            'search' => ['nullable', 'string', 'max:100'],
            'academic_year' => ['nullable', 'integer', 'min:1'],
            'semester' => ['nullable', 'integer', 'in:1,2,3'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
            'proof_token' => ['nullable', 'string', 'max:256'],
        ]);

        $normalizedEmail = $proofs->normalizeEmail((string) $validated['email']);
        $studentNumber = $proofs->normalizeIdentifier((string) $validated['student_id']);
        $proofToken = is_string($validated['proof_token'] ?? null)
            ? mb_trim($validated['proof_token'])
            : '';

        $student = $proofs->resolveCandidateStudent($normalizedEmail, $studentNumber);

        if ($request->user() !== null) {
            if (! $student instanceof Student || ! $proofs->isUserBoundToStudent($request->user(), $student)) {
                return response()->json([
                    'message' => EnrollmentIdentityProofService::GENERIC_FAILURE_MESSAGE,
                ], 403);
            }
        } else {
            if ($proofToken === '') {
                return response()->json([
                    'verification_required' => true,
                    'message' => EnrollmentIdentityProofService::VERIFICATION_REQUIRED_MESSAGE,
                ], 401);
            }

            if (
                ! $student instanceof Student
                || ! $proofs->consumeActionProof(
                    token: $proofToken,
                    expectedAction: EnrollmentIdentityProofService::ACTION_CONTINUING_SUBJECTS,
                    student: $student,
                    email: $normalizedEmail,
                    studentNumber: $studentNumber,
                    sessionId: $this->sessionId($request),
                )
            ) {
                return response()->json([
                    'message' => EnrollmentIdentityProofService::GENERIC_FAILURE_MESSAGE,
                ], 403);
            }
        }

        $student->loadMissing(['Course' => fn ($query) => $query->withoutSchoolScope()]);

        if (! $student->course_id) {
            return response()->json([], 404);
        }

        $studentTypeValue = $student->student_type instanceof StudentType
            ? $student->student_type->value
            : (string) $student->student_type;
        if (isset($validated['academic_year'])) {
            $configuredYearLevels = $this->resolveConfiguredYearLevels($student, $studentTypeValue, app(StudentConfigurationService::class));
            $allowedYearValues = array_map(static fn (array $item): int => (int) $item['value'], $configuredYearLevels);
            if ($allowedYearValues !== [] && ! in_array((int) $validated['academic_year'], $allowedYearValues, true)) {
                throw ValidationException::withMessages([
                    'academic_year' => 'The selected year level is not available for your student configuration.',
                ]);
            }
        }

        $schoolYear = $settings->getSystemDefaultSchoolYearString();
        $semester = isset($validated['semester']) && $validated['semester'] !== ''
            ? (int) $validated['semester']
            : $settings->getSystemDefaultSemester();
        $academicYear = isset($validated['academic_year'])
            ? (int) $validated['academic_year']
            : ($student->academic_year !== null ? (int) $student->academic_year : null);

        $schoolId = $this->resolveSiteSchoolId($student);
        $resolvedBilling = $this->resolveContinuingBillingConfiguration(
            student: $student,
            schoolId: $schoolId,
            schoolYear: $schoolYear,
            semester: $semester,
            academicYear: $academicYear,
        );
        $feeConfiguration = $resolvedBilling['configuration'];
        $feeCalculator = app(EnrollmentFeeCalculator::class);
        $resolvedLectureRate = (float) ($feeConfiguration['course_lecture_rate_per_unit'] ?? 0);
        $resolvedLaboratoryRate = (float) ($feeConfiguration['course_laboratory_rate_per_unit'] ?? 0);

        // Determine which subject codes have at least one class open this period
        // (mirrors the admin searchSubjects logic so the ⭐ indicator works).
        $subjectsWithClasses = collect();
        try {
            $classesQuery = Classes::query()
                ->select(['id', 'subject_code', 'subject_ids', 'course_codes'])
                ->where('school_year', $schoolYear)
                ->where('semester', $semester);

            if ($student->school_id !== null) {
                $classesQuery->where(function ($query) use ($student): void {
                    $query->where('school_id', $student->school_id)
                        ->orWhereNull('school_id');
                });
            }

            $courseIdStr = (string) $student->course_id;
            $courseIdInt = (int) $student->course_id;
            $classesQuery->whereNotNull('course_codes')
                ->where(function ($query) use ($courseIdInt, $courseIdStr): void {
                    $query->whereJsonContains('course_codes', $courseIdInt)
                        ->orWhereJsonContains('course_codes', $courseIdStr);
                });

            $allSubjectIds = [];
            $classesQuery->chunkById(500, function ($chunk) use ($courseIdStr, &$allSubjectIds, $subjectsWithClasses): void {
                foreach ($chunk as $class) {
                    if (! is_array($class->course_codes)) {
                        continue;
                    }
                    $courseCodesAsStrings = array_map(strval(...), $class->course_codes);
                    if (! in_array($courseIdStr, $courseCodesAsStrings, true)) {
                        continue;
                    }

                    if (! empty($class->subject_ids) && is_array($class->subject_ids)) {
                        foreach ($class->subject_ids as $subjectId) {
                            if (is_numeric($subjectId) && (int) $subjectId > 0) {
                                $allSubjectIds[(int) $subjectId] = (int) $subjectId;
                            }
                        }
                    }

                    if (! empty($class->subject_code)) {
                        $codes = array_map(trim(...), explode(',', (string) $class->subject_code));
                        foreach ($codes as $code) {
                            if ($code !== '') {
                                $subjectsWithClasses->push($code);
                            }
                        }
                    }
                }
            });

            if ($allSubjectIds !== []) {
                foreach (array_chunk(array_values($allSubjectIds), 500) as $idBatch) {
                    foreach (Subject::query()->whereIn('id', $idBatch)->pluck('code') as $code) {
                        if (is_string($code) && $code !== '') {
                            $subjectsWithClasses->push($code);
                        }
                    }
                }
            }
        } catch (Throwable) {
            // If the Classes lookup fails, continue with an empty "has_classes" set.
        }
        $subjectsWithClasses = $subjectsWithClasses->unique()->values();

        $search = mb_trim((string) ($validated['search'] ?? ''));
        $page = max(1, (int) ($validated['page'] ?? 1));
        $perPage = isset($validated['per_page'])
            ? min(200, max(1, (int) $validated['per_page']))
            : (isset($validated['page']) ? 50 : 200);
        $offset = ($page - 1) * $perPage;

        $subjectsQuery = Subject::query()
            ->with('course')
            ->where('course_id', $student->course_id);

        if ($search !== '') {
            $subjectsQuery->where(function ($query) use ($search): void {
                $query->whereLike('code', "%{$search}%")
                    ->orWhereLike('title', "%{$search}%");
            });
        }

        $total = (clone $subjectsQuery)->count();

        $subjects = $subjectsQuery
            ->orderBy('academic_year')
            ->orderBy('semester')
            ->orderBy('code')
            ->orderBy('id')
            ->offset($offset)
            ->limit($perPage)
            ->get()
            ->map(function (Subject $subject) use ($subjectsWithClasses, $feeCalculator, $feeConfiguration, $resolvedLectureRate, $resolvedLaboratoryRate): array {
                $standardQuote = $feeCalculator->subject($subject->toArray(), $feeConfiguration, false);
                $modularQuote = $feeCalculator->subject($subject->toArray(), $feeConfiguration, true);

                return [
                    'id' => $subject->id,
                    'code' => $subject->code,
                    'title' => $subject->title,
                    'lecture' => (int) ($subject->lecture ?? 0),
                    'laboratory' => (int) ($subject->laboratory ?? 0),
                    'academic_year' => (int) ($subject->academic_year ?? 0),
                    'semester' => (int) ($subject->semester ?? 0),
                    'lec_per_unit' => $resolvedLectureRate,
                    'lab_per_unit' => $resolvedLaboratoryRate,
                    'has_classes' => $subjectsWithClasses->contains($subject->code),
                    'standard_quote' => $standardQuote,
                    'modular_quote' => $modularQuote,
                ];
            })
            ->values();

        return response()->json([
            'course' => [
                'id' => $student->Course?->id,
                'code' => $student->Course?->code,
                'title' => $student->Course?->title,
                'lec_per_unit' => $resolvedLectureRate,
                'lab_per_unit' => $resolvedLaboratoryRate,
                'miscellaneous' => $resolvedBilling['miscellaneous_fee'],
                'miscellaneous_fee_configured' => $resolvedBilling['miscellaneous_fee_configured'],
            ],
            'billing' => [
                'runtime' => $resolvedBilling['runtime'],
                'lecture_fee_basis' => (string) ($feeConfiguration['lecture_fee_basis'] ?? EnrollmentFeeCalculator::Defaults['lecture_fee_basis']),
                'laboratory_fee_basis' => (string) ($feeConfiguration['laboratory_fee_basis'] ?? EnrollmentFeeCalculator::Defaults['laboratory_fee_basis']),
                'nstp_code_marker' => (string) ($feeConfiguration['nstp_code_marker'] ?? EnrollmentFeeCalculator::Defaults['nstp_code_marker']),
                'nstp_lecture_multiplier' => (float) ($feeConfiguration['nstp_lecture_multiplier'] ?? EnrollmentFeeCalculator::Defaults['nstp_lecture_multiplier']),
                'modular_laboratory_multiplier' => (float) ($feeConfiguration['modular_laboratory_multiplier'] ?? EnrollmentFeeCalculator::Defaults['modular_laboratory_multiplier']),
                'modular_fee' => round((float) ($feeConfiguration['modular_fee'] ?? EnrollmentFeeCalculator::Defaults['modular_fee']), 2),
                'miscellaneous_fee' => $resolvedBilling['miscellaneous_fee'],
                'miscellaneous_fee_configured' => $resolvedBilling['miscellaneous_fee_configured'],
                'estimate_notice' => 'Estimated fees based on the current billing policy. Final fees are pinned when you submit and confirmed by the registrar.',
            ],
            'subjects' => $subjects,
            'period' => [
                'school_year' => $schoolYear,
                'semester' => $semester,
            ],
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'has_more' => ($offset + $subjects->count()) < $total,
            ],
        ]);
    }

    /**
     * Create a StudentEnrollment for a returning student after verifying identity
     * via either an authenticated bound student session or a single-use
     * `continuing_submit` proof issued during verified lookup. Uses the student's
     * existing course_id (course is locked) and creates subject enrollments + tuition breakdown.
     */
    public function storeContinuing(
        Request $request,
        GeneralSettingsService $settings,
        EnrollmentService $enrollmentService,
        EnrollmentWorkflowCoordinator $workflowCoordinator,
        EnrollmentIdentityProofService $proofs,
    ): RedirectResponse|JsonResponse {
        $identityInput = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'student_id' => ['required', 'string', 'max:64'],
            'proof_token' => ['nullable', 'string', 'max:256'],
        ]);

        $normalizedEmail = $proofs->normalizeEmail((string) $identityInput['email']);
        $studentNumber = $proofs->normalizeIdentifier((string) $identityInput['student_id']);
        $proofToken = is_string($identityInput['proof_token'] ?? null)
            ? mb_trim($identityInput['proof_token'])
            : '';
        $sessionId = $this->sessionId($request);

        $student = $proofs->resolveCandidateStudent($normalizedEmail, $studentNumber);
        $verifiedViaSession = false;

        if ($request->user() !== null) {
            if (! $student instanceof Student || ! $proofs->isUserBoundToStudent($request->user(), $student)) {
                return $this->rejectContinuingIdentity($request, 403, EnrollmentIdentityProofService::GENERIC_FAILURE_MESSAGE);
            }

            $verifiedViaSession = true;
        } else {
            if ($proofToken === '') {
                return $this->rejectContinuingIdentity($request, 401, EnrollmentIdentityProofService::VERIFICATION_REQUIRED_MESSAGE, verificationRequired: true);
            }

            if (
                ! $student instanceof Student
                || ! $proofs->isActionProofValid(
                    token: $proofToken,
                    expectedAction: EnrollmentIdentityProofService::ACTION_CONTINUING_SUBMIT,
                    student: $student,
                    email: $normalizedEmail,
                    studentNumber: $studentNumber,
                    sessionId: $sessionId,
                )
            ) {
                return $this->rejectContinuingIdentity($request, 403, EnrollmentIdentityProofService::GENERIC_FAILURE_MESSAGE);
            }
        }

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'student_id' => ['required', 'string', 'max:64'],
            'proof_token' => ['nullable', 'string', 'max:256'],
            'academic_year' => ['required', 'integer', 'min:1'],
            'semester' => ['nullable', 'integer', 'in:1,2,3'],
            'subjects' => ['required', 'array', 'min:1'],
            'subjects.*.subject_id' => ['required', 'integer', 'distinct', 'exists:subject,id'],
            'subjects.*.is_modular' => ['sometimes', 'boolean'],
            'consent' => ['accepted'],
            'marketing_consent' => ['sometimes', 'boolean'],
            'legal_notice_hash' => ['nullable', 'string', 'size:64'],
        ], [
            'consent.accepted' => 'You must confirm that the information is accurate and you agree to the data privacy notice.',
            'subjects.required' => 'Please select at least one subject to enroll in.',
            'subjects.min' => 'Please select at least one subject to enroll in.',
        ]);

        if (! Feature::active(\App\Features\Toggles\OnlineCollegeEnrollment::class) && ! Feature::active(\App\Features\Toggles\OnlineTesdaEnrollment::class)) {
            return back()->with('flash', [
                'error' => 'Online enrollment is currently unavailable. Please contact the registrar.',
            ]);
        }

        $student->loadMissing(['Course' => fn ($query) => $query->withoutSchoolScope()]);

        $studentStatusValue = $student->status instanceof StudentStatus
            ? $student->status->value
            : (string) ($student->status ?? '');
        if (in_array($studentStatusValue, [
            StudentStatus::Rejected->value,
            StudentStatus::Withdrawn->value,
            StudentStatus::Dropped->value,
            StudentStatus::Graduated->value,
            StudentStatus::Transferred->value,
            StudentStatus::OnLeave->value,
        ], true)) {
            return back()->with('flash', [
                'error' => 'Your student status is not eligible for online re-enrollment. Please contact the registrar.',
            ]);
        }

        if (! $student->course_id) {
            return back()->with('flash', [
                'error' => 'Your student record has no course on file. Please contact the registrar.',
            ]);
        }

        $featureSchoolId = $this->resolveSiteSchoolId($student);
        $rawStudentType = $student->student_type instanceof BackedEnum
            ? (string) $student->student_type->value
            : (is_string($student->student_type) ? $student->student_type : '');
        $studentTypeValue = mb_strtolower(mb_trim($rawStudentType));
        if ($studentTypeValue === '' && $student->Course instanceof Course) {
            $courseKind = app(CurriculumCapabilityResolver::class)->kindForCourse($student->Course);
            $studentTypeValue = $courseKind === 'tesda_qualification' ? 'tesda' : 'college';
        }
        $isTesdaPath = $studentTypeValue === 'tesda'
            || ($studentTypeValue !== 'college'
                && $student->Course instanceof Course
                && app(CurriculumCapabilityResolver::class)->kindForCourse($student->Course) === 'tesda_qualification');

        $tenantContext = app(\App\Services\TenantContext::class);
        $previousSchoolId = $tenantContext->getCurrentSchoolId();
        $switchedTenant = $featureSchoolId !== null && $previousSchoolId !== $featureSchoolId;
        if ($switchedTenant) {
            $tenantContext->setCurrentSchoolId($featureSchoolId);
        }
        try {
            $typeFeatureActive = $isTesdaPath
                ? Feature::active(\App\Features\Toggles\OnlineTesdaEnrollment::class)
                : Feature::active(\App\Features\Toggles\OnlineCollegeEnrollment::class);
        } finally {
            if ($switchedTenant) {
                $tenantContext->setCurrentSchoolId($previousSchoolId);
            }
        }

        if (! $typeFeatureActive) {
            return back()->with('flash', [
                'error' => $isTesdaPath
                    ? 'TESDA online enrollment is currently unavailable. Please contact the registrar.'
                    : 'College online enrollment is currently unavailable. Please contact the registrar.',
            ]);
        }

        $configuredYearLevels = $this->resolveConfiguredYearLevels($student, $studentTypeValue, app(StudentConfigurationService::class));
        $allowedYearValues = array_map(static fn (array $item): int => (int) $item['value'], $configuredYearLevels);
        if ($allowedYearValues !== [] && ! in_array((int) $validated['academic_year'], $allowedYearValues, true)) {
            throw ValidationException::withMessages([
                'academic_year' => 'The selected year level is not available for your student configuration.',
            ]);
        }

        $blockingHolds = app(\App\Services\StudentHoldService::class)
            ->blockingEnrollmentHoldsForStudentRecord($student);
        if ($blockingHolds->isNotEmpty()) {
            return back()->with('flash', [
                'error' => 'You currently have an active clearance/account hold that prevents online re-enrollment. Please settle it with the registrar or finance office.',
            ]);
        }

        $requestedSubjectIds = collect($validated['subjects'])
            ->pluck('subject_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $subjectModels = Subject::query()
            ->with('course')
            ->where('course_id', $student->course_id)
            ->whereIn('id', $requestedSubjectIds)
            ->get()
            ->keyBy('id');

        if ($subjectModels->count() !== count($requestedSubjectIds)) {
            throw ValidationException::withMessages([
                'subjects' => 'One or more selected subjects do not belong to your course.',
            ]);
        }

        $systemSchoolYearStart = $settings->getSystemDefaultSchoolYearStart();
        $schoolYear = $systemSchoolYearStart.' - '.($systemSchoolYearStart + 1);
        $semester = (int) ($validated['semester'] ?? $settings->getSystemDefaultSemester());

        $schoolId = $this->resolveSiteSchoolId($student);
        $periodService = app(\App\Services\EnrollmentPeriodService::class);
        $periodStatus = $this->resolvePublicEnrollmentPeriod($schoolId, $schoolYear, $semester);
        if (
            ($periodStatus['configured'] ?? false) === true
            && ($periodStatus['enforce_windows'] ?? false) === true
            && ($periodStatus['can_enroll'] ?? true) === false
        ) {
            return back()->with('flash', [
                'error' => (string) ($periodStatus['summary_text'] ?? 'The enrollment window for this term is currently closed.'),
            ]);
        }
        $automaticAdditionalFees = $periodService->appendLateFeeIfApplicable([], $periodStatus);

        $submittedSubjects = collect($validated['subjects'])
            ->map(function (array $row) use ($subjectModels): array {
                /** @var Subject $subject */
                $subject = $subjectModels->get((int) $row['subject_id']);

                return [
                    'subject_id' => $subject->id,
                    'is_modular' => (bool) ($row['is_modular'] ?? false),
                    'enrolled_lecture_units' => (int) ($subject->lecture ?? 0),
                    'enrolled_laboratory_units' => (int) ($subject->laboratory ?? 0),
                ];
            })
            ->values()
            ->all();

        $semesterLabel = match ($semester) {
            1 => '1st Semester',
            2 => '2nd Semester',
            3 => 'Summer',
            default => 'Semester '.$semester,
        };

        // Duplicate guard 1: any active enrollment for this exact student row in the
        // given school year + semester (cancelled/rejected terms allow re-submission).
        $schoolYearVariants = StudentEnrollment::schoolYearVariants($schoolYear);
        $existing = StudentEnrollment::query()
            ->where('student_id', $student->id)
            ->whereIn('school_year', $schoolYearVariants)
            ->where('semester', $semester)
            ->where(static function ($active): void {
                $active->whereNull('terminal_outcome')
                    ->orWhereNotIn('terminal_outcome', ['cancelled', 'rejected']);
            })
            ->first();

        // Duplicate guard 2: catch duplicate Student records that share the
        // same identity as this student (same email OR same name + birth_date).
        // Blocks re-enrollment submitted under a different student row.
        if (! $existing) {
            $relatedStudentIds = Student::query()
                ->where('id', '!=', $student->id)
                ->where(function ($query) use ($student): void {
                    if ($student->email !== null && $student->email !== '') {
                        $query->orWhereRaw('LOWER(email) = ?', [Str::lower((string) $student->email)]);
                    }
                    if ($student->birth_date !== null) {
                        $query->orWhere(function ($q) use ($student): void {
                            $q->whereRaw('LOWER(first_name) = ?', [mb_strtolower((string) $student->first_name)])
                                ->whereRaw('LOWER(last_name) = ?', [mb_strtolower((string) $student->last_name)])
                                ->whereDate('birth_date', Carbon::parse($student->birth_date)->toDateString());
                        });
                    }
                })
                ->pluck('id');

            if ($relatedStudentIds->isNotEmpty()) {
                $existing = StudentEnrollment::query()
                    ->whereIn('student_id', $relatedStudentIds)
                    ->whereIn('school_year', $schoolYearVariants)
                    ->where('semester', $semester)
                    ->where(static function ($active): void {
                        $active->whereNull('terminal_outcome')
                            ->orWhereNotIn('terminal_outcome', ['cancelled', 'rejected']);
                    })
                    ->first();
            }
        }

        if ($existing) {
            return redirect()->route('enrollment.create')->with('flash', [
                'error' => sprintf(
                    'An enrollment is already on file for SY %s, Semester %d matching your student record. Please contact the registrar if you need changes.',
                    $schoolYear,
                    $semester
                ),
            ]);
        }

        $legalNotices = app(LegalNoticeSettingsService::class);
        $schoolId = $this->resolveSiteSchoolId($student);
        $resolvedNotice = $legalNotices->resolveForSchoolId($schoolId);
        $legalNotices->assertNoticeHashMatches(
            $resolvedNotice,
            isset($validated['legal_notice_hash']) ? (string) $validated['legal_notice_hash'] : null,
        );

        if (! $verifiedViaSession) {
            $consumed = $proofs->consumeActionProof(
                token: $proofToken,
                expectedAction: EnrollmentIdentityProofService::ACTION_CONTINUING_SUBMIT,
                student: $student,
                email: $normalizedEmail,
                studentNumber: $studentNumber,
                sessionId: $sessionId,
            );

            if (! $consumed) {
                return $this->rejectContinuingIdentity($request, 403, EnrollmentIdentityProofService::GENERIC_FAILURE_MESSAGE);
            }
        }

        try {
            [$enrollment, $tuition] = DB::transaction(function () use ($validated, $submittedSubjects, $subjectModels, $student, $schoolYear, $semester, $enrollmentService, $workflowCoordinator, $legalNotices, $schoolId, $resolvedNotice, $automaticAdditionalFees): array {
                $consentTimestamp = now();
                $marketingConsent = (bool) ($validated['marketing_consent'] ?? false);
                $student->update([
                    'privacy_consent_at' => $consentTimestamp,
                    'marketing_consent' => $marketingConsent,
                    'marketing_consent_at' => $marketingConsent ? $consentTimestamp : null,
                ]);

                $priorCancelledAttempts = StudentEnrollment::withTrashed()
                    ->where('student_id', $student->id)
                    ->whereIn('school_year', StudentEnrollment::schoolYearVariants($schoolYear))
                    ->where('semester', $semester)
                    ->whereIn('terminal_outcome', ['cancelled', 'rejected'])
                    ->count();
                $continuingIdempotencyKey = sprintf(
                    'continuing-%d-%s-%d%s',
                    $student->id,
                    str_replace(' ', '', $schoolYear),
                    $semester,
                    $priorCancelledAttempts > 0 ? '-attempt-'.($priorCancelledAttempts + 1) : '',
                );

                $submission = new EnrollmentSubmissionData(
                    enrollmentAttributes: [
                        'school_id' => $schoolId,
                        'student_id' => $student->id,
                        'course_id' => $student->course_id,
                        'semester' => $semester,
                        'academic_year' => (int) $validated['academic_year'],
                        'school_year' => $schoolYear,
                    ],
                    subjects: $submittedSubjects,
                    additionalFees: $automaticAdditionalFees,
                    billingOverrides: ['discount_percentage' => 0, 'downpayment' => 0],
                    channel: 'continuing',
                    idempotencyKey: $continuingIdempotencyKey,
                );
                $enrollment = $workflowCoordinator->submit(
                    $submission,
                    function (StudentEnrollment $legacyEnrollment) use ($validated, $submittedSubjects, $subjectModels, $schoolId, $student, $schoolYear, $semester, $enrollmentService, $automaticAdditionalFees): void {
                        $feeCalculator = app(EnrollmentFeeCalculator::class);
                        $feeConfiguration = app(EnrollmentFeePolicy::class)->forEnrollment($legacyEnrollment);
                        $legacySubjects = [];

                        foreach ($submittedSubjects as $subjectData) {
                            /** @var Subject $subject */
                            $subject = $subjectModels->get((int) $subjectData['subject_id']);
                            $fees = $feeCalculator->subject(
                                $subject->toArray(),
                                $feeConfiguration,
                                (bool) $subjectData['is_modular'],
                                $subjectData,
                            );

                            $row = [
                                ...$subjectData,
                                'lecture_fee' => $fees['lecture_fee'],
                                'laboratory_fee' => $fees['laboratory_fee'],
                            ];
                            $legacySubjects[] = $row;

                            $legacyEnrollment->subjectsEnrolled()->create([
                                ...$row,
                                'school_id' => $schoolId,
                                'class_id' => null,
                                'student_id' => $student->id,
                                'academic_year' => (int) $validated['academic_year'],
                                'school_year' => $schoolYear,
                                'semester' => $semester,
                            ]);
                        }
                        foreach ($automaticAdditionalFees as $fee) {
                            $legacyEnrollment->additionalFees()->create([
                                'fee_name' => (string) $fee['fee_name'],
                                'amount' => round((float) $fee['amount'], 2),
                            ]);
                        }
                        $tuition = $enrollmentService->createStudentTuition($legacyEnrollment, [
                            'subjectsEnrolled' => $legacySubjects,
                            'discount' => 0,
                            'downpayment' => 0,
                            'additionalFees' => $automaticAdditionalFees,
                        ]);
                        if (! $tuition instanceof StudentTuition) {
                            throw new LegacyTuitionCreationException('Failed to create the tuition assessment for continuing enrollment.');
                        }
                    },
                );
                $enrollment->load(['subjectsEnrolled.subject', 'studentTuition', 'policySnapshot', 'course']);
                $tuition = $enrollment->studentTuition;

                $legalNotices->recordEnrollmentConsent(
                    resolved: $resolvedNotice,
                    flow: EnrollmentConsentRecord::FLOW_CONTINUING_ENROLLMENT,
                    student: $student,
                    studentEnrollmentId: $enrollment->id,
                    marketingConsented: $marketingConsent,
                    consentedAt: $consentTimestamp,
                );

                return [$enrollment, $tuition];
            });

            try {
                $recipients = app(EnrollmentNotificationRecipientService::class)
                    ->continuingEnrollmentRecipients($enrollment);

                if ($recipients->isNotEmpty()) {
                    $enrollmentUrl = route(
                        'admin.student-enrollments.open',
                        ['record' => $enrollment->id],
                        false
                    );

                    FilamentNotification::make()
                        ->title('New Re-Enrollment Submitted')
                        ->body(sprintf(
                            'Continuing enrollment #%d was submitted for %s, %s.',
                            $enrollment->id,
                            $semesterLabel,
                            $schoolYear
                        ))
                        ->icon('heroicon-o-user-plus')
                        ->success()
                        ->actions([
                            \Filament\Actions\Action::make('view')
                                ->label('View Enrollment')
                                ->icon('heroicon-o-arrow-top-right-on-square')
                                ->url($enrollmentUrl)
                                ->openUrlInNewTab(),
                        ])
                        ->sendToDatabase($recipients);
                }
            } catch (Exception $notifException) {
                Log::warning('Admin notification failed for continuing enrollment', [
                    'enrollment_id' => $enrollment->id,
                    'error' => $notifException->getMessage(),
                ]);
            }
        } catch (Exception $exception) {
            Log::error('Failed to save continuing student re-enrollment.', [
                'exception' => $exception,
            ]);

            $redirect = back()->with('flash', [
                'error' => config('app.debug')
                    ? 'We could not save your re-enrollment: '.$exception->getMessage()
                    : ($verifiedViaSession
                        ? 'We could not save your re-enrollment. Please try again or contact the registrar.'
                        : 'We could not save your re-enrollment. Please verify your identity again and retry, or contact the registrar.'),
            ]);

            if (! $verifiedViaSession) {
                return $redirect->withErrors([
                    'identity_proof' => EnrollmentIdentityProofService::VERIFICATION_REQUIRED_MESSAGE,
                ]);
            }

            return $redirect;
        }

        // Build a rich summary payload for the success screen from persisted rows.
        $enrollment->load(['subjectsEnrolled.subject', 'studentTuition', 'policySnapshot', 'course']);
        $tuition = $enrollment->studentTuition;
        $persistedFeePolicy = app(EnrollmentFeePolicy::class)->forEnrollment($enrollment);
        $modularFeePerSubject = round(
            (float) ($persistedFeePolicy['modular_fee'] ?? EnrollmentFeeCalculator::Defaults['modular_fee']),
            2,
        );

        $subjectsSummary = $enrollment->subjectsEnrolled->map(function ($subjectEnrollment) use ($modularFeePerSubject): array {
            $isModular = (bool) $subjectEnrollment->is_modular;

            return [
                'code' => $subjectEnrollment->subject?->code ?? '—',
                'title' => $subjectEnrollment->subject?->title ?? 'Subject',
                'lecture_units' => (int) ($subjectEnrollment->enrolled_lecture_units ?? $subjectEnrollment->subject?->lecture ?? 0),
                'laboratory_units' => (int) ($subjectEnrollment->enrolled_laboratory_units ?? $subjectEnrollment->subject?->laboratory ?? 0),
                'is_modular' => $isModular,
                'lecture_fee' => round((float) ($subjectEnrollment->lecture_fee ?? 0), 2),
                'laboratory_fee' => round((float) ($subjectEnrollment->laboratory_fee ?? 0), 2),
                'modular_fee' => $isModular ? $modularFeePerSubject : 0.0,
            ];
        })->values()->all();

        $modularCount = $enrollment->subjectsEnrolled
            ->filter(static fn ($row): bool => (bool) $row->is_modular && ! (bool) $row->exclude_from_tuition)
            ->count();
        $totalModular = round($modularCount * $modularFeePerSubject, 2);

        $totalUnits = array_sum(array_map(
            static fn (array $s): int => $s['lecture_units'] + $s['laboratory_units'],
            $subjectsSummary
        ));

        $yearLevelLabel = match ((int) $validated['academic_year']) {
            1 => '1st Year',
            2 => '2nd Year',
            3 => '3rd Year',
            4 => '4th Year',
            default => 'Year '.$validated['academic_year'],
        };

        return redirect()->route('enrollment.create')->with('flash', [
            'success' => sprintf(
                'Re-enrollment submitted for %s %s (Student ID: %s). The registrar will review your subjects and confirm your final tuition.',
                (string) $student->first_name,
                (string) $student->last_name,
                (string) $student->student_id
            ),
            'studentId' => (string) $student->student_id,
            'studentName' => sprintf('%s %s', (string) $student->first_name, (string) $student->last_name),
            'course' => $student->Course?->title,
            'courseCode' => $student->Course?->code,
            'continuing' => true,
            'schoolYear' => $schoolYear,
            'semester' => $semester,
            'semesterLabel' => $semesterLabel,
            'academicYear' => (int) $validated['academic_year'],
            'yearLevelLabel' => $yearLevelLabel,
            'subjects' => $subjectsSummary,
            'totalUnits' => $totalUnits,
            'tuition' => $tuition ? [
                'total_lectures' => (float) $tuition->total_lectures,
                'total_laboratory' => (float) $tuition->total_laboratory,
                'modular_count' => $modularCount,
                'modular_fee_per_subject' => $modularFeePerSubject,
                'total_modular' => $totalModular,
                'total_tuition' => (float) $tuition->total_tuition,
                'miscellaneous' => (float) $tuition->total_miscelaneous_fees,
                'overall' => (float) $tuition->overall_tuition,
                'balance' => (float) $tuition->total_balance,
            ] : null,
        ]);
    }

    /**
     * Resolve the effective billing configuration for continuing-enrollment fee quotes.
     *
     * @return array{
     *     runtime: string,
     *     configuration: array<string, mixed>,
     *     miscellaneous_fee: ?float,
     *     miscellaneous_fee_configured: bool,
     * }
     */
    private function resolveContinuingBillingConfiguration(
        Student $student,
        ?int $schoolId,
        string $schoolYear,
        int $semester,
        ?int $academicYear,
    ): array {
        $resolvedSchoolId = $schoolId ?? $this->resolveSiteSchoolId($student);
        $runtime = Feature::active(\App\Features\DynamicEnrollmentPolicies::class)
            ? StudentEnrollment::WorkflowRuntimePolicyV1
            : StudentEnrollment::WorkflowRuntimeLegacy;

        $policyBillingConfig = [];
        if ($runtime === StudentEnrollment::WorkflowRuntimePolicyV1) {
            $studentType = $student->student_type instanceof BackedEnum
                ? (string) $student->student_type->value
                : (is_string($student->student_type) ? $student->student_type : null);

            $context = new EnrollmentContext(
                schoolId: $resolvedSchoolId,
                studentType: $studentType,
                courseId: $student->course_id !== null ? (int) $student->course_id : null,
                schoolYear: $schoolYear,
                semester: $semester,
                yearLevel: $academicYear,
                channel: 'continuing',
                student: $student,
            );
            $rawBilling = data_get(
                app(EnrollmentPolicyResolver::class)->resolve($context)->configuration,
                'billing.configuration',
                [],
            );
            $policyBillingConfig = is_array($rawBilling)
                ? array_filter($rawBilling, static fn (mixed $value): bool => $value !== null)
                : [];
        }

        $configuration = [
            ...EnrollmentFeeCalculator::Defaults,
            'course_lecture_rate_per_unit' => (float) ($student->Course?->lec_per_unit ?? 0),
            'course_laboratory_rate_per_unit' => (float) ($student->Course?->lab_per_unit ?? 0),
            ...$policyBillingConfig,
        ];

        $miscellaneousFee = EnrollmentFeeCalculator::resolveMiscellaneousFee(
            $configuration,
            $student->Course?->getMiscellaneousFee(),
        );

        return [
            'runtime' => $runtime,
            'configuration' => $configuration,
            'miscellaneous_fee' => $miscellaneousFee,
            'miscellaneous_fee_configured' => $miscellaneousFee !== null,
        ];
    }

    /**
     * Find active student records in the same school that match the submitted
     * non-empty email OR (first_name, last_name, birth_date) tuple.
     *
     * @return Collection<int, Student>
     */
    private function findDuplicateApplicants(
        ?int $schoolId,
        ?string $normalizedEmail,
        string $normalizedFirst,
        string $normalizedLast,
        Carbon $birthDate,
        bool $lockForUpdate = false,
    ): Collection {
        $query = Student::withoutSchoolScope()
            ->when(
                $schoolId !== null,
                static fn ($q) => $q->where('school_id', $schoolId),
                static fn ($q) => $q->whereNull('school_id'),
            )
            ->where(static function ($query) use ($normalizedEmail, $normalizedFirst, $normalizedLast, $birthDate): void {
                if ($normalizedEmail !== null && $normalizedEmail !== '') {
                    $query->orWhereRaw('LOWER(TRIM(email)) = ?', [$normalizedEmail]);
                }
                $query->orWhere(static function ($q) use ($normalizedFirst, $normalizedLast, $birthDate): void {
                    $q->whereRaw('LOWER(TRIM(first_name)) = ?', [$normalizedFirst])
                        ->whereRaw('LOWER(TRIM(last_name)) = ?', [$normalizedLast])
                        ->whereDate('birth_date', $birthDate->toDateString());
                });
            })
            ->orderBy('id')
            ->limit(self::DUPLICATE_MATCH_LIMIT);

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->get();
    }

    /**
     * Execute a public registration transaction with bounded retries on transient
     * database lock / deadlock / serialization conflicts.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    private function runRegistrationTransaction(Closure $callback, int $maxAttempts = 8): mixed
    {
        if (DB::transactionLevel() > 0) {
            return DB::transaction($callback);
        }

        $attempt = 0;

        while (true) {
            $attempt++;

            try {
                return DB::transaction($callback);
            } catch (QueryException $exception) {
                $message = mb_strtolower($exception->getMessage());
                $isTransientLock = str_contains($message, 'database is locked')
                    || str_contains($message, 'database table is locked')
                    || str_contains($message, 'deadlock')
                    || str_contains($message, 'could not serialize access')
                    || str_contains($message, 'lock wait timeout');

                if (! $isTransientLock || $attempt >= $maxAttempts) {
                    throw $exception;
                }

                usleep(random_int(10_000, 40_000) * $attempt);
            }
        }
    }

    /**
     * Send rate-limited recovery instructions strictly to each matched student's
     * stored email address on file (never to the email supplied in the public form).
     *
     * @param  Collection<int, Student>  $duplicates
     */
    private function dispatchDuplicateRecoveryNotifications(Collection $duplicates): void
    {
        $duplicates->loadMissing(['Course' => static fn ($query) => $query->withoutSchoolScope()]);

        $studentConfig = app(StudentConfigurationService::class);
        $cooldownUntil = now()->addMinutes(self::DUPLICATE_RECOVERY_COOLDOWN_MINUTES);
        $notifiedEmails = [];

        foreach ($duplicates as $duplicate) {
            $storedEmail = Str::lower(mb_trim((string) $duplicate->email));
            if ($storedEmail === '' || filter_var($storedEmail, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }

            if (isset($notifiedEmails[$storedEmail])) {
                continue;
            }
            $notifiedEmails[$storedEmail] = true;

            $schoolKey = $duplicate->school_id !== null ? (string) $duplicate->school_id : 'global';
            $studentCooldownKey = "enrollment:duplicate-recovery:student:{$schoolKey}:{$duplicate->id}";
            $emailCooldownKey = "enrollment:duplicate-recovery:email:{$schoolKey}:".hash('sha256', $storedEmail);

            if (! Cache::add($studentCooldownKey, true, $cooldownUntil)) {
                continue;
            }

            if (! Cache::add($emailCooldownKey, true, $cooldownUntil)) {
                continue;
            }

            $hasPortalAccount = $duplicate->user_id !== null
                || User::query()->whereRaw('LOWER(TRIM(email)) = ?', [$storedEmail])->exists();

            $studentStatus = $duplicate->status instanceof StudentStatus
                ? $duplicate->status
                : StudentStatus::tryFrom((string) $duplicate->status);

            $allowIdentifierRecovery = (bool) ($studentConfig->get($duplicate->school_id)['signup']['allow_identifier_recovery'] ?? true);

            $mode = match (true) {
                $hasPortalAccount => DuplicateApplicationRecoveryNotification::MODE_PORTAL_ACCOUNT,
                $studentStatus === StudentStatus::Applicant => DuplicateApplicationRecoveryNotification::MODE_APPLICANT_STATUS,
                $studentStatus?->isRegisterable() === true => DuplicateApplicationRecoveryNotification::MODE_PORTAL_ACTIVATION,
                default => DuplicateApplicationRecoveryNotification::MODE_CONTACT_REGISTRAR,
            };

            $includeIdentifier = ! $hasPortalAccount
                && $allowIdentifierRecovery
                && in_array($mode, [
                    DuplicateApplicationRecoveryNotification::MODE_APPLICANT_STATUS,
                    DuplicateApplicationRecoveryNotification::MODE_PORTAL_ACTIVATION,
                ], true)
                && filled($duplicate->student_id);

            try {
                Notification::route('mail', $storedEmail)->notify(new DuplicateApplicationRecoveryNotification(
                    recipientEmail: $storedEmail,
                    recipientName: mb_trim(sprintf('%s %s', (string) $duplicate->first_name, (string) $duplicate->last_name)),
                    mode: $mode,
                    referenceId: $includeIdentifier ? (string) $duplicate->student_id : null,
                    programName: $includeIdentifier ? ($duplicate->Course?->title ?: $duplicate->Course?->code) : null,
                ));
            } catch (Throwable $exception) {
                Log::warning('Failed to dispatch duplicate application recovery notification.', [
                    'student_record_id' => $duplicate->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeMatchedStudent(Student $student): array
    {
        $studentTypeValue = $student->student_type instanceof StudentType
            ? $student->student_type->value
            : (string) $student->student_type;

        $statusValue = $student->status instanceof StudentStatus
            ? $student->status->value
            : (string) $student->status;

        $yearLevels = $this->resolveConfiguredYearLevels(
            $student,
            $studentTypeValue,
            app(StudentConfigurationService::class),
        );

        return [
            'id' => $student->id,
            'student_id' => (string) $student->student_id,
            'first_name' => $student->first_name,
            'middle_name' => $student->middle_name,
            'last_name' => $student->last_name,
            'full_name' => mb_trim(sprintf('%s %s', (string) $student->first_name, (string) $student->last_name)),
            'email' => $student->email,
            'student_type' => $studentTypeValue,
            'status' => $statusValue,
            'academic_year' => $student->academic_year,
            'year_levels' => $yearLevels,
            'course' => $student->Course ? [
                'id' => $student->Course->id,
                'code' => $student->Course->code,
                'title' => $student->Course->title,
                'department' => $student->Course->department?->code,
            ] : null,
        ];
    }

    private function rejectContinuingIdentity(
        Request $request,
        int $status,
        string $message,
        bool $verificationRequired = false,
    ): RedirectResponse|JsonResponse {
        if ($request->header('X-Inertia')) {
            return back()->withErrors([
                'identity_proof' => $message,
            ])->with('flash', [
                'error' => $message,
            ]);
        }

        $payload = ['message' => $message];
        if ($verificationRequired) {
            $payload['verification_required'] = true;
        }

        return response()->json($payload, $status);
    }

    private function sessionId(Request $request): ?string
    {
        if (! $request->hasSession()) {
            return null;
        }

        $id = $request->session()->getId();

        return $id !== '' ? $id : null;
    }

    /**
     * Resolve the tenant (school) id that new public enrollment records should
     * belong to. On public routes there is no authenticated user and no session
     * school, so the BelongsToSchool global `creating` hook cannot auto-assign
     * one — which causes rows to save with `school_id = NULL` and then get
     * filtered out of admin views by `SchoolScope`.
     *
     * Order of resolution:
     *   1. The student's own `school_id` (only known for returning students).
     *   2. The single active `School` in the install.
     *   3. null (fail-open so inserts don't blow up; caller may decide).
     */
    private function resolveSiteSchoolId(?Student $student = null): ?int
    {
        if ($student instanceof Student && $student->school_id) {
            return (int) $student->school_id;
        }

        $activeSchoolId = app(\App\Services\TenantContext::class)->getCurrentSchoolId();
        if ($activeSchoolId !== null) {
            return $activeSchoolId;
        }

        $activeSchoolId = School::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->value('id');

        if ($activeSchoolId) {
            return (int) $activeSchoolId;
        }

        return School::query()
            ->orderBy('id')
            ->value('id');
    }

    private function shouldAutoCreateStudentEnrollment(): bool
    {
        $automation = app(EnrollmentPipelineService::class)->getConfiguration()['automation'] ?? [];

        return (bool) ($automation['auto_create_student_enrollment'] ?? false);
    }

    private function shouldAutoAssignSubjects(): bool
    {
        $automation = app(EnrollmentPipelineService::class)->getConfiguration()['automation'] ?? [];

        return (bool) ($automation['auto_assign_subjects'] ?? false);
    }

    private function shouldDefaultApplicantToFirstYear(): bool
    {
        $automation = app(EnrollmentPipelineService::class)->getConfiguration()['automation'] ?? [];

        return (bool) ($automation['default_new_applicant_to_first_year'] ?? true);
    }

    /**
     * Resolve the target school's enrollment period without leaking TenantContext state.
     *
     * @return array<string, mixed>
     */
    private function resolvePublicEnrollmentPeriod(?int $schoolId, string $schoolYear, int $semester): array
    {
        $tenantContext = app(\App\Services\TenantContext::class);
        $previousSchool = $tenantContext->getCurrentSchool();
        $hadSchool = $previousSchool !== null;
        $switched = false;

        if ($schoolId !== null && $tenantContext->getCurrentSchoolId() !== $schoolId) {
            $school = School::query()->find($schoolId);
            if ($school instanceof School) {
                $tenantContext->setApiSchool($school);
                $switched = true;
            }
        }

        try {
            return app(\App\Services\EnrollmentPeriodService::class)->describe($schoolYear, $semester);
        } finally {
            if ($switched) {
                if ($hadSchool) {
                    $tenantContext->setApiSchool($previousSchool);
                } else {
                    $tenantContext->reset();
                }
            }
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $uploadedDocuments
     * @param  array<int, array<string, mixed>>  $additionalFees
     */
    private function createApplicantEnrollmentRecords(
        Student $student,
        ?int $academicYear,
        GeneralSettingsService $settings,
        bool $preferFirstYearSubjects,
        bool $shouldAutoAssignSubjects,
        EnrollmentWorkflowCoordinator $workflowCoordinator,
        array $uploadedDocuments = [],
        array $additionalFees = [],
    ): void {
        $course = Course::withoutSchoolScope()
            ->with(['department' => static fn ($query) => $query->withoutSchoolScope()])
            ->find($student->course_id);
        $contextResolver = app(PublicApplicantContextResolver::class);
        $publicContext = $course instanceof Course
            ? $contextResolver->resolve(
                course: $course,
                studentType: $student->student_type instanceof BackedEnum ? (string) $student->student_type->value : (string) $student->student_type,
                submittedAcademicYear: $academicYear,
                preferFirstYear: $preferFirstYearSubjects,
            )
            : null;
        $schoolYear = $publicContext?->schoolYear ?? $settings->getSystemDefaultSchoolYearString();
        $semester = $publicContext?->semester ?? $settings->getSystemDefaultSemester();
        $schoolId = $publicContext?->schoolId ?? $this->resolveSiteSchoolId($student);
        $targetAcademicYear = $publicContext?->yearLevel ?? $contextResolver->resolveYearLevel($academicYear, $preferFirstYearSubjects);

        $enrollment = StudentEnrollment::withoutSchoolScope()->where([
            'student_id' => $student->id,
            'course_id' => $student->course_id,
            'school_year' => $schoolYear,
            'semester' => $semester,
        ])->first();
        if ($enrollment || ! $student->course_id) {
            return;
        }

        $courseId = (int) $student->course_id;
        $subjects = ! Feature::active(\App\Features\DynamicEnrollmentPolicies::class) && $shouldAutoAssignSubjects
            ? Subject::withoutSchoolScope()
                ->where('course_id', $courseId)
                ->where('academic_year', $targetAcademicYear)
                ->where('semester', $semester)
                ->orderBy('code')
                ->get()
            : collect();

        $course = Course::withoutSchoolScope()->find($courseId);
        $feeCalculator = app(EnrollmentFeeCalculator::class);
        $feePolicy = app(EnrollmentFeePolicy::class);

        $subjectPayloads = [];
        $candidateClassIdsBySubject = [];
        foreach ($subjects as $subject) {
            $subjectPayloads[] = [
                'subject_id' => $subject->id,
                'is_modular' => false,
                'enrolled_lecture_units' => (int) $subject->lecture,
                'enrolled_laboratory_units' => (int) $subject->laboratory,
            ];
            $candidateClassIdsBySubject[(int) $subject->id] = $this->candidateClassIdsForSubject(
                subject: $subject,
                schoolYear: $schoolYear,
                semester: $semester,
                courseId: $courseId,
                schoolId: $schoolId,
            );
        }

        $requirementEvidence = collect($uploadedDocuments)
            ->filter(fn (mixed $document): bool => is_array($document) && is_string($document['type'] ?? null))
            ->mapWithKeys(fn (array $document): array => [
                $document['type'] => ['path' => $document['path'] ?? null, 'uploaded_at' => $document['uploaded_at'] ?? null],
            ])
            ->all();
        $submission = new EnrollmentSubmissionData(
            enrollmentAttributes: [
                'student_id' => $student->id,
                'course_id' => $courseId,
                'school_year' => $schoolYear,
                'semester' => $semester,
                'school_id' => $schoolId,
                'academic_year' => $targetAcademicYear,
            ],
            subjects: $subjectPayloads,
            classAssignments: [],
            additionalFees: $additionalFees,
            billingOverrides: ['discount_percentage' => 0, 'downpayment' => 0],
            channel: 'public',
            idempotencyKey: 'public-applicant-'.$student->id.'-'.$schoolYear.'-'.$semester,
            requirementEvidence: $requirementEvidence,
        );

        $classEnrollmentService = app(ClassEnrollmentService::class);

        $workflowCoordinator->submit($submission, function (StudentEnrollment $legacyEnrollment) use (
            $subjects,
            $course,
            $courseId,
            $feeCalculator,
            $feePolicy,
            $subjectPayloads,
            $candidateClassIdsBySubject,
            $schoolId,
            $student,
            $targetAcademicYear,
            $schoolYear,
            $semester,
            $classEnrollmentService,
            $additionalFees,
        ): void {
            foreach ($additionalFees as $fee) {
                $legacyEnrollment->additionalFees()->create([
                    'fee_name' => (string) $fee['fee_name'],
                    'amount' => round((float) $fee['amount'], 2),
                ]);
            }
            if ($subjectPayloads === []) {
                return;
            }

            if ($course instanceof Course && ! $legacyEnrollment->relationLoaded('course')) {
                $legacyEnrollment->setRelation('course', $course);
            }

            $feeConfiguration = $feePolicy->forEnrollment($legacyEnrollment);
            $subjectsById = $subjects->keyBy('id');

            // Pre-lock all candidate classes across every subject in globally ascending ID order
            // before reserving seats so concurrent public registrations and staff writers cannot deadlock.
            $allCandidateClassIds = [];
            foreach ($candidateClassIdsBySubject as $candidateIds) {
                array_push($allCandidateClassIds, ...$candidateIds);
            }
            if ($allCandidateClassIds !== []) {
                $classEnrollmentService->lockClassesInOrder($allCandidateClassIds);
            }

            foreach ($subjectPayloads as $subjectPayload) {
                $subjectModel = $subjectsById->get($subjectPayload['subject_id']);
                $computedFees = $subjectModel instanceof Subject
                    ? $feeCalculator->subject($subjectModel->toArray(), $feeConfiguration, (bool) ($subjectPayload['is_modular'] ?? false))
                    : ['lecture_fee' => 0.0, 'laboratory_fee' => 0.0];
                $candidateIds = $candidateClassIdsBySubject[(int) $subjectPayload['subject_id']] ?? [];
                $reserved = $candidateIds !== []
                    ? $classEnrollmentService->reserveFirstAvailableSeat(
                        studentId: (int) $student->id,
                        candidateClassIds: $candidateIds,
                        attributes: ['school_id' => $schoolId],
                        forceOverload: false,
                        actor: null,
                        candidateFilter: $subjectModel instanceof Subject
                            ? static fn (Classes $lockedClass): bool => ($schoolId === null || (int) $lockedClass->school_id === $schoolId)
                                && (int) $lockedClass->semester === $semester
                                && $lockedClass->matchesCourse($courseId)
                                && $lockedClass->matchesSubject($subjectModel)
                            : null,
                    )
                    : null;

                if ($reserved === null) {
                    Log::info('Legacy applicant subject left unassigned because no eligible open class was found.', [
                        'student_id' => $student->id,
                        'school_id' => $schoolId,
                        'course_id' => $courseId,
                        'subject_id' => $subjectPayload['subject_id'],
                        'subject_code' => $subjectModel instanceof Subject ? $subjectModel->code : null,
                        'school_year' => $schoolYear,
                        'semester' => $semester,
                    ]);
                }

                $legacyEnrollment->subjectsEnrolled()->create([
                    ...$subjectPayload,
                    'lecture_fee' => $computedFees['lecture_fee'],
                    'laboratory_fee' => $computedFees['laboratory_fee'],
                    'class_id' => $reserved['class']->id ?? null,
                    'section' => $reserved['class']->section ?? null,
                    'student_id' => $student->id,
                    'school_id' => $schoolId,
                    'academic_year' => $targetAcademicYear,
                    'school_year' => $schoolYear,
                    'semester' => $semester,
                ]);
            }
            $tuition = app(EnrollmentService::class)->createStudentTuition($legacyEnrollment, [
                'subjectsEnrolled' => $subjectPayloads,
                'discount' => 0,
                'downpayment' => 0,
                'additionalFees' => $additionalFees,
            ]);
            if (! $tuition instanceof StudentTuition) {
                throw new LegacyTuitionCreationException('Failed to create the tuition assessment for applicant enrollment.');
            }
        });
    }

    /**
     * Return eligible class IDs (in ascending ID order) strictly matching the applicant's
     * school, academic period, program/course, and subject. Capacity is verified atomically
     * under lock by ClassEnrollmentService::reserveFirstAvailableSeat().
     *
     * @return list<int>
     */
    private function candidateClassIdsForSubject(
        Subject $subject,
        string $schoolYear,
        int $semester,
        int $courseId,
        ?int $schoolId = null,
    ): array {
        if ($courseId <= 0) {
            return [];
        }

        $normalizedSchoolYear = GeneralSettingsService::normalizeSchoolYear($schoolYear);
        $subjectCode = mb_strtolower(mb_trim((string) ($subject->code ?? '')));

        $classes = Classes::withoutSchoolScope()
            ->forAcademicPeriod($normalizedSchoolYear, $semester)
            ->when($schoolId !== null, fn (Builder $query): Builder => $query->where('classes.school_id', $schoolId))
            ->where(function (Builder $query) use ($courseId): void {
                $query->whereJsonContains('course_codes', $courseId)
                    ->orWhereJsonContains('course_codes', (string) $courseId);
            })
            ->where(function (Builder $query) use ($subject, $subjectCode): void {
                $query->where('subject_id', (int) $subject->id)
                    ->orWhereJsonContains('subject_ids', (int) $subject->id)
                    ->orWhereJsonContains('subject_ids', (string) $subject->id);

                if ($subjectCode !== '') {
                    $query->orWhereRaw('LOWER(TRIM(subject_code)) = ?', [$subjectCode])
                        ->orWhereRaw('LOWER(subject_code) LIKE ?', ['%'.$subjectCode.'%']);
                }
            })
            ->orderBy('classes.id')
            ->get();

        $candidateIds = [];
        foreach ($classes as $class) {
            if (! $class->matchesCourse($courseId) || ! $class->matchesSubject($subject)) {
                continue;
            }

            $candidateIds[] = (int) $class->id;
        }

        return $candidateIds;
    }

    /**
     * Sync uploaded applicant documents into the student's DocumentLocation record
     * so converted students immediately reflect uploaded registrar files.
     *
     * @param  array<int, array<string, mixed>>  $uploadedDocuments
     */
    private function syncApplicantDocumentsToLocation(Student $student, array $uploadedDocuments): void
    {
        if ($uploadedDocuments === []) {
            return;
        }

        $typeMap = [
            'birth_certificate' => 'birth_certificate',
            'psa_birth_certificate' => 'birth_certificate',
            'nso_birth_certificate' => 'birth_certificate',
            'form_138' => 'form_138',
            'report_card' => 'form_138',
            'high_school_report_card' => 'form_138',
            'form_137' => 'form_137',
            'high_school_diploma' => 'form_137',
            'good_moral' => 'good_moral_cert',
            'good_moral_cert' => 'good_moral_cert',
            'good_moral_certificate' => 'good_moral_cert',
            'certificate_of_good_moral' => 'good_moral_cert',
            'transfer_credentials' => 'transfer_credentials',
            'honorable_dismissal' => 'transfer_credentials',
            'transcript_records' => 'transcript_records',
            'transcript_of_records' => 'transcript_records',
            'photo' => 'picture_1x1',
            'profile_photo' => 'picture_1x1',
            'picture_1x1' => 'picture_1x1',
            '1x1_photo' => 'picture_1x1',
            '2x2_photo' => 'picture_1x1',
            'id_photo' => 'picture_1x1',
        ];

        $mappedAttributes = [];
        foreach ($uploadedDocuments as $document) {
            if (! is_array($document)) {
                continue;
            }

            $rawType = mb_strtolower(mb_trim((string) ($document['type'] ?? '')));
            $path = $document['path'] ?? null;

            if ($rawType === '' || ! is_string($path) || mb_trim($path) === '') {
                continue;
            }

            $column = $typeMap[$rawType] ?? null;
            if ($column !== null && ! isset($mappedAttributes[$column])) {
                $mappedAttributes[$column] = $path;
            }
        }

        if ($mappedAttributes === []) {
            return;
        }

        DB::transaction(function () use ($student, $mappedAttributes): void {
            Student::withoutSchoolScope()->withTrashed()->whereKey($student->id)->lockForUpdate()->first();
            $student->refresh()->load('DocumentLocation');

            if (! $student->DocumentLocation) {
                $docLocation = DocumentLocation::create($mappedAttributes);
                $student->forceFill(['document_location_id' => $docLocation->id])->save();
                $student->setRelation('DocumentLocation', $docLocation);

                return;
            }

            $updates = [];
            foreach ($mappedAttributes as $column => $path) {
                $existing = $student->DocumentLocation->getAttribute($column);
                if (! is_string($existing) || mb_trim($existing) === '') {
                    $updates[$column] = $path;
                }
            }

            if ($updates !== []) {
                $student->DocumentLocation->update($updates);
            }
        });
    }

    /**
     * Process and store uploaded documents.
     *
     * @return array<int, array{type: string, path: string, original_name: string, size: int, mime_type: string, uploaded_at: string}>
     */
    private function processDocumentUploads(StoreEnrollmentRegistrationRequest $request, string $studentId): array
    {
        $uploadedDocuments = [];

        $documents = $request->file('documents');

        if (! is_array($documents) || $documents === []) {
            return $uploadedDocuments;
        }

        $disk = Storage::disk('private');
        $basePath = sprintf('enrollment-documents/%s', $studentId);

        try {
            foreach ($documents as $index => $documentData) {
                if (! is_array($documentData) || ! isset($documentData['file'])) {
                    continue;
                }
                /** @var UploadedFile|null $file */
                $file = $documentData['file'];
                if (! $file instanceof UploadedFile) {
                    continue;
                }
                if (! $file->isValid()) {
                    throw ValidationException::withMessages([
                        "documents.{$index}.file" => 'One of the uploaded documents could not be processed. Please re-attach the file and try again.',
                    ]);
                }

                $rawType = $request->input("documents.{$index}.type") ?? ($documentData['type'] ?? null);
                $type = is_string($rawType) && mb_trim($rawType) !== '' ? mb_trim($rawType) : 'unknown';
                $originalName = $file->getClientOriginalName();
                $extension = $file->getClientOriginalExtension();

                // Generate a unique filename: type_timestamp_hash.ext
                $filename = sprintf(
                    '%s_%s_%s.%s',
                    preg_replace('/[^a-zA-Z0-9-]/', '_', mb_strtolower($type)),
                    now()->format('Ymd_His'),
                    mb_substr(md5($index.$originalName), 0, 8),
                    $extension
                );

                $path = $disk->putFileAs($basePath, $file, $filename);

                if ($path === false) {
                    throw ValidationException::withMessages([
                        "documents.{$index}.file" => 'Failed to store the uploaded document. Please try submitting again.',
                    ]);
                }

                $uploadedDocuments[] = [
                    'type' => $type,
                    'path' => $path,
                    'original_name' => $originalName,
                    'size' => $file->getSize() ?: 0,
                    'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                    'uploaded_at' => format_timestamp_now(),
                ];
            }
        } catch (Throwable $exception) {
            $this->cleanupUploadedDocuments($uploadedDocuments);

            throw $exception;
        }

        return $uploadedDocuments;
    }

    /**
     * Best-effort cleanup of newly stored private applicant documents.
     *
     * @param  array<int, array{path?: string}>  $uploadedDocuments
     */
    private function cleanupUploadedDocuments(array $uploadedDocuments): void
    {
        if ($uploadedDocuments === []) {
            return;
        }

        $disk = Storage::disk('private');

        foreach ($uploadedDocuments as $stored) {
            $path = $stored['path'] ?? null;
            if (! is_string($path) || $path === '') {
                continue;
            }

            try {
                $disk->delete($path);
            } catch (Throwable) {
                // Best-effort cleanup of newly written files on failure/rollback.
            }
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function onlyExistingColumns(string $table, array $attributes): array
    {
        $filtered = [];

        foreach ($attributes as $key => $value) {
            if ($value === null) {
                continue;
            }
            if ($value === '') {
                continue;
            }
            if (! Schema::hasColumn($table, (string) $key)) {
                continue;
            }

            $filtered[(string) $key] = $value;
        }

        return $filtered;
    }

    /**
     * Resolve institution- and student-type-configured year levels.
     *
     * @return list<array{value: int, label: string}>
     */
    private function resolveConfiguredYearLevels(Student $student, string $studentTypeValue, StudentConfigurationService $configService): array
    {
        $typeKey = mb_strtolower(mb_trim($studentTypeValue));
        if ($typeKey === '') {
            $typeKey = 'college';
        }

        $config = $configService->get($student->school_id);
        $rawLevels = $config['year_levels'][$typeKey] ?? null;

        if (! is_array($rawLevels) || $rawLevels === []) {
            $rawLevels = $config['year_levels']['college'] ?? [];
        }

        $levels = [];
        foreach ($rawLevels as $item) {
            if (! is_array($item) || ! isset($item['value']) || ! is_numeric($item['value'])) {
                continue;
            }
            $value = (int) $item['value'];
            if ($value <= 0) {
                continue;
            }
            $label = is_string($item['label'] ?? null) && mb_trim($item['label']) !== ''
                ? mb_trim($item['label'])
                : "Level {$value}";
            $levels[] = ['value' => $value, 'label' => $label];
        }

        return $levels;
    }
}
