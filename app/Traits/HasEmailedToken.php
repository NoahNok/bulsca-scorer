<?php

namespace App\Traits;

use Illuminate\Support\Str;

/**
 * A secret in the link we email for an invite, kept only as a hash in `token`. Having it proves they own the
 * email, and whoever sent the invite can't open the link as them.
 */
trait HasEmailedToken
{
    /** Sets a new one, returning it. The email is the one place to get it */
    public function generateToken(): string
    {
        $token = Str::random(64);
        $this->token = hash('sha256', $token);

        return $token;
    }

    /** Whether this is the secret from the emailed link */
    public function hasToken(mixed $token): bool
    {
        return $this->token !== null && is_string($token) && hash_equals($this->token, hash('sha256', $token));
    }
}
