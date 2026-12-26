<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Student;
use App\Models\User;
use App\Services\Auth\PendingMfaChallengeService;
use App\Services\OnlineUserPresenceService;
use App\Services\UserSecurityActivityService;
use App\Services\UserSystemRoleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

final class AdminUserManagementApiController extends Controller
{
    public function __construct(
        private readonly OnlineUserPresenceService $presence,
        private readonly UserSystemRoleService $systemRoles,
    ) {}

    /**
     * Return manageable roles and active departments for Create / Edit User sheets.
     */
    public function options(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $roles = collect($admin->role?->getManageableRoles() ?? [])
            ->map(static fn (UserRole $role): array => [
                'value' => $role->value,
                'label' => $role->getLabel() ?? Str::headline($role->value),
                'group' => match (true) {
                    $role->isAdministrative() => 'Administration',
                    $role->isFaculty() => 'Faculty',
                    $role->isStudentServices() => 'Student Services',
                    $role->isFinance() => 'Finance',
                    $role->isStudent() => 'Students',
                    default => 'Staff',
                },
            ])
            ->values()
            ->all();

        $departments = [];
        try {
            $departments = Department::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->limit(100)
                ->get(['id', 'code', 'name'])
                ->map(static fn (Department $dept): array => [
                    'id' => (string) $dept->id,
                    'code' => (string) $dept->code,
                    'name' => (string) $dept->name,
                ])
                ->values()
                ->all();
        } catch (Throwable) {
        }

        return response()->json([
            'data' => [
                'roles' => $roles,
                'departments' => $departments,
                'can_create' => $roles !== [],
            ],
        ]);
    }

    /**
     * Show full user details, active tokens, security posture, and linked student profile if any.
     */
    public function show(Request $request, int $userId): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $target = User::withTrashed()
            ->with(['departmentRelation:id,code,name'])
            ->withCount('tokens')
            ->find($userId);

        if (! $target instanceof User) {
            return response()->json(['error' => true, 'message' => 'User account not found.'], 404);
        }

