<?php

namespace App\Models;

use App\Models\Organisation\Organisation;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class AccountInvite extends Model
{
    use HasFactory, HasUuids;

    protected $casts = [
        'details' => 'array'
    ];

    protected $hidden = ['token'];

    /**
     * Set a new secret for the emailed link, returning it. Only its hash is kept, so the email is the one
     * place to get it: Organisers can see an invite's id and email, but not open its link as the invitee.
     */
    public function generateToken(): string
    {
        $token = Str::random(64);
        $this->token = hash('sha256', $token);

        return $token;
    }

    /**
     * Whether this is the secret from the emailed link, which proves they own the email
     */
    public function hasToken(mixed $token): bool
    {
        return $this->token !== null && is_string($token) && hash_equals($this->token, hash('sha256', $token));
    }

    public function to()
    {
        return $this->morphTo();
    }

    public function getUser()
    {
        return User::where('email', $this->email)->first();
    }

    /**
     * The account to sign in to before accepting, or null when accepting sets up the account: there's none
     * for this email yet, or only an unclaimed official-only one, which they claim by choosing a password.
     */
    public function getSignInUser(): ?User
    {
        $user = $this->getUser();

        return $user?->isUnclaimed() ? null : $user;
    }

    public function getName()
    {

        $to = $this->to;
        if ($to instanceof Organisation) {
            return $to->name;
        }

        if ($to instanceof Competition) {
            return $to->name;
        }

        return 'Scoring.Events';
    }

    public function getType()
    {

        $to = $this->to;
        if ($to instanceof Organisation) {
            return "an organisation";
        }

        if ($to instanceof Competition) {
            return "a competition";
        }

        return 'Scoring.Events';
    }
}
