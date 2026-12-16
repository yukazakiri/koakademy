<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Student;
use Exception;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;

final class StudentTimetablePdfService
{
    public function generateTimetablePdf(Student $student, ?string $schoolYear = null, int|string|null $semester = null): string
    {
        try {
            Log::info('Starting student timetable PDF generation', [
                'student_id' => $student->id,
                'student_name' => $student->full_name,
            ]);

            $filename = $this->generateFilename($student);
            $viewData = app(StudentTimetableBuilder::class)->build($student, $schoolYear, $semester);

            Log::info('Student timetable data collected', [
                'student_id' => $student->id,
                'class_count' => $viewData['classes']->count(),
                'has_timetable_data' => ! empty($viewData['timetable']['grid']),
            ]);

            // Generate HTML
            $html = View::make('pdf.student-timetable', $viewData)->render();

            // Generate PDF using PdfGenerationService
            $pdfService = app(PdfGenerationService::class);
            $tempPath = tempnam(sys_get_temp_dir(), 'pdf_').'.pdf';
            $options = [
                'format' => 'A4',
                'landscape' => true,
                'margin_top' => 8,
                'margin_right' => 8,
                'margin_bottom' => 8,
                'margin_left' => 8,
                'print_background' => true,
            ];

            try {
                $pdfService->generatePdfFromHtml($html, $tempPath, $options);
            } catch (Exception $e) {
                Log::warning('PDF generation with options failed, using fallback', [
                    'student_id' => $student->id,
                    'error' => $e->getMessage(),
                ]);

                $pdfService->generatePdfFromHtml($html, $tempPath, $options);
            }

            $pdf = file_get_contents($tempPath);
            if (file_exists($tempPath)) {
                unlink($tempPath);
            }

            // Store PDF in default filesystem
            $path = 'pdfs/'.$filename;
            Storage::put($path, $pdf);

            Log::info('Student timetable PDF generated successfully', [
                'student_id' => $student->id,
                'filename' => $filename,
                'path' => $path,
                'pdf_size' => mb_strlen((string) $pdf),
            ]);

            return $filename;
        } catch (Exception $exception) {
            Log::error('Failed to generate student timetable PDF', [
                'student_id' => $student->id,
                'student_name' => $student->full_name ?? 'N/A',
                'error' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
            ]);

            throw $exception;
        }
    }

    public function generateFilename(Student $student): string
    {
        return 'timetable_'.$student->student_id.'_'.date('Y-m-d_H-i-s').'.pdf';
    }
}
