<?php

namespace App\Mail;

use App\Models\OnlineEntry;
use App\Services\OnlineEntries\EntryBalance;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells an Entrant what an Organiser decided. Never says what's in the entry or the Organiser's note, as both
 * can name other people: the note is on the entry's page.
 */
class OnlineEntryDecisionMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** @param  string  $decision  accepted, sent_back, changes_allowed, declined, change_declined or removed */
    public function __construct(public OnlineEntry $entry, public string $decision) {}

    public function envelope(): Envelope
    {
        $name = $this->entry->getCompetition->name;

        return new Envelope(replyTo: array_filter([$this->entry->getCompetition->entryForm?->contact_email]), subject: match ($this->decision) {
            'accepted' => "Your entry for {$name} has been accepted",
            'sent_back' => "Your entry for {$name} needs changes",
            'changes_allowed' => "You can change your entry for {$name}",
            'declined' => "Your entry for {$name} has been declined",
            'change_declined' => "The changes to your entry for {$name} were declined",
            'removed' => "Your entry for {$name} has been withdrawn",
        });
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.online-entry-decision', with: [
            'competition' => $this->entry->getCompetition,
            'payment' => $this->decision === 'accepted' ? (new EntryBalance($this->entry))->forEmail() : null,
            'contact' => $this->entry->getCompetition->entryForm?->contact_email,
            'url' => route('manage.my_entries.show', $this->entry),
        ]);
    }
}
