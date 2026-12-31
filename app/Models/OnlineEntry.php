<?php

namespace App\Models;

use App\Services\OnlineEntries\EntryContent;
use App\Services\OnlineEntries\EntryPrices;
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

    /** On one entry, counting invites */
    public const MOST_PEOPLE = 10;

    protected $fillable = ['competition', 'status', 'draft', 'accepted_revision', 'note', 'sent_back_at', 'changes_allowed_at'];

    protected $casts = ['draft' => 'array', 'answers' => 'array', 'answers_deleted_at' => 'datetime', 'sent_back_at' => 'datetime', 'changes_allowed_at' => 'datetime', 'unsent_since' => 'datetime', 'waiting_since' => 'datetime', 'names_removed_at' => 'datetime'];

    protected $attributes = ['status' => 'draft'];

    protected static function booted(): void
    {
        static::creating(fn (OnlineEntry $entry) => $entry->reference ??= self::newReference());
    }

    /** Short enough to type into a bank transfer, and random, so it says nothing about who it's for */
    public static function newReference(): string
    {
        do {
            $reference = EntryForm::generateCode(5);
        } while (self::where('reference', $reference)->exists());

        return $reference;
    }

    public function getCompetition()
    {
        return $this->belongsTo(Competition::class, 'competition');
    }

    /** Everyone who can see and change it. Check access through this, never through who made it */
    public function accounts()
    {
        return $this->belongsToMany(User::class, 'online_entry_accounts', 'online_entry', 'user')
            ->withPivot('role', 'reminders')
            ->withTimestamps();
    }

    /** People asked to help who haven't answered */
    public function invites()
    {
        return $this->hasMany(OnlineEntryInvite::class, 'online_entry');
    }

    public function revisions()
    {
        return $this->hasMany(OnlineEntryRevision::class, 'online_entry');
    }

    /** What's been recorded as paid, reversed ones included */
    public function payments()
    {
        return $this->hasMany(OnlineEntryPayment::class, 'online_entry')->orderBy('paid_on')->orderBy('id');
    }

    /** The reminder emails that have gone out about it */
    public function reminders()
    {
        return $this->hasMany(OnlineEntryReminder::class, 'online_entry');
    }

    public function latestRevision()
    {
        return $this->hasOne(OnlineEntryRevision::class, 'online_entry')->latestOfMany();
    }

    /** What's in the competition now, if any of it is. A later version waits for review while this one stands */
    public function acceptedRevision()
    {
        return $this->belongsTo(OnlineEntryRevision::class, 'accepted_revision');
    }

    /** Waiting for an Organiser: sent, or withdrawn while it's in the competition */
    public function scopeNeedsReview($query)
    {
        return $query->whereNull('names_removed_at')->where(fn ($query) => $query->where('status', 'sent')
            ->orWhere(fn ($query) => $query->where('status', 'withdrawn')->whereNotNull('accepted_revision')));
    }

    /** What counts towards orders: in the competition, or could be once it's reviewed */
    public function scopeAcceptedOrWaiting($query)
    {
        return $query->where(fn ($query) => $query->whereNotNull('accepted_revision')->orWhere(fn ($query) => $query->needsReview()));
    }

    public function needsReview(): bool
    {
        if ($this->names_removed_at) {
            return false;
        }

        return $this->status === 'sent' || ($this->status === 'withdrawn' && $this->accepted_revision !== null);
    }

    /** What to call it on a list: its club, or its first teams or competitors */
    public function title(): string
    {
        $names = collect($this->latestRevision->content ?? [])->pluck('name');

        return $names->take(2)->join(', ') . ($names->count() > 2 ? ' and ' . ($names->count() - 2) . ' more' : '');
    }

    public function belongsToUser(?User $user): bool
    {
        return $user !== null && $this->accounts()->whereKey($user->id)->exists();
    }

    /** The one who manages who else is on it. Everyone else on it is a helper */
    public function isOwnedBy(?User $user): bool
    {
        return $user !== null && $this->accounts()->wherePivot('role', 'owner')->whereKey($user->id)->exists();
    }

    /** Whether more people can be asked to help */
    public function canShare(): bool
    {
        return !$this->names_removed_at && !$this->getCompetition->isOver();
    }

    /** What's in the draft now, to tell whether it's changed since a page was opened */
    public function draftVersion(): string
    {
        return md5(json_encode([$this->draft, $this->answers ?? []]));
    }

    /** Until the form closes, or after that if an Organiser sent it back or allowed changes */
    public function canEdit(): bool
    {
        if ($this->status === 'declined' || $this->names_removed_at || $this->answers_deleted_at) {
            return false;
        }

        $form = $this->getCompetition->entryForm;

        return $form?->isOpen() || ($form?->status() === 'closed' && ($this->status === 'sent_back' || $this->changes_allowed_at !== null));
    }

    /** Whether an Organiser can let its Entrant change an accepted entry, or withdraw it, now that entries have closed */
    public function canAllowChanges(): bool
    {
        return $this->status === 'accepted' && !$this->names_removed_at && !$this->answers_deleted_at && !$this->changes_allowed_at
            && $this->getCompetition->entryForm?->status() === 'closed' && !$this->getCompetition->isOver();
    }

    /** Once the competition is over and its form isn't open, as nothing can be done with it after. A draft that was never sent is deleted instead */
    public function canRemoveNames(): bool
    {
        $comp = $this->getCompetition;

        return $this->status !== 'draft' && !$this->names_removed_at && $comp->isOver() && !$comp->entryForm?->isOpen();
    }

    /** Takes the competitors' names out of every version of it. The competition's own Entities aren't touched */
    public function removeNames(): void
    {
        $this->revisions->each(fn ($revision) => $revision->update(['content' => EntryContent::withoutNames($revision->content)]));
        $this->draft = EntryContent::withoutNames($this->draft);
        $this->note = null; // it can name people too
        $this->names_removed_at = now();
        $this->save();
    }

    public function canWithdraw(): bool
    {
        return in_array($this->status, ['sent', 'sent_back', 'accepted']) && $this->canEdit();
    }

    /** What an Organiser has, or decided on. An accepted entry whose later change was declined goes back to before it */
    public function standingRevision(): ?OnlineEntryRevision
    {
        return $this->status === 'accepted' ? $this->acceptedRevision : $this->latestRevision;
    }

    /** Puts what was in a version back in the draft */
    public function restoreDraft(OnlineEntryRevision $revision): void
    {
        $this->draft = $revision->content;
        $this->answers = $revision->answers;
        $this->draft_editor = null;
    }

    /** Deletes what everyone answered, in every version. Names stay, and so does what it came to */
    public function deleteAnswers(): void
    {
        $this->revisions->each(fn ($revision) => $revision->update([
            'content' => EntryContent::withoutAnswers($revision->content),
            'answers' => null,
            'questions' => null,
            'prices' => EntryPrices::merged($revision->prices ?? []),
        ]));
        $this->draft = EntryContent::withoutAnswers($this->draft);
        $this->answers = null;
        $this->answers_deleted_at = now();
        $this->save();
    }

    /** Sent before, and changed since */
    public function hasUnsentChanges(): bool
    {
        $sent = $this->standingRevision();

        return $sent !== null && json_encode([$sent->content, $sent->answers ?? []]) !== json_encode([$this->draft, $this->answers ?? []]);
    }
}
