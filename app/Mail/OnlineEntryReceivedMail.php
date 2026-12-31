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
 * Tells an Entrant their Online entry arrived. Never says what's in it, as that names other people.
 */
class OnlineEntryReceivedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public OnlineEntry $entry) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            replyTo: array_filter([$this->entry->getCompetition->entryForm?->contact_email]),
            subject: "Your entry for {$this->entry->getCompetition->name} has been sent",
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.online-entry-received', with: [
            'competition' => $this->entry->getCompetition,
            'inCompetition' => $this->entry->accepted_revision !== null,
            'payment' => (new EntryBalance($this->entry))->forEmail(),
            'contact' => $this->entry->getCompetition->entryForm?->contact_email,
            'url' => route('manage.my_entries.show', $this->entry),
        ]);
    }
}
