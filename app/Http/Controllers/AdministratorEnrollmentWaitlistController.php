<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Classes;
use App\Models\Course;
use App\Models\EnrollmentClassWaitlist;
use App\Models\StudentEnrollment;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\EnrollmentWaitlistService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

final class AdministratorEnrollmentWaitlistController extends Controller
{
    public function __construct(
        private readonly EnrollmentWaitlistService $waitlistService,
    ) {}

    public function index(Request $request): Response|RedirectResponse
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return redirect('/login');
        }

        Gate::authorize('viewWaitlist', StudentEnrollment::class);

        $search = mb_trim((string) $request->query('search', ''));
        $courseId = $request->filled('course_id') && $request->query('course_id') !== 'all'
            ? (int) $request->query('course_id')
            : null;

        $unassignedPage = max(1, (int) $request->query('unassigned_page', $request->query('page', 1)));
        $waitlistPage = max(1, (int) $request->query('waitlist_page', $request->query('page', 1)));
        $perPage = max(1, min(
            EnrollmentWaitlistService::MAX_PER_PAGE,
            (int) $request->query('per_page', EnrollmentWaitlistService::DEFAULT_PER_PAGE),
        ));

        $snapshot = $this->waitlistService->queueSnapshot(
            search: $search !== '' ? $search : null,
            courseId: $courseId,
            unassignedPage: $unassignedPage,
            waitlistPage: $waitlistPage,
            perPage: $perPage,
        );

        return Inertia::render('administrators/enrollments/waitlists', [
            'user' => [
                'name' => $user->name,
                'email' => $user->email,
                'avatar' => $user->getFilamentAvatarUrl(),
                'role' => $user->role?->getLabel() ?? 'Administrator',
            ],
            'term' => $snapshot['term'],
            'unassigned' => $snapshot['unassigned'],
            'unassigned_pagination' => $snapshot['unassigned_pagination'],
            'waitlists' => $snapshot['waitlists'],
            'waitlists_pagination' => $snapshot['waitlists_pagination'],
            'stats' => $snapshot['stats'],
            'courses' => Course::query()->orderBy('code')->get(['id', 'code', 'title']),
            'filters' => [
                'search' => $search,
                'course_id' => $courseId ? (string) $courseId : 'all',
            ],
            'flash' => session('flash'),
            'can_override_fifo' => $this->waitlistService->canOverrideFifo($user),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        Gate::authorize('manageWaitlist', StudentEnrollment::class);

        $validated = $request->validate([
            'subject_enrollment_id' => ['required', 'integer', 'exists:subject_enrollments,id'],
            'preferred_class_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $subjectEnrollment = SubjectEnrollment::query()->findOrFail((int) $validated['subject_enrollment_id']);

        try {
            $entry = $this->waitlistService->addToWaitlist(
                subjectEnrollment: $subjectEnrollment,
                actor: $actor,
                preferredClassId: isset($validated['preferred_class_id']) ? (int) $validated['preferred_class_id'] : null,
                notes: isset($validated['notes']) ? (string) $validated['notes'] : null,
            );
        } catch (RuntimeException $exception) {
            return back()->with('flash', ['error' => $exception->getMessage()]);
        }

        return back()->with('flash', [
            'success' => sprintf('Added student to waitlist at position #%d.', $entry->position),
        ]);
    }

    public function assign(Request $request, SubjectEnrollment $subjectEnrollment): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        Gate::authorize('manageWaitlist', StudentEnrollment::class);

        $validated = $request->validate([
            'class_id' => ['required', 'integer'],
            'force_overload' => ['boolean'],
        ]);

        $class = Classes::query()->find((int) $validated['class_id']);
        if (! $class instanceof Classes) {
            return back()->with('flash', ['error' => EnrollmentWaitlistService::INCOMPATIBLE_CLASS_MESSAGE]);
        }

        try {
            $this->waitlistService->assignClass(
                $subjectEnrollment,
                $class,
                $actor,
                (bool) ($validated['force_overload'] ?? false),
            );

            return back()->with('flash', [
                'success' => sprintf('Assigned student to Section %s (%s).', $class->section, $class->subject_code),
            ]);
        } catch (RuntimeException $exception) {
            return back()->with('flash', ['error' => $exception->getMessage()]);
        }
    }

    public function promote(Request $request, EnrollmentClassWaitlist $waitlist): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        Gate::authorize('manageWaitlist', StudentEnrollment::class);

        $validated = $request->validate([
            'class_id' => ['nullable', 'integer'],
            'force_overload' => ['boolean'],
            'fifo_override_reason' => ['nullable', 'string', 'min:5', 'max:500'],
        ]);

        if (! empty($validated['fifo_override_reason'])) {
            abort_unless($this->waitlistService->canOverrideFifo($actor), 403);
        }

        try {
            $updated = $this->waitlistService->promoteWaitlist(
                $waitlist,
                $actor,
                isset($validated['class_id']) ? (int) $validated['class_id'] : null,
                (bool) ($validated['force_overload'] ?? false),
                isset($validated['fifo_override_reason']) ? (string) $validated['fifo_override_reason'] : null,
            );

            return back()->with('flash', [
                'success' => sprintf('Promoted student from waitlist into Section %s.', $updated->promotedClass?->section ?? 'assigned'),
            ]);
        } catch (RuntimeException $exception) {
            return back()->with('flash', ['error' => $exception->getMessage()]);
        }
    }

    public function destroy(EnrollmentClassWaitlist $waitlist): RedirectResponse
    {
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);
        Gate::authorize('manageWaitlist', StudentEnrollment::class);

        $this->waitlistService->cancelWaitlist($waitlist);

        return back()->with('flash', ['success' => 'Waitlist entry cancelled.']);
    }

    public function autoAssign(Request $request): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        Gate::authorize('manageWaitlist', StudentEnrollment::class);

        $validated = $request->validate([
            'school_year' => ['nullable', 'required_with:semester', 'string', 'max:32'],
            'semester' => ['nullable', 'required_with:school_year', 'integer', 'in:1,2,3'],
            'scope' => ['nullable', Rule::in(['filtered', 'selected', 'term'])],
            'subject_enrollment_ids' => ['nullable', 'array'],
            'subject_enrollment_ids.*' => ['integer', 'exists:subject_enrollments,id'],
            'search' => ['nullable', 'string', 'max:255'],
            'course_id' => ['nullable'],
            'waitlist_when_full' => ['boolean'],
            'confirm_entire_term' => ['boolean'],
        ]);

        $search = mb_trim((string) ($validated['search'] ?? ''));
        $search = $search !== '' ? $search : null;
        $courseRaw = $validated['course_id'] ?? null;
        $courseId = $courseRaw !== null && $courseRaw !== '' && $courseRaw !== 'all' && is_numeric($courseRaw)
            ? (int) $courseRaw
            : null;
        $ids = isset($validated['subject_enrollment_ids']) && is_array($validated['subject_enrollment_ids'])
            ? array_values(array_map('intval', $validated['subject_enrollment_ids']))
            : null;
        $hasFilters = $search !== null || $courseId !== null;
        $scope = (string) ($validated['scope'] ?? ($ids !== null && $ids !== [] ? 'selected' : ($hasFilters ? 'filtered' : 'term')));

        if ($scope === 'selected' && ($ids === null || $ids === [])) {
            throw ValidationException::withMessages([
                'subject_enrollment_ids' => 'Select at least one subject enrollment for a selected-records auto-assign.',
            ]);
        }

        $isTermWide = $scope === 'term' || ($scope === 'filtered' && ! $hasFilters);

        if ($scope === 'selected') {
            $search = null;
            $courseId = null;
        } else {
            $ids = null;
            if ($scope === 'term') {
                $search = null;
                $courseId = null;
            }
        }

        if ($isTermWide && ! (bool) ($validated['confirm_entire_term'] ?? false)) {
            return back()->with('flash', [
                'error' => 'Confirm that you want to auto-assign unassigned students across the entire term.',
            ]);
        }

        if (! isset($validated['school_year'], $validated['semester'])) {
            throw ValidationException::withMessages([
                'school_year' => 'Refresh the waitlist and confirm the enrollment term before auto-assigning.',
            ]);
        }

        $term = $this->waitlistService->checkedBulkTerm((string) $validated['school_year'], (int) $validated['semester']);

        $summary = $this->waitlistService->bulkAutoAssign(
            actor: $actor,
            subjectEnrollmentIds: $scope === 'selected' ? $ids : null,
            waitlistWhenFull: (bool) ($validated['waitlist_when_full'] ?? true),
            schoolYear: $term['school_year'],
            semester: $term['semester'],
            search: $scope === 'filtered' ? $search : null,
            courseId: $scope === 'filtered' ? $courseId : null,
        );

        $message = sprintf(
            '%d assigned to open sections, %d added to waitlist, %d already waiting, %d skipped.',
            $summary['assigned_count'],
            $summary['waitlisted_count'],
            $summary['already_waiting_count'],
            $summary['skipped_count'],
        );

        return back()->with('flash', $summary['database_error']
            ? ['error' => 'Auto-assign stopped after a database error. Changes already saved: '.$message]
            : ['success' => 'Auto-assign finished: '.$message]);
    }
}
