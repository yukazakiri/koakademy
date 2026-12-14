<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Mcp\McpOAuth;
use App\Models\User;
use App\Services\UserSecurityActivityService;
use Illuminate\Http\Request;
use Laravel\Passport\Bridge\Scope;
use Laravel\Passport\Exceptions\InvalidAuthTokenException;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class ApproveMcpAuthorizationController extends ApproveAuthorizationController
{
    public function approve(Request $request, ResponseInterface $psrResponse): Response
    {
        abort_if($request->session()->has('impersonator_id'), 403, 'Impersonated sessions cannot approve MCP OAuth connections.');

        $validated = $request->validate([
            'allow_write' => ['sometimes', 'boolean'],
            'allow_student_action' => ['sometimes', 'boolean'],
        ]);

        try {
            $authRequest = $this->getAuthRequestFromSession($request);
        } catch (InvalidAuthTokenException $e) {
            throw $e;
        } catch (Throwable) {
            $request->session()->forget(['authToken', 'authRequest']);

            throw new InvalidAuthTokenException(
                'The authorization request has expired or is no longer present in the session. Please restart authorization from your MCP client.'
            );
        }

        // Serialize consent and account-wide revocation on the user row. The
        // transaction also covers persistence of the new authorization code.
        return (new User)->getConnection()->transaction(function () use ($request, $psrResponse, $validated, $authRequest): Response {
            $userId = $authRequest->getUser()?->getIdentifier();
            $connection = (new User)->getConnection();
            if ($connection->getDriverName() === 'sqlite') {
                $connection->table((new User)->getTable())->where('id', -1)->update(['session_version' => 0]);
            }
            $user = $userId !== null ? User::query()->whereKey($userId)->lockForUpdate()->first() : null;

            abort_unless($user instanceof User && (string) $request->user()?->getAuthIdentifier() === (string) $userId, 403);
            abort_if($user->suspended_at !== null || (int) $request->session()->get('user_session_version', 0) !== $user->session_version, 403);

            $scopes = [new Scope(McpOAuth::READ)];
            $grantedScopeNames = [McpOAuth::READ];

            if (($validated['allow_write'] ?? false) && McpOAuth::writeGrantable($user)) {
                $scopes[] = new Scope(McpOAuth::WRITE);
                $grantedScopeNames[] = McpOAuth::WRITE;
            } elseif (($validated['allow_student_action'] ?? false) && McpOAuth::studentActionGrantable($user)) {
                $scopes[] = new Scope(McpOAuth::STUDENT_ACTION);
                $grantedScopeNames[] = McpOAuth::STUDENT_ACTION;
            }

            $authRequest->setScopes($scopes);
            $authRequest->setAuthorizationApproved(true);

            try {
                app(UserSecurityActivityService::class)->record(
                    $user,
                    'mcp_oauth_authorized',
                    'success',
                    $user,
                    'passport',
                    'client:'.$authRequest->getClient()->getIdentifier().' scopes:'.implode(',', $grantedScopeNames),
                );
            } catch (Throwable) {
            }

            return $this->withErrorHandling(fn () => $this->convertResponse(
                $this->server->completeAuthorizationRequest($authRequest, $psrResponse)
            ), $authRequest->getGrantTypeId() === 'implicit');
        });
    }
}
