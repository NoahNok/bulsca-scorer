<?php

namespace App\Mail;

use App\Models\EntryForm;
use App\Models\OnlineEntry;
use App\Models\User;
use App\Services\OnlineEntries\EntryReminders;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Reminds an Entrant to send their Online entry, or their changes to it. Never says what's in it, or the
 * Organiser's note. Sent by the SendOnlineEntryReminder job, which is what's queued.
 */
class OnlineEntryReminderMail extends Mailable
{
    public function __construct(public OnlineEntry $entry, public User $user) {}

    /** draft (never sent), changes (to one that stands) or sent_back */
    private function about(): string
    {
        return in_array($this->entry->status, ['draft', 'sent_back']) ? $this->entry->status : 'changes';
    }

    public function envelope(): Envelope
    {
        $name = $this->entry->getCompetition->name;

        return new Envelope(subject: match ($this->about()) {
            'draft' => "You haven't sent your entry for {$name}",
            'changes' => "You haven't sent the changes to your entry for {$name}",
            'sent_back' => "Your entry for {$name} still needs changes",
        });
    }

    public function content(): Content
    {
        $form = $this->entry->getCompetition->entryForm;

        return new Content(markdown: 'mail.online-entry-reminder', with: [
            'competition' => $this->entry->getCompetition,
            'about' => $this->about(),
            'closes' => $form->isOpen() ? EntryForm::inWords($form->closes_at) : null,
            'url' => route('manage.my_entries.show', $this->entry),
            'settingsUrl' => EntryReminders::settingsUrl($this->entry, $this->user),
        ]);
    }
}
