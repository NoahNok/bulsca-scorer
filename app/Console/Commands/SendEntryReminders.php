<?php

namespace App\Console\Commands;

use App\Jobs\SendOnlineEntryReminder;
use App\Mail\EntriesClosedMail;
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
 * owe for it, and to Organisers when their Entry form closes. Runs hourly; running it again never sends one twice.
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
    }

    private function tellOrganisers(EntryForm $form): void
    {
        // recorded first, and only by one run
        $first = EntryForm::whereKey($form->id)
            ->where(fn ($query) => $query->whereNull('closed_email_for')->orWhere('closed_email_for', '!=', $form->closes_at))
            ->update(['closed_email_for' => $form->closes_at]);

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
