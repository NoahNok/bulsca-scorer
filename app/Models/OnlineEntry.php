<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * What one account sends in through a competition's Entry form. It isn't part of the competition until an
 * Organiser accepts it. See "Online entries" in GLOSSARY.md.
 */
class OnlineEntry extends Model
{
    use HasUuids;

    /** draft has never been sent. A change to one that has leaves the status alone until it's sent again */
    public const STATUSES = ['draft', 'sent', 'sent_back', 'accepted', 'declined', 'withdrawn'];

    protected $fillable = ['competition', 'status', 'draft'];

    protected $casts = ['draft' => 'array'];

    protected $attributes = ['status' => 'draft'];

    public function getCompetition()
    {
        return $this->belongsTo(Competition::class, 'competition');
    }

    /** Everyone who can see and change it. Check access through this, never through who made it */
    public function accounts()
    {
        return $this->belongsToMany(User::class, 'online_entry_accounts', 'online_entry', 'user')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function revisions()
    {
        return $this->hasMany(OnlineEntryRevision::class, 'online_entry');
    }

    public function latestRevision()
    {
        return $this->hasOne(OnlineEntryRevision::class, 'online_entry')->latestOfMany();
    }

    public function belongsToUser(?User $user): bool
    {
        return $user !== null && $this->accounts()->whereKey($user->id)->exists();
    }

    /** Until the form closes, or after that if an Organiser sent it back */
    public function canEdit(): bool
    {
        if ($this->status === 'declined') {
            return false;
        }

        $form = $this->getCompetition->entryForm;

        return $form?->isOpen() || ($this->status === 'sent_back' && $form?->status() === 'closed');
    }

    public function canWithdraw(): bool
    {
        return in_array($this->status, ['sent', 'sent_back', 'accepted']) && $this->canEdit();
    }

    /** Sent before, and changed since */
    public function hasUnsentChanges(): bool
    {
        $sent = $this->latestRevision;

        return $sent !== null && json_encode($sent->content) !== json_encode($this->draft);
    }
}
