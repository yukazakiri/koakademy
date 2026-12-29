<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\Classes;
use App\Models\ClassPostSubmission;
use App\Models\Faculty;
use App\Models\FacultyDeadline;
use App\Models\User;
use App\Notifications\LmsActivityNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Dispatches a daily faculty action digest summarizing upcoming deadlines (next 72h)
 * and pending ungraded LMS submissions across each faculty member's active classes.
 */
final class SendFacultyActionDigestsCommand extends Command
{
    protected $signature = 'faculty:send-action-digests {--now= : Optional ISO/datetime override for testing}';

    protected $description = 'Send daily digest of upcoming faculty deadlines and ungraded LMS submissions';

    public function handle(): int
    {
        $nowInput = $this->option('now');
        $now = is_string($nowInput) && mb_trim($nowInput) !== ''
            ? Carbon::parse($nowInput)
            : now();
        $dateKey = $now->format('Y-m-d');

        $classes = Classes::withoutGlobalScopes()
            ->whereNotNull('faculty_id')
            ->get(['id', 'faculty_id', 'subject_code']);

        $classesByFaculty = $classes->groupBy(static fn (Classes $c): string => (string) $c->faculty_id);
        $facultyIds = $classesByFaculty->keys()->all();

        $deadlinesByFaculty = Schema::hasTable('faculty_deadlines')
            ? FacultyDeadline::query()
                ->where('is_active', true)
                ->whereNotNull('due_date')
                ->where('due_date', '>=', $now)
                ->where('due_date', '<=', $now->copy()->addHours(72))
                ->get()
                ->groupBy(static fn (FacultyDeadline $d): string => (string) ($d->faculty_id ?? ''))
            : collect();

        $allFacultyIds = array_values(array_unique(array_filter(array_merge(
            $facultyIds,
            $deadlinesByFaculty->keys()->all(),
        ))));

        if ($allFacultyIds === []) {
            $this->info('No faculty members with active classes or upcoming deadlines.');

            return self::SUCCESS;
        }

        $ungradedByClass = Schema::hasTable('class_post_submissions')
            ? ClassPostSubmission::query()
                ->join('class_posts', 'class_posts.id', '=', 'class_post_submissions.class_post_id')
                ->where('class_post_submissions.status', 'submitted')
                ->where('class_post_submissions.is_excused', false)
                ->whereNull('class_post_submissions.graded_at')
                ->selectRaw('class_posts.class_id, COUNT(*) as aggregate')
                ->groupBy('class_posts.class_id')
                ->pluck('aggregate', 'class_posts.class_id')
            : collect();

        $faculties = Faculty::withoutSchoolScope()->whereIn('id', $allFacultyIds)->get();
        $sent = 0;

        foreach ($faculties as $faculty) {
            $fid = (string) $faculty->id;
            $facClasses = $classesByFaculty->get($fid, collect());
            $ungradedCount = (int) $facClasses->sum(static fn (Classes $c): int => (int) ($ungradedByClass[$c->id] ?? 0));
            $upcomingDeadlines = $deadlinesByFaculty->get($fid, collect());
            $deadlineCount = $upcomingDeadlines->count();

            if ($ungradedCount === 0 && $deadlineCount === 0) {
                continue;
            }

            $user = $this->resolveFacultyUser($faculty);
            if (! $user instanceof User) {
                continue;
            }

            $dedupeKey = "koakademy:faculty_digest:{$dateKey}:user:{$user->id}";
            if (! Cache::add($dedupeKey, true, now()->addHours(20))) {
                continue;
            }

            $parts = [];
            if ($ungradedCount > 0) {
                $parts[] = "{$ungradedCount} ungraded submission".($ungradedCount === 1 ? '' : 's');
            }
            if ($deadlineCount > 0) {
                $parts[] = "{$deadlineCount} upcoming deadline".($deadlineCount === 1 ? '' : 's');
            }

            $user->notify(new LmsActivityNotification(
                title: 'Faculty Daily Action Digest',
                message: 'You have '.implode(' and ', $parts).' requiring attention.',
                activityType: 'faculty_action_digest',
                actionUrl: '/faculty/dashboard',
                meta: [
                    'ungraded_count' => $ungradedCount,
                    'deadline_count' => $deadlineCount,
                    'date' => $dateKey,
                ],
                channelId: 'ko_academic',
                category: 'lms',
            ));
            $sent++;
        }

        $this->info("Dispatched {$sent} faculty action digest(s).");

        return self::SUCCESS;
    }

    private function resolveFacultyUser(Faculty $faculty): ?User
    {
        $email = mb_strtolower(mb_trim((string) ($faculty->email ?? '')));
        if ($email !== '') {
            $byEmail = User::query()
                ->whereNull('suspended_at')
                ->whereRaw('LOWER(email) = ?', [$email])
                ->first();
            if ($byEmail instanceof User && $this->isEligibleFacultyUser($byEmail)) {
                return $byEmail;
            }
        }

        $excludedRoles = [
            UserRole::Student->value,
            UserRole::GraduateStudent->value,
            UserRole::ShsStudent->value,
            UserRole::User->value,
        ];

        $candidates = User::query()
            ->whereNull('suspended_at')
            ->where('record_id', (string) $faculty->id)
            ->whereNotNull('role')
            ->whereNotIn('role', $excludedRoles)
            ->get();

        $match = $this->pickBestFacultyCandidate($candidates, $faculty, $email);

        if (! $match instanceof User && filled($faculty->faculty_id_number)) {
            $idNumCandidates = User::query()
                ->whereNull('suspended_at')
                ->where('faculty_id_number', (string) $faculty->faculty_id_number)
                ->whereNotNull('role')
                ->whereNotIn('role', $excludedRoles)
                ->get();

            $match = $this->pickBestFacultyCandidate($idNumCandidates, $faculty, $email);
        }

        return $match;
    }

    private function isEligibleFacultyUser(User $user): bool
    {
        return ! $user->isStudentRole() && ($user->isFaculty() || $user->canAccessAdminPortal());
    }

    /**
     * @param  Collection<int, User>  $candidates
     */
    private function pickBestFacultyCandidate(Collection $candidates, Faculty $faculty, string $normalizedEmail): ?User
    {
        $eligible = $candidates->filter(function (User $candidate) use ($faculty, $normalizedEmail): bool {
            if (! $this->isEligibleFacultyUser($candidate)) {
                return false;
            }

            if ($faculty->school_id !== null && $candidate->school_id !== null && ! $candidate->hasAccessToOrganization((int) $faculty->school_id)) {
                return false;
            }

            if (! $candidate->isFaculty() && $normalizedEmail !== '' && mb_strtolower(mb_trim((string) $candidate->email)) !== $normalizedEmail) {
                return false;
            }

            return true;
        });

        return $eligible->first(static fn (User $u): bool => $u->isFaculty()) ?? $eligible->first();
    }
}
