<?php

declare(strict_types=1);

namespace App\Mcp\Concerns;

use App\Mcp\McpOAuth;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\ApiIdentityService;
use App\Services\GeneralSettingsService;
use App\Services\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Passport\AccessToken;
use Laravel\Sanctum\PersonalAccessToken;

trait AuthorizesMcpRequests
{
    use ScopesMcpPersona;

    protected ?User $currentCaller = null;

    protected function user(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            $user = Auth::user();
        }

        if (! $user instanceof User) {
            throw new AuthenticationException('Authentication is required.');
        }

        if ($user->suspended_at !== null) {
            throw new AuthorizationException('Your account has been suspended.');
        }

        $this->currentCaller = $user;
        request()->attributes->set('koakademy_mcp_audit_actor', $user);

        // MCP HTTP requests arrive with a Sanctum or Passport token. The testing
        // harness authenticates the user directly, so only tests may resolve
        // the latest fixture token as a convenience.
        if (app()->environment('testing') && $user->currentAccessToken() === null) {
            $token = $user->tokens()->latest('id')->first();

            if ($token !== null) {
                $user->withAccessToken($token);
            }
        }

        return $user;
    }

    protected function school(bool $forMutation = false): School
    {
        $tenantContext = app(TenantContext::class);
        $school = $tenantContext->getCurrentSchool();

        $user = $this->currentCaller ?? Auth::user();

        if (! $school instanceof School && $user instanceof User && $user->school_id) {
            $school = $user->school;
            if ($school instanceof School) {
                $tenantContext->setCurrentSchool($school);
            }
        }

        if (! $school instanceof School) {
            if ($user instanceof User && ($this->isPlatformSuperAdmin($user) || $user->hasRole('admin') || $tenantContext->canAccessAllOrganizations())) {
                if ($forMutation) {
                    throw new AuthorizationException('An explicit school selection (X-KoAkademy-School) or primary school assignment is required for data modifications.');
                }

                $school = School::query()->where('is_active', true)->first()
                    ?? School::query()->first();
            }
        }

        if (! $school instanceof School) {
            throw new AuthorizationException('An accessible school context is required.');
        }

        return $school;
    }

    protected function requireRead(Request $request, bool $forMutation = false): User
    {
        $user = $this->user($request);

        if ($user->currentAccessToken() !== null) {
            $this->requireTokenAbility($user, (string) config('api.mcp.abilities.read', 'mcp:read'));
        } elseif (! $user->isMcpAdmin() && ! $user->isFaculty() && ! $user->isStudentRole()) {
            throw new AuthorizationException('The caller does not have read access.');
        }

        $this->school(forMutation: $forMutation);

        return $user;
    }

    protected function requireWrite(Request $request): User
    {
        $user = $this->requireRead($request, forMutation: true);

        if (! app(GeneralSettingsService::class)->isMcpWriteEnabled()) {
            throw new AuthorizationException('MCP data modifications are disabled in system settings.');
        }

        if (! McpOAuth::userMayWrite($user)) {
            throw new AuthorizationException('The caller does not have write access.');
        }

        if ($user->currentAccessToken() !== null) {
            $this->requireTokenAbility($user, (string) config('api.mcp.abilities.write', 'mcp:write'));
        }

        $this->school(forMutation: true);

        return $user;
    }

    /**
     * Authorize an opt-in student self-service action using the dedicated student-action scope.
     * Students can NEVER pass staff requireWrite() or use staff mcp:write tokens.
     *
     * @return array{user: User, student: Student}
     */
    protected function requireStudentSelfService(Request $request): array
    {
        $user = $this->requireRead($request, forMutation: true);

        if (! $user->isStudentRole()) {
            throw new AuthorizationException('This self-service action is restricted to students.');
        }

        if (! app(GeneralSettingsService::class)->isMcpStudentSelfServiceEnabled()) {
            throw new AuthorizationException('MCP student self-service actions are disabled in system settings.');
        }

        if ($user->currentAccessToken() !== null) {
            $this->requireTokenAbility(
                $user,
                (string) config('api.mcp.abilities.student_action', McpOAuth::STUDENT_ACTION)
            );
        }

        $this->school(forMutation: true);
        $student = $this->resolveStudentForCaller($user);

        return ['user' => $user, 'student' => $student];
    }

    protected function requireAdmin(Request $request): User
    {
        $user = $this->requireRead($request);

        if (! $user->isMcpAdmin()) {
            throw new AuthorizationException('This tool is restricted to administrators.');
        }

        return $user;
    }

    protected function requireAdminWrite(Request $request): User
    {
        $user = $this->requireWrite($request);

        if (! $user->isMcpAdmin()) {
            throw new AuthorizationException('This tool is restricted to administrators.');
        }

        return $user;
    }

    protected function requirePermission(User $user, string $permission, string $message): void
    {
        if ($this->isPlatformSuperAdmin($user)) {
            return;
        }

        if (! $user->can($permission)) {
            throw new AuthorizationException($message);
        }
    }

    /**
     * Require at least one permission from the provided list.
     *
     * @param  array<int, string>  $permissions
     */
    protected function requireAnyPermission(User $user, array $permissions, string $message): void
    {
        if ($this->isPlatformSuperAdmin($user)) {
            return;
        }

        foreach ($permissions as $permission) {
            if ($user->can($permission)) {
                return;
            }
        }

        throw new AuthorizationException($message);
    }

    protected function resolveStudentForCaller(User $user, ?int $studentId = null): Student
    {
        $school = $this->school();

        if ($user->isStudentRole()) {
            $student = app(ApiIdentityService::class)->studentFor($user);

            if (! $student instanceof Student) {
                throw new AuthorizationException('No student profile is associated with your account.');
            }

            if ($studentId !== null && (int) $student->id !== $studentId && (string) $student->student_id !== (string) $studentId) {
                throw new AuthorizationException('Students can only access their own student records.');
            }

            if (! $student->belongsToSchool($school) && (int) $student->institution_id !== (int) $school->id) {
                throw new AuthorizationException('Your student profile belongs to a different school.');
            }

            return $student;
        }

        if ($studentId === null) {
            throw new InvalidArgumentException('A student_id is required.');
        }

        $student = $this->resolveSchoolStudent($studentId, withTrashed: false, school: $school);

        if (! $student instanceof Student) {
            throw new ModelNotFoundException('Student record not found.');
        }

        return $student;
    }

    protected function tokenHasExplicitAbility(User $user, string $ability): bool
    {
        $token = $user->currentAccessToken();
        $readAbility = (string) config('api.mcp.abilities.read', 'mcp:read');
        $writeAbility = (string) config('api.mcp.abilities.write', 'mcp:write');
        $studentActionAbility = (string) config('api.mcp.abilities.student_action', McpOAuth::STUDENT_ACTION);

        if ($token instanceof AccessToken) {
            $scopes = $token->toArray()['oauth_scopes'] ?? [];

            if (! is_array($scopes) || in_array('*', $scopes, true) || ! in_array(McpOAuth::READ, $scopes, true)) {
                return false;
            }

            if ($ability === $readAbility) {
                return true;
            }

            if ($ability === $writeAbility) {
                return McpOAuth::userMayWrite($user)
                    && in_array(McpOAuth::WRITE, $scopes, true);
            }

            if ($ability === $studentActionAbility) {
                return McpOAuth::studentActionGrantable($user)
                    && in_array(McpOAuth::STUDENT_ACTION, $scopes, true);
            }

            return false;
        }

        $abilities = $token instanceof PersonalAccessToken ? $token->abilities : null;

        if (! is_array($abilities) || in_array('*', $abilities, true) || ! in_array($ability, $abilities, true)) {
            return false;
        }

        if ($ability === $writeAbility) {
            return McpOAuth::userMayWrite($user);
        }

        if ($ability === $studentActionAbility) {
            return McpOAuth::studentActionGrantable($user);
        }

        return true;
    }

    protected function parseBoolean(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_string($value)) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        return false;
    }

    protected function isNonNegativeFiniteNumber(mixed $value): bool
    {
        return is_numeric($value) && is_finite((float) $value) && (float) $value >= 0.0;
    }

    private function requireTokenAbility(User $user, string $ability): void
    {
        if (! $this->tokenHasExplicitAbility($user, $ability)) {
            throw new AuthorizationException('The API key does not have '.$ability.' access.');
        }
    }
}
