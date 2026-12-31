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
 * Tells an Organiser what's waiting for them to review, once a day at most. Only numbers, not who entered.
 */
class EntriesWaitingMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** Deleted before it went out: nothing to say */
    public $deleteWhenMissingModels = true;

    /** @param  array{new: int, changed: int, withdrawn: int}  $waiting */
    public function __construct(public Competition $competition, public array $waiting) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Entries to review for {$this->competition->name}");
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.entries-waiting', with: [
            'total' => array_sum($this->waiting),
            'url' => route('manage.competitions.online_entries', $this->competition),
        ]);
    }
}