        return response()->json([
            'data' => $this->serializeUserDetail($admin, $target),
        ]);
    }

    /**
     * Create a new campus user account with role hierarchy enforcement.
     */
    public function store(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $manageableRoleValues = array_map(
            static fn (UserRole $r): string => $r->value,
            $admin->role?->getManageableRoles() ?? [],
        );

        if ($manageableRoleValues === []) {
            return response()->json([
                'error' => true,
                'message' => 'Your role does not have permission to create user accounts.',
                'code' => 'FORBIDDEN_ROLE_ASSIGNMENT',
            ], 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'string', 'min:8', 'max:128'],
            'role' => ['required', 'string', Rule::in($manageableRoleValues)],
            'phone' => ['nullable', 'string', 'max:40'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'department' => ['nullable', 'string', 'max:120'],
            'position' => ['nullable', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:255'],
            'bio' => ['nullable', 'string', 'max:500'],
            'email_verified' => ['sometimes', 'boolean'],
        ]);

        $roleEnum = UserRole::from((string) $validated['role']);
        $departmentName = isset($validated['department']) && mb_trim((string) $validated['department']) !== ''
            ? mb_trim((string) $validated['department'])
            : null;
        $departmentId = isset($validated['department_id']) ? (int) $validated['department_id'] : null;

        if ($departmentId !== null && $departmentName === null) {
            $departmentName = Department::query()->whereKey($departmentId)->value('name');
        }

        $user = DB::transaction(function () use ($admin, $validated, $roleEnum, $departmentId, $departmentName): User {
            $created = User::query()->create([
                'name' => mb_trim((string) $validated['name']),
                'email' => mb_strtolower(mb_trim((string) $validated['email'])),
                'password' => Hash::make((string) $validated['password']),
                'role' => $roleEnum->value,
                'school_id' => $admin->school_id,
                'department_id' => $departmentId,
                'department' => $departmentName,
                'phone' => isset($validated['phone']) && mb_trim((string) $validated['phone']) !== ''
                    ? mb_trim((string) $validated['phone'])
                    : null,
                'position' => isset($validated['position']) && mb_trim((string) $validated['position']) !== ''
                    ? mb_trim((string) $validated['position'])
                    : null,
                'address' => isset($validated['address']) && mb_trim((string) $validated['address']) !== ''
                    ? mb_trim((string) $validated['address'])
                    : null,
                'bio' => isset($validated['bio']) && mb_trim((string) $validated['bio']) !== ''
                    ? mb_trim((string) $validated['bio'])
                    : null,
                'email_verified_at' => ($validated['email_verified'] ?? true) ? now() : null,
            ]);

            $this->systemRoles->assign($created, $roleEnum);

            return $created;
        });

        try {
            app(UserSecurityActivityService::class)->record($user, 'account_created', 'success', $admin);
        } catch (Throwable) {
        }

        $user->load(['departmentRelation:id,code,name'])->loadCount('tokens');

        return response()->json([
            'message' => "Created user account for {$user->name}.",
            'data' => $this->serializeUserDetail($admin, $user),
        ], 201);
    }

    /**
     * Update an existing user's profile fields, role, password, or verification status.
     */
    public function update(Request $request, User $targetUser): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $isSelf = $admin->is($targetUser);
        if (! $isSelf && ! $admin->hasHigherAuthorityThan($targetUser)) {
            return response()->json([
                'error' => true,
                'message' => 'You cannot edit a user with equal or higher authority.',
                'code' => 'INSUFFICIENT_AUTHORITY',
            ], 403);
        }

        $manageableRoleValues = array_map(
            static fn (UserRole $r): string => $r->value,
            $admin->role?->getManageableRoles() ?? [],
        );

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:150'],
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($targetUser->id)],
            'password' => ['nullable', 'string', 'min:8', 'max:128'],
            'role' => ['sometimes', 'required', 'string', Rule::in(array_map(static fn (UserRole $r): string => $r->value, UserRole::cases()))],
            'phone' => ['nullable', 'string', 'max:40'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'department' => ['nullable', 'string', 'max:120'],
            'position' => ['nullable', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:255'],
            'bio' => ['nullable', 'string', 'max:500'],
            'email_verified' => ['sometimes', 'boolean'],
            'security_two_factor_enabled' => ['sometimes', 'boolean'],
        ]);

        $requestedRole = isset($validated['role']) ? UserRole::from((string) $validated['role']) : null;
        if ($requestedRole instanceof UserRole && $requestedRole !== $targetUser->role) {
            if ($isSelf) {
                return response()->json([
                    'error' => true,
                    'message' => 'You cannot change your own system role.',
                    'code' => 'CANNOT_CHANGE_OWN_ROLE',
                ], 422);
            }
            if (! in_array($requestedRole->value, $manageableRoleValues, true)) {
                return response()->json([
                    'error' => true,
                    'message' => 'You are not allowed to assign the '.$requestedRole->getLabel().' role.',
                    'code' => 'FORBIDDEN_ROLE_ASSIGNMENT',
                ], 403);
            }
        }

        DB::transaction(function () use ($targetUser, $validated, $isSelf, $requestedRole): void {
            $locked = PendingMfaChallengeService::lockUser($targetUser->getKey());
            abort_unless($locked instanceof User, 404);

            $updates = [];

            if (array_key_exists('name', $validated)) {
                $updates['name'] = mb_trim((string) $validated['name']);
            }
            if (array_key_exists('email', $validated)) {
                $updates['email'] = mb_strtolower(mb_trim((string) $validated['email']));
            }
            foreach (['phone', 'position', 'address', 'bio'] as $textCol) {
                if (array_key_exists($textCol, $validated)) {
                    $raw = $validated[$textCol];
                    $updates[$textCol] = is_string($raw) && mb_trim($raw) !== '' ? mb_trim($raw) : null;
                }
            }
            if (array_key_exists('department_id', $validated)) {
                $deptId = $validated['department_id'] !== null ? (int) $validated['department_id'] : null;
                $updates['department_id'] = $deptId;
                if ($deptId !== null && ! array_key_exists('department', $validated)) {
                    $updates['department'] = Department::query()->whereKey($deptId)->value('name');
                }
            }
            if (array_key_exists('department', $validated)) {
                $rawDept = $validated['department'];
                $updates['department'] = is_string($rawDept) && mb_trim($rawDept) !== '' ? mb_trim($rawDept) : null;
            }
            if (array_key_exists('email_verified', $validated)) {
                $updates['email_verified_at'] = (bool) $validated['email_verified']
                    ? ($locked->email_verified_at ?? now())
                    : null;
            }
            if (array_key_exists('security_two_factor_enabled', $validated)) {
                $updates['security_two_factor_enabled'] = (bool) $validated['security_two_factor_enabled'];
            }

            $passwordChanged = isset($validated['password']) && mb_trim((string) $validated['password']) !== '';
            if ($passwordChanged) {
                $updates['password'] = Hash::make((string) $validated['password']);
                $updates['remember_token'] = Str::random(60);
                if (Schema::hasColumn('users', 'session_version')) {
                    $updates['session_version'] = ((int) ($locked->session_version ?? 0)) + 1;
                }
            }

            if ($updates !== []) {
                $locked->forceFill($updates)->save();
            }

            if ($passwordChanged) {
                $locked->tokens()->delete();
                $locked->revokeMcpOAuthTokens();
            }

            if (! $isSelf && $requestedRole instanceof UserRole && $requestedRole !== $locked->role) {
                $this->systemRoles->assign($locked, $requestedRole);
                $locked->revokeMcpOAuthTokens();
            }
        });

        try {
            app(UserSecurityActivityService::class)->record($targetUser, 'account_updated', 'success', $admin);
        } catch (Throwable) {
        }

        $targetUser->refresh()->load(['departmentRelation:id,code,name'])->loadCount('tokens');

        return response()->json([
            'message' => "Updated {$targetUser->name}'s account.",
            'data' => $this->serializeUserDetail($admin, $targetUser),
        ]);
    }

    /**
     * Soft-delete (archive) a user account and revoke all active tokens.
     */
    public function destroy(Request $request, User $targetUser): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        if ($admin->is($targetUser)) {
            return response()->json(['error' => true, 'message' => 'You cannot archive your own account.'], 422);
        }

        if (! $admin->hasHigherAuthorityThan($targetUser)) {
            return response()->json([
                'error' => true,
                'message' => 'You cannot archive a user with equal or higher authority.',
                'code' => 'INSUFFICIENT_AUTHORITY',
            ], 403);
        }

        $name = (string) $targetUser->name;
        DB::transaction(function () use ($targetUser): void {
            $locked = PendingMfaChallengeService::lockUser($targetUser->getKey());
            abort_unless($locked instanceof User, 404);

            $locked->forceFill([
                'session_version' => ((int) ($locked->session_version ?? 0)) + 1,
                'remember_token' => Str::random(60),
            ])->save();
            $locked->tokens()->delete();
            $locked->revokeMcpOAuthTokens();
            $locked->delete();
        });

        try {
            app(UserSecurityActivityService::class)->record($targetUser, 'account_deleted', 'success', $admin);
        } catch (Throwable) {
        }

        return response()->json([
            'message' => "Archived {$name}'s account and revoked active sessions.",
            'data' => [
                'id' => (string) $targetUser->id,
                'is_deleted' => true,
            ],
        ]);
    }

    /**
     * Restore a soft-deleted (archived) user account.
     */
    public function restore(Request $request, int $userId): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $targetUser = User::onlyTrashed()->find($userId);
        if (! $targetUser instanceof User) {
            return response()->json(['error' => true, 'message' => 'Archived user account not found.'], 404);
        }

        if (! $admin->hasHigherAuthorityThan($targetUser)) {
            return response()->json([
                'error' => true,
                'message' => 'You cannot restore a user with equal or higher authority.',
                'code' => 'INSUFFICIENT_AUTHORITY',
            ], 403);
        }

        DB::transaction(function () use ($targetUser): void {
            $model = new User;
            $connection = $model->getConnection();
            if ($connection->getDriverName() === 'sqlite') {
                $connection->table($model->getTable())->where('id', -1)->update(['session_version' => 0]);
            }

            $locked = User::onlyTrashed()->whereKey($targetUser->getKey())->lockForUpdate()->firstOrFail();
            $locked->restore();
            $locked->forceFill([
                'session_version' => ((int) ($locked->session_version ?? 0)) + 1,
                'remember_token' => Str::random(60),
            ])->save();
        });

        try {
            app(UserSecurityActivityService::class)->record($targetUser, 'account_restored', 'success', $admin);
        } catch (Throwable) {
        }

        $targetUser->refresh()->load(['departmentRelation:id,code,name'])->loadCount('tokens');

        return response()->json([
            'message' => "Restored {$targetUser->name}'s account.",
            'data' => $this->serializeUserDetail($admin, $targetUser),
        ]);
    }

    /**
     * Clear authenticator 2FA secrets for a locked-out user account.
     */
    public function resetTwoFactor(Request $request, User $targetUser): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        if ($admin->is($targetUser) || ! $admin->hasHigherAuthorityThan($targetUser)) {
            return response()->json([
                'error' => true,
                'message' => 'You do not have sufficient authority to reset 2FA for this account.',
                'code' => 'INSUFFICIENT_AUTHORITY',
            ], 403);
        }

        DB::transaction(function () use ($targetUser): void {
            $locked = PendingMfaChallengeService::lockUser($targetUser->getKey());
            abort_unless($locked instanceof User, 404);

            $updates = [
                'security_two_factor_enabled' => false,
                'session_version' => ((int) ($locked->session_version ?? 0)) + 1,
                'remember_token' => Str::random(60),
            ];
            if (Schema::hasColumn('users', 'app_authentication_secret')) {
                $updates['app_authentication_secret'] = null;
            }
            if (Schema::hasColumn('users', 'app_authentication_recovery_codes')) {
                $updates['app_authentication_recovery_codes'] = null;
            }

            $locked->forceFill($updates)->save();
        });

        try {
            app(UserSecurityActivityService::class)->record($targetUser, 'two_factor_reset_by_admin', 'success', $admin);
        } catch (Throwable) {
        }

        return response()->json([
            'message' => "Reset two-factor authentication for {$targetUser->name}.",
            'data' => [
                'id' => (string) $targetUser->id,
                'two_factor_enabled' => false,
                'mfa_configured' => false,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeUserDetail(User $admin, User $u): array
    {
        $onlineIds = [];
        try {
            $onlineIds = $this->presence->onlineUserIds();
        } catch (Throwable) {
        }
        $isOnline = in_array((int) $u->id, $onlineIds, true)
            || ($u->last_active_at !== null && $u->last_active_at->gte(now()->subMinutes(15)));

        $isSelf = $admin->is($u);
        $hasHigher = $admin->hasHigherAuthorityThan($u);

        $departmentName = $u->departmentRelation?->name
            ?? (is_string($u->getRawOriginal('department')) && mb_trim($u->getRawOriginal('department')) !== ''
                ? mb_trim($u->getRawOriginal('department'))
                : '');

        $tokens = [];
        try {
            $tokens = $u->tokens()
                ->latest('id')
                ->limit(15)
                ->get(['id', 'name', 'last_used_at', 'created_at'])
                ->map(static fn ($tok): array => [
                    'id' => (string) $tok->id,
                    'name' => (string) ($tok->name ?: 'Device Token'),
                    'last_used_at' => $tok->last_used_at?->diffForHumans() ?? 'Never used',
                    'created_at' => $tok->created_at?->format('M j, Y') ?? '',
                ])
                ->values()
                ->all();
        } catch (Throwable) {
        }

        $linkedStudent = null;
        try {
            $student = Student::query()
                ->with('Course:id,code')
                ->where('user_id', $u->id)
                ->orWhere(static function ($q) use ($u): void {
                    if ($u->record_id) {
                        $q->where('id', $u->record_id);
                    }
                })
                ->first(['id', 'student_id', 'first_name', 'middle_name', 'last_name', 'course_id']);
            if ($student instanceof Student) {
                $linkedStudent = [
                    'id' => (string) $student->id,
                    'student_id' => (string) ($student->student_id ?? '—'),
                    'full_name' => (string) ($student->full_name ?: mb_trim("{$student->first_name} {$student->last_name}")),
                    'program' => (string) ($student->Course?->code ?? 'Student'),
                ];
            }
        } catch (Throwable) {
        }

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
            'address' => (string) ($u->address ?? ''),
            'bio' => (string) ($u->bio ?? ''),
            'is_online' => $isOnline,
            'last_platform' => (string) ($u->last_client_platform ?? ''),
            'last_app_version' => (string) ($u->last_app_version ?? ''),
            'last_desktop_version' => (string) ($u->last_desktop_version ?? ''),
            'is_suspended' => $u->suspended_at !== null,
            'is_deleted' => $u->trashed(),
            'email_verified' => $u->hasVerifiedEmail(),
            'two_factor_enabled' => (bool) ($u->security_two_factor_enabled ?? false),
            'mfa_configured' => filled($u->app_authentication_secret) || $u->hasEmailAuthentication(),
            'active_tokens' => (int) ($u->tokens_count ?? count($tokens)),
            'tokens' => $tokens,
            'created_at' => $u->created_at?->format('M j, Y') ?? '',
            'last_active_at' => $u->last_active_at?->diffForHumans() ?? ($u->updated_at?->diffForHumans() ?? 'Never'),
            'linked_student' => $linkedStudent,
            'can_edit' => $isSelf || $hasHigher,
            'can_change_role' => ! $isSelf && $hasHigher,
            'can_delete' => ! $isSelf && $hasHigher,
            'can_manage_access' => ! $isSelf && $hasHigher,
        ];
    }

    private function requireAdmin(Request $request): ?User
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return null;
        }

        return ($user->role?->canAccessAdminPortal() ?? false) ? $user : null;
    }

    private function forbidden(): JsonResponse
    {
        return response()->json([
            'error' => true,
            'message' => 'Administrator access is required.',
            'code' => 'FORBIDDEN',
        ], 403);
    }
}
