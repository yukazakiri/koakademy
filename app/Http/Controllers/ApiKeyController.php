<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Features\Toggles\AdminDeveloperMode;
use App\Features\Toggles\FacultyDeveloperMode;
use App\Features\Toggles\StudentDeveloperMode;
use App\Http\Requests\ApiKeyRequest;
use App\Models\User;
use App\Services\UserSecurityActivityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Laravel\Pennant\Feature;
use Throwable;

final class ApiKeyController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['error' => 'Unauthenticated.'], 401);
        }

        if (! $this->hasDeveloperModeEnabled($user)) {
            return response()->json(['error' => 'Developer mode is not enabled.'], 403);
        }

        $tokens = $user->tokens()
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(fn ($token): array => [
                'id' => $token->id,
                'name' => $token->name,
                'abilities' => $token->abilities ?? ['*'],
                'last_used_at' => $token->last_used_at?->diffForHumans(),
                'expires_at' => $token->expires_at?->format('Y-m-d H:i:s'),
                'created_at' => $token->created_at->format('Y-m-d H:i:s'),
            ]);

        return response()->json(['tokens' => $tokens]);
    }

    /**
     * Create and issue a new API key with configured maximum expiration.
     */
    public function store(ApiKeyRequest $request): JsonResponse
    {
        if ($request->hasSession() && $request->session()->has('impersonator_id')) {
            return response()->json(['error' => 'Impersonated sessions cannot create API keys.'], 403);
        }

        $validated = $request->validated();
        $user = $request->user();

        if (! $user) {
            return response()->json(['error' => 'Unauthenticated.'], 401);
        }

        if (! $this->hasDeveloperModeEnabled($user)) {
            return response()->json(['error' => 'Developer mode is not enabled.'], 403);
        }

        $abilities = $validated['abilities'] ?? ['read'];

        if (in_array('*', $abilities)) {
            $abilities = ['*'];
        }

        $maximumExpiry = now()->addMinutes((int) config('sanctum.expiration'));
        $expiresAt = isset($validated['expires_at'])
            ? Carbon::parse($validated['expires_at'])->min($maximumExpiry)
            : $maximumExpiry;

        $plainTextToken = $user->createToken(
            $validated['name'],
            $abilities,
            $expiresAt
        )->plainTextToken;

        try {
            app(UserSecurityActivityService::class)->record(
                $user,
                'api_key_created',
                'success',
                $user,
                'sanctum',
                'name:'.$validated['name'].' abilities:'.implode(',', $abilities),
            );
        } catch (Throwable) {
        }

        return response()->json([
            'message' => 'API key created successfully.',
            'token' => $plainTextToken,
            'token_name' => $validated['name'],
        ], 201);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['error' => 'Unauthenticated.'], 401);
        }

        if (! $this->hasDeveloperModeEnabled($user)) {
            return response()->json(['error' => 'Developer mode is not enabled.'], 403);
        }

        $token = $user->tokens()->where('id', $id)->first();

        if (! $token) {
            return response()->json(['error' => 'API key not found.'], 404);
        }

        $token->delete();

        try {
            app(UserSecurityActivityService::class)->record($user, 'api_key_revoked', 'success', $user, 'sanctum');
        } catch (Throwable) {
        }

        return response()->json(['message' => 'API key deleted successfully.']);
    }

    /**
     * List active Passport MCP OAuth connections for the authenticated user.
     */
    public function oauthConnections(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['error' => 'Unauthenticated.'], 401);
        }

        $connection = Passport::token()->getConnection();
        $tokensTable = Passport::token()->getTable();
        $clientsTable = Passport::client()->getTable();

        $rows = $connection->table($tokensTable)
            ->leftJoin($clientsTable, $clientsTable.'.id', '=', $tokensTable.'.client_id')
            ->where($tokensTable.'.user_id', $user->id)
            ->where($tokensTable.'.revoked', false)
            ->select([
                $tokensTable.'.id as token_id',
                $tokensTable.'.client_id',
                $clientsTable.'.name as client_name',
                $tokensTable.'.scopes',
                $tokensTable.'.created_at',
                $tokensTable.'.expires_at',
            ])
            ->orderByDesc($tokensTable.'.created_at')
            ->get()
            ->map(static function (object $row): array {
                $scopes = is_string($row->scopes) ? json_decode($row->scopes, true) : $row->scopes;

                return [
                    'token_id' => (string) $row->token_id,
                    'client_id' => (string) $row->client_id,
                    'client_name' => (string) ($row->client_name ?: 'MCP Client'),
                    'scopes' => is_array($scopes) ? array_values($scopes) : [],
                    'created_at' => $row->created_at ? (string) $row->created_at : null,
                    'expires_at' => $row->expires_at ? (string) $row->expires_at : null,
                ];
            })
            ->values();

        return response()->json(['connections' => $rows]);
    }

    /**
     * Revoke a single Passport MCP OAuth connection (access token + linked refresh tokens) owned by the authenticated user.
     */
    public function revokeOAuthConnection(Request $request, string $tokenId): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['error' => 'Unauthenticated.'], 401);
        }

        $connection = Passport::token()->getConnection();
        $tokensTable = Passport::token()->getTable();
        $refreshTable = Passport::refreshToken()->getTable();

        $exists = $connection->table($tokensTable)
            ->where('id', $tokenId)
            ->where('user_id', $user->id)
            ->exists();

        if (! $exists) {
            return response()->json(['error' => 'OAuth connection not found.'], 404);
        }

        $connection->transaction(static function () use ($connection, $tokensTable, $refreshTable, $tokenId, $user): void {
            $connection->table($refreshTable)
                ->where('access_token_id', $tokenId)
                ->update(['revoked' => true]);

            $connection->table($tokensTable)
                ->where('id', $tokenId)
                ->where('user_id', $user->id)
                ->update(['revoked' => true]);
        });

        try {
            app(UserSecurityActivityService::class)->record(
                $user,
                'mcp_oauth_connection_revoked',
                'success',
                $user,
                'passport',
                'token:'.$tokenId,
            );
        } catch (Throwable) {
        }

        return response()->json(['message' => 'OAuth connection revoked successfully.']);
    }

    public function checkDeveloperMode(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['enabled' => false], 401);
        }

        $enabled = $this->hasDeveloperModeEnabled($user);

        return response()->json(['enabled' => $enabled]);
    }

    private function hasDeveloperModeEnabled(User $user): bool
    {
        $userRole = $user->role?->value ?? 'user';

        $isFaculty = in_array($userRole, ['professor', 'associate_professor', 'assistant_professor', 'instructor', 'part_time_faculty'], true);
        $isStudent = in_array($userRole, ['student', 'graduate_student', 'shs_student'], true);
        $isAdmin = ! $isFaculty && ! $isStudent && $user->role?->canAccessAdminPortal();

        $developerModeFeature = match (true) {
            $isFaculty => FacultyDeveloperMode::class,
            $isStudent => StudentDeveloperMode::class,
            $isAdmin => AdminDeveloperMode::class,
            default => null,
        };

        if ($developerModeFeature === null) {
            return false;
        }

        return Feature::for($user)->active($developerModeFeature);
    }
}
