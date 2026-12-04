<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Services\GeneralSettingsService;
use App\Support\PrivateExportStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

final class StudentAssessmentController extends Controller
{
    public function download(Request $request, StudentEnrollment $enrollment): Response
    {
        $student = $this->resolveStudent($request);

        abort_unless($student instanceof Student && (int) $enrollment->student_id === (int) $student->id, 403);

        return $this->streamAssessment($enrollment);
    }

    public function downloadForTerm(Request $request, GeneralSettingsService $settings): Response
    {
        $student = $this->resolveStudent($request);
        abort_unless($student instanceof Student, 404, 'Student record not found.');

        $schoolYear = (string) $request->input('school_year', $settings->getCurrentSchoolYearString());
        $semester = (int) $request->input('semester', $settings->getCurrentSemester());

        $enrollment = StudentEnrollment::query()
            ->where('student_id', $student->id)
            ->where('school_year', $schoolYear)
            ->where('semester', $semester)
            ->latest('id')
            ->first();

        abort_unless($enrollment instanceof StudentEnrollment, 404, 'Enrollment not found for the selected term.');

        return $this->streamAssessment($enrollment);
    }

    private function streamAssessment(StudentEnrollment $enrollment): Response
    {
        $resource = $enrollment->resources()
            ->where('type', 'assessment')
            ->latest('id')
            ->first();

        abort_unless($resource !== null && is_string($resource->file_path) && $resource->file_path !== '', 404, 'Assessment form PDF is not yet available.');

        $disk = PrivateExportStorage::locate(
            $resource->file_path,
            PrivateExportStorage::candidateDisks(is_string($resource->disk) ? $resource->disk : null),
        );

        abort_unless($disk !== null, 404, 'Assessment form PDF is not yet available.');

        if ($disk === 'public' && PrivateExportStorage::relocateFromPublicDisk($resource->file_path)) {
            $disk = PrivateExportStorage::disk();
        }

        $contents = Storage::disk($disk)->get($resource->file_path);
        $mimeType = Storage::disk($disk)->mimeType($resource->file_path) ?: 'application/pdf';
        $downloadName = sprintf('Assessment_Form_%d.pdf', $enrollment->id);

        return response($contents)
            ->header('Content-Type', $mimeType)
            ->header('Content-Disposition', 'attachment; filename="'.$downloadName.'"')
            ->header('X-Content-Type-Options', 'nosniff');
    }

    private function resolveStudent(Request $request): ?Student
    {
        $user = $request->user();
        if (! $user) {
            return null;
        }

        return Student::query()
            ->where(function ($query) use ($user): void {
                $query->where('user_id', $user->id)
                    ->orWhere(function ($emailQuery) use ($user): void {
                        $emailQuery->whereNull('user_id')->where('email', $user->email);
                    });
            })
            ->first();
    }
}
