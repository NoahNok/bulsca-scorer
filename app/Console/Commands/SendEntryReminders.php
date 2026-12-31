<?php

namespace App\Console\Commands;

use App\Jobs\SendOnlineEntryReminder;
use App\Mail\EntriesClosedMail;
use App\Mail\EntriesWaitingMail;
use App\Models\Competition;
use App\Models\EntryForm;
use App\Models\OnlineEntry;
use App\Models\Organisation\OrganisationUserAccess;
use App\Models\User;
use App\Models\UserCompetitionAccess;
use App\Services\OnlineEntries\EntryReminders;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/**
 * Queues the reminder emails about entering online that are due: to Entrants who haven't sent something or
 * owe for it, and to Organisers when something's waiting for them and when their Entry form closes. Runs hourly; running it again never sends one twice.
 */
class SendEntryReminders extends Command
{
    protected $signature = 'entries:remind';

    protected $description = 'Queues the reminder emails that are due for online entries.';

    public function handle(EntryReminders $reminders): void
    {
        if (!EntryReminders::inSendingHours()) {
            return;
        }

        OnlineEntry::whereIn('status', ['draft', 'sent', 'sent_back', 'accepted'])
            ->whereHas('getCompetition', fn ($query) => $query->where(fn ($query) => $query
                ->where(fn ($query) => $query
                    ->whereDate('when', '>=', now(EntryForm::TIMEZONE)->toDateString())
                    ->whereHas('entryForm', fn ($query) => $query->where('enabled', true)))
                // reminders to pay go from a week before the day to a week after, competition over or not
                ->orWhereHas('entryForm', fn ($query) => $query->where('remind_payment', true)
                    ->whereBetween('pay_by', [now()->subDays(9)->toDateString(), now()->addDays(9)->toDateString()]))))
            ->with('getCompetition.entryForm', 'latestRevision', 'acceptedRevision', 'payments')
            ->lazyById()
            ->filter(fn (OnlineEntry $entry) => $reminders->due($entry) !== [])
            ->each(function (OnlineEntry $entry) {
                SendOnlineEntryReminder::dispatch($entry->id);
            });

        EntryForm::where('enabled', true)->where('remind_closed', true)
            ->whereBetween('closes_at', [now()->subDays(2), now()])
            ->with('getCompetition')->get()
            ->filter(fn (EntryForm $form) => EntryReminders::isDue($form->closes_at) && !$form->getCompetition->isOver())
            ->each(fn (EntryForm $form) => $this->tellOrganisers($form));

        // after those, as they say what's waiting too
        EntryForm::where('remind_waiting', true)
            ->whereHas('getCompetition', fn ($query) => $query
                ->whereDate('when', '>=', now(EntryForm::TIMEZONE)->toDateString())
                ->whereHas('onlineEntries', fn ($query) => $query->needsReview()->whereNotNull('waiting_since')))
            ->with('getCompetition')->get()
            ->each(fn (EntryForm $form) => $this->tellOrganisersWhatsWaiting($form));
    }

    /** Once a day at most, and only when something has arrived since the last time */
    private function tellOrganisersWhatsWaiting(EntryForm $form): void
    {
        $comp = $form->getCompetition;
        $last = $form->waiting_email_at;
        $waiting = $comp->onlineEntries()->needsReview()->get(['id', 'status', 'accepted_revision', 'waiting_since']);

        if ($last && ($last->copy()->setTimezone(EntryForm::TIMEZONE)->isSameDay(now(EntryForm::TIMEZONE))
            || !$waiting->contains(fn (OnlineEntry $entry) => $entry->waiting_since?->gte($last)))) {
            return;
        }

        // recorded first, and only by one run
        if (!EntryForm::whereKey($form->id)->where('waiting_email_at', $last)->update(['waiting_email_at' => now()])) {
            return;
        }

        $withdrawn = $waiting->where('status', 'withdrawn')->count();
        $changed = $waiting->where('status', 'sent')->whereNotNull('accepted_revision')->count();

        foreach ($this->organisers($comp) as $user) {
            Mail::to($user)->send(new EntriesWaitingMail($comp, [
                'new' => $waiting->count() - $withdrawn - $changed, 'changed' => $changed, 'withdrawn' => $withdrawn,
            ]));
        }
    }

    private function tellOrganisers(EntryForm $form): void
    {
        // recorded first, and only by one run
        $first = EntryForm::whereKey($form->id)
            ->where(fn ($query) => $query->whereNull('closed_email_for')->orWhere('closed_email_for', '!=', $form->closes_at))
            ->update(['closed_email_for' => $form->closes_at, 'waiting_email_at' => now()]);

        if ($first) {
            foreach ($this->organisers($form->getCompetition) as $user) {
                Mail::to($user)->send(new EntriesClosedMail($form->getCompetition));
            }
        }
    }

    /** @return Collection<int, User> who can review entries, through the competition or its organisation */
    private function organisers(Competition $comp): Collection
    {
        $access = ['owner', 'admin', 'teams'];

        return User::whereIn('id', UserCompetitionAccess::where('competition', $comp->id)->whereIn('access_to', $access)->select('user'))
            ->when($comp->organisation, fn ($query) => $query->orWhereIn('id', OrganisationUserAccess::where('organisation', $comp->organisation)->whereIn('access_to', $access)->select('user')))
            ->get();
    }
}
