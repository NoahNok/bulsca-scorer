<?php

namespace App\Services\OnlineEntries;

use App\Models\Competition;
use App\Models\EntryForm;
use App\Models\OnlineEntry;
use Illuminate\Support\Collection;

/**
 * A competition's money from Online entries. Owed is only what's accepted; Expected is what accepting the rest
 * would add, or take away. Entities added by hand have no price, so aren't in it.
 */
class Finance
{
    /** @var Collection<int, array{entry: OnlineEntry, balance: EntryBalance}> everyone's but drafts, latest first */
    public readonly Collection $entries;

    public function __construct(Competition $comp)
    {
        $this->entries = $comp->onlineEntries()->where('status', '!=', 'draft')
            ->with('latestRevision', 'acceptedRevision', 'payments', 'accounts', 'reminders')->get()
            // the same one, so each doesn't look it up again
            ->each(fn (OnlineEntry $entry) => $entry->setRelation('getCompetition', $comp))
            ->sortByDesc(fn (OnlineEntry $entry) => $entry->latestRevision?->created_at)
            ->map(fn (OnlineEntry $entry) => ['entry' => $entry, 'balance' => new EntryBalance($entry)])
            ->values();
    }

    /** In pence. `outstanding` is what's left to pay of what's owed, so nobody's overpayment hides someone else's debt */
    public function overview(): array
    {
        $sum = fn (callable $amount) => $this->entries->sum(fn ($row) => $amount($row['balance']));

        return [
            'owed' => $sum(fn (EntryBalance $balance) => $balance->accepted ?? 0),
            'paid' => $sum(fn (EntryBalance $balance) => $balance->paid),
            'outstanding' => $sum(fn (EntryBalance $balance) => max(0, ($balance->accepted ?? 0) - $balance->paid)),
            'expected' => $sum(fn (EntryBalance $balance) => $balance->expected()),
            // for entries that aren't accepted
            'paidEarly' => $sum(fn (EntryBalance $balance) => $balance->accepted === null ? $balance->paid : 0),
            'overpaid' => $sum(fn (EntryBalance $balance) => max(0, -$balance->balance())),
        ];
    }

    /**
     * Owed and Expected by what it's for. Not Payments, as they're for a whole Online entry.
     *
     * @return array<int, array{key: string, label: string, quantity: int|null, owed: int, expected: int}>
     */
    public function items(): array
    {
        $items = [];

        $add = function (array $lines, int $owed, int $expected) use (&$items) {
            foreach ($lines as $line) {
                $item = &$items[$line['key']];
                $item ??= ['key' => $line['key'], 'label' => $line['label'], 'quantity' => 0, 'owed' => 0, 'expected' => 0];
                $item['owed'] += $owed * $line['amount'];
                $item['expected'] += $expected * $line['amount'];
                $item['quantity'] += $owed * $line['quantity'];
                unset($item);
            }
        };

        foreach ($this->entries as ['entry' => $entry, 'balance' => $balance]) {
            $accepted = $entry->acceptedRevision->prices ?? [];
            $add($accepted, 1, -1);

            if (!$balance->withdrawing()) {
                $add($balance->revision->prices ?? [], 0, 1);
            }
        }

        return collect($items)->filter(fn ($item) => $item['owed'] || $item['expected'])
            // once answers are deleted there's one line for them all, which has no quantity
            ->map(fn ($item) => [...$item, 'quantity' => in_array($item['key'], [EntryPrices::FEE, EntryPrices::EXTRA]) ? null : $item['quantity']])
            ->sortBy(fn ($item) => str_starts_with($item['key'], EntryPrices::FEE) ? 0 : 1)
            ->values()->all();
    }

    /** @return Collection<int, OnlineEntry> who the Remind about payment button would email now */
    public function toRemind(EntryReminders $reminders): Collection
    {
        return $this->entries->pluck('entry')->filter(fn (OnlineEntry $entry) => $reminders->canAskForPayment($entry))->values();
    }

    /** When they were last reminded to pay, in words */
    public static function lastReminded(OnlineEntry $entry): ?string
    {
        $last = $entry->reminders->whereIn('kind', EntryReminders::PAYMENT)->max('sent_at');

        return $last ? EntryForm::inWords($last) : null;
    }
}
