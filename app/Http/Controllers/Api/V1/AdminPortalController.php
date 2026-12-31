<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Finance\RecordFinancePayment;
use App\Http\Controllers\Controller;
use App\Models\CampusGateLog;
use App\Models\Classes;
use App\Models\Course;
use App\Models\Department;
use App\Models\Event;
use App\Models\Faculty;
use App\Models\GeneralSetting;
use App\Models\HelpTicket;
use App\Models\HelpTicketReply;
use App\Models\PendingEnrollment;
use App\Models\Room;
use App\Models\Student;
use App\Models\StudentClearance;
use App\Models\StudentDocumentRecord;
use App\Models\StudentEnrollment;
use App\Models\StudentHold;
use App\Models\StudentTransaction;
use App\Models\StudentTuition;
use App\Models\StudentTuitionUpdateRequest;
use App\Models\StudentTuitionUpdateRequestReceipt;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\AdministratorUserAccessService;
use App\Services\Auth\PendingMfaChallengeService;
use App\Services\ClassGradeReleaseStatusService;
use App\Services\EnrollmentBillingService;
use App\Services\EnrollmentPipelineService;
use App\Services\GradeReleaseNotificationService;
use App\Services\GradeReleaseService;
use App\Services\OnlineUserPresenceService;
use App\Services\StudentTuitionUpdateRequestService;
use BackedEnum;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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

        $canViewFinance = $this->hasFinanceAuthority($user) || $user->can('view_tuition_fees');
        $canFinance = $this->hasFinanceAuthority($user);
        $canEnrollment = $this->hasAcademicOrRegistrarAuthority($user);
        $canDocument = $canEnrollment;
        $canClearance = $this->hasClearanceOrHoldAuthority($user);
        $canTickets = $this->hasTicketAuthority($user);
        $canUsers = $this->hasUserManagementAuthority($user);
        $canStudents = $this->hasStudentDirectoryAuthority($user);
        $canAuditLogs = $this->hasSystemAdminAuthority($user)
            || $user->role === UserRole::ITSupport
            || $canEnrollment
            || $canFinance;

        $general = GeneralSetting::query()->first();
        $term = mb_trim(implode(' · ', array_filter([
            $general?->semester,
            $general?->school_year,
        ]))) ?: 'Current Academic Term';

        $activeStudents = $this->safeCount(static fn (): int => Student::query()->count());
        $activeFaculty = $this->safeCount(static fn (): int => Faculty::query()->count());
        $activeClasses = $this->safeCount(static fn (): int => Classes::query()->count());

        $collectionRate = 0;
        $totalAssessed = 0.0;
        $totalBalance = 0.0;
        if ($canViewFinance) {
            try {
                $totalAssessed = (float) StudentTuition::query()->sum('overall_tuition');
                $totalBalance = (float) StudentTuition::query()->sum('total_balance');
                if ($totalAssessed > 0.0) {
                    $collectionRate = (int) round(max(0.0, min(100.0, (($totalAssessed - $totalBalance) / $totalAssessed) * 100.0)));
                }
            } catch (Throwable) {
                $collectionRate = 0;
            }
        }
        $totalCollected = max(0.0, $totalAssessed - $totalBalance);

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
        $livePresence = $presence->liveBreakdown();
        $onlineIds = array_values(array_unique(array_merge($onlineIds, $livePresence['all_ids'])));
        $onlineIdLookup = array_fill_keys($onlineIds, true);
        $livePresenceSnapshot = $presence->livePresenceSnapshot();
        $platformUsage7d = $presence->popularitySummary(7);
        $platformUsage30d = $presence->popularitySummary(30);

        $onlineStudents = (int) $livePresenceSnapshot['online_students'];
        $onlineFaculty = (int) $livePresenceSnapshot['online_faculty'];
        $onlineAdmins = (int) $livePresenceSnapshot['online_admins'];
        if (count($onlineIds) > count($livePresence['all_ids'])) {
            $onlineStudents = 0;
            $onlineFaculty = 0;
            $onlineAdmins = 0;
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

        // 7-day activity trend for mobile dashboard chart (single range query instead of 7 whereDate queries)
        $activitySeries = [];
        $sevenDaysStart = now()->subDays(6)->startOfDay();
        $activityByDate = [];
        try {
            $activityCol = Schema::hasColumn('users', 'last_active_at') ? 'last_active_at' : 'updated_at';
            User::query()
                ->where($activityCol, '>=', $sevenDaysStart)
                ->pluck($activityCol)
                ->each(static function (mixed $timestamp) use (&$activityByDate): void {
                    if ($timestamp === null) {
                        return;
                    }
                    $dateKey = mb_substr((string) $timestamp, 0, 10);
                    $activityByDate[$dateKey] = ($activityByDate[$dateKey] ?? 0) + 1;
                });
        } catch (Throwable) {
            $activityByDate = [];
        }
        for ($i = 6; $i >= 0; $i--) {
            $day = now()->subDays($i);
            $activitySeries[] = [
                'label' => $day->format('D'),
                'value' => (int) ($activityByDate[$day->toDateString()] ?? 0),
            ];
        }

        // Pending approvals (enrollments + clearances + holds + tuition update requests)
        $approvals = [];
        if ($canEnrollment) {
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
                    $fullName = mb_trim(implode(' ', array_filter([
                        (string) ($entry->first_name ?? ''),
                        (string) ($entry->last_name ?? ''),
                    ]))) ?: mb_trim((string) ($entry->full_name ?? $entry->student_name ?? 'Pending Applicant'));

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
        }

        if ($canClearance) {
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
                    ->when(! $canFinance, static fn ($q) => $q->whereNotIn('office', ['accounting', 'finance', 'bursar', 'cashier']))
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
        }

        if ($canFinance) {
            try {
                $billing = app(EnrollmentBillingService::class);
                $tuitionRequests = StudentTuitionUpdateRequest::query()
                    ->with([
                        'student:id,student_id,first_name,middle_name,last_name',
                        'tuition',
                        'receipts',
                        'reviewer:id,name',
                    ])
                    ->whereIn('status', StudentTuitionUpdateRequest::openStatuses())
                    ->latest()
                    ->limit(15)
                    ->get();
                foreach ($tuitionRequests as $req) {
                    $concernLabel = Str::headline((string) $req->concern_type);
                    $receiptPart = $req->receipt_number ? "OR #{$req->receipt_number} · " : '';
                    $tuition = $req->tuition;
                    if (! $tuition instanceof StudentTuition && $req->student_id) {
                        $tuition = StudentTuition::query()
                            ->where('student_id', $req->student_id)
                            ->where('school_year', $req->school_year)
                            ->where('semester', (int) $req->semester)
                            ->latest('id')
                            ->first();
                    }
                    $overallTuition = $tuition instanceof StudentTuition
                        ? (float) ($tuition->overall_tuition > 0 ? $tuition->overall_tuition : $tuition->total_tuition)
                        : null;
                    $paidBefore = $tuition instanceof StudentTuition ? $billing->totalPaid($tuition) : null;
                    $balanceBefore = $tuition instanceof StudentTuition ? $billing->balanceDue($tuition) : null;

                    $approvals[] = [
                        'id' => 'TUR-'.$req->id,
                        'student_name' => (string) ($req->student?->full_name ?? 'Student #'.$req->student_id),
                        'student_id' => (string) ($req->student?->student_id ?? $req->student_id),
                        'program' => mb_trim("{$req->school_year} · Sem {$req->semester}"),
                        'category' => 'finance',
                        'title' => "Tuition Request · {$concernLabel}",
                        'detail' => mb_trim($receiptPart.(string) ($req->details ?: 'Awaiting finance verification')),
                        'submitted_at' => $req->created_at?->diffForHumans() ?? 'Recently',
                        'urgent' => $req->concern_type === StudentTuitionUpdateRequest::ConcernMissingPayment,
                        'status' => 'pending',
                        'tuition_request' => [
                            'id' => (int) $req->id,
                            'concern_type' => (string) $req->concern_type,
                            'amount' => $req->amount !== null ? (float) $req->amount : null,
                            'receipt_number' => $req->receipt_number,
                            'school_year' => (string) $req->school_year,
                            'semester' => (int) $req->semester,
                            'request_status' => (string) $req->status,
                            'reviewer_name' => $req->reviewer?->name,
                            'overall_tuition' => $overallTuition,
                            'paid_before' => $paidBefore,
                            'balance_before' => $balanceBefore,
                            'receipts' => $req->receipts->map(static fn (StudentTuitionUpdateRequestReceipt $r): array => [
                                'id' => (int) $r->id,
                                'receipt_number' => (string) $r->receipt_number,
                                'amount' => $r->amount !== null ? (float) $r->amount : null,
                                'file_name' => $r->file_name,
                                'mime_type' => $r->mime_type,
                                'image_url' => filled($r->image_path)
                                    ? route('api.v1.student.tuition-update-requests.receipts.show', ['receipt' => $r->id])
                                    : null,
                            ])->values()->all(),
                        ],
                    ];
                }
            } catch (Throwable) {
            }
        }

        if ($canDocument) {
            try {
                if (Schema::hasTable('student_document_records')) {
                    $pendingDocs = StudentDocumentRecord::query()
                        ->with('student:id,student_id,first_name,middle_name,last_name')
                        ->where('status', StudentDocumentRecord::StatusPendingReview)
                        ->latest('updated_at')
                        ->limit(15)
                        ->get();
                    foreach ($pendingDocs as $doc) {
                        $docLabel = Str::headline((string) $doc->document_key);
                        $approvals[] = [
                            'id' => 'DOC-'.$doc->id,
                            'student_name' => (string) ($doc->student?->full_name ?? 'Student #'.$doc->student_id),
                            'student_id' => (string) ($doc->student?->student_id ?? $doc->student_id),
                            'program' => 'Registrar Documents',
                            'category' => 'document',
                            'title' => "Document Verification · {$docLabel}",
                            'detail' => (string) ($doc->file_name ?: 'Uploaded student document awaiting verification'),
                            'submitted_at' => ($doc->uploaded_at ?? $doc->updated_at)?->diffForHumans() ?? 'Recently',
                            'urgent' => false,
                            'status' => 'pending',
                        ];
                    }
                }
            } catch (Throwable) {
            }
        }

        // Managed users list
        $managedUsers = [];
        if ($canUsers) {
            try {
                $users = User::query()->with(['departmentRelation:id,code,name'])->withCount('tokens')->latest('updated_at')->limit(50)->get();
                foreach ($users as $u) {
                    $managedUsers[] = $this->serializeManagedUser($u, $onlineIdLookup, $user);
                }
            } catch (Throwable) {
            }
        }

        // Help desk tickets
        $tickets = [];
        if ($canTickets) {
            try {
                $ticketRows = HelpTicket::query()
                    ->with(['user:id,name,email', 'replies.user:id,name'])
                    ->latest()
                    ->limit(30)
                    ->get();
                foreach ($ticketRows as $ticket) {
                    $tickets[] = $this->serializeTicket($ticket);
                }
            } catch (Throwable) {
            }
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
            [
                'key' => 'inventory_module_enabled',
                'label' => 'Inventory Module',
                'description' => 'Enable campus stock tracking and equipment borrowing.',
                'enabled' => (bool) ($general?->inventory_module_enabled ?? false),
            ],
            [
                'key' => 'school_portal_maintenance',
                'label' => 'Portal Maintenance Mode',
                'description' => 'Temporarily pause student & faculty portal access.',
                'enabled' => (bool) ($general?->school_portal_maintenance ?? false),
            ],
        ];

        $roster = [];
        if ($canStudents) {
            try {
                $students = Student::query()->with('course:id,code')->latest()->limit(50)->get();
                foreach ($students as $student) {
                    $roster[] = [
                        'student_id' => (string) ($student->student_id ?? ''),
                        'full_name' => (string) ($student->full_name ?? ''),
                        'email' => (string) ($student->email ?? ''),
                        'program' => (string) ($student->course?->code ?? $student->student_type ?? 'Student'),
                        'status' => (string) ($student->status ?? 'verified'),
                        'note' => mb_trim(implode(' · ', array_filter([
                            $student->student_type ? (string) $student->student_type : null,
                            $student->status ? (string) $student->status : 'Active',
                        ]))),
                    ];
                }
            } catch (Throwable) {
            }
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
                    $priority = mb_strtolower((string) ($announcement->priority ?? ''));
                    $type = mb_strtolower((string) ($announcement->type ?? ''));
                    $broadcasts[] = [
                        'id' => 'ANN-'.$announcement->id,
                        'title' => (string) ($announcement->title ?? 'Campus Notice'),
                        'message' => mb_trim(strip_tags((string) ($announcement->content ?? ''))),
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
        if ($canAuditLogs) {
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
        }

        $rooms = [];
        try {
            if (Schema::hasTable('rooms')) {
                $roomRows = Room::query()
                    ->withCount('classes')
                    ->orderBy('name')
                    ->limit(25)
                    ->get();
                foreach ($roomRows as $room) {
                    $rooms[] = [
                        'id' => (string) $room->id,
                        'name' => (string) ($room->name ?? 'Room'),
                        'building' => (string) ($room->building ?? 'Main Campus'),
                        'type' => (string) ($room->type ?? 'Classroom'),
                        'capacity' => (int) ($room->capacity ?? 0),
                        'is_active' => (bool) ($room->is_active ?? true),
                        'classes_count' => (int) ($room->classes_count ?? 0),
                    ];
                }
            }
        } catch (Throwable) {
        }

        $upcomingEvents = [];
        try {
            if (Schema::hasTable('events')) {
                $eventRows = Event::query()
                    ->withCount('attendingRsvps')
                    ->where(static function ($q): void {
                        $q->whereNull('start_datetime')
                            ->orWhere('start_datetime', '>=', now()->startOfDay());
                    })
                    ->orderBy('start_datetime')
                    ->limit(10)
                    ->get();
                foreach ($eventRows as $ev) {
                    $start = $ev->start_datetime;
                    $upcomingEvents[] = [
                        'id' => (string) $ev->id,
                        'title' => (string) ($ev->title ?? 'Campus Event'),
                        'category' => (string) ($ev->category ?? $ev->type ?? 'Campus'),
                        'location' => (string) ($ev->location ?? 'TBA'),
                        'starts_at' => $start ? $start->format('M j · g:i A') : 'Schedule TBA',
                        'day_badge' => $start ? $start->format('d') : '--',
                        'month_badge' => $start ? mb_strtoupper($start->format('M')) : 'TBA',
                        'rsvp_count' => (int) ($ev->attending_rsvps_count ?? 0),
                        'max_attendees' => (int) ($ev->max_attendees ?? 0),
                    ];
                }
            }
        } catch (Throwable) {
        }

        $openTuitionRequestsCount = $canViewFinance
            ? $this->safeCount(static fn (): int => StudentTuitionUpdateRequest::query()->whereIn('status', StudentTuitionUpdateRequest::openStatuses())->count())
            : 0;
        $activeHoldsCount = $canClearance
            ? $this->safeCount(static fn (): int => StudentHold::query()
                ->where('status', StudentHold::StatusActive)
                ->when(! $canFinance, static fn ($q) => $q->whereNotIn('office', ['accounting', 'finance', 'bursar', 'cashier']))
                ->count())
            : 0;
        $activeRoomsCount = collect($rooms)->where('is_active', true)->count();
        $pendingDocumentsCount = $canDocument
            ? $this->safeCount(static fn (): int => Schema::hasTable('student_document_records')
                ? StudentDocumentRecord::query()->where('status', StudentDocumentRecord::StatusPendingReview)->count()
                : 0)
            : 0;
        $departmentsCount = $this->safeCount(static fn (): int => Department::query()->count());
        $coursesCount = $this->safeCount(static fn (): int => Course::query()->count());
        $pendingApplicantsCount = $canEnrollment
            ? $this->safeCount(static fn (): int => PendingEnrollment::query()->where(static function ($q): void {
                $q->whereNull('status')->orWhereIn('status', ['pending', 'submitted', 'for_review']);
            })->count())
            : 0;
        $enrolledCount = $this->safeCount(static fn (): int => StudentEnrollment::query()->count());

        // Pulse Analytics: 7-day revenue trend (single range query instead of 7 whereDate queries)
        $revenueSeries = [];
        $collectedToday = 0.0;
        if ($canViewFinance) {
            $revenueByDate = [];
            try {
                StudentTransaction::query()
                    ->where('created_at', '>=', $sevenDaysStart)
                    ->get(['amount', 'created_at'])
                    ->each(static function (StudentTransaction $tx) use (&$revenueByDate): void {
                        if ($tx->created_at === null) {
                            return;
                        }
                        $dateKey = $tx->created_at->toDateString();
                        $revenueByDate[$dateKey] = ($revenueByDate[$dateKey] ?? 0.0) + (float) ($tx->amount ?? 0);
                    });
            } catch (Throwable) {
                $revenueByDate = [];
            }
            for ($i = 6; $i >= 0; $i--) {
                $day = now()->subDays($i);
                $revenueSeries[] = [
                    'label' => $day->format('D'),
                    'value' => round((float) ($revenueByDate[$day->toDateString()] ?? 0.0), 2),
                ];
            }
            $collectedToday = $revenueSeries !== [] ? (float) end($revenueSeries)['value'] : 0.0;
        }

        $programDistribution = [];
        try {
            $topCourses = Course::query()
                ->withCount('students')
                ->orderByDesc('students_count')
                ->limit(5)
                ->get();
            $totalForDist = max(1, (int) $topCourses->sum('students_count'));
            foreach ($topCourses as $course) {
                $cnt = (int) ($course->students_count ?? 0);
                if ($cnt <= 0 && count($programDistribution) >= 3) {
                    continue;
                }
                $programDistribution[] = [
                    'code' => (string) ($course->code ?: 'PROG'),
                    'title' => (string) ($course->title ?: $course->code),
                    'count' => $cnt,
                    'percent' => (int) round(($cnt / $totalForDist) * 100),
                ];
            }
        } catch (Throwable) {
        }

        $fullyPaidStudents = 0;
        $partialStudents = 0;
        $unpaidStudents = 0;
        if ($canViewFinance) {
            try {
                $fullyPaidStudents = (int) StudentTuition::query()->where('total_balance', '<=', 0)->count();
                $partialStudents = (int) StudentTuition::query()->where('total_balance', '>', 0)->where('paid', '>', 0)->count();
                $unpaidStudents = (int) StudentTuition::query()->where('total_balance', '>', 0)->where(static function ($q): void {
                    $q->whereNull('paid')->orWhere('paid', '<=', 0);
                })->count();
            } catch (Throwable) {
            }
        }

        // Payment channels mix (last 30 days or all transactions)
        $paymentMethods = [];
        if ($canViewFinance) {
            try {
                $methodTotals = [];
                $methodCounts = [];
                $txRows = StudentTransaction::query()
                    ->with('transaction:id,payment_method')
                    ->latest('id')
                    ->limit(400)
                    ->get();
                foreach ($txRows as $txRow) {
                    $rawMethod = $txRow->transaction?->payment_method;
                    $label = $rawMethod instanceof BackedEnum
                        ? Str::headline((string) $rawMethod->value)
                        : (filled($rawMethod) ? Str::headline((string) $rawMethod) : 'Cash');
                    $amt = (float) ($txRow->amount ?? 0.0);
                    if ($amt <= 0) {
                        continue;
                    }
                    $methodTotals[$label] = ($methodTotals[$label] ?? 0.0) + $amt;
                    $methodCounts[$label] = ($methodCounts[$label] ?? 0) + 1;
                }
                arsort($methodTotals);
                $grandTotal = max(0.01, array_sum($methodTotals));
                foreach (array_slice($methodTotals, 0, 5, true) as $label => $amt) {
                    $paymentMethods[] = [
                        'label' => $label,
                        'amount' => round($amt, 2),
                        'count' => (int) ($methodCounts[$label] ?? 0),
                        'percent' => (int) round(($amt / $grandTotal) * 100),
                    ];
                }
            } catch (Throwable) {
            }
        }

        // Student distribution by year level
        $yearLevels = [];
        try {
            $yearColumn = Schema::hasColumn('students', 'academic_year') ? 'academic_year' : null;
            if ($yearColumn !== null) {
                $grouped = Student::query()
                    ->selectRaw("{$yearColumn} as yr, COUNT(*) as cnt")
                    ->groupBy($yearColumn)
                    ->orderBy($yearColumn)
                    ->get();
                $yearTotal = max(1, (int) $grouped->sum('cnt'));
                foreach ($grouped as $row) {
                    $cnt = (int) ($row->cnt ?? 0);
                    if ($cnt <= 0) {
                        continue;
                    }
                    $yrInt = (int) ($row->yr ?? 0);
                    $yrLabel = match ($yrInt) {
                        1 => '1st Yr',
                        2 => '2nd Yr',
                        3 => '3rd Yr',
                        4 => '4th Yr',
                        5 => '5th Yr',
                        11 => 'Grade 11',
                        12 => 'Grade 12',
                        default => $yrInt > 0 ? "Year {$yrInt}" : 'Other',
                    };
                    $yearLevels[] = [
                        'label' => $yrLabel,
                        'count' => $cnt,
                        'percent' => (int) round(($cnt / $yearTotal) * 100),
                    ];
                }
            }
        } catch (Throwable) {
        }

        // Weekly schedule load by day (Mon–Sat) & room/class utilization
        $scheduleLoad = [];
        $roomUtilization = [
            'active_rooms' => $activeRoomsCount,
            'total_rooms' => count($rooms),
            'scheduled_rooms' => collect($rooms)->where('classes_count', '>', 0)->count(),
            'avg_fill_percent' => 0,
            'full_classes_count' => 0,
            'total_classes' => $activeClasses,
        ];
        try {
            $daysOrder = ['Mon' => 'monday', 'Tue' => 'tuesday', 'Wed' => 'wednesday', 'Thu' => 'thursday', 'Fri' => 'friday', 'Sat' => 'saturday'];
            $dayCounts = array_fill_keys(array_keys($daysOrder), 0);
            $dayRooms = array_fill_keys(array_keys($daysOrder), []);
            if (Schema::hasTable('schedule')) {
                $schedRows = \App\Models\Schedule::query()
                    ->select(['day_of_week', 'room_id'])
                    ->limit(1500)
                    ->get();
                foreach ($schedRows as $sr) {
                    $rawDay = mb_strtolower(mb_trim((string) ($sr->day_of_week ?? '')));
                    foreach ($daysOrder as $short => $full) {
                        if ($rawDay === $full || str_starts_with($rawDay, mb_strtolower($short))) {
                            $dayCounts[$short]++;
                            if ($sr->room_id) {
                                $dayRooms[$short][(int) $sr->room_id] = true;
                            }
                            break;
                        }
                    }
                }
            }
            foreach (array_keys($daysOrder) as $short) {
                $scheduleLoad[] = [
                    'day' => $short,
                    'classes_count' => $dayCounts[$short],
                    'rooms_used' => count($dayRooms[$short]),
                ];
            }

            $clsSample = Classes::query()
                ->withCount('class_enrollments')
                ->limit(250)
                ->get();
            if ($clsSample->isNotEmpty()) {
                $fillSum = 0.0;
                $fillCount = 0;
                $fullCount = 0;
                foreach ($clsSample as $cRow) {
                    $cap = max(1, (int) ($cRow->maximum_slots ?? 40));
                    $enr = (int) ($cRow->class_enrollments_count ?? 0);
                    $pct = min(100.0, ($enr / $cap) * 100.0);
                    $fillSum += $pct;
                    $fillCount++;
                    if ($pct >= 90.0) {
                        $fullCount++;
                    }
                }
                $roomUtilization['avg_fill_percent'] = $fillCount > 0 ? (int) round($fillSum / $fillCount) : 0;
                $roomUtilization['full_classes_count'] = $fullCount;
            }
        } catch (Throwable) {
        }

        $semesterInt = (int) ($general?->semester ?? 1);
        $semesterLabel = match ($semesterInt) {
            1 => '1st Semester',
            2 => '2nd Semester',
            3 => 'Summer Term',
            default => "Semester {$semesterInt}",
        };
        $schoolYear = (string) ($general?->school_year ?? mb_trim(implode('–', array_filter([
            $general?->school_starting_date ? date('Y', strtotime((string) $general->school_starting_date)) : null,
            $general?->school_ending_date ? date('Y', strtotime((string) $general->school_ending_date)) : null,
        ]))) ?: now()->format('Y').'–'.now()->addYear()->format('Y'));

        $totalUsers = $this->safeCount(static fn (): int => User::query()->count());
        $suspendedUsers = $this->safeCount(static fn (): int => User::query()->whereNotNull('suspended_at')->count());
        $openTicketsCount = collect($tickets)->filter(static fn (array $t): bool => ! in_array(mb_strtolower($t['status']), ['resolved', 'closed'], true))->count();

        $gateCheckInsToday = $this->safeCount(static fn (): int => Schema::hasTable('campus_gate_logs')
            ? CampusGateLog::query()->whereDate('scanned_at', today())->count()
            : 0);
        $pendingClearancesCount = $canClearance
            ? $this->safeCount(static fn (): int => StudentClearance::query()->where('is_cleared', false)->count())
            : 0;
        $totalPendingApprovals = $pendingApplicantsCount + $pendingClearancesCount + $activeHoldsCount + ($canFinance ? $openTuitionRequestsCount : 0) + $pendingDocumentsCount;

        $desk = $this->buildRoleDeskSummary(
            roleValue: (string) ($user->role?->value ?? 'admin'),
            activeStudents: $activeStudents,
            activeFaculty: $activeFaculty,
            activeClasses: $activeClasses,
            pendingApprovals: $totalPendingApprovals,
            openTickets: $openTicketsCount,
            collectionRate: $collectionRate,
            openTuitionRequests: $openTuitionRequestsCount,
            activeHolds: $activeHoldsCount,
            activeRooms: $activeRoomsCount,
            failedJobs: $failedJobs,
            onlineTotal: count($onlineIds),
        );

        $permissions = $this->resolveAdminPermissions($user);
        $staffRole = (string) ($user->role?->value ?? 'admin');

        $adminOffice = $user->departmentRelation?->name
            ?: (is_string($user->getRawOriginal('department')) && mb_trim($user->getRawOriginal('department')) !== ''
                ? mb_trim($user->getRawOriginal('department'))
                : 'Office of Administration');

        return response()->json([
            'data' => [
                'term' => $term,
                'server_health' => $failedJobs > 0 ? "$failedJobs failed queue jobs" : 'All campus services healthy',
                'staff_role' => $staffRole,
                'permissions' => $permissions,
                'admin' => [
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $staffRole,
                    'role_label' => $user->role?->getLabel() ?? 'Administrator',
                    'office' => $adminOffice,
                    'permissions' => $permissions,
                ],
                'desk' => $desk,
                'term_context' => [
                    'semester' => $semesterInt,
                    'semester_label' => $semesterLabel,
                    'school_year' => $schoolYear,
                    'maintenance_mode' => (bool) ($general?->school_portal_maintenance ?? false),
                ],
                'finance_summary' => [
                    'total_assessed' => round($totalAssessed, 2),
                    'total_collected' => round($totalCollected, 2),
                    'total_outstanding' => round($totalBalance, 2),
                    'collection_rate_percent' => $collectionRate,
                    'open_tuition_requests' => $openTuitionRequestsCount,
                    'active_holds' => $activeHoldsCount,
                ],
                'stats' => [
                    'active_students' => $activeStudents,
                    'active_faculty' => $activeFaculty,
                    'active_classes' => $activeClasses,
                    'gate_check_ins_today' => $gateCheckInsToday,
                    'total_pending_approvals' => $totalPendingApprovals,
                    'collection_rate_percent' => $collectionRate,
                    'total_users' => $totalUsers,
                    'suspended_users' => $suspendedUsers,
                    'open_tickets' => $openTicketsCount,
                ],
                'server_metrics' => [
                    'online_total' => count($onlineIds),
                    'online_web' => (int) $livePresence['web'],
                    'online_mobile' => (int) $livePresence['mobile'],
                    'online_desktop' => (int) $livePresence['desktop'],
                    'online_both' => (int) $livePresence['both'],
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
                'live_presence' => $livePresenceSnapshot,
                'platform_usage' => $platformUsage7d,
                'platform_usage_30d' => $platformUsage30d,
                'analytics' => [
                    'revenue_series' => $revenueSeries,
                    'collected_today' => round($collectedToday, 2),
                    'program_distribution' => $programDistribution,
                    'payment_methods' => $paymentMethods,
                    'year_levels' => $yearLevels,
                    'schedule_load' => $scheduleLoad,
                    'room_utilization' => $roomUtilization,
                    'payment_health' => [
                        'fully_paid' => $fullyPaidStudents,
                        'partial' => $partialStudents,
                        'unpaid' => $unpaidStudents,
                    ],
                    'enrollment_funnel' => [
                        'enrolled' => $enrolledCount,
                        'pending_applicants' => $pendingApplicantsCount,
                        'pending_documents' => $pendingDocumentsCount,
                        'active_holds' => $activeHoldsCount,
                    ],
                    'record_counts' => [
                        'students' => $activeStudents,
                        'faculty' => $activeFaculty,
                        'departments' => $departmentsCount,
                        'courses' => $coursesCount,
                        'rooms' => count($rooms),
                        'events' => count($upcomingEvents),
                        'pending_documents' => $pendingDocumentsCount,
                        'active_holds' => $activeHoldsCount,
                    ],
                ],
                'approvals' => $approvals,
                'users' => $managedUsers,
                'tickets' => $tickets,
                'feature_toggles' => $featureToggles,
                'broadcasts' => $broadcasts,
                'audit_logs' => $auditLogs,
                'rooms' => $rooms,
                'upcoming_events' => $upcomingEvents,
                'roster' => $roster,
            ],
        ]);
    }

    /**
     * Lightweight real-time endpoint for Admin Mobile Active Users (Mobile & Web) analytics.
     * Always returns fresh online user counts, active versions of currently online users,
     * online user roster, and deduplicated 7D/30D platform adoption summaries.
     */
    public function presence(Request $request, OnlineUserPresenceService $presence): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse();
        }

        $liveSnapshot = $presence->livePresenceSnapshot();
        $platformUsage7d = $presence->popularitySummary(7);
        $platformUsage30d = $presence->popularitySummary(30);

        return response()->json([
            'data' => [
                'server_metrics_presence' => [
                    'online_total' => $liveSnapshot['online_total'],
                    'online_web' => $liveSnapshot['online_web'],
                    'online_mobile' => $liveSnapshot['online_mobile'],
                    'online_desktop' => $liveSnapshot['online_desktop'],
                    'online_both' => $liveSnapshot['online_both'],
                    'online_students' => $liveSnapshot['online_students'],
                    'online_faculty' => $liveSnapshot['online_faculty'],
                    'online_admins' => $liveSnapshot['online_admins'],
                ],
                'live_presence' => $liveSnapshot,
                'platform_usage' => $platformUsage7d,
                'platform_usage_30d' => $platformUsage30d,
            ],
        ], 200, [
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        ]);
    }

    public function decideApproval(
        Request $request,
        string $approvalId,
        StudentTuitionUpdateRequestService $tuitionRequests,
        RecordFinancePayment $financePayments,
        EnrollmentBillingService $billing,
    ): JsonResponse {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse();
        }

        $validated = $request->validate([
            'decision' => ['required', 'string', 'in:approved,returned'],
            'note' => ['nullable', 'string', 'max:1000'],
            'approved_amount' => ['nullable', 'numeric', 'min:0.01', 'max:9999999.99'],
            'payment_method' => ['nullable', 'string', 'max:64'],
            'reference_number' => ['nullable', 'string', 'max:255'],
        ]);

        $decision = (string) $validated['decision'];
        $note = isset($validated['note']) ? mb_trim((string) $validated['note']) : null;
        $note = $note === '' ? null : $note;
        $approvedAmount = isset($validated['approved_amount']) ? round((float) $validated['approved_amount'], 2) : null;
        $paymentMethod = isset($validated['payment_method']) ? mb_trim((string) $validated['payment_method']) : null;
        $referenceNumber = isset($validated['reference_number']) ? mb_trim((string) $validated['reference_number']) : null;

        if (! preg_match('/^(ENR|CLR|HOLD|TUR|DOC)-(\d+)$/i', $approvalId, $matches)) {
            return response()->json([
                'error' => true,
                'message' => 'Unsupported approval identifier format.',
            ], 422);
        }

        $prefix = mb_strtoupper($matches[1]);
        $recordId = (int) $matches[2];

        if ($prefix === 'TUR' && ! $this->hasFinanceAuthority($admin)) {
            return $this->forbiddenResponse('Finance or system administrator permissions are required to decide tuition requests.');
        }

        if (in_array($prefix, ['ENR', 'DOC'], true) && ! $this->hasAcademicOrRegistrarAuthority($admin)) {
            return $this->forbiddenResponse('Academic or registrar permissions are required to decide enrollment or document requests.');
        }

        if ($prefix === 'ENR') {
            $entry = PendingEnrollment::query()->find($recordId);
            if (! $entry instanceof PendingEnrollment) {
                return response()->json(['error' => true, 'message' => 'Pending enrollment not found.'], 404);
            }

            $createdStudentId = null;
            $createdEnrollmentId = null;

            DB::transaction(function () use ($entry, $decision, $admin, $note, &$createdStudentId, &$createdEnrollmentId): void {
                $entry->status = $decision === 'approved' ? 'approved' : 'returned';
                $entry->approved_by = $admin->id;
                $entry->processed_at = now();
                if ($note !== null) {
                    $entry->remarks = $note;
                }
                $entry->save();

                if ($decision !== 'approved') {
                    return;
                }

                $data = is_array($entry->data) ? $entry->data : [];
                $firstName = mb_trim((string) ($data['first_name'] ?? ''));
                $lastName = mb_trim((string) ($data['last_name'] ?? ''));
                if ($firstName === '' || $lastName === '') {
                    return;
                }

                $courseId = null;
                if (! empty($data['course_id']) && is_numeric($data['course_id'])) {
                    $courseId = Course::query()->whereKey((int) $data['course_id'])->value('id');
                }
                if ($courseId === null && ! empty($data['course_code'])) {
                    $courseId = Course::query()
                        ->whereRaw('LOWER(code) = ?', [mb_strtolower(mb_trim((string) $data['course_code']))])
                        ->value('id');
                }
                if ($courseId === null) {
                    return;
                }

                $email = isset($data['email']) && mb_trim((string) $data['email']) !== ''
                    ? mb_trim((string) $data['email'])
                    : null;
                $rawStudentNumber = isset($data['student_id']) && is_numeric($data['student_id'])
                    ? (int) $data['student_id']
                    : null;

                $student = null;
                if ($rawStudentNumber !== null && $rawStudentNumber > 0) {
                    $student = Student::query()->where('student_id', $rawStudentNumber)->first();
                }
                if (! $student instanceof Student && $email !== null) {
                    $student = Student::query()->where('email', $email)->first();
                }
                if (! $student instanceof Student) {
                    $student = Student::query()->create([
                        'school_id' => $admin->school_id,
                        'student_id' => $rawStudentNumber,
                        'first_name' => $firstName,
                        'middle_name' => isset($data['middle_name']) ? (mb_trim((string) $data['middle_name']) ?: null) : null,
                        'last_name' => $lastName,
                        'email' => $email,
                        'phone' => isset($data['phone']) ? (mb_trim((string) $data['phone']) ?: null) : null,
                        'birth_date' => ! empty($data['birth_date']) ? (string) $data['birth_date'] : '2000-01-01',
                        'gender' => ! empty($data['gender']) ? mb_trim((string) $data['gender']) : 'Unspecified',
                        'course_id' => (int) $courseId,
                        'academic_year' => max(1, (int) ($data['academic_year'] ?? 1)),
                        'status' => \App\Enums\StudentStatus::Applicant->value,
                    ]);
                }

                $createdStudentId = (int) $student->id;

                $settings = app(\App\Services\GeneralSettingsService::class);
                $schoolYear = mb_trim((string) ($data['school_year'] ?? '')) ?: $settings->getCurrentSchoolYearString();
                $semester = isset($data['semester']) && is_numeric($data['semester']) && (int) $data['semester'] > 0
                    ? (int) $data['semester']
                    : $settings->getCurrentSemester();
                $academicYear = max(1, (int) ($data['academic_year'] ?? $student->academic_year ?? 1));
                $pendingStatus = app(EnrollmentPipelineService::class)->getPendingStatus();

                $enrollment = StudentEnrollment::query()->firstOrCreate(
                    [
                        'student_id' => (string) $student->id,
                        'school_year' => $schoolYear,
                        'semester' => $semester,
                    ],
                    [
                        'school_id' => $student->school_id ?? $admin->school_id,
                        'course_id' => (int) $courseId,
                        'academic_year' => $academicYear,
                        'status' => $pendingStatus,
                        'downpayment' => is_numeric($data['downpayment'] ?? null) ? (float) $data['downpayment'] : 0,
                        'remarks' => $note ?? "Converted from pending enrollment #{$entry->id}",
                    ],
                );

                $createdEnrollmentId = (int) $enrollment->id;
            });

            $responseData = [
                'id' => "ENR-{$entry->id}",
                'status' => $decision,
            ];
            if ($createdStudentId !== null) {
                $responseData['student_id'] = (string) $createdStudentId;
            }
            if ($createdEnrollmentId !== null) {
                $responseData['student_enrollment_id'] = (string) $createdEnrollmentId;
            }

            return response()->json([
                'message' => $decision === 'approved' ? 'Enrollment request approved.' : 'Enrollment request returned.',
                'data' => $responseData,
            ]);
        }

        if ($prefix === 'CLR') {
            if (! $this->hasClearanceOrHoldAuthority($admin)) {
                return $this->forbiddenResponse('Clearance management permissions are required to decide clearance requests.');
            }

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

            if (! $this->hasClearanceOrHoldAuthority($admin, (string) $hold->office)) {
                return $this->forbiddenResponse('Insufficient permissions to decide this student hold.');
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

        if ($prefix === 'DOC') {
            $doc = StudentDocumentRecord::query()->find($recordId);
            if (! $doc instanceof StudentDocumentRecord) {
                return response()->json(['error' => true, 'message' => 'Student document record not found.'], 404);
            }

            if ($decision === 'approved') {
                $doc->forceFill([
                    'status' => StudentDocumentRecord::StatusVerified,
                    'verified_by' => $admin->id,
                    'verified_at' => now(),
                    'rejection_reason' => null,
                ])->save();
            } else {
                $doc->forceFill([
                    'status' => StudentDocumentRecord::StatusRejected,
                    'verified_by' => $admin->id,
                    'verified_at' => now(),
                    'rejection_reason' => $note ?? 'Returned by Registrar for resubmission.',
                ])->save();
            }

            return response()->json([
                'message' => $decision === 'approved' ? 'Student document verified.' : 'Student document returned.',
                'data' => [
                    'id' => "DOC-{$doc->id}",
                    'status' => $decision,
                ],
            ]);
        }

        // TUR — StudentTuitionUpdateRequest (deducts verified receipt payment from student's overall tuition fee balance)
        $tuitionRequest = StudentTuitionUpdateRequest::query()->find($recordId);
        if (! $tuitionRequest instanceof StudentTuitionUpdateRequest) {
            return response()->json(['error' => true, 'message' => 'Tuition update request not found.'], 404);
        }

        if ($decision === 'approved') {
            $outcome = $tuitionRequests->approveAndDeduct(
                request: $tuitionRequest,
                actor: $admin,
                approvedAmount: $approvedAmount,
                paymentMethod: $paymentMethod,
                referenceNumber: $referenceNumber,
                note: $note,
                payments: $financePayments,
                billing: $billing,
            );

            $deductedLabel = number_format($outcome['deducted_amount'], 2);
            $balanceLabel = number_format($outcome['balance_after'], 2);

            return response()->json([
                'message' => $outcome['deducted_amount'] > 0.0
                    ? "Approved & deducted ₱{$deductedLabel}. New remaining balance: ₱{$balanceLabel}."
                    : 'Tuition update request resolved.',
                'data' => [
                    'id' => "TUR-{$tuitionRequest->id}",
                    'status' => 'approved',
                    'deducted_amount' => $outcome['deducted_amount'],
                    'overall_tuition' => $outcome['overall_tuition'],
                    'paid_before' => $outcome['paid_before'],
                    'paid_after' => $outcome['paid_after'],
                    'balance_before' => $outcome['balance_before'],
                    'balance_after' => $outcome['balance_after'],
                    'transaction_number' => $outcome['transaction_number'],
                ],
            ]);
        }

        $tuitionRequests->rejectDirect(
            request: $tuitionRequest,
            actor: $admin,
            note: $note ?? 'Returned by Finance for additional details or receipt verification.',
        );

        return response()->json([
            'message' => 'Tuition update request returned to student.',
            'data' => [
                'id' => "TUR-{$tuitionRequest->id}",
                'status' => 'returned',
            ],
        ]);
    }

    public function createBroadcast(Request $request, \App\Services\Push\AdminPushBroadcastService $broadcastService): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse();
        }

        $validated = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:200'],
            'message' => ['required', 'string', 'min:2', 'max:4000'],
            'audience' => ['nullable', 'string', 'max:80'],
            'category' => ['nullable', 'string', 'max:40'],
            'urgent' => ['nullable', 'boolean'],
            'publish_announcement' => ['nullable', 'boolean'],
            'template_id' => ['nullable', 'integer'],
        ]);

        $campaign = $broadcastService->dispatch($admin, [
            'title' => (string) $validated['title'],
            'body' => (string) $validated['message'],
            'audience' => (string) ($validated['audience'] ?? 'all'),
            'category' => (string) ($validated['category'] ?? 'announcement'),
            'is_urgent' => (bool) ($validated['urgent'] ?? false),
            'publish_announcement' => array_key_exists('publish_announcement', $validated)
                ? (bool) $validated['publish_announcement']
                : true,
            'template_id' => $validated['template_id'] ?? null,
        ]);

        return response()->json([
            'message' => sprintf(
                'Campus alert published and sent to %d users (%d mobile devices).',
                $campaign->in_app_sent_count,
                $campaign->push_sent_count,
            ),
            'data' => [
                'id' => $campaign->announcement_id ? 'ANN-'.$campaign->announcement_id : 'PUSH-'.$campaign->id,
                'campaign_id' => $campaign->id,
                'title' => $campaign->title,
                'message' => $campaign->body,
                'audience' => $campaign->toApiArray()['audience_label'],
                'urgent' => (bool) $campaign->is_urgent,
                'sent_at' => 'Just now',
                'in_app_sent_count' => $campaign->in_app_sent_count,
                'push_sent_count' => $campaign->push_sent_count,
            ],
        ], 201);
    }

    public function searchUsers(Request $request, OnlineUserPresenceService $presence): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User || ! $this->hasUserManagementAuthority($admin)) {
            return $this->forbiddenResponse('User management permissions are required to browse user accounts.');
        }

        $q = mb_trim((string) $request->query('q', ''));
        $filter = mb_strtolower(mb_trim((string) $request->query('filter', 'all')));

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

        $query = ($filter === 'archived' || $filter === 'deleted')
            ? User::onlyTrashed()->with(['departmentRelation:id,code,name'])->withCount('tokens')
            : User::query()->with(['departmentRelation:id,code,name'])->withCount('tokens');

        if ($q !== '') {
            $like = '%'.mb_strtolower($q).'%';
            $query->where(static function ($nested) use ($like): void {
                $nested->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(email) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(role) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(phone, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(department, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(position, \'\')) LIKE ?', [$like]);
            });
        }

        if ($filter === 'online') {
            $query->whereIn('id', $onlineIds === [] ? [-1] : $onlineIds);
        } elseif ($filter === 'suspended') {
            $query->whereNotNull('suspended_at');
        } elseif ($filter === 'students' || $filter === 'student') {
            $query->where(static function ($nested): void {
                $nested->where('role', 'like', '%student%');
            });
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
                    ->orWhere('role', 'like', '%it_%')
                    ->orWhere('role', 'like', '%cashier%')
                    ->orWhere('role', 'like', '%bursar%')
                    ->orWhere('role', 'like', '%developer%');
            });
        }

        $perPage = max(10, min(100, (int) $request->query('per_page', 40)));
        $page = max(1, (int) $request->query('page', 1));
        $paginator = $query->latest('updated_at')->paginate($perPage, ['*'], 'page', $page);
        $users = $paginator->getCollection();

        return response()->json([
            'data' => $users->map(fn (User $u): array => $this->serializeManagedUser($u, $onlineIdLookup, $admin))->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function sendPasswordReset(Request $request, User $targetUser): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse();
        }
        if (! $admin->is($targetUser) && ! $admin->hasHigherAuthorityThan($targetUser)) {
            return $this->insufficientAuthorityResponse('You cannot trigger a password reset for a user with equal or higher authority.');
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
        if (! $admin->is($targetUser) && ! $admin->hasHigherAuthorityThan($targetUser)) {
            return $this->insufficientAuthorityResponse('You cannot verify email for a user with equal or higher authority.');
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

        $studentId = mb_trim((string) ($validated['student_id'] ?? ''));
        $email = mb_trim((string) ($validated['email'] ?? ''));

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

        $rawStudentStatus = $student->status instanceof BackedEnum
            ? (string) $student->status->value
            : (string) ($student->status ?? '');
        $rawStudentType = $student->student_type instanceof BackedEnum
            ? (string) $student->student_type->value
            : (string) ($student->student_type ?? '');

        $status = $hasBlockingHold ? 'hold' : ($rawStudentStatus !== '' ? $rawStudentStatus : 'verified');
        $note = $hasBlockingHold
            ? 'Active blocking hold on student account'
            : mb_trim(implode(' · ', array_filter([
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

    /**
     * POST /api/v1/admin/gate-logs
     *
     * Verifies and persists a real campus gate entry/exit scan (including offline-captured
     * `scanned_at`, gate/direction tags, guard ID, and idempotent `client_scan_id`).
     */
    public function recordGateLog(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse();
        }

        $validated = $request->validate([
            'student_id' => ['nullable', 'string', 'max:64', 'required_without:email'],
            'email' => ['nullable', 'email', 'max:255', 'required_without:student_id'],
            'direction' => ['nullable', 'string', 'in:entry,exit'],
            'gate_label' => ['nullable', 'string', 'max:120'],
            'checkpoint_type' => ['nullable', 'string', 'max:40'],
            'scanned_at' => ['nullable', 'date'],
            'client_scan_id' => ['nullable', 'string', 'max:128'],
            'note' => ['nullable', 'string', 'max:1000'],
            'metadata' => ['nullable', 'array'],
        ]);

        $clientScanId = isset($validated['client_scan_id']) && mb_trim((string) $validated['client_scan_id']) !== ''
            ? mb_trim((string) $validated['client_scan_id'])
            : null;

        if ($clientScanId !== null && Schema::hasTable('campus_gate_logs')) {
            $existing = CampusGateLog::query()->where('client_scan_id', $clientScanId)->first();
            if ($existing instanceof CampusGateLog) {
                return response()->json([
                    'message' => 'Gate scan already recorded.',
                    'duplicate' => true,
                    'data' => $this->serializeGateLog($existing),
                    'gate_check_ins_today' => CampusGateLog::query()->whereDate('scanned_at', today())->count(),
                ]);
            }
        }

        $studentNumber = mb_trim((string) ($validated['student_id'] ?? ''));
        $email = mb_trim((string) ($validated['email'] ?? ''));
        $direction = (string) ($validated['direction'] ?? 'entry');
        $gateLabel = mb_trim((string) ($validated['gate_label'] ?? 'Main Gate')) ?: 'Main Gate';
        $checkpointType = mb_trim((string) ($validated['checkpoint_type'] ?? ($direction === 'exit' ? 'gate_exit' : 'gate_entry')));
        $scannedAt = isset($validated['scanned_at'])
            ? \Illuminate\Support\Carbon::parse((string) $validated['scanned_at'])
            : now();

        $query = Student::query();
        if ($studentNumber !== '' && $email !== '') {
            $query->where('student_id', $studentNumber)->whereRaw('LOWER(email) = ?', [mb_strtolower($email)]);
        } elseif ($studentNumber !== '') {
            $query->where('student_id', $studentNumber);
        } else {
            $query->whereRaw('LOWER(email) = ?', [mb_strtolower($email)]);
        }

        $student = $query->with('Course:id,code,title')->first();

        $status = 'not_found';
        $note = mb_trim((string) ($validated['note'] ?? ''));
        $program = 'Unregistered';
        $fullName = 'Unknown Visitor';
        $studentDbId = null;

        if ($student instanceof Student) {
            $studentDbId = (int) $student->id;
            $studentNumber = (string) ($student->student_id ?? $studentNumber);
            $email = (string) ($student->email ?? $email);
            $fullName = (string) $student->full_name;
            $rawStudentStatus = $student->status instanceof BackedEnum ? (string) $student->status->value : (string) ($student->status ?? '');
            $rawStudentType = $student->student_type instanceof BackedEnum ? (string) $student->student_type->value : (string) ($student->student_type ?? '');
            $program = (string) ($student->Course?->code ?? ($rawStudentType !== '' ? $rawStudentType : 'Student'));

            $hasBlockingHold = false;
            try {
                $hasBlockingHold = StudentHold::query()
                    ->where('student_id', $student->id)
                    ->where('status', StudentHold::StatusActive)
                    ->where('severity', StudentHold::SeverityBlocking)
                    ->exists();
            } catch (Throwable) {
            }

            $status = $hasBlockingHold ? 'hold' : ($rawStudentStatus !== '' ? $rawStudentStatus : 'verified');
            if ($note === '') {
                $note = $hasBlockingHold
                    ? 'Active blocking hold on student account'
                    : mb_trim(implode(' · ', array_filter([
                        $rawStudentType !== '' ? $rawStudentType : 'Student',
                        $rawStudentStatus !== '' ? ucfirst($rawStudentStatus) : 'Active',
                    ])));
            }
        } elseif ($note === '') {
            $note = 'No matching student record found';
        }

        try {
            $log = CampusGateLog::query()->create([
                'school_id' => $student?->school_id ?? $admin->school_id,
                'student_id' => $studentDbId,
                'student_number' => $studentNumber !== '' ? $studentNumber : null,
                'student_name' => $fullName,
                'email' => $email !== '' ? $email : null,
                'direction' => $direction,
                'gate_label' => $gateLabel,
                'checkpoint_type' => $checkpointType,
                'status' => $status,
                'note' => $note,
                'recorded_by' => $admin->id,
                'scanned_at' => $scannedAt,
                'synced_at' => now(),
                'client_scan_id' => $clientScanId,
                'metadata' => array_merge(
                    is_array($validated['metadata'] ?? null) ? $validated['metadata'] : [],
                    ['program' => $program],
                ),
            ]);
        } catch (UniqueConstraintViolationException $e) {
            if ($clientScanId !== null) {
                $existing = CampusGateLog::query()->where('client_scan_id', $clientScanId)->first();
                if ($existing instanceof CampusGateLog) {
                    return response()->json([
                        'message' => 'Gate scan already recorded.',
                        'duplicate' => true,
                        'data' => $this->serializeGateLog($existing),
                        'gate_check_ins_today' => CampusGateLog::query()->whereDate('scanned_at', today())->count(),
                    ]);
                }
            }

            throw $e;
        }

        return response()->json([
            'message' => $student instanceof Student ? 'Gate scan logged and verified.' : 'Gate scan logged (student not found).',
            'data' => array_merge($this->serializeGateLog($log), [
                'exists' => $student instanceof Student,
                'program' => $program,
            ]),
            'gate_check_ins_today' => CampusGateLog::query()->whereDate('scanned_at', today())->count(),
        ], 201);
    }

    /**
     * GET /api/v1/admin/gate-logs
     */
    public function gateLogs(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse();
        }

        if (! Schema::hasTable('campus_gate_logs')) {
            return response()->json(['data' => [], 'meta' => ['total' => 0, 'current_page' => 1, 'last_page' => 1, 'per_page' => 30, 'has_more' => false]]);
        }

        $query = CampusGateLog::query()->with('guardUser:id,name');

        if ($request->filled('date')) {
            $query->whereDate('scanned_at', (string) $request->query('date'));
        }
        if ($request->filled('direction')) {
            $query->where('direction', (string) $request->query('direction'));
        }
        if ($request->filled('gate_label')) {
            $query->where('gate_label', (string) $request->query('gate_label'));
        }
        if ($request->filled('q')) {
            $like = '%'.mb_strtolower(mb_trim((string) $request->query('q'))).'%';
            $query->where(static function ($nested) use ($like): void {
                $nested->whereRaw('LOWER(COALESCE(student_name, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(student_number, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(email, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(gate_label) LIKE ?', [$like]);
            });
        }

        $perPage = max(10, min(100, (int) $request->query('per_page', 30)));
        $page = max(1, (int) $request->query('page', 1));
        $paginator = $query->orderByDesc('scanned_at')->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'data' => $paginator->getCollection()->map(fn (CampusGateLog $log): array => $this->serializeGateLog($log))->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'has_more' => $paginator->hasMorePages(),
                'today_count' => CampusGateLog::query()->whereDate('scanned_at', today())->count(),
            ],
        ]);
    }

    /**
     * GET /api/v1/admin/approvals
     *
     * Full paginated Admin Approvals inbox across enrollments, clearances, holds, tuition requests,
     * and pending student documents without silent cap truncation.
     */
    public function approvals(Request $request, EnrollmentBillingService $billing): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse();
        }

        $category = mb_strtolower(mb_trim((string) $request->query('category', 'all')));
        $perPage = max(10, min(100, (int) $request->query('per_page', 30)));
        $page = max(1, (int) $request->query('page', 1));

        $canEnrollment = $this->hasAcademicOrRegistrarAuthority($admin);
        $canDocument = $this->hasAcademicOrRegistrarAuthority($admin);
        $canFinance = $this->hasFinanceAuthority($admin);
        $canClearance = $this->hasClearanceOrHoldAuthority($admin);

        if (
            ($category === 'enrollment' && ! $canEnrollment)
            || ($category === 'document' && ! $canDocument)
            || ($category === 'finance' && ! $canFinance)
            || ($category === 'clearance' && ! $canClearance)
        ) {
            return $this->forbiddenResponse("You do not have permission to view {$category} approvals.");
        }

        $allItems = [];
        $counts = [
            'enrollment' => 0,
            'clearance' => 0,
            'finance' => 0,
            'document' => 0,
        ];

        if ($canEnrollment) {
            $counts['enrollment'] = $this->safeCount(static fn (): int => PendingEnrollment::query()->where(static function ($q): void {
                $q->whereNull('status')->orWhereIn('status', ['pending', 'submitted', 'for_review']);
            })->count());
        }
        if ($canClearance) {
            $counts['clearance'] = $this->safeCount(static fn (): int => StudentClearance::query()->where('is_cleared', false)->count())
                + $this->safeCount(static fn (): int => StudentHold::query()
                    ->where('status', StudentHold::StatusActive)
                    ->when(! $canFinance, static fn ($q) => $q->whereNotIn('office', ['accounting', 'finance', 'bursar', 'cashier']))
                    ->count());
        }
        if ($canFinance) {
            $counts['finance'] = $this->safeCount(static fn (): int => StudentTuitionUpdateRequest::query()->whereIn('status', StudentTuitionUpdateRequest::openStatuses())->count());
        }
        if ($canDocument) {
            $counts['document'] = $this->safeCount(static fn (): int => Schema::hasTable('student_document_records')
                ? StudentDocumentRecord::query()->where('status', StudentDocumentRecord::StatusPendingReview)->count()
                : 0);
        }

        $offset = ($page - 1) * $perPage;
        $isSingleTableCategory = in_array($category, ['enrollment', 'finance', 'document'], true);
        $maxFetch = min(2000, $offset + $perPage + 1);

        if ($canEnrollment && in_array($category, ['all', 'enrollment'], true)) {
            try {
                $enrollmentQuery = PendingEnrollment::query()
                    ->where(static function ($q): void {
                        $q->whereNull('status')->orWhereIn('status', ['pending', 'submitted', 'for_review']);
                    })
                    ->latest();
                $rows = $isSingleTableCategory
                    ? $enrollmentQuery->offset($offset)->limit($perPage)->get()
                    : $enrollmentQuery->limit($maxFetch)->get();
                foreach ($rows as $entry) {
                    $fullName = mb_trim(implode(' ', array_filter([
                        (string) ($entry->first_name ?? ''),
                        (string) ($entry->last_name ?? ''),
                    ]))) ?: mb_trim((string) ($entry->full_name ?? $entry->student_name ?? 'Pending Applicant'));
                    $allItems[] = [
                        'id' => 'ENR-'.$entry->getKey(),
                        'student_name' => $fullName,
                        'student_id' => (string) ($entry->student_id ?? $entry->data['student_id'] ?? $entry->reference_number ?? 'PENDING'),
                        'program' => (string) ($entry->course_code ?? $entry->data['course_code'] ?? $entry->program ?? 'Enrollment'),
                        'category' => 'enrollment',
                        'title' => 'Pending enrollment application',
                        'detail' => (string) ($entry->remarks ?? $entry->status ?? 'Awaiting registrar review'),
                        'submitted_at' => $entry->created_at?->diffForHumans() ?? 'Recently',
                        'sort_ts' => $entry->created_at?->timestamp ?? 0,
                        'urgent' => true,
                        'status' => 'pending',
                    ];
                }
            } catch (Throwable) {
            }
        }

        if ($canClearance && in_array($category, ['all', 'clearance'], true)) {
            try {
                $clearances = StudentClearance::query()
                    ->with('student:id,student_id,first_name,middle_name,last_name')
                    ->where('is_cleared', false)
                    ->latest()
                    ->limit($maxFetch)
                    ->get();
                foreach ($clearances as $clearance) {
                    $allItems[] = [
                        'id' => 'CLR-'.$clearance->getKey(),
                        'student_name' => (string) ($clearance->student?->full_name ?? 'Student #'.$clearance->student_id),
                        'student_id' => (string) ($clearance->student?->student_id ?? $clearance->student_id ?? '—'),
                        'program' => (string) ($clearance->formatted_semester ?: 'Campus Clearance'),
                        'category' => 'clearance',
                        'title' => 'Student clearance review',
                        'detail' => (string) ($clearance->remarks ?? 'Pending office sign-off'),
                        'submitted_at' => $clearance->created_at?->diffForHumans() ?? 'Recently',
                        'sort_ts' => $clearance->created_at?->timestamp ?? 0,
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
                    ->when(! $canFinance, static fn ($q) => $q->whereNotIn('office', ['accounting', 'finance', 'bursar', 'cashier']))
                    ->latest('placed_at')
                    ->limit($maxFetch)
                    ->get();
                foreach ($holds as $hold) {
                    $officeLabel = StudentHold::OFFICES[$hold->office] ?? ucfirst((string) $hold->office);
                    $allItems[] = [
                        'id' => 'HOLD-'.$hold->id,
                        'student_name' => (string) ($hold->student?->full_name ?? 'Student #'.$hold->student_id),
                        'student_id' => (string) ($hold->student?->student_id ?? $hold->student_id),
                        'program' => $officeLabel,
                        'category' => 'clearance',
                        'title' => 'Active Hold · '.($hold->title ?: 'Student Hold'),
                        'detail' => (string) ($hold->reason ?: 'Requires administrative release'),
                        'submitted_at' => ($hold->placed_at ?? $hold->created_at)?->diffForHumans() ?? 'Recently',
                        'sort_ts' => ($hold->placed_at ?? $hold->created_at)?->timestamp ?? 0,
                        'urgent' => $hold->severity === StudentHold::SeverityBlocking,
                        'status' => 'pending',
                    ];
                }
            } catch (Throwable) {
            }
        }

        if ($canFinance && in_array($category, ['all', 'finance'], true)) {
            try {
                $tuitionQuery = StudentTuitionUpdateRequest::query()
                    ->with(['student:id,student_id,first_name,middle_name,last_name', 'tuition', 'receipts', 'reviewer:id,name'])
                    ->whereIn('status', StudentTuitionUpdateRequest::openStatuses())
                    ->orderByRaw('CASE WHEN concern_type = ? THEN 0 ELSE 1 END', [StudentTuitionUpdateRequest::ConcernMissingPayment])
                    ->latest();
                $tuitionRequests = $isSingleTableCategory
                    ? $tuitionQuery->offset($offset)->limit($perPage)->get()
                    : $tuitionQuery->limit($maxFetch)->get();
                foreach ($tuitionRequests as $req) {
                    $concernLabel = Str::headline((string) $req->concern_type);
                    $receiptPart = $req->receipt_number ? "OR #{$req->receipt_number} · " : '';
                    $tuition = $req->tuition;
                    if (! $tuition instanceof StudentTuition && $req->student_id) {
                        $tuition = StudentTuition::query()
                            ->where('student_id', $req->student_id)
                            ->where('school_year', $req->school_year)
                            ->where('semester', (int) $req->semester)
                            ->latest('id')
                            ->first();
                    }
                    $overallTuition = $tuition instanceof StudentTuition
                        ? (float) ($tuition->overall_tuition > 0 ? $tuition->overall_tuition : $tuition->total_tuition)
                        : null;
                    $allItems[] = [
                        'id' => 'TUR-'.$req->id,
                        'student_name' => (string) ($req->student?->full_name ?? 'Student #'.$req->student_id),
                        'student_id' => (string) ($req->student?->student_id ?? $req->student_id),
                        'program' => mb_trim("{$req->school_year} · Sem {$req->semester}"),
                        'category' => 'finance',
                        'title' => "Tuition Request · {$concernLabel}",
                        'detail' => mb_trim($receiptPart.(string) ($req->details ?: 'Awaiting finance verification')),
                        'submitted_at' => $req->created_at?->diffForHumans() ?? 'Recently',
                        'sort_ts' => $req->created_at?->timestamp ?? 0,
                        'urgent' => $req->concern_type === StudentTuitionUpdateRequest::ConcernMissingPayment,
                        'status' => 'pending',
                        'tuition_request' => [
                            'id' => (int) $req->id,
                            'concern_type' => (string) $req->concern_type,
                            'amount' => $req->amount !== null ? (float) $req->amount : null,
                            'receipt_number' => $req->receipt_number,
                            'school_year' => (string) $req->school_year,
                            'semester' => (int) $req->semester,
                            'request_status' => (string) $req->status,
                            'reviewer_name' => $req->reviewer?->name,
                            'overall_tuition' => $overallTuition,
                            'paid_before' => $tuition instanceof StudentTuition ? $billing->totalPaid($tuition) : null,
                            'balance_before' => $tuition instanceof StudentTuition ? $billing->balanceDue($tuition) : null,
                            'receipts' => $req->receipts->map(static fn (StudentTuitionUpdateRequestReceipt $r): array => [
                                'id' => (int) $r->id,
                                'receipt_number' => (string) $r->receipt_number,
                                'amount' => $r->amount !== null ? (float) $r->amount : null,
                                'file_name' => $r->file_name,
                                'mime_type' => $r->mime_type,
                                'image_url' => filled($r->image_path)
                                    ? route('api.v1.student.tuition-update-requests.receipts.show', ['receipt' => $r->id])
                                    : null,
                            ])->values()->all(),
                        ],
                    ];
                }
            } catch (Throwable) {
            }
        }

        if ($canDocument && in_array($category, ['all', 'document'], true) && Schema::hasTable('student_document_records')) {
            try {
                $docQuery = StudentDocumentRecord::query()
                    ->with('student:id,student_id,first_name,middle_name,last_name')
                    ->where('status', StudentDocumentRecord::StatusPendingReview)
                    ->latest('updated_at');
                $pendingDocs = $isSingleTableCategory
                    ? $docQuery->offset($offset)->limit($perPage)->get()
                    : $docQuery->limit($maxFetch)->get();
                foreach ($pendingDocs as $doc) {
                    $docLabel = Str::headline((string) $doc->document_key);
                    $allItems[] = [
                        'id' => 'DOC-'.$doc->id,
                        'student_name' => (string) ($doc->student?->full_name ?? 'Student #'.$doc->student_id),
                        'student_id' => (string) ($doc->student?->student_id ?? $doc->student_id),
                        'program' => 'Registrar Documents',
                        'category' => 'document',
                        'title' => "Document Verification · {$docLabel}",
                        'detail' => (string) ($doc->file_name ?: 'Uploaded student document awaiting verification'),
                        'submitted_at' => ($doc->uploaded_at ?? $doc->updated_at)?->diffForHumans() ?? 'Recently',
                        'sort_ts' => ($doc->uploaded_at ?? $doc->updated_at)?->timestamp ?? 0,
                        'urgent' => false,
                        'status' => 'pending',
                    ];
                }
            } catch (Throwable) {
            }
        }

        $total = $category === 'all' ? array_sum($counts) : ($counts[$category] ?? count($allItems));

        if ($isSingleTableCategory) {
            $pageItems = array_map(static function (array $item): array {
                unset($item['sort_ts']);

                return $item;
            }, $allItems);
            $effectiveTotal = max($total, $offset + count($pageItems));
            $lastPage = max(1, (int) ceil($effectiveTotal / $perPage));
            $hasMore = count($pageItems) > 0 && ($offset + count($pageItems)) < $effectiveTotal;
        } else {
            usort($allItems, static fn (array $a, array $b): int => ($b['urgent'] <=> $a['urgent']) ?: ($b['sort_ts'] <=> $a['sort_ts']));
            $pageItems = array_map(static function (array $item): array {
                unset($item['sort_ts']);

                return $item;
            }, array_slice($allItems, $offset, $perPage));
            $effectiveTotal = max($total, count($allItems));
            $lastPage = max(1, (int) ceil($effectiveTotal / $perPage));
            $hasMore = count($pageItems) > 0 && ($offset + count($pageItems)) < count($allItems);
        }

        return response()->json([
            'data' => $pageItems,
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $effectiveTotal,
                'last_page' => $lastPage,
                'has_more' => $hasMore,
                'counts_by_category' => $counts,
            ],
        ]);
    }

    /**
     * POST /api/v1/admin/approvals/batch-decide
     */
    public function batchDecideApprovals(
        Request $request,
        StudentTuitionUpdateRequestService $tuitionRequests,
        RecordFinancePayment $financePayments,
        EnrollmentBillingService $billing,
    ): JsonResponse {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse();
        }

        $validated = $request->validate([
            'approval_ids' => ['required', 'array', 'min:1', 'max:50'],
            'approval_ids.*' => ['required', 'string', 'max:40'],
            'decision' => ['required', 'string', 'in:approved,returned'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $succeeded = [];
        $failed = [];

        foreach ($validated['approval_ids'] as $approvalId) {
            $subRequest = Request::create('/api/v1/admin/approvals/'.$approvalId.'/decide', 'POST', [
                'decision' => $validated['decision'],
                'note' => $validated['note'] ?? null,
            ]);
            $subRequest->setUserResolver(static fn (): User => $admin);

            try {
                $response = $this->decideApproval($subRequest, (string) $approvalId, $tuitionRequests, $financePayments, $billing);
                if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                    $succeeded[] = (string) $approvalId;
                } else {
                    $payload = $response->getData(true);
                    $failed[] = [
                        'id' => (string) $approvalId,
                        'message' => (string) ($payload['message'] ?? 'Decision failed'),
                    ];
                }
            } catch (Throwable $e) {
                $failed[] = [
                    'id' => (string) $approvalId,
                    'message' => $e->getMessage() !== '' ? $e->getMessage() : 'Decision failed',
                ];
            }
        }

        return response()->json([
            'message' => sprintf('Processed %d approval(s)%s.', count($succeeded), $failed !== [] ? sprintf(' (%d failed)', count($failed)) : ''),
            'data' => [
                'succeeded' => $succeeded,
                'failed' => $failed,
            ],
        ]);
    }

    public function retryFailedJobs(Request $request): JsonResponse
    {
        $admin = $this->requireSystemAdmin($request, allowItSupport: true);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse('System administrator or IT support permissions are required to retry failed jobs.');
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
        if (! $admin->hasHigherAuthorityThan($targetUser)) {
            return $this->insufficientAuthorityResponse('You cannot suspend or reactivate a user with equal or higher authority.');
        }

        $isSuspending = DB::transaction(function () use ($targetUser): bool {
            $locked = PendingMfaChallengeService::lockUser($targetUser->getKey());
            abort_unless($locked instanceof User, 404);

            $suspending = $locked->suspended_at === null;
            $locked->forceFill([
                'suspended_at' => $suspending ? now() : null,
            ])->save();

            // Revoke existing sessions, tokens, and pending MFA challenges on both suspend
            // and reactivate so pre-transition challenges can never be redeemed later.
            app(AdministratorUserAccessService::class)->revokeAll($locked);

            return $suspending;
        });

        $targetUser->refresh();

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
        if (! $admin->is($targetUser) && ! $admin->hasHigherAuthorityThan($targetUser)) {
            return $this->insufficientAuthorityResponse('You cannot revoke sessions for a user with equal or higher authority.');
        }

        $revokedTokens = DB::transaction(function () use ($targetUser): int {
            $locked = PendingMfaChallengeService::lockUser($targetUser->getKey());
            abort_unless($locked instanceof User, 404);

            $tokenCount = $locked->tokens()->count();
            app(AdministratorUserAccessService::class)->revokeAll($locked);

            return $tokenCount;
        });

        return response()->json([
            'message' => "Signed out {$targetUser->name} ($revokedTokens API tokens revoked).",
            'data' => [
                'id' => (string) $targetUser->id,
                'revoked_tokens' => $revokedTokens,
            ],
        ]);
    }

    public function tickets(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User || ! $this->hasTicketAuthority($admin)) {
            return $this->forbiddenResponse('Support ticket permissions are required to view tickets.');
        }

        $q = mb_trim((string) $request->query('q', ''));
        $status = mb_strtolower(mb_trim((string) $request->query('status', '')));
        $priority = mb_strtolower(mb_trim((string) $request->query('priority', '')));
        $perPage = max(10, min(100, (int) $request->query('per_page', 30)));
        $page = max(1, (int) $request->query('page', 1));

        $query = HelpTicket::query()
            ->with(['user:id,name,email', 'replies.user:id,name'])
            ->latest('id');

        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        if ($priority !== '' && $priority !== 'all') {
            $query->where('priority', $priority);
        }

        if ($q !== '') {
            $like = '%'.mb_strtolower($q).'%';
            $query->where(static function ($nested) use ($like): void {
                $nested->whereRaw('LOWER(subject) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(message) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(type) LIKE ?', [$like])
                    ->orWhereHas('user', static function ($userQuery) use ($like): void {
                        $userQuery->where(static function ($u) use ($like): void {
                            $u->whereRaw('LOWER(name) LIKE ?', [$like])
                                ->orWhereRaw('LOWER(email) LIKE ?', [$like]);
                        });
                    });
            });
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $items = $paginator->getCollection()
            ->map(fn (HelpTicket $ticket): array => $this->serializeTicket($ticket))
            ->values()
            ->all();

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function showTicket(Request $request, HelpTicket $ticket): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User || ! $this->hasTicketAuthority($admin)) {
            return $this->forbiddenResponse('Support ticket permissions are required to view tickets.');
        }

        $ticket->loadMissing(['user:id,name,email', 'replies.user:id,name']);

        return response()->json([
            'data' => $this->serializeTicket($ticket),
        ]);
    }

    public function replyTicket(Request $request, HelpTicket $ticket): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User || ! $this->hasTicketAuthority($admin)) {
            return $this->forbiddenResponse('Support ticket permissions are required to reply to tickets.');
        }

        $validated = $request->validate([
            'message' => ['required', 'string', 'min:2', 'max:2000'],
        ]);

        $reply = HelpTicketReply::query()->create([
            'help_ticket_id' => $ticket->id,
            'user_id' => $admin->id,
            'message' => mb_trim((string) $validated['message']),
        ]);

        if (mb_strtolower((string) $ticket->status) === 'open') {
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
        if (! $admin instanceof User || ! $this->hasTicketAuthority($admin)) {
            return $this->forbiddenResponse('Support ticket permissions are required to update ticket status.');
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
        $admin = $this->requireSystemAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse('System administrator permissions are required to change portal feature toggles.');
        }

        $validated = $request->validate([
            'key' => ['required', 'string', 'in:online_enrollment_enabled,enable_clearance_check,enable_qr_codes,library_module_enabled,inventory_module_enabled,school_portal_maintenance'],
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

    public function toggleRoomActive(Request $request, Room $room): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse();
        }

        $room->is_active = ! (bool) $room->is_active;
        $room->save();

        return response()->json([
            'message' => $room->is_active ? "{$room->name} marked available." : "{$room->name} marked unavailable.",
            'data' => [
                'id' => (string) $room->id,
                'is_active' => (bool) $room->is_active,
            ],
        ]);
    }

    public function updateAcademicTerm(Request $request): JsonResponse
    {
        $admin = $this->requireSystemAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse('System administrator permissions are required to change the active academic term.');
        }

        $validated = $request->validate([
            'semester' => ['required', 'integer', 'in:1,2,3'],
        ]);

        $general = GeneralSetting::query()->first();
        if (! $general instanceof GeneralSetting) {
            return response()->json(['error' => true, 'message' => 'General settings record not found.'], 404);
        }

        $semester = (int) $validated['semester'];
        $general->semester = $semester;
        $general->save();

        $semesterLabel = match ($semester) {
            1 => '1st Semester',
            2 => '2nd Semester',
            default => 'Summer Term',
        };

        return response()->json([
            'message' => "Switched active term to {$semesterLabel}.",
            'data' => [
                'semester' => $semester,
                'semester_label' => $semesterLabel,
            ],
        ]);
    }

    public function searchStudents(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User || ! $this->hasStudentDirectoryAuthority($admin)) {
            return $this->forbiddenResponse('Student directory permissions are required to browse students.');
        }

        $q = mb_trim((string) $request->query('q', ''));
        $statusFilter = mb_strtolower(mb_trim((string) $request->query('status', '')));
        $courseIdFilter = $request->query('course_id');
        $clearanceFilter = mb_strtolower(mb_trim((string) $request->query('clearance', '')));
        $archivedFilter = mb_strtolower(mb_trim((string) $request->query('archived', '')));

        $query = ($archivedFilter === 'only' ? Student::onlyTrashed() : ($archivedFilter === 'with' ? Student::withTrashed() : Student::query()))
            ->with(['Course', 'StudentTuition', 'clearances']);

        if ($statusFilter !== '' && $statusFilter !== 'all') {
            $query->where('status', $statusFilter);
        }

        if (is_numeric($courseIdFilter) && (int) $courseIdFilter > 0) {
            $query->where('course_id', (int) $courseIdFilter);
        }

        if ($clearanceFilter === 'not_cleared') {
            $query->where(static function ($nested): void {
                $nested->whereHas('clearances', static fn ($c) => $c->where('is_cleared', false))
                    ->orWhereExists(static function ($sub): void {
                        $sub->selectRaw('1')
                            ->from('student_holds')
                            ->whereColumn('student_holds.student_id', 'students.id')
                            ->where('student_holds.status', StudentHold::StatusActive);
                    });
            });
        } elseif ($clearanceFilter === 'cleared') {
            $query->whereDoesntHave('clearances', static fn ($c) => $c->where('is_cleared', false));
        }

        if ($q !== '') {
            $like = '%'.mb_strtolower($q).'%';
            $query->where(static function ($nested) use ($like): void {
                $nested->whereRaw('LOWER(first_name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(middle_name, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(last_name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(email, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(lrn, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(phone, \'\')) LIKE ?', [$like])
                    ->orWhere('student_id', 'like', $like)
                    ->orWhereHas('Course', static function ($c) use ($like): void {
                        $c->whereRaw('LOWER(code) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(title) LIKE ?', [$like]);
                    });
            });
        }

        $perPage = max(10, min(100, (int) $request->query('per_page', 40)));
        $page = max(1, (int) $request->query('page', 1));
        $paginator = $query->latest('id')->paginate($perPage, ['*'], 'page', $page);
        $students = $paginator->getCollection();
        $studentIds = $students->pluck('id')->all();

        $holdsByStudent = [];
        try {
            if ($studentIds !== [] && Schema::hasTable('student_holds')) {
                $activeHolds = StudentHold::query()
                    ->whereIn('student_id', $studentIds)
                    ->where('status', StudentHold::StatusActive)
                    ->latest('placed_at')
                    ->get();
                foreach ($activeHolds as $hold) {
                    $holdsByStudent[(int) $hold->student_id][] = [
                        'id' => 'HOLD-'.$hold->id,
                        'title' => (string) ($hold->title ?: 'Student Hold'),
                        'office' => StudentHold::OFFICES[$hold->office] ?? ucfirst((string) $hold->office),
                        'severity' => (string) ($hold->severity ?: StudentHold::SeverityBlocking),
                    ];
                }
            }
        } catch (Throwable) {
        }

        $results = $students->map(static function (Student $student) use ($holdsByStudent): array {
            $rawStatus = $student->status instanceof BackedEnum
                ? (string) $student->status->value
                : (string) ($student->status ?? 'active');
            $rawType = $student->student_type instanceof BackedEnum
                ? (string) $student->student_type->value
                : (string) ($student->student_type ?? 'Student');
            $tuitions = $student->StudentTuition;
            $overall = (float) $tuitions->sum('overall_tuition');
            $balance = (float) $tuitions->sum('total_balance');
            $latestClearance = $student->clearances->sortByDesc('id')->first();
            $holds = $holdsByStudent[(int) $student->id] ?? [];

            $yearInt = (int) ($student->academic_year ?? 0);
            $yearLabel = match ($yearInt) {
                1 => '1st Year',
                2 => '2nd Year',
                3 => '3rd Year',
                4 => '4th Year',
                5 => '5th Year',
                11 => 'Grade 11',
                12 => 'Grade 12',
                default => $yearInt > 0 ? "Year {$yearInt}" : ucfirst($rawType),
            };

            return [
                'id' => (string) $student->id,
                'student_id' => (string) ($student->student_id ?? '—'),
                'lrn' => (string) ($student->lrn ?? ''),
                'full_name' => (string) ($student->full_name ?: mb_trim("{$student->first_name} {$student->last_name}")),
                'email' => (string) ($student->email ?? ''),
                'phone' => (string) ($student->phone ?? ''),
                'gender' => (string) ($student->gender ?? ''),
                'student_type' => $rawType,
                'year_level' => $yearLabel,
                'academic_year' => $yearInt,
                'course_id' => $student->course_id !== null ? (string) $student->course_id : '',
                'program' => (string) ($student->Course?->code ?? $rawType),
                'program_title' => (string) ($student->Course?->title ?? $student->Course?->code ?? $rawType),
                'status_key' => $rawStatus,
                'status' => Str::headline($rawStatus),
                'is_archived' => $student->trashed(),
                'overall_tuition' => round($overall, 2),
                'balance' => round($balance, 2),
                'is_cleared' => $latestClearance ? (bool) $latestClearance->is_cleared : true,
                'active_holds_count' => count($holds),
                'active_holds' => $holds,
            ];
        })->values()->all();

        return response()->json([
            'data' => $results,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function placeStudentHold(Request $request, Student $student): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User || ! $this->hasClearanceOrHoldAuthority($admin)) {
            return $this->forbiddenResponse('Hold management permissions are required to place student holds.');
        }

        $validated = $request->validate([
            'office' => ['nullable', 'string', 'max:60'],
            'title' => ['required', 'string', 'min:2', 'max:160'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'severity' => ['nullable', 'string', 'in:blocking,warning'],
        ]);

        $office = (string) ($validated['office'] ?? 'registrar');
        if (! $this->hasClearanceOrHoldAuthority($admin, $office)) {
            return $this->forbiddenResponse('Finance or system administrator permissions are required to place financial holds.');
        }
        $severity = (string) ($validated['severity'] ?? StudentHold::SeverityBlocking);

        $hold = StudentHold::query()->create([
            'school_id' => $student->school_id ?? $admin->school_id,
            'student_id' => $student->id,
            'office' => $office,
            'hold_type' => $office === 'accounting' ? 'financial' : 'administrative',
            'severity' => $severity,
            'title' => mb_trim((string) $validated['title']),
            'reason' => mb_trim((string) ($validated['reason'] ?? 'Placed via mobile admin')),
            'blocks_enrollment' => $severity === StudentHold::SeverityBlocking,
            'blocks_add_drop' => $severity === StudentHold::SeverityBlocking,
            'blocks_grade_release' => $severity === StudentHold::SeverityBlocking,
            'status' => StudentHold::StatusActive,
            'placed_by' => $admin->id,
            'placed_at' => now(),
        ]);

        return response()->json([
            'message' => "Placed hold on {$student->full_name}.",
            'data' => [
                'id' => 'HOLD-'.$hold->id,
                'title' => $hold->title,
                'office' => StudentHold::OFFICES[$hold->office] ?? ucfirst((string) $hold->office),
                'severity' => $hold->severity,
            ],
        ], 201);
    }

    public function searchClasses(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User || (! $this->hasAcademicOrRegistrarAuthority($admin) && $admin->role !== UserRole::MaintenanceStaff)) {
            return $this->forbiddenResponse('Academic, registrar, or facility permissions are required to view classes.');
        }

        $q = mb_trim((string) $request->query('q', ''));
        $query = Classes::query()
            ->with(['Faculty', 'Room', 'Subject', 'ShsTrack', 'ShsStrand', 'schedules'])
            ->withCount('class_enrollments');

        $currentTerm = $request->query('term') === 'current';
        if ($currentTerm) {
            $query->currentAcademicPeriod();
        }

        if ($q !== '') {
            $like = '%'.mb_strtolower($q).'%';
            $query->where(static function ($nested) use ($like): void {
                $nested->whereRaw('LOWER(subject_code) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(section) LIKE ?', [$like])
                    ->orWhereHas('Subject', static function ($sub) use ($like): void {
                        $sub->whereRaw('LOWER(title) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(code) LIKE ?', [$like]);
                    })
                    ->orWhereHas('Faculty', static function ($fac) use ($like): void {
                        $fac->whereRaw('LOWER(first_name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(last_name) LIKE ?', [$like]);
                    })
                    ->orWhereHas('Room', static function ($rm) use ($like): void {
                        $rm->whereRaw('LOWER(name) LIKE ?', [$like]);
                    });
            });
        }

        $perPage = max(10, min(100, (int) $request->query('per_page', 30)));
        $page = max(1, (int) $request->query('page', 1));
        $paginator = $query->latest('id')->paginate($perPage, ['*'], 'page', $page);
        $classes = $paginator->getCollection();

        $allCourseIds = $classes
            ->flatMap(static fn (Classes $c): array => is_array($c->course_codes) ? $c->course_codes : [])
            ->map(static fn (mixed $id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
        $courseLabelById = $allCourseIds === []
            ? []
            : Course::query()
                ->whereIn('id', $allCourseIds)
                ->get(['id', 'code', 'curriculum_year'])
                ->mapWithKeys(static fn (Course $course): array => [
                    (int) $course->id => $course->curriculum_year
                        ? "{$course->code} ({$course->curriculum_year})"
                        : (string) $course->code,
                ])
                ->all();

        $results = $classes->map(static function (Classes $cls) use ($courseLabelById): array {
            $schedules = $cls->schedules;
            $scheduleSummary = 'Schedule TBA';
            if ($schedules->isNotEmpty()) {
                $days = $schedules->pluck('day_of_week')
                    ->filter()
                    ->map(static fn (mixed $d): string => ucfirst(mb_substr((string) $d, 0, 3)))
                    ->unique()
                    ->implode('/');
                $first = $schedules->first();
                $start = $first?->start_time ? date('g:i A', strtotime((string) $first->start_time)) : '';
                $end = $first?->end_time ? date('g:i A', strtotime((string) $first->end_time)) : '';
                $scheduleSummary = mb_trim("{$days} {$start}".($end !== '' ? "–{$end}" : '')) ?: 'Schedule TBA';
            }

            $courseCodes = array_values(array_unique(array_filter(
                array_map(intval(...), is_array($cls->course_codes) ? $cls->course_codes : []),
                static fn (int $id): bool => $id > 0,
            )));
            $subjectIds = array_values(array_unique(array_filter(
                array_map(intval(...), is_array($cls->subject_ids) ? $cls->subject_ids : ($cls->subject_id ? [$cls->subject_id] : [])),
                static fn (int $id): bool => $id > 0,
            )));
            $associatedCourses = $cls->isShs()
                ? (string) ($cls->formatted_track_strand ?? '')
                : implode(', ', array_values(array_filter(array_map(
                    static fn (int $cid): ?string => $courseLabelById[$cid] ?? null,
                    $courseCodes,
                ))));

            return [
                'id' => (string) $cls->id,
                'subject_code' => (string) ($cls->subject_code ?? 'CLASS'),
                'subject_title' => (string) ($cls->Subject?->title ?? $cls->subject_title ?? $cls->subject_code ?? 'Class'),
                'section' => (string) ($cls->section ?? 'Section A'),
                'faculty_id' => $cls->faculty_id !== null ? (string) $cls->faculty_id : null,
                'faculty_name' => (string) ($cls->Faculty?->full_name ?? 'TBA'),
                'room_id' => $cls->room_id !== null ? (string) $cls->room_id : null,
                'room_name' => (string) ($cls->Room?->name ?? 'TBA'),
                'delivery_mode_raw' => \App\Support\ScheduleDelivery::canonicalize($cls->delivery_mode ?: Classes::DELIVERY_FACE_TO_FACE),
                'classification' => $cls->classification === 'shs' ? 'shs' : 'college',
                'academic_year' => $cls->academic_year !== null ? (string) $cls->academic_year : null,
                'grade_level' => $cls->grade_level !== null ? (string) $cls->grade_level : null,
                'course_codes' => $courseCodes,
                'subject_id' => $cls->subject_id !== null ? (int) $cls->subject_id : null,
                'subject_ids' => $subjectIds,
                'shs_track_id' => $cls->shs_track_id !== null ? (int) $cls->shs_track_id : null,
                'shs_strand_id' => $cls->shs_strand_id !== null ? (int) $cls->shs_strand_id : null,
                'associated_courses' => $associatedCourses,
                'schedule_summary' => $scheduleSummary,
                'enrolled_count' => (int) ($cls->class_enrollments_count ?? 0),
                'capacity' => (int) ($cls->maximum_slots ?? 40),
            ];
        })->values()->all();

        return response()->json([
            'data' => $results,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'has_more' => $paginator->hasMorePages(),
                ...($currentTerm ? ['term_scope' => 'current'] : []),
            ],
        ]);
    }

    public function createIncidentReport(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse();
        }

        $validated = $request->validate([
            'location' => ['required', 'string', 'min:2', 'max:160'],
            'notes' => ['required', 'string', 'min:2', 'max:2000'],
            'category' => ['nullable', 'string', 'max:60'],
        ]);

        $location = mb_trim((string) $validated['location']);
        $notes = mb_trim((string) $validated['notes']);
        $category = mb_trim((string) ($validated['category'] ?? 'Field Inspection'));

        $ticket = HelpTicket::query()->create([
            'user_id' => $admin->id,
            'subject' => "[{$category}] {$location}",
            'message' => $notes,
            'type' => 'campus_incident',
            'status' => 'open',
            'priority' => 'high',
        ]);

        return response()->json([
            'message' => "Incident logged as Ticket #{$ticket->id}.",
            'data' => [
                'id' => 'INC-'.$ticket->id,
                'ticket_id' => (string) $ticket->id,
                'location' => $location,
                'notes' => $notes,
                'timestamp' => 'Just now',
            ],
        ], 201);
    }

    public function askAssistant(Request $request, OnlineUserPresenceService $presence): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User || in_array($admin->role, [UserRole::SecurityGuard, UserRole::MaintenanceStaff], true)) {
            return $this->forbiddenResponse('Campus AI permissions are required to use the assistant.');
        }

        $validated = $request->validate([
            'prompt' => ['required', 'string', 'min:2', 'max:2000'],
            'conversation_id' => ['nullable', 'string', 'max:64'],
            'agent' => ['nullable', 'string', 'max:64'],
        ]);

        // Delegate to KoAkademy's real role-gated AI Copilot agent when an LLM provider is configured & active.
        try {
            $aiAccess = app(\App\Services\Ai\AiAgentAccess::class);
            $aiSettings = app(\App\Services\Ai\AiSettingsService::class);
            $cfg = $aiSettings->get();
            $requestedAgent = isset($validated['agent']) && mb_trim((string) $validated['agent']) !== ''
                ? mb_trim((string) $validated['agent'])
                : 'admin_executive';

            if ((bool) ($cfg['enabled'] ?? false) && $aiAccess->isEnabled($requestedAgent, $admin)) {
                $copilotRequest = Request::create('/api/v1/ai/chat', 'POST', [
                    'agent' => $requestedAgent,
                    'message' => $validated['prompt'],
                    'conversation_id' => $validated['conversation_id'] ?? null,
                ]);
                $copilotRequest->setUserResolver(static fn (): User => $admin);
                $copilotRes = app(AiCopilotApiController::class)->chat(
                    $copilotRequest,
                    $aiAccess,
                    $aiSettings,
                    app(\App\Services\Ai\AiChatRunService::class),
                );
                if ($copilotRes->getStatusCode() === 200) {
                    $copilotData = $copilotRes->getData(true)['data'] ?? [];
                    if (filled($copilotData['answer'] ?? '') || ! empty($copilotData['pending_approvals'])) {
                        return response()->json([
                            'data' => array_merge($copilotData, [
                                'mode' => 'agent',
                            ]),
                        ]);
                    }
                }
            }
        } catch (Throwable) {
            // Fall back cleanly to deterministic real-time campus KPI briefing when no LLM key is configured.
        }

        $prompt = mb_trim((string) $validated['prompt']);
        $lower = mb_strtolower($prompt);

        $students = $this->safeCount(static fn (): int => Student::query()->count());
        $pendingEnrollments = $this->safeCount(static fn (): int => PendingEnrollment::query()->where(static function ($q): void {
            $q->whereNull('status')->orWhereIn('status', ['pending', 'submitted', 'for_review']);
        })->count());
        $uncleared = $this->safeCount(static fn (): int => StudentClearance::query()->where('is_cleared', false)->count());
        $activeHolds = $this->safeCount(static fn (): int => StudentHold::query()->where('status', StudentHold::StatusActive)->count());
        $openTickets = $this->safeCount(static fn (): int => HelpTicket::query()->whereNotIn('status', ['resolved', 'closed'])->count());
        $openTuitionReqs = $this->safeCount(static fn (): int => StudentTuitionUpdateRequest::query()->whereIn('status', StudentTuitionUpdateRequest::openStatuses())->count());
        $failedJobs = $this->safeCount(static fn (): int => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0);
        $inactiveRooms = $this->safeCount(static fn (): int => Schema::hasTable('rooms') ? Room::query()->where('is_active', false)->count() : 0);

        $totalAssessed = 0.0;
        $totalBalance = 0.0;
        try {
            $totalAssessed = (float) StudentTuition::query()->sum('overall_tuition');
            $totalBalance = (float) StudentTuition::query()->sum('total_balance');
        } catch (Throwable) {
        }
        $collected = max(0.0, $totalAssessed - $totalBalance);
        $rate = $totalAssessed > 0.0 ? (int) round(($collected / $totalAssessed) * 100.0) : 0;

        $onlineCount = 0;
        try {
            $onlineCount = count($presence->onlineUserIds());
        } catch (Throwable) {
        }

        $answer = match (true) {
            str_contains($lower, 'tuition') || str_contains($lower, 'finance') || str_contains($lower, 'collect') || str_contains($lower, 'balance') => "Tuition collection is currently at {$rate}% (₱".number_format($collected, 0).' collected of ₱'.number_format($totalAssessed, 0).', with ₱'.number_format($totalBalance, 0)." outstanding). There are {$openTuitionReqs} open tuition update request(s) and {$activeHolds} active student hold(s).",
            str_contains($lower, 'enroll') || str_contains($lower, 'clearance') || str_contains($lower, 'hold') || str_contains($lower, 'approval') => "There are {$pendingEnrollments} pending enrollment application(s), {$uncleared} uncleared student clearance(s), and {$activeHolds} active student hold(s) across {$students} total students. You can approve or release them directly in the Inbox tab.",
            str_contains($lower, 'server') || str_contains($lower, 'job') || str_contains($lower, 'health') || str_contains($lower, 'online') || str_contains($lower, 'ticket') => "Campus systems report {$failedJobs} failed queue job(s), {$onlineCount} user(s) online right now, and {$openTickets} open help desk ticket(s).".($failedJobs > 0 ? ' You can retry failed jobs from the Pulse Server Telemetry sheet.' : ' All core services look healthy.'),
            str_contains($lower, 'room') || str_contains($lower, 'facility') || str_contains($lower, 'class') => "There are currently {$inactiveRooms} room(s) marked unavailable. Open Rooms & Events on Pulse to toggle room availability on the go.",
            default => "Campus Briefing: {$students} students · {$rate}% tuition collected · {$pendingEnrollments} pending enrollments · {$activeHolds} active holds · {$openTickets} open tickets · {$failedJobs} failed jobs.",
        };

        return response()->json([
            'data' => [
                'answer' => $answer,
                'metrics' => [
                    ['label' => 'Students', 'value' => (string) $students],
                    ['label' => 'Collection', 'value' => "{$rate}%"],
                    ['label' => 'Inbox', 'value' => (string) ($pendingEnrollments + $uncleared + $openTickets)],
                ],
                'suggestions' => [
                    'Tuition & collection status',
                    'Pending enrollments & holds',
                    'Server health & open tickets',
                ],
            ],
        ]);
    }

    public function gradeReleaseSummary(Request $request, GradeReleaseService $gradeReleases): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User || ! $this->hasAcademicOrRegistrarAuthority($admin)) {
            return $this->forbiddenResponse('Academic or registrar administrator permissions are required to view grade release summaries.');
        }

        $q = mb_trim((string) $request->query('q', ''));
        $perPage = max(10, min(100, (int) $request->query('per_page', 25)));
        $page = max(1, (int) $request->query('page', 1));

        $query = Classes::query()
            ->with(['Faculty', 'Subject', 'class_enrollments.student']);

        if ($request->query('term') === 'current') {
            $query->currentAcademicPeriod();
        }

        if ($q !== '') {
            $like = '%'.mb_strtolower($q).'%';
            $query->where(static function ($nested) use ($like): void {
                $nested->whereRaw('LOWER(subject_code) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(section, \'\')) LIKE ?', [$like])
                    ->orWhereHas('Subject', static fn ($s) => $s->whereRaw('LOWER(title) LIKE ?', [$like]))
                    ->orWhereHas('Faculty', static fn ($f) => $f->whereRaw('LOWER(first_name) LIKE ?', [$like])->orWhereRaw('LOWER(last_name) LIKE ?', [$like]));
            });
        }

        $paginator = $query->latest('id')->paginate($perPage, ['*'], 'page', $page);
        $classes = $paginator->getCollection();

        if ($gradeReleases->requiresPublish()) {
            $allStudentIds = $classes
                ->flatMap(static fn (Classes $cls) => $cls->class_enrollments->pluck('student_id'))
                ->filter()
                ->map(static fn (mixed $id): int => (int) $id)
                ->unique()
                ->values()
                ->all();
            $gradeReleases->primeReleases($allStudentIds);
        }

        $items = $classes->map(static function (Classes $cls) use ($gradeReleases): array {
            $enrollments = $cls->class_enrollments;
            $studentIds = $enrollments->pluck('student_id')->filter()->unique()->values()->all();
            $total = count($studentIds);
            $graded = 0;
            $finalized = 0;

            if ($total > 0 && filled($cls->school_year) && $cls->semester !== null) {
                $classSubjectIds = array_values(array_unique(array_filter(array_map(
                    intval(...),
                    array_merge(
                        $cls->subject_id !== null ? [$cls->subject_id] : [],
                        is_array($cls->subject_ids) ? $cls->subject_ids : [],
                    ),
                ), static fn (int $id): bool => $id > 0)));
                $classCodes = collect(explode(',', (string) ($cls->subject_code ?? '')))
                    ->map(static fn (string $code): string => mb_strtoupper(mb_trim($code)))
                    ->filter()
                    ->all();

                $subjectEnrollments = SubjectEnrollment::withoutSchoolScope()
                    ->whereIn('student_id', $studentIds)
                    ->whereIn('school_year', $gradeReleases->yearVariants((string) $cls->school_year))
                    ->where('semester', (int) $cls->semester)
                    ->with(['subject' => static fn ($query) => $query->withoutSchoolScope()])
                    ->orderByDesc('id')
                    ->get()
                    ->groupBy('student_id');

                foreach ($enrollments->unique('student_id') as $ce) {
                    $student = $ce->student;
                    if (! $student instanceof Student) {
                        continue;
                    }

                    $studentSubjects = $subjectEnrollments->get($student->id, collect());
                    $matched = $studentSubjects->first(
                        static fn (SubjectEnrollment $row): bool => $row->class_id !== null && (int) $row->class_id === (int) $cls->id,
                    );
                    if (! $matched && $classSubjectIds !== []) {
                        $matched = $studentSubjects->first(
                            static fn (SubjectEnrollment $row): bool => $row->subject_id !== null && in_array((int) $row->subject_id, $classSubjectIds, true),
                        );
                    }
                    if (! $matched && $classCodes !== []) {
                        $matched = $studentSubjects->first(static function (SubjectEnrollment $row) use ($classCodes): bool {
                            $code = mb_strtoupper(mb_trim((string) ($row->subject?->code ?? $row->external_subject_code ?? '')));

                            return $code !== '' && in_array($code, $classCodes, true);
                        });
                    }

                    if ($matched instanceof SubjectEnrollment) {
                        $hasGrade = $matched->grade !== null || $matched->grade_symbol !== null;
                        if ($hasGrade) {
                            $graded++;
                        }
                        if (! $gradeReleases->requiresPublish()) {
                            if ($hasGrade) {
                                $finalized++;
                            }
                        } else {
                            $releases = $gradeReleases->releases($student);
                            $release = $releases->get($gradeReleases->key($cls->school_year, $cls->semester));
                            $snap = $release?->snapshot['subjects'][(string) $matched->id] ?? null;
                            if (is_array($snap) && (($snap['grade'] ?? null) !== null || ($snap['grade_symbol'] ?? null) !== null)) {
                                $finalized++;
                            }
                        }
                    }
                }
            }

            $isPublished = $total > 0 && $finalized >= $total;

            return [
                'id' => (string) $cls->id,
                'subject_code' => (string) ($cls->subject_code ?? 'CLASS'),
                'subject_title' => (string) ($cls->Subject?->title ?? $cls->subject_code ?? 'Class'),
                'section' => (string) ($cls->section ?? 'Section A'),
                'faculty_name' => (string) ($cls->Faculty?->full_name ?? 'TBA'),
                'school_year' => $cls->school_year,
                'semester' => $cls->semester,
                'enrolled_count' => $total,
                'graded_count' => $graded,
                'finalized_count' => $finalized,
                'is_published' => $isPublished,
            ];
        })->values()->all();

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function classGradeReleaseStatus(Request $request, int $classId, ClassGradeReleaseStatusService $status): JsonResponse
    {
        if (! $this->requireAcademicOrRegistrarAdmin($request) instanceof User) {
            return $this->forbiddenResponse('Academic or registrar administrator permissions are required to view class grade release status.');
        }

        $class = Classes::query()->find($classId);
        if (! $class instanceof Classes) {
            return response()->json(['error' => true, 'message' => 'Class not found.'], 404);
        }

        return response()->json(['data' => $status->summarize($class)]);
    }

    public function publishClassGrades(
        Request $request,
        int $classId,
        GradeReleaseService $gradeReleases,
        GradeReleaseNotificationService $notifications,
    ): JsonResponse {
        $admin = $this->requireAcademicOrRegistrarAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbiddenResponse('Academic or registrar administrator permissions are required to publish class grades.');
        }

        $validated = $request->validate([
            'force' => ['nullable', 'boolean'],
            'correction_reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $cls = Classes::query()->with('class_enrollments.student')->find($classId);
        if (! $cls instanceof Classes) {
            return response()->json(['error' => true, 'message' => 'Class not found.'], 404);
        }

        $force = (bool) ($validated['force'] ?? true);
        $correctionReason = $validated['correction_reason'] ?? 'Published via class grade release';
        $schoolYear = (string) ($cls->school_year ?? '');
        $semester = (int) ($cls->semester ?? 0);

        $publishedCount = 0;
        $alreadyPublishedCount = 0;
        $skippedCount = 0;

        if ($schoolYear !== '' && $semester >= 1 && $semester <= 3) {
            foreach ($cls->class_enrollments->unique('student_id') as $ce) {
                $student = $ce->student;
                if (! $student instanceof Student || $student->trashed()) {
                    $skippedCount++;

                    continue;
                }

                try {
                    $result = DB::transaction(function () use ($student, $schoolYear, $semester, $admin, $correctionReason, $force, $gradeReleases, $notifications): array {
                        $result = $gradeReleases->publish($student, $schoolYear, $semester, $admin, $correctionReason, $force);
                        if ($result['changed'] && $gradeReleases->canViewPeriod($student, $schoolYear, $semester)) {
                            DB::afterCommit(fn () => $notifications->send($result['release'], $student));
                        }

                        return $result;
                    });

                    if ($result['changed']) {
                        $publishedCount++;
                    } else {
                        $alreadyPublishedCount++;
                    }
                } catch (ValidationException) {
                    $skippedCount++;
                }
            }
        }

        return response()->json([
            'message' => "Published grades for {$cls->subject_code} ({$publishedCount} newly published, {$alreadyPublishedCount} unchanged, {$skippedCount} skipped).",
            'data' => [
                'id' => (string) $cls->id,
                'published_count' => $publishedCount,
                'already_published_count' => $alreadyPublishedCount,
                'skipped_count' => $skippedCount,
                'is_published' => $skippedCount === 0,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeTicket(HelpTicket $ticket): array
    {
        return [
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

    /** @return array<string, mixed> */
    private function serializeGateLog(CampusGateLog $log): array
    {
        return [
            'id' => (string) $log->id,
            'student_id' => (string) ($log->student_number ?? ''),
            'student_db_id' => $log->student_id !== null ? (string) $log->student_id : null,
            'full_name' => (string) ($log->student_name ?? 'Unknown'),
            'email' => (string) ($log->email ?? ''),
            'program' => (string) ($log->metadata['program'] ?? 'Student'),
            'direction' => (string) $log->direction,
            'gate_label' => (string) $log->gate_label,
            'checkpoint_type' => (string) $log->checkpoint_type,
            'status' => (string) $log->status,
            'note' => (string) ($log->note ?? ''),
            'guard_id' => $log->recorded_by !== null ? (string) $log->recorded_by : null,
            'guard_name' => $log->relationLoaded('guardUser') ? $log->guardUser?->name : null,
            'scanned_at' => $log->scanned_at?->toIso8601String(),
            'synced_at' => $log->synced_at?->toIso8601String(),
            'client_scan_id' => $log->client_scan_id,
        ];
    }

    /**
     * @return array{key: string, title: string, subtitle: string, highlights: list<array{label: string, value: string}>}
     */
    private function buildRoleDeskSummary(
        string $roleValue,
        int $activeStudents,
        int $activeFaculty,
        int $activeClasses,
        int $pendingApprovals,
        int $openTickets,
        int $collectionRate,
        int $openTuitionRequests,
        int $activeHolds,
        int $activeRooms,
        int $failedJobs,
        int $onlineTotal,
    ): array {
        $role = mb_strtolower($roleValue);

        if (str_contains($role, 'registrar')) {
            return [
                'key' => 'registrar',
                'title' => 'Registrar Desk',
                'subtitle' => 'Enrollments, clearances & student records',
                'highlights' => [
                    ['label' => 'Pending Queue', 'value' => (string) $pendingApprovals],
                    ['label' => 'Active Holds', 'value' => (string) $activeHolds],
                    ['label' => 'Students', 'value' => (string) $activeStudents],
                ],
            ];
        }

        if (str_contains($role, 'cashier') || str_contains($role, 'account') || str_contains($role, 'bursar')) {
            return [
                'key' => 'accounting',
                'title' => 'Accounting Desk',
                'subtitle' => 'Tuition collection, requests & holds',
                'highlights' => [
                    ['label' => 'Collection', 'value' => "{$collectionRate}%"],
                    ['label' => 'Tuition Reqs', 'value' => (string) $openTuitionRequests],
                    ['label' => 'Active Holds', 'value' => (string) $activeHolds],
                ],
            ];
        }

        if (str_contains($role, 'dean') || str_contains($role, 'chair') || str_contains($role, 'department')) {
            return [
                'key' => 'academic',
                'title' => 'Academic Desk',
                'subtitle' => 'Classes, faculty load & room readiness',
                'highlights' => [
                    ['label' => 'Classes', 'value' => (string) $activeClasses],
                    ['label' => 'Faculty', 'value' => (string) $activeFaculty],
                    ['label' => 'Active Rooms', 'value' => (string) $activeRooms],
                ],
            ];
        }

        if (str_contains($role, 'it_') || str_contains($role, 'developer')) {
            return [
                'key' => 'it_admin',
                'title' => 'IT Command Desk',
                'subtitle' => 'Live traffic, queue health & support',
                'highlights' => [
                    ['label' => 'Online Now', 'value' => (string) $onlineTotal],
                    ['label' => 'Failed Jobs', 'value' => (string) $failedJobs],
                    ['label' => 'Open Tickets', 'value' => (string) $openTickets],
                ],
            ];
        }

        if (str_contains($role, 'student_affairs') || str_contains($role, 'guidance')) {
            return [
                'key' => 'student_affairs',
                'title' => 'Student Affairs Desk',
                'subtitle' => 'Support tickets, holds & campus life',
                'highlights' => [
                    ['label' => 'Open Tickets', 'value' => (string) $openTickets],
                    ['label' => 'Active Holds', 'value' => (string) $activeHolds],
                    ['label' => 'Students', 'value' => (string) $activeStudents],
                ],
            ];
        }

        return [
            'key' => 'executive',
            'title' => 'Executive Desk',
            'subtitle' => 'Institution-wide pulse across academics & finance',
            'highlights' => [
                ['label' => 'Collection', 'value' => "{$collectionRate}%"],
                ['label' => 'Pending Queue', 'value' => (string) $pendingApprovals],
                ['label' => 'Active Rooms', 'value' => (string) $activeRooms],
            ],
        ];
    }

    /**
     * @param  array<int, bool>  $onlineIdLookup
     * @return array<string, mixed>
     */
    private function serializeManagedUser(User $u, array $onlineIdLookup, ?User $actingAdmin = null): array
    {
        $departmentName = ($u->relationLoaded('departmentRelation') ? $u->departmentRelation?->name : null)
            ?? (is_string($u->getRawOriginal('department')) && mb_trim($u->getRawOriginal('department')) !== ''
                ? mb_trim($u->getRawOriginal('department'))
                : '');
        $canEdit = $actingAdmin instanceof User ? ($actingAdmin->is($u) || $actingAdmin->hasHigherAuthorityThan($u)) : true;
        $canDelete = $actingAdmin instanceof User ? (! $actingAdmin->is($u) && $actingAdmin->hasHigherAuthorityThan($u)) : false;

        return [
            'id' => (string) $u->id,
            'name' => (string) $u->name,
            'email' => (string) $u->email,
            'role' => (string) ($u->role?->value ?? 'user'),
            'role_label' => (string) ($u->role?->getLabel() ?? 'User'),
            'phone' => (string) ($u->phone ?? ''),
            'department_id' => $u->department_id !== null ? (string) $u->department_id : '',
            'department' => (string) $departmentName,
            'position' => (string) ($u->position ?? ''),
            'is_online' => isset($onlineIdLookup[(int) $u->id]),
            'last_platform' => (string) ($u->last_client_platform ?? ''),
            'last_app_version' => (string) ($u->last_app_version ?? ''),
            'last_desktop_version' => (string) ($u->last_desktop_version ?? ''),
            'is_suspended' => $u->suspended_at !== null,
            'is_deleted' => $u->trashed(),
            'email_verified' => $u->hasVerifiedEmail(),
            'two_factor_enabled' => (bool) ($u->security_two_factor_enabled ?? false),
            'last_active_at' => $u->last_active_at?->diffForHumans() ?? ($u->updated_at?->diffForHumans() ?? 'Never'),
            'active_tokens' => (int) ($u->tokens_count ?? 0),
            'can_edit' => $canEdit,
            'can_delete' => $canDelete,
        ];
    }

    private function requireAdmin(Request $request): ?User
    {
        $user = $request->user();

        return ($user instanceof User && ($user->role?->canAccessAdminPortal() ?? false)) ? $user : null;
    }

    /**
     * Resolve coarse-grained mobile admin portal permissions for UI navigation & action gating.
     *
     * @return list<string>
     */
    private function resolveAdminPermissions(User $user): array
    {
        $role = $user->role;
        $isSystemAdmin = in_array($role, [
            UserRole::Developer,
            UserRole::SuperAdmin,
            UserRole::Admin,
            UserRole::President,
            UserRole::VicePresident,
        ], true);
        $isItSupport = $role === UserRole::ITSupport;
        $isFinance = $this->hasFinanceAuthority($user);
        $canViewFinance = $isFinance || $user->can('view_tuition_fees');
        $isAcademicOrRegistrar = $this->hasAcademicOrRegistrarAuthority($user);
        $isStudentAffairs = in_array($role, [
            UserRole::StudentAffairsOfficer,
            UserRole::GuidanceCounselor,
        ], true);
        $isHr = $role === UserRole::HRManager;
        $isSecurityOrMaintenance = in_array($role, [
            UserRole::SecurityGuard,
            UserRole::MaintenanceStaff,
        ], true);

        $permissions = ['view_dashboard', 'gate_verification', 'report_field_issues'];

        if (! $isSecurityOrMaintenance) {
            $permissions[] = 'use_campus_ai';
            $permissions[] = 'view_reports';
        }
        if ($isSystemAdmin || $isAcademicOrRegistrar || $isFinance || $isStudentAffairs) {
            $permissions[] = 'manage_approvals';
        }
        if ($isFinance) {
            $permissions[] = 'manage_tuition_requests';
            $permissions[] = 'record_payments';
        }
        if ($canViewFinance) {
            $permissions[] = 'view_finance';
        }
        if ($isAcademicOrRegistrar || $isStudentAffairs) {
            $permissions[] = 'manage_students';
            $permissions[] = 'manage_events';
        }
        if ($isAcademicOrRegistrar) {
            $permissions[] = 'manage_classes';
            $permissions[] = 'manage_schedules';
            $permissions[] = 'manage_documents';
            $permissions[] = 'manage_departments';
            $permissions[] = 'publish_grade_releases';
        }
        if ($isAcademicOrRegistrar || $isFinance || $isStudentAffairs) {
            $permissions[] = 'manage_holds';
        }
        if ($isAcademicOrRegistrar || $isHr) {
            $permissions[] = 'manage_faculty';
        }
        if ($isAcademicOrRegistrar || $role === UserRole::MaintenanceStaff) {
            $permissions[] = 'manage_rooms';
        }
        if ($isSystemAdmin || $isItSupport || ($role?->getManageableRoles() ?? []) !== []) {
            $permissions[] = 'manage_users';
        }
        if ($isSystemAdmin || $isAcademicOrRegistrar || $isStudentAffairs || $isItSupport) {
            $permissions[] = 'send_push_notifications';
        }
        if ($isSystemAdmin) {
            $permissions[] = 'manage_system_operations';
            $permissions[] = 'manage_maintenance_mode';
            $permissions[] = 'manage_feature_toggles';
            $permissions[] = 'manage_academic_term';
        }
        if ($isSystemAdmin || $isItSupport) {
            $permissions[] = 'retry_failed_jobs';
        }
        if ($isSystemAdmin || $isItSupport || $isAcademicOrRegistrar || $isFinance) {
            $permissions[] = 'view_audit_logs';
        }
        if ($isSystemAdmin || $isItSupport || $isStudentAffairs || $isAcademicOrRegistrar || $isFinance) {
            $permissions[] = 'manage_tickets';
        }

        return array_values(array_unique($permissions));
    }

    private function requireSystemAdmin(Request $request, bool $allowItSupport = false): ?User
    {
        $user = $this->requireAdmin($request);
        if (! $user instanceof User) {
            return null;
        }

        $allowed = [
            UserRole::Developer,
            UserRole::SuperAdmin,
            UserRole::Admin,
            UserRole::President,
            UserRole::VicePresident,
        ];
        if ($allowItSupport) {
            $allowed[] = UserRole::ITSupport;
        }

        return in_array($user->role, $allowed, true) ? $user : null;
    }

    private function hasSystemAdminAuthority(User $user): bool
    {
        return in_array($user->role, [
            UserRole::Developer,
            UserRole::SuperAdmin,
            UserRole::Admin,
            UserRole::President,
            UserRole::VicePresident,
        ], true);
    }

    private function hasStudentAffairsAuthority(User $user): bool
    {
        return in_array($user->role, [
            UserRole::StudentAffairsOfficer,
            UserRole::GuidanceCounselor,
        ], true);
    }

    private function hasTicketAuthority(User $user): bool
    {
        return $this->hasSystemAdminAuthority($user)
            || $user->role === UserRole::ITSupport
            || $this->hasStudentAffairsAuthority($user)
            || $this->hasAcademicOrRegistrarAuthority($user)
            || $this->hasFinanceAuthority($user);
    }

    private function hasUserManagementAuthority(User $user): bool
    {
        return $this->hasSystemAdminAuthority($user)
            || $user->role === UserRole::ITSupport
            || ($user->role?->getManageableRoles() ?? []) !== [];
    }

    private function hasStudentDirectoryAuthority(User $user): bool
    {
        return $this->hasSystemAdminAuthority($user)
            || $this->hasAcademicOrRegistrarAuthority($user)
            || $this->hasFinanceAuthority($user)
            || $this->hasStudentAffairsAuthority($user)
            || $user->can('ViewAny:Student');
    }

    private function hasClearanceOrHoldAuthority(User $user, ?string $office = null): bool
    {
        if ($this->hasSystemAdminAuthority($user)) {
            return true;
        }

        if ($office !== null && in_array(mb_strtolower(mb_trim($office)), ['accounting', 'finance', 'bursar', 'cashier'], true)) {
            return $this->hasFinanceAuthority($user);
        }

        return $this->hasAcademicOrRegistrarAuthority($user)
            || $this->hasFinanceAuthority($user)
            || $this->hasStudentAffairsAuthority($user);
    }

    private function hasFinanceAuthority(User $user): bool
    {
        return ($user->role?->isFinance() ?? false)
            || $this->hasSystemAdminAuthority($user)
            || $user->can('manage_tuition_fees');
    }

    private function hasAcademicOrRegistrarAuthority(User $user): bool
    {
        return ($user->role?->isAdministrative() ?? false)
            || in_array($user->role, [UserRole::Registrar, UserRole::AssistantRegistrar], true);
    }

    private function requireAcademicOrRegistrarAdmin(Request $request): ?User
    {
        $user = $this->requireAdmin($request);

        return ($user instanceof User && $this->hasAcademicOrRegistrarAuthority($user)) ? $user : null;
    }

    private function forbiddenResponse(string $message = 'Administrator permissions are required to access this endpoint.'): JsonResponse
    {
        return response()->json([
            'error' => true,
            'message' => $message,
            'code' => 'FORBIDDEN',
        ], 403);
    }

    private function insufficientAuthorityResponse(string $message): JsonResponse
    {
        return response()->json([
            'error' => true,
            'message' => $message,
            'code' => 'INSUFFICIENT_AUTHORITY',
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
