<?php

namespace App\Services\OnlineEntries;

use App\Models\EntryForm;
use App\Models\OnlineEntry;
use App\Models\OnlineEntryRevision;
use App\Support\Money;

/**
 * What an Online entry comes to, what's been paid and what's left, in pence. It goes by what they last sent,
 * accepted or not, as an Organiser may wait for the money before accepting. Once it's declined, or a
 * withdrawal is accepted, there's nothing to pay and anything they've paid is over.
 */
class EntryBalance
{
    public const STATUSES = ['unpaid', 'part_paid', 'paid', 'overpaid', 'nothing'];

    public readonly int $total;

    public readonly int $paid;

    /** Of what's accepted. Null when nothing is */
    public readonly ?int $accepted;

    /** The version the total is from */
    public readonly ?OnlineEntryRevision $revision;

    public function __construct(private OnlineEntry $entry)
    {
        $this->revision = self::revisionToPay($entry);
        $this->accepted = $entry->acceptedRevision?->total;
        $this->total = $this->revision->total ?? 0;
        $this->paid = $entry->payments->whereNull('reversed_at')->sum('amount');
    }

    private static function revisionToPay(OnlineEntry $entry): ?OnlineEntryRevision
    {
        $accepted = $entry->acceptedRevision;

        // with the names gone it can't be accepted any more
        if ($entry->names_removed_at) {
            return $accepted;
        }

        return match ($entry->status) {
            'sent' => $entry->latestRevision,
            // what was accepted stands while they change it
            'sent_back' => $accepted ?? $entry->latestRevision,
            // a withdrawal still has to be accepted
            'accepted', 'withdrawn' => $accepted,
            default => null,
        };
    }

    /** Below nothing when they've paid too much */
    public function balance(): int
    {
        return $this->total - $this->paid;
    }

    public function toPay(): int
    {
        return max(0, $this->balance());
    }

    public function status(): string
    {
        return match (true) {
            $this->balance() < 0 => 'overpaid',
            $this->total === 0 => 'nothing',
            $this->balance() === 0 => 'paid',
            $this->paid > 0 => 'part_paid',
            default => 'unpaid',
        };
    }

    /** What accepting what they've sent would add to what's owed, or take away */
    public function expected(): int
    {
        return ($this->withdrawing() ? 0 : $this->total) - ($this->accepted ?? 0);
    }

    /** Withdrawn, and still to be taken out of the competition */
    public function withdrawing(): bool
    {
        return $this->entry->status === 'withdrawn' && $this->entry->needsReview();
    }

    /**
     * Whether to ask them for it: something's left to pay on an entry that's accepted, or sent and could still be.
     * Not one that was sent back and never accepted, as what it comes to is about to change.
     */
    public function canAsk(): bool
    {
        if ($this->toPay() === 0 || $this->entry->status === 'withdrawn') {
            return false;
        }

        return $this->accepted !== null || ($this->entry->status === 'sent' && !$this->entry->getCompetition->isOver());
    }

    /** For an email, once there's something to pay */
    public function forEmail(): ?array
    {
        if ($this->toPay() === 0) {
            return null;
        }

        $form = $this->entry->getCompetition->entryForm;

        return [
            'toPay' => Money::format($this->toPay()),
            'paid' => $this->paid > 0 ? Money::format($this->paid) : null,
            'howToPay' => $form?->how_to_pay,
            'reference' => $this->entry->reference,
            'payBy' => $form?->pay_by?->format('l j F Y'),
            'late' => $form?->pay_by && $form->pay_by->toDateString() < now(EntryForm::TIMEZONE)->toDateString(),
            'accepted' => $this->accepted !== null,
        ];
    }

    /** For a page: amounts in pence */
    public function shape(): array
    {
        return ['total' => $this->total, 'paid' => $this->paid, 'balance' => $this->balance(), 'status' => $this->status()];
    }
}
