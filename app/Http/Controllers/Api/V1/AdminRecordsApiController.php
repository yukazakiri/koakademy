<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\StudentStatus;
use App\Enums\StudentType;
use App\Enums\UserRole;
use App\Finance\FinancePaymentChargeCatalog;
use App\Finance\RecordFinancePayment;
use App\Http\Controllers\Controller;
use App\Models\Classes;
use App\Models\ClassScheduleChange;
use App\Models\Course;
use App\Models\Department;
use App\Models\Event;
use App\Models\Faculty;
use App\Models\GeneralSetting;
use App\Models\PendingEnrollment;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\School;
use App\Models\ShsStrand;
use App\Models\ShsTrack;
use App\Models\StrandSubject;
use App\Models\Student;
use App\Models\StudentContact;
use App\Models\StudentCredentialRequest;
use App\Models\StudentDocumentRecord;
use App\Models\StudentEducationInfo;
use App\Models\StudentEnrollment;
use App\Models\StudentHold;
use App\Models\StudentParentsInfo;
use App\Models\StudentsPersonalInfo;
use App\Models\StudentTransaction;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\User;
use App\Services\ClassCurriculumPlacementService;
use App\Services\ClassScheduleChangeNotificationService;
use App\Services\EnrollmentBillingService;
use App\Services\GeneralSettingsService;
use App\Services\GradeReleaseService;
use App\Services\Scheduling\SchedulingService;
use App\Services\StudentChecklistService;
use App\Services\TransactionOriginResolver;
use App\Support\ScheduleDelivery;
use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Inventory\Models\InventoryProduct;
use Spatie\Activitylog\Models\Activity;
use Throwable;

final class AdminRecordsApiController extends Controller
{
    private const array OFFLINE_PROFILE_RULES = [
        'first_name' => ['required', 'string', 'max:100'],
        'middle_name' => ['nullable', 'string', 'max:100'],
        'last_name' => ['required', 'string', 'max:100'],
        'suffix' => ['nullable', 'string', 'max:20'],
        'email' => ['nullable', 'email', 'max:255'],
        'gender' => ['required', 'string', 'max:32'],
        'remarks' => ['nullable', 'string', 'max:1000'],
    ];

    public function overview(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $canStudents = $this->canViewStudentDirectory($admin);
        $canFaculty = $this->canViewFacultyDirectory($admin);
        $canEnrollments = $this->canViewEnrollments($admin);
        $canAcademic = $this->hasAcademicOrRegistrarAuthority($admin);
        $canHolds = $this->canManageHolds($admin);
        $canFinance = $this->canViewFinance($admin);
        $canUsers = $this->canViewUsers($admin);

        return response()->json([
            'data' => [
                'counts' => [
                    'students' => $canStudents ? $this->safeCount(static fn (): int => Student::query()->count()) : 0,
                    'faculty' => $canFaculty ? $this->safeCount(static fn (): int => Faculty::query()->count()) : 0,
                    'departments' => $canAcademic ? $this->safeCount(static fn (): int => Department::query()->count()) : 0,
                    'courses' => $canAcademic ? $this->safeCount(static fn (): int => Course::query()->count()) : 0,
                    'rooms' => $this->safeCount(static fn (): int => Room::query()->count()),
                    'events' => $this->safeCount(static fn (): int => Event::query()->count()),
                    'enrollments' => $canEnrollments ? $this->safeCount(static fn (): int => StudentEnrollment::query()->count()) : 0,
                    'pending_applicants' => $canAcademic ? $this->safeCount(static fn (): int => PendingEnrollment::query()->where(static function ($q): void {
                        $q->whereNull('status')->orWhereIn('status', ['pending', 'submitted', 'for_review']);
                    })->count()) : 0,
                    'pending_documents' => $canAcademic ? $this->safeCount(static fn (): int => Schema::hasTable('student_document_records')
                        ? StudentDocumentRecord::query()->where('status', StudentDocumentRecord::StatusPendingReview)->count()
                        : 0) : 0,
                    'open_credential_requests' => $canAcademic ? $this->safeCount(static fn (): int => Schema::hasTable('student_credential_requests')
                        ? StudentCredentialRequest::query()->open()->count()
                        : 0) : 0,
                    'active_holds' => $canHolds ? $this->safeCount(static fn (): int => StudentHold::query()->where('status', StudentHold::StatusActive)->count()) : 0,
                    'payments_today' => $canFinance ? $this->safeCount(static fn (): int => StudentTransaction::query()->whereDate('created_at', now()->toDateString())->count()) : 0,
                    'users' => $canUsers ? $this->safeCount(static fn (): int => User::query()->count()) : 0,
                ],
                'maintenance_mode' => (bool) (GeneralSetting::query()->first()?->school_portal_maintenance ?? false),
            ],
        ]);
    }

    public function faculty(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User || ! $this->canViewFacultyDirectory($admin)) {
            return $this->forbidden('Academic, registrar, or HR permissions are required to view faculty records.');
        }

        $q = mb_trim($request->string('q')->toString());
        $status = mb_trim($request->string('status')->toString());
        $perPage = max(10, min(100, (int) $request->query('per_page', 40)));
        $page = max(1, (int) $request->query('page', 1));

