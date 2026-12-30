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
 * something they've just sent, and records them before sending, so running twice never sends twice.
 */
class SendOnlineEntryReminder implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // the id, as the entry may be gone by the time this runs
    public function __construct(private string $entryId) {}

    public function handle(EntryReminders $reminders): void
    {
        // held up past the evening: the command finds it again in the morning
        if (!EntryReminders::inSendingHours()) {
            return;
        }

        [$entry, $recipients, $recorded] = DB::transaction(function () use ($reminders) {
            $entry = OnlineEntry::lockForUpdate()->find($this->entryId);
            $recipients = $entry ? $reminders->recipients($entry) : collect();

            if ($recipients->isEmpty()) {
                return [$entry, $recipients, collect()];
            }

            $recorded = collect($reminders->due($entry))->map(fn ($from, $kind) => $entry->reminders()->create([
                'kind' => $kind, 'counts_from' => $from, 'sent_at' => now(),
            ])->id);

            return [$entry, $recipients, $recorded];
        });

        if ($recorded->isEmpty()) {
            return;
        }

        try {
            foreach ($recipients as $user) {
                Mail::to($user)->send(new OnlineEntryReminderMail($entry, $user));
            }
        } catch (Throwable $e) {
            // it didn't go, so let the next hour's run try again
            OnlineEntryReminder::destroy($recorded->values());

            throw $e;
        }
    }
}
