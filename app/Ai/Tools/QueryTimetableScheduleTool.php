<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Enums\UserRole;
use App\Models\Faculty;
use App\Models\Student;
use App\Models\User;
use App\Services\Ai\ComprehensiveScheduleService;
use App\Services\ApiIdentityService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

final class QueryTimetableScheduleTool implements Tool
{
    public function __construct(private ?ComprehensiveScheduleService $scheduleService = null)
    {
        $this->scheduleService ??= app(ComprehensiveScheduleService::class);
    }

    public function description(): Stringable|string
    {
        return 'Query detailed timetable schedules and availability for classrooms/rooms, students (own schedule for students, authorized staff for others), faculty members, or classes/subjects.';
    }

    public function handle(Request $request): Stringable|string
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return json_encode(['error' => true, 'message' => 'Authentication is required.'], JSON_PRETTY_PRINT);
        }

        $validated = $request->validate([
            'target_type' => 'nullable|string|in:auto,room,student,faculty,class',
            'identifier' => 'nullable|string|max:100',
            'class_id' => 'nullable|integer',
            'subject_code' => 'nullable|string|max:50',
            'section' => 'nullable|string|max:50',
            'day_of_week' => 'nullable|string|max:20',
            'school_year' => 'nullable|string|max:20',
            'semester' => 'nullable|integer|in:1,2,3',
            'check_availability' => 'nullable|boolean',
            'limit' => 'nullable|integer|min:1|max:50',
        ]);

        $targetType = (string) ($validated['target_type'] ?? 'auto');
        $identifier = $validated['identifier'] ?? null;

        if ($user->isStudentRole()) {
            if ($targetType === 'faculty') {
                return json_encode(['error' => true, 'denied' => true, 'message' => 'Students are not permitted to query faculty timetable schedules.'], JSON_PRETTY_PRINT);
            }

            if ($targetType === 'student' || $targetType === 'auto') {
                $own = app(ApiIdentityService::class)->studentFor($user);
                if (! $own instanceof Student) {
                    return json_encode(['error' => true, 'denied' => true, 'message' => 'No student profile is associated with your account.'], JSON_PRETTY_PRINT);
                }

                if ($targetType === 'student') {
                    if (filled($identifier) && (string) $own->id !== (string) $identifier && (string) $own->student_id !== (string) $identifier) {
                        return json_encode(['error' => true, 'denied' => true, 'message' => 'Students may only view their own timetable schedule.'], JSON_PRETTY_PRINT);
                    }
                    $identifier = (string) $own->id;
                } elseif (empty($validated['class_id']) && blank($validated['subject_code'] ?? null) && blank($validated['section'] ?? null)) {
                    $targetType = 'student';
                    $identifier = (string) $own->id;
                } else {
                    $targetType = 'class';
                }
            }
        } elseif ($user->isFaculty()) {
            if ($targetType === 'student') {
                return json_encode(['error' => true, 'denied' => true, 'message' => 'Faculty members cannot look up arbitrary student schedules via this tool.'], JSON_PRETTY_PRINT);
            }

            if ($targetType === 'faculty') {
                $ownFaculty = app(ApiIdentityService::class)->facultyFor($user);
                if (! $ownFaculty instanceof Faculty) {
                    return json_encode(['error' => true, 'denied' => true, 'message' => 'No faculty profile is associated with your account.'], JSON_PRETTY_PRINT);
                }
                $identifier = (string) ($ownFaculty->faculty_id_number ?: $ownFaculty->email);
            } elseif ($targetType === 'auto') {
                $targetType = 'class';
            }
        } elseif ($user->isMcpAdmin()) {
            $isSuper = $user->hasAnyRole(['super_admin', 'developer'])
                || in_array($user->role, [UserRole::SuperAdmin, UserRole::Developer], true);
            $canViewClasses = $isSuper
                || $user->can('ViewAny:Classes')
                || $user->can('View:Classes')
                || $user->can('ViewAny:ClassSchedule');
            $canViewRooms = $canViewClasses || $user->can('ViewAny:Room') || $user->can('View:Room');

            if ($targetType === 'room') {
                if (! $canViewRooms) {
                    return json_encode(['error' => true, 'denied' => true, 'message' => 'You are not permitted to query room schedules.'], JSON_PRETTY_PRINT);
                }
            } elseif (! $canViewClasses) {
                return json_encode(['error' => true, 'denied' => true, 'message' => 'You are not permitted to query timetable schedules.'], JSON_PRETTY_PRINT);
            }
            if ($targetType === 'student' && ! $isSuper && ! $user->can('View:Student')) {
                return json_encode(['error' => true, 'denied' => true, 'message' => 'You are not permitted to view student schedules.'], JSON_PRETTY_PRINT);
            }
            if ($targetType === 'faculty' && ! $isSuper && ! $user->can('ViewAny:Faculty') && ! $user->can('View:Faculty')) {
                return json_encode(['error' => true, 'denied' => true, 'message' => 'You are not permitted to view faculty schedules.'], JSON_PRETTY_PRINT);
            }
            if ($targetType === 'auto' && ! $isSuper && (! $user->can('View:Student') || ! $user->can('ViewAny:Faculty'))) {
                $targetType = 'class';
            }
        } else {
            return json_encode(['error' => true, 'denied' => true, 'message' => 'You are not permitted to query timetable schedules.'], JSON_PRETTY_PRINT);
        }

        $classId = isset($validated['class_id']) ? (int) $validated['class_id'] : null;
        if (! $classId && in_array($targetType, ['auto', 'class'], true) && is_numeric($identifier)) {
            $classId = (int) $identifier;
        }

        $results = $this->scheduleService->query(
            targetType: $targetType,
            identifier: $identifier,
            dayOfWeek: $validated['day_of_week'] ?? null,
            schoolYear: $validated['school_year'] ?? null,
            semester: isset($validated['semester']) ? (int) $validated['semester'] : null,
            checkAvailability: (bool) ($validated['check_availability'] ?? false),
            limit: (int) ($validated['limit'] ?? 15),
            classId: $classId,
            subjectCode: $validated['subject_code'] ?? null,
            section: $validated['section'] ?? null,
        );

        return json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'target_type' => $schema->string()
                ->enum(['auto', 'room', 'student', 'faculty', 'class'])
                ->description("Type of schedule query: 'room' for classroom schedules/availability, 'student' for student's enrolled timetable & conflicts, 'faculty' for teacher's schedule, 'class' for subject section, or 'auto'."),
            'identifier' => $schema->string()
                ->description('Name, ID, code, or number of the target.'),
            'class_id' => $schema->integer()
                ->description('Optional specific numeric class ID.'),
            'subject_code' => $schema->string()
                ->description('Optional specific subject code.'),
            'section' => $schema->string()
                ->description('Optional specific section name.'),
            'day_of_week' => $schema->string()
                ->description('Optional filter by day of week.'),
            'school_year' => $schema->string()
                ->description('Optional school year.'),
            'semester' => $schema->integer()
                ->enum([1, 2, 3])
                ->description('Optional semester (1, 2, or 3).'),
            'check_availability' => $schema->boolean()
                ->description('For room queries: compute free intervals from face-to-face class schedules within configured operating hours, reporting partial-availability caveats when hours are unconfigured or non-class reservations are untracked.'),
        ];
    }
}
