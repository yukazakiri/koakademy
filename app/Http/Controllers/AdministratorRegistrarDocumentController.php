<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\Documents\DocumentTemplateRegistry;
use App\Services\EnrollmentPipelineService;
use App\Services\GeneralSettingsService;
use App\Services\GradingSystemService;
use App\Services\PdfGenerationService;
use App\Services\RegistrarDocumentIssuanceService;
use App\Services\SchoolBrandingService;
use App\Settings\SiteSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class AdministratorRegistrarDocumentController extends Controller
{
    /**
     * Return the selected registrar document data for the interactive preview.
     */
    public function preview(
        Request $request,
        GeneralSettingsService $settingsService,
        EnrollmentPipelineService $enrollmentPipelineService,
    ): JsonResponse {
        $validated = $this->validateRequest($request);
        $payload = $this->buildDocumentPayload($validated, $settingsService, $enrollmentPipelineService);

        return response()->json($payload);
    }

    /**
     * Generate a directly downloadable PDF for a student-facing registrar document.
     */
    public function pdf(
        Request $request,
        GeneralSettingsService $settingsService,
        EnrollmentPipelineService $enrollmentPipelineService,
        PdfGenerationService $pdfGenerationService,
        RegistrarDocumentIssuanceService $issuanceService,
    ): BinaryFileResponse {
        $validated = $this->validateRequest($request);
        $payload = $this->buildDocumentPayload($validated, $settingsService, $enrollmentPipelineService);
        $student = Student::query()->findOrFail($validated['student_id']);
        $enrollmentId = data_get($payload, 'enrollment.id');
        $enrollment = is_numeric($enrollmentId) ? StudentEnrollment::query()->withTrashed()->find((int) $enrollmentId) : null;
        $resolvedTemplate = app(DocumentTemplateRegistry::class)->resolve((string) $payload['template']);
        $payload['template_config'] = $resolvedTemplate;

        $verification = $issuanceService->issue(
            student: $student,
            enrollment: $enrollment,
            actor: Auth::user() instanceof User ? Auth::user() : null,
            template: (string) $payload['template'],
            variant: (string) $payload['variant'],
            payload: $payload,
            purpose: $validated['purpose'] ?? null,
        );
        $payload['verification'] = [
            'document_number' => $verification['document_number'],
            'verification_code' => $verification['verification_code'],
            'verification_url' => $verification['verification_url'],
            'qr_code' => $verification['qr_code'],
        ];
        $template = (string) $payload['template'];
        $variant = (string) $payload['variant'];
        $studentNumber = Str::slug((string) data_get($payload, 'student.student_number', 'student'));
        $filename = sprintf('registrar-%s-%s-%s-%s.pdf', $template, $variant, $studentNumber, now()->format('YmdHis'));
        $temporaryPath = tempnam(sys_get_temp_dir(), 'registrar_document_');
        if ($temporaryPath === false) {
            throw new RuntimeException('Unable to create a temporary registrar document file.');
        }

        $pdfGenerationService->generatePdfFromView(
            $resolvedTemplate['view'],
            ['data' => $payload],
            $temporaryPath,
            $resolvedTemplate['pdf_options'],
        );

        return response()->download($temporaryPath, $filename, [
            'X-Document-Number' => $verification['document_number'],
            'X-Document-Template' => $resolvedTemplate['header_value'],
        ])->deleteFileAfterSend(true);
    }

    /**
     * @param  array{template: string, variant: string, student_id: int, enrollment_id?: int|null, purpose: string|null}  $validated
     * @return array<string, mixed>
     */
    public function buildDocumentPayload(
        array $validated,
        GeneralSettingsService $settingsService,
        EnrollmentPipelineService $enrollmentPipelineService,
        ?User $actor = null,
    ): array {
        $student = Student::query()
            ->with('Course.department')
            ->findOrFail($validated['student_id']);
        $schoolYear = $settingsService->getCurrentSchoolYearString();
        $semester = $settingsService->getCurrentSemester();
        $semesterLabel = $settingsService->getAvailableSemesters()[$semester] ?? "Semester {$semester}";
        $enrollmentId = isset($validated['enrollment_id']) ? (int) $validated['enrollment_id'] : null;

        if ($enrollmentId !== null) {
            $enrollment = StudentEnrollment::query()
                ->withTrashed()
                ->whereKey($enrollmentId)
                ->where('student_id', $student->id)
                ->with([
                    'course.department',
                    'subjectsEnrolled.subject',
                    'subjectsEnrolled.class.schedules.room',
                ])
                ->first();

            if ($enrollment instanceof StudentEnrollment) {
                $schoolYear = (string) ($enrollment->school_year ?: $schoolYear);
                $semester = (int) ($enrollment->semester ?: $semester);
                $semesterLabel = $settingsService->getAvailableSemesters()[$semester] ?? "Semester {$semester}";
            }

            if ($validated['template'] === 'certificate_of_enrollment' && $enrollment !== null) {
                $completionStep = $enrollmentPipelineService->getCompletionStep();
                $normalizedStatus = mb_strtolower(mb_trim((string) $enrollment->status));
                $completionMatches = array_filter([
                    mb_strtolower(mb_trim((string) ($completionStep['status'] ?? ''))),
                    mb_strtolower(mb_trim((string) ($completionStep['label'] ?? ''))),
                    'enrolled',
                    'completed',
                    'officially enrolled',
                ]);
                $isCompleted = $enrollment->terminal_outcome === 'completed'
                    || in_array($normalizedStatus, $completionMatches, true);
                if (! $isCompleted || $enrollment->terminal_outcome === 'cancelled') {
                    $enrollment = null;
                }
            }
        } else {
            $enrollmentQuery = StudentEnrollment::query()
                ->withTrashed()
                ->where('student_id', $student->id)
                ->whereIn('school_year', $settingsService->getCurrentSchoolYearVariants())
                ->where('semester', $semester);

            if ($validated['template'] === 'certificate_of_enrollment') {
                $enrollmentQuery->where('status', data_get($enrollmentPipelineService->getCompletionStep(), 'status'));
            }

            $enrollment = $enrollmentQuery
                ->with([
                    'course.department',
                    'subjectsEnrolled.subject',
                    'subjectsEnrolled.class.schedules.room',
                ])
                ->latest('id')
                ->first();
        }

        if ($validated['template'] === 'certificate_of_enrollment' && $enrollment === null) {
            throw ValidationException::withMessages([
                'student_id' => 'A certificate of enrollment can only be generated for a student with a completed current enrollment.',
            ]);
        }

        $classEnrollments = $student->classEnrollments()
            ->with(['class.subject', 'class.schedules.room'])
            ->where('status', true)
            ->whereHas('class', function ($query) use ($settingsService, $semester): void {
                $query->whereIn('school_year', $settingsService->getCurrentSchoolYearVariants())
                    ->where('semester', $semester);
            })
            ->get();

        $school = $this->schoolPayload($settingsService);
        $subjects = $this->subjectRows($enrollment);
        $grades = $this->gradeRows($classEnrollments, $subjects);
        $template = $validated['template'];
        $titles = [
            'certificate_of_enrollment' => ['Certificate of Enrollment', 'Official confirmation of current enrollment'],
            'registration_form' => ['Registration / Enrollment Form', 'Academic registration record for the selected period'],
            'grade_report' => ['Grade Report', 'Academic performance record for the selected period'],
        ];

        return [
            'template' => $template,
            'variant' => $validated['variant'],
            'title' => $titles[$template][0],
            'subtitle' => $titles[$template][1],
            'school' => $school,
            'student' => [
                'id' => $student->id,
                'student_number' => $student->student_id,
                'full_name' => $student->full_name,
                'email' => $student->email,
                'course_code' => $student->Course?->code,
                'course_title' => $student->Course?->title,
                'department' => $student->Course?->department?->code,
                'year_level' => $student->academic_year,
            ],
            'enrollment' => [
                'id' => $enrollment?->id,
                'school_year' => $enrollment?->school_year ?? $schoolYear,
                'semester' => $enrollment?->semester ?? $semester,
                'semester_label' => $semesterLabel,
                'status' => $enrollment?->status ?? 'Not enrolled',
                'subjects' => $subjects,
                'total_units' => collect($subjects)->sum('units'),
            ],
            'grades' => [
                'subjects' => $grades,
                'term_average' => $this->weightedAverage($grades, $student),
            ],
            'purpose' => $validated['purpose'] ?? null,
            'generated_at' => now()->format('F d, Y'),
            'generated_by' => $actor instanceof User ? $actor->name : (Auth::user() instanceof User ? Auth::user()->name : 'System'),
        ];
    }

    /**
     * @return array{template: string, variant: string, student_id: int, enrollment_id?: int|null, purpose: string|null}
     */
    private function validateRequest(Request $request): array
    {
        Gate::authorize('viewAny', StudentEnrollment::class);
        Gate::authorize('exportDetailed', StudentEnrollment::class);

        /** @var array{template: string, variant?: string, student_id: int, enrollment_id?: int|null, purpose: string|null} $validated */
        $validated = $request->validate([
            'template' => ['required', 'string', 'in:certificate_of_enrollment,registration_form,grade_report'],
            'variant' => ['nullable', 'string', 'max:64'],
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'enrollment_id' => ['nullable', 'integer', 'exists:student_enrollment,id'],
            'purpose' => ['nullable', 'string', 'max:160'],
        ]);

        $variant = (string) ($validated['variant'] ?? $this->defaultVariant($validated['template']));
        if (! in_array($variant, $this->variantKeys($validated['template']), true)) {
            throw ValidationException::withMessages(['variant' => 'The selected document format is not available.']);
        }

        $validated['variant'] = $variant;

        return $validated;
    }

    /**
     * @return list<string>
     */
    private function variantKeys(string $template): array
    {
        return match ($template) {
            'certificate_of_enrollment' => ['full_certificate', 'verification_letter', 'units_certificate'],
            'registration_form' => ['student_copy', 'adviser_copy', 'receipt_copy'],
            'grade_report' => ['official_record', 'transcript_style', 'grade_slip'],
            default => [],
        };
    }

    private function defaultVariant(string $template): string
    {
        return match ($template) {
            'certificate_of_enrollment' => 'full_certificate',
            'registration_form' => 'student_copy',
            'grade_report' => 'official_record',
            default => '',
        };
    }

    /**
     * @return array{name: string, logo: string, contact: string, email: string, address: string}
     */
    private function schoolPayload(GeneralSettingsService $settingsService): array
    {
        $settings = $settingsService->getGlobalSettingsModel();
        $siteSettings = app(SiteSettings::class);
        $logo = $settings?->school_portal_logo ?: $siteSettings->logo;

        if (is_string($logo) && $logo !== '' && ! filter_var($logo, FILTER_VALIDATE_URL) && ! str_starts_with($logo, '/')) {
            $logo = \Illuminate\Support\Facades\Storage::url($logo);
        }

        $branding = app(SchoolBrandingService::class)->resolve();

        return [
            'name' => $settings?->school_portal_title ?? $settings?->site_name ?? $siteSettings->getOrganizationName(),
            'logo' => is_string($logo) ? $logo : '',
            'logo_embedded' => $branding['logo_embedded'],
            'contact' => $settings?->support_phone ?? $siteSettings->getSupportPhone() ?? '',
            'email' => $settings?->support_email ?? $siteSettings->getSupportEmail() ?? '',
            'address' => $siteSettings->getOrganizationAddress() ?? '',
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function subjectRows(?StudentEnrollment $enrollment): array
    {
        if (! $enrollment) {
            return [];
        }

        return $enrollment->subjectsEnrolled->map(function ($subjectEnrollment): array {
            $subject = $subjectEnrollment->subject;
            $class = $subjectEnrollment->class;

            return [
                'subject_id' => $subject?->id,
                'code' => $subject?->code ?? $subjectEnrollment->external_subject_code ?? '—',
                'title' => $subject?->title ?? $subjectEnrollment->external_subject_title ?? '—',
                'units' => (int) ($subject?->units ?? $subjectEnrollment->external_subject_units ?? 0),
                'section' => $class?->section ?? $subjectEnrollment->section ?? '—',
                'schedule' => $class?->schedules?->map(fn ($schedule): string => sprintf('%s %s–%s', $schedule->day_of_week, $schedule->start_time, $schedule->end_time))->implode(', ') ?: 'TBA',
                'grade' => $subjectEnrollment->grade !== null ? (float) $subjectEnrollment->grade : null,
                'classification' => (string) ($subjectEnrollment->classification ?: 'internal'),
            ];
        })->values()->all();
    }

    /**
     * @param  iterable<int, mixed>  $classEnrollments
     * @param  list<array<string, mixed>>  $subjects
     * @return list<array<string, mixed>>
     */
    private function gradeRows(iterable $classEnrollments, array $subjects): array
    {
        $rows = collect($classEnrollments)->map(function ($classEnrollment): array {
            $class = $classEnrollment->class;
            $subject = $class?->subject;

            return [
                'subject_id' => $subject?->id,
                'code' => $subject?->code ?? $class?->subject_code ?? '—',
                'title' => $subject?->title ?? $class?->subject_title ?? '—',
                'units' => (int) ($subject?->units ?? 0),
                'prelim' => $classEnrollment->prelim_grade !== null ? (float) $classEnrollment->prelim_grade : null,
                'midterm' => $classEnrollment->midterm_grade !== null ? (float) $classEnrollment->midterm_grade : null,
                'finals' => $classEnrollment->finals_grade !== null ? (float) $classEnrollment->finals_grade : null,
                'average' => $classEnrollment->total_average !== null ? (float) $classEnrollment->total_average : null,
                'grade_symbol' => $classEnrollment->grade_symbol,
                'grade_outcome' => $classEnrollment->grade_outcome,
                'classification' => 'internal',
                'status' => $classEnrollment->is_grades_verified ? 'Verified' : ($classEnrollment->is_grades_finalized ? 'Finalized' : 'Pending'),
            ];
        })->values();

        if ($rows->isEmpty()) {
            $rows = collect($subjects)->map(fn (array $subject): array => [
                'subject_id' => $subject['subject_id'] ?? null,
                'code' => $subject['code'],
                'title' => $subject['title'],
                'units' => $subject['units'],
                'prelim' => null,
                'midterm' => null,
                'finals' => null,
                'average' => $subject['grade'] !== null ? (float) $subject['grade'] : null,
                'grade_symbol' => null,
                'grade_outcome' => null,
                'classification' => $subject['classification'] ?? 'internal',
                'status' => 'Pending',
            ]);
        }

        return $rows->all();
    }

    /**
     * @param  list<array<string, mixed>>  $grades
     */
    private function weightedAverage(array $grades, Student $student): ?float
    {
        $gradingSystem = app(GradingSystemService::class);
        $gradingConfig = $gradingSystem->getConfig($student->school);

        $entries = array_map(static fn (array $grade): array => [
            'subject_id' => isset($grade['subject_id']) && is_numeric($grade['subject_id']) ? (int) $grade['subject_id'] : null,
            'code' => isset($grade['code']) ? (string) $grade['code'] : null,
            'title' => isset($grade['title']) ? (string) $grade['title'] : null,
            'units' => (int) ($grade['units'] ?? 0),
            'grade' => $grade['average'] ?? null,
            'grade_symbol' => isset($grade['grade_symbol']) ? (string) $grade['grade_symbol'] : null,
            'grade_outcome' => isset($grade['grade_outcome']) ? (string) $grade['grade_outcome'] : null,
            'classification' => isset($grade['classification']) ? (string) $grade['classification'] : 'internal',
            'is_enrolled' => true,
        ], $grades);

        return $gradingSystem->computeGwa($entries, $gradingConfig)['gwa'];
    }
}
