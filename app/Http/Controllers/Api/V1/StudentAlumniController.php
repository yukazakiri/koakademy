<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\EmploymentStatus;
use App\Enums\StudentStatus;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventRsvp;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentTermEnrollmentStateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class StudentAlumniController extends Controller
{
    public function updateCareer(
        Request $request,
        StudentTermEnrollmentStateService $enrollmentStateService,
    ): JsonResponse {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403);

        $student = $this->resolveStudentForUser($user);
        if (! $student instanceof Student) {
            return response()->json([
                'error' => true,
                'message' => 'Student record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $isGraduated = $student->status === StudentStatus::Graduated
            || mb_strtolower(mb_trim((string) ($student->status instanceof StudentStatus ? $student->status->value : $student->status))) === 'graduated';
        if (! $isGraduated) {
            return response()->json([
                'error' => true,
                'message' => 'Graduate career updates are only available for graduated student records.',
                'code' => 'NOT_GRADUATED',
            ], 422);
        }

        $allowedStatuses = [
            EmploymentStatus::Employed->value,
            EmploymentStatus::SelfEmployed->value,
            EmploymentStatus::Underemployed->value,
            EmploymentStatus::FurtherStudy->value,
            EmploymentStatus::Unemployed->value,
        ];

        $validated = $request->validate([
            'employment_status' => ['required', 'string', Rule::in($allowedStatuses)],
            'employer_name' => ['nullable', 'string', 'max:255'],
            'employment_date' => ['nullable', 'date', 'before_or_equal:today'],
            'employed_by_institution' => ['sometimes', 'boolean'],
        ]);

        $statusEnum = EmploymentStatus::from($validated['employment_status']);
        $isUnemployed = $statusEnum === EmploymentStatus::Unemployed;
        $canWorkAtInstitution = $statusEnum->isEmployed();

        $employerName = $isUnemployed
            ? null
            : (isset($validated['employer_name']) && mb_trim((string) $validated['employer_name']) !== ''
                ? mb_trim((string) $validated['employer_name'])
                : null);

        $employmentDate = $isUnemployed
            ? null
            : ($validated['employment_date'] ?? null);

        $employedByInstitution = $canWorkAtInstitution && (bool) ($validated['employed_by_institution'] ?? false);

        $student->forceFill([
            'employment_status' => $statusEnum,
            'employer_name' => $employerName,
            'employment_date' => $employmentDate,
            'employed_by_institution' => $employedByInstitution,
        ])->save();

        $student->refresh();
        $alumniSummary = $enrollmentStateService->buildAlumniSummary($student);

        return response()->json([
            'message' => 'Career profile updated successfully.',
            'data' => [
                'alumni' => $alumniSummary,
            ],
        ]);
    }

    public function toggleEventRsvp(Request $request, Event $event): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403);

        $isVisible = ($event->visibility === null || in_array((string) $event->visibility, ['public', 'students', 'alumni', 'all'], true))
            && in_array((string) $event->status, ['active', 'published', 'upcoming'], true);
        if (! $isVisible) {
            return response()->json([
                'error' => true,
                'message' => 'This event is not open for student or alumni RSVP.',
                'code' => 'EVENT_UNAVAILABLE',
            ], 404);
        }

        $validated = $request->validate([
            'response' => ['required', 'string', Rule::in(['attending', 'not_attending'])],
        ]);

        $responseValue = (string) $validated['response'];
        $existing = EventRsvp::query()
            ->where('event_id', $event->id)
            ->where('user_id', $user->id)
            ->first();

        if (
            $responseValue === 'attending'
            && $existing?->response !== 'attending'
            && $event->max_attendees !== null
            && ! $event->hasAvailableSpots()
        ) {
            return response()->json([
                'error' => true,
                'message' => 'This event has reached its maximum capacity.',
                'code' => 'EVENT_FULL',
            ], 422);
        }

        EventRsvp::query()->updateOrCreate(
            [
                'event_id' => $event->id,
                'user_id' => $user->id,
            ],
            [
                'response' => $responseValue,
                'guest_count' => 0,
                'responded_at' => now(),
            ],
        );

        $attendeesCount = (int) $event->attendingRsvps()->count();

        return response()->json([
            'message' => $responseValue === 'attending'
                ? 'RSVP confirmed — see you there!'
                : 'Your RSVP has been updated.',
            'data' => [
                'id' => (int) $event->id,
                'rsvp_status' => $responseValue,
                'is_attending' => $responseValue === 'attending',
                'attendees_count' => $attendeesCount,
            ],
        ]);
    }

    private function resolveStudentForUser(User $user): ?Student
    {
        $student = Student::withoutSchoolScope()
            ->where('user_id', $user->id)
            ->first();

        if ($student instanceof Student) {
            return $student;
        }

        if (filled($user->email)) {
            $normalizedEmail = mb_strtolower(mb_trim((string) $user->email));
            $query = Student::withoutSchoolScope()
                ->whereNull('user_id')
                ->whereRaw('LOWER(email) = ?', [$normalizedEmail]);

            if ($user->school_id !== null) {
                $query->where(static function ($schoolScope) use ($user): void {
                    $schoolScope->where('school_id', $user->school_id)
                        ->orWhereNull('school_id');
                });
            }

            $unclaimed = $query->first();
            if ($unclaimed instanceof Student) {
                $unclaimed->forceFill(['user_id' => $user->id])->saveQuietly();

                return $unclaimed;
            }
        }

        return null;
    }
}
