<?php

declare(strict_types=1);

namespace App\Services;

use App\Enrollment\EnrollmentFeeCalculator;
use App\Enrollment\EnrollmentFeePolicy;
use App\Enums\EnrollStat;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Settings\SiteSettings;
use App\Support\ScheduleDelivery;
use BackedEnum;

final readonly class AssessmentFormDataService
{
    private const array DAYS_OF_WEEK = [
        'monday',
        'tuesday',
        'wednesday',
        'thursday',
        'friday',
        'saturday',
        'sunday',
    ];

    public function __construct(
        private EnrollmentBillingService $enrollmentBillingService,
        private GeneralSettingsService $settingsService,
        private SiteSettings $siteSettings,
        private EnrollmentFeeCalculator $feeCalculator,
        private EnrollmentFeePolicy $feePolicy,
        private SchoolBrandingService $brandingService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(StudentEnrollment $enrollment): array
    {
        $enrollment->loadMissing([
            'course.department',
            'student.Course.department',
            'subjectsEnrolled.subject.course',
            'subjectsEnrolled.class.Schedule.room',
            'subjectsEnrolled.class.Room',
            'subjectsEnrolled.class.faculty',
            'studentTuition.enrollmentDiscount',
            'studentTuition.installments',
            'additionalFees',
        ]);

        $configuration = $this->feePolicy->forEnrollment($enrollment);
        $subjects = $enrollment->subjectsEnrolled->map(function ($subjectEnrollment) use ($configuration): array {
            $subject = $subjectEnrollment->subject;
            $class = $subjectEnrollment->class;
            $isModular = (bool) ($subjectEnrollment->is_modular ?? false);
            $excludeFromTuition = (bool) $subjectEnrollment->exclude_from_tuition;
            $fees = $this->feeCalculator->subject(
                $subject?->toArray() ?? [],
                $configuration,
                $isModular,
                $subjectEnrollment->toArray(),
            );
            $lectureFee = $fees['lecture_fee'];
            $laboratoryFee = $fees['laboratory_fee'];
            $modularFee = $fees['modular_fee'];

            if ($excludeFromTuition) {
                $lectureFee = 0.0;
                $laboratoryFee = 0.0;
                $modularFee = 0.0;
            }

            $lecUnits = (int) ($subjectEnrollment->enrolled_lecture_units ?: ($subject?->lecture ?? 0));
            $labUnits = (int) ($subjectEnrollment->enrolled_laboratory_units ?: ($subject?->laboratory ?? 0));
            $units = (float) ($subject?->units ?? $subjectEnrollment->external_subject_units ?? ($lecUnits + $labUnits));

            return [
                'code' => $subject?->code ?? $subjectEnrollment->external_subject_code ?? 'N/A',
                'title' => $subject?->title ?? $subjectEnrollment->external_subject_title ?? 'Unknown Subject',
                'units' => $units,
                'lec_units' => $lecUnits,
                'lab_units' => $labUnits,
                'section' => (string) ($class?->section ?? $subjectEnrollment->section ?? ''),
                'instructor' => (string) ($class?->faculty?->full_name ?? $subjectEnrollment->instructor ?? ''),
                'is_modular' => $isModular,
                'exclude_from_tuition' => $excludeFromTuition,
                'lecture_fee' => $lectureFee,
                'laboratory_fee' => $laboratoryFee,
                'modular_fee' => $modularFee,
                'class_id' => $subjectEnrollment->class_id,
                'schedule' => $this->buildScheduleByDay($class),
            ];
        })->values();

        $hasSundaySchedule = $subjects->contains(
            static fn (array $subject): bool => ! empty($subject['schedule']['sunday'])
        );

        $totalUnits = (float) $subjects->sum('units');
        $totalLecUnits = (int) $subjects->sum('lec_units');
        $totalLabUnits = (int) $subjects->sum('lab_units');
        $totalLecture = (float) $subjects->sum('lecture_fee');
        $totalLaboratory = (float) $subjects->sum('laboratory_fee');
        $totalModularSubjects = $subjects
            ->where('is_modular', true)
            ->where('exclude_from_tuition', false)
            ->count();
        $modularFeePerSubject = (float) $configuration['modular_fee'];
        $totalModularFee = (float) $subjects->sum('modular_fee');

        $additionalFees = $enrollment->additionalFees->map(fn ($fee): array => [
            'name' => $fee->fee_name,
            'amount' => (float) $fee->amount,
            'is_required' => (bool) $fee->is_required,
        ])->values();

        $additionalFeesTotal = (float) $enrollment->additionalFees->sum('amount');

        $tuition = $enrollment->studentTuition;
        $totalAmount = $tuition instanceof StudentTuition
            ? (float) ($tuition->overall_tuition ?? 0)
            : $totalLecture + $totalLaboratory + $totalModularFee + $additionalFeesTotal;
        $calculatedBalance = null;
        $totalPaid = 0.0;
        $credit = 0.0;
        $paymentStatus = 'Pending';

        if ($tuition instanceof StudentTuition) {
            $tuition = $this->enrollmentBillingService->syncTuitionBalance($tuition);
            $totalPaid = $this->enrollmentBillingService->totalPaid($tuition);
            $position = $this->enrollmentBillingService->accountPosition($tuition, $totalPaid);
            $calculatedBalance = $position['balance_due'];
            $credit = $position['credit'];
            $paymentStatus = $this->enrollmentBillingService->paymentStatus($tuition, $totalPaid);
        }

        $discountScope = (string) ($configuration['discount_scope'] ?? 'lecture_only');
        $discountPercent = $tuition instanceof StudentTuition ? (float) $tuition->discount : 0.0;
        $discountAmount = 0.0;

        if ($tuition instanceof StudentTuition && $discountPercent > 0) {
            $grossLecture = (float) ($tuition->gross_lecture ?? $totalLecture);
            $netLecture = (float) $tuition->total_lectures;
            $lectureDiscount = max(0.0, round($grossLecture - $netLecture, 2));

            if ($discountScope === 'lecture_and_laboratory') {
                $labDiscount = max(0.0, round($totalLaboratory - (float) $tuition->total_laboratory, 2));
                $discountAmount = round($lectureDiscount + $labDiscount, 2);
            } else {
                $discountAmount = $lectureDiscount;
            }
        }

        $course = $enrollment->course ?? $enrollment->student?->Course;
        $yearLevel = $enrollment->academic_year ?? $enrollment->student?->academic_year;
        $semester = (int) ($enrollment->semester ?? 0);
        $semesterLabel = $this->resolveSemesterLabel($semester);
        $isOfficial = $this->isOfficialEnrollment($enrollment);
        $branding = $this->brandingService->resolve();
        $currencyCode = $this->siteSettings->getCurrency();
        $currencySymbol = match ($currencyCode) {
            'USD' => '$',
            'EUR' => '€',
            default => '₱',
        };

        $student = $enrollment->student;
        $scholarshipRaw = $student?->scholarship_type;
        $scholarshipLabel = $scholarshipRaw instanceof BackedEnum
            ? (method_exists($scholarshipRaw, 'getLabel') ? (string) $scholarshipRaw->getLabel() : (string) $scholarshipRaw->value)
            : (is_string($scholarshipRaw) && mb_trim($scholarshipRaw) !== '' ? $scholarshipRaw : null);

        $installments = $tuition instanceof StudentTuition
            ? $tuition->installments
                ->sortBy('sequence')
                ->map(static fn ($item): array => [
                    'term' => (string) $item->term,
                    'percentage' => (float) $item->percentage,
                    'amount' => (float) $item->amount,
                ])
                ->values()
                ->all()
            : [];

        $schoolYearNumeric = preg_replace('/[^0-9]/', '', (string) ($enrollment->school_year ?? '')) ?: now()->format('Y');
        $documentNumber = sprintf('ASSMT-%s-%06d', $schoolYearNumeric, (int) $enrollment->id);

        return [
            'student' => [
                'full_name' => (string) ($student?->full_name ?? 'N/A'),
                'student_id' => (string) ($student?->student_id ?: ($student?->id ?? 'N/A')),
                'email' => (string) ($student?->email ?? ''),
                'course_code' => (string) ($course?->code ?? 'N/A'),
                'course_title' => (string) ($course?->title ?? ''),
                'department' => (string) ($course?->department?->name ?? $course?->department?->code ?? ''),
                'year_level' => $yearLevel !== null ? (int) $yearLevel : null,
                'year_level_label' => $this->formatYearLevel($yearLevel),
                'scholarship' => $scholarshipLabel,
            ],
            'enrollment' => [
                'id' => (int) $enrollment->id,
                'document_number' => $documentNumber,
                'school_year' => (string) ($enrollment->school_year ?? ''),
                'semester' => $semester,
                'semester_label' => $semesterLabel,
                'status' => (string) ($enrollment->status ?? ''),
                'is_official' => $isOfficial,
                'copy_label' => $isOfficial ? 'Official Student Copy' : 'Preliminary Assessment Copy',
            ],
            'subjects' => $subjects,
            'has_sunday_schedule' => $hasSundaySchedule,
            'totals' => [
                'units' => $totalUnits,
                'lec_units' => $totalLecUnits,
                'lab_units' => $totalLabUnits,
                'lecture' => $totalLecture,
                'laboratory' => $totalLaboratory,
                'modular_subjects' => $totalModularSubjects,
                'modular_fee' => $totalModularFee,
                'modular_fee_per_subject' => $modularFeePerSubject,
            ],
            'additional_fees' => $additionalFees,
            'additional_fees_total' => $additionalFeesTotal,
            'tuition' => $tuition instanceof StudentTuition ? [
                'total_lectures' => (float) $tuition->total_lectures,
                'total_laboratory' => (float) $tuition->total_laboratory,
                'total_tuition' => (float) $tuition->total_tuition,
                'total_miscelaneous_fees' => (float) $tuition->total_miscelaneous_fees,
                'modular_fee' => $totalModularFee,
                'assessment_adjustment' => (float) ($tuition->assessment_adjustment ?? 0),
                'adjustment_note' => $tuition->adjustment_note,
                'discount' => $discountPercent,
                'discount_name' => $tuition->enrollmentDiscount?->name,
                'discount_amount' => $discountAmount,
                'discount_scope' => $discountScope,
                'downpayment' => (float) $tuition->downpayment,
                'overall_tuition' => (float) $tuition->overall_tuition,
                'total_paid' => $totalPaid,
                'total_balance' => (float) ($calculatedBalance ?? $tuition->total_balance),
                'credit' => $credit,
                'payment_status' => $paymentStatus,
                'installments' => $installments,
            ] : null,
            'total_amount' => $totalAmount,
            'currency_code' => $currencyCode,
            'currency_symbol' => $currencySymbol,
            'school' => [
                'name' => $branding['name'],
                'tagline' => $branding['tagline'],
                'logo' => $branding['logo'],
                'logo_embedded' => $branding['logo_embedded'],
                'contact' => $branding['phone'],
                'email' => $branding['email'],
                'address' => $branding['address'],
            ],
            'signatories' => [
                ['role' => 'Assessed By', 'subtitle' => 'Department Head / Adviser', 'name' => ''],
                ['role' => 'Student Signature', 'subtitle' => 'Conforme', 'name' => (string) ($student?->full_name ?? '')],
                ['role' => 'Registrar', 'subtitle' => 'Enrollment Validated', 'name' => ''],
                ['role' => 'Cashier', 'subtitle' => 'Payment Verified', 'name' => ''],
            ],
            'generated_at' => now()->format('M d, Y h:i A'),
            'generated_date' => now()->format('m-d-Y'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function buildViewData(StudentEnrollment $enrollment): array
    {
        $assessment = $this->build($enrollment);

        return [
            'assessment' => $assessment,
            'student' => $enrollment,
            'subjects' => $assessment['subjects'],
            'school_year' => $assessment['enrollment']['school_year'],
            'semester' => $assessment['enrollment']['semester_label'],
            'tuition' => $enrollment->studentTuition,
            'general_settings' => $this->settingsService->getGlobalSettingsModel(),
            'siteSettings' => $this->siteSettings->getBrandingArray(),
            'currency_code' => $assessment['currency_code'],
            'currency_symbol' => $assessment['currency_symbol'],
        ];
    }

    /**
     * @return array<string, array<int, array{time: string, section: string, room: string, delivery_mode: string, is_online: bool, location: string, label: string}>>
     */
    private function buildScheduleByDay(mixed $class): array
    {
        $scheduleByDay = array_fill_keys(self::DAYS_OF_WEEK, []);

        if ($class === null) {
            return $scheduleByDay;
        }

        foreach ($class->Schedule as $schedule) {
            if (in_array(mb_strtolower((string) ($schedule->status ?? 'published')), ['draft', 'cancelled'], true)) {
                continue;
            }

            $day = mb_strtolower((string) $schedule->day_of_week);

            if (! array_key_exists($day, $scheduleByDay)) {
                continue;
            }

            $time = sprintf(
                '%s-%s',
                $schedule->start_time?->format('g:i A') ?? 'TBA',
                $schedule->end_time?->format('g:i A') ?? 'TBA',
            );
            $section = (string) ($class->section ?? '');
            $deliveryMode = ScheduleDelivery::canonicalize($schedule->delivery_mode ?? $class->delivery_mode);
            $isOnline = ScheduleDelivery::isOnline($deliveryMode);
            $roomName = $schedule->room?->name ?? $class->Room?->name;
            $room = $isOnline
                ? ScheduleDelivery::locationLabel($deliveryMode, null, 'Online')
                : (string) ($roomName ?? 'TBA');
            $location = $isOnline
                ? $room
                : 'Room: '.$room;

            $scheduleByDay[$day][] = [
                'time' => $time,
                'section' => $section,
                'room' => $room,
                'delivery_mode' => $deliveryMode,
                'is_online' => $isOnline,
                'location' => $location,
                'label' => mb_trim(sprintf('%s %s (%s)', $time, $section, $room)),
            ];
        }

        return $scheduleByDay;
    }

    private function resolveSemesterLabel(int $semester): string
    {
        $available = $this->settingsService->getAvailableSemesters();

        if (isset($available[$semester]) && is_string($available[$semester]) && $available[$semester] !== '') {
            return $available[$semester];
        }

        return match ($semester) {
            1 => '1st Semester',
            2 => '2nd Semester',
            3 => 'Summer',
            default => $semester > 0 ? 'Semester '.$semester : '',
        };
    }

    private function formatYearLevel(mixed $yearLevel): string
    {
        $year = is_numeric($yearLevel) ? (int) $yearLevel : 0;

        return match ($year) {
            1 => '1st Year',
            2 => '2nd Year',
            3 => '3rd Year',
            4 => '4th Year',
            5 => '5th Year',
            default => $year > 0 ? 'Year '.$year : 'N/A',
        };
    }

    private function isOfficialEnrollment(StudentEnrollment $enrollment): bool
    {
        if (in_array(mb_strtolower((string) ($enrollment->terminal_outcome ?? '')), ['enrolled', 'completed'], true)) {
            return true;
        }

        $status = (string) ($enrollment->status ?? '');

        if (in_array(mb_strtolower($status), ['enrolled', 'officially enrolled'], true)) {
            return true;
        }

        return $status === EnrollStat::VerifiedByCashier->value
            || app(EnrollmentPipelineService::class)->isCashierVerified($status);
    }
}
