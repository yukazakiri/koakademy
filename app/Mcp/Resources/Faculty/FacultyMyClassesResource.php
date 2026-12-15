<?php

declare(strict_types=1);

namespace App\Mcp\Resources\Faculty;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Classes;
use App\Services\GeneralSettingsService;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('faculty-my-classes')]
#[Uri('faculty://my-classes')]
#[MimeType('application/json')]
#[Description('Current-term assigned classes, schedules, and enrolled counts for the authenticated faculty member.')]
final class FacultyMyClassesResource extends Resource
{
    use AuthorizesMcpRequests;

    public function __construct(private ?GeneralSettingsService $settings = null)
    {
        $this->settings ??= app(GeneralSettingsService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForFaculty();
    }

    public function handle(Request $request): Response
    {
        ['faculty' => $faculty] = $this->requireFaculty($request);
        $school = $this->school();
        $schoolYear = $this->settings->getCurrentSchoolYearString();
        $semester = $this->settings->getCurrentSemester();

        $classes = Classes::query()
            ->withoutSchoolScope()
            ->where('school_id', $school->id)
            ->where('faculty_id', (string) $faculty->id)
            ->forAcademicPeriod($schoolYear, $semester)
            ->with(['Subject', 'Room', 'Schedule.room'])
            ->withCount(['class_enrollments as active_students_count' => fn ($q) => $q->where('status', true)])
            ->orderBy('subject_code')
            ->orderBy('section')
            ->get()
            ->map(fn (Classes $class): array => [
                'id' => $class->id,
                'subject_code' => $class->subject_code,
                'subject_title' => $class->Subject?->title ?? $class->subject_title,
                'section' => $class->section,
                'room' => $class->Room?->name,
                'enrolled_count' => (int) ($class->active_students_count ?? 0),
                'schedules' => $class->Schedule->map(fn ($s): array => [
                    'day_of_week' => $s->day_of_week,
                    'start_time' => $s->start_time?->format('H:i'),
                    'end_time' => $s->end_time?->format('H:i'),
                    'room' => $s->room?->name,
                ])->values()->all(),
            ])
            ->values()
            ->all();

        return Response::text(json_encode([
            'faculty' => [
                'id' => $faculty->id,
                'name' => $faculty->full_name,
                'faculty_id_number' => $faculty->faculty_id_number,
            ],
            'school' => ['id' => $school->id, 'name' => $school->name],
            'academic_period' => ['school_year' => $schoolYear, 'semester' => $semester],
            'classes' => $classes,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
