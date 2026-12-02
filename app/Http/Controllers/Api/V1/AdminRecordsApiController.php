<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\PaymentMethod;
use App\Finance\RecordFinancePayment;
use App\Http\Controllers\Controller;
use App\Models\Classes;
use App\Models\Course;
use App\Models\Department;
use App\Models\Event;
use App\Models\Faculty;
use App\Models\GeneralSetting;
use App\Models\PendingEnrollment;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentDocumentRecord;
use App\Models\StudentEnrollment;
use App\Models\StudentHold;
use App\Models\StudentTransaction;
use App\Models\StudentTuition;
use App\Models\User;
use App\Services\EnrollmentBillingService;
use BackedEnum;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

final class AdminRecordsApiController extends Controller
{
    public function overview(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        return response()->json([
            'data' => [
                'counts' => [
                    'students' => $this->safeCount(static fn (): int => Student::query()->count()),
                    'faculty' => $this->safeCount(static fn (): int => Faculty::query()->count()),
                    'departments' => $this->safeCount(static fn (): int => Department::query()->count()),
                    'courses' => $this->safeCount(static fn (): int => Course::query()->count()),
                    'rooms' => $this->safeCount(static fn (): int => Room::query()->count()),
                    'events' => $this->safeCount(static fn (): int => Event::query()->count()),
                    'enrollments' => $this->safeCount(static fn (): int => StudentEnrollment::query()->count()),
                    'pending_applicants' => $this->safeCount(static fn (): int => PendingEnrollment::query()->where(static function ($q): void {
                        $q->whereNull('status')->orWhereIn('status', ['pending', 'submitted', 'for_review']);
                    })->count()),
                    'pending_documents' => $this->safeCount(static fn (): int => Schema::hasTable('student_document_records')
                        ? StudentDocumentRecord::query()->where('status', StudentDocumentRecord::StatusPendingReview)->count()
                        : 0),
                    'active_holds' => $this->safeCount(static fn (): int => StudentHold::query()->where('status', StudentHold::StatusActive)->count()),
                    'payments_today' => $this->safeCount(static fn (): int => StudentTransaction::query()->whereDate('created_at', now()->toDateString())->count()),
                    'users' => $this->safeCount(static fn (): int => User::query()->count()),
                ],
                'maintenance_mode' => (bool) (GeneralSetting::query()->first()?->school_portal_maintenance ?? false),
            ],
        ]);
    }

    public function faculty(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $q = mb_trim($request->string('q')->toString());
        $status = mb_trim($request->string('status')->toString());

        $rows = Faculty::query()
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
            ->limit(60)
            ->get()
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

        return response()->json(['data' => $rows]);
    }

    public function updateFacultyStatus(Request $request, string $facultyId): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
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
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $q = mb_trim($request->string('q')->toString());

        $rows = Department::query()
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
            ->limit(60)
            ->get()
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