        $paginator = Faculty::query()
            ->withCount('classes')
            ->when($q !== '', static function ($builder) use ($q): void {
                $like = "%{$q}%";
                $builder->where(static function ($nested) use ($like): void {
                    $nested->where('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('email', 'like', $like)
                        ->orWhere('faculty_id_number', 'like', $like)
                        ->orWhere('department', 'like', $like);
                });
            })
            ->when($status !== '' && $status !== 'all', static fn ($builder) => $builder->where('status', $status))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->paginate($perPage, ['*'], 'page', $page);

        $rows = $paginator->getCollection()
            ->map(static fn (Faculty $f): array => [
                'id' => (string) $f->id,
                'faculty_id' => (string) ($f->faculty_id_number ?: $f->id),
                'full_name' => mb_trim(implode(' ', array_filter([$f->first_name, $f->middle_name, $f->last_name]))) ?: (string) $f->email,
                'email' => (string) ($f->email ?? ''),
                'phone' => (string) ($f->phone_number ?? ''),
                'department' => (string) ($f->department ?: 'General Faculty'),
                'position' => (string) ($f->position ?: 'Instructor'),
                'status' => (string) ($f->status ?: 'active'),
                'classes_count' => (int) ($f->classes_count ?? 0),
            ])
            ->values()
            ->all();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function updateFacultyStatus(Request $request, string $facultyId): JsonResponse
    {
        $admin = $this->requireAcademicOrRegistrarAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Academic or registrar permissions are required to update faculty status.');
        }

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:active,on_leave,inactive'],
        ]);

        $faculty = Faculty::query()->find($facultyId);
        if (! $faculty instanceof Faculty) {
            return response()->json(['error' => true, 'message' => 'Faculty record not found.'], 404);
        }

        $faculty->forceFill(['status' => (string) $validated['status']])->save();

        return response()->json([
            'message' => 'Faculty status updated to '.Str::headline((string) $validated['status']).'.',
            'data' => [
                'id' => (string) $faculty->id,
                'status' => (string) $faculty->status,
            ],
        ]);
    }

    public function departments(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User || ! $this->hasAcademicOrRegistrarAuthority($admin)) {
            return $this->forbidden('Academic or registrar administrator permissions are required to view departments.');
        }

        $q = mb_trim($request->string('q')->toString());
        $perPage = max(10, min(100, (int) $request->query('per_page', 40)));
        $page = max(1, (int) $request->query('page', 1));

        $paginator = Department::query()
            ->withCount(['courses', 'users'])
            ->when($q !== '', static function ($builder) use ($q): void {
                $like = "%{$q}%";
                $builder->where(static function ($nested) use ($like): void {
                    $nested->where('name', 'like', $like)
                        ->orWhere('code', 'like', $like)
                        ->orWhere('head_name', 'like', $like)
                        ->orWhere('location', 'like', $like);
                });
            })
            ->orderBy('name')
            ->paginate($perPage, ['*'], 'page', $page);

        $rows = $paginator->getCollection()
            ->map(static fn (Department $dept): array => [
                'id' => (string) $dept->id,
                'code' => (string) $dept->code,
                'name' => (string) $dept->name,
                'head_name' => (string) ($dept->head_name ?? ''),
                'head_email' => (string) ($dept->head_email ?? ''),
                'location' => (string) ($dept->location ?? ''),
                'phone' => (string) ($dept->phone ?? ''),
                'email' => (string) ($dept->email ?? ''),
                'is_active' => (bool) $dept->is_active,
                'courses_count' => (int) ($dept->courses_count ?? 0),
                'users_count' => (int) ($dept->users_count ?? 0),
            ])
            ->values()
            ->all();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function storeDepartment(Request $request): JsonResponse
    {
        $admin = $this->requireAcademicOrRegistrarAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Academic administrator permissions are required to create departments.');
        }

        $schoolId = $admin->school_id ?? School::query()->value('id');
        $validated = $request->validate([
            'code' => [
                'required',
                'string',
                'min:2',
                'max:20',
                Rule::unique('departments', 'code')->where(static fn ($q) => $q->where('school_id', $schoolId)),
            ],
            'name' => ['required', 'string', 'min:2', 'max:140'],
            'head_name' => ['nullable', 'string', 'max:120'],
            'location' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:140'],
            'phone' => ['nullable', 'string', 'max:40'],
        ]);

        $dept = Department::query()->create([
            'school_id' => $schoolId,
            'code' => mb_strtoupper(mb_trim((string) $validated['code'])),
            'name' => mb_trim((string) $validated['name']),
            'head_name' => isset($validated['head_name']) ? mb_trim((string) $validated['head_name']) : null,
            'location' => isset($validated['location']) ? mb_trim((string) $validated['location']) : null,
            'email' => isset($validated['email']) ? mb_trim((string) $validated['email']) : null,
            'phone' => isset($validated['phone']) ? mb_trim((string) $validated['phone']) : null,
            'is_active' => true,
        ]);

        return response()->json([
            'message' => "Department {$dept->code} created.",
            'data' => [
                'id' => (string) $dept->id,
                'code' => (string) $dept->code,
                'name' => (string) $dept->name,
                'head_name' => (string) ($dept->head_name ?? ''),
                'location' => (string) ($dept->location ?? ''),
                'email' => (string) ($dept->email ?? ''),
                'phone' => (string) ($dept->phone ?? ''),
                'is_active' => (bool) $dept->is_active,
                'courses_count' => 0,
                'users_count' => 0,
            ],
        ], 201);
    }

    public function updateDepartment(Request $request, Department $department): JsonResponse
    {
        $admin = $this->requireAcademicOrRegistrarAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Academic administrator permissions are required to update departments.');
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:140'],
            'head_name' => ['nullable', 'string', 'max:120'],
            'location' => ['nullable', 'string', 'max:120'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $department->fill($validated)->save();

        return response()->json([
            'message' => "Department {$department->code} updated.",
            'data' => [
                'id' => (string) $department->id,
                'code' => (string) $department->code,
                'name' => (string) $department->name,
                'head_name' => (string) ($department->head_name ?? ''),
                'location' => (string) ($department->location ?? ''),
                'is_active' => (bool) $department->is_active,
            ],
        ]);
    }

    public function courses(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User || ! $this->hasAcademicOrRegistrarAuthority($admin)) {
            return $this->forbidden('Academic or registrar administrator permissions are required to view courses.');
        }

        $q = mb_trim($request->string('q')->toString());
        $perPage = max(10, min(100, (int) $request->query('per_page', 40)));
        $page = max(1, (int) $request->query('page', 1));

        $paginator = Course::query()
            ->withCount(['students', 'subjects'])
            ->when($q !== '', static function ($builder) use ($q): void {
                $like = "%{$q}%";
                $builder->where(static function ($nested) use ($like): void {
                    $nested->where('code', 'like', $like)
                        ->orWhere('title', 'like', $like);
                });
            })
            ->orderBy('code')
            ->paginate($perPage, ['*'], 'page', $page);

        $rows = $paginator->getCollection()
            ->map(static fn (Course $course): array => [
                'id' => (string) $course->id,
                'code' => (string) $course->code,
                'title' => (string) $course->title,
                'units' => (int) ($course->units ?? 0),
                'year_level' => (int) ($course->year_level ?? 1),
                'is_active' => (bool) ($course->is_active ?? true),
                'students_count' => (int) ($course->students_count ?? 0),
                'subjects_count' => (int) ($course->subjects_count ?? 0),
            ])
            ->values()
            ->all();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function storeRoom(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'building' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', 'string', 'max:50'],
            'capacity' => ['required', 'integer', 'min:1', 'max:2000'],
        ]);

        $schoolId = $admin->school_id ?? School::query()->value('id');
        $name = mb_trim((string) $validated['name']);
        $room = Room::query()->create([
            'school_id' => $schoolId,
            'name' => $name,
            'class_code' => Str::upper(Str::slug($name, '')),
            'building' => isset($validated['building']) ? mb_trim((string) $validated['building']) : 'Main Building',
            'type' => isset($validated['type']) ? mb_trim((string) $validated['type']) : 'Classroom',
            'capacity' => (int) $validated['capacity'],
            'is_active' => true,
        ]);

        return response()->json([
            'message' => "Room {$room->name} added.",
            'data' => [
                'id' => (string) $room->id,
                'name' => (string) $room->name,
                'building' => (string) ($room->building ?? 'Main Building'),
                'type' => (string) ($room->type ?? 'Classroom'),
                'capacity' => (int) ($room->capacity ?? 40),
                'is_active' => (bool) $room->is_active,
                'classes_count' => 0,
            ],
        ], 201);
    }

    public function storeEvent(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $validated = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:180'],
            'category' => ['nullable', 'string', 'max:60'],
            'location' => ['nullable', 'string', 'max:140'],
            'start_datetime' => ['nullable', 'date'],
            'max_attendees' => ['nullable', 'integer', 'min:0', 'max:10000'],
        ]);

        $start = isset($validated['start_datetime'])
            ? Carbon::parse((string) $validated['start_datetime'])
            : now()->addDays(2)->setTime(9, 0);

        $event = Event::query()->create([
            'title' => mb_trim((string) $validated['title']),
            'category' => mb_trim((string) ($validated['category'] ?? 'Campus')),
            'type' => mb_trim((string) ($validated['category'] ?? 'Campus')),
            'location' => mb_trim((string) ($validated['location'] ?? 'Main Auditorium')),
            'start_datetime' => $start,
            'end_datetime' => $start->copy()->addHours(2),
            'is_all_day' => false,
            'max_attendees' => (int) ($validated['max_attendees'] ?? 150),
            'requires_rsvp' => true,
            'status' => 'published',
            'visibility' => 'public',
            'created_by' => $admin->id,
        ]);

        return response()->json([
            'message' => "Event \"{$event->title}\" published.",
            'data' => [
                'id' => (string) $event->id,
                'title' => (string) $event->title,
                'category' => (string) ($event->category ?? 'Campus'),
                'location' => (string) ($event->location ?? 'TBA'),
                'starts_at' => $start->format('M j · g:i A'),
                'day_badge' => $start->format('d'),
                'month_badge' => mb_strtoupper($start->format('M')),
                'rsvp_count' => 0,
                'max_attendees' => (int) ($event->max_attendees ?? 0),
            ],
        ], 201);
    }

    public function enrollments(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User || ! $this->canViewEnrollments($admin)) {
            return $this->forbidden('Academic, registrar, finance, or enrollment view permissions are required.');
        }

        $q = mb_trim($request->string('q')->toString());
        $status = mb_trim($request->string('status')->toString());
        $perPage = max(10, min(100, (int) $request->query('per_page', 40)));
        $page = max(1, (int) $request->query('page', 1));

        $paginator = StudentEnrollment::query()
            ->with(['student:id,student_id,first_name,middle_name,last_name', 'course:id,code,title'])
            ->when($q !== '', static function ($builder) use ($q): void {
                $like = "%{$q}%";
                $builder->whereHas('student', static function ($s) use ($like): void {
                    $s->where('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('student_id', 'like', $like);
                });
            })
            ->when($status !== '' && $status !== 'all', static fn ($builder) => $builder->where('status', $status))
            ->latest('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $rows = $paginator->getCollection()
            ->map(static fn (StudentEnrollment $enr): array => [
                'id' => (string) $enr->id,
                'student_name' => (string) ($enr->student?->full_name ?? 'Student #'.$enr->student_id),
                'student_id' => (string) ($enr->student?->student_id ?? $enr->student_id),
                'program' => (string) ($enr->course?->code ?? 'Program'),
                'school_year' => (string) ($enr->school_year ?? ''),
                'semester' => (int) ($enr->semester ?? 1),
                'year_level' => (int) ($enr->academic_year ?? 1),
                'status' => (string) ($enr->status ?? 'Pending'),
                'created_at' => $enr->created_at?->diffForHumans() ?? 'Recently',
            ])
            ->values()
            ->all();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function documents(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User || ! $this->hasAcademicOrRegistrarAuthority($admin)) {
            return $this->forbidden('Registrar or academic administrator permissions are required to view student documents.');
        }

        if (! Schema::hasTable('student_document_records')) {
            return response()->json(['data' => []]);
        }

        $status = mb_trim($request->string('status')->toString());
        $q = mb_trim($request->string('q')->toString());
        $perPage = max(10, min(100, (int) $request->query('per_page', 40)));
        $page = max(1, (int) $request->query('page', 1));

        $paginator = StudentDocumentRecord::query()
            ->with('student:id,student_id,first_name,middle_name,last_name')
            ->when($status !== '' && $status !== 'all', static fn ($builder) => $builder->where('status', $status))
            ->when($q !== '', static function ($builder) use ($q): void {
                $like = "%{$q}%";
                $builder->where(static function ($nested) use ($like): void {
                    $nested->where('document_key', 'like', $like)
                        ->orWhere('file_name', 'like', $like)
                        ->orWhereHas('student', static function ($s) use ($like): void {
                            $s->where('first_name', 'like', $like)
                                ->orWhere('last_name', 'like', $like)
                                ->orWhere('student_id', 'like', $like);
                        });
                });
            })
            ->latest('updated_at')
            ->paginate($perPage, ['*'], 'page', $page);

        $rows = $paginator->getCollection()
            ->map(static fn (StudentDocumentRecord $doc): array => [
                'id' => (string) $doc->id,
                'student_name' => (string) ($doc->student?->full_name ?? 'Student #'.$doc->student_id),
                'student_id' => (string) ($doc->student?->student_id ?? $doc->student_id),
                'document_key' => (string) $doc->document_key,
                'document_label' => Str::headline((string) $doc->document_key),
                'status' => (string) $doc->status,
                'file_name' => (string) ($doc->file_name ?? ''),
                'mime_type' => (string) ($doc->mime_type ?? ''),
                'rejection_reason' => $doc->rejection_reason,
                'uploaded_at' => ($doc->uploaded_at ?? $doc->updated_at)?->diffForHumans() ?? 'Recently',
            ])
            ->values()
            ->all();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function decideDocument(Request $request, StudentDocumentRecord $documentRecord): JsonResponse
    {
        $admin = $this->requireAcademicOrRegistrarAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Registrar or academic administrator permissions are required to verify student documents.');
        }

        $validated = $request->validate([
            'decision' => ['required', 'string', 'in:verified,rejected'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $decision = (string) $validated['decision'];
        $reason = isset($validated['reason']) ? mb_trim((string) $validated['reason']) : null;

        if ($decision === 'verified') {
            $documentRecord->forceFill([
                'status' => StudentDocumentRecord::StatusVerified,
                'verified_by' => $admin->id,
                'verified_at' => now(),
                'rejection_reason' => null,
            ])->save();
        } else {
            $documentRecord->forceFill([
                'status' => StudentDocumentRecord::StatusRejected,
                'verified_by' => $admin->id,
                'verified_at' => now(),
                'rejection_reason' => $reason !== null && $reason !== '' ? $reason : 'Returned for clearer submission.',
            ])->save();
        }

        return response()->json([
            'message' => $decision === 'verified' ? 'Student document verified.' : 'Student document returned.',
            'data' => [
                'id' => (string) $documentRecord->id,
                'status' => (string) $documentRecord->status,
            ],
        ]);
    }

    public function holds(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User || ! $this->canManageHolds($admin)) {
            return $this->forbidden('Hold management permissions are required to view student holds.');
        }

        $office = mb_trim($request->string('office')->toString());
        $status = mb_trim($request->string('status', 'active')->toString());
        $q = mb_trim($request->string('q')->toString());
        $perPage = max(10, min(100, (int) $request->query('per_page', 40)));
        $page = max(1, (int) $request->query('page', 1));

        $paginator = StudentHold::query()
            ->with('student:id,student_id,first_name,middle_name,last_name')
            ->when($status !== '' && $status !== 'all', static fn ($builder) => $builder->where('status', $status))
            ->when($office !== '' && $office !== 'all', static fn ($builder) => $builder->where('office', $office))
            ->when($q !== '', static function ($builder) use ($q): void {
                $like = "%{$q}%";
                $builder->where(static function ($nested) use ($like): void {
                    $nested->where('title', 'like', $like)
                        ->orWhere('reason', 'like', $like)
                        ->orWhere('office', 'like', $like)
                        ->orWhereHas('student', static function ($s) use ($like): void {
                            $s->where('first_name', 'like', $like)
                                ->orWhere('last_name', 'like', $like)
                                ->orWhere('student_id', 'like', $like);
                        });
                });
            })
            ->latest('placed_at')
            ->paginate($perPage, ['*'], 'page', $page);

        $rows = $paginator->getCollection()
            ->map(static fn (StudentHold $hold): array => [
                'id' => (string) $hold->id,
                'student_name' => (string) ($hold->student?->full_name ?? 'Student #'.$hold->student_id),
                'student_id' => (string) ($hold->student?->student_id ?? $hold->student_id),
                'office' => (string) $hold->office,
                'office_label' => StudentHold::OFFICES[$hold->office] ?? Str::headline((string) $hold->office),
                'severity' => (string) $hold->severity,
                'title' => (string) $hold->title,
                'reason' => (string) $hold->reason,
                'status' => (string) $hold->status,
                'placed_at' => ($hold->placed_at ?? $hold->created_at)?->diffForHumans() ?? 'Recently',
            ])
            ->values()
            ->all();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function releaseHold(Request $request, StudentHold $hold): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User || ! $this->canManageHolds($admin)) {
            return $this->forbidden('Hold management permissions are required to release student holds.');
        }

        if (
            in_array(mb_strtolower(mb_trim((string) $hold->office)), ['accounting', 'finance', 'bursar', 'cashier'], true)
            && ! $this->hasFinanceAuthority($admin)
        ) {
            return $this->forbidden('Finance or system administrator permissions are required to release financial holds.');
        }

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $hold->forceFill([
            'status' => StudentHold::StatusReleased,
            'released_by' => $admin->id,
            'released_at' => now(),
            'release_notes' => isset($validated['note']) && mb_trim((string) $validated['note']) !== ''
                ? mb_trim((string) $validated['note'])
                : 'Released via mobile admin',
        ])->save();

        return response()->json([
            'message' => 'Student hold released.',
            'data' => [
                'id' => (string) $hold->id,
                'status' => (string) $hold->status,
            ],
        ]);
    }

    public function payments(Request $request, TransactionOriginResolver $originResolver): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User || ! $this->canViewFinance($admin)) {
            return $this->forbidden('Finance permissions are required to view payment records.');
        }

        $q = mb_trim($request->string('q')->toString());
        $perPage = max(10, min(100, (int) $request->query('per_page', 40)));
        $page = max(1, (int) $request->query('page', 1));

        $txRelations = ['transaction.user:id,name,role', 'transaction.adminTransactions'];
        try {
            if (Schema::hasTable('payment_allocations')) {
                $txRelations[] = 'transaction.paymentAllocations';
            }
        } catch (Throwable) {
        }

        $paginator = StudentTransaction::query()
            ->with(array_merge(['student:id,student_id,first_name,middle_name,last_name'], $txRelations))
            ->when($q !== '', static function ($builder) use ($q): void {
                $like = "%{$q}%";
                $builder->where(static function ($nested) use ($like): void {
                    $nested->whereHas('student', static function ($s) use ($like): void {
                        $s->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like)
                            ->orWhere('student_id', 'like', $like);
                    })->orWhereHas('transaction', static function ($t) use ($like): void {
                        $t->where('invoicenumber', 'like', $like)
                            ->orWhere('transaction_number', 'like', $like)
                            ->orWhere('description', 'like', $like);
                    });
                });
            })
            ->latest('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $rows = $paginator->getCollection()
            ->map(static function (StudentTransaction $row) use ($originResolver): array {
                $tx = $row->transaction;
                $origin = $tx?->exists
                    ? $originResolver->resolveOrigin($tx)
                    : ['key' => TransactionOriginResolver::OriginSystem, 'label' => 'Direct / System', 'channel' => 'system', 'detail' => 'Direct ledger entry', 'reference_id' => null];
                $chargeItems = $tx?->exists ? $originResolver->resolveChargeItems($tx) : [];
                $primaryCat = collect($chargeItems)->sortByDesc('amount')->first();

                return [
                    'id' => (string) $row->id,
                    'transaction_id' => $tx?->id ? (string) $tx->id : '',
                    'student_name' => (string) ($row->student?->full_name ?? 'Student #'.$row->student_id),
                    'student_id' => (string) ($row->student?->student_id ?? $row->student_id),
                    'receipt_number' => (string) ($tx?->invoicenumber ?: $tx?->transaction_number ?: 'OR-'.$row->id),
                    'payment_method' => (string) ($tx?->payment_method ?: 'Cash'),
                    'amount' => round((float) ($row->amount ?? $tx?->raw_total_amount ?? 0), 2),
                    'status' => (string) ($row->status ?: $tx?->status ?: 'Paid'),
                    'paid_at' => ($tx?->transaction_date ?? $row->created_at)?->format('M j, Y · g:i A') ?? 'Recent',
                    'origin_key' => $origin['key'],
                    'origin_label' => $origin['label'],
                    'origin_detail' => $origin['detail'],
                    'cashier_name' => (string) ($tx?->user?->name ?? 'System'),
                    'primary_category_label' => is_array($primaryCat) ? (string) ($primaryCat['label'] ?? 'Tuition Fee') : 'Tuition Fee',
                    'description' => mb_trim((string) ($tx?->description ?? '')),
                ];
            })
            ->values()
            ->all();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function paymentAssessments(Request $request, int $student, EnrollmentBillingService $billing): JsonResponse
    {
        $admin = $this->requireFinanceAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Finance or system administrator permissions are required to view payment assessments.');
        }

        $record = Student::query()->findOrFail($student);
        $perPage = max(1, min(25, $request->integer('per_page', 15)));
        $assessments = $this->studentPaymentAssessments($record)
            ->orderByDesc('school_year')
            ->orderByDesc('semester')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'data' => $assessments->getCollection()->map(static fn (StudentTuition $assessment): array => [
                'tuition_id' => $assessment->id,
                'school_year' => $assessment->school_year,
                'semester' => $assessment->semester,
                'balance_due' => $billing->balanceDue($assessment),
            ])->values()->all(),
            'meta' => [
                'current_page' => $assessments->currentPage(),
                'per_page' => $assessments->perPage(),
                'total' => $assessments->total(),
                'last_page' => $assessments->lastPage(),
                'has_more' => $assessments->hasMorePages(),
            ],
        ]);
    }

    public function studentCashierContext(
        Request $request,
        Student $student,
        EnrollmentBillingService $billing,
        GeneralSettingsService $settingsService,
    ): JsonResponse {
        $admin = $this->requireFinanceAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Finance or system administrator permissions are required to view cashier balances.');
        }

        $student->loadMissing(['Course', 'shsStrand']);
        $currentSy = $settingsService->getCurrentSchoolYearString();
        $currentSem = $settingsService->getCurrentSemester();

        $tuitions = StudentTuition::query()
            ->where('student_id', $student->id)
            ->with('enrollment:id,status,terminal_outcome')
            ->orderBy('school_year')
            ->orderBy('semester')
            ->orderBy('id')
            ->get();

        $unpaidTuitions = [];
        $currentTermBalance = 0.0;
        $previousTermsBalance = 0.0;

        foreach ($tuitions as $tuition) {
            $enrollment = $tuition->enrollment;
            if ($enrollment instanceof StudentEnrollment
                && in_array(mb_strtolower((string) ($enrollment->terminal_outcome ?? $enrollment->status ?? '')), ['cancelled', 'rejected'], true)) {
                continue;
            }

            $balanceDue = round($billing->balanceDue($tuition), 2);
            if ($balanceDue <= 0.0) {
                continue;
            }

            $sy = (string) ($tuition->school_year ?? '');
            $sem = (int) ($tuition->semester ?? 1);
            $isCurrent = $sy === (string) $currentSy && $sem === (int) $currentSem;
            $overall = round((float) $tuition->overall_tuition, 2);

            if ($isCurrent) {
                $currentTermBalance = round($currentTermBalance + $balanceDue, 2);
            } else {
                $previousTermsBalance = round($previousTermsBalance + $balanceDue, 2);
            }

            $semOrdinal = match ($sem) {
                1 => '1st Semester',
                2 => '2nd Semester',
                3 => 'Summer',
                default => "Semester {$sem}",
            };

            $unpaidTuitions[] = [
                'id' => (string) $tuition->id,
                'enrollment_id' => $tuition->enrollment_id ? (string) $tuition->enrollment_id : null,
                'school_year' => $sy,
                'semester' => $sem,
                'term_label' => mb_trim("SY {$sy} · {$semOrdinal}"),
                'total_amount' => $overall,
                'paid' => round(max(0.0, $overall - $balanceDue), 2),
                'balance' => $balanceDue,
                'is_current_term' => $isCurrent,
            ];
        }

        $inventoryItems = [];
        try {
            if (class_exists(InventoryProduct::class) && Schema::hasTable((new InventoryProduct)->getTable())) {
                $inventoryItems = InventoryProduct::query()
                    ->where('is_active', true)
                    ->where('price', '>', 0)
                    ->select(['id', 'name', 'price', 'sku', 'category_id', 'track_stock', 'stock_quantity'])
                    ->with('category:id,name')
                    ->orderBy('name')
                    ->get()
                    ->map(static fn (InventoryProduct $product): array => [
                        'id' => (string) $product->id,
                        'name' => (string) $product->name,
                        'price' => round((float) $product->price, 2),
                        'sku' => (string) ($product->sku ?? ''),
                        'category' => (string) ($product->category?->name ?? 'Campus Store'),
                        'track_stock' => (bool) ($product->track_stock ?? false),
                        'stock_quantity' => (int) ($product->stock_quantity ?? 0),
                    ])
                    ->values()
                    ->all();
            }
        } catch (Throwable) {
            $inventoryItems = [];
        }

        return response()->json([
            'data' => [
                'student_id' => (string) $student->id,
                'student_number' => (string) ($student->student_id ?? ''),
                'full_name' => (string) $student->full_name,
                'program' => (string) ($student->Course?->code ?? $student->shsStrand?->strand_name ?? ''),
                'outstanding_balance' => round($currentTermBalance + $previousTermsBalance, 2),
                'current_term_balance' => $currentTermBalance,
                'previous_terms_balance' => $previousTermsBalance,
                'unpaid_tuitions' => $unpaidTuitions,
                'fee_catalog' => FinancePaymentChargeCatalog::feeOptions(),
                'inventory_items' => $inventoryItems,
            ],
        ]);
    }

    public function recordPayment(
        Request $request,
        RecordFinancePayment $payments,
        EnrollmentBillingService $billing,
    ): JsonResponse {
        $admin = $this->requireFinanceAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Finance or system administrator permissions are required to record payments.');
        }

        $validated = $request->validate([
            'student_query' => ['required', 'string', 'max:120'],
            'tuition_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'amount' => ['required_without:items', 'nullable', 'numeric', 'min:0.01', 'max:9999999.99'],
            'items' => ['required_without:amount', 'nullable', 'array', 'min:1', 'max:50'],
            'items.*.type' => ['required_with:items', 'string', Rule::in(['tuition', 'fee', 'item'])],
            'items.*.tuition_id' => ['nullable', 'integer', 'min:1'],
            'items.*.fee_key' => ['nullable', 'string', 'max:80'],
            'items.*.id' => ['nullable', 'integer', 'min:1'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:100'],
            'items.*.amount' => ['nullable', 'numeric', 'min:0.01', 'max:9999999.99'],
            'payment_method' => ['required', 'string', 'max:64'],
            'reference_number' => ['nullable', 'string', 'max:255'],
            'remarks' => ['nullable', 'string', 'max:500'],
            'school_year' => ['nullable', 'string', 'max:20'],
            'semester' => \App\Support\AcademicTerm::validationRules(),
        ]);

        $needle = mb_trim((string) $validated['student_query']);
        $student = Student::query()
            ->where(static function (Builder $query) use ($needle): void {
                $query->where('student_id', $needle)
                    ->orWhere('id', is_numeric($needle) ? (int) $needle : -1)
                    ->orWhere('email', $needle);
            })
            ->first();

        if (! $student instanceof Student) {
            return response()->json(['error' => true, 'message' => "No student found matching '{$needle}'."], 404);
        }

        $method = app(\App\Services\PaymentMethodSettingsService::class)->resolveEnabledValue((string) $validated['payment_method']);
        if ($method === null) {
            throw ValidationException::withMessages(['payment_method' => 'Choose a supported payment method.']);
        }
        $submittedItems = is_array($validated['items'] ?? null) ? $validated['items'] : [];
        $lineItemsForPayload = [];
        $primaryTuition = null;
        $isItemizedMode = $submittedItems !== [];

        if ($isItemizedMode) {
            foreach ($submittedItems as $item) {
                $type = (string) ($item['type'] ?? '');
                if ($type === 'tuition') {
                    $tuitionId = (int) ($item['tuition_id'] ?? 0);
                    if ($primaryTuition === null && $tuitionId > 0) {
                        $primaryTuition = $this->studentPaymentAssessments($student)->find($tuitionId);
                    }
                    $lineItemsForPayload[] = [
                        'type' => 'tuition',
                        'tuition_id' => $tuitionId,
                        'amount' => round((float) ($item['amount'] ?? 0), 2),
                    ];
                } elseif ($type === 'fee') {
                    $lineItemsForPayload[] = [
                        'type' => 'fee',
                        'fee_key' => (string) ($item['fee_key'] ?? ''),
                        'amount' => round((float) ($item['amount'] ?? 0), 2),
                    ];
                } elseif ($type === 'item') {
                    $lineItemsForPayload[] = [
                        'type' => 'item',
                        'id' => (int) ($item['id'] ?? 0),
                        'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
                    ];
                }
            }
        } else {
            if (array_key_exists('tuition_id', $validated)) {
                $tuition = $this->studentPaymentAssessments($student)->find((int) $validated['tuition_id']);

                if (! $tuition instanceof StudentTuition) {
                    throw ValidationException::withMessages([
                        'tuition_id' => 'The selected tuition assessment is unavailable for this student.',
                    ]);
                }
            } else {
                // Preserve the latest-assessment behavior for clients that don't send an explicit ID.
                $tuition = StudentTuition::query()
                    ->where('student_id', $student->id)
                    ->orderByDesc('school_year')
                    ->orderByDesc('semester')
                    ->orderByDesc('id')
                    ->first();

                if (! $tuition instanceof StudentTuition) {
                    return response()->json(['error' => true, 'message' => 'No active tuition assessment found for this student.'], 422);
                }
            }

            $primaryTuition = $tuition;
            $lineItemsForPayload[] = [
                'type' => 'tuition',
                'tuition_id' => $tuition->id,
                'amount' => round((float) $validated['amount'], 2),
            ];
        }

        $recorded = $payments->record($admin, [
            'student_id' => $student->id,
            'payment_method' => $method,
            'source' => TransactionOriginResolver::OriginMobileAdmin,
            'reference_number' => isset($validated['reference_number']) && mb_trim((string) $validated['reference_number']) !== ''
                ? mb_trim((string) $validated['reference_number'])
                : null,
            'remarks' => isset($validated['remarks']) && mb_trim((string) $validated['remarks']) !== ''
                ? mb_trim((string) $validated['remarks'])
                : null,
            'school_year' => filled($validated['school_year'] ?? null) ? mb_trim((string) $validated['school_year']) : null,
            'semester' => isset($validated['semester']) && $validated['semester'] !== '' ? (int) $validated['semester'] : null,
            'items' => $lineItemsForPayload,
        ]);

        $settlements = is_array($recorded->transaction->settlements) ? $recorded->transaction->settlements : [];
        $recordedAmount = round(array_sum(array_map(static fn (mixed $value): float => (float) $value, $settlements)), 2);

        if ($isItemizedMode) {
            $remainingTuitions = StudentTuition::query()
                ->where('student_id', $student->id)
                ->with('enrollment:id,status,terminal_outcome')
                ->get();

            $balanceAfter = 0.0;
            foreach ($remainingTuitions as $tuitionRow) {
                $enrollment = $tuitionRow->enrollment;
                if ($enrollment instanceof StudentEnrollment
                    && in_array(mb_strtolower((string) ($enrollment->terminal_outcome ?? $enrollment->status ?? '')), ['cancelled', 'rejected'], true)) {
                    continue;
                }
                $balanceAfter = round($balanceAfter + max(0.0, $billing->balanceDue($tuitionRow)), 2);
            }
        } else {
            $balanceAfter = round(max(0.0, $billing->balanceDue($primaryTuition->fresh())), 2);
        }

        $receiptLines = [];
        if (($settlements['tuition_fee'] ?? 0) > 0) {
            $receiptLines[] = ['label' => 'Tuition Payment', 'amount' => round((float) $settlements['tuition_fee'], 2)];
        }
        foreach (FinancePaymentChargeCatalog::feeLabels() as $feeKey => $feeLabel) {
            $feeVal = (float) ($settlements[$feeKey] ?? 0);
            if ($feeVal > 0) {
                $receiptLines[] = ['label' => $feeLabel, 'amount' => round($feeVal, 2)];
            }
        }

        return response()->json([
            'message' => 'Recorded ₱'.number_format($recordedAmount, 2).' for '.$student->full_name.'. Remaining balance: ₱'.number_format($balanceAfter, 2).'.',
            'data' => [
                'id' => (string) $recorded->transaction->id,
                'receipt_number' => (string) ($recorded->transaction->invoicenumber ?: $recorded->transaction->transaction_number ?: 'TX-'.$recorded->transaction->id),
                'student_name' => (string) $student->full_name,
                'student_id' => (string) $student->student_id,
                'amount' => $recordedAmount,
                'payment_method' => $method,
                'balance_after' => $balanceAfter,
                'tuition_id' => $primaryTuition?->id,
                'school_year' => $primaryTuition?->school_year,
                'semester' => $primaryTuition?->semester,
                'paid_at' => $recorded->transaction->transaction_date?->toISOString(),
                'line_items' => $receiptLines,
            ],
        ], 201);
    }

    public function studentDetail(Request $request, Student $student): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User || ! $this->canViewStudentDirectory($admin)) {
            return $this->forbidden('Student directory permissions are required to view student details.');
        }

        $data = $this->serializeStudentDetail($student, $admin);
        if ($this->requireAcademicOrRegistrarAdmin($request) instanceof User) {
            if ($student->school_id !== null) {
                $data['offline_profile'] = [
                    'school_id' => (int) $student->school_id,
                    'values' => $this->offlineStudentProfileValues($student),
                ];
            }

            $data['id_changes'] = app(\App\Services\StudentIdUpdateService::class)->getStudentChangeHistory($student->id)
                ->filter(fn (\App\Models\StudentIdChangeLog $change): bool => (int) ($change->backup_data['student_record_id'] ?? 0) === $student->id)
                ->map(fn (\App\Models\StudentIdChangeLog $change): array => [
                    'id' => (string) $change->id,
                    'old_student_id' => (string) $change->old_student_id,
                    'new_student_id' => (string) $change->new_student_id,
                    'changed_by' => (string) $change->changed_by,
                    'changed_at' => $change->created_at?->format('M j, Y g:i A') ?? '',
                    'is_undone' => (bool) $change->is_undone,
                ])->values()->all();
        }

        return response()->json(['data' => $data]);
    }

    public function syncStudentProfile(Request $request, Student $student): JsonResponse
    {
        $admin = $this->requireAcademicOrRegistrarAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Registrar or academic administrator permissions are required to edit student records.');
        }

        $fields = array_keys(self::OFFLINE_PROFILE_RULES);
        $rules = [
            'operation_id' => ['required', 'uuid'],
            'school_id' => ['required', 'integer', 'min:1'],
            'changes' => ['required', 'array:'.implode(',', $fields), 'min:1'],
            'changes.*' => ['required', 'array:before,after', 'required_array_keys:before,after'],
            'changes.*.before' => ['nullable', 'string', 'max:65535'],
        ];
        foreach (self::OFFLINE_PROFILE_RULES as $field => $valueRules) {
            if ($request->has("changes.{$field}")) {
                $rules["changes.{$field}.after"] = $valueRules;
            }
        }
        $input = $request->validate($rules);
        $changes = $input['changes'];
        ksort($changes);
        foreach ($changes as &$change) {
            $change = ['before' => $change['before'], 'after' => $change['after']];
        }
        unset($change);
        $fingerprint = hash('sha256', json_encode([(int) $input['school_id'], $changes], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($student, $admin, $input, $changes, $fingerprint): JsonResponse {
            // All checks use the current, tenant-scoped row while other writes are blocked.
            $current = Student::query()->whereKey($student->getKey())->lockForUpdate()->firstOrFail();
            if ((int) $current->school_id !== (int) $input['school_id']) {
                return response()->json(['code' => 'STUDENT_SCHOOL_CHANGED', 'message' => "The student's campus has changed."], 409);
            }

            $key = [
                'student_id' => $current->getKey(),
                'user_id' => $admin->getKey(),
                'operation_id' => $input['operation_id'],
            ];
            $receipt = DB::table('student_profile_sync_receipts')->where($key)->first();
            if ($receipt !== null) {
                return hash_equals($receipt->request_hash, $fingerprint)
                    ? response()->json(['code' => 'STUDENT_PROFILE_SYNCED'])
                    : response()->json(['code' => 'SYNC_KEY_REUSED', 'message' => 'This sync operation already has a different payload.'], 409);
            }

            $values = $this->offlineStudentProfileValues($current);
            $conflicts = [];
            $updates = [];
            foreach ($changes as $field => $change) {
                if ($values[$field] === $change['after']) {
                    continue;
                }
                if ($values[$field] !== $change['before']) {
                    $conflicts[$field] = $values[$field];

                    continue;
                }
                $updates[$field] = $change['after'];
            }
            if ($conflicts !== []) {
                return response()->json([
                    'code' => 'STUDENT_PROFILE_CONFLICT',
                    'message' => 'The server has newer values for some of these fields.',
                    'current' => $conflicts,
                ], 409);
            }

            if ($updates !== []) {
                $current->forceFill($updates);
                foreach ($updates as $field => $value) {
                    if ($current->getAttributes()[$field] !== $value) {
                        throw ValidationException::withMessages([
                            "changes.{$field}.after" => 'Use plain text for this student profile field.',
                        ]);
                    }
                }
                $current->save();
            }
            DB::table('student_profile_sync_receipts')->insert($key + [
                'request_hash' => $fingerprint,
                'created_at' => now(),
            ]);

            return response()->json(['code' => 'STUDENT_PROFILE_SYNCED']);
        }, 3);
    }

    /**
     * Directly update a student's core identity, academic placement, personal info,
     * contact & emergency info, family/parent info, and educational background.
     */
    public function updateStudent(Request $request, Student $student): JsonResponse
    {
        $admin = $this->requireAcademicOrRegistrarAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Registrar or academic administrator permissions are required to edit student records.');
        }

        $statusValues = array_map(static fn (StudentStatus $s): string => $s->value, StudentStatus::cases());
        $typeValues = array_map(static fn (StudentType $t): string => $t->value, StudentType::cases());

        $validated = $request->validate([
            // Core identity & academic
            'student_id' => [
                'sometimes',
                'nullable',
                'string',
                'max:50',
                Rule::unique('students', 'student_id')
                    ->where(static fn ($q) => $q->where('school_id', $student->school_id))
                    ->ignore($student->id),
            ],
            'lrn' => ['sometimes', 'nullable', 'string', 'max:32'],
            'first_name' => ['sometimes', 'required', 'string', 'min:1', 'max:100'],
            'middle_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'last_name' => ['sometimes', 'required', 'string', 'min:1', 'max:100'],
            'suffix' => ['sometimes', 'nullable', 'string', 'max:20'],
            'student_type' => ['sometimes', 'nullable', 'string', Rule::in($typeValues)],
            'status' => ['sometimes', 'required', 'string', Rule::in($statusValues)],
            'course_id' => ['sometimes', 'nullable', 'integer', 'exists:courses,id'],
            'academic_year' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:12'],
            'scholarship_type' => ['sometimes', 'nullable', 'string', 'max:80'],
            'scholarship_details' => ['sometimes', 'nullable', 'string', 'max:255'],
            'remarks' => ['sometimes', 'nullable', 'string', 'max:1000'],

            // Personal & contact on students table
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'birth_date' => ['sometimes', 'nullable', 'date'],
            'gender' => ['sometimes', 'nullable', 'string', 'max:32'],
            'civil_status' => ['sometimes', 'nullable', 'string', 'max:40'],
            'nationality' => ['sometimes', 'nullable', 'string', 'max:80'],
            'religion' => ['sometimes', 'nullable', 'string', 'max:80'],
            'address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'city_of_origin' => ['sometimes', 'nullable', 'string', 'max:120'],
            'province_of_origin' => ['sometimes', 'nullable', 'string', 'max:120'],
            'emergency_contact' => ['sometimes', 'nullable', 'string', 'max:200'],

            // Related: students_personal_info
            'birthplace' => ['sometimes', 'nullable', 'string', 'max:160'],
            'blood_type' => ['sometimes', 'nullable', 'string', 'max:16'],
            'current_address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'permanent_address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'hobbies' => ['sometimes', 'nullable', 'string', 'max:255'],
            'special_skills' => ['sometimes', 'nullable', 'string', 'max:255'],

            // Related: student_contacts
            'emergency_contact_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'emergency_contact_phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'emergency_contact_relationship' => ['sometimes', 'nullable', 'string', 'max:80'],
            'emergency_contact_address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'facebook' => ['sometimes', 'nullable', 'string', 'max:160'],

            // Related: student_parents_info
            'father_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'father_occupation' => ['sometimes', 'nullable', 'string', 'max:120'],
            'father_contact' => ['sometimes', 'nullable', 'string', 'max:40'],
            'father_email' => ['sometimes', 'nullable', 'email', 'max:160'],
            'mother_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'mother_occupation' => ['sometimes', 'nullable', 'string', 'max:120'],
            'mother_contact' => ['sometimes', 'nullable', 'string', 'max:40'],
            'mother_email' => ['sometimes', 'nullable', 'email', 'max:160'],
            'guardian_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'guardian_relationship' => ['sometimes', 'nullable', 'string', 'max:80'],
            'guardian_contact' => ['sometimes', 'nullable', 'string', 'max:40'],
            'guardian_email' => ['sometimes', 'nullable', 'email', 'max:160'],
            'family_address' => ['sometimes', 'nullable', 'string', 'max:500'],

            // Related: student_education_info
            'elementary_school' => ['sometimes', 'nullable', 'string', 'max:180'],
            'elementary_year_graduated' => ['sometimes', 'nullable', 'string', 'max:20'],
            'junior_high_school' => ['sometimes', 'nullable', 'string', 'max:180'],
            'junior_high_year_graduated' => ['sometimes', 'nullable', 'string', 'max:20'],
            'senior_high_school' => ['sometimes', 'nullable', 'string', 'max:180'],
            'senior_high_year_graduated' => ['sometimes', 'nullable', 'string', 'max:20'],
            'college_school' => ['sometimes', 'nullable', 'string', 'max:180'],
            'college_course' => ['sometimes', 'nullable', 'string', 'max:180'],
            'college_year_graduated' => ['sometimes', 'nullable', 'string', 'max:20'],
        ]);

        DB::transaction(function () use ($student, $validated): void {
            $coreFields = [
                'student_id', 'lrn', 'first_name', 'middle_name', 'last_name', 'suffix',
                'student_type', 'status', 'course_id', 'academic_year', 'email', 'phone',
                'birth_date', 'gender', 'civil_status', 'nationality', 'religion',
                'address', 'city_of_origin', 'province_of_origin', 'emergency_contact',
                'scholarship_type', 'scholarship_details', 'remarks',
            ];

            $studentUpdates = [];
            foreach ($coreFields as $field) {
                if (! array_key_exists($field, $validated)) {
                    continue;
                }
                $val = $validated[$field];
                if (is_string($val)) {
                    $val = mb_trim($val);
                    $val = $val === '' ? null : $val;
                }
                if ($field === 'birth_date' && $val !== null) {
                    $parsedDob = Carbon::parse((string) $val);
                    $studentUpdates['birth_date'] = $parsedDob->toDateString();
                    if (Schema::hasColumn('students', 'age')) {
                        $studentUpdates['age'] = $parsedDob->age;
                    }
                } elseif (Schema::hasColumn('students', $field)) {
                    $studentUpdates[$field] = $val;
                }
            }

            if (array_key_exists('emergency_contact_name', $validated) && ! array_key_exists('emergency_contact', $validated)) {
                $ecName = is_string($validated['emergency_contact_name']) ? mb_trim($validated['emergency_contact_name']) : '';
                if ($ecName !== '' && Schema::hasColumn('students', 'emergency_contact')) {
                    $studentUpdates['emergency_contact'] = $ecName;
                }
            }

            // 1. Related: students_personal_info
            $personalInput = array_intersect_key($validated, array_flip([
                'birthplace', 'blood_type', 'current_address', 'permanent_address', 'hobbies', 'special_skills',
            ]));
            if ($personalInput !== [] && Schema::hasTable('students_personal_info')) {
                $personal = $student->personalInfo ?? new StudentsPersonalInfo;
                $map = [
                    'birthplace' => ['birthplace', 'place_of_birth'],
                    'blood_type' => ['blood_type'],
                    'current_address' => ['current_adress', 'current_address'],
                    'permanent_address' => ['permanent_address'],
                    'hobbies' => ['hobbies'],
                    'special_skills' => ['special_skills'],
                ];
                $this->applyColumnMappedUpdates($personal, 'students_personal_info', $personalInput, $map);
                $personal->save();
                $studentUpdates['student_personal_id'] = $personal->id;
            }

            // 2. Related: student_contacts
            $contactInput = array_intersect_key($validated, array_flip([
                'phone', 'emergency_contact_name', 'emergency_contact_phone',
                'emergency_contact_relationship', 'emergency_contact_address', 'facebook',
            ]));
            if ($contactInput !== [] && Schema::hasTable('student_contacts')) {
                $contact = $student->studentContactsInfo ?? new StudentContact;
                $map = [
                    'phone' => ['personal_contact'],
                    'emergency_contact_name' => ['emergency_contact_name'],
                    'emergency_contact_phone' => ['emergency_contact_phone'],
                    'emergency_contact_relationship' => ['emergency_contact_relationship'],
                    'emergency_contact_address' => ['emergency_contact_address'],
                    'facebook' => ['facebook', 'facebook_contact'],
                ];
                $this->applyColumnMappedUpdates($contact, 'student_contacts', $contactInput, $map);
                if (Schema::hasColumn('student_contacts', 'student_id') && empty($contact->student_id)) {
                    $contact->student_id = $student->id;
                }
                $contact->save();
                $studentUpdates['student_contact_id'] = $contact->id;
            }

            // 3. Related: student_parents_info
            $parentInput = array_intersect_key($validated, array_flip([
                'father_name', 'father_occupation', 'father_contact', 'father_email',
                'mother_name', 'mother_occupation', 'mother_contact', 'mother_email',
                'guardian_name', 'guardian_relationship', 'guardian_contact', 'guardian_email',
                'family_address',
            ]));
            if ($parentInput !== [] && Schema::hasTable('student_parents_info')) {
                $parents = $student->studentParentInfo ?? new StudentParentsInfo;
                $map = [
                    'father_name' => ['father_name', 'fathers_name'],
                    'father_occupation' => ['father_occupation'],
                    'father_contact' => ['father_contact'],
                    'father_email' => ['father_email'],
                    'mother_name' => ['mother_name', 'mothers_name'],
                    'mother_occupation' => ['mother_occupation'],
                    'mother_contact' => ['mother_contact'],
                    'mother_email' => ['mother_email'],
                    'guardian_name' => ['guardian_name'],
                    'guardian_relationship' => ['guardian_relationship'],
                    'guardian_contact' => ['guardian_contact'],
                    'guardian_email' => ['guardian_email'],
                    'family_address' => ['family_address'],
                ];
                $this->applyColumnMappedUpdates($parents, 'student_parents_info', $parentInput, $map);
                $parents->save();
                $studentUpdates['student_parent_info'] = $parents->id;
            }

            // 4. Related: student_education_info
            $eduInput = array_intersect_key($validated, array_flip([
                'elementary_school', 'elementary_year_graduated',
                'junior_high_school', 'junior_high_year_graduated',
                'senior_high_school', 'senior_high_year_graduated',
                'college_school', 'college_course', 'college_year_graduated',
            ]));
            if ($eduInput !== [] && Schema::hasTable('student_education_info')) {
                $edu = $student->studentEducationInfo ?? new StudentEducationInfo;
                $map = [
                    'elementary_school' => ['elementary_school'],
                    'elementary_year_graduated' => ['elementary_year_graduated', 'elementary_graduate_year'],
                    'junior_high_school' => ['junior_high_school_name', 'high_school'],
                    'junior_high_year_graduated' => ['junior_high_graduation_year', 'high_school_year_graduated'],
                    'senior_high_school' => ['senior_high_name', 'senior_high_school'],
                    'senior_high_year_graduated' => ['senior_high_year_graduated', 'senior_high_graduate_year'],
                    'college_school' => ['college_school'],
                    'college_course' => ['college_course'],
                    'college_year_graduated' => ['college_year_graduated'],
                ];
                $this->applyColumnMappedUpdates($edu, 'student_education_info', $eduInput, $map);
                $edu->save();
                $studentUpdates['student_education_id'] = $edu->id;
            }

            if ($studentUpdates !== []) {
                $student->forceFill($studentUpdates)->save();
            }
        });

        $student->refresh();

        return response()->json([
            'message' => 'Student record updated.',
            'data' => $this->serializeStudentDetail($student, $admin),
        ]);
    }

    public function classFormOptions(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User || ! $this->hasAcademicOrRegistrarAuthority($admin)) {
            return $this->forbidden('Academic or registrar administrator permissions are required to view class options.');
        }

        $courses = Course::query()
            ->where(static function (Builder $q): void {
                $q->where('is_active', true)->orWhereNull('is_active');
            })
            ->orderBy('code')
            ->orderBy('curriculum_year')
            ->get(['id', 'code', 'title', 'curriculum_year']);

        $courseIds = $courses->pluck('id')->all();
        $requestedCourseIds = $request->input('course_ids');
        $subjectCourseFilter = is_array($requestedCourseIds) && $requestedCourseIds !== []
            ? array_values(array_intersect($courseIds, array_map(intval(...), $requestedCourseIds)))
            : $courseIds;

        $subjects = $subjectCourseFilter === []
            ? collect()
            : Subject::query()
                ->with('course:id,code,curriculum_year')
                ->whereIn('course_id', $subjectCourseFilter)
                ->orderBy('code')
                ->get(['id', 'code', 'title', 'course_id', 'academic_year', 'semester', 'units']);

        $shsTracks = [];
        $shsStrands = [];
        $shsSubjects = [];
        try {
            if (Schema::hasTable('shs_tracks')) {
                $shsTracks = ShsTrack::query()
                    ->orderBy('track_name')
                    ->get(['id', 'track_name'])
                    ->map(static fn (ShsTrack $track): array => [
                        'id' => (int) $track->id,
                        'name' => (string) $track->track_name,
                    ])
                    ->values()
                    ->all();
            }
            if (Schema::hasTable('shs_strands')) {
                $shsStrands = ShsStrand::query()
                    ->orderBy('strand_name')
                    ->get(['id', 'track_id', 'strand_name'])
                    ->map(static fn (ShsStrand $strand): array => [
                        'id' => (int) $strand->id,
                        'track_id' => (int) $strand->track_id,
                        'name' => (string) $strand->strand_name,
                    ])
                    ->values()
                    ->all();
            }
            if (Schema::hasTable('strand_subjects')) {
                $shsSubjects = StrandSubject::query()
                    ->orderBy('code')
                    ->get(['id', 'strand_id', 'code', 'title', 'grade_year'])
                    ->map(static fn (StrandSubject $subj): array => [
                        'id' => (int) $subj->id,
                        'strand_id' => (int) $subj->strand_id,
                        'code' => (string) $subj->code,
                        'title' => (string) $subj->title,
                        'grade_year' => $subj->grade_year !== null ? (string) $subj->grade_year : null,
                        'label' => $subj->grade_year
                            ? sprintf('%s - %s (Grade %s)', $subj->code, $subj->title, preg_replace('/^Grade\s*/i', '', (string) $subj->grade_year))
                            : sprintf('%s - %s', $subj->code, $subj->title),
                    ])
                    ->values()
                    ->all();
            }
        } catch (Throwable) {
        }

        return response()->json([
            'data' => [
                'courses' => $courses->map(static fn (Course $course): array => [
                    'id' => (int) $course->id,
                    'code' => (string) $course->code,
                    'title' => (string) ($course->title ?? ''),
                    'curriculum_year' => $course->curriculum_year ? (string) $course->curriculum_year : null,
                    'label' => $course->curriculum_year
                        ? sprintf('%s (%s)', $course->code, $course->curriculum_year)
                        : (string) $course->code,
                ])->values()->all(),
                'subjects' => $subjects->map(static fn (Subject $subject): array => [
                    'id' => (int) $subject->id,
                    'code' => (string) $subject->code,
                    'title' => (string) ($subject->title ?? ''),
                    'course_id' => (int) $subject->course_id,
                    'course_code' => (string) ($subject->course?->code ?? ''),
                    'academic_year' => $subject->academic_year ? (int) $subject->academic_year : null,
                    'semester' => $subject->semester !== null ? (string) $subject->semester : null,
                    'units' => $subject->units !== null ? (int) $subject->units : null,
                    'label' => sprintf(
                        '%s - %s (%s)',
                        $subject->code,
                        $subject->title,
                        $subject->course?->curriculum_year
                            ? sprintf('%s %s', $subject->course->code, $subject->course->curriculum_year)
                            : ($subject->course?->code ?? 'No Course'),
                    ),
                ])->values()->all(),
                'shs_tracks' => $shsTracks,
                'shs_strands' => $shsStrands,
                'shs_subjects' => $shsSubjects,
            ],
        ]);
    }

    public function classDetail(Request $request, int $classId): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User || ! $this->hasAcademicOrRegistrarAuthority($admin)) {
            return $this->forbidden('Academic or registrar administrator permissions are required to view class details.');
        }

        $cls = Classes::query()
            ->with(['Faculty', 'Room', 'Subject', 'ShsTrack', 'ShsStrand', 'schedules.room', 'class_enrollments.student.Course'])
            ->withCount('class_enrollments')
            ->find($classId);

        if (! $cls instanceof Classes) {
            return response()->json(['error' => true, 'message' => 'Class not found.'], 404);
        }

        return response()->json([
            'data' => $this->serializeClassDetail($cls),
        ]);
    }

    public function updateClass(
        Request $request,
        int $classId,
        ClassCurriculumPlacementService $curriculumPlacement,
    ): JsonResponse {
        $admin = $this->requireAcademicOrRegistrarAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Academic or registrar permissions are required to update classes.');
        }

        $cls = Classes::query()->find($classId);
        if (! $cls instanceof Classes) {
            return response()->json(['error' => true, 'message' => 'Class not found.'], 404);
        }

        $validated = $request->validate([
            'classification' => ['sometimes', 'nullable', 'string', 'in:college,shs'],
            'course_codes' => ['sometimes', 'nullable', 'array'],
            'course_codes.*' => ['integer'],
            'subject_ids' => ['sometimes', 'nullable', 'array'],
            'subject_ids.*' => ['integer'],
            'subject_id' => ['sometimes', 'nullable', 'integer'],
            'subject_code' => ['sometimes', 'nullable', 'string', 'max:255'],
            'shs_track_id' => ['sometimes', 'nullable', 'integer'],
            'shs_strand_id' => ['sometimes', 'nullable', 'integer'],
            'faculty_id' => ['sometimes', 'nullable', 'string', 'max:120'],
            'room_id' => ['sometimes', 'nullable', 'integer'],
            'delivery_mode' => ['sometimes', 'nullable', 'string', 'in:face_to_face,online_synchronous,online,online_asynchronous'],
            'section' => ['sometimes', 'nullable', 'string', 'max:80'],
            'maximum_slots' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:500'],
            'academic_year' => ['sometimes', 'nullable'],
            'grade_level' => ['sometimes', 'nullable', 'string', 'max:40'],
            'school_year' => ['sometimes', 'nullable', 'string', 'max:40'],
            'semester' => ['sometimes', 'nullable'],
        ]);

        if (array_key_exists('academic_year', $validated) && $validated['academic_year'] !== null) {
            $validated['academic_year'] = mb_trim((string) $validated['academic_year']);
            if ($validated['academic_year'] === '') {
                $validated['academic_year'] = null;
            }
        }
        if (array_key_exists('semester', $validated) && $validated['semester'] !== null) {
            $validated['semester'] = mb_trim((string) $validated['semester']);
        }

        $previousClassification = $cls->classification === 'shs' ? 'shs' : 'college';
        $classification = isset($validated['classification']) && is_string($validated['classification'])
            ? $validated['classification']
            : $previousClassification;
        $classificationChanged = array_key_exists('classification', $validated) && $classification !== $previousClassification;

        if (array_key_exists('faculty_id', $validated)) {
            $facId = is_string($validated['faculty_id']) ? mb_trim($validated['faculty_id']) : '';
            if ($facId === '') {
                $validated['faculty_id'] = null;
            } elseif (! Faculty::query()->whereKey($facId)->exists()) {
                return response()->json(['error' => true, 'message' => 'Selected faculty does not belong to this school.'], 422);
            } else {
                $validated['faculty_id'] = $facId;
            }
        }

        if (array_key_exists('delivery_mode', $validated) && $validated['delivery_mode'] !== null) {
            $validated['delivery_mode'] = ScheduleDelivery::canonicalize($validated['delivery_mode']);
        }
        $effectiveDelivery = (string) ($validated['delivery_mode'] ?? $cls->delivery_mode ?? Classes::DELIVERY_FACE_TO_FACE);
        if (ScheduleDelivery::isOnline($effectiveDelivery)) {
            $validated['room_id'] = null;
        } elseif (array_key_exists('room_id', $validated) && $validated['room_id'] !== null) {
            $roomId = (int) $validated['room_id'];
            if (! Room::query()->whereKey($roomId)->exists()) {
                return response()->json(['error' => true, 'message' => 'Selected room does not belong to this school.'], 422);
            }
            $validated['room_id'] = $roomId;
        }

        if ($classification === 'shs') {
            if ($classificationChanged) {
                $validated['course_codes'] = null;
                $validated['subject_ids'] = null;
                $validated['subject_id'] = null;
                $validated['academic_year'] = null;
            }

            if (array_key_exists('shs_track_id', $validated) && $validated['shs_track_id'] !== null) {
                if (! ShsTrack::query()->whereKey((int) $validated['shs_track_id'])->exists()) {
                    return response()->json(['error' => true, 'message' => 'Selected SHS track does not exist.'], 422);
                }
            }
            if (array_key_exists('shs_track_id', $validated) && ! array_key_exists('shs_strand_id', $validated) && $cls->shs_strand_id !== null) {
                $existingStrand = ShsStrand::query()->find((int) $cls->shs_strand_id);
                if ($validated['shs_track_id'] === null
                    || ! $existingStrand instanceof ShsStrand
                    || (int) $existingStrand->track_id !== (int) $validated['shs_track_id']) {
                    $validated['shs_strand_id'] = null;
                }
            }
            if (array_key_exists('shs_strand_id', $validated) && $validated['shs_strand_id'] !== null) {
                $strand = ShsStrand::query()->find((int) $validated['shs_strand_id']);
                if (! $strand instanceof ShsStrand) {
                    return response()->json(['error' => true, 'message' => 'Selected SHS strand does not exist.'], 422);
                }
                $effectiveTrackId = $validated['shs_track_id'] ?? $cls->shs_track_id;
                if ($effectiveTrackId !== null && (int) $strand->track_id !== (int) $effectiveTrackId) {
                    return response()->json(['error' => true, 'message' => 'Selected SHS strand does not belong to the chosen track.'], 422);
                }
            }
        } else {
            if ($classificationChanged) {
                $validated['shs_track_id'] = null;
                $validated['shs_strand_id'] = null;
                $validated['grade_level'] = null;
            }

            $updatingCurriculum = array_key_exists('course_codes', $validated)
                || array_key_exists('subject_ids', $validated)
                || array_key_exists('subject_id', $validated);

            if ($updatingCurriculum) {
                $courseCodes = array_values(array_unique(array_filter(
                    array_map(intval(...), Arr::wrap($validated['course_codes'] ?? $cls->course_codes ?? [])),
                    static fn (int $id): bool => $id > 0,
                )));
                $subjectIds = array_values(array_unique(array_filter(
                    array_map(intval(...), Arr::wrap($validated['subject_ids'] ?? ($validated['subject_id'] ?? $cls->subject_ids ?? []))),
                    static fn (int $id): bool => $id > 0,
                )));

                $validated['course_codes'] = $courseCodes;
                $validated['subject_ids'] = $subjectIds;

                if ($courseCodes !== [] || $subjectIds !== []) {
                    $validated = $curriculumPlacement->normalizeCollegeAttributes($validated, $cls);
                }

                if ($subjectIds !== []) {
                    $validated['subject_id'] = $subjectIds[0];
                    $codes = Subject::query()->whereIn('id', $subjectIds)->pluck('code')->filter()->unique()->values();
                    $generatedCode = $codes->implode(', ');
                    if (! isset($validated['subject_code']) || ! is_string($validated['subject_code']) || mb_trim($validated['subject_code']) === '') {
                        $validated['subject_code'] = $generatedCode;
                    }
                } else {
                    $validated['subject_id'] = null;
                }
            }
        }

        DB::transaction(static function () use ($cls, $validated): void {
            $locked = Classes::query()->whereKey($cls->id)->lockForUpdate()->firstOrFail();
            $locked->fill($validated);
            $locked->save();
        });

        $fresh = Classes::query()
            ->with(['Faculty', 'Room', 'Subject', 'ShsTrack', 'ShsStrand', 'schedules.room', 'class_enrollments.student.Course'])
            ->withCount('class_enrollments')
            ->findOrFail($cls->id);

        return response()->json([
            'message' => 'Class details updated.',
            'data' => $this->serializeClassDetail($fresh),
        ]);
    }

    public function schedules(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User || (! $this->hasAcademicOrRegistrarAuthority($admin) && $admin->role !== UserRole::MaintenanceStaff)) {
            return $this->forbidden('Academic, registrar, or facility permissions are required to view schedules.');
        }

        $rows = $this->querySerializedSchedules(
            q: mb_trim($request->string('q')->toString()),
            day: mb_trim($request->string('day')->toString()),
            roomId: $request->filled('room_id') ? (int) $request->input('room_id') : null,
        );

        return response()->json(['data' => $rows]);
    }

    public function roomSchedules(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User || (! $this->hasAcademicOrRegistrarAuthority($admin) && $admin->role !== UserRole::MaintenanceStaff)) {
            return $this->forbidden('Academic, registrar, or facility permissions are required to view room schedules.');
        }

        $q = mb_trim($request->string('q')->toString());
        $day = mb_trim($request->string('day')->toString());
        $roomId = $request->filled('room_id') ? (int) $request->input('room_id') : null;

        $currentTerm = $request->query('term') === 'current';
        $rooms = [];
        try {
            if (Schema::hasTable('rooms')) {
                $slotCounts = [];
                if (Schema::hasTable('schedule')) {
                    $slotCounts = Schedule::query()
                        ->whereHas('class', fn ($class) => $currentTerm ? $class->currentAcademicPeriod() : $class)
                        ->whereNotNull('room_id')
                        ->where(static function ($w): void {
                            $w->whereNull('delivery_mode')
                                ->orWhereNotIn('delivery_mode', ['online', 'online_synchronous', 'online_asynchronous']);
                        })
                        ->where(static function ($w): void {
                            $w->whereNull('status')
                                ->orWhereRaw('LOWER(status) NOT IN (?, ?)', ['cancelled', 'draft']);
                        })
                        ->selectRaw('room_id, COUNT(*) as cnt')
                        ->groupBy('room_id')
                        ->pluck('cnt', 'room_id')
                        ->all();
                }

                $rooms = Room::query()
                    ->orderBy('name')
                    ->limit(80)
                    ->get()
                    ->map(static fn (Room $r): array => [
                        'id' => (string) $r->id,
                        'name' => (string) ($r->name ?: 'Room'),
                        'building' => (string) ($r->building ?? 'Main Campus'),
                        'type' => (string) ($r->type ?? 'Classroom'),
                        'capacity' => (int) ($r->capacity ?? 0),
                        'is_active' => (bool) ($r->is_active ?? true),
                        'slots_count' => (int) ($slotCounts[$r->id] ?? 0),
                    ])
                    ->values()
                    ->all();
            }
        } catch (Throwable) {
        }

        $schedules = $this->querySerializedSchedules($q, $day, $roomId, $currentTerm);

        return response()->json([
            'data' => [
                'rooms' => $rooms,
                'schedules' => $schedules,
                ...($currentTerm ? ['term_scope' => 'current'] : []),
            ],
        ]);
    }

    public function storeSchedule(Request $request): JsonResponse
    {
        $admin = $this->requireAcademicOrRegistrarAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Academic or registrar permissions are required to add schedule slots.');
        }

        $validated = $request->validate([
            'class_id' => ['required', 'integer', 'exists:classes,id'],
            'day_of_week' => ['required', 'string', 'in:Monday,Tuesday,Wednesday,Thursday,Friday,Saturday,Sunday'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'room_id' => ['nullable', 'integer', 'exists:rooms,id'],
            'delivery_mode' => ['nullable', 'string', 'in:face_to_face,online_synchronous,online,online_asynchronous'],
            'status' => ['nullable', 'string', 'max:40'],
            'force' => ['nullable', 'boolean'],
        ]);

        $classId = (int) $validated['class_id'];
        $targetClass = Classes::query()->find($classId);
        if (! $targetClass instanceof Classes) {
            return response()->json([
                'error' => true,
                'message' => 'Class not found.',
            ], 404);
        }

        $day = (string) $validated['day_of_week'];
        $startStr = (string) $validated['start_time'];
        $endStr = (string) $validated['end_time'];
        $deliveryMode = ScheduleDelivery::canonicalize(
            $validated['delivery_mode'] ?? Classes::DELIVERY_FACE_TO_FACE,
        );
        $isOnline = ScheduleDelivery::isOnline($deliveryMode);
        $roomId = $isOnline ? null : (isset($validated['room_id']) ? (int) $validated['room_id'] : null);
        if ($roomId !== null && ! Room::query()->whereKey($roomId)->exists()) {
            return response()->json([
                'error' => true,
                'message' => 'Selected room does not belong to this school.',
            ], 422);
        }

        $status = isset($validated['status']) && mb_trim((string) $validated['status']) !== ''
            ? mb_trim((string) $validated['status'])
            : 'published';
        $force = (bool) ($validated['force'] ?? false);

        $scheduleNotifications = app(ClassScheduleChangeNotificationService::class);
        $oldSnapshot = $scheduleNotifications->snapshot($targetClass);

        $result = DB::transaction(function () use ($classId, $roomId, $day, $startStr, $endStr, $deliveryMode, $status, $force): Schedule|array {
            app(SchedulingService::class)->lockScheduleWrites();

            if (! $force && ! in_array(mb_strtolower($status), ['cancelled', 'draft'], true)) {
                $conflict = $this->detectScheduleConflict(
                    excludeScheduleId: null,
                    classId: $classId,
                    roomId: $roomId,
                    day: $day,
                    startStr: $startStr,
                    endStr: $endStr,
                    deliveryMode: $deliveryMode,
                );
                if ($conflict !== null) {
                    return $conflict;
                }
            }

            return Schedule::query()->create([
                'class_id' => $classId,
                'day_of_week' => $day,
                'start_time' => preg_match('/^\d{2}:\d{2}$/', $startStr) === 1 ? $startStr.':00' : $startStr,
                'end_time' => preg_match('/^\d{2}:\d{2}$/', $endStr) === 1 ? $endStr.':00' : $endStr,
                'room_id' => $roomId,
                'delivery_mode' => $deliveryMode,
                'status' => $status,
            ]);
        });

        if (is_array($result)) {
            return response()->json([
                'error' => true,
                'code' => 'SCHEDULE_CONFLICT',
                'conflict_type' => $result['type'],
                'message' => $result['message'],
            ], 409);
        }

        $targetClass->unsetRelation('schedules');
        $targetClass->unsetRelation('Schedule');
        $scheduleNotifications->notifyIfChanged($targetClass, $oldSnapshot, $admin);

        $schedule = $result;

        $schedule->load([
            'room',
            'class' => static fn ($b) => $b->with(['Faculty', 'Subject', 'Room'])->withCount('class_enrollments'),
        ]);

        return response()->json([
            'message' => 'Schedule slot added successfully.',
            'data' => $this->serializeScheduleRow($schedule),
        ], 201);
    }

    public function updateSchedule(Request $request, Schedule $schedule): JsonResponse
    {
        $admin = $this->requireAcademicOrRegistrarAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Academic or registrar permissions are required to update schedules.');
        }

        $targetClass = $schedule->class_id !== null ? Classes::query()->find($schedule->class_id) : null;
        if (! $targetClass instanceof Classes) {
            return response()->json([
                'error' => true,
                'message' => 'Schedule not found.',
            ], 404);
        }

        $validated = $request->validate([
            'day_of_week' => ['required', 'string', 'in:Monday,Tuesday,Wednesday,Thursday,Friday,Saturday,Sunday'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'room_id' => ['nullable', 'integer', 'exists:rooms,id'],
            'delivery_mode' => ['nullable', 'string', 'in:face_to_face,online_synchronous,online,online_asynchronous'],
            'status' => ['nullable', 'string', 'max:40'],
            'force' => ['nullable', 'boolean'],
        ]);

        $day = (string) $validated['day_of_week'];
        $startStr = (string) $validated['start_time'];
        $endStr = (string) $validated['end_time'];
        $deliveryMode = ScheduleDelivery::canonicalize(
            $validated['delivery_mode'] ?? $schedule->delivery_mode ?? Classes::DELIVERY_FACE_TO_FACE,
        );
        $isOnline = ScheduleDelivery::isOnline($deliveryMode);
        $roomId = $isOnline ? null : (isset($validated['room_id']) ? (int) $validated['room_id'] : null);
        if ($roomId !== null && ! Room::query()->whereKey($roomId)->exists()) {
            return response()->json([
                'error' => true,
                'message' => 'Selected room does not belong to this school.',
            ], 422);
        }

        $status = isset($validated['status']) && mb_trim((string) $validated['status']) !== ''
            ? mb_trim((string) $validated['status'])
            : ($schedule->status ?: 'published');
        $force = (bool) ($validated['force'] ?? false);

        $scheduleNotifications = app(ClassScheduleChangeNotificationService::class);
        $oldSnapshot = $scheduleNotifications->snapshot($targetClass);

        $conflict = DB::transaction(function () use ($schedule, $roomId, $day, $startStr, $endStr, $deliveryMode, $status, $force): ?array {
            app(SchedulingService::class)->lockScheduleWrites();

            if (! $force && ! in_array(mb_strtolower($status), ['cancelled', 'draft'], true)) {
                $detected = $this->detectScheduleConflict(
                    excludeScheduleId: $schedule->id,
                    classId: $schedule->class_id !== null ? (int) $schedule->class_id : null,
                    roomId: $roomId,
                    day: $day,
                    startStr: $startStr,
                    endStr: $endStr,
                    deliveryMode: $deliveryMode,
                );
                if ($detected !== null) {
                    return $detected;
                }
            }

            $schedule->forceFill([
                'day_of_week' => $day,
                'start_time' => preg_match('/^\d{2}:\d{2}$/', $startStr) === 1 ? $startStr.':00' : $startStr,
                'end_time' => preg_match('/^\d{2}:\d{2}$/', $endStr) === 1 ? $endStr.':00' : $endStr,
                'room_id' => $roomId,
                'delivery_mode' => $deliveryMode,
                'status' => $status,
            ])->save();

            return null;
        });

        if ($conflict !== null) {
            return response()->json([
                'error' => true,
                'code' => 'SCHEDULE_CONFLICT',
                'conflict_type' => $conflict['type'],
                'message' => $conflict['message'],
            ], 409);
        }

        $targetClass->unsetRelation('schedules');
        $targetClass->unsetRelation('Schedule');
        $scheduleNotifications->notifyIfChanged($targetClass, $oldSnapshot, $admin);

        $schedule->load([
            'room',
            'class' => static fn ($b) => $b->with(['Faculty', 'Subject', 'Room'])->withCount('class_enrollments'),
        ]);

        return response()->json([
            'message' => 'Schedule updated successfully.',
            'data' => $this->serializeScheduleRow($schedule),
        ]);
    }

    public function destroySchedule(Request $request, Schedule $schedule): JsonResponse
    {
        $admin = $this->requireAcademicOrRegistrarAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden('Academic or registrar permissions are required to delete schedules.');
        }

        $targetClass = $schedule->class_id !== null ? Classes::query()->find($schedule->class_id) : null;
        if (! $targetClass instanceof Classes) {
            return response()->json([
                'error' => true,
                'message' => 'Schedule not found.',
            ], 404);
        }

        $scheduleNotifications = app(ClassScheduleChangeNotificationService::class);
        $oldSnapshot = $scheduleNotifications->snapshot($targetClass);

        $scheduleId = (string) $schedule->id;
        $schedule->delete();

        $targetClass->unsetRelation('schedules');
        $targetClass->unsetRelation('Schedule');
        $scheduleNotifications->notifyIfChanged($targetClass, $oldSnapshot, $admin);

        return response()->json([
            'message' => 'Schedule slot removed successfully.',
            'data' => [
                'id' => $scheduleId,
                'deleted' => true,
            ],
        ]);
    }

    public function toggleMaintenance(Request $request): JsonResponse
    {
        $admin = $this->requireSystemAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden('System administrator permissions are required to toggle portal maintenance mode.');
        }

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        $general = GeneralSetting::query()->first();
        if (! $general instanceof GeneralSetting) {
            return response()->json(['error' => true, 'message' => 'General settings record not found.'], 404);
        }

        $general->school_portal_maintenance = (bool) $validated['enabled'];
        $general->save();

        return response()->json([
            'message' => $general->school_portal_maintenance
                ? 'Portal maintenance mode enabled.'
                : 'Portal maintenance mode disabled.',
            'data' => [
                'maintenance_mode' => (bool) $general->school_portal_maintenance,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeClassDetail(Classes $cls): array
    {
        $capacity = max(1, (int) ($cls->maximum_slots ?? 40));
        $enrolled = (int) ($cls->class_enrollments_count ?? 0);
        $fillPercent = (int) min(100, round(($enrolled / $capacity) * 100));

        $slots = $cls->schedules->map(static function (Schedule $s) use ($cls): array {
            $start = $s->start_time ? date('g:i A', strtotime((string) $s->start_time)) : 'TBA';
            $end = $s->end_time ? date('g:i A', strtotime((string) $s->end_time)) : '';

            return [
                'id' => (string) $s->id,
                'day' => ucfirst((string) ($s->day_of_week ?: 'TBA')),
                'time_range' => mb_trim($start.($end !== '' ? " – {$end}" : '')),
                'room_id' => $s->room_id !== null ? (string) $s->room_id : null,
                'start_time_24' => $s->start_time?->format('H:i'),
                'end_time_24' => $s->end_time?->format('H:i'),
                'status' => $s->status,
                'delivery_mode_raw' => ScheduleDelivery::canonicalize($s->delivery_mode ?: $cls->delivery_mode ?: Classes::DELIVERY_FACE_TO_FACE),
                'room_name' => (string) ($s->room?->name ?? $cls->Room?->name ?? 'TBA'),
                'building' => (string) ($s->room?->building ?? $cls->Room?->building ?? ''),
                'delivery_mode' => Str::headline((string) ($s->delivery_mode ?: $cls->delivery_mode ?: 'face_to_face')),
            ];
        })->values()->all();

        $roster = $cls->class_enrollments
            ->unique('student_id')
            ->take(45)
            ->map(static function ($ce): ?array {
                $st = $ce->student;
                if (! $st instanceof Student) {
                    return null;
                }
                $rawStatus = $st->status instanceof BackedEnum ? (string) $st->status->value : (string) ($st->status ?? 'active');

                return [
                    'id' => (string) $st->id,
                    'student_id' => (string) ($st->student_id ?? '—'),
                    'full_name' => (string) ($st->full_name ?: mb_trim("{$st->first_name} {$st->last_name}")),
                    'program' => (string) ($st->Course?->code ?? 'Student'),
                    'status' => ucfirst($rawStatus),
                ];
            })
            ->filter()
            ->values()
            ->all();

        $courseCodes = array_values(array_unique(array_filter(
            array_map(intval(...), Arr::wrap($cls->course_codes ?? [])),
            static fn (int $id): bool => $id > 0,
        )));
        $subjectIds = array_values(array_unique(array_filter(
            array_map(intval(...), Arr::wrap($cls->subject_ids ?: ($cls->subject_id ? [$cls->subject_id] : []))),
            static fn (int $id): bool => $id > 0,
        )));

        $associatedCoursesLabel = '';
        if ($cls->isShs()) {
            $associatedCoursesLabel = (string) ($cls->formatted_track_strand ?? '');
        } elseif ($courseCodes !== []) {
            $associatedCoursesLabel = Course::query()
                ->whereIn('id', $courseCodes)
                ->orderBy('code')
                ->get(['code', 'curriculum_year'])
                ->map(static fn (Course $c): string => $c->curriculum_year ? "{$c->code} ({$c->curriculum_year})" : (string) $c->code)
                ->implode(', ');
        }

        $scheduleAuditHistory = $this->buildClassScheduleAuditHistory($cls);

        return [
            'id' => (string) $cls->id,
            'subject_code' => (string) ($cls->subject_code ?: 'CLASS'),
            'subject_title' => (string) ($cls->Subject?->title ?? $cls->subject_title ?? $cls->subject_code ?? 'Class'),
            'section' => (string) ($cls->section ?: 'Section A'),
            'school_year' => (string) ($cls->school_year ?? ''),
            'semester' => (int) ($cls->semester ?? 1),
            'delivery_mode' => Str::headline((string) ($cls->delivery_mode ?: 'face_to_face')),
            'delivery_mode_raw' => ScheduleDelivery::canonicalize($cls->delivery_mode ?: Classes::DELIVERY_FACE_TO_FACE),
            'classification' => $cls->classification === 'shs' ? 'shs' : 'college',
            'academic_year' => $cls->academic_year !== null ? (string) $cls->academic_year : null,
            'grade_level' => $cls->grade_level !== null ? (string) $cls->grade_level : null,
            'faculty_id' => $cls->faculty_id !== null ? (string) $cls->faculty_id : null,
            'faculty_name' => (string) ($cls->Faculty?->full_name ?? 'TBA'),
            'faculty_email' => (string) ($cls->Faculty?->email ?? ''),
            'room_id' => $cls->room_id !== null ? (string) $cls->room_id : null,
            'room_name' => (string) ($cls->Room?->name ?? $cls->schedules->first()?->room?->name ?? 'TBA'),
            'building' => (string) ($cls->Room?->building ?? $cls->schedules->first()?->room?->building ?? ''),
            'course_codes' => $courseCodes,
            'subject_id' => $cls->subject_id !== null ? (int) $cls->subject_id : null,
            'subject_ids' => $subjectIds,
            'shs_track_id' => $cls->shs_track_id !== null ? (int) $cls->shs_track_id : null,
            'shs_strand_id' => $cls->shs_strand_id !== null ? (int) $cls->shs_strand_id : null,
            'associated_courses' => $associatedCoursesLabel,
            'enrolled_count' => $enrolled,
            'capacity' => $capacity,
            'fill_percent' => $fillPercent,
            'schedule_summary' => $this->formatClassScheduleSummary($cls),
            'schedules' => $slots,
            'roster' => $roster,
            'schedule_audit_history' => $scheduleAuditHistory,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildClassScheduleAuditHistory(Classes $cls): array
    {
        $entries = [];

        try {
            if (Schema::hasTable('activity_log')) {
                $scheduleIds = Schedule::withTrashed()
                    ->where('class_id', $cls->id)
                    ->pluck('id')
                    ->all();

                $activities = Activity::query()
                    ->with('causer:id,name,email')
                    ->where(static function (Builder $q) use ($cls, $scheduleIds): void {
                        $q->where(static function (Builder $sub) use ($cls): void {
                            $sub->where('subject_type', Classes::class)
                                ->where('subject_id', $cls->id);
                        });
                        if ($scheduleIds !== []) {
                            $q->orWhere(static function (Builder $sub) use ($scheduleIds): void {
                                $sub->where('subject_type', Schedule::class)
                                    ->whereIn('subject_id', $scheduleIds);
                            });
                        }
                    })
                    ->latest('created_at')
                    ->limit(15)
                    ->get();

                foreach ($activities as $activity) {
                    $entries[] = [
                        'id' => 'act-'.$activity->id,
                        'source' => $activity->subject_type === Schedule::class ? 'schedule' : 'class',
                        'event' => (string) ($activity->event ?? 'updated'),
                        'description' => (string) ($activity->description ?? 'Record updated'),
                        'actor' => (string) ($activity->causer?->name ?? 'System'),
                        'created_at' => $activity->created_at?->toIso8601String() ?? '',
                        'created_at_display' => $activity->created_at?->format('M j, Y · g:i A') ?? '',
                    ];
                }
            }

            if ($entries === [] && Schema::hasTable('class_schedule_changes')) {
                $changes = ClassScheduleChange::query()
                    ->with('changedBy:id,name')
                    ->where('class_id', $cls->id)
                    ->latest('created_at')
                    ->limit(10)
                    ->get();

                foreach ($changes as $change) {
                    $entries[] = [
                        'id' => 'chg-'.$change->id,
                        'source' => 'schedule',
                        'event' => 'updated',
                        'description' => sprintf(
                            'Schedule changed (%d -> %d meeting slot(s))',
                            count((array) ($change->old_schedule ?? [])),
                            count((array) ($change->new_schedule ?? [])),
                        ),
                        'actor' => (string) ($change->changedBy?->name ?? 'System'),
                        'created_at' => $change->created_at?->toIso8601String() ?? '',
                        'created_at_display' => $change->created_at?->format('M j, Y · g:i A') ?? '',
                    ];
                }
            }
        } catch (Throwable) {
        }

        return $entries;
    }

    /** @return Builder<StudentTuition> */
    private function studentPaymentAssessments(Student $student): Builder
    {
        return StudentTuition::query()
            ->where('student_id', $student->id)
            ->where(static function (Builder $query) use ($student): void {
                $query->whereNull('enrollment_id')
                    ->orWhereHas('enrollment', static function (Builder $enrollment) use ($student): void {
                        $enrollment->where('student_id', $student->id)
                            ->where('school_id', $student->school_id)
                            ->where(static function (Builder $outcome): void {
                                $outcome->whereNull('terminal_outcome')
                                    ->orWhereNotIn('terminal_outcome', ['cancelled', 'rejected']);
                            });
                    });
            });
    }

    /**
     * Detect room double-booking or instructor overlap for a proposed schedule slot.
     *
     * @return array{type: string, message: string}|null
     */
    private function detectScheduleConflict(
        ?int $excludeScheduleId,
        ?int $classId,
        ?int $roomId,
        string $day,
        string $startStr,
        string $endStr,
        string $deliveryMode,
    ): ?array {
        $newStartMin = $this->parseTimeMinutes($startStr);
        $newEndMin = $this->parseTimeMinutes($endStr);
        $isOnline = ScheduleDelivery::isOnline($deliveryMode);
        $targetClass = $classId !== null ? Classes::query()->with('Faculty')->find($classId) : null;

        $schoolYearVariants = [];
        if ($targetClass instanceof Classes && filled($targetClass->school_year)) {
            $normalizedSy = GeneralSettingsService::normalizeSchoolYear((string) $targetClass->school_year);
            $schoolYearVariants = array_values(array_unique([
                (string) $targetClass->school_year,
                $normalizedSy,
                str_replace(' ', '', $normalizedSy),
            ]));
        }
        $targetSemester = $targetClass?->semester;
        $targetSchoolId = $targetClass?->school_id;

        $scopeToTargetPeriod = static function ($classQuery) use ($targetSchoolId, $schoolYearVariants, $targetSemester): void {
            if ($targetSchoolId !== null) {
                $classQuery->where('school_id', $targetSchoolId);
            }
            if ($schoolYearVariants !== []) {
                $classQuery->whereIn('school_year', $schoolYearVariants);
            }
            if ($targetSemester !== null && $targetSemester !== '') {
                $classQuery->where('semester', $targetSemester);
            }
        };

        // 1. Physical room conflict check (scoped to school + academic term, excluding cancelled/draft)
        if (! $isOnline && $roomId !== null) {
            $sameRoomQuery = Schedule::query()
                ->with('class')
                ->where('room_id', $roomId)
                ->whereRaw('LOWER(day_of_week) = ?', [mb_strtolower($day)])
                ->where(static function ($w): void {
                    $w->whereNull('status')->orWhereRaw('LOWER(status) NOT IN (?, ?)', ['cancelled', 'draft']);
                })
                ->whereHas('class', $scopeToTargetPeriod);

            if ($excludeScheduleId !== null) {
                $sameRoomQuery->where('id', '!=', $excludeScheduleId);
            }

            foreach ($sameRoomQuery->get() as $other) {
                if (! $other->start_time || ! $other->end_time || ScheduleDelivery::isOnline($other->delivery_mode)) {
                    continue;
                }
                $otherStartMin = $this->parseTimeMinutes($other->start_time->format('H:i'));
                $otherEndMin = $this->parseTimeMinutes($other->end_time->format('H:i'));
                if ($newStartMin < $otherEndMin && $newEndMin > $otherStartMin) {
                    $otherCode = (string) ($other->class?->subject_code ?: 'Another class');
                    $otherSec = (string) ($other->class?->section ?: '');
                    $otherRange = $other->start_time->format('g:i A').' – '.$other->end_time->format('g:i A');
                    $roomName = (string) (Room::query()->whereKey($roomId)->value('name') ?? "Room #{$roomId}");

                    return [
                        'type' => 'room',
                        'message' => "{$roomName} is already booked on {$day} ({$otherRange}) by {$otherCode}".($otherSec !== '' ? " ({$otherSec})" : '').'.',
                    ];
                }
            }
        }

        // 2. Faculty conflict check (skip asynchronous online classes; scoped to school + academic term)
        if ($targetClass instanceof Classes && ! ScheduleDelivery::isAsynchronousOnline($deliveryMode)) {
            $facultyId = $targetClass->faculty_id;

            if ($facultyId !== null) {
                $sameFacultyQuery = Schedule::query()
                    ->with('class')
                    ->whereRaw('LOWER(day_of_week) = ?', [mb_strtolower($day)])
                    ->where(static function ($w): void {
                        $w->whereNull('status')->orWhereRaw('LOWER(status) NOT IN (?, ?)', ['cancelled', 'draft']);
                    })
                    ->whereHas('class', static function ($c) use ($facultyId, $scopeToTargetPeriod): void {
                        $c->where('faculty_id', $facultyId);
                        $scopeToTargetPeriod($c);
                    });

                if ($excludeScheduleId !== null) {
                    $sameFacultyQuery->where('id', '!=', $excludeScheduleId);
                }

                foreach ($sameFacultyQuery->get() as $other) {
                    if (! $other->start_time || ! $other->end_time || ScheduleDelivery::isAsynchronousOnline($other->delivery_mode)) {
                        continue;
                    }
                    $otherStartMin = $this->parseTimeMinutes($other->start_time->format('H:i'));
                    $otherEndMin = $this->parseTimeMinutes($other->end_time->format('H:i'));
                    if ($newStartMin < $otherEndMin && $newEndMin > $otherStartMin) {
                        $otherCode = (string) ($other->class?->subject_code ?: 'another class');
                        $otherSec = (string) ($other->class?->section ?: '');
                        $otherRange = $other->start_time->format('g:i A').' – '.$other->end_time->format('g:i A');
                        $facultyName = (string) ($targetClass->Faculty?->full_name ?: 'Assigned instructor');

                        return [
                            'type' => 'faculty',
                            'message' => "{$facultyName} is already teaching {$otherCode}".($otherSec !== '' ? " ({$otherSec})" : '')." on {$day} ({$otherRange}).",
                        ];
                    }
                }
            }
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function querySerializedSchedules(string $q, string $day, ?int $roomId, bool $currentTerm = false): array
    {
        $query = Schedule::query()
            ->whereHas('class', fn ($class) => $currentTerm ? $class->currentAcademicPeriod() : $class)
            ->with([
                'room',
                'class' => static fn ($b) => $b->with(['Faculty', 'Subject', 'Room'])->withCount('class_enrollments'),
            ]);

        if ($roomId !== null && $roomId > 0) {
            $query->where('room_id', $roomId);
        }

        if ($day !== '' && mb_strtolower($day) !== 'all') {
            $dayNeedle = mb_strtolower($day);
            $query->whereRaw('LOWER(day_of_week) LIKE ?', ["{$dayNeedle}%"]);
        }

        if ($q !== '') {
            $like = '%'.mb_strtolower($q).'%';
            $query->where(static function ($nested) use ($like): void {
                $nested->whereRaw('LOWER(day_of_week) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(delivery_mode) LIKE ?', [$like])
                    ->orWhereHas('room', static function ($r) use ($like): void {
                        $r->whereRaw('LOWER(name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(building) LIKE ?', [$like]);
                    })
                    ->orWhereHas('class', static function ($c) use ($like): void {
                        $c->whereRaw('LOWER(subject_code) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(section) LIKE ?', [$like])
                            ->orWhereHas('Subject', static fn ($s) => $s->whereRaw('LOWER(title) LIKE ?', [$like]))
                            ->orWhereHas('Faculty', static fn ($f) => $f->whereRaw('LOWER(first_name) LIKE ?', [$like])->orWhereRaw('LOWER(last_name) LIKE ?', [$like]));
                    });
            });
        }

        $dayRank = [
            'monday' => 1,
            'tuesday' => 2,
            'wednesday' => 3,
            'thursday' => 4,
            'friday' => 5,
            'saturday' => 6,
            'sunday' => 7,
        ];

        return $query
            ->orderBy('start_time')
            ->limit(400)
            ->get()
            ->sortBy(static function (Schedule $s) use ($dayRank): string {
                $d = $dayRank[mb_strtolower((string) ($s->day_of_week ?? ''))] ?? 9;
                $t = $s->start_time ? $s->start_time->format('H:i') : '99:99';

                return "{$d}-{$t}";
            })
            ->map(fn (Schedule $s): array => $this->serializeScheduleRow($s))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeScheduleRow(Schedule $s): array
    {
        $cls = $s->class;
        $start = $s->start_time ? $s->start_time->format('g:i A') : 'TBA';
        $end = $s->end_time ? $s->end_time->format('g:i A') : '';
        $start24 = $s->start_time ? $s->start_time->format('H:i') : '09:00';
        $end24 = $s->end_time ? $s->end_time->format('H:i') : '10:30';
        $dayRaw = ucfirst((string) ($s->day_of_week ?: 'TBA'));
        $rawMode = ScheduleDelivery::canonicalize($s->delivery_mode ?: $cls?->delivery_mode ?: Classes::DELIVERY_FACE_TO_FACE);
        $isOnline = ScheduleDelivery::isOnline($rawMode);
        $room = $isOnline ? null : ($s->room ?? $cls?->Room);

        return [
            'id' => (string) $s->id,
            'class_id' => (string) ($cls?->id ?? $s->class_id ?? ''),
            'room_id' => $room ? (string) $room->id : '',
            'faculty_id' => $cls?->faculty_id ? (string) $cls->faculty_id : '',
            'day' => $dayRaw,
            'day_short' => mb_substr($dayRaw, 0, 3),
            'start_time' => $start,
            'end_time' => $end,
            'start_time_24' => $start24,
            'end_time_24' => $end24,
            'time_range' => mb_trim($start.($end !== '' ? " – {$end}" : '')),
            'subject_code' => (string) ($cls?->subject_code ?: 'CLASS'),
            'subject_title' => (string) ($cls?->Subject?->title ?? $cls?->subject_title ?? $cls?->subject_code ?? 'Class'),
            'section' => (string) ($cls?->section ?: 'Section A'),
            'faculty_name' => (string) ($cls?->Faculty?->full_name ?? 'TBA'),
            'room_name' => $isOnline ? 'Online' : (string) ($room?->name ?? 'TBA'),
            'building' => $isOnline ? '' : (string) ($room?->building ?? ''),
            'delivery_mode' => Str::headline($rawMode),
            'delivery_mode_raw' => $rawMode,
            'status' => (string) ($s->status ?: 'active'),
            'enrolled_count' => (int) ($cls?->class_enrollments_count ?? 0),
            'capacity' => (int) ($cls?->maximum_slots ?? 40),
        ];
    }

    private function parseTimeMinutes(string $hhmm): int
    {
        $parts = explode(':', $hhmm);

        return ((int) ($parts[0] ?? 0)) * 60 + ((int) ($parts[1] ?? 0));
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, list<string>>  $columnMap
     */
    private function applyColumnMappedUpdates(
        \Illuminate\Database\Eloquent\Model $model,
        string $table,
        array $input,
        array $columnMap,
    ): void {
        foreach ($input as $key => $rawVal) {
            $columns = $columnMap[$key] ?? [];
            $clean = is_string($rawVal) ? mb_trim($rawVal) : $rawVal;
            if ($clean === '') {
                $clean = null;
            }
            foreach ($columns as $col) {
                if (Schema::hasColumn($table, $col)) {
                    $model->setAttribute($col, $clean);
                }
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeStudentDetail(Student $student, ?User $actor = null): array
    {
        $student->load([
            'school',
            'Course',
            'shsStrand',
            'shsTrack',
            'personalInfo',
            'studentContactsInfo',
            'studentParentInfo',
            'studentEducationInfo',
            'user:id,name,email,role,suspended_at,email_verified_at,avatar_url',
            'StudentTuition',
            'clearances',
            'classEnrollments.class.Subject',
            'classEnrollments.class.Faculty',
            'classEnrollments.class.Room',
            'classEnrollments.class.schedules.room',
            'subjectEnrolled.subject',
            'subjects',
        ]);

        $rawStatus = $student->status instanceof BackedEnum
            ? (string) $student->status->value
            : (string) ($student->status ?? 'enrolled');
        $statusEnum = StudentStatus::tryFrom($rawStatus);
        $statusLabel = $statusEnum?->getLabel() ?? Str::headline($rawStatus);

        $rawType = $student->student_type instanceof BackedEnum
            ? (string) $student->student_type->value
            : (string) ($student->student_type ?? 'college');
        $typeEnum = StudentType::tryFrom($rawType);
        $typeLabel = $typeEnum?->getLabel() ?? Str::headline($rawType);

        $tuitions = $student->StudentTuition;
        $overallTuition = round((float) $tuitions->sum('overall_tuition'), 2);
        $balance = round((float) $tuitions->sum('total_balance'), 2);
        $totalPaid = round(max(0.0, $overallTuition - $balance), 2);
        $collectionPct = $overallTuition > 0.0 ? (int) min(100, round(($totalPaid / $overallTuition) * 100)) : 100;
        $latestClearance = $student->clearances->sortByDesc('id')->first();

        $holds = [];
        try {
            if (Schema::hasTable('student_holds')) {
                $holds = StudentHold::query()
                    ->where('student_id', $student->id)
                    ->where('status', StudentHold::StatusActive)
                    ->latest('placed_at')
                    ->get()
                    ->map(static fn (StudentHold $h): array => [
                        'id' => 'HOLD-'.$h->id,
                        'title' => (string) ($h->title ?: 'Student Hold'),
                        'office' => StudentHold::OFFICES[$h->office] ?? ucfirst((string) $h->office),
                        'severity' => (string) ($h->severity ?: StudentHold::SeverityBlocking),
                        'reason' => (string) ($h->reason ?? ''),
                    ])
                    ->values()
                    ->all();
            }
        } catch (Throwable) {
        }

        $enrolledClasses = [];
        foreach ($student->classEnrollments->unique('class_id')->take(15) as $ce) {
            $cls = $ce->class;
            if (! $cls instanceof Classes) {
                continue;
            }
            $enrolledClasses[] = [
                'class_id' => (string) $cls->id,
                'subject_code' => (string) ($cls->subject_code ?: 'CLASS'),
                'subject_title' => (string) ($cls->Subject?->title ?? $cls->subject_title ?? $cls->subject_code ?? 'Class'),
                'section' => (string) ($cls->section ?: 'Section A'),
                'faculty_name' => (string) ($cls->Faculty?->full_name ?? 'TBA'),
                'room_name' => (string) ($cls->Room?->name ?? $cls->schedules->first()?->room?->name ?? 'TBA'),
                'schedule_summary' => $this->formatClassScheduleSummary($cls),
            ];
        }

        $recentPayments = [];
        try {
            $recentPayments = StudentTransaction::query()
                ->with('transaction:id,invoicenumber,transaction_number,payment_method,transaction_date')
                ->where('student_id', $student->id)
                ->latest('id')
                ->limit(6)
                ->get()
                ->map(static function (StudentTransaction $row): array {
                    $tx = $row->transaction;
                    $rawMethod = $tx?->payment_method;
                    $methodLabel = $rawMethod instanceof BackedEnum
                        ? Str::headline((string) $rawMethod->value)
                        : (filled($rawMethod) ? Str::headline((string) $rawMethod) : 'Cash');

                    return [
                        'id' => (string) $row->id,
                        'receipt_number' => (string) ($tx?->invoicenumber ?: $tx?->transaction_number ?: 'TX-'.$row->id),
                        'amount' => round((float) ($row->amount ?? 0.0), 2),
                        'payment_method' => $methodLabel,
                        'paid_at' => ($tx?->transaction_date ?? $row->created_at)?->format('M j, Y') ?? 'Recent',
                    ];
                })
                ->values()
                ->all();
        } catch (Throwable) {
        }

        $documents = [];
        try {
            if (Schema::hasTable('student_document_records')) {
                $documents = StudentDocumentRecord::query()
                    ->where('student_id', $student->id)
                    ->latest('id')
                    ->limit(8)
                    ->get()
                    ->map(static fn (StudentDocumentRecord $d): array => [
                        'id' => (string) $d->id,
                        'label' => Str::headline((string) ($d->document_key ?: $d->document_type ?? 'document')),
                        'status' => (string) ($d->status ?: 'pending_review'),
                    ])
                    ->values()
                    ->all();
            }
        } catch (Throwable) {
        }

        $yearInt = (int) ($student->academic_year ?? 0);
        $yearLabel = match ($yearInt) {
            1 => '1st Year',
            2 => '2nd Year',
            3 => '3rd Year',
            4 => '4th Year',
            5 => '5th Year',
            11 => 'Grade 11',
            12 => 'Grade 12',
            default => $yearInt > 0 ? "Year {$yearInt}" : $typeLabel,
        };

        $personal = $student->personalInfo;
        $contact = $student->studentContactsInfo;
        $parents = $student->studentParentInfo;
        $education = $student->studentEducationInfo;
        $linkedUser = $student->user;

        $scholarshipRaw = $student->scholarship_type instanceof BackedEnum
            ? (string) $student->scholarship_type->value
            : (string) ($student->scholarship_type ?? '');

        $settingsService = app(GeneralSettingsService::class);
        $currentSchoolYear = $settingsService->getCurrentSchoolYearString();
        $currentSemester = $settingsService->getCurrentSemester();
        $latestEnrollment = StudentEnrollment::query()
            ->where('student_id', $student->id)
            ->orderByRaw("CASE WHEN LOWER(COALESCE(status, '')) IN ('cancelled', 'rejected') THEN 1 ELSE 0 END")
            ->latest('id')
            ->first();

        $checklistData = [
            'checklist' => [],
            'non_credited_subjects' => [],
            'grading_config' => null,
        ];
        try {
            $checklistData = app(StudentChecklistService::class)->buildAdminChecklistData(
                $student,
                $currentSchoolYear,
                stringifyIds: true,
            );
        } catch (Throwable) {
        }

        $isGradeReleaseAdmin = $actor instanceof User && in_array($actor->role, [
            UserRole::Developer,
            UserRole::SuperAdmin,
            UserRole::Admin,
        ], true);
        $canManageGradeClearance = $isGradeReleaseAdmin || ($actor instanceof User && (bool) $actor->can('manage_clearance'));
        $canPublishGrades = $isGradeReleaseAdmin
            || ($actor instanceof User
                && ($actor->isAdministrative() || in_array($actor->role, [UserRole::Registrar, UserRole::AssistantRegistrar], true))
                && (bool) $actor->can('Update:Student'));
        $canViewGradeRelease = $canManageGradeClearance || $canPublishGrades || ($actor instanceof User && (bool) $actor->can('view_clearance'));

        $gradeReleaseSettings = null;
        $gradeReleasePeriods = [];
        try {
            $gradeReleases = app(GradeReleaseService::class);
            $gradeReleaseSettings = $gradeReleases->config();
            if ($canViewGradeRelease) {
                $gradeReleasePeriods = array_map(static function (array $period): array {
                    $notif = is_array($period['notification_status'] ?? null) ? $period['notification_status'] : null;
                    $notifSummary = null;
                    if ($notif !== null) {
                        $parts = array_filter([
                            isset($notif['mail']) ? 'Mail: '.$notif['mail'] : null,
                            isset($notif['database']) ? 'Portal: '.$notif['database'] : null,
                        ]);
                        $notifSummary = $parts !== [] ? implode(' · ', $parts) : null;
                    }

                    $pendingChanges = array_map(static fn (array $change): array => [
                        'subject_enrollment_id' => (string) ($change['subject_enrollment_id'] ?? ''),
                        'label' => (string) ($change['label'] ?? ''),
                        'old_grade' => isset($change['old_grade']) ? (string) $change['old_grade'] : null,
                        'new_grade' => isset($change['new_grade']) ? (string) $change['new_grade'] : null,
                        'change_type' => (string) ($change['change_type'] ?? 'changed'),
                    ], is_array($period['pending_changes'] ?? null) ? $period['pending_changes'] : []);

                    $events = array_map(static fn (array $event): array => [
                        'id' => (string) ($event['id'] ?? ''),
                        'event' => (string) ($event['event'] ?? ''),
                        'actor' => isset($event['actor']) ? (string) $event['actor'] : null,
                        'at' => isset($event['at']) ? (string) $event['at'] : null,
                        'revision' => isset($event['revision']) && is_numeric($event['revision']) ? (int) $event['revision'] : null,
                        'reason' => isset($event['reason']) ? (string) $event['reason'] : null,
                        'forced' => (bool) ($event['forced'] ?? false),
                    ], is_array($period['events'] ?? null) ? $period['events'] : []);

                    return [
                        'school_year' => (string) ($period['school_year'] ?? ''),
                        'semester' => (int) ($period['semester'] ?? 1),
                        'is_current' => (bool) ($period['is_current'] ?? false),
                        'direct_visibility' => isset($period['direct_visibility']) ? (bool) $period['direct_visibility'] : null,
                        'allow_partial_publish' => isset($period['allow_partial_publish']) ? (bool) $period['allow_partial_publish'] : null,
                        'clearance_required' => (bool) ($period['clearance_required'] ?? false),
                        'blocked_by_hold' => (bool) ($period['blocked_by_hold'] ?? false),
                        'clearance' => $period['clearance'] ?? null,
                        'total' => (int) ($period['total'] ?? 0),
                        'graded' => (int) ($period['graded'] ?? 0),
                        'missing' => (int) ($period['missing'] ?? 0),
                        'missing_items' => array_values(array_map('strval', is_array($period['missing_items'] ?? null) ? $period['missing_items'] : [])),
                        'published_at' => isset($period['published_at']) ? (string) $period['published_at'] : null,
                        'revision' => isset($period['revision']) && is_numeric($period['revision']) ? (int) $period['revision'] : null,
                        'needs_correction_reason' => (bool) ($period['needs_correction_reason'] ?? false),
                        'has_changes' => (bool) ($period['has_changes'] ?? false),
                        'pending_changes' => $pendingChanges,
                        'is_partial_release' => (bool) ($period['is_partial_release'] ?? false),
                        'published_graded_count' => (int) ($period['published_graded_count'] ?? 0),
                        'student_can_view' => isset($period['student_can_view']) ? (bool) $period['student_can_view'] : null,
                        'can_force_publish' => isset($period['can_force_publish']) ? (bool) $period['can_force_publish'] : null,
                        'notification_summary' => $notifSummary,
                        'events' => $events,
                    ];
                }, $gradeReleases->periods($student));
            }
        } catch (Throwable) {
        }

        return [
            'id' => (string) $student->id,
            'student_id' => (string) ($student->student_id ?? '—'),
            'lrn' => (string) ($student->lrn ?? ''),
            'first_name' => (string) ($student->first_name ?? ''),
            'middle_name' => (string) ($student->middle_name ?? ''),
            'last_name' => (string) ($student->last_name ?? ''),
            'suffix' => (string) ($student->suffix ?? ''),
            'full_name' => (string) ($student->full_name ?: mb_trim("{$student->first_name} {$student->last_name}")),
            'student_type' => $rawType,
            'student_type_label' => $typeLabel,
            'course_id' => $student->course_id !== null ? (string) $student->course_id : '',
            'program' => (string) ($student->Course?->code ?? $typeLabel),
            'program_title' => (string) ($student->Course?->title ?? $student->Course?->code ?? $typeLabel),
            'academic_year' => $yearInt,
            'year_level' => $yearLabel,
            'status_key' => $rawStatus,
            'status' => $statusLabel,
            'shs_track' => (string) ($student->shsTrack?->name ?? ''),
            'shs_strand' => (string) ($student->shsStrand?->name ?? $student->shsStrand?->code ?? ''),
            'scholarship_type' => $scholarshipRaw,
            'scholarship_details' => (string) ($student->scholarship_details ?? ''),
            'remarks' => (string) ($student->remarks ?? ''),

            // Personal & contact
            'email' => (string) ($student->email ?? ''),
            'phone' => (string) ($student->phone ?: $contact?->personal_contact ?? ''),
            'birth_date' => $student->birth_date instanceof Carbon
                ? $student->birth_date->toDateString()
                : (is_string($student->birth_date) ? mb_substr($student->birth_date, 0, 10) : ''),
            'birth_date_label' => $student->birth_date instanceof Carbon
                ? $student->birth_date->format('M j, Y')
                : (filled($student->birth_date) ? (string) $student->birth_date : ''),
            'age' => $student->birth_date instanceof Carbon ? $student->birth_date->age : (int) ($student->age ?? 0),
            'gender' => (string) ($student->gender ?? ''),
            'civil_status' => (string) ($student->civil_status ?: $personal?->civil_status ?? ''),
            'nationality' => (string) ($student->nationality ?: $personal?->citizenship ?? ''),
            'religion' => (string) ($student->religion ?: $personal?->religion ?? ''),
            'address' => (string) ($student->address ?? ''),
            'city_of_origin' => (string) ($student->city_of_origin ?? ''),
            'province_of_origin' => (string) ($student->province_of_origin ?? ''),
            'birthplace' => (string) ($personal?->birthplace ?: $personal?->place_of_birth ?? ''),
            'blood_type' => (string) ($personal?->blood_type ?? ''),
            'current_address' => (string) ($personal?->current_adress ?? $student->address ?? ''),
            'permanent_address' => (string) ($personal?->permanent_address ?? $student->address ?? ''),
            'hobbies' => (string) ($personal?->hobbies ?? ''),
            'special_skills' => (string) ($personal?->special_skills ?? ''),

            // Emergency & social contact
            'emergency_contact' => (string) ($student->emergency_contact ?? ''),
            'emergency_contact_name' => (string) ($contact?->emergency_contact_name ?: $student->emergency_contact ?? ''),
            'emergency_contact_phone' => (string) ($contact?->emergency_contact_phone ?? ''),
            'emergency_contact_relationship' => (string) ($contact?->emergency_contact_relationship ?? ''),
            'emergency_contact_address' => (string) ($contact?->emergency_contact_address ?? ''),
            'facebook' => (string) ($contact?->facebook ?: $contact?->facebook_contact ?? ''),

            // Family / Parents & Guardian
            'father_name' => (string) ($parents?->father_name ?: $parents?->fathers_name ?? ''),
            'father_occupation' => (string) ($parents?->father_occupation ?: $personal?->father_occupation ?? ''),
            'father_contact' => (string) ($parents?->father_contact ?? ''),
            'father_email' => (string) ($parents?->father_email ?? ''),
            'mother_name' => (string) ($parents?->mother_name ?: $parents?->mothers_name ?? ''),
            'mother_occupation' => (string) ($parents?->mother_occupation ?: $personal?->mother_occupation ?? ''),
            'mother_contact' => (string) ($parents?->mother_contact ?? ''),
            'mother_email' => (string) ($parents?->mother_email ?? ''),
            'guardian_name' => (string) ($parents?->guardian_name ?? ''),
            'guardian_relationship' => (string) ($parents?->guardian_relationship ?? ''),
            'guardian_contact' => (string) ($parents?->guardian_contact ?? ''),
            'guardian_email' => (string) ($parents?->guardian_email ?? ''),
            'family_address' => (string) ($parents?->family_address ?? ''),

            // Education background
            'elementary_school' => (string) ($education?->elementary_school ?? ''),
            'elementary_year_graduated' => (string) ($education?->elementary_year_graduated ?: $education?->elementary_graduate_year ?? ''),
            'junior_high_school' => (string) ($education?->junior_high_school_name ?: $education?->high_school ?? ''),
            'junior_high_year_graduated' => (string) ($education?->junior_high_graduation_year ?: $education?->high_school_year_graduated ?? ''),
            'senior_high_school' => (string) ($education?->senior_high_name ?: $education?->senior_high_school ?? ''),
            'senior_high_year_graduated' => (string) ($education?->senior_high_year_graduated ?: $education?->senior_high_graduate_year ?? ''),
            'college_school' => (string) ($education?->college_school ?? ''),
            'college_course' => (string) ($education?->college_course ?? ''),
            'college_year_graduated' => (string) ($education?->college_year_graduated ?? ''),

            // Linked portal account
            'linked_user' => $linkedUser instanceof User ? [
                'id' => (string) $linkedUser->id,
                'name' => (string) $linkedUser->name,
                'email' => (string) $linkedUser->email,
                'role_label' => (string) ($linkedUser->role?->getLabel() ?? 'Student'),
                'is_suspended' => $linkedUser->suspended_at !== null,
                'email_verified' => $linkedUser->hasVerifiedEmail(),
            ] : null,

            // Clearance, academic & backward-compatible financial summary
            'is_cleared' => $latestClearance ? (bool) $latestClearance->is_cleared : ($holds === []),
            'overall_tuition' => $overallTuition,
            'total_paid' => $totalPaid,
            'balance' => $balance,
            'collection_percent' => $collectionPct,
            'active_holds' => $holds,
            'enrolled_classes' => $enrolledClasses,
            'recent_payments' => $recentPayments,
            'documents' => $documents,

            // Current enrollment & authoritative curriculum checklist / grading policy
            'current_enrollment_id' => $latestEnrollment instanceof StudentEnrollment ? (string) $latestEnrollment->id : null,
            'current_enrollment_status' => $latestEnrollment instanceof StudentEnrollment ? (string) ($latestEnrollment->status ?? '') : null,
            'current_school_year' => $latestEnrollment?->school_year ?: $currentSchoolYear,
            'current_semester' => $latestEnrollment?->semester ? (int) $latestEnrollment->semester : $currentSemester,
            'checklist' => $checklistData['checklist'],
            'non_credited_subjects' => $checklistData['non_credited_subjects'],
            'grading_config' => $checklistData['grading_config'],
            'grade_release_settings' => $gradeReleaseSettings,
            'grade_release_periods' => $gradeReleasePeriods,
            'can_view_grade_release' => $canViewGradeRelease,
            'can_publish_grades' => $canPublishGrades,
            'can_manage_grade_clearance' => $canManageGradeClearance,
            'audit_logs' => $this->buildStudentAuditLogs($student),
        ];
    }

    /** @return list<array{id: string, action: string, description: string, actor: string, at: string}> */
    private function buildStudentAuditLogs(Student $student): array
    {
        try {
            if (! Schema::hasTable('activity_log')) {
                return [];
            }

            return Activity::query()
                ->with('causer:id,name')
                ->where('subject_type', Student::class)
                ->where('subject_id', $student->id)
                ->latest('created_at')
                ->limit(40)
                ->get()
                ->map(static fn (Activity $activity): array => [
                    'id' => (string) $activity->id,
                    'action' => (string) ($activity->event ?? $activity->log_name ?? 'activity'),
                    'description' => (string) ($activity->description ?: 'Student activity recorded'),
                    'actor' => (string) ($activity->causer?->name ?? 'System'),
                    'at' => $activity->created_at?->format('M j, Y g:i A') ?? 'Recently',
                ])
                ->values()
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    private function formatClassScheduleSummary(Classes $cls): string
    {
        $schedules = $cls->schedules;
        if ($schedules->isEmpty()) {
            return 'Schedule TBA';
        }
        $days = $schedules->pluck('day_of_week')
            ->filter()
            ->map(static fn (mixed $d): string => ucfirst(mb_substr((string) $d, 0, 3)))
            ->unique()
            ->implode('/');
        $first = $schedules->first();
        $start = $first?->start_time ? date('g:i A', strtotime((string) $first->start_time)) : '';
        $end = $first?->end_time ? date('g:i A', strtotime((string) $first->end_time)) : '';

        return mb_trim("{$days} {$start}".($end !== '' ? "–{$end}" : '')) ?: 'Schedule TBA';
    }

    /** @return array<string, string|null> */
    private function offlineStudentProfileValues(Student $student): array
    {
        $values = [];
        foreach (array_keys(self::OFFLINE_PROFILE_RULES) as $field) {
            $value = Str::trim((string) $student->getRawOriginal($field));
            $values[$field] = $value === '' ? null : $value;
        }

        return $values;
    }

    private function requireAdmin(Request $request): ?User
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return null;
        }
        if ($user->role?->canAccessAdminPortal()) {
            return $user;
        }

        return null;
    }

    private function requireSystemAdmin(Request $request): ?User
    {
        $user = $this->requireAdmin($request);
        if (! $user instanceof User) {
            return null;
        }

        return in_array($user->role, [
            UserRole::Developer,
            UserRole::SuperAdmin,
            UserRole::Admin,
            UserRole::President,
            UserRole::VicePresident,
        ], true) ? $user : null;
    }

    private function requireFinanceAdmin(Request $request): ?User
    {
        $user = $this->requireAdmin($request);
        if (! $user instanceof User) {
            return null;
        }

        if (
            ($user->role?->isFinance() ?? false)
            || in_array($user->role, [
                UserRole::Developer,
                UserRole::SuperAdmin,
                UserRole::Admin,
                UserRole::President,
                UserRole::VicePresident,
            ], true)
            || $user->can('manage_tuition_fees')
        ) {
            return $user;
        }

        return null;
    }

    private function requireAcademicOrRegistrarAdmin(Request $request): ?User
    {
        $user = $this->requireAdmin($request);
        if (! $user instanceof User) {
            return null;
        }

        if (
            ($user->role?->isAdministrative() ?? false)
            || in_array($user->role, [UserRole::Registrar, UserRole::AssistantRegistrar], true)
        ) {
            return $user;
        }

        return null;
    }

    private function hasAcademicOrRegistrarAuthority(User $user): bool
    {
        return ($user->role?->isAdministrative() ?? false)
            || in_array($user->role, [UserRole::Registrar, UserRole::AssistantRegistrar], true);
    }

    private function hasFinanceAuthority(User $user): bool
    {
        return ($user->role?->isFinance() ?? false)
            || in_array($user->role, [
                UserRole::Developer,
                UserRole::SuperAdmin,
                UserRole::Admin,
                UserRole::President,
                UserRole::VicePresident,
            ], true)
            || $user->can('manage_tuition_fees');
    }

    private function hasStudentAffairsAuthority(User $user): bool
    {
        return in_array($user->role, [
            UserRole::StudentAffairsOfficer,
            UserRole::GuidanceCounselor,
        ], true);
    }

    private function canViewStudentDirectory(User $user): bool
    {
        return $this->hasAcademicOrRegistrarAuthority($user)
            || $this->hasFinanceAuthority($user)
            || $this->hasStudentAffairsAuthority($user)
            || $user->can('ViewAny:Student');
    }

    private function canViewFacultyDirectory(User $user): bool
    {
        return $this->hasAcademicOrRegistrarAuthority($user)
            || $user->role === UserRole::HRManager;
    }

    private function canViewEnrollments(User $user): bool
    {
        return $this->hasAcademicOrRegistrarAuthority($user)
            || $this->hasFinanceAuthority($user)
            || $user->can('ViewAny:Enrollment')
            || $user->can('ViewAny:StudentEnrollment');
    }

    private function canManageHolds(User $user): bool
    {
        return $this->hasAcademicOrRegistrarAuthority($user)
            || $this->hasFinanceAuthority($user)
            || $this->hasStudentAffairsAuthority($user);
    }

    private function canViewFinance(User $user): bool
    {
        return $this->hasFinanceAuthority($user) || $user->can('view_tuition_fees');
    }

    private function canViewUsers(User $user): bool
    {
        return in_array($user->role, [
            UserRole::Developer,
            UserRole::SuperAdmin,
            UserRole::Admin,
            UserRole::President,
            UserRole::VicePresident,
            UserRole::ITSupport,
        ], true) || ($user->role?->getManageableRoles() ?? []) !== [];
    }

    private function forbidden(string $message = 'Administrator access is required.'): JsonResponse
    {
        return response()->json([
            'error' => true,
            'message' => $message,
            'code' => 'FORBIDDEN',
        ], 403);
    }

    /** @param callable(): int $callback */
    private function safeCount(callable $callback): int
    {
        try {
            return (int) $callback();
        } catch (Throwable) {
            return 0;
        }
    }
}
