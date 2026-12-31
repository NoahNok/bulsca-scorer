<?php

namespace App\Mail;

use App\Models\OnlineEntryInvite;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Asks someone to help with an Online entry. Never says what's in it. Not queued, as its link has the secret in it.
 */
class OnlineEntryInviteMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public OnlineEntryInvite $invite, private string $token) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Help with an entry for {$this->invite->entry->getCompetition->name}");
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.online-entry-invite', with: [
            'competition' => $this->invite->entry->getCompetition,
            'from' => $this->invite->invitedBy?->name ?? 'Someone',
            'email' => $this->invite->email,
            'url' => route('manage.my_entries.invites.show', [$this->invite, 'token' => $this->token]),
        ]);
    }
}