        return response()->json(['data' => $rows]);
    }

    public function storeDepartment(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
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
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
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
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $q = mb_trim($request->string('q')->toString());

        $rows = Course::query()
            ->withCount(['students', 'subjects'])
            ->when($q !== '', static function ($builder) use ($q): void {
                $like = "%{$q}%";
                $builder->where(static function ($nested) use ($like): void {
                    $nested->where('code', 'like', $like)
                        ->orWhere('title', 'like', $like);
                });
            })
            ->orderBy('code')
            ->limit(60)
            ->get()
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

        return response()->json(['data' => $rows]);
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
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $q = mb_trim($request->string('q')->toString());
        $status = mb_trim($request->string('status')->toString());

        $rows = StudentEnrollment::query()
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
            ->limit(50)
            ->get()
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

        return response()->json(['data' => $rows]);
    }

    public function documents(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        if (! Schema::hasTable('student_document_records')) {
            return response()->json(['data' => []]);
        }

        $status = mb_trim($request->string('status')->toString());
        $q = mb_trim($request->string('q')->toString());

        $rows = StudentDocumentRecord::query()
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
            ->limit(50)
            ->get()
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

        return response()->json(['data' => $rows]);
    }

    public function decideDocument(Request $request, StudentDocumentRecord $documentRecord): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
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
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $office = mb_trim($request->string('office')->toString());
        $status = mb_trim($request->string('status', 'active')->toString());

        $rows = StudentHold::query()
            ->with('student:id,student_id,first_name,middle_name,last_name')
            ->when($status !== '' && $status !== 'all', static fn ($builder) => $builder->where('status', $status))
            ->when($office !== '' && $office !== 'all', static fn ($builder) => $builder->where('office', $office))
            ->latest('placed_at')
            ->limit(60)
            ->get()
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

        return response()->json(['data' => $rows]);
    }

    public function releaseHold(Request $request, StudentHold $hold): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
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

    public function payments(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $q = mb_trim($request->string('q')->toString());

        $rows = StudentTransaction::query()
            ->with(['student:id,student_id,first_name,middle_name,last_name', 'transaction'])
            ->when($q !== '', static function ($builder) use ($q): void {
                $like = "%{$q}%";
                $builder->where(static function ($nested) use ($like): void {
                    $nested->whereHas('student', static function ($s) use ($like): void {
                        $s->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like)
                            ->orWhere('student_id', 'like', $like);
                    })->orWhereHas('transaction', static function ($t) use ($like): void {
                        $t->where('invoicenumber', 'like', $like)
                            ->orWhere('transaction_number', 'like', $like);
                    });
                });
            })
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(static function (StudentTransaction $row): array {
                $tx = $row->transaction;

                return [
                    'id' => (string) $row->id,
                    'student_name' => (string) ($row->student?->full_name ?? 'Student #'.$row->student_id),
                    'student_id' => (string) ($row->student?->student_id ?? $row->student_id),
                    'receipt_number' => (string) ($tx?->invoicenumber ?: $tx?->transaction_number ?: 'OR-'.$row->id),
                    'payment_method' => (string) ($tx?->payment_method ?: 'Cash'),
                    'amount' => round((float) ($row->amount ?? $tx?->raw_total_amount ?? 0), 2),
                    'status' => (string) ($row->status ?: $tx?->status ?: 'Paid'),
                    'paid_at' => ($tx?->transaction_date ?? $row->created_at)?->format('M j, Y · g:i A') ?? 'Recent',
                ];
            })
            ->values()
            ->all();

        return response()->json(['data' => $rows]);
    }

    public function recordPayment(
        Request $request,
        RecordFinancePayment $payments,
        EnrollmentBillingService $billing,
    ): JsonResponse {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $validated = $request->validate([
            'student_query' => ['required', 'string', 'max:120'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999.99'],
            'payment_method' => ['required', 'string', 'max:50'],
            'reference_number' => ['nullable', 'string', 'max:255'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $needle = mb_trim((string) $validated['student_query']);
        $student = Student::query()
            ->where('student_id', $needle)
            ->orWhere('id', is_numeric($needle) ? (int) $needle : -1)
            ->orWhere('email', $needle)
            ->first();

        if (! $student instanceof Student) {
            return response()->json(['error' => true, 'message' => "No student found matching '{$needle}'."], 404);
        }

        $tuition = StudentTuition::query()
            ->where('student_id', $student->id)
            ->orderByDesc('school_year')
            ->orderByDesc('semester')
            ->orderByDesc('id')
            ->first();

        if (! $tuition instanceof StudentTuition) {
            return response()->json(['error' => true, 'message' => 'No active tuition assessment found for this student.'], 422);
        }

        $method = PaymentMethod::tryFrom((string) $validated['payment_method']) ?? PaymentMethod::Cash;
        $amount = round((float) $validated['amount'], 2);

        $recorded = $payments->record($admin, [
            'student_id' => $student->id,
            'payment_method' => $method->value,
            'reference_number' => isset($validated['reference_number']) && mb_trim((string) $validated['reference_number']) !== ''
                ? mb_trim((string) $validated['reference_number'])
                : null,
            'remarks' => isset($validated['remarks']) && mb_trim((string) $validated['remarks']) !== ''
                ? mb_trim((string) $validated['remarks'])
                : 'Cashier payment recorded via mobile admin',
            'items' => [
                [
                    'type' => 'tuition',
                    'tuition_id' => $tuition->id,
                    'amount' => $amount,
                ],
            ],
        ]);

        $tuition->refresh();
        $balanceAfter = $billing->balanceDue($tuition);

        return response()->json([
            'message' => 'Recorded ₱'.number_format($amount, 2).' for '.$student->full_name.'. Remaining balance: ₱'.number_format($balanceAfter, 2).'.',
            'data' => [
                'id' => (string) $recorded->transaction->id,
                'receipt_number' => (string) ($recorded->transaction->invoicenumber ?: $recorded->transaction->transaction_number ?: 'TX-'.$recorded->transaction->id),
                'student_name' => (string) $student->full_name,
                'student_id' => (string) $student->student_id,
                'amount' => $amount,
                'payment_method' => $method->value,
                'balance_after' => $balanceAfter,
            ],
        ], 201);
    }

    public function studentDetail(Request $request, Student $student): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $student->load([
            'Course',
            'StudentTuition',
            'clearances',
            'classEnrollments.class.Subject',
            'classEnrollments.class.Faculty',
            'classEnrollments.class.Room',
            'classEnrollments.class.schedules.room',
        ]);

        $rawStatus = $student->status instanceof BackedEnum
            ? (string) $student->status->value
            : (string) ($student->status ?? 'active');
        $rawType = $student->student_type instanceof BackedEnum
            ? (string) $student->student_type->value
            : (string) ($student->student_type ?? 'Student');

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
                        'label' => Str::headline((string) ($d->document_type ?? 'document')),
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
            default => $yearInt > 0 ? "Year {$yearInt}" : ucfirst($rawType),
        };

        return response()->json([
            'data' => [
                'id' => (string) $student->id,
                'student_id' => (string) ($student->student_id ?? '—'),
                'full_name' => (string) ($student->full_name ?: mb_trim("{$student->first_name} {$student->last_name}")),
                'email' => (string) ($student->email ?? ''),
                'phone' => (string) ($student->phone ?? ''),
                'program' => (string) ($student->Course?->code ?? $rawType),
                'program_title' => (string) ($student->Course?->title ?? $student->Course?->code ?? $rawType),
                'year_level' => $yearLabel,
                'status' => ucfirst($rawStatus),
                'is_cleared' => $latestClearance ? (bool) $latestClearance->is_cleared : ($holds === []),
                'overall_tuition' => $overallTuition,
                'total_paid' => $totalPaid,
                'balance' => $balance,
                'collection_percent' => $collectionPct,
                'active_holds' => $holds,
                'enrolled_classes' => $enrolledClasses,
                'recent_payments' => $recentPayments,
                'documents' => $documents,
            ],
        ]);
    }

    public function classDetail(Request $request, int $classId): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $cls = Classes::query()
            ->with(['Faculty', 'Room', 'Subject', 'schedules.room', 'class_enrollments.student.Course'])
            ->withCount('class_enrollments')
            ->find($classId);

        if (! $cls instanceof Classes) {
            return response()->json(['error' => true, 'message' => 'Class not found.'], 404);
        }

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

        return response()->json([
            'data' => [
                'id' => (string) $cls->id,
                'subject_code' => (string) ($cls->subject_code ?: 'CLASS'),
                'subject_title' => (string) ($cls->Subject?->title ?? $cls->subject_title ?? $cls->subject_code ?? 'Class'),
                'section' => (string) ($cls->section ?: 'Section A'),
                'school_year' => (string) ($cls->school_year ?? ''),
                'semester' => (int) ($cls->semester ?? 1),
                'delivery_mode' => Str::headline((string) ($cls->delivery_mode ?: 'face_to_face')),
                'faculty_name' => (string) ($cls->Faculty?->full_name ?? 'TBA'),
                'faculty_email' => (string) ($cls->Faculty?->email ?? ''),
                'room_name' => (string) ($cls->Room?->name ?? $cls->schedules->first()?->room?->name ?? 'TBA'),
                'building' => (string) ($cls->Room?->building ?? $cls->schedules->first()?->room?->building ?? ''),
                'enrolled_count' => $enrolled,
                'capacity' => $capacity,
                'fill_percent' => $fillPercent,
                'schedule_summary' => $this->formatClassScheduleSummary($cls),
                'schedules' => $slots,
                'roster' => $roster,
            ],
        ]);
    }

    public function schedules(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $q = mb_trim($request->string('q')->toString());
        $day = mb_trim($request->string('day')->toString());

        $query = Schedule::query()
            ->with([
                'room',
                'class' => static fn ($b) => $b->with(['Faculty', 'Subject', 'Room'])->withCount('class_enrollments'),
            ]);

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

        $rows = $query
            ->orderBy('day_of_week')
            ->orderBy('start_time')
            ->limit(80)
            ->get()
            ->map(static function (Schedule $s): array {
                $cls = $s->class;
                $start = $s->start_time ? date('g:i A', strtotime((string) $s->start_time)) : 'TBA';
                $end = $s->end_time ? date('g:i A', strtotime((string) $s->end_time)) : '';
                $dayRaw = ucfirst((string) ($s->day_of_week ?: 'TBA'));
                $room = $s->room ?? $cls?->Room;

                return [
                    'id' => (string) $s->id,
                    'class_id' => (string) ($cls?->id ?? $s->class_id ?? ''),
                    'day' => $dayRaw,
                    'day_short' => mb_substr($dayRaw, 0, 3),
                    'start_time' => $start,
                    'end_time' => $end,
                    'time_range' => mb_trim($start.($end !== '' ? " – {$end}" : '')),
                    'subject_code' => (string) ($cls?->subject_code ?: 'CLASS'),
                    'subject_title' => (string) ($cls?->Subject?->title ?? $cls?->subject_title ?? $cls?->subject_code ?? 'Class'),
                    'section' => (string) ($cls?->section ?: 'Section A'),
                    'faculty_name' => (string) ($cls?->Faculty?->full_name ?? 'TBA'),
                    'room_name' => (string) ($room?->name ?? 'TBA'),
                    'building' => (string) ($room?->building ?? ''),
                    'delivery_mode' => Str::headline((string) ($s->delivery_mode ?: $cls?->delivery_mode ?: 'face_to_face')),
                    'enrolled_count' => (int) ($cls?->class_enrollments_count ?? 0),
                    'capacity' => (int) ($cls?->maximum_slots ?? 40),
                ];
            })
            ->values()
            ->all();

        return response()->json(['data' => $rows]);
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

    public function toggleMaintenance(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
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

    private function forbidden(): JsonResponse
    {
        return response()->json([
            'error' => true,
            'message' => 'Administrator access is required.',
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
