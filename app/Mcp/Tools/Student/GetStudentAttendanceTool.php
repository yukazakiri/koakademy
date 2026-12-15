<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Student;

use App\Enums\AttendanceStatus;
use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\ClassAttendanceRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Get the authenticated student\'s own attendance counts (present, late, absent, excused) and recent attendance entries per class. Strictly self-scoped.')]
#[IsReadOnly]
final class GetStudentAttendanceTool extends Tool
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForStudent();
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireRead($request);
        if (! $user->isStudentRole()) {
            throw new AuthorizationException('This tool is restricted to students.');
        }

        $student = $this->resolveStudentForCaller($user);
        $school = $this->school();

        $validated = $request->validate([
            'class_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $query = ClassAttendanceRecord::query()
            ->where('student_id', $student->id)
            ->whereHas('class', fn ($q) => $q->withoutSchoolScope()->where('school_id', $school->id))
            ->with(['class:id,subject_code,section,school_year,semester', 'session:id,session_date,topic']);

        if (isset($validated['class_id'])) {
            $query->where('class_id', (int) $validated['class_id']);
        }

        $records = $query->latest('id')->get();
        $totals = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];
        $byClass = [];

        foreach ($records as $record) {
            $status = $record->status instanceof AttendanceStatus ? $record->status->value : (string) $record->status;
            if (isset($totals[$status])) {
                $totals[$status]++;
            }

            $cid = (int) $record->class_id;
            if (! isset($byClass[$cid])) {
                $byClass[$cid] = [
                    'class_id' => $cid,
                    'subject_code' => $record->class?->subject_code,
                    'section' => $record->class?->section,
                    'present' => 0,
                    'late' => 0,
                    'absent' => 0,
                    'excused' => 0,
                ];
            }
            if (isset($byClass[$cid][$status])) {
                $byClass[$cid][$status]++;
            }
        }

        return Response::structured([
            'student_id' => $student->id,
            'totals' => $totals,
            'by_class' => array_values($byClass),
            'recent_records' => $records->take((int) ($validated['limit'] ?? 20))->map(fn (ClassAttendanceRecord $r): array => [
                'class_id' => $r->class_id,
                'subject_code' => $r->class?->subject_code,
                'section' => $r->class?->section,
                'session_date' => $r->session?->session_date?->toDateString(),
                'topic' => $r->session?->topic,
                'status' => $r->status instanceof AttendanceStatus ? $r->status->value : (string) $r->status,
                'remarks' => $r->remarks,
            ])->values()->all(),
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'class_id' => $schema->integer()->min(1)->description('Optional class ID filter.'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Max recent records to return. Defaults to 20.'),
        ];
    }
}
