<?php

namespace App\Mail;

use App\Models\Competition;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells an Organiser their Entry form has closed and what's left to do. Only numbers, not who entered.
 */
class EntriesClosedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** Deleted before it went out: nothing to say */
    public $deleteWhenMissingModels = true;

    public function __construct(public Competition $competition) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Entries for {$this->competition->name} have closed");
    }

    public function content(): Content
    {
        $entries = $this->competition->onlineEntries();

        return new Content(markdown: 'mail.entries-closed', with: [
            'accepted' => (clone $entries)->where('status', 'accepted')->count(),
            'waiting' => (clone $entries)->needsReview()->count(),
            'sentBack' => (clone $entries)->where('status', 'sent_back')->count(),
            'unsent' => (clone $entries)->where('status', 'draft')->count(),
            'url' => route('manage.competitions.online_entries', $this->competition),
        ]);
    }
}
