<?php

namespace App\Jobs;

use App\Mail\OnlineEntryReminderMail;
use App\Models\OnlineEntry;
use App\Models\OnlineEntryReminder;
use App\Services\OnlineEntries\EntryReminders;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Emails an Entrant the reminders their Online entry is due. Checks again first, so nobody is chased for
 * something they've just sent or paid, and records them before sending, so running twice never sends twice.
 */
class SendOnlineEntryReminder implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * @param  string  $entryId  the id, as the entry may be gone by the time this runs
     * @param  bool  $asked  an Organiser asked for it with Remind about payment, so it isn't one that's planned
     */
    public function __construct(private string $entryId, private bool $asked = false) {}

    public function handle(EntryReminders $reminders): void
    {
        // held up past the evening: the command finds it again in the morning, and an Organiser can ask again
        if (!EntryReminders::inSendingHours()) {
            return;
        }

        [$entry, $recipients, $recorded] = DB::transaction(function () use ($reminders) {
            $entry = OnlineEntry::lockForUpdate()->find($this->entryId);
            $recipients = $entry ? $reminders->recipients($entry) : collect();

            if ($recipients->isEmpty()) {
                return [$entry, $recipients, collect()];
            }

            $due = match (true) {
                !$this->asked => $reminders->due($entry),
                $reminders->canAskForPayment($entry) => [EntryReminders::ASKED => now()->startOfSecond()],
                default => [],
            };

            $recorded = collect($due)->map(fn ($from, $kind) => $entry->reminders()->create([
                'kind' => $kind, 'counts_from' => $from, 'sent_at' => now(),
            ])->id);

            return [$entry, $recipients, $recorded];
        });

        if ($recorded->isEmpty()) {
            return;
        }

        try {
            foreach ($recipients as $user) {
                Mail::to($user)->send(new OnlineEntryReminderMail($entry, $user, $recorded->keys()->all()));
            }
        } catch (Throwable $e) {
            // it didn't go, so let the next hour's run try again
            OnlineEntryReminder::destroy($recorded->values());

            throw $e;
        }
    }
}
