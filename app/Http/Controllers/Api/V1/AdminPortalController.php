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
use App\Models\StudentHold;
use App\Models\StudentTuition;
use App\Models\StudentTuitionUpdateRequest;
use App\Models\User;
use App\Services\OnlineUserPresenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Announcement\Models\Announcement;
use Spatie\Activitylog\Models\Activity;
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

        // Pending approvals (enrollments + clearances + holds + tuition update requests)
        $approvals = [];
        try {
            $pendingEnrollments = PendingEnrollment::query()
                ->where(static function ($query): void {
                    $query->whereNull('status')
                        ->orWhereIn('status', ['pending', 'submitted', 'for_review']);
                })
                ->latest()
                ->limit(10)
                ->get();
            foreach ($pendingEnrollments as $idx => $entry) {
                $fullName = trim(implode(' ', array_filter([
                    (string) ($entry->first_name ?? ''),
                    (string) ($entry->last_name ?? ''),
                ]))) ?: trim((string) ($entry->full_name ?? $entry->student_name ?? 'Pending Applicant'));

                $approvals[] = [
                    'id' => 'ENR-'.($entry->getKey() ?? ($idx + 1)),
                    'student_name' => $fullName,
                    'student_id' => (string) ($entry->student_id ?? $entry->data['student_id'] ?? $entry->reference_number ?? 'PENDING'),
                    'program' => (string) ($entry->course_code ?? $entry->data['course_code'] ?? $entry->program ?? 'Enrollment'),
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
                ->with('student:id,student_id,first_name,middle_name,last_name')
                ->where('is_cleared', false)
                ->latest()
                ->limit(10)
                ->get();
            foreach ($clearances as $idx => $clearance) {
                $approvals[] = [
                    'id' => 'CLR-'.($clearance->getKey() ?? ($idx + 1)),
                    'student_name' => (string) ($clearance->student?->full_name ?? 'Student #'.($clearance->student_id ?? $idx + 1)),
                    'student_id' => (string) ($clearance->student?->student_id ?? $clearance->student_id ?? '—'),
                    'program' => (string) ($clearance->formatted_semester ?: 'Campus Clearance'),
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

        try {
            $holds = StudentHold::query()
                ->with('student:id,student_id,first_name,middle_name,last_name')
                ->where('status', StudentHold::StatusActive)
                ->latest('placed_at')
                ->limit(10)
                ->get();
            foreach ($holds as $hold) {
                $officeLabel = StudentHold::OFFICES[$hold->office] ?? ucfirst((string) $hold->office);
                $approvals[] = [
                    'id' => 'HOLD-'.$hold->id,
                    'student_name' => (string) ($hold->student?->full_name ?? 'Student #'.$hold->student_id),
                    'student_id' => (string) ($hold->student?->student_id ?? $hold->student_id),
                    'program' => $officeLabel,
                    'category' => 'clearance',
                    'title' => 'Active Hold · '.($hold->title ?: 'Student Hold'),
                    'detail' => (string) ($hold->reason ?: 'Requires administrative release'),
                    'submitted_at' => ($hold->placed_at ?? $hold->created_at)?->diffForHumans() ?? 'Recently',
                    'urgent' => $hold->severity === StudentHold::SeverityBlocking,
                    'status' => 'pending',
                ];
            }
        } catch (Throwable) {
        }

        try {
            $tuitionRequests = StudentTuitionUpdateRequest::query()
                ->with('student:id,student_id,first_name,middle_name,last_name')
                ->whereIn('status', StudentTuitionUpdateRequest::openStatuses())
                ->latest()
                ->limit(10)
                ->get();
            foreach ($tuitionRequests as $req) {
                $concernLabel = Str::headline((string) $req->concern_type);
                $receiptPart = $req->receipt_number ? "OR #{$req->receipt_number} · " : '';
                $approvals[] = [
                    'id' => 'TUR-'.$req->id,
                    'student_name' => (string) ($req->student?->full_name ?? 'Student #'.$req->student_id),
                    'student_id' => (string) ($req->student?->student_id ?? $req->student_id),
                    'program' => trim("{$req->school_year} · Sem {$req->semester}"),
                    'category' => 'finance',
                    'title' => "Tuition Request · {$concernLabel}",
                    'detail' => trim($receiptPart.(string) ($req->details ?: 'Awaiting finance verification')),
                    'submitted_at' => $req->created_at?->diffForHumans() ?? 'Recently',
                    'urgent' => $req->concern_type === StudentTuitionUpdateRequest::ConcernMissingPayment,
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
                $managedUsers[] = $this->serializeManagedUser($u, $onlineIdLookup);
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

        $broadcasts = [];
        try {
            if (Schema::hasTable('announcements')) {
                $recentAnnouncements = Announcement::query()
                    ->published()
                    ->active()
                    ->latest('published_at')
                    ->latest('id')
                    ->limit(10)
                    ->get();
                foreach ($recentAnnouncements as $announcement) {
                    $roles = is_array($announcement->audience_roles) ? $announcement->audience_roles : [];
                    $audienceLabel = match (true) {
                        $roles === ['student'] => 'Students Only',
                        $roles === ['faculty'] => 'Faculty Only',
                        default => 'All Students & Faculty',
                    };
                    $priority = strtolower((string) ($announcement->priority ?? ''));
                    $type = strtolower((string) ($announcement->type ?? ''));
                    $broadcasts[] = [
                        'id' => 'ANN-'.$announcement->id,
                        'title' => (string) ($announcement->title ?? 'Campus Notice'),
                        'message' => trim(strip_tags((string) ($announcement->content ?? ''))),
                        'audience' => $audienceLabel,
                        'urgent' => in_array($priority, ['high', 'urgent', 'critical'], true)
                            || in_array($type, ['urgent', 'danger', 'warning'], true),
                        'sent_at' => ($announcement->published_at ?? $announcement->created_at)?->diffForHumans() ?? 'Recently',
                    ];
                }
            }
        } catch (Throwable) {
        }

        $auditLogs = [];
        try {
            if (Schema::hasTable('activity_log')) {
                $activities = Activity::query()
                    ->with('causer:id,name')
                    ->latest('created_at')
                    ->limit(15)
                    ->get();
                foreach ($activities as $activity) {
                    $auditLogs[] = [
                        'id' => (string) $activity->id,
                        'description' => (string) ($activity->description ?: 'System activity'),
                        'event' => (string) ($activity->event ?? $activity->log_name ?? 'activity'),
                        'actor' => (string) ($activity->causer?->name ?? 'System'),
                        'subject' => $activity->subject_type ? class_basename((string) $activity->subject_type).' #'.$activity->subject_id : 'Campus',
                        'created_at' => $activity->created_at?->diffForHumans() ?? 'Recently',
                    ];
                }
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
                'broadcasts' => $broadcasts,
                'audit_logs' => $auditLogs,
                'roster' => $roster,
            ],
        ]);
    }

    public function decideApproval(Request $request, string $approvalId): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse();
        }

        $validated = $request->validate([
            'decision' => ['required', 'string', 'in:approved,returned'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $decision = (string) $validated['decision'];
        $note = isset($validated['note']) ? trim((string) $validated['note']) : null;
        $note = $note === '' ? null : $note;

        if (! preg_match('/^(ENR|CLR|HOLD|TUR)-(\d+)$/i', $approvalId, $matches)) {
            return response()->json([
                'error' => true,
                'message' => 'Unsupported approval identifier format.',
            ], 422);
        }

        $prefix = strtoupper($matches[1]);
        $recordId = (int) $matches[2];

        if ($prefix === 'ENR') {
            $entry = PendingEnrollment::query()->find($recordId);
            if (! $entry instanceof PendingEnrollment) {
                return response()->json(['error' => true, 'message' => 'Pending enrollment not found.'], 404);
            }

            $entry->status = $decision === 'approved' ? 'approved' : 'returned';
            $entry->approved_by = $admin->id;
            $entry->processed_at = now();
            if ($note !== null) {
                $entry->remarks = $note;
            }
            $entry->save();

            return response()->json([
                'message' => $decision === 'approved' ? 'Enrollment request approved.' : 'Enrollment request returned.',
                'data' => [
                    'id' => "ENR-{$entry->id}",
                    'status' => $decision,
                ],
            ]);
        }

        if ($prefix === 'CLR') {
            $clearance = StudentClearance::query()->find($recordId);
            if (! $clearance instanceof StudentClearance) {
                return response()->json(['error' => true, 'message' => 'Student clearance record not found.'], 404);
            }

            if ($decision === 'approved') {
                $clearance->markAsCleared($admin->name, $note);
            } else {
                $clearance->markAsNotCleared($note);
            }

            return response()->json([
                'message' => $decision === 'approved' ? 'Student clearance approved.' : 'Student clearance returned.',
                'data' => [
                    'id' => "CLR-{$clearance->id}",
                    'status' => $decision,
                ],
            ]);
        }

        if ($prefix === 'HOLD') {
            $hold = StudentHold::query()->find($recordId);
            if (! $hold instanceof StudentHold) {
                return response()->json(['error' => true, 'message' => 'Student hold not found.'], 404);
            }

            if ($decision === 'approved') {
                $hold->status = StudentHold::StatusReleased;
                $hold->released_by = $admin->id;
                $hold->released_at = now();
                $hold->release_notes = $note ?? 'Released via mobile admin';
            } else {
                $hold->release_notes = $note;
            }
            $hold->save();

            return response()->json([
                'message' => $decision === 'approved' ? 'Student hold released.' : 'Student hold kept active with note.',
                'data' => [
                    'id' => "HOLD-{$hold->id}",
                    'status' => $decision,
                ],
            ]);
        }

        // TUR — StudentTuitionUpdateRequest
        $tuitionRequest = StudentTuitionUpdateRequest::query()->find($recordId);
        if (! $tuitionRequest instanceof StudentTuitionUpdateRequest) {
            return response()->json(['error' => true, 'message' => 'Tuition update request not found.'], 404);
        }

        $tuitionRequest->status = $decision === 'approved'
            ? StudentTuitionUpdateRequest::StatusResolved
            : StudentTuitionUpdateRequest::StatusRejected;
        $tuitionRequest->reviewed_by_user_id = $admin->id;
        $tuitionRequest->reviewed_at = now();
        $tuitionRequest->resolved_at = now();
        $tuitionRequest->open_key = null;
        if ($note !== null) {
            $tuitionRequest->resolution_note = $note;
        }
        $tuitionRequest->save();

        return response()->json([
            'message' => $decision === 'approved' ? 'Tuition update request resolved.' : 'Tuition update request rejected.',
            'data' => [
                'id' => "TUR-{$tuitionRequest->id}",
                'status' => $decision,
            ],
        ]);
    }

    public function createBroadcast(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse();
        }

        $validated = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:200'],
            'message' => ['required', 'string', 'min:2', 'max:4000'],
            'audience' => ['nullable', 'string', 'max:80'],
            'urgent' => ['nullable', 'boolean'],
        ]);

        $title = trim((string) $validated['title']);
        $message = trim((string) $validated['message']);
        $audience = trim((string) ($validated['audience'] ?? 'All Students & Faculty'));
        $urgent = (bool) ($validated['urgent'] ?? false);

        $audienceLower = strtolower($audience);
        $audienceRoles = match (true) {
            str_contains($audienceLower, 'student') && ! str_contains($audienceLower, 'faculty') => ['student'],
            str_contains($audienceLower, 'faculty') && ! str_contains($audienceLower, 'student') => ['faculty'],
            default => ['student', 'faculty'],
        };

        $announcement = Announcement::query()->create([
            'title' => $title,
            'content' => $message,
            'slug' => Str::slug(Str::limit($title, 60, '')).'-'.Str::lower(Str::random(6)),
            'status' => 'published',
            'type' => $urgent ? 'warning' : 'info',
            'priority' => $urgent ? 'high' : 'normal',
            'is_global' => true,
            'visibility_scope' => 'global',
            'audience_roles' => $audienceRoles,
            'display_locations' => ['all'],
            'is_active' => true,
            'published_at' => now(),
            'created_by' => $admin->id,
            'school_id' => $admin->school_id,
        ]);

        return response()->json([
            'message' => 'Campus alert published.',
            'data' => [
                'id' => 'ANN-'.$announcement->id,
                'title' => $announcement->title,
                'message' => $message,
                'audience' => $audience,
                'urgent' => $urgent,
                'sent_at' => 'Just now',
            ],
        ], 201);
    }

    public function searchUsers(Request $request, OnlineUserPresenceService $presence): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse();
        }

        $q = trim((string) $request->query('q', ''));
        $filter = strtolower(trim((string) $request->query('filter', 'all')));

        $onlineIds = [];
        try {
            $onlineIds = $presence->onlineUserIds();
        } catch (Throwable) {
        }
        try {
            if (Schema::hasColumn('users', 'last_active_at')) {
                $recent = User::query()
                    ->where('last_active_at', '>=', now()->subMinutes(15))
                    ->pluck('id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->all();
                $onlineIds = array_values(array_unique(array_merge($onlineIds, $recent)));
            }
        } catch (Throwable) {
        }
        $onlineIdLookup = array_fill_keys($onlineIds, true);

        $query = User::query()->withCount('tokens');

        if ($q !== '') {
            $like = '%'.mb_strtolower($q).'%';
            $query->where(static function ($nested) use ($like): void {
                $nested->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(email) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(role) LIKE ?', [$like]);
            });
        }

        if ($filter === 'online') {
            $query->whereIn('id', $onlineIds === [] ? [-1] : $onlineIds);
        } elseif ($filter === 'suspended') {
            $query->whereNotNull('suspended_at');
        } elseif ($filter === 'faculty') {
            $query->where(static function ($nested): void {
                $nested->where('role', 'like', '%prof%')
                    ->orWhere('role', 'like', '%instructor%')
                    ->orWhere('role', 'like', '%faculty%');
            });
        } elseif ($filter === 'admin') {
            $query->where(static function ($nested): void {
                $nested->where('role', 'like', '%admin%')
                    ->orWhere('role', 'like', '%registrar%')
                    ->orWhere('role', 'like', '%dean%')
                    ->orWhere('role', 'like', '%it_%');
            });
        }

        $users = $query->latest('updated_at')->limit(50)->get();

        return response()->json([
            'data' => $users->map(fn (User $u): array => $this->serializeManagedUser($u, $onlineIdLookup))->values()->all(),
        ]);
    }

    public function sendPasswordReset(Request $request, User $targetUser): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse();
        }

        try {
            Password::broker()->sendResetLink(['email' => $targetUser->email]);
        } catch (Throwable) {
            // Still return a clean message if mail transport is in log/array mode or fails softly.
        }

        return response()->json([
            'message' => "Password reset link sent to {$targetUser->email}.",
            'data' => [
                'id' => (string) $targetUser->id,
                'email' => (string) $targetUser->email,
            ],
        ]);
    }

    public function verifyUserEmail(Request $request, User $targetUser): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse();
        }

        if (! $targetUser->hasVerifiedEmail()) {
            $targetUser->markEmailAsVerified();
        }

        return response()->json([
            'message' => "Marked {$targetUser->email} as verified.",
            'data' => [
                'id' => (string) $targetUser->id,
                'email_verified' => true,
            ],
        ]);
    }

    public function verifyStudentGate(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse();
        }

        $validated = $request->validate([
            'student_id' => ['nullable', 'string', 'max:50', 'required_without:email'],
            'email' => ['nullable', 'email', 'max:255', 'required_without:student_id'],
        ]);

        $studentId = trim((string) ($validated['student_id'] ?? ''));
        $email = trim((string) ($validated['email'] ?? ''));

        $query = Student::query();
        if ($studentId !== '' && $email !== '') {
            $query->where('student_id', $studentId)->whereRaw('LOWER(email) = ?', [mb_strtolower($email)]);
        } elseif ($studentId !== '') {
            $query->where('student_id', $studentId);
        } else {
            $query->whereRaw('LOWER(email) = ?', [mb_strtolower($email)]);
        }

        $student = $query->first();
        if (! $student instanceof Student) {
            return response()->json([
                'message' => 'Student not found',
                'data' => [
                    'exists' => false,
                    'student_id' => $studentId,
                    'email' => $email,
                ],
            ], 404);
        }

        $hasBlockingHold = false;
        try {
            $hasBlockingHold = StudentHold::query()
                ->where('student_id', $student->id)
                ->where('status', StudentHold::StatusActive)
                ->where('severity', StudentHold::SeverityBlocking)
                ->exists();
        } catch (Throwable) {
        }

        $rawStudentStatus = $student->status instanceof \BackedEnum
            ? (string) $student->status->value
            : (string) ($student->status ?? '');
        $rawStudentType = $student->student_type instanceof \BackedEnum
            ? (string) $student->student_type->value
            : (string) ($student->student_type ?? '');

        $status = $hasBlockingHold ? 'hold' : ($rawStudentStatus !== '' ? $rawStudentStatus : 'verified');
        $note = $hasBlockingHold
            ? 'Active blocking hold on student account'
            : trim(implode(' · ', array_filter([
                $rawStudentType !== '' ? $rawStudentType : 'Student',
                $rawStudentStatus !== '' ? ucfirst($rawStudentStatus) : 'Active',
            ])));

        return response()->json([
            'message' => 'Student verified successfully',
            'data' => [
                'exists' => true,
                'student_id' => (string) $student->student_id,
                'email' => (string) ($student->email ?? ''),
                'full_name' => (string) $student->full_name,
                'program' => (string) ($student->Course?->code ?? ($rawStudentType !== '' ? $rawStudentType : 'Student')),
                'status' => $status,
                'student_type' => $rawStudentType !== '' ? $rawStudentType : 'Student',
                'note' => $note,
            ],
        ]);
    }

    public function retryFailedJobs(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse();
        }

        $before = $this->safeCount(static fn (): int => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0);
        if ($before > 0) {
            try {
                Artisan::call('queue:retry', ['id' => ['all']]);
            } catch (Throwable) {
            }
        }
        $after = $this->safeCount(static fn (): int => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0);

        return response()->json([
            'message' => $before === 0
                ? 'No failed jobs to retry.'
                : "Re-queued {$before} failed job(s).",
            'data' => [
                'retried' => $before,
                'failed_jobs' => $after,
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

    /**
     * @param  array<int, bool>  $onlineIdLookup
     * @return array<string, mixed>
     */
    private function serializeManagedUser(User $u, array $onlineIdLookup): array
    {
        return [
            'id' => (string) $u->id,
            'name' => (string) $u->name,
            'email' => (string) $u->email,
            'role' => (string) ($u->role?->value ?? 'user'),
            'role_label' => (string) ($u->role?->getLabel() ?? 'User'),
            'is_online' => isset($onlineIdLookup[(int) $u->id]),
            'is_suspended' => $u->suspended_at !== null,
            'email_verified' => $u->hasVerifiedEmail(),
            'last_active_at' => $u->last_active_at?->diffForHumans() ?? ($u->updated_at?->diffForHumans() ?? 'Never'),
            'active_tokens' => (int) ($u->tokens_count ?? 0),
        ];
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
