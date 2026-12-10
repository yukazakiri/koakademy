<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class AdminStudentIdCardApiController extends Controller
{
    private const int MAX_SIGNATURE_BYTES = 2 * 1024 * 1024;

    private const int MAX_SIGNATURE_EDGE = 2048;

    private const string ASSETS = 'student_id_card_assets';

    private const string EVENTS = 'student_id_card_events';

    private const array CLIENT_EVENTS = ['request_recorded', 'card_updated', 'pdf_exported', 'print_confirmed'];

    public function __construct(private readonly TenantContext $tenant) {}

    public function signature(Request $request, Student $student): Response
    {
        $this->authorizeStudent($request, $student);

        $path = $this->scope(self::ASSETS, $student)->value('signature_path');
        $legacy = $path === null;
        $path ??= $student->signature_path;

        // Never read an arbitrary stored path or fall back to a public disk.
        $folder = ($legacy ? 'students/' : 'student-id-cards/').$student->id.'/signatures/';
        abort_unless(is_string($path) && str_starts_with($path, $folder)
            && preg_match('/\A[A-Za-z0-9_-]+\.png\z/i', mb_substr($path, mb_strlen($folder, '8bit'), null, '8bit')), 404);

        $disk = $this->signatureDisk();
        abort_unless($disk->exists($path), 404);
        $stream = $disk->readStream($path);
        abort_unless(is_resource($stream), 404);
        try {
            $bytes = stream_get_contents($stream, self::MAX_SIGNATURE_BYTES + 1);
        } finally {
            fclose($stream);
        }

        abort_unless(is_string($bytes) && $this->validPng($bytes), 404);

        return response($bytes, 200, [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => 'image/png',
            'Content-Length' => (string) mb_strlen($bytes, '8bit'),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function saveSignature(Request $request, Student $student): JsonResponse
    {
        $this->authorizeStudent($request, $student);
        $this->validateKeys($request, ['signature', 'operation_id']);
        $validated = $request->validate([
            'operation_id' => ['required', 'uuid'],
            'signature' => ['required', 'file', 'mimetypes:image/png', 'max:2048',
                'dimensions:max_width=2048,max_height=2048'],
        ]);
        /** @var UploadedFile $file */
        $file = $validated['signature'];
        $uploaded = file_get_contents($file->getPathname(), false, null, 0, self::MAX_SIGNATURE_BYTES + 1);

        if (! is_string($uploaded) || ! $this->validPng($uploaded)) {
            throw ValidationException::withMessages(['signature' => 'Upload a valid PNG signature up to 2 MB and 2048 × 2048 pixels.']);
        }
        $operation = mb_strtolower($validated['operation_id']);
        $fingerprint = hash_hmac('sha256', $uploaded, (string) config('app.key'));
        $disk = $this->signatureDisk();
        $newPath = null;
        $oldPath = null;

        try {
            [$event, $created] = DB::transaction(function () use ($request, $student, $operation, $uploaded, $fingerprint, $disk, &$newPath, &$oldPath): array {
                $student = Student::query()->lockForUpdate()->findOrFail($student->getKey());
                $actor = $this->authorizeStudent($request, $student);
                $replay = $this->existingEvent($student, $actor, $operation, 'signature_updated', $fingerprint);
                if ($replay !== null) {
                    return [$replay, false];
                }

                $newPath = "student-id-cards/{$student->id}/signatures/".Str::uuid().'.png';
                abort_unless($disk->put($newPath, $uploaded, ['visibility' => 'private']), 503, 'Signature storage is unavailable.');
                $oldPath = $this->scope(self::ASSETS, $student)->value('signature_path');
                $this->scope(self::ASSETS, $student)->updateOrInsert(
                    ['school_id' => $student->school_id, 'student_id' => $student->id],
                    ['signature_path' => $newPath],
                );

                return [$this->insertEvent($student, $actor, $operation, 'signature_updated', $fingerprint), true];
            });
        } catch (Throwable $exception) {
            if ($newPath !== null) {
                $this->deleteFile($disk, $newPath);
            }

            throw $exception;
        }

        if (is_string($oldPath)) {
            $this->deleteFile($disk, $oldPath);
        }

        return $this->eventResponse($event, $created);
    }

    public function events(Request $request, Student $student): JsonResponse
    {
        $this->authorizeStudent($request, $student);
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 50);
        $page = $this->scope(self::EVENTS, $student)->orderByDesc('id')
            ->paginate($perPage)->appends(['per_page' => $perPage]);

        return response()->json([
            'data' => array_map($this->formatEvent(...), $page->items()),
            'links' => ['prev' => $page->previousPageUrl(), 'next' => $page->nextPageUrl()],
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function recordEvent(Request $request, Student $student): JsonResponse
    {
        $this->authorizeStudent($request, $student);
        $this->validateKeys($request, ['operation_id', 'event_type']);
        $validated = $request->validate([
            'operation_id' => ['required', 'uuid'],
            'event_type' => ['required', 'string', Rule::in(self::CLIENT_EVENTS)],
        ]);
        $operation = mb_strtolower($validated['operation_id']);
        $type = $validated['event_type'];

        [$event, $created] = DB::transaction(function () use ($request, $student, $operation, $type): array {
            $student = Student::query()->lockForUpdate()->findOrFail($student->getKey());
            $actor = $this->authorizeStudent($request, $student);
            $replay = $this->existingEvent($student, $actor, $operation, $type);

            return $replay !== null
                ? [$replay, false]
                : [$this->insertEvent($student, $actor, $operation, $type), true];
        });

        return $this->eventResponse($event, $created);
    }

    private function authorizeStudent(Request $request, Student $student): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->canAccessAdminPortal() && in_array($actor->role, [
            UserRole::Developer, UserRole::SuperAdmin, UserRole::Admin, UserRole::Registrar, UserRole::AssistantRegistrar,
        ], true), 403);

        $school = (int) $student->school_id;
        $selected = $this->tenant->getCurrentSchoolId();
        abort_unless($school > 0 && (
            ($selected !== null && (int) $selected === $school && $this->tenant->canAccessOrganization($school))
            || ($selected === null && $this->tenant->hasApiGlobalAccess() && $this->tenant->canAccessAllOrganizations())
        ), 404);

        return $actor;
    }

    private function validateKeys(Request $request, array $allowed): void
    {
        if (array_diff(array_keys($request->all()), $allowed) !== []) {
            throw ValidationException::withMessages(['payload' => 'Unexpected fields in the ID card request.']);
        }
    }

    private function signatureDisk(): FilesystemAdapter
    {
        $disk = (string) config('filesystems.private_disk', 'private');
        abort_if($disk === 'public' || config("filesystems.disks.{$disk}.visibility") === 'public', 503,
            'Private signature storage is unavailable.');

        return Storage::disk($disk);
    }

    private function validPng(string $bytes): bool
    {
        if (mb_strlen($bytes, '8bit') > self::MAX_SIGNATURE_BYTES || ! str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return false;
        }
        $size = @getimagesizefromstring($bytes);

        if (! is_array($size) || $size[2] !== IMAGETYPE_PNG || $size[0] < 1 || $size[1] < 1
            || $size[0] > self::MAX_SIGNATURE_EDGE || $size[1] > self::MAX_SIGNATURE_EDGE) {
            return false;
        }

        return function_exists('imagecreatefromstring') && @imagecreatefromstring($bytes) !== false;
    }

    private function deleteFile(FilesystemAdapter $disk, string $path): void
    {
        try {
            $disk->delete($path);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function scope(string $table, Student $student): Builder
    {
        return DB::table($table)->where('school_id', $student->school_id)->where('student_id', $student->id);
    }

    private function existingEvent(Student $student, User $actor, string $operation, string $type, ?string $fingerprint = null): ?stdClass
    {
        $row = $this->scope(self::EVENTS, $student)->where('operation_id', $operation)->first();
        abort_if($row !== null && ((int) $row->actor_id !== (int) $actor->id || $row->event_type !== $type
            || $row->request_fingerprint !== $fingerprint), 409, 'This operation ID is already in use.');

        return $row;
    }

    private function insertEvent(Student $student, User $actor, string $operation, string $type, ?string $fingerprint = null): stdClass
    {
        $event = [
            'school_id' => $student->school_id,
            'student_id' => $student->id,
            'actor_id' => $actor->id,
            'operation_id' => $operation,
            'event_type' => $type,
            'request_fingerprint' => $fingerprint,
            'occurred_at' => now()->utc()->format('Y-m-d H:i:s'),
        ];
        $event['id'] = DB::table(self::EVENTS)->insertGetId($event);

        return (object) $event;
    }

    private function eventResponse(stdClass $event, bool $created): JsonResponse
    {
        return response()->json(['data' => $this->formatEvent($event)], $created ? 201 : 200)
            ->header('Cache-Control', 'private, no-store');
    }

    private function formatEvent(stdClass $event): array
    {
        return [
            'id' => (int) $event->id,
            'operation_id' => $event->operation_id,
            'event_type' => $event->event_type,
            'actor_id' => (int) $event->actor_id,
            'occurred_at' => Carbon::parse($event->occurred_at, 'UTC')->toIso8601String(),
        ];
    }
}
