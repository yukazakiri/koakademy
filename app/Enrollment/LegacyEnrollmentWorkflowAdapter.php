<?php

declare(strict_types=1);

namespace App\Enrollment;

use App\Enrollment\Exceptions\EnrollmentTransitionException;
use App\Enums\StudentStatus;
use App\Jobs\SendAssessmentNotificationJob;
use App\Models\Account;
use App\Models\AdminTransaction;
use App\Models\Classes;
use App\Models\GeneralSetting;
use App\Models\PaymentAllocation;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentStatusRecord;
use App\Models\StudentTransaction;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\StudentEnrolledVerified;
use App\Services\EnrollmentBillingService;
use App\Services\EnrollmentPipelineService;
use App\Services\FinancialDocumentService;
use App\Services\PaymentMethodSettingsService;
use Exception;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection; // Use Log facade
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
// Keep if needed, ensure correct namespace
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification as NotificationFacade;

final readonly class LegacyEnrollmentWorkflowAdapter
{
    public function __construct(
        private EnrollmentBillingService $billingService,
        private FinancialDocumentService $financialDocuments,
        private EnrollmentFeeCalculator $feeCalculator,
        private EnrollmentFeePolicy $feePolicy,
    ) {}

    /**
     * Checks if any selected classes for enrollment are full based on their maximum slots.
     *
     * @param  Collection  $classes  A collection of relevant Class models, keyed by subject_code.
     * @param  Collection  $enrolledSubjectsData  A collection of subject data being enrolled (from form).
     * @return Collection A collection of subject codes for classes that are full.
     */
    public function checkFullClasses(
        Collection $classes,
        Collection $enrolledSubjectsData
    ): Collection {
        return $enrolledSubjectsData
            ->filter(function (array $subject) use ($classes): bool {
                // Ensure subject_code exists and the corresponding class is found
                if (! isset($subject['subject_code'])) {
                    Log::warning(
                        'Subject code missing during full class check.',
                        ['subject_data' => $subject]
                    );

                    return false; // Cannot check if subject_code is missing
                }

                $class = $classes->get($subject['subject_code']);

                // Check if class exists and has the relationship loaded or count available
                return $class &&
                    isset($class->maximum_slots) && // Ensure maximum_slots is available
                    ($class->relationLoaded('ClassStudents') // Check if relationship is loaded
                        ? $class->ClassStudents->count() >=
                            $class->maximum_slots
                        : $class->classStudents()->count() >=
                            $class->maximum_slots); // Or query the count
            })
            ->pluck('subject_code');
    }

    /**
     * Calculates tuition details and creates the StudentTuition record.
     * Typically called after a StudentEnrollment record is created.
     *
     * @param  StudentEnrollment  $studentEnrollment  The newly created enrollment record.
     * @param  array  $formData  The form data containing subject and discount info.
     * @return StudentTuition|null The created StudentTuition record or null on failure.
     */
    public function createStudentTuition(
        StudentEnrollment $studentEnrollment,
        array $formData
    ): ?StudentTuition {
        try {
            $subjectsEnrolled = $formData['subjectsEnrolled'] ?? [];
            $totalLecture = 0;
            $totalLaboratory = 0;
            $totalModularFee = 0;

            // It's safer to load the course relationship here if needed for fees
            $subjectIds = collect($subjectsEnrolled)
                ->pluck('subject_id')
                ->filter()
                ->unique();
            $subjects = Subject::with('course')
                ->findMany($subjectIds)
                ->keyBy('id');

            foreach ($subjectsEnrolled as $subjectEnrolled) {
                if (! empty($subjectEnrolled['exclude_from_tuition'])) {
                    continue;
                }

                if (! empty($subjectEnrolled['subject_id'])) {
                    $subjectModel = $subjects->get($subjectEnrolled['subject_id']);
                    if (! $subjectModel || ! $subjectModel->course) {
                        Log::warning(
                            'Subject or course not found for calculation',
                            ['subject_id' => $subjectEnrolled['subject_id']]
                        );

                        continue; // Skip if subject or course data is missing
                    }

                    // Inertia uses *_fee; older Filament forms use lecture/laboratory.
                    $assessedFees = $subjectEnrolled;
                    foreach (['lecture_fee' => 'lecture', 'laboratory_fee' => 'laboratory'] as $key => $legacyKey) {
                        if (! array_key_exists($key, $assessedFees) && array_key_exists($legacyKey, $assessedFees)) {
                            $assessedFees[$key] = $assessedFees[$legacyKey];
                        }
                    }
                    $fees = $this->feeCalculator->subject($subjectModel->toArray(), $this->feePolicy->forEnrollment($studentEnrollment), (bool) ($subjectEnrolled['is_modular'] ?? false), $assessedFees);
                    $lectureFee = $fees['lecture_fee'];
                    $laboratoryFee = $fees['laboratory_fee'];
                    $totalModularFee += $fees['modular_fee'];

                    $totalLecture += (float) $lectureFee;
                    $totalLaboratory += (float) $laboratoryFee;
                }
            }

            $discount = (int) ($formData['discount'] ?? 0);
            $discountId = isset($formData['discount_id']) ? (int) $formData['discount_id'] : null;
            $discountedLecture = $totalLecture * (1 - $discount / 100);
            $discountedTuition = $discountedLecture + $totalLaboratory + $totalModularFee;

            $miscellaneousFee = array_key_exists('miscellaneous_fee', $formData) && $formData['miscellaneous_fee'] !== null && $formData['miscellaneous_fee'] !== ''
                ? round((float) $formData['miscellaneous_fee'], 2)
                : EnrollmentFeeCalculator::resolveMiscellaneousFee(
                    $this->feePolicy->forEnrollment($studentEnrollment),
                    $studentEnrollment->course?->getMiscellaneousFee(),
                );
            if ($miscellaneousFee === null) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'miscellaneous_fee' => 'Miscellaneous fee is not configured for this program or enrollment policy. Set an explicit fee (including 0 if waived).',
                ]);
            }

            // Calculate additional fees total
            $additionalFeesTotal = 0;
            if (! empty($formData['additionalFees'])) {
                foreach ($formData['additionalFees'] as $fee) {
                    if (! empty($fee['amount'])) {
                        $additionalFeesTotal += (float) $fee['amount'];
                    }
                }
            }

            // Check if overall total was manually modified
            if (! empty($formData['is_overall_manually_modified']) && ! empty($formData['overall_total'])) {
                $overallTotal = (float) $formData['overall_total'];
            } else {
                $overallTotal = $discountedTuition + $miscellaneousFee + $additionalFeesTotal;
            }

            $downPayment = (float) ($formData['downpayment'] ?? 0); // Expected cashier downpayment, not yet paid.
            $balance = $overallTotal;

            // Create StudentTuition record
            $tuition = StudentTuition::query()->create([
                'enrollment_id' => $studentEnrollment->id,
                'student_id' => $studentEnrollment->student_id, // Use ID from the record
                'total_tuition' => $discountedTuition,
                'total_balance' => $balance,
                'total_lectures' => $discountedLecture,
                'total_laboratory' => $totalLaboratory,
                'total_miscelaneous_fees' => $miscellaneousFee,
                'discount' => $discount,
                'discount_id' => $discountId,
                'downpayment' => $downPayment,
                'overall_tuition' => $overallTotal,
                // Add other relevant fields if needed (semester, school_year, etc.)
                'semester' => $studentEnrollment->semester, // Assuming semester is on enrollment record
                'school_year' => $studentEnrollment->school_year,
                'academic_year' => $studentEnrollment->academic_year, // Assuming academic_year is on enrollment record
            ]);

            return $this->billingService->syncTuitionBalance($tuition, $downPayment);
        } catch (Exception $exception) {
            Log::error('Error creating student tuition: '.$exception->getMessage(), [
                'enrollment_id' => $studentEnrollment->id,
                'form_data' => $formData, // Be cautious logging sensitive data
                'exception' => $exception,
            ]);

            return null; // Indicate failure
        }
    }

    // NOTE: updateTotals, recalculateTotals, updateOrCreateTuition, generateChecklistTable,
    // verifyByHeadDept, verifyByCashier, resendAssessmentNotification remain in EnrollmentServiceProvider
    // as they are either static utility methods for the form or specific verification actions.
    // If further refactoring is desired, these could also be moved to appropriate services.
    /**
     * Handles the logic for verifying an enrollment by the Department Head.
     * Creates signature record, updates status, and sends notifications.
     *
     * @param  StudentEnrollment  $studentEnrollment  The enrollment record to verify.
     * @return bool True on success, false on failure.
     */
    public function verifyByHeadDept(
        StudentEnrollment $studentEnrollment
    ): bool {
        try {
            DB::beginTransaction();

            $pipeline = app(EnrollmentPipelineService::class);
            $verificationStep = $pipeline->getStepByActionType('department_verification');
            $verificationLabel = $verificationStep['label'] ?? 'Verification';

            // Update enrollment status
            $studentEnrollment->status = $pipeline->getDepartmentVerifiedStatus();
            $studentEnrollment->save();

            // Send notifications
            Notification::make()
                ->title('Verification Completed')
                ->success()
                ->body(
                    sprintf('Successfully verified the student for step "%s" and notified the student.', $verificationLabel)
                )
                ->sendToDatabase(User::role('super_admin')->get()) // Send to DB
                ->send(); // Also send regular notification

            // Notify the student
            if ($studentEnrollment->student?->email) {
                NotificationFacade::route(
                    'mail',
                    $studentEnrollment->student->email
                )->notify(new StudentEnrolledVerified($studentEnrollment));
            } else {
                Log::warning('Student email not found for notification.', [
                    'enrollment_id' => $studentEnrollment->id,
                ]);
            }

            DB::commit();

            return true;
        } catch (Exception $exception) {
            DB::rollBack();
            Log::error('Error verifying by verification step: '.$exception->getMessage(), [
                'enrollment_id' => $studentEnrollment->id,
                'exception' => $exception,
            ]);
            Notification::make()
                ->danger()
                ->title('Verification Failed')
                ->body(
                    'An error occurred while verifying the enrollment: '.
                        $exception->getMessage()
                )
                ->sendToDatabase(User::role('super_admin')->get()) // Send to DB
                ->send(); // Also send regular notification

            return false;
        }
    }

    /**
     * Handles the logic for verifying an enrollment by the Cashier.
     * Creates transactions, updates tuition, enrolls in classes, sends notifications,
     * updates status, and soft deletes the enrollment record.
     *
     * @param  StudentEnrollment  $studentEnrollment  The enrollment record to verify.
     * @param  array  $actionData  Data from the action form (settlements, invoicenumber, signature).
     * @return bool True on success, false on failure.
     */
    public function verifyByCashier(
        StudentEnrollment $studentEnrollment,
        array $actionData
    ): bool {
        DB::beginTransaction();
        try {
            $generalSettings = GeneralSetting::query()->first();
            $signatureData = $actionData['signature'] ?? null;
            $settlements = $actionData['settlements'] ?? [];
            $methodSettings = app(PaymentMethodSettingsService::class);
            $invoice = $actionData['invoicenumber'] ?? null;
            $paymentMethod = $methodSettings->resolveEnabledValue((string) ($actionData['payment_method'] ?? 'Cash'));
            $transactionDate = now();

            if ($paymentMethod === null) {
                throw new EnrollmentTransitionException('The selected payment method is not supported.');
            }
            if (($referenceError = $methodSettings->referenceError($paymentMethod, $invoice)) !== null) {
                throw new EnrollmentTransitionException($referenceError);
            }
            $invoiceNumber = mb_trim((string) $invoice);
            if ($invoiceNumber === '') {
                throw new EnrollmentTransitionException('Invoice number is required.');
            }

            if (empty($settlements['tuition_fee'])) {
                Log::warning(
                    'Tuition fee settlement is zero or missing during cashier verification.',
                    [
                        'enrollment_id' => $studentEnrollment->id,
                        'settlements' => $settlements,
                    ]
                );
                // Depending on requirements, you might throw an exception or allow proceeding.
                // For now, let's allow proceeding but log it.
            }

            // Handle separate transaction fees
            $separateTransactionFees = $studentEnrollment->additionalFees()
                ->where('is_separate_transaction', true)
                ->get();

            $totalSeparateFeesAmount = 0;
            $separateTransactions = [];

            foreach ($separateTransactionFees as $separateTransactionFee) {
                $transactionNumberKey = sprintf('separate_fee_%s_transaction', $separateTransactionFee->id);
                $reference = $actionData[$transactionNumberKey] ?? null;
                if (($referenceError = $methodSettings->referenceError($paymentMethod, $reference)) !== null) {
                    throw new EnrollmentTransitionException($separateTransactionFee->fee_name.': '.$referenceError);
                }
                $transactionNumber = mb_trim((string) $reference);

                if ($transactionNumber === '') {
                    throw new EnrollmentTransitionException('Transaction number is required for '.$separateTransactionFee->fee_name.'.');
                }

                // Create separate transaction for this fee
                $separateTransaction = Transaction::query()->create([
                    'description' => 'Payment for '.$separateTransactionFee->fee_name,
                    'payment_method' => $paymentMethod,
                    'transaction_type' => 'enrollment',
                    'settlements' => ['others' => $separateTransactionFee->amount], // Put in 'others' category
                    'status' => 'Paid',
                    'transaction_date' => $transactionDate,
                    'school_year' => $studentEnrollment->school_year,
                    'semester' => (int) $studentEnrollment->semester,
                    'academic_period_source' => Transaction::PERIOD_SOURCE_ENROLLMENT,
                    'invoicenumber' => $transactionNumber,
                    'signature' => $generalSettings?->enable_signatures && $signatureData
                            ? $signatureData
                            : null,
                    'user_id' => Auth::id(),
                ]);

                // Link separate transaction to student
                StudentTransaction::query()->create([
                    'student_id' => $studentEnrollment->student_id,
                    'student_enrollment_id' => $studentEnrollment->id,
                    'transaction_id' => $separateTransaction->id,
                    'amount' => $separateTransactionFee->amount,
                    'status' => $separateTransaction->status,
                ]);

                // Link separate transaction to admin
                AdminTransaction::query()->create([
                    'admin_id' => Auth::id(),
                    'transaction_id' => $separateTransaction->id,
                    'amount' => $separateTransactionFee->amount,
                    'type' => 'credit',
                    'description' => 'Enrollment additional fee payment',
                    'status' => $separateTransaction->status,
                ]);

                // Update the additional fee with the transaction number
                $separateTransactionFee->update(['transaction_number' => $transactionNumber]);
                $totalSeparateFeesAmount += $separateTransactionFee->amount;
                $separateTransactions[] = $separateTransaction;
            }

            // Create Transaction
            $transaction = Transaction::query()->create([
                'description' => 'Downpayment for student Tuition', // Consider making this more dynamic
                'payment_method' => $paymentMethod,
                'transaction_type' => 'enrollment',
                'settlements' => $settlements,
                'status' => 'Paid', // Assuming paid upon verification
                'transaction_date' => $transactionDate,
                'school_year' => $studentEnrollment->school_year,
                'semester' => (int) $studentEnrollment->semester,
                'academic_period_source' => Transaction::PERIOD_SOURCE_ENROLLMENT,
                'invoicenumber' => $invoiceNumber,
                'signature' => $generalSettings?->enable_signatures && $signatureData
                        ? $signatureData
                        : null,
                // Add user_id if applicable
                'user_id' => Auth::id(), // Record which admin performed the action
            ]);
            $paymentTotal = (float) collect($settlements)
                ->map(fn (mixed $value): float => (float) $value)
                ->filter(fn (float $value): bool => $value > 0)
                ->sum();

            // Link Transaction to Student
            StudentTransaction::query()->create([
                'student_id' => $studentEnrollment->student_id,
                'student_enrollment_id' => $studentEnrollment->id,
                'transaction_id' => $transaction->id,
                'amount' => $paymentTotal,
                'status' => $transaction->status,
            ]);

            // Link Transaction to Admin
            AdminTransaction::query()->create([
                'admin_id' => Auth::id(),
                'transaction_id' => $transaction->id,
                'amount' => $paymentTotal,
                'type' => 'credit',
                'description' => 'Enrollment tuition payment',
                'status' => $transaction->status,
            ]);

            // Log separate transactions created
            if ($separateTransactions !== []) {
                $separateTransactionNumbers = collect($separateTransactions)
                    ->pluck('transaction_number')
                    ->join(', ');

                Log::info('Separate transactions created during cashier verification', [
                    'enrollment_id' => $studentEnrollment->id,
                    'main_transaction' => $transaction->transaction_number,
                    'separate_transactions' => $separateTransactionNumbers,
                    'total_separate_amount' => $totalSeparateFeesAmount,
                ]);
            }

            // Update Student Tuition
            if ($studentEnrollment->studentTuition) {
                $tuition = $studentEnrollment->studentTuition->refresh();

                $tuition->update([
                    'semester' => $studentEnrollment->semester ?: $generalSettings?->semester,
                    'school_year' => $studentEnrollment->school_year ?: $generalSettings?->getSchoolYearString(),
                    'academic_year' => $studentEnrollment->academic_year,
                ]);

                $this->billingService->syncTuitionBalance($tuition);
            } else {
                // Handle case where studentTuition doesn't exist? Log error or create it?
                Log::error(
                    'StudentTuition record not found during cashier verification.',
                    ['enrollment_id' => $studentEnrollment->id]
                );
                // Optionally create it based on calculations if needed, similar to afterCreate logic
                // For now, we'll just log the error.
                throw new Exception('Student tuition record not found.');
            }

            // Update Student's academic year to match the enrollment's academic year
            if ($studentEnrollment->student) {
                $studentEnrollment->student->update([
                    'academic_year' => $studentEnrollment->academic_year,
                ]);

                Log::info('Updated student academic year during cashier verification', [
                    'student_id' => $studentEnrollment->student->id,
                    'enrollment_id' => $studentEnrollment->id,
                    'academic_year' => $studentEnrollment->academic_year,
                ]);
            }

            // Auto-enroll in classes
            if (
                method_exists($studentEnrollment->student, 'autoEnrollInClasses')
            ) {
                $studentEnrollment->student->autoEnrollInClasses(
                    $studentEnrollment->id
                );
            }

            // Check if student is in first academic year (academic_year = 1)
            // If so, update their account information
            if (
                $studentEnrollment->academic_year === 1 &&
                $studentEnrollment->student
            ) {
                $student = $studentEnrollment->student;

                // Try to find an account with the student's email
                if ($student->email) {
                    $account = Account::query()->where('email', $student->email)->first();

                    if ($account) {
                        // Update the account with student role and association
                        $account->update([
                            'role' => 'student',
                            'person_id' => $student->id,
                            'person_type' => Student::class,
                        ]);

                        Log::info('Updated account for first-year student', [
                            'student_id' => $student->id,
                            'account_id' => $account->id,
                            'email' => $student->email,
                        ]);
                    } else {
                        Log::warning(
                            'No account found for first-year student',
                            [
                                'student_id' => $student->id,
                                'email' => $student->email,
                            ]
                        );
                    }
                } else {
                    Log::warning(
                        'First-year student has no email to link to account',
                        [
                            'student_id' => $student->id,
                        ]
                    );
                }
            }

            $studentEmail = $studentEnrollment->student?->email;

            $pipeline = app(EnrollmentPipelineService::class);

            // Mark enrollment/student as fully enrolled once paid
            $studentEnrollment->status = $pipeline->getCompletionStep()['status'];
            $studentEnrollment->save(); // Save status without soft deleting
            // $studentEnrollment->delete(); // Soft delete disabled - keeping enrollment records

            $this->syncStudentEnrolledStatus($studentEnrollment);

            // Notify Super Admins
            $superadmins = User::role('super_admin')->get();
            $assessmentUrl = route('assessment.download', [
                'record' => $studentEnrollment->id,
            ], false); // Generate relative URL
            // Prepare notification body with transaction details
            $notificationBody = 'Successfully Enrolled '.
                $studentEnrollment->student?->last_name.
                '. Main Transaction: '.$transaction->transaction_number;

            if ($separateTransactions !== []) {
                $separateTransactionNumbers = collect($separateTransactions)
                    ->pluck('transaction_number')
                    ->join(', ');
                $notificationBody .= '. Separate Transactions: '.$separateTransactionNumbers;
            }

            $notificationBody .= '. Assessment URL: '.$assessmentUrl;

            Notification::make()
                ->title(
                    'Student Enrolled: '.
                        $studentEnrollment->student?->last_name
                )
                ->success()
                ->body($notificationBody)
                ->actions([
                    Action::make('download') // Use alias
                        ->label('View Assessment')
                        ->button()
                        ->url($assessmentUrl, shouldOpenInNewTab: true),
                ])
                ->sendToDatabase($superadmins) // Send to DB
                ->send(); // Also send regular notification

            DB::commit();

            $this->dispatchAssessmentNotificationAfterVerification(
                $studentEnrollment,
                'cashier_verification',
                $studentEmail
            );

            return true;
        } catch (EnrollmentTransitionException $exception) {
            DB::rollBack();

            throw $exception;
        } catch (Exception $exception) {
            DB::rollBack();
            Log::error('Error verifying by Cashier: '.$exception->getMessage(), [
                'enrollment_id' => $studentEnrollment->id,
                'exception' => $exception,
            ]);
            Notification::make()
                ->danger()
                ->title('Enrollment Failed')
                ->body('The cashier verification could not be completed. No payment changes were saved. Please retry or contact an administrator.')
                ->sendToDatabase(User::role('super_admin')->get()) // Send to DB
                ->send(); // Also send regular notification

            return false;
        }
    }

    /**
     * Resend assessment notification for a student enrollment using job queue
     *
     * @return array Job tracking information
     */
    public function resendAssessmentNotification(
        StudentEnrollment $studentEnrollment
    ): array {
        try {
            if (! $studentEnrollment->student?->email) {
                Log::warning(
                    'Student email not found for resending assessment notification.',
                    ['enrollment_id' => $studentEnrollment->id]
                );

                Notification::make()
                    ->warning()
                    ->title('Resend Failed')
                    ->body(
                        'Could not resend assessment notification because the student email is missing.'
                    )
                    ->sendToDatabase(User::role('super_admin')->get())
                    ->send();

                return [
                    'success' => false,
                    'message' => 'Student email not found',
                    'job_id' => null,
                ];
            }

            // Generate unique job ID for tracking
            $jobId = uniqid('assessment_resend_', true);

            // Dispatch notification job (it will handle PDF generation internally)
            $sendAssessmentNotificationJob = new SendAssessmentNotificationJob(
                $studentEnrollment,
                $jobId
            );

            // Dispatch notification job
            dispatch($sendAssessmentNotificationJob);

            Log::info('Assessment resend job dispatched successfully', [
                'enrollment_id' => $studentEnrollment->id,
                'job_id' => $jobId,
                'student_email' => $studentEnrollment->student->email,
            ]);

            return [
                'success' => true,
                'message' => 'Assessment resend process started',
                'job_id' => $jobId,
                'student_name' => $studentEnrollment->student->first_name.
                    ' '.
                    $studentEnrollment->student->last_name,
            ];
        } catch (Exception $exception) {
            Log::error(
                'Error initiating assessment notification resend: '.
                    $exception->getMessage(),
                [
                    'enrollment_id' => $studentEnrollment->id,
                    'exception' => $exception,
                ]
            );

            Notification::make()
                ->danger()
                ->title('Resend Failed')
                ->body(
                    'An error occurred while starting the assessment resend process: '.
                        $exception->getMessage()
                )
                ->sendToDatabase(User::role('super_admin')->get())
                ->send();

            return [
                'success' => false,
                'message' => $exception->getMessage(),
                'job_id' => null,
            ];
        }
    }

    /**
     * Undoes the Head Department verification step.
     * Reverts status to Pending and removes the signature.
     *
     * @param  StudentEnrollment  $studentEnrollment  The enrollment record.
     * @return bool True on success, false on failure.
     */
    public function undoHeadDeptVerification(
        StudentEnrollment $studentEnrollment
    ): bool {
        $pipeline = app(EnrollmentPipelineService::class);

        if (! $pipeline->isDepartmentVerified($studentEnrollment->status)) {
            Notification::make()
                ->warning()
                ->title('Undo Failed')
                ->body(
                    'Enrollment is not in the expected verification status.'
                )
                ->send();

            return false;
        }

        DB::beginTransaction();
        try {
            // Revert status
            $studentEnrollment->status = $pipeline->getPendingStatus();
            $studentEnrollment->save();

            DB::commit();

            Notification::make()
                ->success()
                ->title('Verification Step Undone')
                ->body(sprintf('Enrollment status reverted to the entry step for student %s.', $studentEnrollment->student_id))
                ->sendToDatabase(User::role('super_admin')->get())
                ->send();

            return true;
        } catch (Exception $exception) {
            DB::rollBack();
            Log::error(
                'Error undoing verification step: '.$exception->getMessage(),
                [
                    'enrollment_id' => $studentEnrollment->id,
                    'exception' => $exception,
                ]
            );
            Notification::make()
                ->danger()
                ->title('Undo Failed')
                ->body(
                    'An error occurred while undoing verification step: '.
                        $exception->getMessage()
                )
                ->sendToDatabase(User::role('super_admin')->get())
                ->send();

            return false;
        }
    }

    /**
     * Undoes the Cashier verification step.
     * Restores the enrollment record, reverts status to the previous step,
     * and reverses cashier-created transactions for this enrollment period.
     *
     * @param  int  $enrollmentRecordId  The ID of the enrollment record (might be soft-deleted).
     * @return bool True on success, false on failure.
     */
    public function undoCashierVerification(int $enrollmentRecordId): bool
    {
        // Find the record, including soft-deleted ones
        $enrollmentRecord = StudentEnrollment::withTrashed()->find(
            $enrollmentRecordId
        );

        if (! $enrollmentRecord) {
            Notification::make()
                ->danger()
                ->title('Undo Failed')
                ->body('Enrollment record not found.')
                ->send();

            return false;
        }

        // Check if it was actually verified by cashier (or is currently soft-deleted, implying it was)
        // This logic might need refinement depending on exact state transitions allowed.
        // We assume if it's soft-deleted, it was likely due to cashier verification.
        // Or if the status is currently VerifiedByCashier (though it shouldn't be if soft-deleted).
        $pipeline = app(EnrollmentPipelineService::class);

        if (! $enrollmentRecord->trashed() && ! $pipeline->isCashierVerified($enrollmentRecord->status)) {
            Notification::make()
                ->warning()
                ->title('Undo Failed')
                ->body(
                    'Enrollment was not verified by Cashier or is not in the expected state for undo.'
                )
                ->send();

            return false;
        }

        DB::beginTransaction();
        try {
            $enrollmentRecord->loadMissing('studentTuition');

            $linkedStudentTransactions = $enrollmentRecord->enrollmentTransactions()->with('transaction')->get();
            if ($linkedStudentTransactions->isEmpty()) {
                $hasAmbiguousLegacyPayments = StudentTransaction::query()
                    ->where('student_id', $enrollmentRecord->student_id)
                    ->whereNull('student_enrollment_id')
                    ->whereHas('transaction', fn ($query) => $query->where(function ($tx) use ($enrollmentRecord): void {
                        $tx->forAcademicPeriod(
                            str_replace(' ', '', (string) $enrollmentRecord->school_year),
                            (int) $enrollmentRecord->semester,
                        )->orWhere(fn ($unattributed) => $unattributed->unattributedPeriod());
                    }))
                    ->exists();
                if ($hasAmbiguousLegacyPayments) {
                    throw new Exception(
                        'Legacy payments cannot be reversed automatically because no unambiguous enrollment link exists.',
                    );
                }
            }
            $transactionIds = $linkedStudentTransactions
                ->pluck('transaction_id')
                ->filter(fn ($id): bool => $id !== null)
                ->unique()
                ->values();
            $this->financialDocuments->revokeForTransactions(
                $transactionIds,
                'The related enrollment payment was reversed.',
            );

            // Restore the record if it was soft-deleted
            if ($enrollmentRecord->trashed()) {
                $enrollmentRecord->restore();
            }

            // Revert status to the previous configured step before cashier
            $previousStep = $pipeline->getPreviousStep($pipeline->getCashierVerifiedStatus());
            $enrollmentRecord->status = $previousStep['status'] ?? $pipeline->getDepartmentVerifiedStatus();
            $enrollmentRecord->save();

            if ($transactionIds->isNotEmpty()) {
                StudentTransaction::query()->where('student_enrollment_id', $enrollmentRecord->id)->delete();
                $orphanTransactionIds = Transaction::query()
                    ->whereIn('id', $transactionIds->all())
                    ->whereDoesntHave('studentTransactions')
                    ->pluck('id')
                    ->all();
                if ($orphanTransactionIds !== []) {
                    PaymentAllocation::query()->whereIn('transaction_id', $orphanTransactionIds)->delete();
                    AdminTransaction::query()->whereIn('transaction_id', $orphanTransactionIds)->delete();
                    Transaction::query()->whereIn('id', $orphanTransactionIds)->delete();
                }
            }

            $enrollmentRecord->additionalFees()
                ->where('is_separate_transaction', true)
                ->whereNotNull('transaction_number')
                ->update(['transaction_number' => null]);

            if ($enrollmentRecord->studentTuition) {
                $this->billingService->syncTuitionBalance($enrollmentRecord->studentTuition);
            }

            Log::info('Cashier verification undo reversed linked transactions.', [
                'enrollment_id' => $enrollmentRecord->id,
                'student_id' => $enrollmentRecord->student_id,
                'reversed_transaction_ids' => $transactionIds->all(),
                'reversed_transactions_count' => $transactionIds->count(),
            ]);

            DB::commit();

            Notification::make()
                ->success()
                ->title('Payment Verification Undone')
                ->body(
                    sprintf('Enrollment status reverted for student %s. Reversed %d linked transaction(s). Action was logged for audit.', $enrollmentRecord->student_id, $transactionIds->count())
                )
                ->sendToDatabase(User::role('super_admin')->get())
                ->send();

            return true;
        } catch (Exception $exception) {
            DB::rollBack();
            Log::error(
                'Error undoing Cashier verification: '.$exception->getMessage(),
                [
                    'enrollment_id' => $enrollmentRecord->id,
                    'exception' => $exception,
                ]
            );
            Notification::make()
                ->danger()
                ->title('Undo Failed')
                ->body(
                    'An error occurred while undoing Cashier verification: '.
                        $exception->getMessage()
                )
                ->sendToDatabase(User::role('super_admin')->get())
                ->send();

            return false;
        }
    }

    /**
     * Handles the logic for verifying an enrollment by the Cashier WITHOUT receipt.
     * This is an alternative workflow for students who lost their receipts.
     * Does NOT create transactions or soft delete the enrollment.
     * Only updates status and enrolls in classes.
     *
     * @param  StudentEnrollment  $studentEnrollment  The enrollment record to verify.
     * @param  array  $actionData  Data from the action form (remarks, etc.).
     * @return bool True on success, false on failure.
     */
    public function verifyByCashierWithoutReceipt(
        StudentEnrollment $studentEnrollment,
        array $actionData
    ): bool {
        DB::beginTransaction();
        try {
            $generalSettings = GeneralSetting::query()->first();
            $remarks = $actionData['remarks'] ?? 'Verified without receipt - payment confirmed verbally/manually';

            // Update Student Tuition status without creating transaction
            if ($studentEnrollment->studentTuition) {
                $studentEnrollment->studentTuition->update([
                    'status' => 'Downpayment',
                    'semester' => $studentEnrollment->semester ?? $generalSettings?->semester,
                    'school_year' => $studentEnrollment->school_year ?: $generalSettings?->getSchoolYearString(),
                    'academic_year' => $studentEnrollment->academic_year,
                ]);
            } else {
                Log::error(
                    'StudentTuition record not found during no-receipt cashier verification.',
                    ['enrollment_id' => $studentEnrollment->id]
                );
                throw new Exception('Student tuition record not found.');
            }

            // Auto-enroll in classes
            if (
                method_exists($studentEnrollment->student, 'autoEnrollInClasses')
            ) {
                $studentEnrollment->student->autoEnrollInClasses(
                    $studentEnrollment->id
                );
            }

            // Check if student is in first academic year (academic_year = 1)
            // If so, update their account information
            if (
                $studentEnrollment->academic_year === 1 &&
                $studentEnrollment->student
            ) {
                $student = $studentEnrollment->student;

                // Try to find an account with the student's email
                if ($student->email) {
                    $account = Account::query()->where('email', $student->email)->first();

                    if ($account) {
                        // Update the account with student role and association
                        $account->update([
                            'role' => 'student',
                            'person_id' => $student->id,
                            'person_type' => Student::class,
                        ]);

                        Log::info('Updated account for first-year student (no-receipt verification)', [
                            'student_id' => $student->id,
                            'account_id' => $account->id,
                            'email' => $student->email,
                        ]);
                    } else {
                        Log::warning(
                            'No account found for first-year student (no-receipt verification)',
                            [
                                'student_id' => $student->id,
                                'email' => $student->email,
                            ]
                        );
                    }
                } else {
                    Log::warning(
                        'First-year student has no email to link to account (no-receipt verification)',
                        [
                            'student_id' => $student->id,
                        ]
                    );
                }
            }

            $pipeline = app(EnrollmentPipelineService::class);

            // Mark enrollment/student as fully enrolled once payment is verified
            $studentEnrollment->status = $pipeline->getCompletionStep()['status'];
            $studentEnrollment->remarks = $remarks; // Store the remarks
            $studentEnrollment->save(); // Save without soft deleting

            $this->syncStudentEnrolledStatus($studentEnrollment);

            // Notify Super Admins
            $superadmins = User::role('super_admin')->get();
            $assessmentUrl = route('assessment.download', [
                'record' => $studentEnrollment->id,
            ], false);

            $notificationBody = 'Successfully Enrolled '
                .$studentEnrollment->student?->last_name
                .' (NO RECEIPT - Manual Verification). '
                .'Remarks: '.$remarks
                .'. Assessment URL: '.$assessmentUrl;

            Notification::make()
                ->title(
                    'Student Enrolled (No Receipt): '
                        .$studentEnrollment->student?->last_name
                )
                ->warning() // Use warning color to indicate special case
                ->body($notificationBody)
                ->actions([
                    Action::make('download')
                        ->label('View Assessment')
                        ->button()
                        ->url($assessmentUrl, shouldOpenInNewTab: true),
                ])
                ->sendToDatabase($superadmins)
                ->send();

            DB::commit();

            $this->dispatchAssessmentNotificationAfterVerification(
                $studentEnrollment,
                'cashier_no_receipt_verification'
            );

            return true;
        } catch (Exception $exception) {
            DB::rollBack();
            Log::error('Error verifying by Cashier (no receipt): '.$exception->getMessage(), [
                'enrollment_id' => $studentEnrollment->id,
                'exception' => $exception,
            ]);
            Notification::make()
                ->danger()
                ->title('Enrollment Failed (No Receipt)')
                ->body(
                    'An error occurred during no-receipt cashier verification: '
                        .$exception->getMessage()
                )
                ->sendToDatabase(User::role('super_admin')->get())
                ->send();

            return false;
        }
    }

    /**
     * Get subject dropdown options for enrollment.
     *
     * @param  string|int|null  $semester
     */
    public function getSubjectDropdownOptions(
        ?int $courseId = null,
        ?int $studentId = null,
        $semester = null,
        ?string $schoolYear = null
    ): array {
        // If any required parameter is missing, return empty options
        if (
            $courseId === null ||
            $studentId === null ||
            $semester === null ||
            $schoolYear === null
        ) {
            return [];
        }

        // Get all subjects for the course
        $subjects = Subject::query()->where('course_id', $courseId)->get();

        // Get all subject IDs the student has already enrolled in
        $enrolledSubjectIds = SubjectEnrollment::query()->where('student_id', $studentId)
            ->pluck('subject_id')
            ->toArray();

        // Get all classes for this course, semester, and school year
        $availableClasses = Classes::query()->where('school_year', $schoolYear)
            ->where('semester', $semester)
            ->whereJsonContains('course_codes', (string) $courseId)
            ->get(['subject_code', 'subject_id']);

        // Create a map of trimmed subject codes to check for matches
        $classSubjectCodeMap = [];
        foreach ($availableClasses as $availableClass) {
            $trimmedCode = mb_trim($availableClass->subject_code);
            $classSubjectCodeMap[$trimmedCode] = true;
        }

        $options = [];
        foreach ($subjects as $subject) {
            // Skip if already enrolled
            if (in_array($subject->id, $enrolledSubjectIds)) {
                continue;
            }

            // Check if there's a class available for this subject
            // Use trimmed comparison to handle trailing spaces
            $trimmedSubjectCode = mb_trim($subject->code);
            $hasClass = isset($classSubjectCodeMap[$trimmedSubjectCode]);

            $label = $subject->code.' - '.$subject->title;
            if ($hasClass) {
                $label = '⭐ '.$label;
            }

            $options[$subject->id] = [
                'label' => $label,
                'disabled' => ! $hasClass,
            ];
        }

        return $options;
    }

    private function syncStudentEnrolledStatus(StudentEnrollment $studentEnrollment): void
    {
        if (! $studentEnrollment->student) {
            return;
        }

        StudentStatusRecord::updateOrCreate(
            [
                'student_id' => $studentEnrollment->student_id,
                'academic_year' => $studentEnrollment->school_year,
                'semester' => $studentEnrollment->semester,
            ],
            [
                'status' => StudentStatus::Enrolled->value,
            ]
        );

        $studentEnrollment->student->update([
            'status' => StudentStatus::Enrolled->value,
        ]);
    }

    private function dispatchAssessmentNotificationAfterVerification(
        StudentEnrollment $studentEnrollment,
        string $reason,
        ?string $studentEmail = null
    ): void {
        try {
            $studentEnrollment->loadMissing('student');
            $studentEmail ??= $studentEnrollment->student?->email;

            if (! $studentEmail) {
                Log::warning(
                    'Student email not found for assessment notification after verification.',
                    [
                        'enrollment_id' => $studentEnrollment->id,
                        'reason' => $reason,
                    ]
                );

                return;
            }

            $jobId = uniqid('assessment_'.$reason.'_', true);

            dispatch(new SendAssessmentNotificationJob(
                $studentEnrollment->id,
                $jobId
            ));

            Log::info('Assessment notification job dispatched after verification.', [
                'enrollment_id' => $studentEnrollment->id,
                'job_id' => $jobId,
                'student_email' => $studentEmail,
                'reason' => $reason,
            ]);
        } catch (Exception $exception) {
            Log::error('Enrollment completed, but assessment notification job failed to dispatch.', [
                'enrollment_id' => $studentEnrollment->id,
                'reason' => $reason,
                'exception' => $exception,
            ]);
        }
    }
}
