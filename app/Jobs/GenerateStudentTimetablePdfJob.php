<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Student;
use App\Models\User;
use App\Notifications\TimetablePdfFailedNotification;
use App\Notifications\TimetablePdfGeneratedNotification;
use App\Services\GeneralSettingsService;
use App\Services\PdfGenerationService;
use App\Services\StudentTimetableBuilder;
use App\Support\PrivateExportStorage;
use App\Support\StreamedStorage;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class GenerateStudentTimetablePdfJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public $timeout = 300; // 5 minutes timeout

    public $tries = 3;

    public string $schoolYear;

    public int $semester;

    private PdfGenerationService $pdfService;

    public function __construct(
        public Student $student,
        ?string $schoolYear = null,
        int|string|null $semester = null,
    ) {
        $settings = app(GeneralSettingsService::class);
        $this->schoolYear = $schoolYear ?? $settings->getCurrentSchoolYearString();
        $this->semester = $semester !== null ? (int) $semester : $settings->getCurrentSemester();
        $this->pdfService = app(PdfGenerationService::class);
        $this->onQueue('default');
    }

    public function handle(): void
    {
        try {
            Log::info('Starting student timetable PDF generation', [
                'student_id' => $this->student->id,
                'student_name' => $this->student->full_name ?? 'Unknown',
            ]);

            // Generate the PDF through the configured Laravel PDF driver.
            $filename = $this->generateTimetablePdf($this->student);

            Log::info('Student timetable PDF generated successfully', [
                'student_id' => $this->student->id,
                'filename' => $filename,
            ]);

            // Send success notifications
            $this->sendSuccessNotification($filename);

        } catch (Exception $exception) {
            Log::error('Failed to generate student timetable PDF', [
                'student_id' => $this->student->id,
                'error' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
            ]);

            // Send failure notifications
            $this->sendFailureNotification($exception->getMessage());

            throw $exception;
        }
    }

    public function failed(Throwable $throwable): void
    {
        Log::error('Student timetable PDF job failed permanently', [
            'student_id' => $this->student->id,
            'error' => $throwable->getMessage(),
            'attempts' => $this->attempts(),
        ]);

        // Send failure notification when job fails permanently
        $this->sendFailureNotification($throwable->getMessage());
    }

    /**
     * Generate timetable PDF using PdfGenerationService
     */
    private function generateTimetablePdf(Student $student): string
    {
        $viewData = app(StudentTimetableBuilder::class)->build(
            $student,
            $this->schoolYear,
            $this->semester,
        );

        // Generate filename
        $studentName = preg_replace('/[^a-zA-Z0-9]/', '_', (string) $student->full_name);
        $filename = "timetable_{$studentName}_".date('Y-m-d_H-i-s').'.pdf';

        // Use the private export disk so the file is never web-accessible
        $disk = PrivateExportStorage::disk();
        $directory = 'schedules';

        // Ensure directory exists
        Storage::disk($disk)->makeDirectory($directory);

        // Generate PDF to temporary file first
        $tempPath = tempnam(sys_get_temp_dir(), 'pdf_').'.pdf';
        $storagePath = $directory.'/'.$filename;

        try {
            $this->pdfService->generatePdfFromView('pdf.student-timetable', $viewData, $tempPath);

            // Upload to configured storage
            StreamedStorage::putFileFromPath($disk, $storagePath, $tempPath, ['visibility' => 'private']);
        } finally {
            // Clean up temporary file
            if (file_exists($tempPath)) {
                unlink($tempPath);
            }
        }

        Log::info('PDF uploaded to storage', [
            'disk' => $disk,
            'path' => $storagePath,
            'filename' => $filename,
        ]);

        return $filename;
    }

    /**
     * Send success notification to all admin users
     */
    private function sendSuccessNotification(string $filename): void
    {
        try {
            $studentName = $this->student->full_name ?? 'Unknown Student';
            $downloadUrl = route('download.timetable-pdf', ['filename' => $filename]);

            // Get all admin users
            $adminUsers = User::role(['admin', 'super_admin'])->get();

            foreach ($adminUsers as $user) {
                // Send database notification
                $user->notify(new TimetablePdfGeneratedNotification(
                    $filename,
                    $studentName,
                    $downloadUrl
                ));

                // Also send real-time Filament notification
                $notification = new TimetablePdfGeneratedNotification(
                    $filename,
                    $studentName,
                    $downloadUrl
                );
                $notification->sendFilamentNotification($user);
            }

            Log::info('Success notifications sent', [
                'filename' => $filename,
                'student_name' => $studentName,
                'admin_count' => $adminUsers->count(),
            ]);

        } catch (Exception $e) {
            Log::error('Failed to send success notification', [
                'error' => $e->getMessage(),
                'filename' => $filename,
            ]);
        }
    }

    /**
     * Send failure notification to all admin users
     */
    private function sendFailureNotification(string $errorMessage): void
    {
        try {
            $studentName = $this->student->full_name ?? 'Unknown Student';

            // Get all admin users
            $adminUsers = User::role(['admin', 'super_admin'])->get();

            foreach ($adminUsers as $user) {
                // Send database notification
                $user->notify(new TimetablePdfFailedNotification(
                    $studentName,
                    $errorMessage
                ));

                // Also send real-time Filament notification
                $notification = new TimetablePdfFailedNotification(
                    $studentName,
                    $errorMessage
                );
                $notification->sendFilamentNotification($user);
            }

            Log::info('Failure notifications sent', [
                'student_name' => $studentName,
                'error_message' => $errorMessage,
                'admin_count' => $adminUsers->count(),
            ]);

        } catch (Exception $e) {
            Log::error('Failed to send failure notification', [
                'error' => $e->getMessage(),
                'original_error' => $errorMessage,
            ]);
        }
    }
}
