<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\CredentialReleaseMethod;
use App\Enums\CredentialType;
use App\Enums\EmploymentStatus;
use App\Models\Event;
use App\Models\EventRsvp;
use App\Models\Student;
use App\Models\StudentCredentialRequest;
use App\Models\User;
use App\Services\StudentCredentialRequestService;
use App\Services\StudentTermEnrollmentStateService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class StudentServicesController extends Controller
{
    public function __construct(
        private readonly StudentCredentialRequestService $credentialService,
        private readonly StudentTermEnrollmentStateService $enrollmentStateService,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $student = $this->credentialService->resolveStudentForUser($user);
        $isGraduated = $this->credentialService->isGraduatedStudent($student);

        $credentialPayload = $student instanceof Student
            ? $this->credentialService->buildStudentPayload($student)
            : [
                'catalog' => $this->credentialService->catalogForStudent(null),
                'release_methods' => CredentialReleaseMethod::options(),
                'clearance' => [
                    'status' => 'cleared',
                    'label' => 'No student record linked',
                    'is_cleared' => true,
                    'unpaid_balance' => 0.0,
                    'unpaid_balance_formatted' => null,
                    'active_holds_count' => 0,
                    'currency' => $this->credentialService->currencySymbol(),
                ],
                'summary' => [
                    'total' => 0,
                    'open' => 0,
                    'ready_for_pickup' => 0,
                    'released' => 0,
                ],
                'requests' => [],
            ];

        $alumniSummary = $student instanceof Student && $isGraduated
            ? $this->enrollmentStateService->buildAlumniSummary($student)
            : null;

        $events = $this->credentialService->upcomingEventsForUser($user);

        $employmentStatuses = array_map(
            static fn (EmploymentStatus $status): array => [
                'value' => $status->value,
                'label' => (string) $status->getLabel(),
                'description' => $status->getDescription(),
                'is_employed' => $status->isEmployed(),
            ],
            [
                EmploymentStatus::Employed,
                EmploymentStatus::SelfEmployed,
                EmploymentStatus::Underemployed,
                EmploymentStatus::FurtherStudy,
                EmploymentStatus::Unemployed,
            ],
        );

        return Inertia::render('student/services/index', [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'avatar' => $user->avatar,
                'role' => $user->role?->value,
            ],
            'student' => $student instanceof Student ? [
                'id' => (int) $student->id,
                'student_id' => $student->student_id,
                'full_name' => (string) $student->full_name,
                'program' => $student->Course?->title ?? $student->Course?->code ?? $student->shsStrand?->name,
                'is_graduated' => $isGraduated,
            ] : null,
            'alumni' => $alumniSummary,
            'clearance' => $credentialPayload['clearance'],
            'catalog' => $credentialPayload['catalog'],
            'release_methods' => $credentialPayload['release_methods'],
            'summary' => $credentialPayload['summary'],
            'credential_requests' => $credentialPayload['requests'],
            'events' => $events,
            'employment_statuses' => $employmentStatuses,
            'initial_tab' => $request->string('tab')->toString() ?: 'credentials',
        ]);
    }

    public function storeCredentialRequest(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $student = $this->credentialService->resolveStudentForUser($user);

        if (! $student instanceof Student) {
            return redirect()->back()->with('error', 'No student record is linked to your account. Please contact the Registrar.');
        }

        $validated = $request->validate([
            'credential_type' => ['required', 'string', Rule::enum(CredentialType::class)],
            'copies' => ['nullable', 'integer', 'min:1', 'max:10'],
            'purpose' => ['required', 'string', 'min:3', 'max:255'],
            'release_method' => ['nullable', 'string', Rule::enum(CredentialReleaseMethod::class)],
            'student_notes' => ['nullable', 'string', 'max:1500'],
        ]);

        $created = $this->credentialService->submit($student, $user, $validated);

        return redirect()
            ->route('student.services.index')
            ->with('status', sprintf('Credential request %s submitted to the Office of the Registrar.', $created->reference_number));
    }

    public function cancelCredentialRequest(Request $request, int $credentialRequest): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $student = $this->credentialService->resolveStudentForUser($user);

        if (! $student instanceof Student) {
            return redirect()->back()->with('error', 'No student record is linked to your account.');
        }

        $record = StudentCredentialRequest::withoutSchoolScope()->findOrFail($credentialRequest);

        $isOwner = (int) $record->student_id === (int) $student->id
            || ($record->user_id !== null && (int) $record->user_id === (int) $user->id);
        abort_unless($isOwner, 403, 'You can only cancel your own credential requests.');

        if (! $record->status->canStudentCancel()) {
            return redirect()->back()->with('error', 'Only pending credential requests can be cancelled.');
        }

        $cancelled = $this->credentialService->cancel($record, $user);

        return redirect()
            ->route('student.services.index')
            ->with('status', sprintf('Credential request %s has been cancelled.', $cancelled->reference_number));
    }

    public function updateCareer(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $student = $this->credentialService->resolveStudentForUser($user);

        if (! $student instanceof Student || ! $this->credentialService->isGraduatedStudent($student)) {
            return redirect()->back()->with('error', 'Graduate career updates are only available for graduated student records.');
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

        $statusEnum = EmploymentStatus::from((string) $validated['employment_status']);
        $isUnemployed = $statusEnum === EmploymentStatus::Unemployed;
        $canWorkAtInstitution = $statusEnum->isEmployed();

        $student->forceFill([
            'employment_status' => $statusEnum,
            'employer_name' => $isUnemployed
                ? null
                : (filled($validated['employer_name'] ?? null) ? mb_trim((string) $validated['employer_name']) : null),
            'employment_date' => $isUnemployed ? null : ($validated['employment_date'] ?? null),
            'employed_by_institution' => $canWorkAtInstitution && (bool) ($validated['employed_by_institution'] ?? false),
        ])->save();

        return redirect()
            ->route('student.services.index', ['tab' => 'career'])
            ->with('status', 'Your graduate career & tracer profile has been updated.');
    }

    public function toggleEventRsvp(Request $request, Event $event): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $isVisible = ($event->visibility === null || in_array((string) $event->visibility, ['public', 'students', 'alumni', 'all'], true))
            && in_array((string) $event->status, ['active', 'published', 'upcoming'], true);
        if (! $isVisible) {
            return redirect()->back()->with('error', 'This event is not open for RSVP.');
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
            return redirect()->back()->with('error', 'This event has reached its maximum capacity.');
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

        return redirect()
            ->route('student.services.index', ['tab' => 'events'])
            ->with('status', $responseValue === 'attending'
                ? "RSVP confirmed for {$event->title}."
                : "Your RSVP for {$event->title} has been updated.");
    }
}
