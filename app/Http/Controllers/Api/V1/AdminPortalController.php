<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Classes;
use App\Models\Faculty;
use App\Models\GeneralSetting;
use App\Models\HelpTicket;
use App\Models\HelpTicketReply;
use App\Models\PendingEnrollment;
use App\Models\Student;
use App\Models\StudentClearance;
use App\Models\StudentTuition;
use App\Models\User;
use App\Services\OnlineUserPresenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class AdminPortalController extends Controller
{
    public function __invoke(Request $request, OnlineUserPresenceService $presence): JsonResponse
    {
        $user = $this->requireAdmin($request);
        if (! $user instanceof User) {
            return $this->forbiddenResponse();
        }

        $general = GeneralSetting::query()->first();
        $term = trim(implode(' · ', array_filter([
            $general?->semester,
            $general?->school_year,
        ]))) ?: 'Current Academic Term';

        $activeStudents = $this->safeCount(static fn (): int => Student::query()->count());
        $activeFaculty = $this->safeCount(static fn (): int => Faculty::query()->count());
        $activeClasses = $this->safeCount(static fn (): int => Classes::query()->count());

        $collectionRate = 0;
        try {
            $totalAssessed = (float) StudentTuition::query()->sum('overall_tuition');
            $totalBalance = (float) StudentTuition::query()->sum('total_balance');
            if ($totalAssessed > 0.0) {
                $collectionRate = (int) round(max(0.0, min(100.0, (($totalAssessed - $totalBalance) / $totalAssessed) * 100.0)));
            }
        } catch (Throwable) {
            $collectionRate = 0;
        }

        // Online presence via OnlineUserPresenceService + recent last_active_at fallback
        $onlineIds = [];
        try {
            $onlineIds = $presence->onlineUserIds();
        } catch (Throwable) {
            $onlineIds = [];
        }
        try {
            if (Schema::hasColumn('users', 'last_active_at')) {
                $recentActiveIds = User::query()
                    ->where('last_active_at', '>=', now()->subMinutes(15))
                    ->pluck('id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->all();
                $onlineIds = array_values(array_unique(array_merge($onlineIds, $recentActiveIds)));
            }
        } catch (Throwable) {
            // Ignore optional column check failures.
        }
        $onlineIdLookup = array_fill_keys($onlineIds, true);

        $onlineStudents = 0;
        $onlineFaculty = 0;
        $onlineAdmins = 0;
        if ($onlineIds !== []) {
            try {
                $onlineUsers = User::query()->whereIn('id', $onlineIds)->get(['id', 'role']);
                foreach ($onlineUsers as $onlineUser) {
                    if ($onlineUser->role?->canAccessAdminPortal()) {
                        $onlineAdmins++;
                    } elseif ($onlineUser->isFaculty()) {
                        $onlineFaculty++;
                    } else {
                        $onlineStudents++;
                    }
                }
            } catch (Throwable) {
                // Keep zero breakdown on error.
            }
        }

        // Server & queue diagnostics
        $pendingJobs = $this->safeCount(static fn (): int => Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0);
        $failedJobs = $this->safeCount(static fn (): int => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0);
        $diskUsedPercent = 0;
        try {
            $totalDisk = @disk_total_space(base_path());
            $freeDisk = @disk_free_space(base_path());
            if (is_numeric($totalDisk) && $totalDisk > 0 && is_numeric($freeDisk)) {
                $diskUsedPercent = (int) round((($totalDisk - $freeDisk) / $totalDisk) * 100);
            }
        } catch (Throwable) {
            $diskUsedPercent = 0;
        }

        // 7-day activity trend for mobile dashboard chart
        $activitySeries = [];
        for ($i = 6; $i >= 0; $i--) {
            $day = now()->subDays($i);
            $count = 0;
            try {
                if (Schema::hasColumn('users', 'last_active_at')) {
                    $count = User::query()->whereDate('last_active_at', $day->toDateString())->count();
                } else {
                    $count = User::query()->whereDate('updated_at', $day->toDateString())->count();
                }
            } catch (Throwable) {
                $count = 0;
            }
            $activitySeries[] = [
                'label' => $day->format('D'),
                'value' => $count,
            ];
        }

        // Pending approvals (enrollments + clearances)
        $approvals = [];
        try {
            $pendingEnrollments = PendingEnrollment::query()->latest()->limit(10)->get();
            foreach ($pendingEnrollments as $idx => $entry) {
                $approvals[] = [
                    'id' => 'ENR-'.($entry->getKey() ?? ($idx + 1)),
                    'student_name' => trim((string) ($entry->full_name ?? $entry->student_name ?? 'Pending Applicant')),
                    'student_id' => (string) ($entry->student_id ?? $entry->reference_number ?? 'PENDING'),
                    'program' => (string) ($entry->course_code ?? $entry->program ?? 'Enrollment'),
                    'category' => 'enrollment',
                    'title' => 'Pending enrollment application',
                    'detail' => (string) ($entry->remarks ?? $entry->status ?? 'Awaiting registrar review'),
                    'submitted_at' => $entry->created_at?->diffForHumans() ?? 'Recently',
                    'urgent' => true,
                    'status' => 'pending',
                ];
            }
        } catch (Throwable) {
        }

        try {
            $clearances = StudentClearance::query()
                ->where('is_cleared', false)
                ->latest()
                ->limit(10)
                ->get();
            foreach ($clearances as $idx => $clearance) {
                $approvals[] = [
                    'id' => 'CLR-'.($clearance->getKey() ?? ($idx + 1)),
                    'student_name' => (string) ($clearance->student?->full_name ?? 'Student #'.($clearance->student_id ?? $idx + 1)),
                    'student_id' => (string) ($clearance->student?->student_id ?? $clearance->student_id ?? '—'),
                    'program' => (string) ($clearance->department ?? 'Campus Clearance'),
                    'category' => 'clearance',
                    'title' => 'Student clearance review',
                    'detail' => (string) ($clearance->remarks ?? 'Pending office sign-off'),
                    'submitted_at' => $clearance->created_at?->diffForHumans() ?? 'Recently',
                    'urgent' => false,
                    'status' => 'pending',
                ];
            }
        } catch (Throwable) {
        }

        // Managed users list
        $managedUsers = [];
        try {
            $users = User::query()->withCount('tokens')->latest('updated_at')->limit(50)->get();
            foreach ($users as $u) {
                $managedUsers[] = [
                    'id' => (string) $u->id,
                    'name' => (string) $u->name,
                    'email' => (string) $u->email,
                    'role' => (string) ($u->role?->value ?? 'user'),
                    'role_label' => (string) ($u->role?->getLabel() ?? 'User'),
                    'is_online' => isset($onlineIdLookup[(int) $u->id]),
                    'is_suspended' => $u->suspended_at !== null,
                    'last_active_at' => $u->last_active_at?->diffForHumans() ?? ($u->updated_at?->diffForHumans() ?? 'Never'),
                    'active_tokens' => (int) ($u->tokens_count ?? 0),
                ];
            }
        } catch (Throwable) {
        }

        // Help desk tickets
        $tickets = [];
        try {
            $ticketRows = HelpTicket::query()
                ->with(['user:id,name,email', 'replies.user:id,name'])
                ->latest()
                ->limit(30)
                ->get();
            foreach ($ticketRows as $ticket) {
                $tickets[] = [
                    'id' => (string) $ticket->id,
                    'subject' => (string) $ticket->subject,
                    'message' => (string) $ticket->message,
                    'type' => (string) ($ticket->type ?? 'general'),
                    'status' => (string) ($ticket->status ?? 'open'),
                    'priority' => (string) ($ticket->priority ?? 'normal'),
                    'reporter_name' => (string) ($ticket->user?->name ?? 'Campus User'),
                    'reporter_email' => (string) ($ticket->user?->email ?? ''),
                    'created_at' => $ticket->created_at?->diffForHumans() ?? 'Recently',
                    'replies' => $ticket->replies->map(static fn (HelpTicketReply $reply): array => [
                        'id' => (string) $reply->id,
                        'author' => (string) ($reply->user?->name ?? 'Support'),
                        'message' => (string) $reply->message,
                        'created_at' => $reply->created_at?->diffForHumans() ?? 'Recently',
                    ])->values()->all(),
                ];
            }
        } catch (Throwable) {
        }

        // Feature toggles (kill-switches from GeneralSetting)
        $featureToggles = [
            [
                'key' => 'online_enrollment_enabled',
                'label' => 'Online Enrollment',
                'description' => 'Allow students to submit online enrollment requests.',
                'enabled' => (bool) ($general?->online_enrollment_enabled ?? false),
            ],
            [
                'key' => 'enable_clearance_check',
                'label' => 'Clearance Gate Check',
                'description' => 'Require office clearances before exam/enrollment release.',
                'enabled' => (bool) ($general?->enable_clearance_check ?? false),
            ],
            [
                'key' => 'enable_qr_codes',
                'label' => 'Campus QR Verification',
                'description' => 'Enable Digital Campus ID & mobile connect QR codes.',
                'enabled' => (bool) ($general?->enable_qr_codes ?? true),
            ],
            [
                'key' => 'library_module_enabled',
                'label' => 'Library Module',
                'description' => 'Expose library catalog and borrowing checks.',
                'enabled' => (bool) ($general?->library_module_enabled ?? false),
            ],
        ];

        $roster = [];
        try {
            $students = Student::query()->latest()->limit(50)->get();
            foreach ($students as $student) {
                $roster[] = [
                    'student_id' => (string) ($student->student_id ?? ''),
                    'full_name' => (string) ($student->full_name ?? ''),
                    'email' => (string) ($student->email ?? ''),
                    'program' => (string) ($student->course?->code ?? $student->student_type ?? 'Student'),
                    'status' => (string) ($student->status ?? 'verified'),
                    'note' => trim(implode(' · ', array_filter([
                        $student->student_type ? (string) $student->student_type : null,
                        $student->status ? (string) $student->status : 'Active',
                    ]))),
                ];
            }
        } catch (Throwable) {
        }

        $totalUsers = $this->safeCount(static fn (): int => User::query()->count());
        $suspendedUsers = $this->safeCount(static fn (): int => User::query()->whereNotNull('suspended_at')->count());
        $openTicketsCount = collect($tickets)->filter(static fn (array $t): bool => ! in_array(strtolower($t['status']), ['resolved', 'closed'], true))->count();

        return response()->json([
            'data' => [
                'term' => $term,
                'server_health' => $failedJobs > 0 ? "$failedJobs failed queue jobs" : 'All campus services healthy',
                'admin' => [
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role?->value ?? 'admin',
                    'role_label' => $user->role?->getLabel() ?? 'Administrator',
                    'office' => $user->department?->name ?? 'Office of Administration',
                ],
                'stats' => [
                    'active_students' => $activeStudents,
                    'active_faculty' => $activeFaculty,
                    'active_classes' => $activeClasses,
                    'gate_check_ins_today' => 0,
                    'collection_rate_percent' => $collectionRate,
                    'total_users' => $totalUsers,
                    'suspended_users' => $suspendedUsers,
                    'open_tickets' => $openTicketsCount,
                ],
                'server_metrics' => [
                    'online_total' => count($onlineIds),
                    'online_students' => $onlineStudents,
                    'online_faculty' => $onlineFaculty,
                    'online_admins' => $onlineAdmins,
                    'php_version' => PHP_VERSION,
                    'laravel_version' => app()->version(),
                    'environment' => (string) config('app.env', 'production'),
                    'db_driver' => (string) config('database.default', 'mysql'),
                    'cache_driver' => (string) config('cache.default', 'file'),
                    'queue_driver' => (string) config('queue.default', 'sync'),
                    'pending_jobs' => $pendingJobs,
                    'failed_jobs' => $failedJobs,
                    'disk_used_percent' => $diskUsedPercent,
                    'memory_mb' => (int) round(memory_get_usage(true) / (1024 * 1024)),
                ],
                'activity_series' => $activitySeries,
                'approvals' => $approvals,
                'users' => $managedUsers,
                'tickets' => $tickets,
                'feature_toggles' => $featureToggles,
                'broadcasts' => [],
                'roster' => $roster,
            ],
        ]);
    }

    public function toggleSuspendUser(Request $request, User $targetUser): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse();
        }
        if ($admin->id === $targetUser->id) {
            return response()->json(['error' => true, 'message' => 'You cannot suspend your own account.'], 422);
        }

        $isSuspending = $targetUser->suspended_at === null;
        $targetUser->suspended_at = $isSuspending ? now() : null;
        $targetUser->save();

        if ($isSuspending) {
            $targetUser->tokens()->delete();
        }

        return response()->json([
            'message' => $isSuspending ? 'User suspended and active mobile tokens revoked.' : 'User account reactivated.',
            'data' => [
                'id' => (string) $targetUser->id,
                'is_suspended' => $targetUser->suspended_at !== null,
            ],
        ]);
    }

    public function revokeUserSessions(Request $request, User $targetUser): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse();
        }

        $revokedTokens = $targetUser->tokens()->delete();
        try {
            $sessionTable = (string) config('session.table', 'sessions');
            if (Schema::hasTable($sessionTable)) {
                DB::table($sessionTable)->where('user_id', $targetUser->id)->delete();
            }
        } catch (Throwable) {
        }

        return response()->json([
            'message' => "Signed out {$targetUser->name} ($revokedTokens API tokens revoked).",
            'data' => [
                'id' => (string) $targetUser->id,
                'revoked_tokens' => $revokedTokens,
            ],
        ]);
    }

    public function replyTicket(Request $request, HelpTicket $ticket): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse();
        }

        $validated = $request->validate([
            'message' => ['required', 'string', 'min:2', 'max:2000'],
        ]);

        $reply = HelpTicketReply::query()->create([
            'help_ticket_id' => $ticket->id,
            'user_id' => $admin->id,
            'message' => trim((string) $validated['message']),
        ]);

        if (strtolower((string) $ticket->status) === 'open') {
            $ticket->update(['status' => 'in_progress']);
        }

        return response()->json([
            'message' => 'Reply posted to ticket.',
            'data' => [
                'id' => (string) $reply->id,
                'author' => $admin->name,
                'message' => $reply->message,
                'created_at' => 'Just now',
                'ticket_status' => (string) $ticket->status,
            ],
        ], 201);
    }

    public function updateTicketStatus(Request $request, HelpTicket $ticket): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse();
        }

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:open,in_progress,resolved,closed'],
        ]);

        $ticket->update(['status' => $validated['status']]);

        return response()->json([
            'message' => "Ticket status updated to {$validated['status']}.",
            'data' => [
                'id' => (string) $ticket->id,
                'status' => (string) $ticket->status,
            ],
        ]);
    }

    public function updateFeatureToggle(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse();
        }

        $validated = $request->validate([
            'key' => ['required', 'string', 'in:online_enrollment_enabled,enable_clearance_check,enable_qr_codes,library_module_enabled'],
            'enabled' => ['required', 'boolean'],
        ]);

        $general = GeneralSetting::query()->first();
        if (! $general) {
            return response()->json(['error' => true, 'message' => 'General settings record not found.'], 404);
        }

        $key = (string) $validated['key'];
        $general->{$key} = (bool) $validated['enabled'];
        $general->save();

        return response()->json([
            'message' => "Updated {$key}.",
            'data' => [
                'key' => $key,
                'enabled' => (bool) $validated['enabled'],
            ],
        ]);
    }

    private function requireAdmin(Request $request): ?User
    {
        $user = $request->user();

        return ($user instanceof User && ($user->role?->canAccessAdminPortal() ?? false)) ? $user : null;
    }

    private function forbiddenResponse(): JsonResponse
    {
        return response()->json([
            'error' => true,
            'message' => 'Administrator permissions are required to access this endpoint.',
        ], 403);
    }

    /**
     * @param  callable(): int  $callback
     */
    private function safeCount(callable $callback): int
    {
        try {
            return $callback();
        } catch (Throwable) {
            return 0;
        }
    }
}
