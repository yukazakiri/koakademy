<?php

declare(strict_types=1);

namespace App\Contracts;

interface GoogleIdTokenVerifier
{
    /**
     * Cryptographically verify a Google ID token issued to Android Credential Manager
     * against Google's published JWKS and expected OAuth Web Client ID.
     *
     * @return array{sub: string, email: string, email_verified: bool, name: ?string, picture: ?string}|null
     */
    public function verify(string $idToken, string $expectedClientId, ?string $expectedNonce = null): ?array;
}
