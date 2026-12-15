<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AdministratorUserAccessService;
use App\Services\UserSecurityActivityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

final class AdministratorUserAccessController extends Controller
{
    public function __construct(
        private readonly AdministratorUserAccessService $access,
        private readonly UserSecurityActivityService $audit,
    ) {}

    public function update(Request $request, User $user): RedirectResponse
    {
        $this->authorizeTarget($request, $user);
        $data = $request->validate([
            'suspended' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        DB::transaction(function () use ($request, $user, $data): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $this->authorizeTarget($request, $locked);
            $locked->forceFill([
                'suspended_at' => $data['suspended'] ? now() : null,
                'suspension_reason' => $data['suspended'] ? $data['reason'] : null,
            ])->save();
            $this->access->revokeAll($locked);
            $this->audit->record($locked, $data['suspended'] ? 'account_suspended' : 'account_reactivated', 'success', $request->user(), reason: $data['reason']);
        });

        return back()->with('flash', ['type' => 'success', 'message' => 'Account access updated.']);
    }

    public function destroySessions(Request $request, User $user): RedirectResponse
    {
        $this->authorizeTarget($request, $user);
        $data = $request->validate(['reference' => ['nullable', 'string', 'max:2000']]);
        DB::transaction(function () use ($request, $user, $data): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            if (! empty($data['reference'])) {
                $this->access->revokeSession($locked, $data['reference']);
            } else {
                $this->access->revokeAll($locked);
            }
            $this->audit->record($locked, empty($data['reference']) ? 'all_access_revoked' : 'session_revoked', 'success', $request->user());
        });

        return back()->with('flash', ['type' => 'success', 'message' => 'Access revoked.']);
    }

    public function destroyToken(Request $request, User $user, int $token): RedirectResponse
    {
        $this->authorizeTarget($request, $user);
        abort_unless($user->tokens()->whereKey($token)->delete() > 0, 404);
        $this->audit->record($user, 'api_token_revoked', 'success', $request->user());

        return back()->with('flash', ['type' => 'success', 'message' => 'API token revoked.']);
    }

    public function oauthConnections(Request $request, User $user): JsonResponse
    {
        $this->authorizeTarget($request, $user);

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

    public function revokeOAuthConnection(Request $request, User $user, string $tokenId): RedirectResponse
    {
        $this->authorizeTarget($request, $user);

        $connection = Passport::token()->getConnection();
        $tokensTable = Passport::token()->getTable();
        $refreshTable = Passport::refreshToken()->getTable();

        $exists = $connection->table($tokensTable)
            ->where('id', $tokenId)
            ->where('user_id', $user->id)
            ->exists();

        abort_unless($exists, 404);

        $connection->transaction(static function () use ($connection, $tokensTable, $refreshTable, $tokenId, $user): void {
            $connection->table($refreshTable)
                ->where('access_token_id', $tokenId)
                ->update(['revoked' => true]);

            $connection->table($tokensTable)
                ->where('id', $tokenId)
                ->where('user_id', $user->id)
                ->update(['revoked' => true]);
        });

        $this->audit->record($user, 'mcp_oauth_connection_revoked', 'success', $request->user(), 'passport', 'token:'.$tokenId);

        return back()->with('flash', ['type' => 'success', 'message' => 'OAuth connection revoked.']);
    }

    private function authorizeTarget(Request $request, User $user): void
    {
        $this->abortUnlessUserHasAnyPermission($request->user(), 'Update:User');
        abort_unless($request->user()->hasHigherAuthorityThan($user), 403);
        abort_if($request->session()->has('impersonator_id'), 403);
    }
}
