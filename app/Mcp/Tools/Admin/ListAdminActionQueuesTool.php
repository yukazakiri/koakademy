<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Enums\CredentialRequestStatus;
use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Mcp\Resources\Apps\AdminApprovalQueueApp;
use App\Models\Classes;
use App\Models\EnrollmentLoadChange;
use App\Models\HelpTicket;
use App\Models\Student;
use App\Models\StudentCredentialRequest;
use App\Models\StudentDocumentRecord;
use App\Models\StudentEnrollment;
use App\Models\StudentHold;
use App\Models\StudentTuitionUpdateRequest;
use App\Services\EnrollmentPipelineService;
use App\Services\GeneralSettingsService;
use App\Services\Scheduling\ScheduleConflictService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Schema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Aggregate all pending administrative operational queues in the active school (enrollments, tuition update requests, credential requests, load changes, document reviews, active holds, open help tickets, and schedule conflicts) filtered to queues the caller is permitted to inspect.')]
#[IsReadOnly]
#[RendersApp(resource: AdminApprovalQueueApp::class)]
final class ListAdminActionQueuesTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private ?GeneralSettingsService $settings = null,
        private ?EnrollmentPipelineService $pipeline = null,
        private ?ScheduleConflictService $conflictService = null,
    ) {
        $this->settings ??= app(GeneralSettingsService::class);
        $this->pipeline ??= app(EnrollmentPipelineService::class);
        $this->conflictService ??= app(ScheduleConflictService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin();
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireAdmin($request);
        $school = $this->school();

        $validated = $request->validate([
            'limit_per_queue' => ['nullable', 'integer', 'min:1', 'max:25'],
        ]);

        $limit = (int) ($validated['limit_per_queue'] ?? 10);
        $schoolYear = $this->settings->getCurrentSchoolYearString();
        $semester = $this->settings->getCurrentSemester();
        $isSuper = $this->isPlatformSuperAdmin($user);
        $scopedDepartmentId = $this->isDepartmentScopedRole($user) ? $this->resolveScopedDepartmentId($user) : null;

        $schoolStudentIds = Student::query()
            ->withoutSchoolScope()
            ->where('school_id', $school->id)
            ->when($scopedDepartmentId !== null, fn ($q) => $q->whereHas('Course', fn ($c) => $c->withoutSchoolScope()->where('department_id', $scopedDepartmentId)))
            ->select('id');

        $queues = [];

        if ($isSuper || $user->can('ViewAny:StudentEnrollment')) {
            $pendingEnrollQuery = StudentEnrollment::query()
                ->withoutSchoolScope()
                ->where('school_id', $school->id)
                ->forAcademicPeriod($schoolYear, $semester)
                ->whereNotIn('status', [
                    $this->pipeline->getCashierVerifiedStatus(),
                    'enrolled',
                    'completed',
                    'rejected',
                    'cancelled',
                    ...$this->pipeline->getEnrolledStatuses(),
                ])
                ->when($scopedDepartmentId !== null, fn ($q) => $q->whereHas('course', fn ($c) => $c->withoutSchoolScope()->where('department_id', $scopedDepartmentId)));

            $queues['pending_enrollments'] = [
                'pending_count' => (clone $pendingEnrollQuery)->count(),
                'items' => (clone $pendingEnrollQuery)
                    ->with(['student:id,student_id,first_name,last_name', 'course:id,code'])
                    ->latest('id')
                    ->limit($limit)
                    ->get()
                    ->map(fn (StudentEnrollment $e): array => [
                        'id' => $e->id,
                        'summary' => ($e->student?->full_name ?? "Student #{$e->student_id}").' — '.($e->course?->code ?? 'N/A'),
                        'status' => (string) $e->status,
                        'created_at' => $e->created_at?->toIso8601String(),
                    ])
                    ->values()
                    ->all(),
            ];

            if (Schema::hasTable('enrollment_load_changes')) {
                $loadQuery = EnrollmentLoadChange::query()
                    ->where('status', EnrollmentLoadChange::StatusPending)
                    ->whereHas('enrollment', fn ($q) => $q->withoutSchoolScope()->where('school_id', $school->id));

                $queues['pending_load_changes'] = [
                    'pending_count' => (clone $loadQuery)->count(),
                    'items' => (clone $loadQuery)
                        ->with(['enrollment.student:id,first_name,last_name'])
                        ->latest('id')
                        ->limit($limit)
                        ->get()
                        ->map(fn (EnrollmentLoadChange $c): array => [
                            'id' => $c->id,
                            'enrollment_id' => $c->student_enrollment_id,
                            'summary' => ($c->enrollment?->student?->full_name ?? 'Student')." ({$c->change_type})",
                            'status' => (string) $c->status,
                            'created_at' => $c->created_at?->toIso8601String(),
                        ])
                        ->values()
                        ->all(),
                ];
            }
        }

        if ($isSuper || $user->can('View:Cashier') || $user->can('view_tuition_fees') || $user->can('view_payments')) {
            if (Schema::hasTable('student_tuition_update_requests')) {
                $tuitionReqQuery = StudentTuitionUpdateRequest::query()
                    ->whereIn('student_id', $schoolStudentIds)
                    ->whereIn('status', [
                        StudentTuitionUpdateRequest::StatusPending,
                        StudentTuitionUpdateRequest::StatusInReview,
                    ]);

                $queues['tuition_update_requests'] = [
                    'pending_count' => (clone $tuitionReqQuery)->count(),
                    'items' => (clone $tuitionReqQuery)
                        ->with('student:id,student_id,first_name,last_name')
                        ->latest('id')
                        ->limit($limit)
                        ->get()
                        ->map(fn (StudentTuitionUpdateRequest $r): array => [
                            'id' => $r->id,
                            'summary' => ($r->student?->full_name ?? "Student #{$r->student_id}")." — {$r->concern_type}",
                            'status' => (string) $r->status,
                            'amount' => $r->amount !== null ? (float) $r->amount : null,
                            'created_at' => $r->created_at?->toIso8601String(),
                        ])
                        ->values()
                        ->all(),
                ];
            }
        }

        if ($isSuper || $user->can('ViewAny:Student') || $user->can('ViewAny:StudentEnrollment')) {
            if (Schema::hasTable('student_credential_requests')) {
                $credQuery = StudentCredentialRequest::query()
                    ->whereIn('student_id', $schoolStudentIds)
                    ->whereIn('status', [
                        CredentialRequestStatus::Pending->value,
                        CredentialRequestStatus::Processing->value,
                        CredentialRequestStatus::ReadyForPickup->value,
                    ]);

                $queues['credential_requests'] = [
                    'pending_count' => (clone $credQuery)->count(),
                    'items' => (clone $credQuery)
                        ->with('student:id,student_id,first_name,last_name')
                        ->latest('id')
                        ->limit($limit)
                        ->get()
                        ->map(fn (StudentCredentialRequest $r): array => [
                            'id' => $r->id,
                            'summary' => ($r->student?->full_name ?? "Student #{$r->student_id}").' — '.$r->credential_type->value,
                            'status' => $r->status->value,
                            'created_at' => $r->created_at?->toIso8601String(),
                        ])
                        ->values()
                        ->all(),
                ];
            }

            if (Schema::hasTable('student_document_records')) {
                $docQuery = StudentDocumentRecord::query()
                    ->where('school_id', $school->id)
                    ->whereIn('student_id', $schoolStudentIds)
                    ->where('status', StudentDocumentRecord::StatusPendingReview);

                $queues['student_documents_pending_review'] = [
                    'pending_count' => (clone $docQuery)->count(),
                    'items' => (clone $docQuery)
                        ->with('student:id,student_id,first_name,last_name')
                        ->latest('id')
                        ->limit($limit)
                        ->get()
                        ->map(fn (StudentDocumentRecord $d): array => [
                            'id' => $d->id,
                            'student_id' => $d->student_id,
                            'document_key' => $d->document_key,
                            'document_type' => $d->document_key,
                            'summary' => ($d->student?->full_name ?? "Student #{$d->student_id}")." — {$d->document_key}",
                            'status' => (string) $d->status,
                        ])
                        ->values()
                        ->all(),
                ];
            }

            if (Schema::hasTable('student_holds')) {
                $holdQuery = StudentHold::query()
                    ->whereIn('student_id', $schoolStudentIds)
                    ->active();

                $queues['active_student_holds'] = [
                    'pending_count' => (clone $holdQuery)->count(),
                    'items' => (clone $holdQuery)
                        ->with('student:id,student_id,first_name,last_name')
                        ->latest('placed_at')
                        ->limit($limit)
                        ->get()
                        ->map(fn (StudentHold $h): array => [
                            'id' => $h->id,
                            'student_id' => $h->student_id,
                            'summary' => ($h->student?->full_name ?? "Student #{$h->student_id}")." — {$h->title}",
                            'status' => "{$h->office} ({$h->severity})",
                        ])
                        ->values()
                        ->all(),
                ];
            }
        }

        if ($isSuper || $user->can('ViewAny:Classes')) {
            $classes = Classes::query()
                ->withoutSchoolScope()
                ->where('school_id', $school->id)
                ->forAcademicPeriod($schoolYear, $semester)
                ->with(['Faculty', 'Schedule.room'])
                ->get();
            $conflicts = $this->conflictService->detectConflictsForClasses($classes, policy: $this->settings->getSchedulingConfig());

            $queues['schedule_conflicts'] = [
                'pending_count' => count($conflicts),
                'items' => collect($conflicts)->take($limit)->map(fn (array $c): array => [
                    'schedule_1_id' => $c['schedule_1_id'],
                    'schedule_2_id' => $c['schedule_2_id'],
                    'summary' => "{$c['class_1']['subject_code']} ({$c['class_1']['section']}) vs {$c['class_2']['subject_code']} ({$c['class_2']['section']})",
                    'status' => implode(',', (array) ($c['conflict_types'] ?? [$c['conflict_type']]))." · {$c['day']} {$c['time']}",
                ])->values()->all(),
            ];
        }

        if (Schema::hasTable('help_tickets')) {
            $ticketQuery = HelpTicket::query()
                ->whereIn('status', ['open', 'in_progress'])
                ->whereHas('user', fn ($q) => $q->where('school_id', $school->id));

            $queues['open_help_tickets'] = [
                'pending_count' => (clone $ticketQuery)->count(),
                'items' => (clone $ticketQuery)
                    ->with('user:id,name,email')
                    ->latest('id')
                    ->limit($limit)
                    ->get()
                    ->map(fn (HelpTicket $t): array => [
                        'id' => $t->id,
                        'summary' => "#{$t->id}: {$t->subject}",
                        'status' => "{$t->status} ({$t->priority})",
                        'reporter' => $t->user?->name,
                    ])
                    ->values()
                    ->all(),
            ];
        }

        $totalPending = array_sum(array_map(static fn (array $q): int => (int) ($q['pending_count'] ?? 0), $queues));

        return Response::structured([
            'school' => [
                'id' => $school->id,
                'name' => $school->name,
                'code' => $school->code,
            ],
            'academic_period' => [
                'school_year' => $schoolYear,
                'semester' => $semester,
            ],
            'total_pending' => $totalPending,
            'queues' => $queues,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'limit_per_queue' => $schema->integer()->min(1)->max(25)->description('Maximum preview items returned per queue. Defaults to 10.'),
        ];
    }
}
