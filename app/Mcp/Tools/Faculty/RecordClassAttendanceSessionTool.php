<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Faculty;

use App\Enums\AttendanceStatus;
use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\ClassAttendanceRecord;
use App\Models\ClassAttendanceSession;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Record or update an attendance session and per-student attendance marks (present, late, absent, excused) for a class owned by the authenticated faculty member. Requires mcp:write and an idempotency_key.')]
#[IsIdempotent]
final class RecordClassAttendanceSessionTool extends Tool
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForFaculty();
    }

    public function handle(Request $request): ResponseFactory
    {
        ['faculty' => $faculty] = $this->requireFacultyWrite($request);
        $school = $this->school(forMutation: true);

        $validated = $request->validate([
            'class_id' => ['required', 'integer', 'min:1'],
            'session_date' => ['required', 'date'],
            'topic' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_no_meeting' => ['nullable', 'boolean'],
            'no_meeting_reason' => ['nullable', 'string', 'max:500'],
            'records' => ['nullable', 'array', 'max:200'],
            'records.*.student_id' => ['required', 'integer', 'min:1'],
            'records.*.status' => ['required', 'string', Rule::in(AttendanceStatus::values())],
            'records.*.remarks' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        $class = Classes::query()
            ->withoutSchoolScope()
            ->where('school_id', $school->id)
            ->findOrFail((int) $validated['class_id']);

        $this->assertFacultyOwnsClass($faculty, $class, $school);

        $cacheKey = "mcp:faculty_attendance:{$school->id}:{$faculty->id}:{$validated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $result = DB::transaction(function () use ($class, $faculty, $validated): array {
            $session = ClassAttendanceSession::query()->firstOrNew([
                'class_id' => $class->id,
                'session_date' => $validated['session_date'],
            ]);

            if ($session->exists && $session->is_locked) {
                return ['error' => true, 'message' => 'This attendance session is locked and cannot be modified.'];
            }

            $session->fill([
                'taken_by' => (string) $faculty->id,
                'topic' => $validated['topic'] ?? $session->topic,
                'notes' => $validated['notes'] ?? $session->notes,
                'is_no_meeting' => (bool) ($validated['is_no_meeting'] ?? false),
                'no_meeting_reason' => $validated['no_meeting_reason'] ?? null,
            ]);
            $session->save();

            $enrollmentsByStudent = ClassEnrollment::query()
                ->withoutSchoolScope()
                ->where('class_id', $class->id)
                ->where('status', true)
                ->get(['id', 'student_id'])
                ->keyBy('student_id');

            $marked = 0;
            $skipped = [];
            $summary = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];

            foreach ($validated['records'] ?? [] as $entry) {
                $sid = (int) $entry['student_id'];
                /** @var ClassEnrollment|null $ce */
                $ce = $enrollmentsByStudent->get($sid);
                if (! $ce instanceof ClassEnrollment) {
                    $skipped[] = ['student_id' => $sid, 'reason' => 'Not actively enrolled in this class.'];

                    continue;
                }

                ClassAttendanceRecord::query()->updateOrCreate(
                    [
                        'class_attendance_session_id' => $session->id,
                        'student_id' => $sid,
                    ],
                    [
                        'class_enrollment_id' => $ce->id,
                        'class_id' => $class->id,
                        'status' => $entry['status'],
                        'remarks' => $entry['remarks'] ?? null,
                        'marked_by' => (string) $faculty->id,
                        'marked_at' => now(),
                    ],
                );
                $marked++;
            }

            $allRecords = $session->records()->get(['status']);
            foreach ($allRecords as $rec) {
                $val = $rec->status instanceof AttendanceStatus ? $rec->status->value : (string) $rec->status;
                if (isset($summary[$val])) {
                    $summary[$val]++;
                }
            }

            $session->forceFill(['summary' => $summary])->save();

            return [
                'success' => true,
                'replayed' => false,
                'session_id' => $session->id,
                'class_id' => $class->id,
                'session_date' => $session->session_date?->toDateString(),
                'marked_count' => $marked,
                'skipped' => $skipped,
                'summary' => $summary,
            ];
        });

        if (! ($result['error'] ?? false)) {
            Cache::put($cacheKey, $result, now()->addHours(24));
        }

        return Response::structured($result);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'class_id' => $schema->integer()->min(1)->required()->description('Assigned class ID.'),
            'session_date' => $schema->string()->required()->description('Session date (YYYY-MM-DD).'),
            'topic' => $schema->string()->max(255)->description('Optional lesson topic.'),
            'notes' => $schema->string()->max(2000)->description('Optional session notes.'),
            'is_no_meeting' => $schema->boolean()->description('Mark true if the class did not meet.'),
            'no_meeting_reason' => $schema->string()->max(500)->description('Reason if is_no_meeting is true.'),
            'records' => $schema->array()->items(
                $schema->object(fn ($s) => [
                    'student_id' => $s->integer()->min(1)->required(),
                    'status' => $s->string()->enum(['present', 'late', 'absent', 'excused'])->required(),
                    'remarks' => $s->string()->max(500),
                ])
            )->description('Attendance marks for students enrolled in this class.'),
            'idempotency_key' => $schema->string()->min(1)->max(96)->required()->description('Unique key for safe replay.'),
        ];
    }
}
