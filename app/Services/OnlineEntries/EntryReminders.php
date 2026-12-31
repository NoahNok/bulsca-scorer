<?php

namespace App\Services\OnlineEntries;

use App\Models\EntryForm;
use App\Models\OnlineEntry;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;

/**
 * Which reminder emails an Online entry is due, and who gets them. The entries:remind command looks every
 * hour, and SendOnlineEntryReminder looks again as it sends.
 */
class EntryReminders
{
    /** A reminder this late (the scheduler was down, or the closing time moved) is skipped. Longer than a night */
    private const LATEST_HOURS = 24;

    /** Kinds of reminder about paying. The last is an Organiser's Remind about payment */
    public const PAYMENT = ['pay_week', 'pay_day', 'pay_late', self::ASKED];

    public const ASKED = 'pay_asked';

    /** An Organiser can't ask someone again within this many days of any reminder to pay */
    private const ASK_AGAIN_DAYS = 3;

    /** Emails go out from 09:00 until 20:00, UK time */
    public static function inSendingHours(): bool
    {
        $hour = now(EntryForm::TIMEZONE)->hour;

        return $hour >= 9 && $hour < 20;
    }

    /** Whether something planned for then should go out now */
    public static function isDue(Carbon $at): bool
    {
        return $at->lte(now()) && $at->gt(now()->subHours(self::LATEST_HOURS));
    }

    /**
     * The reminders to send now that haven't been, as the time each counts from by its kind. They go as one email.
     *
     * @return array<string, Carbon>
     */
    public function due(OnlineEntry $entry): array
    {
        return collect([...$this->dueAboutEntering($entry), ...$this->dueAboutPayment($entry)])
            ->reject(fn (Carbon $from, string $kind) => $entry->reminders()->where('kind', $kind)->where('counts_from', $from)->exists())
            ->all();
    }

    /**
     * A week before the day to pay by, on it and a week after, even once the competition is over or its form is
     * turned off: it's still owed.
     *
     * @return array<string, Carbon>
     */
    private function dueAboutPayment(OnlineEntry $entry): array
    {
        $form = $entry->getCompetition->entryForm;

        if (!$form?->remind_payment || !$form->pay_by) {
            return [];
        }

        $due = $this->planned(
            [['pay_week', $form->payByStarts(), -7], ['pay_day', $form->payByStarts(), 0], ['pay_late', $form->payByStarts(), 7]],
            $entry->revisions()->min('created_at'),
        );

        return $due && (new EntryBalance($entry))->canAsk() ? $due : [];
    }

    /** Whether an Organiser's Remind about payment would email anyone about this one */
    public function canAskForPayment(OnlineEntry $entry): bool
    {
        return (new EntryBalance($entry))->canAsk()
            && !$entry->reminders->whereIn('kind', self::PAYMENT)->contains(fn ($reminder) => $reminder->sent_at->gt(now()->subDays(self::ASK_AGAIN_DAYS)))
            && $this->recipients($entry)->isNotEmpty();
    }

    /** @return array<string, Carbon> */
    private function dueAboutEntering(OnlineEntry $entry): array
    {
        $comp = $entry->getCompetition;
        $form = $comp->entryForm;

        if (!$form || !$entry->canEdit() || $comp->isOver()) {
            return []; // nobody is reminded about entering once the competition is over
        }

        // [kind, the time it counts from, days from then]
        if ($entry->status === 'sent_back') {
            $since = $entry->sent_back_at;
            $planned = $form->remind_sent_back ? [['sent_back', $since, 3], ['sent_back_closing', $form->closes_at, -1]] : [];
        } elseif ($entry->status === 'draft' || (in_array($entry->status, ['sent', 'accepted']) && $entry->hasUnsentChanges())) {
            $since = $entry->unsent_since ?? $entry->created_at;
            $planned = $form->remind_unsent ? [
                ['unsent_week', $form->closes_at, -7],
                ['unsent_day', $form->closes_at, -1],
                // entries have closed, and an Organiser let them change it
                ['unsent_allowed', $entry->changes_allowed_at, 3],
            ] : [];
        } else {
            return [];
        }

        return $this->planned($planned, $since);
    }

    /**
     * Those that should go out now, of [kind, the time it counts from, days from then].
     *
     * @return array<string, Carbon>
     */
    private function planned(array $planned, Carbon|string|null $since): array
    {
        return collect($planned)
            ->filter(function ($reminder) use ($since) {
                [, $from, $days] = $reminder;
                // days in UK time, so it's the same time of day when the clocks change
                $at = $from?->copy()->setTimezone(EntryForm::TIMEZONE)->addDays($days);

                // one planned for before they'd started is skipped
                return $at && $since && self::isDue($at) && $at->gte($since);
            })
            ->mapWithKeys(fn ($reminder) => [$reminder[0] => $reminder[1]])
            ->all();
    }

    /** @return Collection<int, User> its Entrants who haven't turned reminders off */
    public function recipients(OnlineEntry $entry): Collection
    {
        return $entry->accounts()->wherePivot('reminders', true)->where('users.entry_reminders', true)->get();
    }

    /**
     * Where someone turns their reminders off, with no need to sign in. The host isn't part of the signature,
     * as links made by the queue are http:// ones that the site sends on to https.
     */
    public static function settingsUrl(OnlineEntry $entry, User $user): string
    {
        return rtrim(route('manage.home'), '/') . URL::signedRoute('manage.entry_reminders', [$entry, $user], absolute: false);
    }
}
