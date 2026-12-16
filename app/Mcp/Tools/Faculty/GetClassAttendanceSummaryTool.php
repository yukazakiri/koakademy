<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Faculty;

use App\Enums\AttendanceStatus;
use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\ClassAttendanceRecord;
use App\Models\ClassAttendanceSession;
use App\Models\Classes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Get attendance session history and per-student present/late/absent/excused counts for a class owned by the authenticated faculty member.')]
#[IsReadOnly]
final class GetClassAttendanceSummaryTool extends Tool
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForFaculty();
    }

    public function handle(Request $request): ResponseFactory
    {
        ['faculty' => $faculty] = $this->requireFaculty($request);
        $school = $this->school();

        $validated = $request->validate([
            'class_id' => ['required', 'integer', 'min:1'],
            'limit_sessions' => ['nullable', 'integer', 'min:1', 'max:30'],
        ]);

        $class = Classes::query()
            ->withoutSchoolScope()
            ->where('school_id', $school->id)
            ->findOrFail((int) $validated['class_id']);

        $this->assertFacultyOwnsClass($faculty, $class, $school);

        $sessions = ClassAttendanceSession::query()
            ->where('class_id', $class->id)
            ->latestFirst()
            ->limit((int) ($validated['limit_sessions'] ?? 15))
            ->get();

        $totalSessions = ClassAttendanceSession::query()->where('class_id', $class->id)->count();

        $records = ClassAttendanceRecord::query()
            ->where('class_id', $class->id)
            ->with(['student' => fn ($q) => $q->withoutSchoolScope()->select('id', 'student_id', 'first_name', 'middle_name', 'last_name', 'suffix')])
            ->get();

        $byStudent = [];
        foreach ($records as $record) {
            $sid = (int) $record->student_id;
            if (! isset($byStudent[$sid])) {
                $byStudent[$sid] = [
                    'student_id' => $sid,
                    'student_number' => $record->student?->student_id !== null ? (string) $record->student->student_id : null,
                    'name' => $record->student?->full_name ?? "Student #{$sid}",
                    'present' => 0,
                    'late' => 0,
                    'absent' => 0,
                    'excused' => 0,
                ];
            }

            $status = $record->status instanceof AttendanceStatus ? $record->status->value : (string) $record->status;
            if (isset($byStudent[$sid][$status])) {
                $byStudent[$sid][$status]++;
            }
        }

        usort($byStudent, static fn (array $a, array $b): int => $b['absent'] <=> $a['absent'] ?: $b['late'] <=> $a['late']);

        return Response::structured([
            'class' => [
                'id' => $class->id,
                'subject_code' => $class->subject_code,
                'section' => $class->section,
            ],
            'total_sessions' => $totalSessions,
            'recent_sessions' => $sessions->map(fn (ClassAttendanceSession $s): array => [
                'id' => $s->id,
                'session_date' => $s->session_date?->toDateString(),
                'topic' => $s->topic,
                'is_locked' => (bool) $s->is_locked,
                'is_no_meeting' => (bool) $s->is_no_meeting,
                'summary' => $s->summary,
            ])->values()->all(),
            'student_totals' => array_values($byStudent),
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'class_id' => $schema->integer()->min(1)->required()->description('Assigned class ID.'),
            'limit_sessions' => $schema->integer()->min(1)->max(30)->description('Recent sessions to include. Defaults to 15.'),
        ];
    }
}
