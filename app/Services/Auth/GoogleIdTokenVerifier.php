<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Contracts\GoogleIdTokenVerifier as GoogleIdTokenVerifierContract;
use Google\Client as GoogleClient;
use Throwable;

final class GoogleIdTokenVerifier implements GoogleIdTokenVerifierContract
{
    /**
     * Cryptographically verify a Google ID token issued to Android Credential Manager
     * against Google's published JWKS and expected OAuth Web Client ID.
     *
     * @return array{sub: string, email: string, email_verified: bool, name: ?string, picture: ?string}|null
     */
    public function verify(string $idToken, string $expectedClientId): ?array
    {
        $token = mb_trim($idToken);
        $clientId = mb_trim($expectedClientId);

        if ($token === '' || $clientId === '') {
            return null;
        }

        try {
            $client = new GoogleClient(['client_id' => $clientId]);
            $payload = $client->verifyIdToken($token);
        } catch (Throwable) {
            return null;
        }

        if (! is_array($payload)) {
            return null;
        }

        if (($payload['aud'] ?? null) !== $clientId) {
            return null;
        }

        if (! in_array($payload['iss'] ?? null, ['https://accounts.google.com', 'accounts.google.com'], true)) {
            return null;
        }

        $sub = isset($payload['sub']) && is_string($payload['sub']) ? mb_trim($payload['sub']) : '';
        $email = isset($payload['email']) && is_string($payload['email']) ? mb_strtolower(mb_trim($payload['email'])) : '';

        if ($sub === '' || $email === '') {
            return null;
        }

        $rawVerified = $payload['email_verified'] ?? false;
        $emailVerified = $rawVerified === true || $rawVerified === 'true' || $rawVerified === 1;

        return [
            'sub' => $sub,
            'email' => $email,
            'email_verified' => $emailVerified,
            'name' => isset($payload['name']) && is_string($payload['name']) && mb_trim($payload['name']) !== ''
                ? mb_trim($payload['name'])
                : null,
            'picture' => isset($payload['picture']) && is_string($payload['picture']) && mb_trim($payload['picture']) !== ''
                ? mb_trim($payload['picture'])
                : null,
        ];
    }
}
