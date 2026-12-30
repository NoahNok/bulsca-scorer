<?php

namespace App\Services\OnlineEntries;

use App\Models\Competition;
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

    /** Emails go out from 09:00 until 20:00, UK time */
    public static function inSendingHours(): bool
    {
        $hour = now(EntryForm::TIMEZONE)->hour;

        return $hour >= 9 && $hour < 20;
    }

    /** Nobody is reminded about entering once the competition's day has passed */
    public static function isOver(Competition $comp): bool
    {
        return $comp->when->toDateString() < now(EntryForm::TIMEZONE)->toDateString();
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
        $comp = $entry->getCompetition;
        $form = $comp->entryForm;

        if (!$form || !$entry->canEdit() || self::isOver($comp)) {
            return [];
        }

        // [kind, the time it counts from, days from then]
        if ($entry->status === 'sent_back') {
            $since = $entry->sent_back_at;
            $planned = $form->remind_sent_back ? [['sent_back', $since, 3], ['sent_back_closing', $form->closes_at, -1]] : [];
        } elseif ($entry->status === 'draft' || (in_array($entry->status, ['sent', 'accepted']) && $entry->hasUnsentChanges())) {
            $since = $entry->unsent_since ?? $entry->created_at;
            $planned = $form->remind_unsent ? [['unsent_week', $form->closes_at, -7], ['unsent_day', $form->closes_at, -1]] : [];
        } else {
            return [];
        }

        return collect($planned)
            ->filter(function ($reminder) use ($since) {
                [, $from, $days] = $reminder;
                // days in UK time, so it's the same time of day when the clocks change
                $at = $from?->copy()->setTimezone(EntryForm::TIMEZONE)->addDays($days);

                // one planned for before they'd started is skipped
                return $at && $since && self::isDue($at) && $at->gte($since);
            })
            ->mapWithKeys(fn ($reminder) => [$reminder[0] => $reminder[1]])
            ->reject(fn (Carbon $from, string $kind) => $entry->reminders()->where('kind', $kind)->where('counts_from', $from)->exists())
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
