<?php

namespace App\Models;

use App\Traits\HasEmailedToken;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Someone an Entrant has asked to help with their Online entry, who hasn't answered yet. Deleted once they do,
 * or it's cancelled, or the competition is over.
 */
class OnlineEntryInvite extends Model
{
    use HasEmailedToken, HasUuids;

    protected $fillable = ['email', 'invited_by'];

    protected $hidden = ['token'];

    public function entry()
    {
        return $this->belongsTo(OnlineEntry::class, 'online_entry');
    }

    public function invitedBy()
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    /** Only the account with the email it went to can answer it */
    public function isFor(User $user): bool
    {
        return mb_strtolower($user->email) === mb_strtolower($this->email);
    }
}
