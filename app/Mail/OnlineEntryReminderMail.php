<?php

namespace App\Mail;

use App\Models\EntryForm;
use App\Models\OnlineEntry;
use App\Models\User;
use App\Services\OnlineEntries\EntryBalance;
use App\Services\OnlineEntries\EntryReminders;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Reminds an Entrant to send their Online entry or their changes to it, to pay for it, or both. Never says
 * what's in it, what they're paying for, or the Organiser's note. Sent by the SendOnlineEntryReminder job, which is what's queued.
 */
class OnlineEntryReminderMail extends Mailable
{
    /** @param  array<int, string>  $kinds  as EntryReminders names them */
    public function __construct(public OnlineEntry $entry, public User $user, public array $kinds) {}

    private function aboutPayment(): bool
    {
        return array_intersect($this->kinds, EntryReminders::PAYMENT) !== [];
    }

    /** draft (never sent), changes (to one that stands) or sent_back. Null when it's only about paying */
    private function about(): ?string
    {
        if (array_diff($this->kinds, EntryReminders::PAYMENT) === []) {
            return null;
        }

        return in_array($this->entry->status, ['draft', 'sent_back']) ? $this->entry->status : 'changes';
    }

    public function envelope(): Envelope
    {
        $name = $this->entry->getCompetition->name;

        return new Envelope(replyTo: array_filter([$this->entry->getCompetition->entryForm?->contact_email]), subject: match ($this->about()) {
            null => "Payment for your entry for {$name}",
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
            'payment' => $this->aboutPayment() ? (new EntryBalance($this->entry))->forEmail() : null,
            'contact' => $form?->contact_email,
            'closes' => $form?->isOpen() ? EntryForm::inWords($form->closes_at) : null,
            'url' => route('manage.my_entries.show', $this->entry),
            'settingsUrl' => EntryReminders::settingsUrl($this->entry, $this->user),
        ]);
    }
}
